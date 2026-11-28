package hostshell

import (
	"errors"
	"io"
	"net"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"testing"
	"time"
)

// echoProc is a fake PTY: everything written comes back upper-cased; Resize is remembered.
type echoProc struct {
	mu         sync.Mutex
	out        chan []byte
	closed     chan struct{}
	once       sync.Once
	cols, rows int
}

func newEcho(c, r int) *echoProc {
	return &echoProc{out: make(chan []byte, 16), closed: make(chan struct{}), cols: c, rows: r}
}
func (e *echoProc) Read(b []byte) (int, error) {
	select {
	case d := <-e.out:
		return copy(b, d), nil
	case <-e.closed:
		return 0, io.EOF
	}
}
func (e *echoProc) Write(b []byte) (int, error) {
	e.out <- []byte(strings.ToUpper(string(b)))
	return len(b), nil
}
func (e *echoProc) Resize(c, r int) error {
	e.mu.Lock()
	e.cols, e.rows = c, r
	e.mu.Unlock()
	return nil
}
func (e *echoProc) Close() error { e.once.Do(func() { close(e.closed) }); return nil }

// serveOn starts a helper on a Unix socket in a temp dir (what systemd's Accept=yes socket does) and returns its path.
func serveOn(t *testing.T, start StartFunc, check PeerCheck) string {
	t.Helper()
	sock := filepath.Join(t.TempDir(), "hs.sock")
	l, err := net.Listen("unix", sock)
	if err != nil {
		t.Skipf("no unix sockets here: %v", err)
	}
	t.Cleanup(func() { l.Close() })
	go func() {
		for {
			c, err := l.Accept()
			if err != nil {
				return
			}
			go func() { _ = Serve(c, start, check) }()
		}
	}()
	return sock
}

func readUntil(t *testing.T, p Process, want string) {
	t.Helper()
	got := make(chan string, 1)
	go func() {
		var all strings.Builder
		buf := make([]byte, 1024)
		for {
			n, err := p.Read(buf)
			all.Write(buf[:n])
			if strings.Contains(all.String(), want) || err != nil {
				got <- all.String()
				return
			}
		}
	}()
	select {
	case s := <-got:
		if !strings.Contains(s, want) {
			t.Fatalf("want %q, got %q", want, s)
		}
	case <-time.After(5 * time.Second):
		t.Fatal("timeout")
	}
}

// nexusd side (Dial) against the helper side (Serve): input frames reach the PTY, output returns, resize is passed on,
// the first frame carries the window size - without systemd and without a real shell.
func TestDialServeRoundTrip(t *testing.T) {
	var proc *echoProc
	var mu sync.Mutex
	sock := serveOn(t, func(c, r int) (Process, error) {
		mu.Lock()
		defer mu.Unlock()
		proc = newEcho(c, r)
		return proc, nil
	}, nil)
	p, err := Dial(sock)(100, 40)
	if err != nil {
		t.Fatal(err)
	}
	defer p.Close()
	if _, err := p.Write([]byte("hallo")); err != nil {
		t.Fatal(err)
	}
	readUntil(t, p, "HALLO")
	if err := p.Resize(132, 50); err != nil {
		t.Fatal(err)
	}
	deadline := time.Now().Add(3 * time.Second)
	for {
		mu.Lock()
		pr := proc
		mu.Unlock()
		pr.mu.Lock()
		c, r := pr.cols, pr.rows
		pr.mu.Unlock()
		if c == 132 && r == 50 {
			break
		}
		if time.Now().After(deadline) {
			t.Fatalf("resize not delivered: %dx%d", c, r)
		}
		time.Sleep(10 * time.Millisecond)
	}
}

func TestInitialSizeReachesTheStarter(t *testing.T) {
	got := make(chan [2]int, 1)
	sock := serveOn(t, func(c, r int) (Process, error) { got <- [2]int{c, r}; return newEcho(c, r), nil }, nil)
	p, err := Dial(sock)(91, 33)
	if err != nil {
		t.Fatal(err)
	}
	defer p.Close()
	select {
	case v := <-got:
		if v != [2]int{91, 33} {
			t.Errorf("%v", v)
		}
	case <-time.After(3 * time.Second):
		t.Fatal("starter not called")
	}
}

