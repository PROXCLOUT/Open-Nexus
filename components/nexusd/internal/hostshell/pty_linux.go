//go:build linux

package hostshell

import (
	"io"
	"os"
	"os/exec"
	"syscall"
	"time"
	"unsafe"
)

// This file is the ONLY place of nexusd that starts a process with a shell name (internal/nosh: TestHostShellIsNarrow).
// The argument vector and the environment are literals; nothing of the caller reaches them. nexusd runs as root on the
// host, so the shell is root's login shell (that is the point of the break-glass terminal, ADR-0027).
const (
	hostShell = "/bin/bash"
	hostHome  = "/root"
)

type ptyProcess struct {
	master *os.File
	cmd    *exec.Cmd
	done   chan struct{}
}

// Start opens a PTY and runs the login shell on it.
func Start(cols, rows int) (Process, error) {
	master, err := os.OpenFile("/dev/ptmx", os.O_RDWR|syscall.O_NOCTTY, 0)
	if err != nil {
		return nil, err
	}
	fail := func(e error) (Process, error) { master.Close(); return nil, e }
	var unlock int32
	if err := ioctl(master.Fd(), syscall.TIOCSPTLCK, uintptr(unsafe.Pointer(&unlock))); err != nil {
		return fail(err)
	}
	var n uint32
	if err := ioctl(master.Fd(), syscall.TIOCGPTN, uintptr(unsafe.Pointer(&n))); err != nil {
		return fail(err)
	}
	slave, err := os.OpenFile("/dev/pts/"+itoa(int(n)), os.O_RDWR|syscall.O_NOCTTY, 0)
	if err != nil {
		return fail(err)
	}
	defer slave.Close()
	if err := setSize(master, cols, rows); err != nil {
		return fail(err)
	}
	cmd := exec.Command(hostShell, "-l")
	cmd.Dir = hostHome
	cmd.Env = []string{"TERM=xterm-256color", "HOME=" + hostHome, "USER=root", "LOGNAME=root", "SHELL=" + hostShell, "LANG=C.UTF-8",
		"PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"}
	cmd.Stdin, cmd.Stdout, cmd.Stderr = slave, slave, slave
	cmd.SysProcAttr = &syscall.SysProcAttr{Setsid: true, Setctty: true, Ctty: 0}
	if err := cmd.Start(); err != nil {
		return fail(err)
	}
	p := &ptyProcess{master: master, cmd: cmd, done: make(chan struct{})}
	go func() { _ = cmd.Wait(); close(p.done) }()
	return p, nil
}

func (p *ptyProcess) Read(b []byte) (int, error) {
	n, err := p.master.Read(b)
	if err != nil && n == 0 { // EIO on Linux when the shell has exited
		return 0, io.EOF
	}
	return n, nil
}

func (p *ptyProcess) Write(b []byte) (int, error) { return p.master.Write(b) }

func (p *ptyProcess) Resize(cols, rows int) error { return setSize(p.master, cols, rows) }

// Close hangs up the shell and, if it does not leave within two seconds, kills its whole session.
func (p *ptyProcess) Close() error {
	pid := p.cmd.Process.Pid
	_ = syscall.Kill(-pid, syscall.SIGHUP)
	_ = p.master.Close()
	select {
	case <-p.done:
	case <-time.After(2 * time.Second):
		_ = syscall.Kill(-pid, syscall.SIGKILL)
		<-p.done
	}
	return nil
}

func setSize(f *os.File, cols, rows int) error {
	ws := struct{ Row, Col, X, Y uint16 }{uint16(rows), uint16(cols), 0, 0}
	return ioctl(f.Fd(), syscall.TIOCSWINSZ, uintptr(unsafe.Pointer(&ws)))
}

func ioctl(fd, req, arg uintptr) error {
	if _, _, e := syscall.Syscall(syscall.SYS_IOCTL, fd, req, arg); e != 0 {
		return e
	}
	return nil
}

func itoa(n int) string {
	if n == 0 {
		return "0"
	}
	var b [12]byte
	i := len(b)
	for n > 0 {
		i--
		b[i] = byte('0' + n%10)
		n /= 10
	}
	return string(b[i:])
}
