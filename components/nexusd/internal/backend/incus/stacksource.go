package incus

import (
	"context"
	"os"
	"sync"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/compose"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/registry"
)

// StackSource is where the compose file of a stack revision comes from: a git fetch with the deploy key and the pinned host key in
// the throw-away fetch instance (stackbuild.go, ADR-0030 2.2/2.3), no clone on the host. Backend.StackSource is nil unless the
// platform images are configured; tests inject a fake. Without a source a deploy answers backend.error (params.reason = "fetch").
type StackSource interface {
	// Fetch returns the compose file of the commit. It must not return anything but the file of exactly this commit: nexusd compares
	// its SHA-256 with stack.composeSha256 itself.
	Fetch(ctx context.Context, req StackFetch) (StackRevision, error)
}

// StackBuilder builds the image of a service with `build:` from the fetched commit (ADR-0030 4.2) and returns it as an image of the
// node's local registry, with the digest nexusd computed itself. Backend.StackBuilder is nil unless the builder image and the local
// registry are configured; without it a deploy with `build:` answers backend.error (params.reason = "build").
type StackBuilder interface {
	Build(ctx context.Context, req StackBuild) (registry.Image, error)
}

// StackFetch asks for one revision.
type StackFetch struct {
	StackID     string
	Cell        string
	Repo        string // canonical ssh://git@github.com/<owner>/<repo>.git (as approved)
	Ref         string // a concrete ref name (refs/heads/..., refs/tags/...) or a 40 hex commit
	Commit      string // "" resolves Ref to the commit (stack.inspect); else the commit must be reachable from Ref
	KeyPath     string // the private deploy key on the node (copied into the fetch instance by the implementation, never read by anything else)
	SignersPath string // allowed_signers file of the approval line; "" = signatures not required
	MaxBytes    int64  // fetch limit; 0 = 200 MB
	BuildHosts  []string
}

// StackRevision is the result of a fetch.
type StackRevision struct {
	Commit      string // the commit that was fetched (must equal the requested one)
	Compose     []byte
	ComposeName string
	RootFiles   []string    // regular files in the root of the repository (for the warnings of stack.inspect)
	Tree        *SourceTree // the archive of the commit (nil in tests); Close it
}

// Close releases the archive of the revision.
func (r StackRevision) Close() { r.Tree.Release() }

// StackBuild asks for the image of one service.
type StackBuild struct {
	StackID string
	Cell    string
	Service string
	Commit  string
	Build   compose.Build
	Tree    *SourceTree
	Hosts   []string // package hosts of the stack, added to the registries and the defaults
}

// SourceTree is the archive of a fetched commit on the node's disk. It is shared by the deploy and by a build that runs detached from
// it: the file goes when the last holder lets go.
type SourceTree struct {
	Path string // the tar file
	dir  string // removed with the last reference

	mu   sync.Mutex
	refs int
}

// NewSourceTree makes a tree with one reference (the creator's).
func NewSourceTree(dir, path string) *SourceTree { return &SourceTree{Path: path, dir: dir, refs: 1} }

// Retain adds a reference.
func (t *SourceTree) Retain() {
	if t == nil {
		return
	}
	t.mu.Lock()
	t.refs++
	t.mu.Unlock()
}

// Release drops a reference; the last one deletes the file.
func (t *SourceTree) Release() {
	if t == nil {
		return
	}
	t.mu.Lock()
	t.refs--
	last := t.refs == 0
	t.mu.Unlock()
	if last && t.dir != "" {
		_ = os.RemoveAll(t.dir)
	}
}
