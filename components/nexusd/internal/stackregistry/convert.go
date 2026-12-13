package stackregistry

import (
	"archive/tar"
	"bufio"
	"compress/gzip"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"hash"
	"io"
	"os"
	"sort"
	"strings"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Converting the archive of the builder into registry blobs. Measured: kaniko writes a docker-format archive (manifest.json, a config
// file, one file per layer; docs/security/messungen/2026-12-13-compose-spike-lauf3.txt A). Incus pulls OCI, so nexusd turns it into an
// OCI manifest itself: layers become gzip blobs (digest of the compressed bytes), the config is kept byte for byte, and the manifest
// is written by nexusd. The digest the stack runs under is therefore computed here, from bytes nexusd has seen, never reported by
// the builder. The diff_ids of the config are checked against the layers (a builder that lies about them fails here).

// Limits bound what a build may produce (ADR-0030 4.3: like ADR-0028 section 3, stricter than the pull limits).
type Limits struct {
	MaxCompressed int64
	MaxUnpacked   int64
	MaxLayers     int
}

// DefaultLimits are the limits of a built image: 2 GB compressed, 8 GB unpacked, 127 layers.
var DefaultLimits = Limits{MaxCompressed: 2 << 30, MaxUnpacked: 8 << 30, MaxLayers: 127}

// ImageConfig is what the deploy needs from the config of the image (entrypoint, command, user, declared ports and volumes).
type ImageConfig struct {
	OS, Arch     string
	User         string
	Entrypoint   []string
	Cmd          []string
	ExposedPorts []string
	Volumes      []string
}

// Converted is the result of an import.
type Converted struct {
	Digest     string // of the manifest nexusd wrote
	Blobs      []string
	Layers     int
	Compressed int64
	Unpacked   int64
	Config     ImageConfig
}

func tooLarge(reason, format string, a ...any) error {
	e := ops.Errorf(ops.CodeImageTooLarge, format, a...)
	e.Params = map[string]any{"reason": reason}
	return e
}

type dockerManifest struct {
	Config string   `json:"Config"`
	Layers []string `json:"Layers"`
}

type ociDescriptor struct {
	MediaType string `json:"mediaType"`
	Digest    string `json:"digest"`
	Size      int64  `json:"size"`
}

type ociManifest struct {
	SchemaVersion int             `json:"schemaVersion"`
	MediaType     string          `json:"mediaType"`
	Config        ociDescriptor   `json:"config"`
	Layers        []ociDescriptor `json:"layers"`
}

const (
	mtManifest = "application/vnd.oci.image.manifest.v1+json"
	mtConfig   = "application/vnd.oci.image.config.v1+json"
	mtLayerGz  = "application/vnd.oci.image.layer.v1.tar+gzip"
	maxSmall   = 4 << 20 // manifest.json and the config file
)

type rawConfig struct {
	Architecture string `json:"architecture"`
	OS           string `json:"os"`
	Config       struct {
		User         string              `json:"User"`
		Entrypoint   []string            `json:"Entrypoint"`
		Cmd          []string            `json:"Cmd"`
		ExposedPorts map[string]struct{} `json:"ExposedPorts"`
		Volumes      map[string]struct{} `json:"Volumes"`
	} `json:"config"`
	RootFS struct {
		Type    string   `json:"type"`
		DiffIDs []string `json:"diff_ids"`
	} `json:"rootfs"`
}

// counter counts bytes and stops a stream that grows past its limit.
type limitWriter struct {
	n, max int64
	reason string
	what   string
}

func (l *limitWriter) Write(p []byte) (int, error) {
	l.n += int64(len(p))
	if l.n > l.max {
		return 0, tooLarge(l.reason, "the built image is larger than %s", l.what)
	}
	return len(p), nil
}

// ImportDockerArchive reads the archive at tarPath and stores the image's blobs. Nothing is recorded in the index (the caller adds the
// image with its binding after this succeeds); blobs of a failed import stay in the store until the next prune.
func (s *Store) ImportDockerArchive(tarPath string, lim Limits) (Converted, error) {
	if lim.MaxLayers == 0 {
		lim = DefaultLimits
	}
	small, man, err := readSmall(tarPath)
	if err != nil {
		return Converted{}, err
	}
	var mans []dockerManifest
	if err := json.Unmarshal(man, &mans); err != nil || len(mans) != 1 {
		return Converted{}, errors.New("the build archive must hold exactly one image")
	}
	dm := mans[0]
	cfgName := strings.TrimPrefix(dm.Config, "./")
	cfgBytes, ok := small[cfgName]
	if !ok {
		return Converted{}, errors.New("the build archive has no config file")
	}
	var cfg rawConfig
	if err := json.Unmarshal(cfgBytes, &cfg); err != nil {
		return Converted{}, errors.New("the config of the built image is not valid JSON")
	}
	if cfg.OS != "linux" {
		return Converted{}, fmt.Errorf("the built image is for %q, not linux", cfg.OS)
	}
	if len(dm.Layers) == 0 || len(dm.Layers) != len(cfg.RootFS.DiffIDs) {
		return Converted{}, errors.New("the layers of the build archive do not match the config")
	}
	if len(dm.Layers) > lim.MaxLayers {
		return Converted{}, tooLarge("layers", "the built image has %d layers, more than %d", len(dm.Layers), lim.MaxLayers)
	}

	// pass 2: every layer once, in archive order
	byName := map[string][]int{}
	for i, l := range dm.Layers {
		n := strings.TrimPrefix(l, "./")
		byName[n] = append(byName[n], i)
	}
	results := make([]*layerDone, len(dm.Layers))
	var compressed, unpacked int64
	f, err := os.Open(tarPath)
	if err != nil {
		return Converted{}, err
	}
	defer f.Close()
	tr := tar.NewReader(f)
	seen := map[string]*layerDone{}
	for {
		h, err := tr.Next()
		if errors.Is(err, io.EOF) {
			break
		}
		if err != nil {
			return Converted{}, fmt.Errorf("the build archive cannot be read: %w", err)
		}
		idx, isLayer := byName[strings.TrimPrefix(h.Name, "./")]
		if !isLayer || h.Typeflag != tar.TypeReg {
			continue
		}
		if prev, dup := seen[h.Name]; dup { // the same file named twice in the manifest
			for _, i := range idx {
				results[i] = prev
			}
			continue
		}
		budgetC := lim.MaxCompressed - compressed
		budgetU := lim.MaxUnpacked - unpacked
		d, err := s.storeLayer(tr, budgetC, budgetU, lim)
		if err != nil {
			return Converted{}, err
		}
		compressed += d.size
		unpacked += d.raw
		r := &d
		seen[h.Name] = r
		for _, i := range idx {
			results[i] = r
		}
	}
	m := ociManifest{SchemaVersion: 2, MediaType: mtManifest}
	var blobs []string
	for i, r := range results {
		if r == nil {
			return Converted{}, fmt.Errorf("layer %q is missing in the build archive", dm.Layers[i])
		}
		if r.diffID != cfg.RootFS.DiffIDs[i] {
			return Converted{}, fmt.Errorf("layer %d does not match the diff_id of the config", i+1)
		}
		m.Layers = append(m.Layers, ociDescriptor{MediaType: mtLayerGz, Digest: r.digest, Size: r.size})
		blobs = append(blobs, r.digest)
	}
	// the unpacked size is counted once per layer entry of the manifest, as Incus unpacks every entry
	unpackedAll := int64(0)
	for _, r := range results {
		unpackedAll += r.raw
	}
	if unpackedAll > lim.MaxUnpacked {
		return Converted{}, tooLarge("unpacked", "the built image is larger than %d bytes unpacked", lim.MaxUnpacked)
	}
	cd, err := s.putBlob(cfgBytes)
	if err != nil {
		return Converted{}, err
	}
	m.Config = ociDescriptor{MediaType: mtConfig, Digest: cd, Size: int64(len(cfgBytes))}
	mb, err := json.Marshal(m)
	if err != nil {
		return Converted{}, err
	}
	md, err := s.putBlob(mb)
	if err != nil {
		return Converted{}, err
	}
	blobs = uniq(append(blobs, cd, md))
	out := Converted{Digest: md, Blobs: blobs, Layers: len(dm.Layers), Compressed: compressed, Unpacked: unpackedAll}
	out.Config = ImageConfig{OS: cfg.OS, Arch: cfg.Architecture, User: cfg.Config.User, Entrypoint: cfg.Config.Entrypoint, Cmd: cfg.Config.Cmd}
	for p := range cfg.Config.ExposedPorts {
		out.Config.ExposedPorts = append(out.Config.ExposedPorts, p)
	}
	for v := range cfg.Config.Volumes {
		out.Config.Volumes = append(out.Config.Volumes, v)
	}
	return out, nil
}

func uniq(in []string) []string {
	seen := map[string]bool{}
	var out []string
	for _, s := range in {
		if !seen[s] {
			seen[s] = true
			out = append(out, s)
		}
	}
	return out
}

// readSmall reads manifest.json and every small .json file (config candidates) in one pass.
func readSmall(tarPath string) (map[string][]byte, []byte, error) {
	f, err := os.Open(tarPath)
	if err != nil {
		return nil, nil, err
	}
	defer f.Close()
	tr := tar.NewReader(f)
	small := map[string][]byte{}
	var man []byte
	for {
		h, err := tr.Next()
		if errors.Is(err, io.EOF) {
			break
		}
		if err != nil {
			return nil, nil, fmt.Errorf("the build archive cannot be read: %w", err)
		}
		if h.Typeflag != tar.TypeReg || h.Size > maxSmall {
			continue
		}
		name := strings.TrimPrefix(h.Name, "./")
		if name == "manifest.json" || strings.HasSuffix(name, ".json") {
			b, err := io.ReadAll(io.LimitReader(tr, maxSmall))
			if err != nil {
				return nil, nil, err
			}
			small[name] = b
			if name == "manifest.json" {
				man = b
			}
		}
	}
	if man == nil {
		return nil, nil, errors.New("the build archive has no manifest.json (not a docker-format archive)")
	}
	return small, man, nil
}

type layerDone struct {
	digest string
	size   int64
	diffID string
	raw    int64
}

// storeLayer writes one layer as a gzip blob. A layer that is already gzip is stored as it is (its digest is the digest of the
// bytes); a plain tar is compressed. Either way diff_id and unpacked size are computed from the uncompressed stream.
func (s *Store) storeLayer(r io.Reader, budgetC, budgetU int64, lim Limits) (layerDone, error) {
	br := bufio.NewReader(r)
	magic, _ := br.Peek(2)
	isGz := len(magic) == 2 && magic[0] == 0x1f && magic[1] == 0x8b
	tmp, err := s.tempFile()
	if err != nil {
		return layerDone{}, err
	}
	defer os.Remove(tmp.Name())
	defer tmp.Close()
	comp := sha256.New()
	cw := &limitWriter{max: budgetC, reason: "compressed", what: fmt.Sprintf("%d bytes compressed", lim.MaxCompressed)}
	dst := io.MultiWriter(tmp, comp, cw)
	diff := sha256.New()
	uw := &limitWriter{max: budgetU, reason: "unpacked", what: fmt.Sprintf("%d bytes unpacked", lim.MaxUnpacked)}
	var raw int64
	if isGz {
		if _, err := io.Copy(dst, br); err != nil {
			return layerDone{}, err
		}
		if _, err := tmp.Seek(0, io.SeekStart); err != nil {
			return layerDone{}, err
		}
		zr, err := gzip.NewReader(tmp)
		if err != nil {
			return layerDone{}, fmt.Errorf("a layer is not valid gzip: %w", err)
		}
		n, err := io.Copy(io.MultiWriter(diff, uw), zr)
		if err != nil {
			return layerDone{}, err
		}
		raw = n
	} else {
		zw := gzip.NewWriter(dst)
		n, err := io.Copy(io.MultiWriter(zw, diff, uw), br)
		if err != nil {
			return layerDone{}, err
		}
		if err := zw.Close(); err != nil {
			return layerDone{}, err
		}
		raw = n
	}
	digest := "sha256:" + hex.EncodeToString(comp.Sum(nil))
	if err := tmp.Sync(); err != nil {
		return layerDone{}, err
	}
	if err := s.commitBlob(tmp.Name(), digest); err != nil {
		return layerDone{}, err
	}
	return layerDone{digest: digest, size: cw.n, diffID: "sha256:" + hex.EncodeToString(diff.Sum(nil)), raw: raw}, nil
}

func (s *Store) commitBlob(tmpName, digest string) error {
	dst := s.BlobPath(digest)
	if _, err := os.Stat(dst); err == nil {
		return nil // identical content already there
	}
	if err := os.Chmod(tmpName, 0o600); err != nil {
		return err
	}
	return os.Rename(tmpName, dst)
}

// Description is what the deploy needs to know about a stored image.
type Description struct {
	Config     ImageConfig
	Layers     int
	Compressed int64
}

// Describe reads the manifest and config blobs of a stored image (the single source for the metadata of a built image, also for
// one that a repeated deploy finds finished).
func (s *Store) Describe(digest string) (Description, error) {
	mb, err := os.ReadFile(s.BlobPath(digest))
	if err != nil {
		return Description{}, err
	}
	var m ociManifest
	if err := json.Unmarshal(mb, &m); err != nil {
		return Description{}, err
	}
	cb, err := os.ReadFile(s.BlobPath(m.Config.Digest))
	if err != nil {
		return Description{}, err
	}
	var cfg rawConfig
	if err := json.Unmarshal(cb, &cfg); err != nil {
		return Description{}, err
	}
	d := Description{Layers: len(m.Layers), Config: ImageConfig{OS: cfg.OS, Arch: cfg.Architecture, User: cfg.Config.User, Entrypoint: cfg.Config.Entrypoint, Cmd: cfg.Config.Cmd}}
	for _, l := range m.Layers {
		d.Compressed += l.Size
	}
	for p := range cfg.Config.ExposedPorts {
		d.Config.ExposedPorts = append(d.Config.ExposedPorts, p)
	}
	for v := range cfg.Config.Volumes {
		d.Config.Volumes = append(d.Config.Volumes, v)
	}
	sort.Strings(d.Config.ExposedPorts)
	sort.Strings(d.Config.Volumes)
	return d, nil
}

// putBlob stores small content and returns its digest.
func (s *Store) putBlob(b []byte) (string, error) {
	var h hash.Hash = sha256.New()
	h.Write(b)
	digest := "sha256:" + hex.EncodeToString(h.Sum(nil))
	tmp, err := s.tempFile()
	if err != nil {
		return "", err
	}
	defer os.Remove(tmp.Name())
	if _, err := tmp.Write(b); err != nil {
		tmp.Close()
		return "", err
	}
	if err := tmp.Close(); err != nil {
		return "", err
	}
	return digest, s.commitBlob(tmp.Name(), digest)
}
