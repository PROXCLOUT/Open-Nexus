package hostexec

import (
	"context"
	"strings"
)

// Fake records allowlisted calls instead of running them (tests, dry runs).
type Fake struct {
	Calls []string
	Stdin [][]byte
	Err   error
	// Out maps "<bin> <args>" to the stdout of a read-only call (tests).
	Out map[string]string
	// Restic records the restic calls; Script answers them (nil: empty success).
	Restic []ResticCall
	Script func(args []string) ([]byte, error)
}

// Run implements Runner after the same allowlist check as Exec.
func (f *Fake) Run(_ context.Context, bin string, args []string, stdin []byte) ([]byte, error) {
	if err := Check(bin, args); err != nil {
		return nil, err
	}
	f.Calls = append(f.Calls, bin+" "+strings.Join(args, " "))
	f.Stdin = append(f.Stdin, stdin)
	if o, ok := f.Out[bin+" "+strings.Join(args, " ")]; ok {
		return []byte(o), f.Err
	}
	return nil, f.Err
}