// nexusd hangs up: the helper ends the shell (no orphan PTY).
func TestHangUpEndsTheShell(t *testing.T) {
	procs := make(chan *echoProc, 1)
	sock := serveOn(t, func(c, r int) (Process, error) { e := newEcho(c, r); procs <- e; return e, nil }, nil)
	p, err := Dial(sock)(80, 24)
	if err != nil {
		t.Fatal(err)
	}
	e := <-procs
	p.Close()
	select {
	case <-e.closed:
	case <-time.After(3 * time.Second):
		t.Fatal("shell still running after hang-up")
	}
}

// The shell exits: nexusd sees EOF.
func TestShellExitIsEOF(t *testing.T) {
	procs := make(chan *echoProc, 1)
	sock := serveOn(t, func(c, r int) (Process, error) { e := newEcho(c, r); procs <- e; return e, nil }, nil)
	p, err := Dial(sock)(80, 24)
	if err != nil {
		t.Fatal(err)
	}
	defer p.Close()
	(<-procs).Close()
	buf := make([]byte, 16)
	done := make(chan error, 1)
	go func() { _, err := p.Read(buf); done <- err }()
	select {
	case err := <-done:
		if err != io.EOF {
			t.Errorf("want EOF, got %v", err)
		}
	case <-time.After(3 * time.Second):
		t.Fatal("no EOF")
	}
}

// A refused peer never gets a shell: the starter is not called.
func TestPeerCheckRefusalStartsNothing(t *testing.T) {
	started := make(chan struct{}, 1)
	sock := serveOn(t, func(c, r int) (Process, error) { started <- struct{}{}; return newEcho(c, r), nil },
		func(net.Conn) error { return errors.New("not nexusd") })
	// The helper hangs up at once. Depending on who is faster, nexusd notices when it sends the window size (Dial fails with a
	// broken pipe) or at the first read: both are "no shell" (the test was flaky while it accepted only the second).
	if p, err := Dial(sock)(80, 24); err == nil {
		defer p.Close()
		buf := make([]byte, 8)
		_ = p.(*remote).c.SetReadDeadline(time.Now().Add(3 * time.Second))
		if _, err := p.Read(buf); err == nil {
			t.Fatal("expected the helper to hang up")
		}
	}
	time.Sleep(50 * time.Millisecond) // a wrongly started shell would have announced itself by now
	select {
	case <-started:
		t.Fatal("shell started for a refused peer")
	default:
	}
}

// Garbage instead of a window-size frame: no shell.
func TestFirstFrameMustBeResize(t *testing.T) {
	started := make(chan struct{}, 1)
	sock := serveOn(t, func(c, r int) (Process, error) { started <- struct{}{}; return newEcho(c, r), nil }, nil)
	c, err := net.Dial("unix", sock)
	if err != nil {
		t.Fatal(err)
	}
	defer c.Close()
	_, _ = c.Write([]byte{'d', 0, 0, 0, 2, 'l', 's'})
	_ = c.SetReadDeadline(time.Now().Add(3 * time.Second))
	if _, err := c.Read(make([]byte, 4)); err == nil {
		t.Fatal("expected hang-up")
	}
	select {
	case <-started:
		t.Fatal("started without a window size")
	default:
	}
}

func TestDialWithoutHelperFails(t *testing.T) {
	if _, err := Dial(filepath.Join(t.TempDir(), "missing.sock"))(80, 24); err == nil {
		t.Fatal("expected an error: helper unit not running (switch off / socket missing)")
	}
}

// Only the nexusd binary itself running as root passes the real peer check.
func TestPeerIsExecutable(t *testing.T) {
	self, err := os.Readlink("/proc/self/exe")
	if err != nil {
		t.Skip("no /proc")
	}
	sock := filepath.Join(t.TempDir(), "p.sock")
	l, err := net.Listen("unix", sock)
	if err != nil {
		t.Skip("no unix sockets")
	}
	defer l.Close()
	res := make(chan error, 2)
	go func() {
		for i := 0; i < 2; i++ {
			c, err := l.Accept()
			if err != nil {
				return
			}
			if i == 0 {
				res <- PeerIsExecutable(self)(c)
			} else {
				res <- PeerIsExecutable("/usr/bin/definitely-not-me")(c)
			}
			c.Close()
		}
	}()
	for i := 0; i < 2; i++ {
		c, err := net.Dial("unix", sock)
		if err != nil {
			t.Fatal(err)
		}
		err = <-res
		c.Close()
		if i == 0 && os.Getuid() == 0 && err != nil {
			t.Errorf("own binary as root refused: %v", err)
		}
		if i == 0 && os.Getuid() != 0 && err == nil {
			t.Error("non-root peer accepted")
		}
		if i == 1 && err == nil {
			t.Error("foreign executable accepted")
		}
	}
}
