package admitted

import (
	"context"
	"fmt"
	"net/netip"
	"path/filepath"
	"sort"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/fsutil"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/hostexec"
)

// Table is the nftables table that confines the outgoing connections of the relay user (ADR-0029 section 3): the relay may open TCP
// connections to the port 7701 of admitted workers (and, for a limited time, of nodes that are joining) and to nothing else. Its own table, so
// that nexusd's cell firewall and the host rules are untouched; replaced in ONE transaction (create, delete, create).
const Table = "opennexus_relay"

// FirewallFile is the persisted copy that opennexus-relay-firewall.service loads at boot (before the relay starts).
const FirewallFile = "nft-opennexus-relay.nft"

// Ruleset renders the table. relayUID < 0 means the relay user does not exist on this host: the sets are still maintained, the chain that would
// use them is left out (no user, nothing to confine). Elements are sorted so equal lists give equal scripts.
func Ruleset(relayUID int, nodes []Node, joining []Joining, now time.Time) string {
	var w4, w6, j4, j6 []string
	for _, n := range nodes {
		ap, err := netip.ParseAddrPort(n.Address)
		if err != nil {
			continue
		}
		e := fmt.Sprintf("%s . %d", ap.Addr(), ap.Port())
		if ap.Addr().Is4() {
			w4 = append(w4, e)
		} else {
			w6 = append(w6, e)
		}
	}
	for _, j := range joining {
		ap, err := netip.ParseAddrPort(j.Address)
		t, perr := time.Parse(time.RFC3339, j.ExpiresAt)
		if err != nil || perr != nil || !t.After(now) {
			continue
		}
		secs := int(t.Sub(now).Seconds())
		if secs < 1 {
			continue
		}
		e := fmt.Sprintf("%s . %d timeout %ds", ap.Addr(), ap.Port(), secs)
		if ap.Addr().Is4() {
			j4 = append(j4, e)
		} else {
			j6 = append(j6, e)
		}
	}
	for _, l := range [][]string{w4, w6, j4, j6} {
		sort.Strings(l)
	}
	elems := func(l []string) string {
		if len(l) == 0 {
			return ""
		}
		return "\n\t\telements = { " + strings.Join(l, ", ") + " }"
	}
	var b strings.Builder
	fmt.Fprintf(&b, "table inet %s\ndelete table inet %s\n", Table, Table)
	fmt.Fprintf(&b, "table inet %s {\n", Table)
	fmt.Fprintf(&b, "\tset workers4 {\n\t\ttype ipv4_addr . inet_service%s\n\t}\n", elems(w4))
	fmt.Fprintf(&b, "\tset workers6 {\n\t\ttype ipv6_addr . inet_service%s\n\t}\n", elems(w6))
	fmt.Fprintf(&b, "\tset joining4 {\n\t\ttype ipv4_addr . inet_service\n\t\tflags timeout%s\n\t}\n", elems(j4))
	fmt.Fprintf(&b, "\tset joining6 {\n\t\ttype ipv6_addr . inet_service\n\t\tflags timeout%s\n\t}\n", elems(j6))
	if relayUID >= 0 {
		b.WriteString("\tchain out {\n\t\ttype filter hook output priority 0; policy accept;\n")
		fmt.Fprintf(&b, "\t\tmeta skuid != %d return\n", relayUID)
		b.WriteString("\t\tct state established,related accept\n")
		b.WriteString("\t\toifname \"lo\" accept\n")
		b.WriteString("\t\tip daddr . tcp dport @workers4 accept\n")
		b.WriteString("\t\tip6 daddr . tcp dport @workers6 accept\n")
		b.WriteString("\t\tip daddr . tcp dport @joining4 accept\n")
		b.WriteString("\t\tip6 daddr . tcp dport @joining6 accept\n")
		b.WriteString("\t\tdrop\n\t}\n")
	}
	b.WriteString("}\n")
	return b.String()
}

// Firewall applies the ruleset after every change of the lists. A nil Exec (tests, the fake stack) only persists the script.
type Firewall struct {
	Exec     hostexec.Runner
	StateDir string // where FirewallFile is persisted (the nexusd state directory, root only)
	RelayUID int    // < 0: no relay user on this host
}

// Apply renders the current lists, checks the script with `nft -c`, persists it and loads it in one transaction. The relay reads its lists
// from the files, so a failure here leaves the files (and thus the trust decision) as written; the error is returned for the caller to log.
func (f *Firewall) Apply(ctx context.Context, s *Store) error {
	nodes, joining, err := s.Snapshot()
	if err != nil {
		return err
	}
	script := []byte(Ruleset(f.RelayUID, nodes, joining, s.now()))
	if f.Exec != nil {
		if _, err := f.Exec.Run(ctx, hostexec.Nft, []string{"-c", "-f", "-"}, script); err != nil {
			return err
		}
	}
	if f.StateDir != "" {
		if err := fsutil.WriteAtomic(filepath.Join(f.StateDir, FirewallFile), script, 0o600); err != nil {
			return err
		}
	}
	if f.Exec != nil {
		if _, err := f.Exec.Run(ctx, hostexec.Nft, []string{"-f", "-"}, script); err != nil {
			return err
		}
	}
	return nil
}
