package incus

import (
	"context"
	"log/slog"
	"net/http"
	"net/url"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// The cell and its container services: stop, start, quarantine, release, purge, and the operations that refuse. The cell is
// the source of truth (ADR-0028 2.3): a service has no state of its own; the cell's mark decides, and every loop below selects
// the services by their owner key, never by a name.

// ownedServices lists the service instances whose owner key names this cell.
func (b *Backend) ownedServices(ctx context.Context, cell string) ([]instance, error) {
	all, err := b.instances(ctx)
	if err != nil {
		return nil, err
	}
	var out []instance
	for _, in := range all {
		if isService(in) && opaqueInst.MatchString(in.Name) && in.Config[keyParent] == cell {
			out = append(out, in)
		}
	}
	return out, nil
}

// hasImageServices: does the cell carry container services (export, clone and backup do not include them).
func (b *Backend) hasImageServices(in instance) bool {
	for _, svc := range serviceNames(in) {
		if m, ok := b.meta(in, svc); ok && (m.Image != nil || m.Stack != nil) {
			return true
		}
	}
	return false
}

// refuseWithServices: export, clone and backup of a cell cover its rootfs only, not its container services and their
// volumes. A backup that silently leaves the data out is worse than none, so these operations refuse (contract: "include or
// refuse"; refusing is the Phase 1 choice).
func (b *Backend) refuseWithServices(in instance, what string) error {
	if b.hasImageServices(in) {
		return ops.Errorf(ops.CodeOpInvalid, "cell '%s' has container services: %s does not include them or their volumes and is refused", in.Name, what)
	}
	return nil
}

// stopServices stops every service of the cell with the cell and remembers which ones ran, to start them with the cell again.
func (b *Backend) stopServices(ctx context.Context, cell string) error {
	list, err := b.ownedServices(ctx, cell)
	if err != nil {
		return err
	}
	for _, in := range list {
		prev := "stopped"
		if in.Status == "Running" || in.Status == "Frozen" {
			prev = "running"
		}
		if in.Config[keyPrev] != "" { // a second stop keeps what the first one saw
			prev = in.Config[keyPrev]
		}
		if err := b.patchService(ctx, in.Name, map[string]string{keyPrev: prev}); err != nil {
			return err
		}
		if err := b.stopInstance(ctx, in); err != nil {
			return err
		}
	}
	return nil
}

// startServices starts the services that ran when the cell was stopped (a service stopped by its own operation stays stopped).
func (b *Backend) startServices(ctx context.Context, cell string) error {
	list, err := b.ownedServices(ctx, cell)
	if err != nil {
		return err
	}
	for _, in := range list {
		if in.Config[keyPrev] != "running" || in.Status == "Running" {
			continue
		}
		if err := b.startInstance(ctx, in); err != nil {
			return err
		}
	}
	return nil
}

// evidenceSnap is the name of the quarantine snapshot of a service instance and its volumes (one per quarantine).
func evidenceSnap(at string) string {
	var d strings.Builder
	for _, r := range at {
		if r >= '0' && r <= '9' {
			d.WriteRune(r)
		}
	}
	return "evidence-" + d.String()
}

// quarantineServices freezes every service, keeps it from autostarting and takes the evidence snapshots of its root disk and
// volumes. The network cut is the parent's mark in the firewall rules (applyNft), done by the caller before. Idempotent.
func (b *Backend) quarantineServices(ctx context.Context, cell, at string) error {
	list, err := b.ownedServices(ctx, cell)
	if err != nil {
		return err
	}
	snap := evidenceSnap(at)
	for _, in := range list {
		prev := in.Config[keyPrev]
		if prev == "" {
			prev = "stopped"
			if in.Status == "Running" || in.Status == "Frozen" {
				prev = "running"
			}
		}
		if err := b.patchService(ctx, in.Name, map[string]string{keyPrev: prev, "boot.autostart": "false"}); err != nil {
			return err
		}
		if in.Status == "Running" {
			if err := b.stateAction(ctx, in.Name, "freeze"); err != nil {
				return err
			}
		}
		if err := b.snapshotOnce(ctx, "/1.0/instances/"+url.PathEscape(in.Name)+"/snapshots", snap); err != nil {
			return err
		}
	}
	vols, err := b.ownedVolumes(ctx)
	if err != nil {
		return err
	}
	for _, v := range vols {
		if v.Config[keyParent] == cell {
			if err := b.snapshotOnce(ctx, b.volPath(v.Name)+"/snapshots", snap); err != nil {
				return err
			}
		}
	}
	return nil
}

// snapshotOnce creates a snapshot; one that exists already is fine (a repeated quarantine).
func (b *Backend) snapshotOnce(ctx context.Context, path, name string) error {
	err := b.do(ctx, http.MethodPost, path, map[string]any{"name": name}, nil)
	if se, ok := err.(*statusError); ok && se.status == http.StatusConflict {
		return nil
	}
	return err
}

// releaseServices lifts the quarantine of the services: the ones that ran thaw again, the others go back to stopped.
func (b *Backend) releaseServices(ctx context.Context, cell string) error {
	list, err := b.ownedServices(ctx, cell)
	if err != nil {
		return err
	}
	for _, in := range list {
		if in.Status == "Frozen" {
			if in.Config[keyPrev] == "running" {
				// BC-29: the same three checks as every start; an instance that fails one is stopped, not thawed
				if err := b.preStartChecks(in); err != nil {
					slog.Warn("quarantine lifted, but the service is not thawed: it fails the start checks", "instance", in.Name, "err", err)
					if herr := b.haltInstance(ctx, in); herr != nil {
						return herr
					}
					if err := b.patchService(ctx, in.Name, map[string]string{keyPrev: ""}); err != nil {
						return err
					}
					continue
				}
				if err := b.stateAction(ctx, in.Name, "unfreeze"); err != nil {
					return err
				}
				if err := b.patchService(ctx, in.Name, map[string]string{keyWant: "true", keyPrev: ""}); err != nil {
					return err
				}
				continue
			}
			if err := b.stopInstance(ctx, in); err != nil {
				return err
			}
		}
		if err := b.patchService(ctx, in.Name, map[string]string{keyPrev: ""}); err != nil {
			return err
		}
	}
	return nil
}

// purgeServices removes everything the services of a cell own before its address can be handed out again: edge routes,
// instances, and volumes. Volumes get a last snapshot and are kept for the protected grace (tombstone), then SnapshotExpire
// removes them (ADR-0017: purgeData is never final at once). The published ports were closed by the caller.
func (b *Backend) purgeServices(ctx context.Context, cell string) error {
	list, err := b.ownedServices(ctx, cell)
	if err != nil {
		return err
	}
	for _, in := range list {
		if err := b.dropServiceRoutes(ctx, cell, in.Config[keyService]); err != nil {
			return err
		}
	}
	vols, err := b.ownedVolumes(ctx)
	if err != nil {
		return err
	}
	snap := "purge-" + time.Now().UTC().Format("20060102150405")
	for _, v := range vols {
		if v.Config[keyParent] != cell || v.Config[keyVPurge] != "" {
			continue
		}
		if err := b.snapshotOnce(ctx, b.volPath(v.Name)+"/snapshots", snap); err != nil {
			return err
		}
		if err := b.tombstone(ctx, v.Name); err != nil {
			return err
		}
	}
	for _, in := range list {
		if err := b.removeInstance(ctx, in.Name); err != nil {
			return err
		}
	}
	return nil
}
