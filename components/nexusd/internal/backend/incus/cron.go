package incus

import (
	"context"
	_ "embed"
	"encoding/json"
	"net/http"
	"strconv"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Cron (cron.set, cron.run). nexusd runs nothing itself: cron.set writes, INSIDE the cell,
//
//	/etc/cron.d/nexus               the crontab (ops.RenderCrontab: one line per job through the wrapper)
//	/usr/local/bin/nexus-cron       the wrapper (embedded nexus-cron.sh: time zone, working directory, timeout 124)
//	/etc/nexus-cron/jobs.json       the stored jobs (cron.run takes the command from here, never from the caller)
//	/etc/nexus-cron/cwd.d/<id>      the working directory of a job (root of its service)
//
// and makes sure the cron daemon of the cell (Debian package `cron`) runs. cron.run starts the wrapper with a fixed
// argument vector as the project user and returns exit code and output tail.
//
// auf echtem Host ungetestet: tested against the Incus mock (files and fixed argv).

//go:embed nexus-cron.sh
var nexusCronScript []byte

const (
	cronFile    = "/etc/cron.d/nexus"
	cronWrapper = "/usr/local/bin/nexus-cron"
	cronDir     = "/etc/nexus-cron"
	cronJobs    = cronDir + "/jobs.json"
	cronCwdDir  = cronDir + "/cwd.d"
	cronMarker  = "/var/lib/opennexus/rt-cron"
)

// CronSet replaces the complete job list of the cell.
func (b *Backend) CronSet(ctx context.Context, a ops.CronSetArgs) (ops.CronSetResult, error) {
	in, err := b.runningCell(ctx, a.Cell)
	if err != nil {
		return ops.CronSetResult{}, err
	}
	if err := b.ensureBase(ctx, a.Cell); err != nil {
		return ops.CronSetResult{}, err
	}
	res := ops.CronSetResult{Installed: len(a.Jobs)}
	cwds := map[string]string{}
	for _, j := range a.Jobs {
		if j.Enabled {
			res.Active++
		}
		cwd := projectRoot
		if j.Service != nil {
			if _, ok := b.meta(in, *j.Service); !ok {
				return ops.CronSetResult{}, ops.Errorf(ops.CodeServiceNotFound, "service '%s' not found in cell '%s'", *j.Service, a.Cell)
			}
			if cwd, err = b.filesRoot(ctx, ops.FilesBase{Cell: a.Cell, Service: j.Service}); err != nil {
				return ops.CronSetResult{}, err
			}
		}
		cwds[j.ID] = cwd
	}
	if len(a.Jobs) == 0 {
		for _, argv := range [][]string{{"/usr/bin/rm", "-rf", "--", cronFile, cronDir}} {
			if _, err := b.run(ctx, a.Cell, argv, execOpts{}); err != nil {
				return ops.CronSetResult{}, err
			}
		}
		return res, nil
	}
	if err := b.apt(ctx, a.Cell, cronMarker, "cron"); err != nil {
		return ops.CronSetResult{}, err
	}
	for _, argv := range [][]string{
		{"/usr/bin/rm", "-rf", "--", cronCwdDir},
		{"/usr/bin/install", "-d", "-o", "root", "-g", "root", "-m", "0755", cronDir, cronCwdDir},
	} {
		if _, err := b.run(ctx, a.Cell, argv, execOpts{}); err != nil {
			return ops.CronSetResult{}, err
		}
	}
	if err := b.putFile(ctx, a.Cell, cronWrapper, nexusCronScript, "0755", 0, 0); err != nil {
		return ops.CronSetResult{}, err
	}
	for id, cwd := range cwds {
		if err := b.putFile(ctx, a.Cell, cronCwdDir+"/"+id, []byte(cwd+"\n"), "0644", 0, 0); err != nil {
			return ops.CronSetResult{}, err
		}
	}
	stored, _ := json.Marshal(a.Jobs)
	if err := b.putFile(ctx, a.Cell, cronJobs, stored, "0644", 0, 0); err != nil {
		return ops.CronSetResult{}, err
	}
	// cron reads /etc/cron.d on every minute; the file must be root-owned and not writable by others
	if err := b.putFile(ctx, a.Cell, cronFile, []byte(ops.RenderCrontab(a.Jobs)), "0644", 0, 0); err != nil {
		return ops.CronSetResult{}, err
	}
	for _, argv := range [][]string{
		{"/usr/bin/systemctl", "enable", "cron.service"},
		{"/usr/bin/systemctl", "start", "cron.service"},
	} {
		if _, err := b.run(ctx, a.Cell, argv, execOpts{}); err != nil {
			return ops.CronSetResult{}, err
		}
	}
	return res, nil
}

// CronRun runs one stored job now, through the same wrapper and as the same user as the daemon.
func (b *Backend) CronRun(ctx context.Context, a ops.CronRunArgs) (ops.CronRunResult, error) {
	if _, err := b.runningCell(ctx, a.Cell); err != nil {
		return ops.CronRunResult{}, err
	}
	raw, err := b.readFile(ctx, a.Cell, cronJobs)
	if err != nil {
		if se, ok := err.(*statusError); ok && se.status == http.StatusNotFound {
			return ops.CronRunResult{}, ops.Errorf(ops.CodeCronNotFound, "cron job '%s' not found", a.JobID)
		}
		return ops.CronRunResult{}, err
	}
	var jobs []ops.CronJob
	if err := json.Unmarshal(raw, &jobs); err != nil {
		return ops.CronRunResult{}, ops.Errorf(ops.CodeBackend, "stored cron jobs are unreadable")
	}
	for _, j := range jobs {
		if j.ID != a.JobID {
			continue
		}
		argv := []string{cronWrapper, j.ID, strconv.Itoa(j.TimeoutSeconds), j.Timezone, "--", j.Command}
		started := time.Now().UTC()
		r, err := b.exec(ctx, a.Cell, argv, execOpts{User: projectUID, Group: projectUID})
		if err != nil {
			return ops.CronRunResult{}, err
		}
		out := append(append([]byte{}, r.Stdout...), r.Stderr...)
		if len(out) > ops.MaxCronOutputTail {
			out = out[len(out)-ops.MaxCronOutputTail:]
		}
		return ops.CronRunResult{ExitCode: r.Code, DurationMs: int(time.Since(started).Milliseconds()), Output: string(out), StartedAt: started.Format(time.RFC3339)}, nil
	}
	return ops.CronRunResult{}, ops.Errorf(ops.CodeCronNotFound, "cron job '%s' not found", a.JobID)
}
