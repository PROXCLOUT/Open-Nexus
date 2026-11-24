package ops

import "testing"

func egressCode(allow []string) string {
	err := ValidateEgressAllow(allow)
	if err == nil {
		return ""
	}
	return err.(*Error).Code
}

func TestEgressPort25AlwaysRejected(t *testing.T) {
	for _, e := range []string{
		"mail.example.com:25", "10.0.0.1:25", "10.0.0.0/24:25", "[2001:db8::1]:25", "*.example.com:25",
		"mail.example.com:025", "mail.example.com:20-30", "mail.example.com:1-65535", "mail.example.com:*", "x.example:25-25",
	} {
		if c := egressCode([]string{"ok.example.com:443", e}); c != ops_port25 {
			t.Errorf("%q: got %q", e, c)
		}
	}
}

const ops_port25 = CodePort25Forbidden

func TestEgressValidEntries(t *testing.T) {
	ok := []string{"api.example.com:443", "*.cdn.example.com:443", "192.0.2.10:8080", "198.51.100.0/24:443", "[2001:db8::1]:443",
		"[2001:db8::/32]:443", "host-1.example.com:26", "host.example.com:24", "host.example.com:26-30", "host.example.com:1-24", "a.b:65535"}
	if c := egressCode(ok); c != "" {
		t.Fatalf("%q", c)
	}
	for _, bad := range []string{"", "example.com", "example.com:", ":443", "example.com:0", "example.com:65536", "example.com:abc",
		"example.com:30-20", "EXAMPLE.com:443", "-x.com:443", "exa mple.com:443", "example.com:443;id", "$(id):443", "*:443", "*.*.x.com:443",
		"300.1.1.1:443", "1.2.3.4/33:443", "example.com:+443", "example.com:4 43"} {
		if c := egressCode([]string{bad}); c != CodeEgressInvalid {
			t.Errorf("%q: got %q, want egress.invalid", bad, c)
		}
	}
	many := make([]string, 101)
	for i := range many {
		many[i] = "a.example.com:443"
	}
	if egressCode(many) != CodeEgressInvalid {
		t.Fatal("more than 100 entries")
	}
	if egressCode(many[:100]) != "" {
		t.Fatal("exactly 100 entries are fine")
	}
}

func TestEgressSetArgs(t *testing.T) {
	a := CellEgressSetArgs{Name: testCell, Mode: "strict", Allow: []string{"a.example.com:443"}}
	if a.Validate() != nil {
		t.Fatal("valid args")
	}
	a.Mode = "open"
	if err := a.Validate(); err == nil || err.(*Error).Code != CodeEgressInvalid {
		t.Fatalf("%v", err)
	}
	if (CellEgressSetArgs{Name: "x", Mode: "default"}).Validate() == nil {
		t.Fatal("cell name")
	}
}

// B-06: private, loopback, link-local, CGNAT, multicast and wildcard
// destinations can never be allowed; the reviewer's examples included.
func TestEgressRejectsPrivateAndSpecialDestinations(t *testing.T) {
	for _, e := range []string{
		"10.0.0.0/8:22", "169.254.169.254:80", "192.168.0.0/16:1024-2000", "0.0.0.0/0:26-65535", "127.0.0.1:7710",
		"10.77.0.2:80", "172.16.5.4:443", "172.31.255.255:443", "192.168.1.1:443", "100.64.0.1:443", "100.127.255.255:443",
		"0.0.0.0/4:443", "8.0.0.0/5:443", "0.0.0.0:443", "224.0.0.1:443", "239.1.1.1:443", "255.255.255.255:443", "240.0.0.1:443",
		"[::1]:443", "[::]:443", "[fe80::1]:443", "[fc00::/7]:443", "[fd12:3456::1]:443", "[ff02::1]:443", "[::/0]:443",
		"[::ffff:10.0.0.1]:443", "[::ffff:169.254.169.254]:80",
	} {
		if c := egressCode([]string{"ok.example.com:443", e}); c != CodeEgressInvalid {
			t.Errorf("%q: got %q, want egress.invalid", e, c)
		}
	}
	// port 25 keeps its own code, even for a private target
	if c := egressCode([]string{"10.0.0.1:25"}); c != CodePort25Forbidden {
		t.Errorf("got %q", c)
	}
	for _, ok := range []string{"1.1.1.1:443", "8.8.8.0/24:443", "172.32.0.1:443", "100.128.0.1:443", "[2001:db8::1]:443", "[2606:4700::/32]:443", "192.0.2.10:8080"} {
		if c := egressCode([]string{ok}); c != "" {
			t.Errorf("%q: got %q, want accepted", ok, c)
		}
	}
}
