package incus

import (
	"context"
	"encoding/json"
	"log/slog"
	"net/http"
	"net/url"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/fsutil"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/registry"
)

// Pulling container images (ADR-0028 3). Incus does the pull (as root, it unpacks the layers: that is why everything that
// can be checked from the manifest is checked BEFORE, by nexusd's own registry client). nexusd pulls by digest only, one pull
// per node at a time, with a timeout and a minimum of free space, verifies the digest Incus stored, checks the unpacked size
// and keeps its own digest -> fingerprint map (oci-images.json). auto_update is always false.

// ImageResolver is the part of the registry client the backend uses (tests inject a fake; no network in tests).
type ImageResolver interface {
	Resolve(ctx context.Context, ref ops.ImageRef) (registry.Image, error)
}

const (
	ociMapFile       = "oci-images.json"
	defaultMinFree   = int64(5) << 30
	defaultPullLimit = 20 * time.Minute
)

type ociEntry struct {
	Fingerprint string `json:"fingerprint"`
	Registry    string `json:"registry"`
	Repo        string `json:"repo"`
	Size        int64  `json:"size"`
	PulledAt    string `json:"pulledAt"`
}

func (b *Backend) ociMapPath() string { return filepath.Join(b.NodeDir, ociMapFile) }

func (b *Backend) readOCIMap() map[string]ociEntry {
	m := map[string]ociEntry{}
	if data, err := os.ReadFile(b.ociMapPath()); err == nil {
		_ = json.Unmarshal(data, &m)
	}
	return m
}

// resolver returns the registry client (default: the allowlist of the contract).
func (b *Backend) resolver() ImageResolver {
	if b.Images != nil {
		return b.Images
	}
	b.imagesOnce.Do(func() { b.Images = registry.New(b.registries()) })
	return b.Images
}

// registries is the allowlist of this node. It can only be narrowed (ImageRegistries), never widened beyond the contract.
func (b *Backend) registries() []string {
	if b.ImageRegistries == nil {
		return ops.DefaultRegistryAllowlist
	}
	var out []string
	for _, r := range b.ImageRegistries {
		if ops.RegistryAllowed(r, ops.DefaultRegistryAllowlist) {
			out = append(out, r)
		}
	}
	return out
}

// requireOCI detects OCI support from the API extensions of the running Incus (never from a version number).
func (b *Backend) requireOCI(ctx context.Context) error {
	srv, err := b.serverInfo(ctx)
	if err != nil {
		return err
	}
	for _, e := range srv.APIExtensions {
		if e == extOCI {
			return nil
		}
	}
	return ops.Errorf(ops.CodeOCIUnsupported, "this Incus has no OCI containers (API extension %s)", extOCI)
}

type serverInfo struct {
	APIExtensions []string          `json:"api_extensions"`
	Config        map[string]string `json:"config"`
}

func (b *Backend) serverInfo(ctx context.Context) (serverInfo, error) {
	var s serverInfo
	err := b.do(ctx, http.MethodGet, "/1.0", nil, &s)
	return s, err
}

type incusImage struct {
	Fingerprint string            `json:"fingerprint"`
	Size        int64             `json:"size"`
	Properties  map[string]string `json:"properties"`
}

var pinnedID = regexp.MustCompile(`^([a-z0-9][a-z0-9._/-]*)@(sha256:[0-9a-f]{64})$`)

// verifyPulledDigest checks the digest Incus recorded for a pulled image. Measured on Incus 7.0.2 (M5): for a pull by DIGEST Incus
// records the image property "id" (and the instance key image.id) as "<repo>@sha256:<64 hex>". For a pull by TAG it depends on the
// registry: registry.gitlab.com gave repo@digest (run 5), docker.io gave the tag echo "library/postgres:16" (run 7, 2026-12-13), and a
// later pull by digest reused that cached image with the tag id. Such an image fails this check (fail closed, never accepted). The repo has no registry host (docker.io official images: "library/<name>",
// which ops.ParseImage puts in ImageRef.Repo). The id is not the image fingerprint (that is Incus' hash of the unpacked image).
// Both parts must equal what nexusd asked for. A missing or different value is a mismatch (fail closed). There is NO fallback to
// update_source.alias: that is the text nexusd sent itself, comparing it would always be true (BC-09, BC-32).
func (i incusImage) verifyPulledDigest(repo, digest string) bool {
	m := pinnedID.FindStringSubmatch(i.Properties["id"])
	return m != nil && m[1] == repo && m[2] == digest
}

