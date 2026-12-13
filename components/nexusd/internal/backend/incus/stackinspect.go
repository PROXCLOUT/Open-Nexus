package incus

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"sort"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/compose"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/stackapprove"
)

// StackInspect is stack.inspect (contracts/nexusd-ops.md "Eigene Compose-Stacks"): fetch the ref in a throw-away instance, resolve it
// to a commit, parse the compose file strictly, resolve the tags of pulled images to digests and say which of them this node
// approved. It changes nothing that stays: the fetch instance, its network and the archive are gone when the call returns, and
// nothing is pulled, built or started. The order of the checks is the one of the contract: approval, base check, fetch, signature.
func (b *Backend) StackInspect(ctx context.Context, a ops.StackInspectArgs) (ops.StackInspectResult, error) {
	if err := a.Validate(); err != nil {
		return ops.StackInspectResult{}, err
	}
	parent, err := b.instance(ctx, a.Cell)
	if err != nil {
		return ops.StackInspectResult{}, err
	}
	if parent.Type == "virtual-machine" || parent.Config[keyIsol] != "standard" {
		return ops.StackInspectResult{}, ops.Errorf(ops.CodeRuntimeUnsupportedTier, "stacks are not available in the hardened or dedicated tier")
	}
	if err := b.stackAuthorizeRef(a.StackID, a.Repo, a.Ref); err != nil { // 1. approval, ref rule
		return ops.StackInspectResult{}, err
	}
	if err := b.requireOCI(ctx); err != nil {
		return ops.StackInspectResult{}, err
	}
	if err := b.requireModulesBlocked(); err != nil { // 2. base check
		return ops.StackInspectResult{}, err
	}
	src := b.stackSource()
	if src == nil {
		return ops.StackInspectResult{}, notYet("fetch", "fetching a stack from git")
	}
	ks := b.keyStore()
	signers := ""
	if e := b.stackList().Lookup(a.StackID); e != nil {
		signers = e.Signers
	}
	rev, err := src.Fetch(ctx, StackFetch{StackID: a.StackID, Cell: a.Cell, Repo: a.Repo, Ref: a.Ref, KeyPath: stackapprove.KeyPath(ks.Dir, a.StackID), SignersPath: signers}) // 3, 4
	if err != nil {
		return ops.StackInspectResult{}, err
	}
	defer rev.Close()
	sum := sha256.Sum256(rev.Compose)
	res := ops.StackInspectResult{Commit: rev.Commit, ComposeSHA256: hex.EncodeToString(sum[:]), Violations: []ops.Violation{},
		Images: []ops.StackInspectImage{}, Builds: []ops.StackInspectBuild{}, Warnings: []string{}}
	parsed, err := compose.Parse(string(rev.Compose))
	if err != nil {
		return ops.StackInspectResult{}, err
	}
	if len(parsed.Violations) > 0 { // the model is not trustworthy: report the findings, nothing else
		res.Violations = parsed.Violations
		return res, nil
	}
	stack := parsed.Stack
	res.Compose = stack
	list := b.approvals()
	for _, sv := range stack.Services {
		if sv.Build != nil {
			res.Builds = append(res.Builds, ops.StackInspectBuild{Service: sv.Name, Context: sv.Build.Context, Dockerfile: sv.Build.Dockerfile})
			continue
		}
		ref := ops.ImageRef{Registry: sv.ImageRef.Registry, Repo: sv.ImageRef.Repo, Tag: sv.ImageRef.Tag, Digest: sv.ImageRef.Digest}
		if !ops.RegistryAllowed(ref.Registry, b.registries()) {
			return ops.StackInspectResult{}, ops.Errorf(ops.CodeImageRegistryForbidden, "registry %q is not on the allowlist", ref.Registry)
		}
		img, err := b.resolver().Resolve(ctx, ref)
		if err != nil {
			return ops.StackInspectResult{}, err
		}
		if ref.Digest != "" && img.Ref.Digest != ref.Digest {
			return ops.StackInspectResult{}, ops.Errorf(ops.CodeImageDigestMismatch, "the registry answered with another digest")
		}
		res.Images = append(res.Images, ops.StackInspectImage{Service: sv.Name, Ref: sv.Image, Digest: img.Ref.Digest,
			Approved: img.Ref.Digest != "" && list.Approved(img.Ref.Registry+"/"+img.Ref.Repo, img.Ref.Digest)})
	}
	res.Warnings = inspectWarnings(stack, rev.RootFiles)
	return res, nil
}

// inspectWarnings lists what the repository contains that nexusd never reads (the operator should know), and the keys it dropped.
func inspectWarnings(stack *compose.Stack, rootFiles []string) []string {
	have := map[string]bool{}
	for _, f := range rootFiles {
		have[f] = true
	}
	var out []string
	envFile := false
	for _, sv := range stack.Services {
		for _, f := range sv.EnvFiles {
			if have[f] {
				envFile = true
			}
		}
	}
	if envFile {
		out = append(out, ops.StackWarnEnvFileInRepo)
	}
	if have[".env"] {
		out = append(out, ops.StackWarnDotenvInRepo)
	}
	if len(stack.Ignored) > 0 {
		out = append(out, ops.StackWarnIgnoredKeys)
	}
	sort.Strings(out)
	return out
}
