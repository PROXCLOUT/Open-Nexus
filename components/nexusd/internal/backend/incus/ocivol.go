package incus

import (
	"context"
	"fmt"
	"net/http"
	"net/url"
	"sort"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Volumes of container services (ADR-0028 2.1): Incus custom volumes with an opaque name (v-<random>), a mandatory size
// (quota) and ownership in user.opennexus.parent/.service/.kind. A volume belongs to ONE service and is attached to one
// instance at a time (the old instance gives it up before the new one gets it). Names are never parsed: the owner keys are
// checked before a volume is attached, snapshotted or deleted.

type volume struct {
	Name   string            `json:"name"`
	Config map[string]string `json:"config"`
}

func (b *Backend) volPath(name string) string {
	p := "/1.0/storage-pools/" + url.PathEscape(b.Pool) + "/volumes/custom"
	if name != "" {
		p += "/" + url.PathEscape(name)
	}
	return p
}

// serviceVolumes lists the volumes that belong to (cell, service) and are not scheduled for removal, by logical name.
func (b *Backend) serviceVolumes(ctx context.Context, cell, service string) (map[string]volume, error) {
	all, err := b.ownedVolumes(ctx)
	if err != nil {
		return nil, err
	}
	out := map[string]volume{}
	for _, v := range all {
		if v.Config[keyParent] == cell && v.Config[keyService] == service && v.Config[keyVPurge] == "" {
			out[v.Config[keyVName]] = v
		}
	}
	return out, nil
}

// ownedVolumes lists the volumes nexusd made (kind volume), tombstoned ones included.
func (b *Backend) ownedVolumes(ctx context.Context) ([]volume, error) {
	var all []volume
	if err := b.do(ctx, http.MethodGet, b.volPath("")+"?recursion=1", nil, &all); err != nil {
		return nil, err
	}
	out := all[:0]
	for _, v := range all {
		if v.Config[keyKind] == kindVolume && opaqueVolume.MatchString(v.Name) {
			out = append(out, v)
		}
	}
	return out, nil
}

// ownVolume re-reads a volume and checks that it belongs to (cell, service): nothing is attached, snapshotted or deleted on the
// strength of a name alone.
func (b *Backend) ownVolume(ctx context.Context, name, cell, service string) (volume, error) {
	var v volume
	if !opaqueVolume.MatchString(name) {
		return v, ops.Errorf(ops.CodeVolumeInvalid, "not a volume of this service")
	}
	if err := b.do(ctx, http.MethodGet, b.volPath(name), nil, &v); err != nil {
		return v, mapNotFound(err, ops.CodeVolumeInvalid, "volume not found")
	}
	if v.Config[keyKind] != kindVolume || v.Config[keyParent] != cell || v.Config[keyService] != service {
		return v, ops.Errorf(ops.CodeVolumeInvalid, "not a volume of this service")
	}
	return v, nil
}

func (b *Backend) createVolume(ctx context.Context, cell, service, logical string, sizeGB int) (string, error) {
	name := opaqueID("v")
	body := map[string]any{"name": name, "type": "custom", "config": map[string]string{
		"size": fmt.Sprintf("%dGiB", sizeGB), keyParent: cell, keyService: service, keyKind: kindVolume, keyVName: logical,
	}}
	return name, b.do(ctx, http.MethodPost, b.volPath(""), body, nil)
}

func (b *Backend) deleteVolume(ctx context.Context, name string) error {
	err := b.do(ctx, http.MethodDelete, b.volPath(name), nil, nil)
	if se, ok := err.(*statusError); ok && se.status == http.StatusNotFound {
		return nil
	}
	return err
}

func (b *Backend) snapshotVolume(ctx context.Context, name, snap string) error {
	return b.do(ctx, http.MethodPost, b.volPath(name)+"/snapshots", map[string]any{"name": snap}, nil)
}

// tombstone schedules a volume for removal after the protected grace (ADR-0017): it is no longer adopted by a deploy, its data
// stays (and its snapshot with it) until SnapshotExpire removes it.
func (b *Backend) tombstone(ctx context.Context, name string) error {
	after := time.Now().Add(ops.ProtectedGrace).UTC().Format(time.RFC3339)
	return b.do(ctx, http.MethodPatch, b.volPath(name), map[string]any{"config": map[string]string{keyVPurge: after}}, nil)
}

// sweepVolumes removes the tombstoned volumes whose grace has passed. An unreadable date never deletes.
func (b *Backend) sweepVolumes(ctx context.Context, now time.Time) error {
	all, err := b.ownedVolumes(ctx)
	if err != nil {
		return err
	}
	sort.Slice(all, func(i, j int) bool { return all[i].Name < all[j].Name })
	for _, v := range all {
		if t, perr := time.Parse(time.RFC3339, v.Config[keyVPurge]); perr == nil && !now.Before(t) {
			if err := b.deleteVolume(ctx, v.Name); err != nil {
				return err
			}
		}
	}
	return nil
}
