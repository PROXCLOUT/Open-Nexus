package fake

import (
	"context"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// phpState is what the fake remembers of php.config.set (so that tests can read it back).
type phpState struct {
	Version          string            `json:"version"`
	Ini              map[string]string `json:"ini"`
	Fpm              ops.PhpFpm        `json:"fpm"`
	Extensions       []string          `json:"extensions"`
	DisableFunctions []string          `json:"disableFunctions"`
	Reloads          int               `json:"reloads"`
}

// fakePhpPatch is the newest patch release the node store of the fake offers per minor version.
var fakePhpPatch = map[string]string{"8.1": "8.1.34", "8.2": "8.2.30", "8.3": "8.3.28", "8.4": "8.4.15", "8.5": "8.5.3"}

// PhpConfigSet stores the configuration of a php website (the decoder has checked the allowlist already). A version
// switch installs the newest patch of the minor version; the reload is graceful, the service keeps running.
func (b *Backend) PhpConfigSet(_ context.Context, a ops.PhpConfigSetArgs) (ops.PhpConfigSetResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if _, err := b.active(a.Cell); err != nil {
		return ops.PhpConfigSetResult{}, err
	}
	s, err := b.svc(a.Cell, a.Service)
	if err != nil {
		return ops.PhpConfigSetResult{}, err
	}
	if s.Kind != "website" || (s.Runtime != "php" && s.Runtime != "php-legacy") {
		return ops.PhpConfigSetResult{}, ops.Errorf(ops.CodeOpInvalid, "'%s' is not a php website", a.Service)
	}
	if s.Deploying {
		return ops.PhpConfigSetResult{}, ops.Errorf(ops.CodeWorkloadBusy, "a deploy of '%s' is running", a.Service)
	}
	reloads := 0
	if s.Php != nil {
		reloads = s.Php.Reloads
	}
	s.Php = &phpState{Version: a.Version, Ini: a.Ini, Fpm: a.Fpm, Extensions: a.Extensions, DisableFunctions: a.DisableFunctions, Reloads: reloads + 1}
	now := b.now().UTC()
	s.logf(now, "stdout", "php %s configuration applied, graceful reload", a.Version) // never the values
	return ops.PhpConfigSetResult{Version: fakePhpPatch[a.Version], Handler: "php-fpm", Validated: true, Reload: "graceful", AppliedAt: now.Format(time.RFC3339)}, b.save()
}

// PhpConfig returns what the last php.config.set stored (tests).
func (b *Backend) PhpConfig(cell, service string) (ops.PhpConfigSetArgs, int, bool) {
	b.mu.Lock()
	defer b.mu.Unlock()
	s, ok := b.st.Services[cell][service]
	if !ok || s.Php == nil {
		return ops.PhpConfigSetArgs{}, 0, false
	}
	return ops.PhpConfigSetArgs{Cell: cell, Service: service, Version: s.Php.Version, Ini: s.Php.Ini, Fpm: s.Php.Fpm, Extensions: s.Php.Extensions, DisableFunctions: s.Php.DisableFunctions}, s.Php.Reloads, true
}

// RuntimeInstall remembers the runtime of a cell (kind -> version). Like the real backend it works before the first deploy of the service
// (the service need not exist yet), is idempotent and refuses what the node store does not offer: a PHP minor version of the feed, a Node.js
// major of the pinned release table.
func (b *Backend) RuntimeInstall(_ context.Context, a ops.RuntimeInstallArgs) (ops.RuntimeInstallResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if _, err := b.active(a.Cell); err != nil {
		return ops.RuntimeInstallResult{}, err
	}
	res := ops.RuntimeInstallResult{Kind: a.Kind, Version: a.Version}
	switch a.Kind {
	case "php":
		if _, ok := fakePhpPatch[a.Version]; !ok {
			return ops.RuntimeInstallResult{}, ops.Errorf(ops.CodeRuntimeVersionUnavailable, "php %s is not in the node store", a.Version)
		}
		if a.Settings.WorkerMode {
			return ops.RuntimeInstallResult{}, ops.Errorf(ops.CodeBackend, "php.workerMode not implemented (FrankenPHP is not part of the Debian base; php-fpm only)")
		}
	case "node":
		rel, ok := ops.NodeToolsReleases[a.Version]
		if !ok {
			return ops.RuntimeInstallResult{}, ops.Errorf(ops.CodeRuntimeVersionUnavailable, "node %s is not offered (known: %s)", a.Version, strings.Join(ops.NodeToolsMajors(), ", "))
		}
		res.StoreDigest = "sha256:" + rel.SHA256["amd64"]
	}
	if b.st.Runtimes == nil {
		b.st.Runtimes = map[string]map[string]string{}
	}
	if b.st.Runtimes[a.Cell] == nil {
		b.st.Runtimes[a.Cell] = map[string]string{}
	}
	b.st.Runtimes[a.Cell][a.Kind] = a.Version
	return res, b.save()
}

// Runtime returns the version of a kind that runtime.install put into the cell (tests).
func (b *Backend) Runtime(cell, kind string) (string, bool) {
	b.mu.Lock()
	defer b.mu.Unlock()
	v, ok := b.st.Runtimes[cell][kind]
	return v, ok
}
