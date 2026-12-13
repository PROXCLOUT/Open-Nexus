package incus

import "context"

// StackSource is where the compose file of a stack revision comes from. Package P1a only defines the seam; P1b implements it in
// the throw-away build instance (git fetch with the deploy key and the pinned host key, no clone on the host, ADR-0030 2.2/2.3) and
// adds the image build for services with `build:`. Until then Backend.StackSource is nil and a deploy with `stack` answers
// backend.unsupported (params.reason = "fetch"); tests inject a fake.
type StackSource interface {
	// Fetch returns the compose file of the commit. It must not return anything but the file of exactly this commit: nexusd compares
	// its SHA-256 with stack.composeSha256 itself.
	Fetch(ctx context.Context, req StackFetch) (StackRevision, error)
}

// StackFetch asks for one revision.
type StackFetch struct {
	StackID    string
	Repo       string // canonical ssh://git@github.com/<owner>/<repo>.git (as approved)
	Ref        string
	Commit     string
	KeyPath    string   // the private deploy key on the node (copied into the build instance by the implementation, never read by anything else)
	BuildHosts []string // egress of the build instance
}

// StackRevision is the result of a fetch.
type StackRevision struct {
	Commit  string // the commit that was fetched (must equal the requested one)
	Compose []byte
}
