package incus

import (
	"context"
	"fmt"
	"os"
	"strings"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// p-panel: the control plane runs in a platform cell (ADR-0022), not on the host (ADR-0014). nexusd provisions only the
// cell, never the application: Debian packages, the unprivileged user, the directories and three devices. The release
// (signed tarball, scripts/build-panel-release.sh) and its configuration come from scripts/install-panel.sh and
// scripts/update-panel.sh, which verify the signature and run the release's own deploy/activate.sh in the cell.
//
// Nothing privileged enters the cell:
//   - "nexusd": a proxy device that listens on the nexusd socket path INSIDE the cell and connects to the host socket. The
//     control plane signs every request with its Ed25519 key anyway; the socket only makes nexusd reachable.
//   - "relay": the same for the stream relay (127.0.0.1:7720 on the host, loopback only).
//   - "cpkeys": the keys directory of the control plane (/etc/opennexus-cp: nexusd client key, audit key), read only,
//     mapped through an idmapped mount so the files owned by uid 2000 on the host belong to the user nexus-cp in the cell.
//
// UNTESTED on a real host (auf echtem Host ungetestet): the steps are checked against the Incus mock.

const (
	panelName       = "p-panel"
	panelUID        = 2000 // the user nexus-cp in the cell; the owner of the keys on the host
	panelKeysDir    = "/etc/opennexus-cp"
	panelNexusdSock = "/run/nexusd/nexusd.sock"
	panelRelayPort  = 7720
	panelReadyMk    = "/var/lib/opennexus-panel/ready"
)

// panelLimits are the defaults of p-panel: PHP-FPM, the Messenger worker and PostgreSQL share it.
var panelLimits = ops.Limits{CPU: 2, MemoryMB: 2048, DiskGB: 20}

// panelPackages: PHP 8.4 and PostgreSQL 17 from Debian 13 (security updates through Debian), Caddy for static files and FastCGI.
var panelPackages = []string{
	"ca-certificates", "caddy", "curl", "openssl", "tar", "jq",
	"php8.4-cli", "php8.4-fpm", "php8.4-pgsql", "php8.4-curl", "php8.4-mbstring", "php8.4-xml", "php8.4-intl", "php8.4-opcache", "php8.4-zip",
	"postgresql", "postgresql-client",
}

// keysDir is the host directory of the control plane keys (tests set it).
func (b *Backend) keysDir() string {
	if b.PanelKeysDir != "" {
		return b.PanelKeysDir
	}
	return panelKeysDir
}

// nexusdSocket is the host unix socket nexusd listens on.
func (b *Backend) nexusdSocket() string {
	for _, l := range b.Listen {
		if p, ok := strings.CutPrefix(strings.TrimSpace(l), "unix:"); ok && strings.HasPrefix(p, "/") {
			return p
		}
	}
	return ""
}

// panelDevices are the devices of p-panel. They need a unix socket of nexusd and the keys directory; both are checked here
// so the error names the missing piece instead of an Incus message.
func (b *Backend) panelDevices() (map[string]map[string]string, error) {
	sock := b.nexusdSocket()
	if sock == "" {
		return nil, ops.Errorf(ops.CodeBackend, "p-panel needs nexusd to listen on a unix socket (--listen unix:%s)", panelNexusdSock)
	}
	if st, err := os.Stat(b.keysDir()); err != nil || !st.IsDir() {
		return nil, ops.Errorf(ops.CodeBackend, "the keys directory %s does not exist: run scripts/install-panel.sh keygen first", b.keysDir())
	}
	return map[string]map[string]string{
		// listen in the cell (bind=instance), connect on the host; the socket in the cell belongs to nexus-cp
		"nexusd": {"type": "proxy", "bind": "instance", "listen": "unix:" + panelNexusdSock, "connect": "unix:" + sock,
			"uid": fmt.Sprint(panelUID), "gid": fmt.Sprint(panelUID), "mode": "0660"},
		"relay":  {"type": "proxy", "bind": "instance", "listen": fmt.Sprintf("tcp:127.0.0.1:%d", panelRelayPort), "connect": fmt.Sprintf("tcp:127.0.0.1:%d", panelRelayPort)},
		"cpkeys": {"type": "disk", "source": b.keysDir(), "path": panelKeysDir, "readonly": "true", "shift": "true"},
	}, nil
}

// provisionPanel installs the packages, the user and the directories once (marker file) and re-creates missing devices.
// It reports whether it changed anything.
func (b *Backend) provisionPanel(ctx context.Context, in instance) (bool, error) {
	changed := false
	devs, err := b.panelDevices()
	if err != nil {
		return false, err
	}
	for k, d := range devs {
		if _, ok := in.ExpandedDevices[k]; ok {
			continue
		}
		if err := b.setDevice(ctx, panelName, k, d); err != nil {
			return false, err
		}
		changed = true
	}
	if r, err := b.exec(ctx, panelName, []string{"/usr/bin/test", "-f", panelReadyMk}, execOpts{}); err == nil && r.Code == 0 {
		return changed, nil
	}
	if err := b.waitNetwork(ctx, panelName); err != nil {
		return false, err
	}
	env := execOpts{Env: map[string]string{"DEBIAN_FRONTEND": "noninteractive"}}
	steps := [][]string{
		{"/usr/bin/apt-get", "-o", "DPkg::Lock::Timeout=300", "update", "-q"},
		append([]string{"/usr/bin/apt-get", "-o", "DPkg::Lock::Timeout=300", "install", "-y", "-q", "--no-install-recommends"}, panelPackages...),
	}
	for _, argv := range steps {
		if _, err := b.run(ctx, panelName, argv, env); err != nil {
			return false, err
		}
	}
	// useradd exits 9 when the user exists: fine on a second run. Fixed uid: the keys on the host belong to it.
	uid := fmt.Sprint(panelUID)
	if r, err := b.exec(ctx, panelName, []string{"/usr/sbin/useradd", "--system", "--uid", uid, "--user-group", "--home-dir", "/var/lib/opennexus-panel", "--create-home", "--shell", "/usr/sbin/nologin", "nexus-cp"}, execOpts{}); err != nil || (r.Code != 0 && r.Code != 9) {
		return false, ops.Errorf(ops.CodeBackend, "create the user nexus-cp in %s failed", panelName)
	}
	for _, argv := range [][]string{
		{"/usr/bin/mkdir", "-p", "/opt/opennexus-panel/releases", "/etc/opennexus-panel", "/var/lib/opennexus-panel/dumps"},
		{"/usr/bin/chown", "-R", "nexus-cp:nexus-cp", "/var/lib/opennexus-panel"},
		{"/usr/bin/chown", "root:nexus-cp", "/etc/opennexus-panel"},
		{"/usr/bin/chmod", "0750", "/etc/opennexus-panel"},
		{"/usr/bin/touch", panelReadyMk},
	} {
		if _, err := b.run(ctx, panelName, argv, execOpts{}); err != nil {
			return false, err
		}
	}
	return true, nil
}
