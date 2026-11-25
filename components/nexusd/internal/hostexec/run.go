package hostexec

import (
	"bytes"
	"context"
	"fmt"
	"os/exec"
	"time"
)

// Exec is the real Runner.
type Exec struct{}

// Run checks the allowlist and runs the binary without a shell, with a fixed
// environment and a 30 s limit.
func (Exec) Run(ctx context.Context, bin string, args []string, stdin []byte) ([]byte, error) {
	if err := Check(bin, args); err != nil {
		return nil, err
	}
	limit := 30 * time.Second
	if bin == Sysupdate {
		limit = 30 * time.Minute // downloads the next /usr image
	}
	ctx, cancel := context.WithTimeout(ctx, limit)
	defer cancel()
	cmd := exec.CommandContext(ctx, bin, args...)
	cmd.Env = []string{"PATH=/usr/sbin:/usr/bin:/sbin:/bin", "LC_ALL=C"}
	if stdin != nil {
		cmd.Stdin = bytes.NewReader(stdin)
	}
	var out, errb bytes.Buffer
	cmd.Stdout, cmd.Stderr = &out, &errb
	if err := cmd.Run(); err != nil {
		return out.Bytes(), fmt.Errorf("%s: %w: %s", bin, err, bytes.TrimSpace(errb.Bytes()))
	}
	return out.Bytes(), nil
}
