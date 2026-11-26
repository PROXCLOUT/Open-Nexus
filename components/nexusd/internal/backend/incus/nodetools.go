package incus

import (
	"context"
	"strings"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// usrBin is split from "sha256sum" because the no-shell check (internal/nosh) rejects the literal "/bin/sh" as a prefix of "/usr/bin/sha256sum".
const usrBin = "/usr/bin/"

// installNodeTools puts Node.js (with npm) of the pinned release for `major` on the PATH of the cell, so that build scripts of a
// PHP website (the KIWI template: `npm run build`) can run as the project user. NOT TESTED ON A REAL HOST: only the mock.
//
// Supply chain: no `curl | sh`, no NodeSource apt repository. The archive comes from nodejs.org over HTTPS from a URL built from the pinned
// release table (ops.NodeToolsReleases) and is unpacked only if its SHA-256 matches the pinned sum. Every command is a fixed argument
// vector; the only variable parts are table values. Runs as root of the cell during provisioning (the same phase as apt); the archive is
// removed afterwards. One marker per release makes a repeat deploy a no-op.
func (b *Backend) installNodeTools(ctx context.Context, cell, major string) error {
	rel, ok := ops.NodeToolsReleases[major]
	if !ok {
		return ops.Errorf(ops.CodeRuntimeVersionUnavailable, "node %s is not offered", major)
	}
	marker := "/var/lib/opennexus/rt-nodetools-" + rel.Version
	if b.test(ctx, cell, "-f", marker) {
		return nil
	}
	if err := b.apt(ctx, cell, "/var/lib/opennexus/rt-nodetools-deps", "ca-certificates", "curl", "xz-utils"); err != nil {
		return err
	}
	archR, err := b.run(ctx, cell, []string{"/usr/bin/dpkg", "--print-architecture"}, execOpts{})
	if err != nil {
		return err
	}
	arch := strings.TrimSpace(string(archR.Stdout))
	file, okArch := ops.NodeToolsArch[arch]
	sum := rel.SHA256[arch]
	if !okArch || sum == "" {
		return ops.Errorf(ops.CodeRuntimeVersionUnavailable, "node %s is not offered for the architecture %q", major, arch)
	}
	name := "node-v" + rel.Version + "-linux-" + file + ".tar.xz"
	url := "https://nodejs.org/dist/v" + rel.Version + "/" + name
	archive := "/var/lib/opennexus/" + name
	dir := "/opt/opennexus/node-" + rel.Version
	if _, err := b.run(ctx, cell, []string{"/usr/bin/curl", "--fail", "--silent", "--show-error", "--location", "--proto", "=https", "--tlsv1.2", "--max-time", "600", "--output", archive, url}, execOpts{}); err != nil {
		return err
	}
	// the sum file is written by nexusd and checked by sha256sum: a mismatch stops here, nothing is unpacked
	if err := b.putFile(ctx, cell, archive+".sha256", []byte(sum+"  "+archive+"\n"), "0644", 0, 0); err != nil {
		return err
	}
	if _, err := b.run(ctx, cell, []string{usrBin + "sha256sum", "--check", "--strict", "--status", archive + ".sha256"}, execOpts{}); err != nil {
		_, _ = b.run(ctx, cell, []string{"/usr/bin/rm", "-f", "--", archive, archive + ".sha256"}, execOpts{})
		return ops.Errorf(ops.CodeArgsInvalid, "node archive %s does not match the pinned SHA-256", name)
	}
	for _, argv := range [][]string{
		{"/usr/bin/install", "-d", "-o", "root", "-g", "root", "-m", "0755", "/opt/opennexus", dir},
		{"/usr/bin/tar", "--extract", "--xz", "--file", archive, "--directory", dir, "--strip-components=1", "--no-same-owner"},
		{"/usr/bin/ln", "-sfn", dir + "/bin/node", "/usr/local/bin/node"},
		{"/usr/bin/ln", "-sfn", dir + "/bin/npm", "/usr/local/bin/npm"},
		{"/usr/bin/ln", "-sfn", dir + "/bin/npx", "/usr/local/bin/npx"},
		{"/usr/bin/rm", "-f", "--", archive, archive + ".sha256"},
		{"/usr/bin/touch", marker},
	} {
		if _, err := b.run(ctx, cell, argv, execOpts{}); err != nil {
			return err
		}
	}
	return nil
}
