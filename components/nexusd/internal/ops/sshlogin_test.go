package ops

import (
	"strings"
	"testing"
)

// Found on the first real host: accounts named "user_at_slug" made every `ssh user@slug@host` an "Invalid user".
// The account carries the login itself, and access goes through AllowGroups (AllowUsers would read user@slug as USER@HOST).
func TestSSHLoginAccountIsTheLoginItself(t *testing.T) {
	if got := SSHLoginLocalUser("deploy@myshop"); got != "deploy@myshop" {
		t.Fatalf("local user %q", got)
	}
	cfg := SSHGatewayDConfig(SSHGatewaySetArgs{Port: 2222, AllowedKeyTypes: []string{"ed25519"}, RsaMinBits: 3072}, "/var/lib/opennexus/ssh", "/etc/ssh/key",
		[]SSHGatewayAccount{{SSHUserSetArgs: SSHUserSetArgs{Login: "deploy@myshop"}, Local: "deploy@myshop", UID: 20001, CellIP: "10.77.0.10", Root: "/srv/project/www"}})
	if strings.Contains(cfg, "AllowUsers") || !strings.Contains(cfg, "AllowGroups nexuslogin") {
		t.Fatalf("access must be by group:\n%s", cfg)
	}
	if SSHAccountGroup() != "nexuslogin:x:20000:\n" {
		t.Fatalf("group file %q", SSHAccountGroup())
	}
}
