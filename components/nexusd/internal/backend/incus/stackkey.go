package incus

import (
	"context"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/stackapprove"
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
	return ks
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
