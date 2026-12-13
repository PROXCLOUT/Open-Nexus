// Package stackregistry is the local image store of built stack images and the read-only OCI distribution endpoint on loopback
// that serves it to Incus (ADR-0030 4.2, measured in docs/security/messungen/2026-12-13-compose-spike-lauf3.txt, B: Incus cannot
// import an OCI archive, but it pulls `<registry>/<repo>@sha256:...` from a loopback registry whose self-signed certificate is trusted
// only through certs.d for exactly this host and port). Pure Go, no os/exec.
//
// What it serves: the images this node built, nothing else; only by digest (a tag is never answered); read only (every method but
// GET and HEAD is refused). nexusd computes the digests itself from the archive the builder produced (convert.go).
package stackregistry

import (
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strings"
	"sync"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/fsutil"
)

// Image is one built image and what it is bound to (ADR-0030 4.2): only the stack it was built for may start it.
type Image struct {
	Stack   string   `json:"stack"`
	Service string   `json:"service"`
	Commit  string   `json:"commit"`
	Repo    string   `json:"repo"`    // "<stackId>/<service>": the repository name Incus asks for
	Digest  string   `json:"digest"`  // sha256:<hex> of the manifest
	Key     string   `json:"key"`     // hash of the build inputs (commit, context, dockerfile, args, target): a repeated deploy finds the finished build
	Blobs   []string `json:"blobs"`   // manifest, config and layers
	BuiltAt string   `json:"builtAt"` // RFC 3339
	Size    int64    `json:"size"`    // compressed bytes
	// Unpacked is the sum of the layer sizes (uncompressed tar sizes).
	Unpacked int64 `json:"unpacked"`
}

var (
	digestRe = regexp.MustCompile(`^sha256:[0-9a-f]{64}$`)
	repoRe   = regexp.MustCompile(`^st-[0-9a-hjkmnp-tv-z]{26}/[a-z][a-z0-9-]{0,30}$`)
)

// ValidDigest reports whether s is a sha256 digest.
func ValidDigest(s string) bool { return digestRe.MatchString(s) }

// RepoName is the repository name of a built image.
func RepoName(stackID, service string) string { return stackID + "/" + service }

// Store is the directory of the store: blobs/sha256/<hex>, tmp/ and images.json.
type Store struct {
	dir string
	now func() time.Time

	mu     sync.Mutex
	images []Image
}

// Open creates the directory (0700) and reads the index. A damaged index is an error: nothing is served from a store nexusd cannot
// read (the images can be built again).
func Open(dir string) (*Store, error) {
	for _, d := range []string{dir, filepath.Join(dir, "blobs", "sha256"), filepath.Join(dir, "tmp")} {
		if err := os.MkdirAll(d, 0o700); err != nil {
			return nil, err
		}
	}
	s := &Store{dir: dir, now: time.Now}
	data, err := os.ReadFile(s.indexPath())
	switch {
	case errors.Is(err, os.ErrNotExist):
	case err != nil:
		return nil, err
	default:
		if err := json.Unmarshal(data, &s.images); err != nil {
			return nil, fmt.Errorf("the image index of the local registry is damaged: %w", err)
		}
	}
	// stale temp files of an earlier crash
	if ents, err := os.ReadDir(filepath.Join(dir, "tmp")); err == nil {
		for _, e := range ents {
			_ = os.Remove(filepath.Join(dir, "tmp", e.Name()))
		}
	}
	return s, nil
}

// Dir is the directory of the store.
func (s *Store) Dir() string { return s.dir }

func (s *Store) indexPath() string { return filepath.Join(s.dir, "images.json") }

// BlobPath is the file of a blob ("" for anything that is not a sha256 digest).
func (s *Store) BlobPath(digest string) string {
	if !ValidDigest(digest) {
		return ""
	}
	return filepath.Join(s.dir, "blobs", "sha256", strings.TrimPrefix(digest, "sha256:"))
}

func (s *Store) tempFile() (*os.File, error) {
	return os.CreateTemp(filepath.Join(s.dir, "tmp"), "blob-*")
}

func (s *Store) saveLocked() error {
	data, err := json.MarshalIndent(s.images, "", "  ")
	if err != nil {
		return err
	}
	return fsutil.WriteAtomic(s.indexPath(), data, 0o600)
}

