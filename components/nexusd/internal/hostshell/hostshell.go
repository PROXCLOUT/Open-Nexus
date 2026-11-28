// Package hostshell is the break-glass system terminal (ADR-0027, contracts/nexusd-ops.md "Break-glass System-Terminal"):
// a root login shell ON THE HOST for the owner of the installation. It is the third reviewed exception to "no shell on
// the host" (after the cell terminal and store.script.run, which both run INSIDE a cell). The guard rails:
//
//   - switched off unless the operator of the host enables it (--allow-host-shell);
//   - every session needs the second signature (checked by the api pipeline, never by the control plane) and a reason;
//   - one session at a time, hard end at the chosen lifetime (at most 60 minutes), 15 minutes without any traffic;
//   - the whole session is recorded (input and output with timestamps) under the state directory, root only, kept 90 days;
//     if the recording cannot be written the session does not start (and an already running one ends);
//   - the process is started in exactly one place (pty_linux.go) with a fixed argument vector and a fixed environment, and NOT by
//     nexusd: in the unsandboxed unit opennexus-hostshell@.service (helper.go); nexusd keeps its full systemd sandbox.
package hostshell

import (
	"crypto/rand"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"errors"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/backend"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ticket"
)

// Fixed limits.
const (
	// IdleLimit ends a session without any traffic.
	IdleLimit = 15 * time.Minute
	// Retention is how long recordings are kept.
	Retention = 90 * 24 * time.Hour
	// RecordingsDir is the directory below the state directory.
	RecordingsDir = "host-shell"
)

const ticketKind = "hostshell"

// Process is the pseudo terminal of a started shell.
type Process interface {
	backend.TerminalSession
}

// StartFunc starts the shell on a PTY of the given size. Start (pty_linux.go) is the one place that starts a process;
// nexusd's default is Dial (a request to the helper unit).
type StartFunc func(cols, rows int) (Process, error)

// Info describes a finished session (the `closed` audit event).
type Info struct {
	ID        string
	Actor     string
	Reason    string
	Ended     string // idle | max_time | closed_by_user | disconnected | recording_failed | ...
	Started   time.Time
	Duration  time.Duration
	BytesIn   int64
	BytesOut  int64
	Recording string // file name below the recordings directory
}

// Config configures a Manager.
type Config struct {
	Enabled bool
	// Dir is the state directory of nexusd; recordings go to <Dir>/host-shell.
	Dir string
	// Start starts the shell; nil = ask the unsandboxed helper behind HelperSocket (Dial). nexusd itself never forks the shell.
	Start StartFunc
	// HelperSocket is the socket of opennexus-hostshell.socket; empty = DefaultSocket.
	HelperSocket string
	// OnClose is called once when a session ended (audit event).
	OnClose func(Info)
	Now     func() time.Time
	Idle    time.Duration
}

// Manager issues tickets and holds the one allowed session.
type Manager struct {
	cfg     Config
	tickets *ticket.Store

	mu  sync.Mutex
	cur *pending
}

type pending struct {
	id       string
	reason   string
	actor    string
	endsAt   time.Time
	cols     int
	rows     int
	rec      *recording
	ticketAt time.Time // the ticket is redeemable until here
	attached bool
	released bool
}

// New returns a manager. With Enabled false every Open is refused with hostshell.disabled.
func New(cfg Config) *Manager {
	if cfg.Now == nil {
		cfg.Now = time.Now
	}
	if cfg.Start == nil {
		if cfg.HelperSocket == "" {
			cfg.HelperSocket = DefaultSocket
		}
		cfg.Start = Dial(cfg.HelperSocket)
	}
	if cfg.Idle <= 0 {
		cfg.Idle = IdleLimit
	}
	m := &Manager{cfg: cfg, tickets: ticket.New()}
	m.tickets.SetClock(cfg.Now)
	return m
}

// Enabled reports whether the host shell may be opened at all.
func (m *Manager) Enabled() bool { return m.cfg.Enabled }

// RecordingsPath is the directory of the recordings.
func (m *Manager) RecordingsPath() string { return filepath.Join(m.cfg.Dir, RecordingsDir) }

// Busy reports whether a session is running or reserved (a ticket that can still be redeemed). The API asks before it verifies
// the second signature: a refusal for "busy" must not use up an approval (checkpoint 2, ST-18).
func (m *Manager) Busy() bool {
	m.mu.Lock()
	defer m.mu.Unlock()
	return m.busy(m.cfg.Now())
}

func (m *Manager) busy(now time.Time) bool {
	return m.cur != nil && !m.cur.released && (m.cur.attached || now.Before(m.cur.ticketAt))
}