// freeSpace is the free space of the storage pool (unreadable: error, the pull does not start).
func (b *Backend) freeSpace(ctx context.Context) (int64, error) {
	var r struct {
		Space struct{ Used, Total int64 } `json:"space"`
	}
	if err := b.do(ctx, http.MethodGet, "/1.0/storage-pools/"+url.PathEscape(b.Pool)+"/resources", nil, &r); err != nil || r.Space.Total <= 0 {
		return 0, ops.Errorf(ops.CodeImagePullFailed, "the free space of the storage pool cannot be read")
	}
	return r.Space.Total - r.Space.Used, nil
}

// pullCall is one pull in flight (per digest). It runs detached from the call that started it (see ensureImage).
type pullCall struct {
	done chan struct{}
	fp   string
	res  pullDone
	err  error
}

// pullDone is what a finished pull reports (for the event image.pulled).
type pullDone struct {
	digest, name string
	bytes        int64
}

func (b *Backend) pullLimit() time.Duration {
	if b.OCIPullTimeout > 0 {
		return b.OCIPullTimeout
	}
	return defaultPullLimit
}

// knownImage: nexusd's map has a live entry for the digest.
func (b *Backend) knownImage(ctx context.Context, digest string) (string, bool) {
	if e, ok := b.readOCIMap()[digest]; ok {
		if err := b.do(ctx, http.MethodGet, "/1.0/images/"+url.PathEscape(e.Fingerprint), nil, nil); err == nil {
			return e.Fingerprint, true
		}
	}
	return "", false
}

// ensureImage returns the fingerprint of the image of img (pulled once, then reused): the pull happens only if nexusd's map has
// no live entry for the digest. One pull at a time per node.
//
// The pull runs DETACHED from the call (BC-03): a call lasts at most opTimeout (140 s) while a pull may take up to the pull
// limit (20 minutes, contract). The pull keeps its own deadline and verifies and records the image on its own; the call waits
// for it. If the call ends first, it fails with image.pull_failed (409) and says that the pull goes on; a repeated
// workload.deploy finds the finished image (or joins the running pull). A pull is never cut off by a call that ends.
func (b *Backend) ensureImage(ctx context.Context, img registry.Image) (string, error) {
	digest := img.Ref.Digest
	if err := b.approvals().Check(img.Ref.Registry+"/"+img.Ref.Repo, digest); err != nil { // BC-04: no pull, no reuse of a pulled image, for an unapproved one
		return "", err
	}
	if fp, ok := b.knownImage(ctx, digest); ok {
		return fp, nil
	}
	b.pullFlightMu.Lock()
	if b.pullFlight == nil {
		b.pullFlight = map[string]*pullCall{}
	}
	c := b.pullFlight[digest]
	if c == nil {
		c = &pullCall{done: make(chan struct{})}
		b.pullFlight[digest] = c
		pbase := context.WithoutCancel(ctx) // the deadline of the pull starts when the pull does (BC-28), not while it waits for the lock
		go func() {
			c.fp, c.res, c.err = b.pullImage(pbase, img)
			if c.err != nil {
				slog.Warn("image pull failed", "digest", digest, "err", c.err)
			}
			b.pullFlightMu.Lock()
			delete(b.pullFlight, digest)
			b.pullFlightMu.Unlock()
			close(c.done)
		}()
	}
	b.pullFlightMu.Unlock()
	select {
	case <-c.done:
		if c.err != nil {
			return "", c.err
		}
		ops.AddMeta(ctx, "image_pulled_digest", c.res.digest) // event image.pulled: name, digest, size (identifiers and numbers only)
		ops.AddMeta(ctx, "image_pulled_name", c.res.name)
		ops.AddMeta(ctx, "image_pulled_bytes", c.res.bytes)
		return c.fp, nil
	case <-ctx.Done():
		return "", ops.Errorf(ops.CodeImagePullFailed, "the image pull did not finish within this operation; it goes on in the background (up to %s): repeat workload.deploy", b.pullLimit())
	}
}

