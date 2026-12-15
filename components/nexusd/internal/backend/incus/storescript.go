package incus

import (
	"context"
	"strconv"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// store.script.run on Incus (ADR-0018). NOT TESTED ON A REAL HOST: only the
// mock in storescript_test.go exercised it.
//
// This file is the second reviewed exception to "no shell" (next to the
// terminal): it names the interpreter of the cell, with a FIXED argv. The
// caller supplies only the script content (hash checked in ops), environment
// values and a number of seconds; never argv, user, path or interpreter.
// TestStoreScriptIsNarrow in internal/nosh pins this.
//
//	argv = ["/usr/bin/timeout", "-k", "10", "<seconds>", "/bin/sh", "-eu", "<path built from validated parts>"]
//
// The script is written root-owned (0755): the project user can read and run
// it, not change it. It runs as the project uid, never as root, inside the
// cell only.

const scriptShell = "/bin/sh"

// StoreScriptRun writes the script into the cell and runs it.
func (b *Backend) StoreScriptRun(ctx context.Context, a ops.StoreScriptRunArgs) (ops.StoreScriptResult, error) {
	if _, err := b.runningCell(ctx, a.Cell); err != nil {
		return ops.StoreScriptResult{}, err
	}
	cwd := projectRoot
	if err := b.ensureBase(ctx, a.Cell); err != nil {
		return ops.StoreScriptResult{}, err
	}
	if a.Service != nil {
		root, err := b.filesRoot(ctx, a.FilesBase)
		if err != nil {
			return ops.StoreScriptResult{}, err
		}
		cwd = root
	}
	if err := b.prepareCell(ctx, a.Cell, a.Prepare); err != nil {
		return ops.StoreScriptResult{}, err
	}
	path := a.ScriptPath()
	dir := ops.StoreScriptDirPrefix + "/" + a.ItemID + "/" + a.Version
	if _, err := b.run(ctx, a.Cell, []string{"/usr/bin/install", "-d", "-o", "root", "-g", "root", "-m", "0755", ops.StoreScriptDirPrefix, ops.StoreScriptDirPrefix + "/" + a.ItemID, dir}, execOpts{}); err != nil {
		return ops.StoreScriptResult{}, err
	}
	if err := b.putFile(ctx, a.Cell, path, []byte(a.Script), "0755", 0, 0); err != nil {
		return ops.StoreScriptResult{}, err
	}
	argv := []string{"/usr/bin/timeout", "-k", "10", strconv.Itoa(a.TimeoutSeconds), scriptShell, "-eu", path}
	start := time.Now()
	r, err := b.exec(ctx, a.Cell, argv, execOpts{User: projectUID, Group: projectUID, Cwd: cwd, Env: a.Env})
	if err != nil {
		return ops.StoreScriptResult{}, err
	}
	secrets := a.SecretValues()
	stdout, t1 := ops.Redact(string(r.Stdout), secrets)
	stderr, t2 := ops.Redact(string(r.Stderr), secrets)
	return ops.StoreScriptResult{
		ExitCode: r.Code, Stdout: stdout, Stderr: stderr, Truncated: t1 || t2, TimedOut: r.Code == 124 || r.Code == 137,
		DurationMs: time.Since(start).Milliseconds(), ScriptPath: path,
	}, nil
}
