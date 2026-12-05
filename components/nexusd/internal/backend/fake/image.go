package fake

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/imageapproval"
	"strings"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Container services (ADR-0028) in the simulation: the checks of the incus backend that need no host (registry allowlist,
// tier, declared ports). Nothing is pulled or started. image.resolve answers with a stable made-up manifest.

// ImageResolve answers for any allowlisted image; the digest is derived from the reference so it is stable.
func (b *Backend) ImageResolve(_ context.Context, a ops.ImageResolveArgs) (ops.ImageResolveResult, error) {
	ref, err := ops.ParseImage(a.Name, a.Tag, a.Digest)
	if err != nil {
		return ops.ImageResolveResult{}, err
	}
	if !ops.RegistryAllowed(ref.Registry, ops.DefaultRegistryAllowlist) {
		return ops.ImageResolveResult{}, ops.Errorf(ops.CodeImageRegistryForbidden, "registry %q is not on the allowlist", ref.Registry)
	}
	digest := ref.Digest
	if digest == "" {
		sum := sha256.Sum256([]byte(ref.Registry + "/" + ref.Repo + ":" + ref.Tag))
		digest = "sha256:" + hex.EncodeToString(sum[:])
	}
	return ops.ImageResolveResult{
		Name: ref.Registry + "/" + ref.Repo, Digest: digest, Registry: ref.Registry, OS: "linux", Arch: "amd64",
		Entrypoint: []string{}, Cmd: []string{}, User: "", ExposedPorts: []string{"8080/tcp"}, Volumes: []string{},
		SizeBytes: 50 << 20, LayerCount: 4, Trust: ops.ImageTrust(ref),
	}, nil
}

// imageDeployChecks: the rules of a container deploy that do not need a host (the caller holds b.mu).
func (b *Backend) imageDeployChecks(a ops.DeployArgs) error {
	if c, ok := b.st.Cells[a.Cell]; ok && c.Isolation != "standard" {
		return ops.Errorf(ops.CodeRuntimeUnsupportedTier, "container services are not available in the hardened or dedicated tier")
	}
	if a.Image == nil || a.Image.Digest == "" {
		return ops.Errorf(ops.CodeImageUnpinned, "runtime image needs image.digest")
	}
	ref, err := ops.ParseImage(a.Image.Name, a.Image.Tag, a.Image.Digest)
	if err != nil {
		return err
	}
	if !ops.RegistryAllowed(ref.Registry, ops.DefaultRegistryAllowlist) {
		return ops.Errorf(ops.CodeImageRegistryForbidden, "registry %q is not on the allowlist", ref.Registry)
	}
	return b.checkImageApproved(ref.Registry + "/" + ref.Repo + "@" + ref.Digest)
}

// ImageApprovals answers image.approvals.list from the same list file the incus backend reads (read-only; the operator writes it
// with `nexusd images approve`). Without a configured list the simulation answers "missing".
func (b *Backend) ImageApprovals(_ context.Context, _ ops.NoArgs) (ops.ImageApprovalsResult, error) {
	if b.Approved == nil {
		return (&imageapproval.List{State: imageapproval.StateMissing}).Result(), nil
	}
	return b.Approved().Result(), nil
}

// checkImageApproved is BC-04 in the simulation. Approved == nil switches the check OFF (tests of other topics, plain development);
// nexusd's main always sets it, so the dev stack behaves like a real node.
func (b *Backend) checkImageApproved(key string) error {
	if b.Approved == nil {
		return nil
	}
	name, digest, _ := strings.Cut(key, "@")
	return b.Approved().Check(name, digest)
}
