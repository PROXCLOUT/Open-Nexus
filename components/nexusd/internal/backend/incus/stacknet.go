package incus

import (
	"context"
	"crypto/rand"
	"fmt"
	"net/http"
	"net/netip"
	"net/url"
	"regexp"
	"sort"
	"strings"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// The network of a stack (ADR-0030 4, measured on Incus 7.0.2 in docs/security/messungen/2026-12-13-compose-spike-lauf3.txt, C):
// one managed Incus bridge per stack with an opaque name (n-<12 random>), its own /27 from a pool, ipv4.nat=false, no IPv6, DHCP from
// the bridge's dnsmasq (static reservations: every instance has ipv4.address) and raw.dnsmasq that nexusd alone renders:
// host-record=<service>,<ip> for every service and alias, no-resolv, and server=/<domain>/<upstream> only for the domains of the
// stack's egress list. External names are REFUSED by that dnsmasq (no upstream), which is intended.
//
// Why a bridge per stack and not nexusbr0: security.port_isolation on nexusbr0 prevents the traffic between instances, which a compose
// stack needs; a network per stack gives the compose default network without loosening the isolation of the cells.
//
// The host side is two firewalls: scripts/host-setup.sh (table inet opennexus_host: the input chain admits DHCP and DNS from
// iifname "n-*" and drops everything else from stack bridges) and nexusd's own table (stacknft.go: forward rules, egress, NAT).

const (
	keyStack     = "user.opennexus.stack"           // stack id (st-<ulid>) on instances and on the stack network
	keyStackNet  = "user.opennexus.stacknet"        // name of the stack's network on its instances
	keyCompose   = "user.opennexus.compose_service" // display only; no permission is ever derived from it
	keyRevision  = "user.opennexus.revision"        // display only
	keyRoutePort = "user.opennexus.routeport"       // the one port the edge may reach on this instance (nft)
	keyBuilt     = "user.opennexus.built"           // commit a built image was built from (the image comes from the local registry of this node)

	kindStackNet = "stacknet"

	stackNetBits       = 27
	defaultStackPool   = "10.80.0.0/16"
	stackNetNameLength = 12
)

var (
	stackNetName = regexp.MustCompile(`^n-[0-9a-hjkmnp-tv-z]{12}$`)
	dnsHostName  = regexp.MustCompile(`^[a-z][a-z0-9-]{0,62}$`)
	dnsDomain    = regexp.MustCompile(`^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$`)
)

// stackNetID returns a new opaque network name: "n-" + 12 Crockford-base32 characters (60 bits, 14 characters in all: an interface
// name has at most 15).
func stackNetID() string {
	const alphabet = "0123456789abcdefghjkmnpqrstvwxyz"
	rnd := make([]byte, stackNetNameLength)
	if _, err := rand.Read(rnd); err != nil {
		panic(err)
	}
	out := make([]byte, stackNetNameLength)
	for i, v := range rnd {
		out[i] = alphabet[int(v)&31]
	}
	return "n-" + string(out)
}

// stackPool returns the configured pool or the default.
func (b *Backend) stackPool() netip.Prefix {
	if b.StackPool.IsValid() {
		return b.StackPool
	}
	return netip.MustParsePrefix(defaultStackPool)
}

// validateStackPool: an IPv4 private range with room for at least one /27 that does not overlap the cell network.
func validateStackPool(pool, cell netip.Prefix) error {
	if !pool.IsValid() || !pool.Addr().Is4() || pool.Bits() > stackNetBits || pool.Masked() != pool {
		return fmt.Errorf("the stack pool %s must be an IPv4 prefix of at most /%d (host bits zero)", pool, stackNetBits)
	}
	private := false
	for _, p := range []string{"10.0.0.0/8", "172.16.0.0/12", "192.168.0.0/16"} {
		if netip.MustParsePrefix(p).Contains(pool.Addr()) && pool.Bits() >= netip.MustParsePrefix(p).Bits() {
			private = true
		}
	}
	if !private {
		return fmt.Errorf("the stack pool %s must lie in a private range", pool)
	}
	if cell.IsValid() && pool.Overlaps(cell) {
		return fmt.Errorf("the stack pool %s overlaps the cell network %s", pool, cell)
	}
	return nil
}

// allocStackSubnet returns the first /27 of the pool that overlaps none of the taken prefixes (the cell network, every other
// managed network, the networks of other stacks).
func allocStackSubnet(pool netip.Prefix, taken []netip.Prefix) (netip.Prefix, error) {
	if !pool.IsValid() || !pool.Addr().Is4() || pool.Bits() > stackNetBits {
		return netip.Prefix{}, fmt.Errorf("invalid stack pool")
	}
	step := uint32(1) << (32 - stackNetBits)
	a := pool.Masked().Addr().As4()
	base := uint32(a[0])<<24 | uint32(a[1])<<16 | uint32(a[2])<<8 | uint32(a[3])
	count := uint32(1) << (stackNetBits - pool.Bits())
	for i := uint32(0); i < count; i++ {
		n := base + i*step
		cand := netip.PrefixFrom(netip.AddrFrom4([4]byte{byte(n >> 24), byte(n >> 16), byte(n >> 8), byte(n)}), stackNetBits)
		free := true
		for _, t := range taken {
			if t.IsValid() && t.Overlaps(cand) {
				free = false
				break
			}
		}
		if free {
			return cand, nil
		}
	}
	return netip.Prefix{}, ops.Errorf(ops.CodeBackend, "no free /%d left in the stack pool %s", stackNetBits, pool)
}

// stackGateway is the address of the bridge (first host address of the subnet): DHCP, DNS and the default route.
func stackGateway(sub netip.Prefix) netip.Addr { return sub.Masked().Addr().Next() }

// allocStackIP returns the lowest free host address above the gateway (never the network or broadcast address).
func allocStackIP(sub netip.Prefix, used map[string]bool) (netip.Addr, error) {
	sub = sub.Masked()
	ip := stackGateway(sub).Next()
	for sub.Contains(ip) {
		next := ip.Next()
		if !sub.Contains(next) { // the broadcast address
			break
		}
		if !used[ip.String()] {
			return ip, nil
		}
		ip = next
	}
	return netip.Addr{}, ops.Errorf(ops.CodeBackend, "no free address in the stack network %s", sub)
}

// dnsRecord is one name that the stack's dnsmasq answers.
type dnsRecord struct {
	Name string
	IP   netip.Addr
}

// egressDomains extracts the DNS names of an egress list ("host:port", "*.host:port"): these are the only names that the dnsmasq of
// the stack forwards. IP literals and prefixes are not names. Sorted, unique.
func egressDomains(egress []string) []string {
	seen := map[string]bool{}
	var out []string
	for _, e := range egress {
		i := strings.LastIndexByte(e, ':')
		if i <= 0 {
			continue
		}
		h := strings.TrimPrefix(strings.ToLower(e[:i]), "*.")
		if _, err := netip.ParseAddr(h); err == nil {
			continue
		}
		if _, err := netip.ParsePrefix(h); err == nil {
			continue
		}
		if dnsDomain.MatchString(h) && !seen[h] {
			seen[h] = true
			out = append(out, h)
		}
	}
	sort.Strings(out)
	return out
}

// renderDnsmasq is the value of raw.dnsmasq of a stack network. It is made ONLY from checked values (names that match
// dnsHostName, domains that match dnsDomain, netip addresses): no caller text reaches it. Deterministic (sorted).
func renderDnsmasq(recs []dnsRecord, domains []string, upstream []netip.Addr) (string, error) {
	lines := []string{"no-resolv"}
	rs := append([]dnsRecord{}, recs...)
	sort.Slice(rs, func(i, j int) bool {
		if rs[i].Name != rs[j].Name {
			return rs[i].Name < rs[j].Name
		}
		return rs[i].IP.Less(rs[j].IP)
	})
	seen := map[string]bool{}
	for _, r := range rs {
		if !dnsHostName.MatchString(r.Name) || !r.IP.Is4() {
			return "", fmt.Errorf("invalid DNS record %q", r.Name)
		}
		if seen[r.Name] {
			return "", fmt.Errorf("DNS name %q is used twice", r.Name)
		}
		seen[r.Name] = true
		lines = append(lines, fmt.Sprintf("host-record=%s,%s", r.Name, r.IP))
	}
	if len(upstream) > 0 {
		ds := append([]string{}, domains...)
		sort.Strings(ds)
		for _, d := range ds {
			if !dnsDomain.MatchString(d) {
				return "", fmt.Errorf("invalid DNS domain %q", d)
			}
			for _, u := range upstream {
				if !u.Is4() || u.IsLoopback() || u.IsUnspecified() {
					return "", fmt.Errorf("invalid upstream resolver %s", u)
				}
				lines = append(lines, fmt.Sprintf("server=/%s/%s", d, u))
			}
		}
	}
	return strings.Join(lines, "\n") + "\n", nil
}

// ---- the network in Incus ------------------------------------------------------------------------------------------------------

// stackNet is a managed stack network as Incus reports it.
type stackNet struct {
	Name   string            `json:"name"`
	Config map[string]string `json:"config"`
}

func (n stackNet) subnet() netip.Prefix {
	p, err := netip.ParsePrefix(n.Config["ipv4.address"])
	if err != nil {
		return netip.Prefix{}
	}
	return p.Masked()
}

func netPath(name string) string {
	p := "/1.0/networks"
	if name != "" {
		p += "/" + url.PathEscape(name)
	}
	return p
}

// allNetworks lists every network Incus knows (the subnets already in use must not be handed out again).
func (b *Backend) allNetworks(ctx context.Context) ([]stackNet, error) {
	var all []stackNet
	if err := b.do(ctx, http.MethodGet, netPath("")+"?recursion=1", nil, &all); err != nil {
		return nil, err
	}
	return all, nil
}

// stackNets lists the networks nexusd made for stacks.
func (b *Backend) stackNets(ctx context.Context) ([]stackNet, error) {
	all, err := b.allNetworks(ctx)
	if err != nil {
		return nil, err
	}
	var out []stackNet
	for _, n := range all {
		if stackNetName.MatchString(n.Name) && n.Config[keyKind] == kindStackNet && ops.ValidStackID(n.Config[keyStack]) == nil {
			out = append(out, n)
		}
	}
	return out, nil
}

// stackNetOf returns the network of a stack (nil when there is none), after checking the owner keys in BOTH directions.
func (b *Backend) stackNetOf(ctx context.Context, stackID string) (*stackNet, error) {
	nets, err := b.stackNets(ctx)
	if err != nil {
		return nil, err
	}
	for i := range nets {
		if nets[i].Config[keyStack] == stackID {
			return &nets[i], nil
		}
	}
	return nil, nil
}

// createStackNet makes the network of a stack: a free /27, nat off, no IPv6, DHCP, the rendered dnsmasq lines.
func (b *Backend) createStackNet(ctx context.Context, stackID, cell, rawDNS string) (stackNet, error) {
	return b.createNetKind(ctx, kindStackNet, stackID, cell, rawDNS)
}

// createNetKind makes a nexusd network of the given kind (kindStackNet for a stack, kindBuildNet for the throw-away instance of a
// fetch or build, stackjob.go): the same subnet pool, the same settings.
func (b *Backend) createNetKind(ctx context.Context, kind, stackID, cell, rawDNS string) (stackNet, error) {
	pool := b.stackPool()
	if err := validateStackPool(pool, b.Subnet); err != nil {
		return stackNet{}, ops.Errorf(ops.CodeBackend, "%v", err)
	}
	all, err := b.allNetworks(ctx)
	if err != nil {
		return stackNet{}, err
	}
	taken := []netip.Prefix{b.Subnet.Masked()}
	for _, n := range all {
		if p, perr := netip.ParsePrefix(n.Config["ipv4.address"]); perr == nil {
			taken = append(taken, p.Masked())
		}
	}
	sub, err := allocStackSubnet(pool, taken)
	if err != nil {
		return stackNet{}, err
	}
	n := stackNet{Name: stackNetID(), Config: map[string]string{
		"ipv4.address": fmt.Sprintf("%s/%d", stackGateway(sub), stackNetBits),
		"ipv4.nat":     "false",
		"ipv4.dhcp":    "true",
		"ipv6.address": "none",
		"raw.dnsmasq":  rawDNS,
		keyKind:        kind, keyStack: stackID, keyParent: cell,
	}}
	if cell == "" {
		delete(n.Config, keyParent)
	}
	err = b.do(ctx, http.MethodPost, netPath(""), map[string]any{"name": n.Name, "type": "bridge", "config": n.Config}, nil)
	return n, err
}

// setStackDNS rewrites raw.dnsmasq of the network (the only key nexusd changes after the creation).
func (b *Backend) setStackDNS(ctx context.Context, name, rawDNS string) error {
	if !stackNetName.MatchString(name) {
		return ops.Errorf(ops.CodeBackend, "not a stack network")
	}
	return b.do(ctx, http.MethodPatch, netPath(name), map[string]any{"config": map[string]string{"raw.dnsmasq": rawDNS}}, nil)
}

// deleteStackNet removes the network after checking that it is one of nexusd's stack networks of this stack.
func (b *Backend) deleteStackNet(ctx context.Context, name, stackID string) error {
	var n stackNet
	if err := b.do(ctx, http.MethodGet, netPath(name), nil, &n); err != nil {
		if se, ok := err.(*statusError); ok && se.status == http.StatusNotFound {
			return nil
		}
		return err
	}
	if !stackNetName.MatchString(name) || n.Config[keyKind] != kindStackNet || n.Config[keyStack] != stackID {
		return ops.Errorf(ops.CodeBackend, "refusing to delete a network that is not the network of this stack")
	}
	return b.do(ctx, http.MethodDelete, netPath(name), nil, nil)
}
