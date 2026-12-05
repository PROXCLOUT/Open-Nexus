package incus

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"io"
	"net/http"
	"net/url"
	"strconv"
	"sync"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/backend"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ws"
)

// Web terminal (terminal.open, contracts/nexusd-ops.md "Terminal"): the one place besides store.script.run that
// names a shell. nexusd runs NOTHING on the host; through the Incus exec websocket it starts, INSIDE the cell, a login
// shell with a FIXED argument vector, as the unprivileged project user (root INSIDE the cell only for an operator who asked
// for it, see asRoot; never on the host), with a FIXED environment
// (TERM, HOME, LANG, PATH; nothing from the caller) and the root of the service as working directory. Input of the
// caller only becomes keystrokes on the PTY. The nosh build test pins this file (TestTerminalIsNarrow).
//
// auf echtem Host ungetestet: exec websocket as the mock sees it (fds "0" and "control").

const terminalShell = "/bin/bash"

// Container services (ADR-0028 Phase 2): the same websocket, aimed at the INSTANCE of the service. The shell is not assumed:
// the Incus file API says whether /bin/bash or /bin/sh exists in the image (neither: terminal.no_shell). The vector is one of
// two fixed ones (never -c, never an argument of the caller); user, group and working directory are the ones the image
// declared (the instance config), the environment is TERM plus what the instance config already carries.
const serviceShellFallback = "/bin/sh"

type terminalTicket struct {
	cell, cwd  string
	cols, rows int
	asRoot     bool // an operator with content.access asked for root inside the cell (contract "Terminal", ADR-0027 addendum)
	limits     backend.TerminalLimits
	svc        *serviceShell // set for a container service: the shell runs in its instance
}

// serviceShell is what terminal.open decided for a container service; the attach re-checks the ownership and everything else.
type serviceShell struct{ service, instance string }

// TerminalOpen checks the cell and issues the ticket.
func (b *Backend) TerminalOpen(ctx context.Context, a ops.TerminalOpenArgs) (ops.TicketResult, error) {
	if sh, ok, err := b.serviceTerminal(ctx, a); err != nil {
		return ops.TicketResult{}, err
	} else if ok {
		t, exp, err := b.issue("terminal", terminalTicket{cell: a.Cell, cols: a.Cols, rows: a.Rows, asRoot: a.AsRoot, svc: sh,
			limits: backend.TerminalLimits{MaxDuration: time.Duration(a.MaxMinutes) * time.Minute, Idle: time.Duration(a.IdleMinutes) * time.Minute}})
		return ops.TicketResult{Ticket: t, ExpiresAt: exp}, err
	}
	root, err := b.filesRoot(ctx, a.FilesBase)
	if err != nil {
		return ops.TicketResult{}, err
	}
	// cells provisioned before composer was part of the PHP setup get it now (best effort: a failed download must not block the shell)
	_ = b.installComposer(ctx, a.Cell)
	t, exp, err := b.issue("terminal", terminalTicket{cell: a.Cell, cwd: root, cols: a.Cols, rows: a.Rows, asRoot: a.AsRoot,
		limits: backend.TerminalLimits{MaxDuration: time.Duration(a.MaxMinutes) * time.Minute, Idle: time.Duration(a.IdleMinutes) * time.Minute}})
	return ops.TicketResult{Ticket: t, ExpiresAt: exp}, err
}

