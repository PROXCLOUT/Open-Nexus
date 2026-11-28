package hostshell

// The host shell runs OUTSIDE nexusd's systemd sandbox (ADR-0027, Nachtrag 2026-11-28): nexusd keeps ProtectSystem=strict,
// PrivateTmp, NoNewPrivileges, ... and never forks the shell itself. Instead it connects to a Unix socket owned by systemd
// (opennexus-hostshell.socket, Accept=yes, MaxConnections=1). Every connection starts opennexus-hostshell@<n>.service, an
// UNSANDBOXED unit whose only command is `nexusd hostshell-helper`: it allocates the PTY and starts the root login shell
// (pty_linux.go). nexusd only brokers the byte stream and keeps the recording.
//
// Wire format nexusd -> helper (frames): 1 byte type, 4 byte big-endian payload length, payload.
//
//	'r'  4 bytes: cols uint16, rows uint16 (the first frame must be 'r'; later ones resize the window)
//	'd'  keystrokes of the person (written to the PTY)
//
// helper -> nexusd: the raw output of the PTY; the helper closes the connection when the shell ended.

import (
	"bufio"
	"encoding/binary"
	"errors"
	"fmt"
	"io"
	"net"
	"sync"
	"time"
)

// DefaultSocket is the socket of opennexus-hostshell.socket.
const DefaultSocket = "/run/opennexus/hostshell.sock"

const (
	frameData   = 'd'
	frameResize = 'r'
	maxFrame    = 64 * 1024
)

// Dial returns a StartFunc that asks the helper behind sock for a shell (this is what nexusd uses).
func Dial(sock string) StartFunc {
	return func(cols, rows int) (Process, error) {
		c, err := net.DialTimeout("unix", sock, 5*time.Second)
		if err != nil {
			return nil, fmt.Errorf("host shell helper not reachable: %w", err)
		}
		p := &remote{c: c}
		if err := p.Resize(cols, rows); err != nil {
			c.Close()
			return nil, err
		}
		return p, nil
	}
}

type remote struct {
	mu sync.Mutex
	c  net.Conn
}

func (r *remote) frame(t byte, payload []byte) error {
	hdr := make([]byte, 5, 5+len(payload))
	hdr[0] = t
	binary.BigEndian.PutUint32(hdr[1:], uint32(len(payload)))
	r.mu.Lock()
	defer r.mu.Unlock()
	_, err := r.c.Write(append(hdr, payload...))
	return err
}

func (r *remote) Read(b []byte) (int, error) { return r.c.Read(b) }

func (r *remote) Write(b []byte) (int, error) {
	for off := 0; off < len(b); off += maxFrame {
		end := off + maxFrame
		if end > len(b) {
			end = len(b)
		}
		if err := r.frame(frameData, b[off:end]); err != nil {
			return off, err
		}
	}
	return len(b), nil
}

func (r *remote) Resize(cols, rows int) error {
	if cols < 1 || cols > 1000 || rows < 1 || rows > 1000 {
		return errors.New("window size out of range")
	}
	var p [4]byte
	binary.BigEndian.PutUint16(p[:2], uint16(cols))
	binary.BigEndian.PutUint16(p[2:], uint16(rows))
	return r.frame(frameResize, p[:])
}

// Close hangs up: the helper then ends the shell (and systemd kills the whole unit as a backstop).
func (r *remote) Close() error { return r.c.Close() }

// PeerCheck verifies who is on the other end of an accepted connection.
type PeerCheck func(net.Conn) error

// Serve is the helper side: one connection, one shell. start is the PTY starter (Start in production).
func Serve(conn net.Conn, start StartFunc, check PeerCheck) error {
	defer conn.Close()
	if check != nil {
		if err := check(conn); err != nil {
			return err
		}
	}
	br := bufio.NewReader(conn)
	t, payload, err := readFrame(br)
	if err != nil {
		return err
	}
	cols, rows, err := parseResize(t, payload)
	if err != nil {
		return err
	}
	p, err := start(cols, rows)
	if err != nil {
		return err
	}
	defer p.Close()
	done := make(chan struct{})
	go func() { // shell output -> nexusd; ends when the shell exits
		defer close(done)
		_, _ = io.Copy(conn, p)
		if u, ok := conn.(*net.UnixConn); ok {
			_ = u.CloseWrite()
		}
	}()
	in := make(chan error, 1)
	go func() { // nexusd -> PTY
		for {
			t, payload, err := readFrame(br)
			if err != nil {
				in <- err
				return
			}
			switch t {
			case frameData:
				if _, err := p.Write(payload); err != nil {
					in <- err
					return
				}
			case frameResize:
				c, r, err := parseResize(t, payload)
				if err != nil {
					in <- err
					return
				}
				_ = p.Resize(c, r)
			default:
				in <- fmt.Errorf("unknown frame %q", t)
				return
			}
		}
	}()
	select {
	case <-done:
	case <-in:
	}
	return nil
}

func parseResize(t byte, p []byte) (cols, rows int, err error) {
	if t != frameResize || len(p) != 4 {
		return 0, 0, errors.New("first frame must be a window size")
	}
	cols, rows = int(binary.BigEndian.Uint16(p[:2])), int(binary.BigEndian.Uint16(p[2:]))
	if cols < 1 || cols > 1000 || rows < 1 || rows > 1000 {
		return 0, 0, errors.New("window size out of range")
	}
	return cols, rows, nil
}

func readFrame(br *bufio.Reader) (byte, []byte, error) {
	var hdr [5]byte
	if _, err := io.ReadFull(br, hdr[:]); err != nil {
		return 0, nil, err
	}
	n := binary.BigEndian.Uint32(hdr[1:])
	if n > maxFrame {
		return 0, nil, errors.New("frame too large")
	}
	buf := make([]byte, n)
	if _, err := io.ReadFull(br, buf); err != nil {
		return 0, nil, err
	}
	return hdr[0], buf, nil
}