// imagesVolumeQuota checks that the volume behind storage.images_volume ("<pool>/<volume>") exists and has a size limit.
// Measured on Incus 7.0.2 (2026-12-13, hostile-image runs 3 and fill): the volume holds the PACKED image (fill: 512 MiB of random
// data -> +513 MiB in the volume, image size field 512 MiB; a gzip bomb of 1 GiB zeros -> ~1 MiB, size field 0). The unpacked
// tree lands in the pool (image volume and instance root), not in this volume. So this quota bounds the download, not the unpack.
// The unpack is bounded by the instance root disk quota (fill: 256 MiB root quota -> instance creation fails with "Disk quota
// exceeded"; serviceBody/diskAllowed refuse a missing quota) and, for the cached image volume in the pool, only by the pool.
func (b *Backend) imagesVolumeQuota(ctx context.Context, setting string) error {
	pool, vol, ok := strings.Cut(setting, "/")
	if !ok || pool == "" || vol == "" || strings.Contains(vol, "/") {
		return ops.Errorf(ops.CodeImagePullFailed, "storage.images_volume has an unexpected shape")
	}
	var v struct {
		Config map[string]string `json:"config"`
	}
	p := "/1.0/storage-pools/" + url.PathEscape(pool) + "/volumes/custom/" + url.PathEscape(vol)
	if err := b.do(ctx, http.MethodGet, p, nil, &v); err != nil {
		return ops.Errorf(ops.CodeImagePullFailed, "the images volume cannot be read")
	}
	if q := strings.TrimSpace(v.Config["size"]); q == "" || q == "0" || strings.HasPrefix(q, "0B") {
		return ops.Errorf(ops.CodeImagePullFailed, "the images volume has no quota: an image tarball could fill the pool")
	}
	return nil
}

