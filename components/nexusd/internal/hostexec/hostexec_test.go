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
	}
	for _, b := range bad {
		if err := Check(b.bin, b.args); !errors.Is(err, ErrNotAllowed) {
			t.Errorf("%v must be refused, got %v", b, err)
		}
	}
}
