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

type terminalTicket struct {
	cell, cwd  string
	cols, rows int
	asRoot     bool // an operator with content.access asked for root inside the cell (contract "Terminal", ADR-0027 addendum)
	limits     backend.TerminalLimits
}

// TerminalOpen checks the cell and issues the ticket.
func (b *Backend) TerminalOpen(ctx context.Context, a ops.TerminalOpenArgs) (ops.TicketResult, error) {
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
	uid, home := projectUID, "/home/project"
	if t.asRoot {
		uid, home = 0, "/root"
	}
	body, _ := json.Marshal(map[string]any{
		"command": []string{terminalShell, "-l"},
		"environment": map[string]string{"TERM": "xterm-256color", "HOME": home, "LANG": "C.UTF-8",
			"PATH": "/usr/local/bin:/usr/bin:/bin"},
		"wait-for-websocket": true, "interactive": true, "user": uid, "group": uid, "cwd": t.cwd,
		"width": t.cols, "height": t.rows,
	})
	env, err := b.request(ctx, http.MethodPost, "/1.0/instances/"+url.PathEscape(t.cell)+"/exec", bytes.NewReader(body), map[string]string{"Content-Type": "application/json"})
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
