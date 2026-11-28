package incus

import (
	"context"
	"strings"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// RuntimeInstall (runtime.install) puts the runtime of a service into its cell before the first deploy, with the same code as workload.deploy:
//
//   - php: the PHP packages of Debian (php-fpm, the base extensions) and the extensions beyond the base (installPhpExtensions, apt with a marker
//     per package set). The cell gets what Debian ships; a minor version Debian does not have is refused (`runtime.version_unavailable`),
//     like workload.deploy does after its own install. FrankenPHP and worker mode are not part of the Debian base.
//   - node: the pinned release of nodejs.org (installNodeTools: HTTPS from the pinned table, SHA-256 check, no shell pipe, symlinks on the PATH).
//     Only the majors of ops.NodeToolsReleases exist.
//
// Idempotent (markers), never restarts a service (`restarted: false`): the deploy that follows starts it with the new runtime.
// NOT TESTED ON A REAL HOST: only the mock, like the deploy paths it shares.
func (b *Backend) RuntimeInstall(ctx context.Context, a ops.RuntimeInstallArgs) (ops.RuntimeInstallResult, error) {
	if _, err := b.runningCell(ctx, a.Cell); err != nil {
		return ops.RuntimeInstallResult{}, err
	}
	if err := b.ensureBase(ctx, a.Cell); err != nil {
		return ops.RuntimeInstallResult{}, err
	}
	res := ops.RuntimeInstallResult{Kind: a.Kind, Version: a.Version}
	switch a.Kind {
	case "php":
		php := a.Php()
		if err := b.apt(ctx, a.Cell, "/var/lib/opennexus/rt-php-base", phpBasePackages...); err != nil {
			return ops.RuntimeInstallResult{}, err
		}
		if err := b.installPhpExtensions(ctx, a.Cell, php); err != nil {
			return ops.RuntimeInstallResult{}, err
		}
		have, err := b.phpInstalledVersion(ctx, a.Cell)
		if err != nil {
			return ops.RuntimeInstallResult{}, err
		}
		if phpMinor(have) != a.Version {
			return ops.RuntimeInstallResult{}, ops.Errorf(ops.CodeRuntimeVersionUnavailable, "php %s is not in the node store (the cell has %s)", a.Version, have)
		}
	case "node":
		if err := b.installNodeTools(ctx, a.Cell, a.Version); err != nil {
			return ops.RuntimeInstallResult{}, err
		}
		archR, err := b.run(ctx, a.Cell, []string{"/usr/bin/dpkg", "--print-architecture"}, execOpts{})
		if err != nil {
			return ops.RuntimeInstallResult{}, err
		}
		if sum := ops.NodeToolsReleases[a.Version].SHA256[strings.TrimSpace(string(archR.Stdout))]; sum != "" {
			res.StoreDigest = "sha256:" + sum
		}
	}
	return res, nil
}
