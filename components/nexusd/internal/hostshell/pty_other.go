//go:build !linux

package hostshell

import "errors"

// Start is only implemented on Linux (nexusd runs on Debian hosts).
func Start(cols, rows int) (Process, error) { return nil, errors.New("host shell: linux only") }
