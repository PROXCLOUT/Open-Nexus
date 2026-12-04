package hostexec

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"os"
	"os/exec"
	"time"
)

// Exec is the real Runner.
type Exec struct{}

// exitCode carries the exit status of a failed process (restic uses it: 3 = some files unreadable).
type exitCode struct {
	code int
	err  error
}

func (e *exitCode) Error() string { return e.err.Error() }
func (e *exitCode) Unwrap() error { return e.err }

// Run checks the allowlist and runs the binary without a shell, with a fixed
// environment and a 30 s limit.
func (e Exec) Run(ctx context.Context, bin string, args []string, stdin []byte) ([]byte, error) {
	out, stderr, err := e.start(ctx, bin, args, stdin, nil, 0)
	if err != nil {
		return out, fmt.Errorf("%s: %w: %s", bin, err, bytes.TrimSpace(stderr))
	}
	return out, nil
}

// start is the only place that starts a process. env are extra variables (restic credentials, checked by
// checkEnv); limit 0 = the default of the binary.
func (Exec) start(ctx context.Context, bin string, args []string, stdin []byte, env []string, limit time.Duration) ([]byte, []byte, error) {
	if err := Check(bin, args); err != nil {
		return nil, nil, err
	}
	if len(env) > 0 {
		if bin != Restic {
			return nil, nil, fmt.Errorf("%w: environment only for restic", ErrNotAllowed)
		}
		if err := checkEnv(env); err != nil {
			return nil, nil, err
		}
	}
	if limit == 0 {
		limit = 30 * time.Second
		if bin == SSHKeyscan {
			limit = 15 * time.Second
		}
		if bin == Sysupdate {
			limit = 30 * time.Minute // downloads the next /usr image
		}
	}
	var cancel context.CancelFunc
	if IsInstallerScript(bin) {
		// No inner timeout: the transient unit has RuntimeMaxSec and systemd kills its whole cgroup, children included.
		ctx, cancel = context.WithCancel(ctx)
		env = append(env, "HOME=/root") // install.sh (git, go caches) needs it; the fixed environment has none
	} else {
		ctx, cancel = context.WithTimeout(ctx, limit)
	}
	defer cancel()
	name, argv := bin, args
	if IsInstallerScript(bin) {
		// /run is mounted noexec on Debian: exec of /run/opennexus-update/install.sh fails with "permission denied" (found on the
		// first real panel update, 0.1.19 -> 0.1.20). bash reads the verified copy as its script instead; bin stays $0.
		name, argv = Bash, append([]string{bin}, args...)
	}
	cmd := exec.CommandContext(ctx, name, argv...)
	cmd.Env = append([]string{"PATH=/usr/sbin:/usr/bin:/sbin:/bin", "LC_ALL=C"}, env...)
	if stdin != nil {
		cmd.Stdin = bytes.NewReader(stdin)
	}
	var out, errb bytes.Buffer
	cmd.Stdout, cmd.Stderr = &out, &errb
	if IsInstallerScript(bin) {
		cmd.Stdout, cmd.Stderr = os.Stdout, os.Stderr // the journal of the update unit is the log
	}
	if err := cmd.Run(); err != nil {
		code := -1
		var ee *exec.ExitError
		if errors.As(err, &ee) {
			code = ee.ExitCode()
		}
		return out.Bytes(), errb.Bytes(), &exitCode{code: code, err: err}
	}
	return out.Bytes(), nil, nil
}
