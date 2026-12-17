package incus

import (
	"context"
	"log/slog"
	"os"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// The edge Caddy built by components/edge-caddy (Caddy + Coraza/OWASP CRS 4 + Cloudflare DNS module) in p-edge.
// nexusd verifies the signed entry (edgebuild.LoadEntry, at start) and the hash of the binary (here, before the push) and
// puts the binary into the cell; Caddy runs as the unprivileged user `caddy` with the one capability to bind low ports.
// The unit has no `--environ`: the environment file carries the Cloudflare token and the ACME account key, and Caddy's
// `--environ` would print them to the journal.
//
// UNTESTED on a real host (auf echtem Host ungetestet): the steps are checked against the Incus mock.

const edgeUnitBody = `[Unit]
Description=OpenNexus edge (Caddy with Coraza WAF)
After=network.target network-online.target
Wants=network-online.target

[Service]
Type=notify
User=caddy
Group=caddy
Environment=XDG_DATA_HOME=/var/lib/caddy XDG_CONFIG_HOME=/var/lib/caddy-config
EnvironmentFile=-/etc/opennexus/caddy.env
ExecStart=/usr/local/bin/caddy run --resume --config /etc/caddy/nexus.json
TimeoutStopSec=10s
LimitNOFILE=1048576
AmbientCapabilities=CAP_NET_BIND_SERVICE
CapabilityBoundingSet=CAP_NET_BIND_SERVICE
NoNewPrivileges=true
PrivateTmp=true
ProtectSystem=full
ProtectHome=true
Restart=on-failure

[Install]
WantedBy=multi-user.target
`

// verifiedEdgeBinary reads the signed edge Caddy and checks it against the signed entry (file and bytes).
func (b *Backend) verifiedEdgeBinary() ([]byte, error) {
	if b.CaddyEntry == nil {
		return nil, ops.Errorf(ops.CodeBackend, "the edge Caddy binary has no signed entry: refusing to install it")
	}
	if err := b.CaddyEntry.VerifyBinary(b.CaddyBinary); err != nil {
		return nil, ops.Errorf(ops.CodeImageUnverified, "%v", err)
	}
	bin, err := os.ReadFile(b.CaddyBinary)
	if err != nil {
		return nil, ops.Errorf(ops.CodeBackend, "read the edge Caddy binary: %v", err)
	}
	if err := b.CaddyEntry.VerifyBytes(bin); err != nil { // the file may have changed between the two reads
		return nil, ops.Errorf(ops.CodeImageUnverified, "%v", err)
	}
	return bin, nil
}

// prepareEdgeCaddyHost creates the user and the directories of the built edge Caddy (idempotent).
func (b *Backend) prepareEdgeCaddyHost(ctx context.Context) error {
	// useradd exits 9 when the user exists: that is fine on a second run
	if r, err := b.exec(ctx, edgeName, []string{"/usr/sbin/useradd", "--system", "--user-group", "--home-dir", "/var/lib/caddy", "--create-home", "--shell", "/usr/sbin/nologin", "caddy"}, execOpts{}); err != nil || (r.Code != 0 && r.Code != 9) {
		return ops.Errorf(ops.CodeBackend, "create the user caddy in %s failed", edgeName)
	}
	for _, argv := range [][]string{
		{"/usr/bin/mkdir", "-p", "/var/lib/caddy-config", "/var/log/caddy", "/etc/opennexus"},
		{"/usr/bin/chown", "-R", "caddy:caddy", "/var/lib/caddy", "/var/lib/caddy-config", "/var/log/caddy"},
		{"/usr/bin/chmod", "0700", "/etc/opennexus"},
	} {
		if _, err := b.run(ctx, edgeName, argv, execOpts{}); err != nil {
			return err
		}
	}
	return nil
}

// installEdgeCaddy pushes the verified binary, the unit, the user and the directories of the built edge Caddy
// (first provisioning; the environment file is created empty, an upgrade never touches it).
func (b *Backend) installEdgeCaddy(ctx context.Context) error {
	bin, err := b.verifiedEdgeBinary()
	if err != nil {
		return err
	}
	if err := b.prepareEdgeCaddyHost(ctx); err != nil {
		return err
	}
	if err := b.putFile(ctx, edgeName, edgeCaddyBin, bin, "0755", 0, 0); err != nil {
		return err
	}
	if err := b.putFile(ctx, edgeName, edgeEnvFile, nil, "0600", 0, 0); err != nil {
		return err
	}
	return b.putFile(ctx, edgeName, edgeUnit, []byte(edgeUnitBody), "0644", 0, 0)
}

// The data of Debian's Caddy lives under HOME=/var/lib/caddy (.local/share/caddy: ACME account, issued certificates incl.
// the panel certificate; .config/caddy/autosave.json: the running config for --resume). The edge unit sets
// XDG_DATA_HOME=/var/lib/caddy and XDG_CONFIG_HOME=/var/lib/caddy-config, so the data is copied (never moved) there.
var edgeStorageMigration = [][2]string{
	{"/var/lib/caddy/.local/share/caddy", "/var/lib/caddy/caddy"},
	{"/var/lib/caddy/.config/caddy", "/var/lib/caddy-config/caddy"},
}

// edgeCaddyHash is the sha256 of the Caddy binary installed in the edge ("" when missing).
func (b *Backend) edgeCaddyHash(ctx context.Context) string {
	r, err := b.exec(ctx, edgeName, []string{usrBin + "sha256sum", "--", edgeCaddyBin}, execOpts{})
	if err != nil || r.Code != 0 {
		return ""
	}
	if f := strings.Fields(string(r.Stdout)); len(f) > 0 {
		return f[0]
	}
	return ""
}

// upgradeEdgeCaddy brings the signed edge Caddy into an already provisioned edge: an edge provisioned by an older nexusd
// runs Debian's /usr/bin/caddy (2.6, no Cloudflare DNS, no Coraza, no hybrid key exchange), and later releases carry a new
// build. Cheap when the hash matches (one sha256sum, no restart). Otherwise: verify the signed binary on the host, copy
// it to a temp path and rename it into place (a running binary cannot be overwritten), copy the old storage and autosaved
// config, switch to the edge unit (the old drop-in is removed: it would point /usr/bin/caddy back into the unit), restart.
// If Caddy does not come back, unit, drop-in and binary are restored and Caddy is restarted: the old one keeps serving.
func (b *Backend) upgradeEdgeCaddy(ctx context.Context) (bool, error) {
	if b.CaddyBinary == "" {
		return false, nil
	}
	oldHash := b.edgeCaddyHash(ctx)
	if b.CaddyEntry != nil && oldHash == b.CaddyEntry.SHA256 {
		return false, nil
	}
	bin, err := b.verifiedEdgeBinary() // before anything in the cell changes
	if err != nil {
		return false, err
	}
	if err := b.prepareEdgeCaddyHost(ctx); err != nil {
		return false, err
	}
	// what a rollback needs: the old unit and drop-in (files of the Debian layout), the old built binary (if any)
	oldUnit, unitErr := b.readFile(ctx, edgeName, edgeUnit)
	oldDrop, dropErr := b.readFile(ctx, edgeName, edgeDropIn)
	hadBin := oldHash != ""
	tmp, prev := edgeCaddyBin+".new", edgeCaddyBin+".prev"
	if hadBin {
		if _, err := b.run(ctx, edgeName, []string{"/usr/bin/cp", "-p", "--", edgeCaddyBin, prev}, execOpts{}); err != nil {
			return false, err
		}
	}
	if err := b.putFile(ctx, edgeName, tmp, bin, "0755", 0, 0); err != nil {
		return false, err
	}
	if _, err := b.run(ctx, edgeName, []string{"/usr/bin/mv", "-f", "--", tmp, edgeCaddyBin}, execOpts{}); err != nil {
		return false, err
	}
	for _, m := range edgeStorageMigration {
		r, err := b.exec(ctx, edgeName, []string{"/usr/bin/test", "-d", m[0]}, execOpts{})
		if err != nil || r.Code != 0 {
			continue
		}
		if r, err := b.exec(ctx, edgeName, []string{"/usr/bin/test", "-e", m[1]}, execOpts{}); err == nil && r.Code == 0 {
			continue // already there (earlier run): never overwrite newer data
		}
		if _, err := b.run(ctx, edgeName, []string{"/usr/bin/cp", "-a", "--", m[0], m[1]}, execOpts{}); err != nil {
			return false, b.rollbackEdgeCaddy(ctx, err, hadBin, oldUnit, unitErr == nil, oldDrop, dropErr == nil)
		}
	}
	b.forgetModules()
	fail := func(err error) error {
		return b.rollbackEdgeCaddy(ctx, err, hadBin, oldUnit, unitErr == nil, oldDrop, dropErr == nil)
	}
	if err := b.putFile(ctx, edgeName, edgeUnit, []byte(edgeUnitBody), "0644", 0, 0); err != nil {
		return false, fail(err)
	}
	if _, err := b.run(ctx, edgeName, []string{"/usr/bin/rm", "-f", "--", edgeDropIn}, execOpts{}); err != nil {
		return false, fail(err)
	}
	for _, argv := range [][]string{
		{"/usr/bin/systemctl", "daemon-reload"},
		{"/usr/bin/systemctl", "enable", "caddy"},
		{"/usr/bin/systemctl", "restart", "caddy"},
	} {
		if _, err := b.run(ctx, edgeName, argv, execOpts{}); err != nil {
			return false, fail(err)
		}
	}
	if !waitFor(ctx, 30*time.Second, time.Second, func() bool { _, err := b.caddy.List(ctx, "pending"); return err == nil }) {
		return false, fail(ops.Errorf(ops.CodeBackend, "edge Caddy admin API does not answer after the upgrade"))
	}
	_, _ = b.exec(ctx, edgeName, []string{"/usr/bin/rm", "-f", "--", prev}, execOpts{})
	slog.Info("edge caddy upgraded", "from", shortHash(oldHash), "to", shortHash(b.CaddyEntry.SHA256))
	return true, nil
}

func shortHash(h string) string {
	if h == "" {
		return "none (Debian package)"
	}
	return h
}

// rollbackEdgeCaddy puts the previous unit, drop-in and binary back and restarts Caddy; cause is returned (wrapped).
func (b *Backend) rollbackEdgeCaddy(ctx context.Context, cause error, hadBin bool, unit []byte, hadUnit bool, drop []byte, hadDrop bool) error {
	b.forgetModules()
	rctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), 2*time.Minute)
	defer cancel()
	if hadBin {
		_, _ = b.exec(rctx, edgeName, []string{"/usr/bin/mv", "-f", "--", edgeCaddyBin + ".prev", edgeCaddyBin}, execOpts{})
	} else {
		_, _ = b.exec(rctx, edgeName, []string{"/usr/bin/rm", "-f", "--", edgeCaddyBin}, execOpts{}) // else the hash would claim an upgrade that did not happen
	}
	if hadUnit {
		_ = b.putFile(rctx, edgeName, edgeUnit, unit, "0644", 0, 0)
	} else {
		_, _ = b.exec(rctx, edgeName, []string{"/usr/bin/rm", "-f", "--", edgeUnit}, execOpts{}) // Debian's unit applies again
	}
	if hadDrop {
		_ = b.putFile(rctx, edgeName, edgeDropIn, drop, "0644", 0, 0)
	}
	for _, argv := range [][]string{{"/usr/bin/systemctl", "daemon-reload"}, {"/usr/bin/systemctl", "restart", "caddy"}} {
		_, _ = b.exec(rctx, edgeName, argv, execOpts{})
	}
	slog.Warn("edge caddy upgrade failed, previous Caddy restored", "error", ops.Scrub(cause.Error()))
	return ops.Errorf(ops.CodeBackend, "edge Caddy upgrade failed (previous Caddy restored): %v", cause)
}
