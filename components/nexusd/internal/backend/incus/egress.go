package incus

import (
	"context"
	"fmt"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/fsutil"
	"net"
	"net/netip"
	"os"
	"path/filepath"
	"sort"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/hostexec"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Egress control. nexusd owns ONE nftables table, "inet opennexus", and
// rewrites it completely and atomically from the cell records (instance
// config) on every change. The script is generated from typed values only
// (netip addresses, port numbers, the validated bridge name) and handed to
// `nft -f -` on stdin through hostexec; no value from an operation reaches
// the script as free text.
//
// Why a text script and not nft's JSON: the rule set is small and fixed in
// shape; the text form is reviewable at a glance and does not depend on
// libnftables JSON details that cannot be verified without root. The safety
// argument (fixed argv, stdin is data, typed inputs) is the same.
//
// Policy: fail closed. Traffic coming from the cell bridge that matches no
// cell rule is dropped; connections from outside into the bridge are never
// forwarded; port 25 is dropped for everyone except cells in the `mail`
// set (platform cell with role mail).

// privateRanges are never reachable from cells unless an allow entry names them
// (management network, neighbours behind routers, link-local metadata).
var privateRanges = "10.0.0.0/8, 172.16.0.0/12, 192.168.0.0/16, 169.254.0.0/16, 100.64.0.0/10, 127.0.0.0/8"

// nftCell is one cell as the ruleset sees it.
type nftCell struct {
	IP    netip.Addr
	Mode  string // default | strict
	Allow []nftAllow
	Mail  bool
	// Quarantined cells exchange no packet with anybody (B-22): dropped
	// before the established/related accept, in both directions.
	Quarantined bool
}

// nftAllow is one resolved allow entry: destination prefixes and port list.
type nftAllow struct {
	Dst   []netip.Prefix
	Ports []string // "443" or "8000-8100"
}

// buildRuleset renders the complete table. Pure function (tested).
// platform are the addresses of platform cells that open connections INTO project cells (the edge proxies to the
// services, the SSH gateway forwards logins), subnet the cell network.
func buildRuleset(bridge string, cells []nftCell, platform []netip.Addr, subnet netip.Prefix) string {
	sort.Slice(cells, func(i, j int) bool { return cells[i].IP.Less(cells[j].IP) })
	var mail []string
	for _, c := range cells {
		if c.Mail {
			mail = append(mail, c.IP.String())
		}
	}
	var s strings.Builder
	s.WriteString("add table inet opennexus\ndelete table inet opennexus\n")
	s.WriteString("table inet opennexus {\n\tset mail_cells {\n\t\ttype ipv4_addr\n")
	if len(mail) > 0 {
		fmt.Fprintf(&s, "\t\telements = { %s }\n", strings.Join(mail, ", "))
	}
	s.WriteString("\t}\n\tchain forward {\n\t\ttype filter hook forward priority -5; policy accept;\n")
	for _, c := range cells {
		if c.Quarantined {
			fmt.Fprintf(&s, "\t\tiifname %q ip saddr %s drop\n\t\toifname %q ip daddr %s drop\n", bridge, c.IP, bridge, c.IP)
		}
	}
	s.WriteString("\t\tct state established,related accept\n")
	// With br_netfilter loaded (needed for the per-cell address filters, B-02) traffic between ports of the cell bridge
	// passes this hook too: platform cells may open connections into the cell network, project cells never to each other.
	for _, p := range platform {
		if p.IsValid() && subnet.IsValid() {
			fmt.Fprintf(&s, "\t\tip saddr %s ip daddr %s accept\n", p, subnet.Masked())
		}
	}
	// flows DNATed by node.ports.set (table inet opennexus_ports sets the mark; a cell cannot) may open towards the platform cell
	fmt.Fprintf(&s, "\t\toifname %q ct mark %s ct state new accept\n", bridge, portsMark)
	fmt.Fprintf(&s, "\t\toifname %q ct state new drop\n", bridge)
	fmt.Fprintf(&s, "\t\tiifname %q tcp dport 25 ip saddr != @mail_cells drop\n", bridge)
	for _, c := range cells {
		ip := c.IP.String()
		if c.Mail {
			fmt.Fprintf(&s, "\t\tiifname %q ip saddr %s tcp dport 25 accept\n", bridge, ip)
			// smarthost/relay (Mailjet, Brevo, …): submission ports to public addresses only (found on the first real host:
			// Postfix in p-mail timed out on in-v3.mailjet.com:587 because only port 25 was open)
			fmt.Fprintf(&s, "\t\tiifname %q ip saddr %s ip daddr != { %s } tcp dport { 465, 587, 2525 } accept\n", bridge, ip, privateRanges)
		}
		for _, a := range c.Allow {
			if len(a.Dst) == 0 || len(a.Ports) == 0 {
				continue
			}
			dst := make([]string, len(a.Dst))
			for i, p := range a.Dst {
				dst[i] = p.String()
			}
			fmt.Fprintf(&s, "\t\tiifname %q ip saddr %s ip daddr { %s } tcp dport { %s } accept\n", bridge, ip, strings.Join(dst, ", "), strings.Join(a.Ports, ", "))
		}
		if c.Mode != "strict" {
			fmt.Fprintf(&s, "\t\tiifname %q ip saddr %s ip daddr != { %s } tcp dport { 80, 443 } accept\n", bridge, ip, privateRanges)
			fmt.Fprintf(&s, "\t\tiifname %q ip saddr %s ip daddr != { %s } meta l4proto { tcp, udp } th dport 53 accept\n", bridge, ip, privateRanges)
		}
		fmt.Fprintf(&s, "\t\tiifname %q ip saddr %s drop\n", bridge, ip)
	}
	fmt.Fprintf(&s, "\t\tiifname %q drop\n\t}\n}\n", bridge)
	return s.String()
}

// parseAllow resolves one "host:port" entry (see ops.ValidateEgressAllow).
// Only IPv4 is enforced (the cell bridge has no IPv6). Wildcard hosts
// (*.example.com) cannot be expressed in nftables: they are resolved on
// their apex name, which is narrower than asked (fail closed, documented).
// Ports containing 25 are dropped here as a second line of defence.
func parseAllow(ctx context.Context, e string, lookup func(context.Context, string) ([]netip.Addr, error)) (nftAllow, bool) {
	i := strings.LastIndexByte(e, ':')
	if i <= 0 {
		return nftAllow{}, false
	}
	host, port := e[:i], e[i+1:]
	lo, hi := 0, 0
	if _, err := fmt.Sscanf(port, "%d-%d", &lo, &hi); err != nil {
		if _, err := fmt.Sscanf(port, "%d", &lo); err != nil {
			return nftAllow{}, false
		}
		hi = lo
	}
	if lo < 1 || hi > 65535 || lo > hi || (lo <= 25 && hi >= 25) {
		return nftAllow{}, false
	}
	a := nftAllow{Ports: []string{port}}
	if strings.HasPrefix(host, "[") { // IPv6: not enforced
		return nftAllow{}, false
	}
	if p, err := netip.ParsePrefix(host); err == nil && p.Addr().Is4() {
		if ops.ForbiddenEgressPrefix(p) {
			return nftAllow{}, false // second line of defence behind ValidateEgressAllow (B-06)
		}
		a.Dst = []netip.Prefix{p.Masked()}
		return a, true
	}
	if ad, err := netip.ParseAddr(host); err == nil {
		if !ad.Is4() || ops.ForbiddenEgressAddr(ad) {
			return nftAllow{}, false
		}
		a.Dst = []netip.Prefix{netip.PrefixFrom(ad, 32)}
		return a, true
	}
	host = strings.TrimPrefix(host, "*.")
	addrs, err := lookup(ctx, host)
	if err != nil {
		return nftAllow{}, false
	}
	for _, ad := range addrs {
		if ad.Is4() && !ops.ForbiddenEgressAddr(ad) { // a name pointing at a private address gets no rule (B-06)
			a.Dst = append(a.Dst, netip.PrefixFrom(ad, 32))
		}
	}
	return a, len(a.Dst) > 0
}

func defaultLookup(ctx context.Context, host string) ([]netip.Addr, error) {
	ctx, cancel := context.WithTimeout(ctx, 5*time.Second)
	defer cancel()
	return net.DefaultResolver.LookupNetIP(ctx, "ip4", host)
}

// applyNft rewrites the nexusd table from the current instances.
func (b *Backend) applyNft(ctx context.Context) error {
	all, err := b.instances(ctx)
	if err != nil {
		return err
	}
	var cells []nftCell
	for _, in := range all {
		ip, perr := netip.ParseAddr(in.Config[keyIP])
		if perr != nil {
			continue
		}
		c := nftCell{IP: ip, Mode: "default", Mail: in.Config[keyRole] == "mail", Quarantined: in.Config[keyQuar] != ""}
		eg := in.egress()
		c.Mode = eg.Mode
		allow := eg.Allow
		if in.Config[keyRole] == "panel" { // the control plane's own destinations (SMTP relay, other nodes): nexusd --panel-egress
			allow = append(append([]string{}, allow...), b.PanelEgress...)
		}
		for _, e := range allow {
			if a, ok := parseAllow(ctx, e, b.lookup); ok {
				c.Allow = append(c.Allow, a)
			}
		}
		cells = append(cells, c)
	}
	script := []byte(buildRuleset(b.Network, cells, []netip.Addr{netip.MustParseAddr(b.platformIP("edge")), netip.MustParseAddr(b.platformIP("ssh"))}, b.Subnet))
	// 1. dry check: a script nft would refuse never reaches the disk
	if _, err = b.Exec.Run(ctx, hostexec.Nft, []string{"-c", "-f", "-"}, script); err != nil {
		return err
	}
	// 2. persist atomically (temp file, fsync, rename): cells autostart at
	// boot, possibly before anybody asks nexusd for anything. The systemd
	// unit opennexus-cell-firewall.service loads exactly this file before
	// incus.service and incus refuses to start without it (B-01), so cells
	// never run without rules, with or without a healthy nexusd.
	if err := fsutil.WriteAtomic(b.firewallFile(), script, 0o600); err != nil {
		return err
	}
	// 3. load (one atomic nft transaction)
	_, err = b.Exec.Run(ctx, hostexec.Nft, []string{"-f", "-"}, script)
	return err
}

// FirewallFile is the name of the persisted ruleset inside the state
// directory; opennexus-cell-firewall.service and host-setup.sh use it.
const FirewallFile = "nft-opennexus.nft"

func (b *Backend) firewallFile() string { return filepath.Join(b.NodeDir, FirewallFile) }

// SeedFirewall writes the closed baseline (no cell may leave the bridge)
// if there is no ruleset yet, and reports whether it did. host-setup.sh
// calls it (`nexusd firewall init`) before the cell firewall service is
// enabled: the service needs a file to load on a fresh host.
func SeedFirewall(stateDir, bridge string) (bool, error) {
	path := filepath.Join(stateDir, FirewallFile)
	if _, err := os.Stat(path); err == nil {
		return false, nil
	} else if !os.IsNotExist(err) {
		return false, err
	}
	if err := os.MkdirAll(stateDir, 0o700); err != nil {
		return false, err
	}
	return true, fsutil.WriteAtomic(path, []byte(buildRuleset(bridge, nil, nil, netip.Prefix{})), 0o600)
}

// RestoreFirewall re-applies the last applied ruleset. A missing file is
// an error once the node has cells to protect; on a host without a
// ruleset the baseline is seeded first (fail closed, never "no table").
func (b *Backend) RestoreFirewall(ctx context.Context) error {
	if _, err := SeedFirewall(b.NodeDir, b.Network); err != nil {
		return err
	}
	script, err := os.ReadFile(b.firewallFile())
	if err != nil {
		return err
	}
	_, err = b.Exec.Run(ctx, hostexec.Nft, []string{"-f", "-"}, script)
	return err
}

// RebuildFirewall renders the ruleset from the current cells and loads it (after RestoreFirewall at start-up, so a new
// nexusd version applies its own rules, not only the last file).
func (b *Backend) RebuildFirewall(ctx context.Context) error { return b.applyNft(ctx) }

// CellEgressSet stores the policy in the instance and re-applies the table.
func (b *Backend) CellEgressSet(ctx context.Context, a ops.CellEgressSetArgs) (ops.EgressResult, error) {
	in, err := b.instance(ctx, a.Name)
	if err != nil {
		return ops.EgressResult{}, err
	}
	if in.Config[keyIP] == "" {
		return ops.EgressResult{}, ops.Errorf(ops.CodeBackend, "cell '%s' has no address", a.Name)
	}
	allow := a.Allow
	if allow == nil {
		allow = []string{}
	}
	if err := b.patchConfig(ctx, a.Name, map[string]string{keyEgress: mustJSON(ops.Egress{Mode: a.Mode, Allow: allow})}); err != nil {
		return ops.EgressResult{}, err
	}
	if err := b.applyNft(ctx); err != nil {
		return ops.EgressResult{}, err
	}
	return ops.EgressResult{Name: a.Name, Mode: a.Mode, Allow: allow, AppliedAt: time.Now().UTC().Format(time.RFC3339)}, nil
}
