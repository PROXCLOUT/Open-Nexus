package incus

import (
	"context"
	"log/slog"
	"sort"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/imageapproval"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// BC-04: the node's own anchor for "this image may run here". The list is a root-owned file on the host that the operator edits
// with `sudo nexusd images approve` (cmd/nexusd); nexusd only READS it, on every check. The control plane can see the list
// (image.approvals.list) but no operation writes it. Without a list (no file, wrong owner or mode) nothing is approved.

// approvals reads the current list; without a configured source nothing is approved (fail closed).
func (b *Backend) approvals() *imageapproval.List {
	if b.Approved == nil {
		return &imageapproval.List{State: imageapproval.StateMissing}
	}
	return b.Approved()
}

// ImageApprovals answers image.approvals.list: read only.
func (b *Backend) ImageApprovals(_ context.Context, _ ops.NoArgs) (ops.ImageApprovalsResult, error) {
	return b.approvals().Result(), nil
}

// checkApproved is the check at every start: the instance carries registry/repo and digest it was created from.
// An instance without them (created before this check existed) is not approved.
func (b *Backend) checkApproved(in instance) error {
	if id := in.Config[keyStack]; id != "" { // a stack instance also needs its stack to be on the node's list (revocation halts it)
		if b.stackList().Lookup(id) == nil {
			return ops.Errorf(ops.CodeStackNotApproved, "stack %q is not on the approved-stacks list of this node", id)
		}
	}
	return b.approvals().Check(in.Config[keyImage], in.Config[keyDigest])
}

// ReconcileApprovals stops every running service instance whose image is no longer on the list (the operator revoked it, the
// list is gone or was made insecure): autostart off, stopped, NEVER deleted. Unlike ReconcileServices it looks at nothing else,
// so it is safe to run at any time, also while a deploy is under way (a new instance of a deploy is checked before it is
// created). Returns the names of the instances it stopped.
func (b *Backend) ReconcileApprovals(ctx context.Context) ([]string, error) {
	all, err := b.instances(ctx)
	if err != nil {
		return nil, err
	}
	sort.Slice(all, func(i, j int) bool { return all[i].Name < all[j].Name })
	var stopped []string
	var first error
	for _, in := range all {
		if !isService(in) || b.checkApproved(in) == nil {
			continue
		}
		if in.Status == "Stopped" && in.Config["boot.autostart"] != "true" {
			continue
		}
		slog.Warn("container service instance is stopped: its image is not on the approved-images list", "instance", in.Name, "cell", in.Config[keyParent])
		if err := b.haltInstance(ctx, in); err != nil {
			if first == nil {
				first = err
			}
			continue
		}
		stopped = append(stopped, in.Name)
	}
	return stopped, first
}
