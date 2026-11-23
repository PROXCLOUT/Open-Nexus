//go:build linux || darwin || freebsd

package cli

import (
	"syscall"
	"unsafe"
)

func ioctl(fd, req uintptr, t *syscall.Termios) error {
	_, _, e := syscall.Syscall(syscall.SYS_IOCTL, fd, req, uintptr(unsafe.Pointer(t)))
	if e != 0 {
		return e
	}
	return nil
}

func isTerminal(fd uintptr) bool {
	var t syscall.Termios
	return ioctl(fd, ioctlGet, &t) == nil
}

// withoutEcho runs fn with terminal echo disabled and restores the state.
func withoutEcho(fd uintptr, fn func() error) error {
	var old syscall.Termios
	if err := ioctl(fd, ioctlGet, &old); err != nil {
		return err
	}
	noEcho := old
	noEcho.Lflag &^= syscall.ECHO
	if err := ioctl(fd, ioctlSet, &noEcho); err != nil {
		return err
	}
	defer ioctl(fd, ioctlSet, &old) //nolint:errcheck
	return fn()
}
