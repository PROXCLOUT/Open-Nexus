package incus

import (
	"context"
	"encoding/json"
	"fmt"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/fsutil"
	"net/http"
	"net/url"
	"os"
	"path/filepath"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// imagePin records which image "images:debian/13" resolved to. New cells are
// always created from the fingerprint, never from the moving alias, so two
// cells created on different days start from the same base unless the
// operator re-pins deliberately (delete incus-images.json).
type imagePin struct {
	Alias       string `json:"alias"`
	Server      string `json:"server"`
	Fingerprint string `json:"fingerprint"`
	PinnedAt    string `json:"pinnedAt"`
}

func (b *Backend) pinPath() string { return filepath.Join(b.NodeDir, "incus-images.json") }

func (b *Backend) readPins() map[string]imagePin {
	pins := map[string]imagePin{}
	if data, err := os.ReadFile(b.pinPath()); err == nil {
		_ = json.Unmarshal(data, &pins)
	}
	return pins
}

// baseImage returns the pinned fingerprint of the Debian 13 base image,
// importing it from the image server on first use.
func (b *Backend) baseImage(ctx context.Context, vm bool) (string, error) {
	typ := "container"
	if vm {
		typ = "virtual-machine"
	}
	pins := b.readPins()
	if p, ok := pins[typ]; ok {
		err := b.do(ctx, http.MethodGet, "/1.0/images/"+url.PathEscape(p.Fingerprint), nil, nil)
		if err == nil {
			return p.Fingerprint, nil
		}
		if se, ok := err.(*statusError); !ok || se.status != http.StatusNotFound {
			return "", err
		}
		// the cached image was pruned: import it again, but only the pinned
		// one is accepted (B-15). A different fingerprint under the alias is
		// refused; a deliberate re-pin means deleting incus-images.json.
		return b.reimport(ctx, typ, p)
	}
	meta, err := b.importImage(ctx, typ)
	if err != nil {
		return "", err
	}
	if b.ImageFingerprint != "" && meta != b.ImageFingerprint {
		return "", ops.Errorf(ops.CodeBackend, "images:%s resolved to %s, expected %s", imageAlias, meta, b.ImageFingerprint)
	}
	pins[typ] = imagePin{Alias: imageAlias, Server: imageServer, Fingerprint: meta, PinnedAt: time.Now().UTC().Format(time.RFC3339)}
	data, _ := json.MarshalIndent(pins, "", "  ")
	if err := fsutil.WriteAtomic(b.pinPath(), data, 0o600); err != nil {
		return "", err
	}
	return meta, nil
}

// pinImage records a local image nexusd built itself (the fetch image of private git repositories) under its own pin key.
func (b *Backend) pinImage(key, fingerprint string) error {
	pins := b.readPins()
	pins[key] = imagePin{Alias: key, Server: "local", Fingerprint: fingerprint, PinnedAt: time.Now().UTC().Format(time.RFC3339)}
	data, _ := json.MarshalIndent(pins, "", "  ")
	return fsutil.WriteAtomic(b.pinPath(), data, 0o600)
}

// reimport fetches the alias again after the cached image was pruned and
// accepts the result only if it is the pinned fingerprint (B-15).
func (b *Backend) reimport(ctx context.Context, typ string, p imagePin) (string, error) {
	fp, err := b.importImage(ctx, typ)
	if err != nil {
		return "", err
	}
	if fp != p.Fingerprint {
		return "", ops.Errorf(ops.CodeBackend, "images:%s now resolves to %s but %s is pinned: refusing (delete %s to re-pin deliberately)", imageAlias, fp, p.Fingerprint, b.pinPath())
	}
	return fp, nil
}

// importImage pulls images:debian/13 and returns its fingerprint.
func (b *Backend) importImage(ctx context.Context, typ string) (string, error) {
	var meta struct {
		Fingerprint string `json:"fingerprint"`
	}
	body := map[string]any{
		"source": map[string]any{
			"type": "image", "mode": "pull", "server": imageServer, "protocol": "simplestreams",
			"alias": imageAlias, "image_type": typ,
		},
		"auto_update": false,
	}
	if err := b.do(ctx, http.MethodPost, "/1.0/images", body, &meta); err != nil {
		return "", fmt.Errorf("importing images:%s: %w", imageAlias, err)
	}
	if len(meta.Fingerprint) < 12 {
		return "", ops.Errorf(ops.CodeBackend, "image import returned no fingerprint")
	}
	return meta.Fingerprint, nil
}
