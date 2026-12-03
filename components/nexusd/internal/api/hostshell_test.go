package api

import (
	"context"
	"encoding/json"
	"io"
	"net"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/hostshell"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ws"
)

// echoProc is a "host shell" that echoes its input; the test never starts a real process.
type echoProc struct {
	mu     sync.Mutex
	in     chan []byte
	closed chan struct{}
	once   sync.Once
}

func newEchoProc() *echoProc {
	return &echoProc{in: make(chan []byte, 16), closed: make(chan struct{})}
}
func (p *echoProc) Read(b []byte) (int, error) {
	select {
	case d := <-p.in:
		return copy(b, d), nil
	case <-p.closed:
		return 0, io.EOF
	}
}
func (p *echoProc) Write(b []byte) (int, error) {
	if string(b) == "exit\r" {
		p.Close()
		return len(b), nil
	}
	p.in <- append([]byte("echo:"), b...)
	return len(b), nil
}
func (p *echoProc) Resize(int, int) error { return nil }
func (p *echoProc) Close() error          { p.once.Do(func() { close(p.closed) }); return nil }

const hsArgs = `{"reason":"Wartung: Plattenplatz prüfen","ttlSeconds":600,"cols":120,"rows":30}`

func hostShellEnv(t *testing.T, enabled bool) (*env, *passkey, *int) {
	t.Helper()
	dir := t.TempDir()
	started := 0
	e := newEnvIn(t, dir, Options{AllowHostShell: enabled, HostShellStart: func(cols, rows int) (hostshell.Process, error) {
		started++
		return newEchoProc(), nil
	}})
	k := newPasskey(true)
	k.register(t, dir)
	return e, k, &started
}

func (e *env) openHostShell(k *passkey) reply {
	return e.callA("host.shell.open", hsArgs, k.assertion(asrt{op: "host.shell.open", target: "node", notAfter: e.now.Add(time.Minute)}))
}

func TestHostShellNeedsASecondSignature(t *testing.T) {
	e, _, started := hostShellEnv(t, true)
	if r := e.call("host.shell.open", hsArgs); r.Status != 403 || r.Error.Code != "approval.required" {
		t.Fatalf("no approval: %+v", r)
	}
	// a valid signature for ANOTHER operation does not open a shell
	k := newPasskey(true)
	k.register(t, e.dir)
	other := k.assertion(asrt{op: "node.decommission", target: "node", notAfter: e.now.Add(time.Minute)})
	if r := e.callA("host.shell.open", hsArgs, other); r.Status != 403 || r.Error.Code != "approval.invalid" {
		t.Fatalf("approval of another op: %+v", r)
	}
	if *started != 0 {
		t.Fatal("no shell may start without an approval")
	}
}

func TestHostShellIsOffByDefaultAndKeepsTheSignature(t *testing.T) {
	e, k, started := hostShellEnv(t, false)
	asr := k.assertion(asrt{op: "host.shell.open", target: "node", notAfter: e.now.Add(time.Minute), nonce: "nonce-hostshell-off-0123"})
	r := e.callA("host.shell.open", hsArgs, asr)
	if r.Status != 403 || r.Error.Code != "hostshell.disabled" {
		t.Fatalf("flag off: %+v", r)
	}
	if r.Event == nil || r.Event.Result != "denied" || r.Event.Action != "nexusd.host.shell.open" {
		t.Fatalf("a denied attempt is an event: %+v", r.Event)
	}
	if *started != 0 {
		t.Fatal("started although switched off")
	}
}

func TestHostShellValidation(t *testing.T) {
	e, k, _ := hostShellEnv(t, true)
	for _, args := range []string{
		`{"reason":"kurz","ttlSeconds":600,"cols":120,"rows":30}`,
		`{"reason":"Wartung des Hosts","ttlSeconds":3601,"cols":120,"rows":30}`,
		`{"reason":"Wartung des Hosts","ttlSeconds":10,"cols":120,"rows":30}`,
		`{"reason":"Wartung des Hosts","ttlSeconds":600,"cols":120,"rows":30,"command":["sh"]}`,
		`{"reason":"Wartung\ndes Hosts","ttlSeconds":600,"cols":120,"rows":30}`,
	} {
		if r := e.callA("host.shell.open", args, k.assertion(asrt{op: "host.shell.open", target: "node", notAfter: e.now.Add(time.Minute)})); r.Status != 400 {
			t.Errorf("%s: %+v", args, r)
		}
	}
}