// Add records a built image (the same stack, service and digest replaces the earlier record).
func (s *Store) Add(img Image) error {
	if !repoRe.MatchString(img.Repo) || img.Repo != RepoName(img.Stack, img.Service) || !ValidDigest(img.Digest) {
		return fmt.Errorf("invalid image record")
	}
	for _, b := range img.Blobs {
		if _, err := os.Stat(s.BlobPath(b)); err != nil {
			return fmt.Errorf("blob %s of the image is not in the store", b)
		}
	}
	if img.BuiltAt == "" {
		img.BuiltAt = s.now().UTC().Format(time.RFC3339)
	}
	s.mu.Lock()
	defer s.mu.Unlock()
	kept := s.images[:0:0]
	for _, i := range s.images {
		if !(i.Stack == img.Stack && i.Service == img.Service && i.Digest == img.Digest) {
			kept = append(kept, i)
		}
	}
	s.images = append(kept, img)
	return s.saveLocked()
}

// Has reports whether the stack has a built image with this digest: the check at every start of a built instance.
func (s *Store) Has(stackID, digest string) bool {
	s.mu.Lock()
	defer s.mu.Unlock()
	for _, i := range s.images {
		if i.Stack == stackID && i.Digest == digest {
			return true
		}
	}
	return false
}

// HasDigest reports whether any stack has a built image with this digest.
func (s *Store) HasDigest(digest string) bool {
	s.mu.Lock()
	defer s.mu.Unlock()
	for _, i := range s.images {
		if i.Digest == digest {
			return true
		}
	}
	return false
}

// FindBuild returns the finished build of a service for the given build key.
func (s *Store) FindBuild(stackID, service, key string) (Image, bool) {
	s.mu.Lock()
	defer s.mu.Unlock()
	for i := len(s.images) - 1; i >= 0; i-- {
		im := s.images[i]
		if im.Stack == stackID && im.Service == service && im.Key == key {
			return im, true
		}
	}
	return Image{}, false
}

// lookup finds the image of a repository by manifest digest.
func (s *Store) lookup(repo, digest string) (Image, bool) {
	s.mu.Lock()
	defer s.mu.Unlock()
	for _, i := range s.images {
		if i.Repo == repo && i.Digest == digest {
			return i, true
		}
	}
	return Image{}, false
}

// blobOf reports whether the digest is a blob of an image of this repository.
func (s *Store) blobOf(repo, digest string) bool {
	s.mu.Lock()
	defer s.mu.Unlock()
	for _, i := range s.images {
		if i.Repo != repo {
			continue
		}
		for _, b := range i.Blobs {
			if b == digest {
				return true
			}
		}
	}
	return false
}

// Images lists the records, oldest first.
func (s *Store) Images() []Image {
	s.mu.Lock()
	defer s.mu.Unlock()
	return append([]Image(nil), s.images...)
}

// PruneGrace: Prune leaves images that were built less than this long ago (a deploy that built them may still be running).
const PruneGrace = 30 * time.Minute

// Prune drops the images of a stack whose digest is not in keep (the last three revisions of the stack stay, ADR-0030 6), then
// every blob no image refers to. It returns the number of images and blobs removed.
func (s *Store) Prune(stackID string, keep map[string]bool) (images, blobs int, err error) {
	s.mu.Lock()
	defer s.mu.Unlock()
	kept := s.images[:0:0]
	for _, i := range s.images {
		young := false // a build that finished a moment ago may belong to a deploy that is still running
		if t, err := time.Parse(time.RFC3339, i.BuiltAt); err == nil && s.now().Sub(t) < PruneGrace {
			young = true
		}
		if i.Stack == stackID && !keep[i.Digest] && !young {
			images++
			continue
		}
		kept = append(kept, i)
	}
	if images == 0 {
		return 0, 0, nil
	}
	s.images = kept
	if err := s.saveLocked(); err != nil {
		return 0, 0, err
	}
	live := map[string]bool{}
	for _, i := range s.images {
		for _, b := range i.Blobs {
			live[strings.TrimPrefix(b, "sha256:")] = true
		}
	}
	dir := filepath.Join(s.dir, "blobs", "sha256")
	ents, err := os.ReadDir(dir)
	if err != nil {
		return images, 0, err
	}
	sort.Slice(ents, func(i, j int) bool { return ents[i].Name() < ents[j].Name() })
	for _, e := range ents {
		if !live[e.Name()] {
			if os.Remove(filepath.Join(dir, e.Name())) == nil {
				blobs++
			}
		}
	}
	return images, blobs, nil
}

// DeleteStack drops every image of a stack (stack deleted) and the blobs that no other image uses.
func (s *Store) DeleteStack(stackID string) error {
	old := s.now
	s.now = func() time.Time { return time.Now().Add(100 * PruneGrace) } // deleting a stack takes everything, young or not
	defer func() { s.now = old }()
	_, _, err := s.Prune(stackID, nil)
	return err
}