// pullImage does the pull (under the node-wide pull lock), verifies and records the image.
func (b *Backend) pullImage(base context.Context, img registry.Image) (string, pullDone, error) {
	b.pullMu.Lock()
	defer b.pullMu.Unlock()
	pctx, cancelPull := context.WithTimeout(base, b.pullLimit()) // BC-28: counted from here, after the wait for the node-wide lock
	defer cancelPull()
	digest := img.Ref.Digest
	// the wait may have been long: the list may have changed since ensureImage looked at it (BC-28)
	if err := b.approvals().Check(img.Ref.Registry+"/"+img.Ref.Repo, digest); err != nil {
		return "", pullDone{}, err
	}
	if fp, ok := b.knownImage(pctx, digest); ok { // another call finished it while this one waited for the lock
		return fp, pullDone{}, nil
	}
	srv, err := b.serverInfo(pctx)
	if err != nil {
		return "", pullDone{}, err
	}
	if srv.Config["storage.images_volume"] == "" { // images (unpacked as root) must not fill the host's root file system
		return "", pullDone{}, ops.Errorf(ops.CodeImagePullFailed, "storage.images_volume is not configured: image tarballs would land on the host file system")
	}
	if err := b.imagesVolumeQuota(pctx, srv.Config["storage.images_volume"]); err != nil {
		return "", pullDone{}, err
	}
	free, err := b.freeSpace(pctx)
	if err != nil {
		return "", pullDone{}, err
	}
	min := b.OCIMinFree
	if min == 0 {
		min = defaultMinFree
	}
	if free < min+2*img.Compressed {
		return "", pullDone{}, ops.Errorf(ops.CodeImagePullFailed, "not enough free space for the image (%d bytes free)", free)
	}
	var meta struct {
		Fingerprint string `json:"fingerprint"`
	}
	body := map[string]any{
		"source": map[string]any{"type": "image", "mode": "pull", "protocol": "oci", "server": "https://" + img.Ref.Registry,
			"alias": img.Ref.Repo + "@" + digest},
		"auto_update": false,
	}
	if err := b.do(pctx, http.MethodPost, "/1.0/images", body, &meta); err != nil || len(meta.Fingerprint) < 12 {
		return "", pullDone{}, ops.Errorf(ops.CodeImagePullFailed, "pulling %s failed", img.Ref.String())
	}
	// the clean-up of a refused image must work although the pull deadline may be gone
	cctx, cancel := context.WithTimeout(context.WithoutCancel(pctx), time.Minute)
	defer cancel()
	var stored incusImage
	if err := b.do(cctx, http.MethodGet, "/1.0/images/"+url.PathEscape(meta.Fingerprint), nil, &stored); err != nil {
		b.dropImage(cctx, meta.Fingerprint)
		return "", pullDone{}, ops.Errorf(ops.CodeImagePullFailed, "the pulled image cannot be read back")
	}
	if !stored.verifyPulledDigest(img.Ref.Repo, digest) {
		b.dropImage(cctx, meta.Fingerprint)
		return "", pullDone{}, ops.Errorf(ops.CodeImageDigestMismatch, "the pulled image does not carry the requested digest")
	}
	// Unpacked size, as far as it can be known (BC-06): the Incus "size" field (PROVISIONAL: Phase 0 finds out whether it is the
	// archive or the unpacked tree) and the growth of the pool's used space during the pull. Both are checked AFTER the pull;
	// the images volume (checked above) bounds only the packed download on Incus 7.0.2 (measured 2026-12-13); the hard bound of
	// the unpacked tree is the root disk quota of the instance the image is started in (measured: fill fails over 256 MiB). Remaining gap: a bomb is unpacked before it is noticed (the pull
	// only checks free space beforehand), and btrfs compression hides a compressible bomb from the pool numbers.
	unpacked := stored.Size
	if after, err := b.freeSpace(cctx); err == nil && free-after > unpacked {
		unpacked = free - after
	}
	if unpacked > ops.MaxImageUnpackedBytes {
		b.dropImage(cctx, meta.Fingerprint)
		return "", pullDone{}, ops.Errorf(ops.CodeImageTooLarge, "the unpacked image is larger than %d bytes", ops.MaxImageUnpackedBytes)
	}
	known := b.readOCIMap()
	known[digest] = ociEntry{Fingerprint: meta.Fingerprint, Registry: img.Ref.Registry, Repo: img.Ref.Repo, Size: unpacked, PulledAt: time.Now().UTC().Format(time.RFC3339)}
	data, _ := json.MarshalIndent(known, "", "  ")
	if err := fsutil.WriteAtomic(b.ociMapPath(), data, 0o600); err != nil {
		return "", pullDone{}, err
	}
	return meta.Fingerprint, pullDone{digest: digest, name: img.Ref.Registry + "/" + img.Ref.Repo, bytes: unpacked}, nil
}

func (b *Backend) dropImage(ctx context.Context, fp string) {
	_ = b.do(ctx, http.MethodDelete, "/1.0/images/"+url.PathEscape(fp), nil, nil)
}

// ImageResolve reads the metadata of an image (Phase 1: operator only, enforced by the api layer). Nothing is pulled or started.
func (b *Backend) ImageResolve(ctx context.Context, a ops.ImageResolveArgs) (ops.ImageResolveResult, error) {
	ref, err := ops.ParseImage(a.Name, a.Tag, a.Digest)
	if err != nil {
		return ops.ImageResolveResult{}, err
	}
	if !ops.RegistryAllowed(ref.Registry, b.registries()) {
		return ops.ImageResolveResult{}, ops.Errorf(ops.CodeImageRegistryForbidden, "registry %q is not on the allowlist", ref.Registry)
	}
	img, err := b.resolver().Resolve(ctx, ref)
	if err != nil {
		return ops.ImageResolveResult{}, err
	}
	return ops.ImageResolveResult{
		Name: ref.Registry + "/" + ref.Repo, Digest: img.Ref.Digest, Registry: ref.Registry, OS: img.OS, Arch: img.Arch,
		Entrypoint: nonNil(img.Entrypoint), Cmd: nonNil(img.Cmd), User: img.User, ExposedPorts: nonNil(img.ExposedPorts), Volumes: nonNil(img.Volumes),
		SizeBytes: img.Compressed, LayerCount: img.Layers, Trust: ops.ImageTrust(ref),
	}, nil
}
