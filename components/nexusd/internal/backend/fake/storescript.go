package fake

import (
	"context"
	"fmt"
	"regexp"
	"sort"
	"strings"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// ScriptRun is what the fake remembers of a store.script.run call. Env values
// are NOT kept (they may be secrets); the names are.
type ScriptRun struct {
	Cell, Service, ItemID, Version, Phase, Path, ScriptSha256 string
	EnvNames                                                  []string
	TimeoutSeconds                                            int
	ExitCode                                                  int
}

var exitNonZero = regexp.MustCompile(`(?m)^\s*exit\s+[1-9][0-9]*\s*$`)

// ScriptRuns returns the recorded runs (tests).
func (b *Backend) ScriptRuns() []ScriptRun {
	b.mu.Lock()
	defer b.mu.Unlock()
	return append([]ScriptRun(nil), b.scriptRuns...)
}

// StoreScriptRun pretends to run the script. It never executes anything: the
// output is synthetic (it names the env entries so that redaction of secret
// values is visible); a script with a line `exit <n>` (n > 0) fails with 1.
func (b *Backend) StoreScriptRun(_ context.Context, a ops.StoreScriptRunArgs) (ops.StoreScriptResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if _, err := b.active(a.Cell); err != nil {
		return ops.StoreScriptResult{}, err
	}
	svc := ""
	if a.Service != nil {
		if _, err := b.svc(a.Cell, *a.Service); err != nil {
			return ops.StoreScriptResult{}, err
		}
		svc = *a.Service
	}
	names := make([]string, 0, len(a.Env))
	for k := range a.Env {
		names = append(names, k)
	}
	sort.Strings(names)
	var out, errOut strings.Builder
	fmt.Fprintf(&out, "[fake] %s %s@%s as project\n", a.Phase, a.ItemID, a.Version)
	for _, k := range names {
		fmt.Fprintf(&out, "%s=%s\n", k, a.Env[k])
	}
	code := 0
	if exitNonZero.MatchString(a.Script) {
		code = 1
		errOut.WriteString("[fake] script exited with a non-zero status\n")
	}
	secrets := a.SecretValues()
	stdout, t1 := ops.Redact(out.String(), secrets)
	stderr, t2 := ops.Redact(errOut.String(), secrets)
	b.scriptRuns = append(b.scriptRuns, ScriptRun{Cell: a.Cell, Service: svc, ItemID: a.ItemID, Version: a.Version, Phase: a.Phase, Path: a.ScriptPath(),
		ScriptSha256: a.ScriptSha256, EnvNames: names, TimeoutSeconds: a.TimeoutSeconds, ExitCode: code})
	return ops.StoreScriptResult{ExitCode: code, Stdout: stdout, Stderr: stderr, Truncated: t1 || t2, DurationMs: 5, ScriptPath: a.ScriptPath()}, nil
}
