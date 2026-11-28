//go:build linux

package hostshell

import (
	"errors"
	"fmt"
	"net"
	"os"
	"strconv"
	"strings"
	"syscall"
)

// RunHelper is `nexusd hostshell-helper`: started by opennexus-hostshell@.service with the accepted connection on fd 0
// (StandardInput=socket). It serves exactly that connection and only for the nexusd binary itself running as root.
func RunHelper() error {
	c, err := net.FileConn(os.Stdin)
	if err != nil {
		return fmt.Errorf("stdin is not a socket (this command is started by opennexus-hostshell@.service): %w", err)
	}
	self, err := os.Readlink("/proc/self/exe")
	if err != nil {
		return err
	}
	return Serve(c, Start, PeerIsExecutable(self))
}

// PeerIsExecutable accepts only a peer with uid 0 whose executable is exe (a deleted-and-replaced nexusd binary,
// "... (deleted)", still counts: nexusd may have been updated while it runs).
func PeerIsExecutable(exe string) PeerCheck {
	return func(c net.Conn) error {
		uc, ok := c.(*net.UnixConn)
		if !ok {
			return errors.New("not a unix socket")
		}
		raw, err := uc.SyscallConn()
		if err != nil {
			return err
		}
		var cred *syscall.Ucred
		var serr error
		if err := raw.Control(func(fd uintptr) {
			cred, serr = syscall.GetsockoptUcred(int(fd), syscall.SOL_SOCKET, syscall.SO_PEERCRED)
		}); err != nil {
			return err
		}
		if serr != nil {
			return serr
		}
		if cred.Uid != 0 {
			return fmt.Errorf("peer uid %d is not root", cred.Uid)
		}
		got, err := os.Readlink("/proc/" + strconv.Itoa(int(cred.Pid)) + "/exe")
		if err != nil {
			return fmt.Errorf("peer executable unknown: %w", err)
		}
		if strings.TrimSuffix(got, " (deleted)") != strings.TrimSuffix(exe, " (deleted)") {
			return fmt.Errorf("peer %s is not %s", got, exe)
		}
		return nil
	}
}
