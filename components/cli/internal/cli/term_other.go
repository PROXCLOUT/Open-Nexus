//go:build !(linux || darwin || freebsd)

package cli

import (
	"errors"
	"os"
)

var errNoTermios = errors.New("terminal control not supported")

func isTerminal(fd uintptr) bool {
	fi, err := os.NewFile(fd, "").Stat()
	return err == nil && fi.Mode()&os.ModeCharDevice != 0
}

func withoutEcho(fd uintptr, fn func() error) error { return errNoTermios }
