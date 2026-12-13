package fake

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"os"
	"path/filepath"
	"strings"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/stackapprove"
)

// Simulation of private git repositories (ADR-0031): the same key store as the real backend (keys are generated in Go, only the
// public half is answered) and a fetch that reads nothing. Test repositories: a name containing "denied" is a repository the key
// is not added to (git.auth_failed), the ref "fake-noref" does not exist (git.ref_not_found).

func (b *Backend) gitKeys(cell string) stackapprove.KeyStore {
	return stackapprove.KeyStore{Dir: filepath.Join(b.dir, "gitkeys", cell), UID: os.Geteuid(), ValidID: ops.ValidService,
		Missing: func(service string) error {
			e := ops.Errorf(ops.CodeGitKeyMissing, "no deploy key for this service on this node")
			e.Params = map[string]any{"service": service}
			return e
		}}
}

func gitKey(r ops.StackKeyResult, created bool) ops.GitKeyResult {
	return ops.GitKeyResult{PublicKey: r.PublicKey, Fingerprint: r.Fingerprint, Created: created}
}

// GitKeyCreate makes (or returns) the deploy key of a service.
func (b *Backend) GitKeyCreate(_ context.Context, a ops.GitKeyArgs) (ops.GitKeyResult, error) {
	ks := b.gitKeys(a.Cell)
	_, statErr := os.Lstat(stackapprove.KeyPath(ks.Dir, a.Service))
	r, err := ks.Create(a.Service)
	return gitKey(r, statErr != nil && err == nil), err
}

// GitKeyRotate replaces the key at once.
func (b *Backend) GitKeyRotate(_ context.Context, a ops.GitKeyArgs) (ops.GitKeyResult, error) {
	ks := b.gitKeys(a.Cell)
	if _, err := os.Lstat(filepath.Join(ks.Dir, a.Service)); err != nil {
		return ops.GitKeyResult{}, ks.Missing(a.Service)
	}
	if err := ks.Delete(a.Service); err != nil {
		return ops.GitKeyResult{}, err
	}
	r, err := ks.Create(a.Service)
	return gitKey(r, err == nil), err
}

// GitKeyDelete removes the key.
func (b *Backend) GitKeyDelete(_ context.Context, a ops.GitKeyArgs) (ops.Empty, error) {
	return ops.Empty{}, b.gitKeys(a.Cell).Delete(a.Service)
}

// gitRead is the simulated read of a private repository.
func (b *Backend) gitRead(cell, service, repo, ref string) (string, error) {
	ks := b.gitKeys(cell)
	if _, err := os.Lstat(filepath.Join(ks.Dir, service)); err != nil {
		return "", ks.Missing(service)
	}
	if strings.Contains(repo, "denied") {
		e := ops.Errorf(ops.CodeGitAuthFailed, "GitHub did not accept the deploy key of this service for the repository")
		e.Params = map[string]any{"hint": "add_deploy_key"}
		return "", e
	}
	if ref == "fake-noref" {
		return "", ops.Errorf(ops.CodeGitRefNotFound, "the repository has no such branch or tag")
	}
	sum := sha256.Sum256([]byte(repo + "\n" + ref))
	return hex.EncodeToString(sum[:])[:40], nil
}

// GitCheck answers the commit of the ref.
func (b *Backend) GitCheck(_ context.Context, a ops.GitCheckArgs) (ops.GitCheckResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if _, err := b.active(a.Cell); err != nil {
		return ops.GitCheckResult{}, err
	}
	c, err := b.gitRead(a.Cell, a.Service, a.Git, a.Ref)
	return ops.GitCheckResult{Commit: c}, err
}
