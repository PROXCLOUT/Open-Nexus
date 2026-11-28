//go:build !linux

package hostshell

import "errors"

// RunHelper is only implemented on Linux.
func RunHelper() error { return errors.New("host shell helper: linux only") }