func TestHostShellSessionIsRecordedAndSingle(t *testing.T) {
	e, k, started := hostShellEnv(t, true)
	r := e.openHostShell(k)
	if !r.OK {
		t.Fatalf("%+v", r)
	}
	var res struct{ Ticket, SessionId, EndsAt string }
	_ = json.Unmarshal(r.Result, &res)
	if r.Event == nil || r.Event.Metadata["reason"] != "Wartung: Plattenplatz prüfen" || r.Event.Metadata["approver"] == nil || r.Event.Severity != "warning" {
		t.Fatalf("the open event carries reason and approver: %+v", r.Event)
	}
	// the reserved slot already blocks a second session (ticket not yet used)
	if r2 := e.openHostShell(k); r2.Status != 409 || r2.Error.Code != "hostshell.busy" {
		t.Fatalf("second session: %+v", r2)
	}
	c := dialTerminal(t, e, res.Ticket)
	_ = c.WriteMessage(ws.OpBinary, []byte("ls\r"))
	readUntil(t, c, "echo:ls\r")
	if r2 := e.openHostShell(k); r2.Status != 409 || r2.Error.Code != "hostshell.busy" {
		t.Fatalf("second session while running: %+v", r2)
	}
	_ = c.WriteMessage(ws.OpBinary, []byte("exit\r"))
	readUntil(t, c, `"reason":"closed_by_user"`)
	c.Close(ws.CloseNormal, "")

	// the recording: root only, input and output with timestamps, header with reason, end line
	dir := filepath.Join(e.dir, hostshell.RecordingsDir)
	if st, err := os.Stat(dir); err != nil || st.Mode().Perm() != 0o700 {
		t.Fatalf("recordings dir: %v %v", st, err)
	}
	var rec string
	deadline := time.Now().Add(3 * time.Second)
	for time.Now().Before(deadline) {
		files, _ := filepath.Glob(filepath.Join(dir, "*-"+res.SessionId+".jsonl"))
		if len(files) == 1 {
			b, _ := os.ReadFile(files[0])
			if st, _ := os.Stat(files[0]); st.Mode().Perm() != 0o600 {
				t.Fatalf("recording mode %v", st.Mode())
			}
			rec = string(b)
			if strings.Contains(rec, `"type":"end"`) {
				break
			}
		}
		time.Sleep(20 * time.Millisecond)
	}
	for _, want := range []string{`"type":"start"`, `"reason":"Wartung: Plattenplatz prüfen"`, `"d":"i"`, `"d":"o"`, `"ms":`, `"type":"end"`, `"reason":"closed_by_user"`} {
		if !strings.Contains(rec, want) {
			t.Errorf("recording lacks %s:\n%s", want, rec)
		}
	}
	// the closing event is in the audit log, and the slot is free again
	if !waitShellClosed(e, res.SessionId) {
		t.Error("no closing event")
	}
	if r3 := e.openHostShell(k); !r3.OK {
		t.Fatalf("slot must be free after the session: %+v", r3)
	}
	if *started != 1 {
		t.Errorf("started %d shells", *started)
	}
}

// waitShellClosed waits (up to 5 s) for the closing audit event of a session: the session ends in the background, after
// the client saw the close (slow CI runners, v0.1.1 release run).
func waitShellClosed(e *env, sessionID string) bool {
	deadline := time.Now().Add(5 * time.Second)
	for time.Now().Before(deadline) {
		raw, _, _, _ := e.h.Events().Read(0, 1000)
		for _, m := range raw {
			if strings.Contains(string(m), `"nexusd.host.shell.closed"`) && strings.Contains(string(m), sessionID) && strings.Contains(string(m), `"recording"`) {
				return true
			}
		}
		time.Sleep(20 * time.Millisecond)
	}
	return false
}

func TestHostShellTicketIsOneUse(t *testing.T) {
	e, k, _ := hostShellEnv(t, true)
	r := e.openHostShell(k)
	var res struct{ Ticket, SessionId string }
	_ = json.Unmarshal(r.Result, &res)
	c := dialTerminal(t, e, res.Ticket)
	c.Close(ws.CloseNormal, "")
	// the session ends in the background (recording, event); it must be done before the temp dir is removed
	t.Cleanup(func() { waitShellClosed(e, res.SessionId) })
	nc, _ := net.Dial("tcp", strings.TrimPrefix(e.srv.URL, "http://"))
	defer nc.Close()
	if _, err := ws.Dial(context.Background(), nc, "nexusd", "/v1/terminal/"+res.Ticket, nil, 1<<20); err == nil {
		t.Error("a used ticket must not open a second shell")
	}
}

// Checkpoint 2 (ST-18): a refusal because a session is open keeps the approval, like the refusal because the shell is switched off.
func TestHostShellBusyKeepsTheSignature(t *testing.T) {
	e, k, _ := hostShellEnv(t, true)
	if r := e.openHostShell(k); !r.OK {
		t.Fatalf("%+v", r)
	}
	asr := k.assertion(asrt{op: "host.shell.open", target: "node", notAfter: e.now.Add(5 * time.Minute), nonce: "nonce-hostshell-busy-0123"})
	if r := e.callA("host.shell.open", hsArgs, asr); r.Status != 409 || r.Error.Code != "hostshell.busy" || r.Event == nil || r.Event.Result != "denied" {
		t.Fatalf("busy: %+v", r)
	}
	e.now = e.now.Add(2 * time.Minute) // the unused ticket of the first reservation (60 s) is gone
	if r := e.callA("host.shell.open", hsArgs, asr); !r.OK {
		t.Fatalf("the approval refused while busy must still be good: %+v", r)
	}
	// the abandoned reservation left a closed recording with an end line
	files, _ := filepath.Glob(filepath.Join(e.dir, hostshell.RecordingsDir, "*.jsonl"))
	ended := 0
	for _, f := range files {
		if b, _ := os.ReadFile(f); strings.Contains(string(b), `"reason":"ticket_expired"`) {
			ended++
		}
	}
	if len(files) != 2 || ended != 1 {
		t.Fatalf("recordings: %d files, %d ended as ticket_expired", len(files), ended)
	}
}