// TerminalAttach redeems the ticket, starts the shell in the cell and returns its PTY.
func (b *Backend) TerminalAttach(ctx context.Context, tk string) (backend.TerminalSession, backend.TerminalLimits, error) {
	v, ok := b.tickets().Redeem("terminal", tk)
	if !ok {
		return nil, backend.TerminalLimits{}, badTicket()
	}
	t := v.(terminalTicket)
	var body []byte
	target := t.cell
	if t.svc != nil {
		var err error
		if body, target, err = b.serviceExecBody(ctx, t); err != nil {
			return nil, backend.TerminalLimits{}, err
		}
	} else {
		uid, home := projectUID, "/home/project"
		if t.asRoot {
			uid, home = 0, "/root"
		}
		body, _ = json.Marshal(map[string]any{
			"command": []string{terminalShell, "-l"},
			"environment": map[string]string{"TERM": "xterm-256color", "HOME": home, "LANG": "C.UTF-8",
				"PATH": "/usr/local/bin:/usr/bin:/bin"},
			"wait-for-websocket": true, "interactive": true, "user": uid, "group": uid, "cwd": t.cwd,
			"width": t.cols, "height": t.rows,
		})
	}
	env, err := b.request(ctx, http.MethodPost, "/1.0/instances/"+url.PathEscape(target)+"/exec", bytes.NewReader(body), map[string]string{"Content-Type": "application/json"})
	if err != nil {
		return nil, backend.TerminalLimits{}, err
	}
	var op struct {
		ID       string `json:"id"`
		Metadata struct {
			Fds map[string]string `json:"fds"`
		} `json:"metadata"`
	}
	if err := json.Unmarshal(env.Metadata, &op); err != nil || op.ID == "" || op.Metadata.Fds["0"] == "" || op.Metadata.Fds["control"] == "" {
		return nil, backend.TerminalLimits{}, ops.Errorf(ops.CodeBackend, "incus did not return the exec websocket")
	}
	dial := func(secret string) (*ws.Conn, error) {
		nc, err := b.dial(ctx)
		if err != nil {
			return nil, err
		}
		dctx, cancel := context.WithTimeout(ctx, 10*time.Second)
		defer cancel()
		c, err := ws.Dial(dctx, nc, "incus", "/1.0/operations/"+url.PathEscape(op.ID)+"/websocket?secret="+url.QueryEscape(secret), nil, 8<<20)
		if err != nil {
			nc.Close()
		}
		return c, err
	}
	// Incus wants the data and the control socket before the process starts
	control, err := dial(op.Metadata.Fds["control"])
	if err != nil {
		return nil, backend.TerminalLimits{}, err
	}
	data, err := dial(op.Metadata.Fds["0"])
	if err != nil {
		control.Close(ws.CloseNormal, "")
		return nil, backend.TerminalLimits{}, err
	}
	return &incusPTY{data: data, control: control}, t.limits, nil
}

// incusPTY adapts the two exec websockets to backend.TerminalSession.
type incusPTY struct {
	data, control *ws.Conn
	buf           []byte
	closeOnce     sync.Once
}

func (p *incusPTY) Read(b []byte) (int, error) {
	for len(p.buf) == 0 {
		_, msg, err := p.data.ReadMessage()
		if err != nil {
			return 0, eofOf(err)
		}
		p.buf = msg
	}
	n := copy(b, p.buf)
	p.buf = p.buf[n:]
	return n, nil
}

func (p *incusPTY) Write(b []byte) (int, error) {
	if err := p.data.WriteMessage(ws.OpBinary, b); err != nil {
		return 0, err
	}
	return len(b), nil
}

// Resize sends the window size on the control socket.
func (p *incusPTY) Resize(cols, rows int) error {
	msg, _ := json.Marshal(map[string]any{"command": "window-resize", "args": map[string]string{"width": strconv.Itoa(cols), "height": strconv.Itoa(rows)}})
	return p.control.WriteMessage(ws.OpText, msg)
}

func eofOf(err error) error {
	if errors.Is(err, ws.ErrClosed) {
		return io.EOF
	}
	return err
}

func (p *incusPTY) Close() error {
	p.closeOnce.Do(func() {
		_ = p.control.Close(ws.CloseNormal, "")
		_ = p.data.Close(ws.CloseNormal, "")
	})
	return nil
}

// serviceTerminal handles terminal.open for a container service (ok=false: not one, the normal path applies). The parent cell
// decides: quarantined or pending deletion refuses. The instance comes from the ownership check, never from a name.
func (b *Backend) serviceTerminal(ctx context.Context, a ops.TerminalOpenArgs) (*serviceShell, bool, error) {
	if a.Service == nil {
		return nil, false, nil
	}
	parent, err := b.instance(ctx, a.Cell)
	if err != nil {
		return nil, false, err
	}
	m, ok := b.meta(parent, *a.Service)
	if !ok || m.Image == nil {
		return nil, false, nil
	}
	if err := notLocked(parent); err != nil {
		return nil, false, err
	}
	h, err := b.imageHandle(ctx, parent, *a.Service, m)
	if err != nil {
		return nil, false, err
	}
	if _, err := b.serviceExec(ctx, h.inst, a.AsRoot, a.Cols, a.Rows); err != nil { // shell, user and directory are decided now so the error comes with terminal.open
		return nil, false, err
	}
	uid, _, _, _ := serviceIdentity(h.inst, a.AsRoot)
	// the audit event (operator.content_access) names the target, the effective user (0 = root inside the container), the instance and the digest
	ops.AddMeta(ctx, "terminal_target", "service")
	ops.AddMeta(ctx, "terminal_uid", uid)
	ops.AddMeta(ctx, "terminal_instance", h.inst.Name)
	ops.AddMeta(ctx, "terminal_image_digest", h.inst.Config[keyDigest])
	return &serviceShell{service: *a.Service, instance: h.inst.Name}, true, nil
}

