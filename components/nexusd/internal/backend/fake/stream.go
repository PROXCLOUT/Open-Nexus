package fake

import (
	"context"
	"io"
	"os"
	"path"
	"path/filepath"
	"sort"
	"strings"
	"sync"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/backend"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ticket"
)

// Streams of the fake: a simulated shell for the terminal and real files of the sandbox for download and upload
// (so the browser path can be exercised end to end in development). Tickets are single-use and live 60 s.

type terminalTicket struct {
	cell, prompt string
	root         string
	cols, rows   int
	limits       backend.TerminalLimits
}

type downloadTicket struct {
	abs, name string
	size      int64
}

type uploadTicket struct {
	dir, name string
	max       int64
	overwrite bool
}

func (b *Backend) store() *ticket.Store {
	b.streamsOnce.Do(func() { b.tickets = ticket.New() })
	return b.tickets
}

func badTicket() error {
	return ops.Errorf(ops.CodeInvalidTransfer, "invalid or used ticket")
}

func (b *Backend) issue(kind string, data any) (string, string, error) {
	t, exp, ok := b.store().Issue(kind, data)
	if !ok {
		return "", "", ops.Errorf(ops.CodeBackend, "too many open stream tickets")
	}
	return t, exp.UTC().Format(time.RFC3339), nil
}

// TerminalOpen issues a ticket for a simulated shell in the sandbox of the cell.
func (b *Backend) TerminalOpen(_ context.Context, a ops.TerminalOpenArgs) (ops.TicketResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	root, err := b.filesRoot(a.FilesBase)
	if err != nil {
		return ops.TicketResult{}, err
	}
	who := a.Cell
	if a.Service != nil {
		who += "/" + *a.Service
	}
	t, exp, err := b.issue("terminal", terminalTicket{cell: a.Cell, prompt: "project@" + who + ":~$ ", root: root, cols: a.Cols, rows: a.Rows,
		limits: backend.TerminalLimits{MaxDuration: time.Duration(a.MaxMinutes) * time.Minute, Idle: time.Duration(a.IdleMinutes) * time.Minute}})
	return ops.TicketResult{Ticket: t, ExpiresAt: exp}, err
}

// TerminalAttach redeems the ticket and starts the simulated shell.
func (b *Backend) TerminalAttach(_ context.Context, tk string) (backend.TerminalSession, backend.TerminalLimits, error) {
	v, ok := b.store().Redeem("terminal", tk)
	if !ok {
		return nil, backend.TerminalLimits{}, badTicket()
	}
	t := v.(terminalTicket)
	s := newFakeShell(t)
	return s, t.limits, nil
}

// fakeShell understands echo, pwd, ls, whoami, help and exit; everything else is "command not found". It exists so
// that the web terminal can be developed without a cell.
type fakeShell struct {
	t       terminalTicket
	out     chan []byte
	mu      sync.Mutex
	line    []byte
	closed  bool
	closeCh chan struct{}
	pending []byte
}

func newFakeShell(t terminalTicket) *fakeShell {
	s := &fakeShell{t: t, out: make(chan []byte, 64), closeCh: make(chan struct{})}
	s.send("OpenNexus Entwicklungs-Terminal (simuliert, keine echte Shell)\r\n" + t.prompt)
	return s
}

func (s *fakeShell) send(text string) {
	select {
	case s.out <- []byte(text):
	case <-s.closeCh:
	}
}

// Read returns simulated output; io.EOF after exit or Close.
func (s *fakeShell) Read(p []byte) (int, error) {
	s.mu.Lock()
	if len(s.pending) > 0 {
		n := copy(p, s.pending)
		s.pending = s.pending[n:]
		s.mu.Unlock()
		return n, nil
	}
	s.mu.Unlock()
	select {
	case data := <-s.out:
		n := copy(p, data)
		if n < len(data) {
			s.mu.Lock()
			s.pending = append(s.pending, data[n:]...)
			s.mu.Unlock()
		}
		return n, nil
	case <-s.closeCh:
		return 0, io.EOF
	}
}

// Write takes keystrokes: echo, line editing (backspace) and commands at Enter.
func (s *fakeShell) Write(p []byte) (int, error) {
	for _, c := range p {
		switch c {
		case '\r', '\n':
			cmd := strings.TrimSpace(string(s.line))
			s.line = s.line[:0]
			s.send("\r\n")
			if s.run(cmd) {
				return len(p), nil
			}
			s.send(s.t.prompt)
		case 0x7f, 0x08:
			if len(s.line) > 0 {
				s.line = s.line[:len(s.line)-1]
				s.send("\b \b")
			}
		default:
			if c >= 0x20 {
				s.line = append(s.line, c)
				s.send(string([]byte{c}))
			}
		}
	}
	return len(p), nil
}

// run executes a simulated command; true means the shell ended.
func (s *fakeShell) run(cmd string) bool {
	name, rest, _ := strings.Cut(cmd, " ")
	switch name {
	case "":
	case "exit", "logout":
		s.send("logout\r\n")
		_ = s.Close()
		return true
	case "echo":
		s.send(rest + "\r\n")
	case "pwd":
		s.send("/srv/project\r\n")
	case "whoami":
		s.send("project\r\n")
	case "ls":
		entries, _ := os.ReadDir(s.t.root)
		names := make([]string, 0, len(entries))
		for _, e := range entries {
			names = append(names, e.Name())
		}
		sort.Strings(names)
		s.send(strings.Join(names, "  ") + "\r\n")
	case "help":
		s.send("echo pwd whoami ls exit\r\n")
	default:
		s.send(name + ": command not found\r\n")
	}
	return false
}

