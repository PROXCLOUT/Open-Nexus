package hostshell

import (
	"io"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

type fakeProc struct {
	out    chan []byte
	closed chan struct{}
	once   sync.Once
}

func newFake() *fakeProc { return &fakeProc{out: make(chan []byte, 8), closed: make(chan struct{})} }
func (f *fakeProc) Read(b []byte) (int, error) {
	select {
	case d := <-f.out:
		return copy(b, d), nil
	case <-f.closed:
		return 0, io.EOF
	}
}
func (f *fakeProc) Write(b []byte) (int, error) { return len(b), nil }
func (f *fakeProc) Resize(int, int) error       { return nil }
func (f *fakeProc) Close() error                { f.once.Do(func() { close(f.closed) }); return nil }

var args = ops.HostShellOpenArgs{Reason: "Wartung des Hosts", TTLSeconds: 600, Cols: 120, Rows: 30}

func mk(t *testing.T, enabled bool, now *time.Time, closed *[]Info) (*Manager, *fakeProc) {
	t.Helper()
	f := newFake()
	m := New(Config{Enabled: enabled, Dir: t.TempDir(), Start: func(int, int) (Process, error) { return f, nil },
		Now: func() time.Time { return *now }, OnClose: func(i Info) { *closed = append(*closed, i) }})
	return m, f
}

func TestDisabledRefusesAndWritesNothing(t *testing.T) {
	now := time.Now()
	var closed []Info
	m, _ := mk(t, false, &now, &closed)
	_, err := m.Open(args, "ich")
	if oe, ok := err.(*ops.Error); !ok || oe.Code != ops.CodeHostShellDisabled {
		t.Fatalf("%v", err)
	}
	if _, err := os.Stat(m.RecordingsPath()); err == nil {
		t.Error("nothing may be created while switched off")
	}
}

func TestLimitsAreTheTTLAndFifteenIdleMinutes(t *testing.T) {
	now := time.Now()
	var closed []Info
	m, _ := mk(t, true, &now, &closed)
	r, err := m.Open(args, "ich")
	if err != nil {
		t.Fatal(err)
	}
	now = now.Add(20 * time.Second) // the ticket was not used at once
	s, lim, mine, err := m.Attach(r.Ticket)
	if err != nil || !mine {
		t.Fatalf("%v %v", err, mine)
	}
	if lim.Idle != 15*time.Minute || lim.MaxDuration != 580*time.Second {
		t.Errorf("limits %+v", lim)
	}
	s.(interface{ SetReason(string) }).SetReason("max_time")
	s.Close()
	if len(closed) != 1 || closed[0].Ended != "max_time" || closed[0].Reason != args.Reason {
		t.Errorf("%+v", closed)
	}
}

func TestExpiredTicketFreesTheSlot(t *testing.T) {
	now := time.Now()
	var closed []Info
	m, _ := mk(t, true, &now, &closed)
	r, _ := m.Open(args, "ich")
	now = now.Add(2 * time.Minute) // ticket (60 s) gone
	if _, _, mine, _ := m.Attach(r.Ticket); mine {
		t.Fatal("an expired ticket must not be redeemable")
	}
	if _, err := m.Open(args, "ich"); err != nil {
		t.Fatalf("slot should be free: %v", err)
	}
}

func TestOneSessionAtATime(t *testing.T) {
	now := time.Now()
	var closed []Info
	m, _ := mk(t, true, &now, &closed)
	r, _ := m.Open(args, "ich")
	if _, err := m.Open(args, "ich"); err == nil || err.(*ops.Error).Code != ops.CodeHostShellBusy {
		t.Fatalf("%v", err)
	}
	s, _, _, _ := m.Attach(r.Ticket)
	if _, err := m.Open(args, "ich"); err == nil {
		t.Fatal("second session while running")
	}
	s.Close()
	if _, err := m.Open(args, "ich"); err != nil {
		t.Fatalf("after close: %v", err)
	}
}

func TestRecordingFailureStopsTheShell(t *testing.T) {
	now := time.Now()
	var closed []Info
	m, f := mk(t, true, &now, &closed)
	r, _ := m.Open(args, "ich")
	s, _, _, _ := m.Attach(r.Ticket)
	s.(*session).cur.rec.f.Close() // the disk goes away
	if _, err := s.Write([]byte("x")); err == nil {
		t.Fatal("no input without a record")
	}
	select {
	case <-f.closed:
	default:
		t.Fatal("the shell must be ended when the recording breaks")
	}
	if len(closed) != 1 || closed[0].Ended != "recording_failed" {
		t.Errorf("%+v", closed)
	}
}

func TestUnwritableRecordingMeansNoSession(t *testing.T) {
	now := time.Now()
	var closed []Info
	m, _ := mk(t, true, &now, &closed)
	if err := os.WriteFile(filepath.Join(m.cfg.Dir, RecordingsDir), []byte("x"), 0o600); err != nil { // a file where the directory belongs
		t.Fatal(err)
	}
	if _, err := m.Open(args, "ich"); err == nil {
		t.Fatal("no recording, no session")
	}
}

func TestRetentionRemovesOldRecordings(t *testing.T) {
	now := time.Now()
	var closed []Info
	m, _ := mk(t, true, &now, &closed)
	dir := m.RecordingsPath()
	_ = os.MkdirAll(dir, 0o700)
	old, fresh := filepath.Join(dir, "old.jsonl"), filepath.Join(dir, "fresh.jsonl")
	_ = os.WriteFile(old, []byte("x"), 0o600)
	_ = os.WriteFile(fresh, []byte("x"), 0o600)
	past := now.Add(-91 * 24 * time.Hour)
	_ = os.Chtimes(old, past, past)
	if _, err := m.Open(args, "ich"); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(old); err == nil {
		t.Error("recording older than 90 days must be removed")
	}
	if _, err := os.Stat(fresh); err != nil {
		t.Error("a fresh recording must stay")
	}
}

func TestRecordingNeverContainsTheTicket(t *testing.T) {
	now := time.Now()
	var closed []Info
	m, _ := mk(t, true, &now, &closed)
	r, _ := m.Open(args, "ich")
	files, _ := filepath.Glob(filepath.Join(m.RecordingsPath(), "*.jsonl"))
	b, _ := os.ReadFile(files[0])
	if strings.Contains(string(b), r.Ticket) {
		t.Error("the ticket is a secret")
	}
}

// a real PTY, a real shell: only where /bin/bash exists (the test starts the production code path)
func TestRealShellRoundTrip(t *testing.T) {
	if _, err := os.Stat("/bin/bash"); err != nil {
		t.Skip("no /bin/bash")
	}
	p, err := Start(80, 24)
	if err != nil {
		t.Skipf("no pty here: %v", err)
	}
	if _, err := p.Write([]byte("echo nx$((20+22))\r")); err != nil {
		t.Fatal(err)
	}
	got := make(chan string, 1)
	go func() {
		var all strings.Builder
		buf := make([]byte, 4096)
		for {
			n, err := p.Read(buf)
			all.Write(buf[:n])
			if strings.Contains(all.String(), "nx42\r\n") || err != nil {
				got <- all.String()
				return
			}
		}
	}()
	select {
	case s := <-got:
		if !strings.Contains(s, "nx42") {
			t.Errorf("no output: %q", s)
		}
	case <-time.After(10 * time.Second):
		t.Error("timeout")
	}
	_ = p.Close()
}