// Open reserves the single session slot, creates the recording and issues the ticket. actor is the approver name
// (for the recording header).
func (m *Manager) Open(a ops.HostShellOpenArgs, actor string) (ops.HostShellOpenResult, error) {
	if !m.cfg.Enabled {
		return ops.HostShellOpenResult{}, ops.Errorf(ops.CodeHostShellDisabled, "the host shell is switched off on this host (--allow-host-shell)")
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	now := m.cfg.Now()
	if m.busy(now) {
		return ops.HostShellOpenResult{}, ops.Errorf(ops.CodeHostShellBusy, "a host shell session is already open")
	}
	if m.cur != nil && !m.cur.released { // a reservation whose ticket was never used: its recording gets its end line and is closed
		m.cur.released = true
		m.cur.rec.end("ticket_expired", now)
	}
	m.cur = nil
	m.prune(now)
	id, err := newID()
	if err != nil {
		return ops.HostShellOpenResult{}, ops.Errorf(ops.CodeBackend, "no randomness")
	}
	endsAt := now.Add(time.Duration(a.TTLSeconds) * time.Second)
	rec, err := openRecording(m.RecordingsPath(), id, now, map[string]any{"type": "start", "session": id, "approver": actor, "reason": a.Reason, "ttlSeconds": a.TTLSeconds, "endsAt": endsAt.UTC().Format(time.RFC3339)})
	if err != nil {
		return ops.HostShellOpenResult{}, ops.Errorf(ops.CodeBackend, "recording cannot be written: nothing was started")
	}
	t, exp, ok := m.tickets.Issue(ticketKind, id)
	if !ok {
		rec.close()
		return ops.HostShellOpenResult{}, ops.Errorf(ops.CodeBackend, "too many open tickets")
	}
	m.cur = &pending{id: id, reason: a.Reason, actor: actor, endsAt: endsAt, cols: a.Cols, rows: a.Rows, rec: rec, ticketAt: exp}
	return ops.HostShellOpenResult{Ticket: t, ExpiresAt: exp.UTC().Format(time.RFC3339), SessionID: id, EndsAt: endsAt.UTC().Format(time.RFC3339)}, nil
}

// Attach redeems a host shell ticket and starts the shell. ok is false when the ticket is none of ours (the caller then
// tries the cell terminals); a ticket of ours that cannot be served returns an error.
func (m *Manager) Attach(tk string) (sess backend.TerminalSession, lim backend.TerminalLimits, ok bool, err error) {
	v, found := m.tickets.Redeem(ticketKind, tk)
	if !found {
		return nil, backend.TerminalLimits{}, false, nil
	}
	m.mu.Lock()
	cur := m.cur
	if cur == nil || cur.id != v.(string) || cur.attached || cur.released {
		m.mu.Unlock()
		return nil, backend.TerminalLimits{}, true, ops.Errorf(ops.CodeInvalidTransfer, "ticket is not valid")
	}
	cur.attached = true
	m.mu.Unlock()
	now := m.cfg.Now()
	remaining := cur.endsAt.Sub(now)
	if remaining <= 0 {
		m.finish(cur, "max_time", 0, 0, now)
		return nil, backend.TerminalLimits{}, true, ops.Errorf(ops.CodeInvalidTransfer, "ticket is not valid")
	}
	p, perr := m.cfg.Start(cur.cols, cur.rows)
	if perr != nil {
		m.finish(cur, "start_failed", 0, 0, now)
		return nil, backend.TerminalLimits{}, true, ops.Errorf(ops.CodeBackend, "the host shell could not be started")
	}
	s := &session{m: m, p: p, cur: cur, started: now}
	return s, backend.TerminalLimits{MaxDuration: remaining, Idle: m.cfg.Idle}, true, nil
}

// finish releases the slot once and reports the session.
func (m *Manager) finish(cur *pending, reason string, in, out int64, started time.Time) {
	m.mu.Lock()
	if cur.released {
		m.mu.Unlock()
		return
	}
	cur.released = true
	m.mu.Unlock()
	name := cur.rec.name()
	cur.rec.end(reason, m.cfg.Now())
	if m.cfg.OnClose != nil {
		m.cfg.OnClose(Info{ID: cur.id, Actor: cur.actor, Reason: cur.reason, Ended: reason, Started: started, Duration: m.cfg.Now().Sub(started), BytesIn: in, BytesOut: out, Recording: name})
	}
}

// prune removes recordings older than the retention period. Caller holds mu.
func (m *Manager) prune(now time.Time) {
	entries, err := os.ReadDir(m.RecordingsPath())
	if err != nil {
		return
	}
	for _, e := range entries {
		if e.IsDir() || !strings.HasSuffix(e.Name(), ".jsonl") {
			continue
		}
		if info, err := e.Info(); err == nil && now.Sub(info.ModTime()) > Retention {
			_ = os.Remove(filepath.Join(m.RecordingsPath(), e.Name()))
		}
	}
}

// session wraps the PTY: it records every byte and releases the slot when it is closed.
type session struct {
	m       *Manager
	p       Process
	cur     *pending
	started time.Time

	mu      sync.Mutex
	in, out int64
	reason  string
	closed  bool
}

// SetReason lets the terminal pump say why it ends the session (idle, max_time, ...).
func (s *session) SetReason(r string) {
	s.mu.Lock()
	if s.reason == "" {
		s.reason = r
	}
	s.mu.Unlock()
}

func (s *session) Read(b []byte) (int, error) {
	n, err := s.p.Read(b)
	if n > 0 {
		s.mu.Lock()
		s.out += int64(n)
		s.mu.Unlock()
		if rerr := s.cur.rec.data('o', b[:n], s.m.cfg.Now()); rerr != nil {
			s.fail()
			return n, errors.New("recording failed")
		}
	}
	return n, err
}

func (s *session) Write(b []byte) (int, error) {
	if rerr := s.cur.rec.data('i', b, s.m.cfg.Now()); rerr != nil {
		s.fail()
		return 0, errors.New("recording failed")
	}
	s.mu.Lock()
	s.in += int64(len(b))
	s.mu.Unlock()
	return s.p.Write(b)
}

// fail ends the session because the recording is broken: no shell without a record.
func (s *session) fail() {
	s.SetReason("recording_failed")
	_ = s.Close()
}

func (s *session) Resize(cols, rows int) error { return s.p.Resize(cols, rows) }

func (s *session) Close() error {
	s.mu.Lock()
	if s.closed {
		s.mu.Unlock()
		return nil
	}
	s.closed = true
	reason, in, out := s.reason, s.in, s.out
	s.mu.Unlock()
	if reason == "" {
		reason = "closed_by_user"
	}
	err := s.p.Close()
	s.m.finish(s.cur, reason, in, out, s.started)
	return err
}

func newID() (string, error) {
	b := make([]byte, 8)
	if _, err := rand.Read(b); err != nil {
		return "", err
	}
	return "hs_" + hex.EncodeToString(b), nil
}

// recording is the transcript of one session: JSON lines, mode 0600 in a directory of mode 0700.
type recording struct {
	mu   sync.Mutex
	f    *os.File
	file string
	t0   time.Time
	done bool
}

func openRecording(dir, id string, now time.Time, header map[string]any) (*recording, error) {
	if err := os.MkdirAll(dir, 0o700); err != nil {
		return nil, err
	}
	if err := os.Chmod(dir, 0o700); err != nil {
		return nil, err
	}
	name := now.UTC().Format("20060102T150405Z") + "-" + id + ".jsonl"
	f, err := os.OpenFile(filepath.Join(dir, name), os.O_WRONLY|os.O_CREATE|os.O_EXCL|os.O_APPEND, 0o600)
	if err != nil {
		return nil, err
	}
	r := &recording{f: f, file: name, t0: now}
	header["ts"] = now.UTC().Format(time.RFC3339Nano)
	if err := r.line(header); err != nil {
		f.Close()
		return nil, err
	}
	return r, nil
}

func (r *recording) name() string { return r.file }

func (r *recording) line(v map[string]any) error {
	b, err := json.Marshal(v)
	if err != nil {
		return err
	}
	if _, err := r.f.Write(append(b, '\n')); err != nil {
		return err
	}
	return r.f.Sync()
}

// data records bytes: "i" input of the person, "o" output of the shell, with milliseconds since the start.
func (r *recording) data(dir byte, b []byte, now time.Time) error {
	r.mu.Lock()
	defer r.mu.Unlock()
	if r.done {
		return errors.New("recording closed")
	}
	return r.line(map[string]any{"d": string(dir), "ms": now.Sub(r.t0).Milliseconds(), "b": base64.StdEncoding.EncodeToString(b)})
}

func (r *recording) end(reason string, now time.Time) {
	r.mu.Lock()
	defer r.mu.Unlock()
	if r.done {
		return
	}
	r.done = true
	_ = r.line(map[string]any{"type": "end", "reason": reason, "ts": now.UTC().Format(time.RFC3339Nano)})
	_ = r.f.Close()
}

func (r *recording) close() { r.end("aborted", r.t0) }
