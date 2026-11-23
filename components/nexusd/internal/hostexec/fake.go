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
}

// Run implements Runner after the same allowlist check as Exec.
func (f *Fake) Run(_ context.Context, bin string, args []string, stdin []byte) ([]byte, error) {
	if err := Check(bin, args); err != nil {
		return nil, err
	}
	f.Calls = append(f.Calls, bin+" "+strings.Join(args, " "))
	f.Stdin = append(f.Stdin, stdin)
	return nil, f.Err
}
