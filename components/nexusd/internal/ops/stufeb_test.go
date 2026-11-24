package ops

import (
	"strings"
	"testing"
)

// T-24 (B-24): credentials in error text are removed before they reach a log.
func TestScrubRemovesCredentials(t *testing.T) {
	for _, in := range []string{
		"fatal: unable to access 'https://deploy:geheim123@git.example.com/x.git/': Could not resolve host",
		"fatal: repository 'ssh://user:geheim123@git.example.com/x.git' not found",
		"curl: Authorization: Bearer geheim12345678",
		"clone failed token=geheim123 more",
		"remote: Invalid token ghp_abcdefghijklmnopqrstuvwxyz0123456789",
		"password: geheim123",
	} {
		out := Scrub(in)
		if strings.Contains(out, "geheim") || strings.Contains(out, "abcdefghijklmnop") {
			t.Errorf("Scrub(%q) = %q", in, out)
		}
	}
	if got := Scrub("fatal: could not read from https://git.example.com/x.git"); got != "fatal: could not read from https://git.example.com/x.git" {
		t.Errorf("harmless text changed: %q", got)
	}
}

// T-26 (B-26): the tunnel origin is a loopback port of a fixed range only.
func TestTunnelOriginPortRange(t *testing.T) {
	for _, u := range []string{"http://127.0.0.1:18080", "http://127.0.0.1:18000", "http://127.0.0.1:18999"} {
		if _, err := (IngressTunnelSetArgs{OriginURL: u}).OriginPort(); err != nil {
			t.Errorf("%s: %v", u, err)
		}
	}
	for _, u := range []string{"http://127.0.0.1:22", "http://127.0.0.1:7710", "http://127.0.0.1:17999", "http://127.0.0.1:19000", "http://127.0.0.1:65535"} {
		if _, err := (IngressTunnelSetArgs{OriginURL: u}).OriginPort(); err == nil {
			t.Errorf("%s must be refused", u)
		}
	}
}
