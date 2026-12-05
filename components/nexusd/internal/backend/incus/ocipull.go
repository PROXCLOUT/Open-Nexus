package incus

import (
	"context"
	"encoding/json"
	"net/http"
	"net/url"
	"os"
	"path/filepath"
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
	oci, digest := false, false
	for _, e := range srv.APIExtensions {
		oci = oci || e == extOCI
		digest = digest || strings.Contains(e, "digest")
	}
	if !oci || !digest {
		return ops.Errorf(ops.CodeOCIUnsupported, "this Incus has no OCI containers with a pinned digest (API extensions %s and *digest*)", extOCI)
	}
	return nil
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
	Fingerprint  string            `json:"fingerprint"`
	Size         int64             `json:"size"`
	Properties   map[string]string `json:"properties"`
	UpdateSource struct {
		Alias string `json:"alias"`
	} `json:"update_source"`
}

// digestOf reads the digest Incus recorded for an image. PROVISIONAL: which field carries it is a Phase 0 finding; an image
// whose digest cannot be read is treated as a mismatch (fail closed).
func (i incusImage) digestOf() string {
	if d := i.Properties["oci.digest"]; d != "" {
		return d
	}
	if _, d, ok := strings.Cut(i.UpdateSource.Alias, "@"); ok {
		return d
	}
	return ""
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

// ensureImage returns the fingerprint of the image of img (pulled once, then reused): the pull happens only if nexusd's map has
// no live entry for the digest. One pull at a time per node.
func (b *Backend) ensureImage(ctx context.Context, img registry.Image) (string, error) {
	b.pullMu.Lock()
	defer b.pullMu.Unlock()
	digest := img.Ref.Digest
	known := b.readOCIMap()
	if e, ok := known[digest]; ok {
		if err := b.do(ctx, http.MethodGet, "/1.0/images/"+url.PathEscape(e.Fingerprint), nil, nil); err == nil {
			return e.Fingerprint, nil
		}
	}
	srv, err := b.serverInfo(ctx)
	if err != nil {
		return "", err
	}
	if srv.Config["storage.images_volume"] == "" { // images (unpacked as root) must not fill the host's root file system
		return "", ops.Errorf(ops.CodeImagePullFailed, "storage.images_volume is not configured: images would land on the host file system")
	}
	free, err := b.freeSpace(ctx)
	if err != nil {
		return "", err
	}
	min := b.OCIMinFree
	if min == 0 {
		min = defaultMinFree
	}
	if free < min+2*img.Compressed {
		return "", ops.Errorf(ops.CodeImagePullFailed, "not enough free space for the image (%d bytes free)", free)
	}
	limit := b.OCIPullTimeout
	if limit == 0 {
		limit = defaultPullLimit
	}
	pctx, cancel := context.WithTimeout(ctx, limit)
	defer cancel()
	var meta struct {
		Fingerprint string `json:"fingerprint"`
	}
	body := map[string]any{
		"source": map[string]any{"type": "image", "mode": "pull", "protocol": "oci", "server": "https://" + img.Ref.Registry,
			"alias": img.Ref.Repo + "@" + digest},
		"auto_update": false,
	}
	if err := b.do(pctx, http.MethodPost, "/1.0/images", body, &meta); err != nil || len(meta.Fingerprint) < 12 {
		return "", ops.Errorf(ops.CodeImagePullFailed, "pulling %s failed", img.Ref.String())
	}
	var stored incusImage
	if err := b.do(ctx, http.MethodGet, "/1.0/images/"+url.PathEscape(meta.Fingerprint), nil, &stored); err != nil {
		b.dropImage(ctx, meta.Fingerprint)
		return "", ops.Errorf(ops.CodeImagePullFailed, "the pulled image cannot be read back")
	}
	if got := stored.digestOf(); got != digest {
		b.dropImage(ctx, meta.Fingerprint)
		return "", ops.Errorf(ops.CodeImageDigestMismatch, "the pulled image does not carry the requested digest")
	}
	if stored.Size > ops.MaxImageUnpackedBytes {
		b.dropImage(ctx, meta.Fingerprint)
		return "", ops.Errorf(ops.CodeImageTooLarge, "the unpacked image is larger than %d bytes", ops.MaxImageUnpackedBytes)
	}
	known[digest] = ociEntry{Fingerprint: meta.Fingerprint, Registry: img.Ref.Registry, Repo: img.Ref.Repo, Size: stored.Size, PulledAt: time.Now().UTC().Format(time.RFC3339)}
	data, _ := json.MarshalIndent(known, "", "  ")
	if err := fsutil.WriteAtomic(b.ociMapPath(), data, 0o600); err != nil {
		return "", err
	}
	ops.AddMeta(ctx, "image_pulled_digest", digest) // event image.pulled: name, digest, size (identifiers and numbers only)
	ops.AddMeta(ctx, "image_pulled_name", img.Ref.Registry+"/"+img.Ref.Repo)
	ops.AddMeta(ctx, "image_pulled_bytes", stored.Size)
	return meta.Fingerprint, nil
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