// serviceExecBody re-checks everything at attach (the cell may have been quarantined since terminal.open) and builds the exec request.
func (b *Backend) serviceExecBody(ctx context.Context, t terminalTicket) ([]byte, string, error) {
	parent, err := b.instance(ctx, t.cell)
	if err != nil {
		return nil, "", err
	}
	if err := notLocked(parent); err != nil {
		return nil, "", err
	}
	inst, err := b.ownedInstance(ctx, t.cell, t.svc.service, t.svc.instance)
	if err != nil {
		return nil, "", err
	}
	body, err := b.serviceExec(ctx, inst, t.asRoot, t.cols, t.rows)
	return body, inst.Name, err
}

// serviceIdentity is the user, group and working directory the image declared (Incus keeps them in the instance config as
// oci.uid, oci.gid and oci.cwd). Nothing here comes from the caller; asRoot (operator only, checked by the api layer) is uid 0.
// A missing or unreadable oci.uid/oci.gid is an ERROR, never root (BC-08); an instance that was deployed with runAsNonRoot never
// gets uid 0 without asRoot.
func serviceIdentity(in instance, asRoot bool) (uid, gid int, cwd string, err error) {
	cwd = in.Config["oci.cwd"]
	if cwd == "" || cwd[0] != '/' || !cleanText(cwd) {
		cwd = "/"
	}
	if asRoot {
		return 0, 0, cwd, nil
	}
	uid, uerr := strconv.Atoi(in.Config["oci.uid"])
	gid, gerr := strconv.Atoi(in.Config["oci.gid"])
	if uerr != nil || gerr != nil || uid < 0 || gid < 0 {
		return 0, 0, "", ops.Errorf(ops.CodeBackend, "the user of the service instance is unknown: no shell without a numeric oci.uid and oci.gid")
	}
	if uid == 0 && in.Config[keyNonRoot] == "true" {
		return 0, 0, "", ops.Errorf(ops.CodeBackend, "the service was deployed with runAsNonRoot but its instance reports uid 0: no shell")
	}
	return uid, gid, cwd, nil
}

// cleanText: no control characters (the value ends up in an exec request).
func cleanText(s string) bool {
	for _, r := range s {
		if r < 0x20 || r == 0x7f {
			return false
		}
	}
	return true
}

// serviceExec finds the shell of the image and builds the exec body. The vector is one of two constants.
func (b *Backend) serviceExec(ctx context.Context, in instance, asRoot bool, cols, rows int) ([]byte, error) {
	if in.Status != "Running" {
		return nil, ops.Errorf(ops.CodeBackend, "the service is not running")
	}
	var cmd []string
	switch {
	case b.imageFileExists(ctx, in.Name, terminalShell):
		cmd = []string{terminalShell, "-l"}
	case b.imageFileExists(ctx, in.Name, serviceShellFallback):
		cmd = []string{serviceShellFallback}
	default:
		return nil, ops.Errorf(ops.CodeTerminalNoShell, "the image has no login shell to open")
	}
	uid, gid, cwd, err := serviceIdentity(in, asRoot)
	if err != nil {
		return nil, err
	}
	return json.Marshal(map[string]any{
		"command": cmd, "environment": map[string]string{"TERM": "xterm-256color"},
		"wait-for-websocket": true, "interactive": true, "user": uid, "group": gid, "cwd": cwd,
		"width": cols, "height": rows,
	})
}

// imageFileExists asks the Incus file API (HEAD) whether a path is a file or a link in the instance. Nothing runs in the instance.
func (b *Backend) imageFileExists(ctx context.Context, instance, path string) bool {
	req, err := http.NewRequestWithContext(ctx, http.MethodHead, "http://incus/1.0/instances/"+url.PathEscape(instance)+"/files?path="+url.QueryEscape(path), nil)
	if err != nil {
		return false
	}
	resp, err := b.http.Do(req)
	if err != nil {
		return false
	}
	resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		return false
	}
	kind := resp.Header.Get("X-Incus-Type")
	return kind == "file" || kind == "symlink"
}
