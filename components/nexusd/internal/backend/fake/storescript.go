package fake

import (
	"context"
	"fmt"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// ScriptRun is what the fake remembers of a store.script.run call. Env values
// are NOT kept (they may be secrets); the names are.
type ScriptRun struct {
	Cell, Service, ItemID, Version, Phase, Path, ScriptSha256 string
	EnvNames                                                  []string
	TimeoutSeconds                                            int
	ExitCode                                                  int
	Prepare                                                   *ops.StorePrepare
}

var exitNonZero = regexp.MustCompile(`(?m)^\s*exit\s+[1-9][0-9]*\s*$`)

// ScriptRuns returns the recorded runs (tests).
func (b *Backend) ScriptRuns() []ScriptRun {
	b.mu.Lock()
	defer b.mu.Unlock()
	return append([]ScriptRun(nil), b.scriptRuns...)
}

// simRun is the synthetic outcome of one script (raw: env values are still in the output).
type simRun struct {
	code     int
	out, err string
}

// runLocked pretends to run the script and records it (b.mu held). It never executes anything: the output is
// synthetic (it names the env entries so that redaction of secret values is visible); a script with a line
// `exit <n>` (n > 0) fails with 1.
func (b *Backend) runLocked(a ops.StoreScriptRunArgs) (simRun, error) {
	if _, err := b.active(a.Cell); err != nil {
		return simRun{}, err
	}
	svc := ""
	if a.Service != nil {
		if _, err := b.svc(a.Cell, *a.Service); err != nil {
			return simRun{}, err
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
	b.scriptRuns = append(b.scriptRuns, ScriptRun{Cell: a.Cell, Service: svc, ItemID: a.ItemID, Version: a.Version, Phase: a.Phase, Path: a.ScriptPath(),
		ScriptSha256: a.ScriptSha256, EnvNames: names, TimeoutSeconds: a.TimeoutSeconds, ExitCode: code, Prepare: a.Prepare})
	return simRun{code: code, out: out.String(), err: errOut.String()}, nil
}

// StoreScriptRun pretends to run the script (see runLocked).
func (b *Backend) StoreScriptRun(_ context.Context, a ops.StoreScriptRunArgs) (ops.StoreScriptResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	r, err := b.runLocked(a)
	if err != nil {
		return ops.StoreScriptResult{}, err
	}
	secrets := a.SecretValues()
	stdout, t1 := ops.Redact(r.out, secrets)
	stderr, t2 := ops.Redact(r.err, secrets)
	return ops.StoreScriptResult{ExitCode: r.code, Stdout: stdout, Stderr: stderr, Truncated: t1 || t2, DurationMs: 5, ScriptPath: a.ScriptPath()}, nil
}

// fakeRun is a simulated detached run (store.script.start): memory only, like the rest of the fake.
type fakeRun struct {
	sha        string
	started    time.Time
	duration   time.Duration
	sim        simRun
	cancelled  bool
	scriptPath string
}

// fakeDuration is how long a simulated run takes: a line `# fake-duration-ms: <n>` in the script (default 0).
var fakeDuration = regexp.MustCompile(`(?m)^#\s*fake-duration-ms:\s*([0-9]+)\s*$`)

func (r *fakeRun) state(now time.Time) string {
	if r.cancelled || now.Sub(r.started) >= r.duration {
		return "finished"
	}
	return "running"
}

// StoreScriptStart starts a simulated run; the same run id again attaches (the script is NOT recorded twice).
func (b *Backend) StoreScriptStart(_ context.Context, a ops.StoreScriptStartArgs) (ops.StoreScriptStartResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if _, err := b.active(a.Cell); err != nil {
		return ops.StoreScriptStartResult{}, err
	}
	key := a.Cell + "\x00" + a.RunID
	if r, ok := b.storeRuns[key]; ok {
		if r.sha != a.ScriptSha256 {
			return ops.StoreScriptStartResult{}, ops.Errorf(ops.CodeStoreRunConflict, "run '%s' exists with a different script", a.RunID)
		}
		return ops.StoreScriptStartResult{RunID: a.RunID, State: r.state(b.now()), Attached: true, ScriptPath: r.scriptPath}, nil
	}
	sim, err := b.runLocked(a.StoreScriptRunArgs)
	if err != nil {
		return ops.StoreScriptStartResult{}, err
	}
	r := &fakeRun{sha: a.ScriptSha256, started: b.now(), sim: sim, scriptPath: a.ScriptPath()}
	if m := fakeDuration.FindStringSubmatch(a.Script); m != nil {
		ms, _ := strconv.Atoi(m[1])
		r.duration = time.Duration(ms) * time.Millisecond
	}
	if b.storeRuns == nil {
		b.storeRuns = map[string]*fakeRun{}
	}
	b.storeRuns[key] = r
	return ops.StoreScriptStartResult{RunID: a.RunID, State: r.state(b.now()), ScriptPath: r.scriptPath}, nil
}

// StoreScriptStatus reports a simulated run.
func (b *Backend) StoreScriptStatus(_ context.Context, a ops.StoreScriptStatusArgs) (ops.StoreScriptStatusResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	r, ok := b.storeRuns[a.Cell+"\x00"+a.RunID]
	if !ok {
		return ops.StoreScriptStatusResult{}, ops.Errorf(ops.CodeStoreRunNotFound, "run '%s' not found in cell '%s'", a.RunID, a.Cell)
	}
	now := b.now()
	res := ops.StoreScriptStatusResult{RunID: a.RunID, State: r.state(now), ScriptPath: r.scriptPath, DurationMs: now.Sub(r.started).Milliseconds()}
	secrets := a.SecretValues()
	var t1, t2 bool
	res.Stdout, t1 = ops.Redact(r.sim.out, secrets)
	res.Stderr, t2 = ops.Redact(r.sim.err, secrets)
	res.Truncated = t1 || t2
	switch {
	case r.cancelled:
		res.ExitCode, res.Error = 143, ops.StoreRunCancelledError
	case res.State == "finished":
		res.ExitCode = r.sim.code
		if d := r.duration.Milliseconds(); d < res.DurationMs {
			res.DurationMs = d
		}
	}
	return res, nil
}

// StoreScriptCancel stops a simulated run.
func (b *Backend) StoreScriptCancel(_ context.Context, a ops.StoreScriptRunRef) (ops.StoreScriptCancelResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	r, ok := b.storeRuns[a.Cell+"\x00"+a.RunID]
	if !ok {
		return ops.StoreScriptCancelResult{}, ops.Errorf(ops.CodeStoreRunNotFound, "run '%s' not found in cell '%s'", a.RunID, a.Cell)
	}
	if r.state(b.now()) == "finished" {
		return ops.StoreScriptCancelResult{RunID: a.RunID}, nil
	}
	r.cancelled = true
	return ops.StoreScriptCancelResult{RunID: a.RunID, Cancelled: true}, nil
}
