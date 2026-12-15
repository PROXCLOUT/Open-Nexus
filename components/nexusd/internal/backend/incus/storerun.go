package incus

import (
	"context"
	_ "embed"
	"strconv"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// store.script.start / status / cancel on Incus (ADR-0018, addendum). NOT TESTED ON A REAL HOST: only the mock.
//
// The script runs DETACHED in the cell, so no HTTP operation (opTimeout 140 s) has to outlive it. The state is the
// run directory in the cell, written by the runner (storerun.sh) as the project user:
//
//	started   "<start in ms> <sha256 of the script>"  written by nexusd before the launch (an existing file = attach)
//	pid       pid of the runner (session leader)
//	stdout, stderr
//	exit      "<code> <end in ms>", written last and atomically
//	cancelled marker written by store.script.cancel
//
// Nothing is kept in nexusd's memory, so a restart of nexusd (or a retried job) finds the run again. The argv of the
// launch is fixed like that of `run`: only validated parts are put in it (run directory built from the run id,
// seconds, the script path built from validated parts); the caller never chooses argv, user, path or interpreter.
// TestStoreScriptIsNarrow pins it. The runner text is an embedded file, never built from input.
//
// Output files are not capped while the script writes (a cap would kill a chatty build); they are only ever read
// through `tail -c`, and the whole run directory goes with the cell or after storeRunKeep.

//go:embed storerun.sh
var storeRunner string

const (
	// storeRunStale: a run without pid file is "still starting" this long, then it counts as lost.
	storeRunStale = 20 * time.Second
	// storeRunTail is what is read from an output file: the returned tail plus room for a secret cut at the edge.
	storeRunTail = ops.MaxStoreOutput + 32<<10
	// storeRunKeep: run directories older than this are removed when a new run starts.
	storeRunKeep = "+7"
)

// storeRunFile reads the tail of a run file as the PROJECT user: a link the project user planted in its own run
// directory cannot make root read anything the project user could not read itself.
func (b *Backend) storeRunFile(ctx context.Context, cell, p string, n int) (string, bool) {
	r, err := b.exec(ctx, cell, []string{"/usr/bin/tail", "-c", strconv.Itoa(n), "--", p}, execOpts{User: projectUID, Group: projectUID})
	if err != nil || r.Code != 0 {
		return "", false
	}
	return string(r.Stdout), true
}

// StoreScriptStart launches the script detached, or attaches to the run of the same runId.
func (b *Backend) StoreScriptStart(ctx context.Context, a ops.StoreScriptStartArgs) (ops.StoreScriptStartResult, error) {
	if _, err := b.runningCell(ctx, a.Cell); err != nil {
		return ops.StoreScriptStartResult{}, err
	}
	b.storeMu.Lock() // two starts of the same run id must not both launch (the control plane retries)
	defer b.storeMu.Unlock()
	dir := ops.StoreRunDir(a.RunID)
	path := a.ScriptPath()
	if st, ok := b.storeRunFile(ctx, a.Cell, dir+"/started", 256); ok {
		f := strings.Fields(st)
		if len(f) != 2 || f[1] != a.ScriptSha256 {
			return ops.StoreScriptStartResult{}, ops.Errorf(ops.CodeStoreRunConflict, "run '%s' exists with a different script", a.RunID)
		}
		info, err := b.storeRunState(ctx, a.Cell, a.RunID)
		if err != nil {
			return ops.StoreScriptStartResult{}, err
		}
		return ops.StoreScriptStartResult{RunID: a.RunID, State: info.state(), Attached: true, ScriptPath: path}, nil
	}
	cwd := projectRoot
	if err := b.ensureBase(ctx, a.Cell); err != nil {
		return ops.StoreScriptStartResult{}, err
	}
	if a.Service != nil {
		root, err := b.filesRoot(ctx, a.FilesBase)
		if err != nil {
			return ops.StoreScriptStartResult{}, err
		}
		cwd = root
	}
	if err := b.prepareCell(ctx, a.Cell, a.Prepare); err != nil { // Node.js and allowlisted packages, as root, before the unprivileged script starts
		return ops.StoreScriptStartResult{}, err
	}
	scriptDir := ops.StoreScriptDirPrefix + "/" + a.ItemID + "/" + a.Version
	owner := strconv.Itoa(projectUID)
	for _, argv := range [][]string{
		{"/usr/bin/install", "-d", "-o", "root", "-g", "root", "-m", "0755", ops.StoreScriptDirPrefix, ops.StoreScriptDirPrefix + "/" + a.ItemID, scriptDir},
		{"/usr/bin/install", "-d", "-o", "root", "-g", "root", "-m", "0755", "/var/lib/opennexus", ops.StoreRunsDir},
		{"/usr/bin/install", "-d", "-o", owner, "-g", owner, "-m", "0700", dir},
	} {
		if _, err := b.run(ctx, a.Cell, argv, execOpts{}); err != nil {
			return ops.StoreScriptStartResult{}, err
		}
	}
	_, _ = b.exec(ctx, a.Cell, []string{"/usr/bin/find", ops.StoreRunsDir, "-mindepth", "1", "-maxdepth", "1", "-type", "d", "-mtime", storeRunKeep, "-exec", "/usr/bin/rm", "-rf", "--", "{}", "+"}, execOpts{})
	if err := b.putFile(ctx, a.Cell, path, []byte(a.Script), "0755", 0, 0); err != nil {
		return ops.StoreScriptStartResult{}, err
	}
	started := strconv.FormatInt(time.Now().UnixMilli(), 10) + " " + a.ScriptSha256 + "\n"
	if err := b.putFile(ctx, a.Cell, dir+"/started", []byte(started), "0644", projectUID, projectUID); err != nil {
		return ops.StoreScriptStartResult{}, err
	}
	argv := []string{"/usr/bin/setsid", "-f", scriptShell, "-c", storeRunner, "sh", dir, strconv.Itoa(a.TimeoutSeconds), scriptShell, path}
	r, err := b.exec(ctx, a.Cell, argv, execOpts{User: projectUID, Group: projectUID, Cwd: cwd, Env: a.Env})
	if err == nil && r.Code != 0 {
		err = ops.Errorf(ops.CodeBackend, "the script could not be started (exit %d)", r.Code)
	}
	if err != nil { // nothing runs: forget the run so that a retry starts it
		_, _ = b.exec(context.WithoutCancel(ctx), a.Cell, []string{"/usr/bin/rm", "-rf", "--", dir}, execOpts{})
		return ops.StoreScriptStartResult{}, err
	}
	return ops.StoreScriptStartResult{RunID: a.RunID, State: "running", ScriptPath: path}, nil
}

// storeRunInfo is what the run directory says.
type storeRunInfo struct {
	startedMs, endMs int64
	exit             *int
	pid              string
	alive            bool
	cancelled        bool
	lost             bool
}

func (i storeRunInfo) state() string {
	if i.exit != nil || i.lost || i.cancelled {
		return "finished"
	}
	return "running"
}

// storeRunState reads the run directory. A cell that is not running has no process: the run is lost.
func (b *Backend) storeRunState(ctx context.Context, cell, runID string) (storeRunInfo, error) {
	var i storeRunInfo
	dir := ops.StoreRunDir(runID)
	in, err := b.instance(ctx, cell)
	if err != nil {
		return i, err
	}
	if in.Status != "Running" {
		i.lost = true
		return i, nil
	}
	st, ok := b.storeRunFile(ctx, cell, dir+"/started", 256)
	if !ok {
		return i, ops.Errorf(ops.CodeStoreRunNotFound, "run '%s' not found in cell '%s'", runID, cell)
	}
	if f := strings.Fields(st); len(f) > 0 {
		i.startedMs, _ = strconv.ParseInt(f[0], 10, 64)
	}
	readExit := func() bool {
		s, ok := b.storeRunFile(ctx, cell, dir+"/exit", 64)
		f := strings.Fields(s)
		if !ok || len(f) != 2 {
			return false
		}
		code, e1 := strconv.Atoi(f[0])
		end, e2 := strconv.ParseInt(f[1], 10, 64)
		if e1 != nil || e2 != nil {
			return false
		}
		i.exit, i.endMs = &code, end
		return true
	}
	if readExit() {
		return i, nil
	}
	gone := func() storeRunInfo {
		if readExit() { // finished between the two reads
			return i
		}
		if _, ok := b.storeRunFile(ctx, cell, dir+"/cancelled", 1); ok {
			i.cancelled = true
		} else {
			i.lost = true
		}
		return i
	}
	if p, ok := b.storeRunFile(ctx, cell, dir+"/pid", 16); ok {
		if pid := strings.TrimSpace(p); pid != "" && strings.Trim(pid, "0123456789") == "" {
			i.pid = pid
			if i.alive = b.test(ctx, cell, "-d", "/proc/"+pid); i.alive {
				return i, nil
			}
			return gone(), nil
		}
	}
	if time.Since(time.UnixMilli(i.startedMs)) < storeRunStale { // the runner has not written its pid yet
		return i, nil
	}
	return gone(), nil
}

// StoreScriptStatus reports state and output tails of a run.
func (b *Backend) StoreScriptStatus(ctx context.Context, a ops.StoreScriptStatusArgs) (ops.StoreScriptStatusResult, error) {
	i, err := b.storeRunState(ctx, a.Cell, a.RunID)
	if err != nil {
		return ops.StoreScriptStatusResult{}, err
	}
	dir := ops.StoreRunDir(a.RunID)
	res := ops.StoreScriptStatusResult{RunID: a.RunID, State: i.state(), DurationMs: time.Since(time.UnixMilli(i.startedMs)).Milliseconds()}
	secrets := a.SecretValues()
	if o, ok := b.storeRunFile(ctx, a.Cell, dir+"/stdout", storeRunTail); ok {
		var t bool
		res.Stdout, t = ops.Redact(o, secrets)
		res.Truncated = res.Truncated || t
	}
	if o, ok := b.storeRunFile(ctx, a.Cell, dir+"/stderr", storeRunTail); ok {
		var t bool
		res.Stderr, t = ops.Redact(o, secrets)
		res.Truncated = res.Truncated || t
	}
	switch {
	case i.exit != nil:
		res.ExitCode = *i.exit
		res.TimedOut = res.ExitCode == 124 || res.ExitCode == 137
		if d := i.endMs - i.startedMs; d >= 0 {
			res.DurationMs = d
		}
	case i.cancelled:
		res.ExitCode, res.Error = 143, ops.StoreRunCancelledError
	case i.lost:
		res.ExitCode, res.Error = -1, ops.StoreRunLostError
	}
	return res, nil
}

// StoreScriptCancel stops a running script (SIGTERM to its session, SIGKILL after 10 s).
func (b *Backend) StoreScriptCancel(ctx context.Context, a ops.StoreScriptRunRef) (ops.StoreScriptCancelResult, error) {
	i, err := b.storeRunState(ctx, a.Cell, a.RunID)
	if err != nil {
		return ops.StoreScriptCancelResult{}, err
	}
	if i.state() == "finished" {
		return ops.StoreScriptCancelResult{RunID: a.RunID}, nil
	}
	dir := ops.StoreRunDir(a.RunID)
	if err := b.putFile(ctx, a.Cell, dir+"/cancelled", []byte("1\n"), "0644", projectUID, projectUID); err != nil {
		return ops.StoreScriptCancelResult{}, err
	}
	if i.pid != "" {
		sig := func(s string) {
			_, _ = b.exec(ctx, a.Cell, []string{"/usr/bin/pkill", s, "-s", i.pid}, execOpts{User: projectUID, Group: projectUID})
		}
		sig("-TERM")
		if !waitFor(ctx, 10*time.Second, b.poll, func() bool { return !b.test(ctx, a.Cell, "-d", "/proc/"+i.pid) }) {
			sig("-KILL")
		}
	}
	return ops.StoreScriptCancelResult{RunID: a.RunID, Cancelled: true}, nil
}
