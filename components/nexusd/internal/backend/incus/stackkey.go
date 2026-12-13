package incus

import (
	"context"
	"strings"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/stackapprove"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/stackfetch"
)

// Deploy keys and the approval list of operator stacks (ADR-0030 2.1 and 2.4). The keys are generated in Go on the node and never
// leave it (only the public half is answered); the list is the node's own anchor: nexusd reads it on every check and no operation
// writes it.

// stackList reads the current list of approved stacks; without a configured source nothing is approved (fail closed).
func (b *Backend) stackList() *stackapprove.List {
	if b.StackApproved == nil {
		return &stackapprove.List{State: stackapprove.StateMissing}
	}
	return b.StackApproved()
}

func (b *Backend) keyStore() stackapprove.KeyStore {
	ks := b.StackKeys
	if ks.Dir == "" {
		ks.Dir = stackapprove.DefaultKeysDir
	}
	if ks.Probe == nil {
		if src := b.stackSource(); src != nil {
			ks.Probe = func(ctx context.Context, stackID, nextKeyPath string) error {
				return b.probeFetch(ctx, src, stackID, nextKeyPath)
			}
		}
	}
	return ks
}

// probeFetch is the probe of a key rotation (ADR-0030 5): a fetch of the approved ref with the NEXT key, in the same throw-away
// instance as a deploy fetch (where git runs). Only the outcome counts; the archive is dropped at once. Signatures are not asked
// here: the probe says whether the key can read, not whether the commit is signed.
func (b *Backend) probeFetch(ctx context.Context, src StackSource, stackID, nextKeyPath string) error {
	e := b.stackList().Lookup(stackID)
	if e == nil {
		return ops.Errorf(ops.CodeStackNotApproved, "stack %q is not on the approved-stacks list of this node", stackID)
	}
	ref := e.Ref
	if strings.Contains(ref, "*") { // a tag pattern names no ref that could be fetched: the key stays pending
		return ops.Errorf(ops.CodeStackRefNotAllowed, "the approval of %q is a tag pattern: the probe needs a branch or a commit", stackID)
	}
	rev, err := src.Fetch(ctx, StackFetch{StackID: stackID, Repo: e.Repo, Ref: ref, KeyPath: nextKeyPath, MaxBytes: stackfetch.MaxBytes})
	if err != nil {
		return err
	}
	rev.Close()
	return nil
}

// StackKeyCreate makes the deploy key of a stack (the same key again when there is one).
func (b *Backend) StackKeyCreate(_ context.Context, a ops.StackKeyArgs) (ops.StackKeyResult, error) {
	return b.keyStore().Create(a.StackID)
}

// StackKeyRotate prepares a new key (pending); a second call promotes it when the probe fetch passes.
func (b *Backend) StackKeyRotate(ctx context.Context, a ops.StackKeyArgs) (ops.StackKeyResult, error) {
	return b.keyStore().Rotate(ctx, a.StackID)
}

// StackKeyDelete removes the key and its directory.
func (b *Backend) StackKeyDelete(_ context.Context, a ops.StackKeyArgs) (ops.Empty, error) {
	return ops.Empty{}, b.keyStore().Delete(a.StackID)
}

// StackApprovals answers stack.approvals.list: read only.
func (b *Backend) StackApprovals(_ context.Context, _ ops.NoArgs) (ops.StackApprovalsResult, error) {
	return b.stackList().Result(), nil
}
