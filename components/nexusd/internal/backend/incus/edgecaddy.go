package incus

import (
	"context"
	"os"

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

// installEdgeCaddy pushes the verified binary, the unit, the user and the directories of the built edge Caddy.
func (b *Backend) installEdgeCaddy(ctx context.Context) error {
	if b.CaddyEntry == nil {
		return ops.Errorf(ops.CodeBackend, "the edge Caddy binary has no signed entry: refusing to install it")
	}
	if err := b.CaddyEntry.VerifyBinary(b.CaddyBinary); err != nil {
		return ops.Errorf(ops.CodeImageUnverified, "%v", err)
	}
	bin, err := os.ReadFile(b.CaddyBinary)
	if err != nil {
		return ops.Errorf(ops.CodeBackend, "read the edge Caddy binary: %v", err)
	}
	if err := b.CaddyEntry.VerifyBytes(bin); err != nil { // the file may have changed between the two reads
		return ops.Errorf(ops.CodeImageUnverified, "%v", err)
	}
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
	if err := b.putFile(ctx, edgeName, edgeCaddyBin, bin, "0755", 0, 0); err != nil {
		return err
	}
	if err := b.putFile(ctx, edgeName, edgeEnvFile, nil, "0600", 0, 0); err != nil {
		return err
	}
	return b.putFile(ctx, edgeName, edgeUnit, []byte(edgeUnitBody), "0644", 0, 0)
}
