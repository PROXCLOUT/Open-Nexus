package incus

import (
	"context"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// installComposer puts the pinned composer.phar (ops.ComposerRelease) at /usr/local/bin/composer of a cell that has the PHP CLI.
// NOT TESTED ON A REAL HOST: only the mock. Supply chain as installNodeTools: HTTPS download of a URL built from the pinned release,
// SHA-256 checked by sha256sum against a sum file written by nexusd, no `curl | sh`, fixed argument vectors, runs as root of the cell.
// One marker per release makes a repeat call a no-op; a cell without /usr/bin/php is left alone.
func (b *Backend) installComposer(ctx context.Context, cell string) error {
	rel := ops.ComposerRelease
	marker := "/var/lib/opennexus/rt-composer-" + rel.Version
	if b.test(ctx, cell, "-f", marker) && b.test(ctx, cell, "-x", "/usr/local/bin/composer") {
		return nil
	}
	if !b.test(ctx, cell, "-x", "/usr/bin/php") {
		return nil
	}
	if err := b.apt(ctx, cell, "/var/lib/opennexus/rt-composer-deps", "ca-certificates", "curl", "git", "unzip"); err != nil {
		return err
	}
	file := "/var/lib/opennexus/composer-" + rel.Version + ".phar"
	url := "https://getcomposer.org/download/" + rel.Version + "/composer.phar"
	if _, err := b.run(ctx, cell, []string{"/usr/bin/curl", "--fail", "--silent", "--show-error", "--location", "--proto", "=https", "--tlsv1.2", "--max-time", "300", "--output", file, url}, execOpts{}); err != nil {
		return err
	}
	if err := b.putFile(ctx, cell, file+".sha256", []byte(rel.SHA256+"  "+file+"\n"), "0644", 0, 0); err != nil {
		return err
	}
	if _, err := b.run(ctx, cell, []string{usrBin + "sha256sum", "--check", "--strict", "--status", file + ".sha256"}, execOpts{}); err != nil {
		_, _ = b.run(ctx, cell, []string{"/usr/bin/rm", "-f", "--", file, file + ".sha256"}, execOpts{})
		return ops.Errorf(ops.CodeArgsInvalid, "composer.phar %s does not match the pinned SHA-256", rel.Version)
	}
	for _, argv := range [][]string{
		{"/usr/bin/install", "-o", "root", "-g", "root", "-m", "0755", file, "/usr/local/bin/composer"},
		{"/usr/bin/rm", "-f", "--", file, file + ".sha256"},
		{"/usr/bin/touch", marker},
	} {
		if _, err := b.run(ctx, cell, argv, execOpts{}); err != nil {
			return err
		}
	}
	return nil
}
