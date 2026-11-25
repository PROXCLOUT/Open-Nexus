package incus

import (
	"context"
	"strings"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// The internal sshd of a project cell (ADR-0023): installed with the first SSH login of the cell, listens only on
// the cell address, lets in only the user `project` and only the gateway key (from the p-ssh address, no forwarding).
// Shell, SFTP and SCP of the customer end here, in the customer's own cell.

const (
	cellSSHReadyMk = "/var/lib/opennexus/sshd-ready"
	cellSSHDir     = "/etc/opennexus/ssh"
	cellSSHKeys    = cellSSHDir + "/authorized_keys"
	cellSSHConfig  = "/etc/ssh/sshd_config"
	cellSSHDropDir = "/etc/systemd/system/ssh.service.d"
	cellSSHDrop    = cellSSHDropDir + "/10-opennexus.conf"
	cellSSHHostPub = "/etc/ssh/ssh_host_ed25519_key.pub"
	// the address of the cell may come up after sshd was started at boot: try again
	cellSSHDropBody = "[Unit]\nStartLimitIntervalSec=0\n[Service]\nRestart=on-failure\nRestartSec=3\n"
)

// ensureCellSSHD makes sure the cell runs its internal sshd with the current gateway key and returns the host key
// ("<type> <base64>") the gateway has to pin. Idempotent: the sshd is restarted only when its configuration changed
// (a restart ends the sessions of the other logins of the cell).
func (b *Backend) ensureCellSSHD(ctx context.Context, cell, ip, gatewayPub string) (string, error) {
	if err := b.ensureBase(ctx, cell); err != nil {
		return "", err
	}
	fresh := !b.test(ctx, cell, "-f", cellSSHReadyMk)
	if err := b.apt(ctx, cell, cellSSHReadyMk, "openssh-server", "openssh-sftp-server"); err != nil {
		return "", err
	}
	keys := ops.SSHCellAuthorizedKey(gatewayPub, b.platformIP("ssh"))
	cfg := ops.SSHCellDConfig(ip, cellSSHKeys)
	changed := fresh
	for path, want := range map[string]string{cellSSHKeys: keys, cellSSHConfig: cfg, cellSSHDrop: cellSSHDropBody} {
		if cur, err := b.readFile(ctx, cell, path); err != nil || string(cur) != want {
			changed = true
		}
	}
	if changed {
		if _, err := b.run(ctx, cell, []string{"/usr/bin/mkdir", "-p", cellSSHDir, cellSSHDropDir, "/etc/ssh"}, execOpts{}); err != nil {
			return "", err
		}
		for _, f := range []struct{ path, body string }{{cellSSHKeys, keys}, {cellSSHConfig + ".new", cfg}, {cellSSHDrop, cellSSHDropBody}} {
			if err := b.putFile(ctx, cell, f.path, []byte(f.body), "0644", 0, 0); err != nil {
				return "", err
			}
		}
		if _, err := b.run(ctx, cell, []string{"/usr/sbin/sshd", "-t", "-f", cellSSHConfig + ".new"}, execOpts{}); err != nil {
			return "", ops.Errorf(ops.CodeBackend, "the internal sshd configuration of cell %s is invalid: %v", cell, err)
		}
		if _, err := b.run(ctx, cell, []string{"/usr/bin/mv", "-f", "-T", cellSSHConfig + ".new", cellSSHConfig}, execOpts{}); err != nil {
			return "", err
		}
		_, _ = b.exec(ctx, cell, []string{"/usr/bin/systemctl", "disable", "--now", "ssh.socket"}, execOpts{})
		for _, argv := range [][]string{
			{"/usr/bin/systemctl", "daemon-reload"},
			{"/usr/bin/systemctl", "enable", "ssh.service"},
			{"/usr/bin/systemctl", "restart", "ssh.service"},
		} {
			if _, err := b.run(ctx, cell, argv, execOpts{}); err != nil {
				return "", err
			}
		}
	} else if r, err := b.exec(ctx, cell, []string{"/usr/bin/systemctl", "is-active", "ssh.service"}, execOpts{}); err != nil || r.Code != 0 {
		for _, argv := range [][]string{{"/usr/bin/systemctl", "enable", "ssh.service"}, {"/usr/bin/systemctl", "restart", "ssh.service"}} {
			if _, err := b.run(ctx, cell, argv, execOpts{}); err != nil {
				return "", err
			}
		}
	}
	pub, err := b.readFile(ctx, cell, cellSSHHostPub)
	f := strings.Fields(string(pub))
	if err != nil || len(f) < 2 {
		return "", ops.Errorf(ops.CodeBackend, "the internal sshd of cell %s has no host key", cell)
	}
	return f[0] + " " + f[1], nil
}

// sshCellIdle stops the internal sshd of a cell when it has no enabled login left (smaller attack surface).
func (b *Backend) sshCellIdle(ctx context.Context, st sshState, cell string) {
	for _, a := range st.Accounts {
		if a.Cell == cell && a.Enabled {
			return
		}
	}
	_, _ = b.exec(ctx, cell, []string{"/usr/bin/systemctl", "disable", "--now", "ssh.service"}, execOpts{})
}
