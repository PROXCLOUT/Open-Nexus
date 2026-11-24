package fake

import (
	"context"
	"os"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/fsutil"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

var exitRe = regexp.MustCompile(`\bexit\s+([0-9]{1,3})\b`)

// CodeCronNotFound answers cron.run for an unknown job.
const CodeCronNotFound = ops.CodeCronNotFound

// CronSet stores the jobs of the cell and writes the crontab into the
// sandbox (<cell>/.nexus/crontab, not reachable through files.*). Nothing is
// executed.
func (b *Backend) CronSet(_ context.Context, a ops.CronSetArgs) (ops.CronSetResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if _, err := b.active(a.Cell); err != nil {
		return ops.CronSetResult{}, err
	}
	if b.st.Cron == nil {
		b.st.Cron = map[string][]ops.CronJob{}
	}
	res := ops.CronSetResult{Installed: len(a.Jobs)}
	for _, j := range a.Jobs {
		if j.Enabled {
			res.Active++
		}
	}
	if len(a.Jobs) == 0 {
		delete(b.st.Cron, a.Cell)
	} else {
		b.st.Cron[a.Cell] = a.Jobs
	}
	dir := filepath.Join(b.dir, "cells", a.Cell, ".nexus")
	if err := os.MkdirAll(dir, 0o750); err != nil {
		return ops.CronSetResult{}, ops.Errorf(ops.CodeBackend, "%v", err)
	}
	if err := fsutil.WriteAtomic(filepath.Join(dir, "crontab"), []byte(ops.RenderCrontab(a.Jobs)), 0o640); err != nil {
		return ops.CronSetResult{}, ops.Errorf(ops.CodeBackend, "%v", err)
	}
	return res, b.save()
}

// CronRun simulates one run of a stored job: exit code from `exit N` in the
// command (0 otherwise), `sleep` gives 124 (timeout), the output echoes the
// command.
func (b *Backend) CronRun(_ context.Context, a ops.CronRunArgs) (ops.CronRunResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if _, err := b.active(a.Cell); err != nil {
		return ops.CronRunResult{}, err
	}
	for _, j := range b.st.Cron[a.Cell] {
		if j.ID != a.JobID {
			continue
		}
		started := b.now().UTC()
		code, ms := 0, 40+len(j.Command)*3
		out := "[simulated] " + j.Command + "\n"
		if m := exitRe.FindStringSubmatch(j.Command); m != nil {
			code, _ = strconv.Atoi(m[1])
		}
		if strings.Contains(j.Command, "sleep") {
			code, ms = 124, j.TimeoutSeconds*1000
			out += "timeout after " + strconv.Itoa(j.TimeoutSeconds) + "s\n"
		}
		out += "exit status " + strconv.Itoa(code) + "\n"
		if len(out) > ops.MaxCronOutputTail {
			out = out[len(out)-ops.MaxCronOutputTail:]
		}
		return ops.CronRunResult{ExitCode: code, DurationMs: ms, Output: out, StartedAt: started.Format(time.RFC3339)}, nil
	}
	return ops.CronRunResult{}, ops.Errorf(CodeCronNotFound, "cron job '%s' not found", a.JobID)
}
