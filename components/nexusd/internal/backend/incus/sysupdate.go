package incus

import (
	"context"
	"os"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/hostexec"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// system.update.apply on Incus. NOT TESTED ON A REAL HOST (hostexec fake only; the image build is not tested either).
//
// On the OpenNexus OS image (/usr/lib/os-release has IMAGE_ID=opennexus-os) the update is
//
//	systemd-sysupdate update <x.y.z>
//
// through hostexec (the only allowlisted shape, see internal/hostexec): the next /usr image (and its verity tree and
// signature) is downloaded from the signed channel configured in /etc/sysupdate.d, verified and written to the free A/B
// slot, and a new boot entry with a boot counter is created. No --reboot: the running system is not touched and the
// result says rebootRequired:true; the reboot is a separate, announced step, and systemd-bless-boot plus the health gate
// of the image roll back to the old slot when the new one does not come up (components/os-image).
//
// On any other host (the development host) nothing is run: update.unsupported_host.
//
// The download can take longer than one request may (140 s): it runs detached (30 min limit of hostexec) and the call
// waits for it. A call that runs out of time answers update.in_progress; the same call again re-attaches to the running
// job and returns its result (no second process).

type updateJob struct {
	version string
	done    chan struct{}
	err     error
}

func (b *Backend) osReleasePath() string {
	if b.OSRelease != "" {
		return b.OSRelease
	}
	return "/usr/lib/os-release"
}

// imageVersion returns IMAGE_VERSION of the OpenNexus OS image, ok=false on any other system.
func (b *Backend) imageVersion() (version string, ok bool) {
	data, err := os.ReadFile(b.osReleasePath())
	if err != nil {
		return "", false
	}
	var id string
	for _, l := range strings.Split(string(data), "\n") {
		k, v, found := strings.Cut(l, "=")
		v = strings.Trim(strings.TrimSpace(v), `"`)
		switch {
		case found && k == "IMAGE_ID":
			id = v
		case found && k == "IMAGE_VERSION":
			version = v
		}
	}
	return version, id == "opennexus-os" && version != ""
}

// SystemUpdateApply stages the version in the free slot (see above).
func (b *Backend) SystemUpdateApply(ctx context.Context, a ops.UpdateArgs) (ops.UpdateResult, error) {
	cur, ok := b.imageVersion()
	if !ok {
		if h, inst := b.installerHost(); inst {
			return b.installerUpdate(ctx, h, a) // instupdate.go
		}
		return ops.UpdateResult{}, ops.Errorf(ops.CodeUpdateUnsupportedHost, "this host is neither the OpenNexus OS image nor installed by scripts/install.sh: there is nothing to update")
	}
	if a.Version == cur {
		return ops.UpdateResult{Previous: cur, Staged: cur, RebootRequired: false}, nil
	}
	b.upMu.Lock()
	job := b.upJob
	if job != nil && job.version != a.Version {
		b.upMu.Unlock()
		return ops.UpdateResult{}, ops.Errorf(ops.CodeUpdateInProgress, "version %s is being staged", job.version)
	}
	if job == nil {
		job = &updateJob{version: a.Version, done: make(chan struct{})}
		b.upJob = job
		go func() {
			rctx, cancel := context.WithTimeout(context.Background(), 31*time.Minute)
			defer cancel()
			_, job.err = b.Exec.Run(rctx, hostexec.Sysupdate, []string{"update", a.Version}, nil)
			close(job.done)
		}()
	}
	b.upMu.Unlock()
	select {
	case <-job.done:
	case <-ctx.Done():
		return ops.UpdateResult{}, ops.Errorf(ops.CodeUpdateInProgress, "version %s is still being staged: call again", a.Version)
	}
	b.upMu.Lock()
	if b.upJob == job {
		b.upJob = nil
	}
	b.upMu.Unlock()
	if job.err != nil {
		return ops.UpdateResult{}, ops.Errorf(ops.CodeBackend, "systemd-sysupdate failed: %s", tail([]byte(job.err.Error()), 300))
	}
	return ops.UpdateResult{Previous: cur, Staged: a.Version, RebootRequired: true}, nil
}
