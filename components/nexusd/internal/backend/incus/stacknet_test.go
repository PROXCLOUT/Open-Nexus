package incus

import (
	"net/netip"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

func TestAllocStackSubnetSkipsTakenAndOverlapping(t *testing.T) {
	pool := netip.MustParsePrefix("10.80.0.0/16")
	got, err := allocStackSubnet(pool, nil)
	if err != nil || got.String() != "10.80.0.0/27" {
		t.Fatalf("first: %v %v", got, err)
	}
	taken := []netip.Prefix{netip.MustParsePrefix("10.80.0.0/27"), netip.MustParsePrefix("10.80.0.32/28"), netip.MustParsePrefix("10.80.0.96/27")}
	got, err = allocStackSubnet(pool, taken)
	if err != nil || got.String() != "10.80.0.64/27" {
		t.Fatalf("with taken: %v %v", got, err)
	}
	// a taken prefix wider than the candidate (the cell network) blocks every candidate inside it
	got, err = allocStackSubnet(pool, []netip.Prefix{netip.MustParsePrefix("10.80.0.0/17")})
	if err != nil || got.String() != "10.80.128.0/27" {
		t.Fatalf("wide: %v %v", got, err)
	}
}

func TestAllocStackSubnetExhausted(t *testing.T) {
	pool := netip.MustParsePrefix("10.80.0.0/26") // two /27
	_, err := allocStackSubnet(pool, []netip.Prefix{netip.MustParsePrefix("10.80.0.0/26")})
	if err == nil {
		t.Fatal("an exhausted pool must be an error")
	}
	if _, err := allocStackSubnet(netip.MustParsePrefix("10.80.0.0/28"), nil); err == nil {
		t.Fatal("a pool smaller than /27 is invalid")
	}
}

func TestValidateStackPool(t *testing.T) {
	cell := netip.MustParsePrefix("10.77.0.0/24")
	for pool, ok := range map[string]bool{
		"10.80.0.0/16": true, "192.168.64.0/20": true, "172.20.0.0/16": true,
		"10.77.0.0/16":  false, // overlaps the cell network
		"8.8.0.0/16":    false, // not private
		"10.80.0.1/16":  false, // host bits
		"10.80.0.0/28":  false, // too small
		"10.0.0.0/7":    false, // leaves the private range
		"fd00::/48":     false,
		"192.168.0.0/9": false,
	} {
		err := validateStackPool(netip.MustParsePrefix(pool), cell)
		if (err == nil) != ok {
			t.Errorf("%s: err=%v want ok=%v", pool, err, ok)
		}
	}
}

func TestAllocStackIPSkipsGatewayUsedAndBroadcast(t *testing.T) {
	sub := netip.MustParsePrefix("10.80.0.32/27")
	if g := stackGateway(sub); g.String() != "10.80.0.33" {
		t.Fatalf("gateway %v", g)
	}
	used := map[string]bool{"10.80.0.34": true, "10.80.0.35": true}
	ip, err := allocStackIP(sub, used)
	if err != nil || ip.String() != "10.80.0.36" {
		t.Fatalf("%v %v", ip, err)
	}
	for i := 34; i <= 62; i++ {
		used[netip.AddrFrom4([4]byte{10, 80, 0, byte(i)}).String()] = true
	}
	if _, err := allocStackIP(sub, used); err == nil {
		t.Fatal("a full network must be an error (never the broadcast address)")
	}
}

func TestRenderDnsmasqIsDeterministicAndOnlyCheckedValues(t *testing.T) {
	recs := []dnsRecord{{"redis", netip.MustParseAddr("10.80.0.36")}, {"db", netip.MustParseAddr("10.80.0.35")}, {"app", netip.MustParseAddr("10.80.0.34")}}
	want := "no-resolv\nhost-record=app,10.80.0.34\nhost-record=db,10.80.0.35\nhost-record=redis,10.80.0.36\n"
	got, err := renderDnsmasq(recs, []string{"github.com"}, nil)
	if err != nil || got != want {
		t.Fatalf("without upstream no server= lines:\n%q\n%v", got, err)
	}
	got, err = renderDnsmasq(recs, []string{"b.example.com", "a.example.com"}, []netip.Addr{netip.MustParseAddr("192.0.2.53")})
	if err != nil || !strings.HasSuffix(got, "server=/a.example.com/192.0.2.53\nserver=/b.example.com/192.0.2.53\n") {
		t.Fatalf("with upstream: %q %v", got, err)
	}
	for _, bad := range []string{"a b", "a\nserver=/x/1.1.1.1", "", "-a", "A_b", "a,10.0.0.1"} {
		if _, err := renderDnsmasq([]dnsRecord{{bad, netip.MustParseAddr("10.80.0.34")}}, nil, nil); err == nil {
			t.Errorf("name %q must be refused", bad)
		}
	}
	if _, err := renderDnsmasq([]dnsRecord{{"a", netip.MustParseAddr("10.80.0.34")}, {"a", netip.MustParseAddr("10.80.0.35")}}, nil, nil); err == nil {
		t.Error("a name twice must be refused")
	}
	if _, err := renderDnsmasq(nil, []string{"bad domain"}, []netip.Addr{netip.MustParseAddr("192.0.2.53")}); err == nil {
		t.Error("a bad domain must be refused")
	}
	for _, up := range []string{"127.0.0.1", "0.0.0.0"} {
		if _, err := renderDnsmasq(nil, []string{"example.com"}, []netip.Addr{netip.MustParseAddr(up)}); err == nil {
			t.Errorf("upstream %s must be refused", up)
		}
	}
}

func TestEgressDomains(t *testing.T) {
	got := egressDomains([]string{"github.com:443", "*.githubusercontent.com:443", "203.0.113.7:443", "10.0.0.0/8:443", "registry.npmjs.org:443", "github.com:22", "nocolon", "Bad Name:443"})
	want := []string{"github.com", "githubusercontent.com", "registry.npmjs.org"}
	if strings.Join(got, ",") != strings.Join(want, ",") {
		t.Fatalf("got %v want %v", got, want)
	}
}

func TestStackNetNamePattern(t *testing.T) {
	for i := 0; i < 20; i++ {
		if n := stackNetID(); !stackNetName.MatchString(n) || len(n) > 15 {
			t.Fatalf("network name %q (Linux interface names are at most 15 characters)", n)
		}
	}
	for _, bad := range []string{"nexusbr0", "n-", "n-UPPERCASE00", "n-0123456789ab!", "x-0123456789ab"} {
		if stackNetName.MatchString(bad) {
			t.Errorf("%q must not match", bad)
		}
	}
}

func TestStackRulesIsolationEgressAndPort25(t *testing.T) {
	st := []nftStack{{
		Bridge: "n-aaaaaaaaaaaa", Subnet: netip.MustParsePrefix("10.80.0.0/27"),
		Insts: []nftStackInst{
			{IP: netip.MustParseAddr("10.80.0.3"), RoutePort: 0},
			{IP: netip.MustParseAddr("10.80.0.2"), RoutePort: 8080, Allow: []nftAllow{{Dst: []netip.Prefix{netip.MustParsePrefix("203.0.113.7/32")}, Ports: []string{"443"}}}},
		},
	}}
	q, fwd, nat := stackRules(st, "nexusbr0", netip.MustParseAddr("10.77.0.2"))
	if len(q) != 0 {
		t.Errorf("no quarantine lines expected: %v", q)
	}
	all := strings.Join(fwd, "\n")
	for _, must := range []string{
		`iifname "n-aaaaaaaaaaaa" oifname "n-aaaaaaaaaaaa" accept`,
		`th dport 25 drop`,
		`iifname "nexusbr0" ip saddr 10.77.0.2 oifname "n-aaaaaaaaaaaa" ip daddr 10.80.0.2 tcp dport 8080 ct state new accept`,
		`iifname "n-aaaaaaaaaaaa" drop`,
		`oifname "n-aaaaaaaaaaaa" drop`,
	} {
		if !strings.Contains(all, must) {
			t.Errorf("missing %q in\n%s", must, all)
		}
	}
	if strings.Contains(all, "ip daddr 10.80.0.3 tcp dport") {
		t.Error("an instance without routePort must not be reachable from the edge")
	}
	// order: the intra-stack accept and the port-25 drop come before any egress accept, the final drops come last
	if i, j := strings.Index(all, "dport 25 drop"), strings.Index(all, "203.0.113.7/32"); i < 0 || j < 0 || i > j {
		t.Errorf("port 25 must be dropped before any egress accept:\n%s", all)
	}
	if !strings.HasSuffix(strings.TrimSpace(all), `oifname "n-aaaaaaaaaaaa" drop`) {
		t.Errorf("the isolation drops must come last:\n%s", all)
	}
	chain := stackNatChain(nat)
	if !strings.Contains(chain, `ip saddr 10.80.0.0/27 oifname != "n-aaaaaaaaaaaa" masquerade`) {
		t.Errorf("nat chain: %s", chain)
	}
}

func TestStackRulesQuarantine(t *testing.T) {
	st := []nftStack{{Bridge: "n-bbbbbbbbbbbb", Subnet: netip.MustParsePrefix("10.80.0.32/27"),
		Insts: []nftStackInst{{IP: netip.MustParseAddr("10.80.0.34"), Quarantined: true}}}}
	q, _, _ := stackRules(st, "nexusbr0", netip.Addr{})
	if len(q) != 2 || !strings.Contains(q[0], "10.80.0.34") || !strings.HasSuffix(q[0], "drop") {
		t.Errorf("quarantine lines: %v", q)
	}
}

func TestStackRulesNoNatWithoutStacks(t *testing.T) {
	_, _, nat := stackRules(nil, "nexusbr0", netip.Addr{})
	if chain := stackNatChain(nat); strings.Contains(chain, "masquerade") {
		t.Errorf("no stack, no masquerade: %s", chain)
	}
}

var _ = ops.CodeBackend
