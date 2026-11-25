package hostexec

import (
	"errors"
	"testing"
)

func TestAllowlist(t *testing.T) {
	good := []struct {
		bin  string
		args []string
	}{
		{Nft, []string{"-f", "-"}},
		{Nft, []string{"list", "table", "inet", "opennexus"}},
		{Systemctl, []string{"restart", Unit}},
		{Systemctl, []string{"--no-block", "restart", Unit}},
		{Systemctl, []string{"daemon-reload"}},
		{Cloudflared, []string{"--version"}},
		{Sysupdate, []string{"update", "1.3.0"}},
	}
	for _, g := range good {
		if err := Check(g.bin, g.args); err != nil {
			t.Errorf("%v: %v", g, err)
		}
	}
	bad := []struct {
		bin  string
		args []string
	}{
		{"/bin/sh", []string{"-c", "id"}},
		{Nft, []string{"-f", "/etc/passwd"}},
		{Nft, []string{"-f", "-", "extra"}},
		{Nft, []string{"flush", "ruleset"}},
		{"nft", []string{"-f", "-"}}, // relative binary
		{Systemctl, []string{"restart", "ssh.service"}},
		{Systemctl, []string{"restart", Unit + "; id"}},
		{Systemctl, []string{"--user", "restart", Unit}},
		{Systemctl, nil},
		{Cloudflared, []string{"tunnel", "run"}},
		{Systemctl, []string{"restart", "opennexus-cloudflared.service"}},
		{Sysupdate, []string{"update"}},
		{Sysupdate, []string{"update", "1.3.0", "--reboot"}}, // the reboot is a separate, announced step
		{Sysupdate, []string{"--reboot", "update", "1.3.0"}},
		{Sysupdate, []string{"update", "latest"}},
		{Sysupdate, []string{"update", "1.3"}},
		{Sysupdate, []string{"update", "1.3.0; id"}},
		{Sysupdate, []string{"update", "../1.3.0"}},
		{Sysupdate, []string{"vacuum"}},
		{Sysupdate, []string{"reboot"}},
		{Sysupdate, []string{"--root=/mnt", "update", "1.3.0"}},
		{Sysupdate, []string{"--definitions=/tmp/x", "update", "1.3.0"}},
		{"/usr/bin/systemd-sysupdate", []string{"update", "1.3.0"}}, // only the one path
	}
	for _, b := range bad {
		if err := Check(b.bin, b.args); !errors.Is(err, ErrNotAllowed) {
			t.Errorf("%v must be refused, got %v", b, err)
		}
	}
}