// Resize records the size (nothing to resize).
func (s *fakeShell) Resize(cols, rows int) error {
	s.t.cols, s.t.rows = cols, rows
	return nil
}

// Close ends the shell.
func (s *fakeShell) Close() error {
	s.mu.Lock()
	defer s.mu.Unlock()
	if !s.closed {
		s.closed = true
		close(s.closeCh)
	}
	return nil
}

// FilesDownloadPrepare issues a ticket for one file of the sandbox.
func (b *Backend) FilesDownloadPrepare(_ context.Context, a ops.FilesDownloadPrepareArgs) (ops.FilesDownloadPrepareResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	root, err := b.filesRoot(a.FilesBase)
	if err != nil {
		return ops.FilesDownloadPrepareResult{}, err
	}
	abs, err := resolve(root, a.Path)
	if err != nil {
		return ops.FilesDownloadPrepareResult{}, err
	}
	fi, err := b.lstat(abs, a.Path)
	if err != nil {
		return ops.FilesDownloadPrepareResult{}, err
	}
	if !fi.Mode().IsRegular() {
		return ops.FilesDownloadPrepareResult{}, ops.Errorf(ops.CodeArgsInvalid, "'%s' is not a regular file (pack directories with files.compress)", a.Path)
	}
	if fi.Size() > a.MaxBytes {
		return ops.FilesDownloadPrepareResult{}, ops.Errorf(ops.CodeFilesTooLarge, "'%s' is larger than %d bytes", a.Path, a.MaxBytes)
	}
	t, exp, err := b.issue("download", downloadTicket{abs: abs, name: path.Base(a.Path), size: fi.Size()})
	return ops.FilesDownloadPrepareResult{Ticket: t, Size: fi.Size(), ExpiresAt: exp}, err
}

// FileDownload redeems the ticket and opens the file.
func (b *Backend) FileDownload(_ context.Context, tk string) (backend.Download, error) {
	v, ok := b.store().Redeem("download", tk)
	if !ok {
		return backend.Download{}, badTicket()
	}
	t := v.(downloadTicket)
	f, err := os.Open(t.abs)
	if err != nil {
		return backend.Download{}, ops.Errorf(ops.CodeFilesNotFound, "the file is gone")
	}
	fi, err := f.Stat()
	if err != nil {
		f.Close()
		return backend.Download{}, ops.Errorf(ops.CodeBackend, "%v", err)
	}
	return backend.Download{Body: f, Size: fi.Size(), Name: t.name}, nil
}

// FilesUploadPrepare issues a ticket for one new file in a directory of the sandbox.
func (b *Backend) FilesUploadPrepare(_ context.Context, a ops.FilesUploadPrepareArgs) (ops.TicketResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	root, err := b.filesRoot(a.FilesBase)
	if err != nil {
		return ops.TicketResult{}, err
	}
	dir, err := resolve(root, a.Dir)
	if err != nil {
		return ops.TicketResult{}, err
	}
	if di, err := os.Stat(dir); err != nil || !di.IsDir() {
		return ops.TicketResult{}, notFound(a.Dir)
	}
	if ops.DeniedFilePath(path.Join(a.Dir, a.Name)) {
		return ops.TicketResult{}, ops.Errorf(ops.CodeFilesPathDenied, "path is not reachable")
	}
	target := filepath.Join(dir, a.Name)
	if fi, err := os.Lstat(target); err == nil {
		if fi.IsDir() {
			return ops.TicketResult{}, ops.Errorf(ops.CodeFilesExists, "'%s' is a directory", a.Name)
		}
		if !a.Overwrite {
			return ops.TicketResult{}, ops.Errorf(ops.CodeFilesExists, "'%s' already exists", a.Name)
		}
	}
	t, exp, err := b.issue("upload", uploadTicket{dir: dir, name: a.Name, max: a.MaxBytes, overwrite: a.Overwrite})
	return ops.TicketResult{Ticket: t, ExpiresAt: exp}, err
}

// FileUpload redeems the ticket and stores the body (temporary file, then atomic rename); a body over the limit is
// refused and nothing is left behind.
func (b *Backend) FileUpload(_ context.Context, tk string, body io.Reader) (int64, error) {
	v, ok := b.store().Redeem("upload", tk)
	if !ok {
		return 0, badTicket()
	}
	t := v.(uploadTicket)
	tmp, err := os.CreateTemp(t.dir, ".upload-*")
	if err != nil {
		return 0, ops.Errorf(ops.CodeBackend, "%v", err)
	}
	defer os.Remove(tmp.Name())
	n, err := io.Copy(tmp, io.LimitReader(body, t.max+1))
	if cerr := tmp.Close(); err == nil {
		err = cerr
	}
	if err != nil {
		return 0, ops.Errorf(ops.CodeBackend, "upload interrupted: %v", err)
	}
	if n > t.max {
		return 0, ops.Errorf(ops.CodeFilesTooLarge, "the file is larger than %d bytes", t.max)
	}
	target := filepath.Join(t.dir, t.name)
	if !t.overwrite {
		if _, err := os.Lstat(target); err == nil {
			return 0, ops.Errorf(ops.CodeFilesExists, "'%s' already exists", t.name)
		}
	}
	if err := os.Chmod(tmp.Name(), 0o640); err != nil {
		return 0, ops.Errorf(ops.CodeBackend, "%v", err)
	}
	if err := os.Rename(tmp.Name(), target); err != nil {
		return 0, ops.Errorf(ops.CodeBackend, "%v", err)
	}
	return n, nil
}
