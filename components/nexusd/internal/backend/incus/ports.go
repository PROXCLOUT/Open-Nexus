package incus

import (
	"context"
	"encoding/json"
	"fmt"
	"log/slog"
	"net/netip"
	"os"
	"path/filepath"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/fsutil"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/hostexec"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// node.ports.set on Incus.
//
// Design (deviation from "proxy devices + host firewall opening", reasons below). nexusd owns a SECOND nftables table,
// "inet opennexus_ports", next to the cell table "inet opennexus". It holds one DNAT rule per forward in a prerouting
// hook: a packet from outside (not from the cell bridge, not from loopback) to <host>:<hostPort> is rewritten to
// <platform cell>:<cellPort>, optionally only from the CIDRs of `from`, and marked in conntrack (portsMark).
//
//   - The host table "inet opennexus_host" has `policy drop` on its INPUT hook and belongs to scripts/host-setup.sh
//     (nexusd never edits /etc/opennexus/host.nft). A listening proxy device on the host would need an accept rule
//     there: another table's accept does not help, every base chain of a hook must accept. A DNAT'd packet is
//     FORWARDED to the cell and never reaches the host's input hook, so the host table stays untouched and only the
//     exact ports of this table are open.
//   - The forward chain of "inet opennexus" drops every new connection INTO the bridge. It accepts exactly the flows
//     that carry portsMark (set only by this table), after the quarantine rules (a quarantined cell stays cut off).
//   - Unlike a user-space proxy the cell sees the real client address (needed by the edge WAF, the intrusion
//     prevention and the mail server's reputation checks). Only IPv4 is forwarded (the cell network has no IPv6).
//
// The list is persisted (ports.json in the state directory) and re-applied at start (RestorePorts), like the cell
// firewall. NOT TESTED ON A REAL HOST: the tests check the generated script and the nft calls against a fake runner.

const (
	portsMark = "0x6f6e" // conntrack mark of forwarded flows; read by buildRuleset's forward chain
	portsFile = "ports.json"
	// PortsFile is the persisted list; PortsRulesFile the last loaded script (inspection, not read back).
	PortsRulesFile = "nft-opennexus-ports.nft"
)

type portsState struct {
	Forwards  []ops.PortForward `json:"forwards"`               // node.ports.set: platform roles and db forwards (whole list)
	Services  []ops.ServicePort `json:"servicePorts,omitempty"` // port.set/port.delete: public ports of services (svcports.go)
	AppliedAt string            `json:"appliedAt"`
}

// Flood protection of the service ports (role "service"): per source address and port at most ServiceConnLimit
// concurrent flows and ServiceNewRate new flows per second (burst ServiceNewBurst). The limits sit in a filter chain
// of the same table (forward hook, after the DNAT), so a flood never reaches the cell. Platform forwards (edge, mail,
// dns) are NOT limited here: their clients are many and the edge/WAF is the place for that. NOT TESTED ON A REAL HOST
// (auf echtem Host ungetestet): the syntax follows nft's dynamic sets with `ct count` and `limit rate`.
const (
	ServiceConnLimit = 64
	ServiceNewRate   = 30 // new flows per second and source
	ServiceNewBurst  = 60
)

// limitSet names the per-source set of one service port ("cc": concurrent flows, "rl": rate of new flows).
func limitSet(kind string, f ops.PortForward) string {
	return fmt.Sprintf("%s_%s_%d", kind, f.Proto, f.HostPort)
}

// buildPortsRuleset renders the whole table. Pure function (tested); ip maps a forward to the address it leads to
// (the cell of its role, or the project cell of a `db` forward).
//
// The DNAT rule only matches IPv4 packets addressed to the host itself (`fib daddr type local`): the cell network has
// no IPv6, and a packet that merely passes through the host (routed traffic) is never rewritten.
func buildPortsRuleset(bridge string, fw []ops.PortForward, ip func(f ops.PortForward) string) string {
	var s strings.Builder
	s.WriteString("add table inet opennexus_ports\ndelete table inet opennexus_ports\n")
	s.WriteString("table inet opennexus_ports {\n")
	var limited []ops.PortForward
	for _, f := range fw {
		if f.Role != serviceRole {
			continue
		}
		limited = append(limited, f)
		for _, kind := range []string{"cc", "rl"} {
			fmt.Fprintf(&s, "\tset %s {\n\t\ttype ipv4_addr\n\t\tsize 65535\n\t\tflags dynamic\n\t}\n", limitSet(kind, f))
		}
	}
	s.WriteString("\tchain prerouting {\n\t\ttype nat hook prerouting priority dstnat; policy accept;\n")
	for _, f := range fw {
		src := ""
		if len(f.From) > 0 {
			src = fmt.Sprintf("ip saddr { %s } ", strings.Join(f.From, ", "))
		}
		fmt.Fprintf(&s, "\t\tmeta nfproto ipv4 fib daddr type local iifname != %q iifname != \"lo\" %s%s dport %d ct mark set %s dnat ip to %s:%d\n",
			bridge, src, f.Proto, f.HostPort, portsMark, ip(f), f.CellPort)
	}
	s.WriteString("\t}\n")
	if len(limited) > 0 {
		s.WriteString("\tchain limits {\n\t\ttype filter hook forward priority filter; policy accept;\n")
		for _, f := range limited {
			match := fmt.Sprintf("meta nfproto ipv4 meta l4proto %s ct original proto-dst %d ct mark %s ct state new", f.Proto, f.HostPort, portsMark)
			fmt.Fprintf(&s, "\t\t%s add @%s { ip saddr limit rate over %d/second burst %d packets } counter drop\n", match, limitSet("rl", f), ServiceNewRate, ServiceNewBurst)
			fmt.Fprintf(&s, "\t\t%s add @%s { ip saddr ct count over %d } counter drop\n", match, limitSet("cc", f), ServiceConnLimit)
		}
		s.WriteString("\t}\n")
	}
	s.WriteString("}\n")
	return s.String()
}

func (b *Backend) portsPath(name string) string { return filepath.Join(b.NodeDir, name) }

// NodePortsSet replaces the whole list of forwards: dry check, persist, load (one atomic nft transaction).
func (b *Backend) NodePortsSet(ctx context.Context, a ops.NodePortsSetArgs) (ops.NodePortsSetResult, error) {
	if err := a.Validate(); err != nil { // the pipeline validated already; the script never trusts that
		return ops.NodePortsSetResult{}, err
	}
	b.portsMu.Lock()
	defer b.portsMu.Unlock()
	old, err := b.readPortsState()
	if err != nil {
		return ops.NodePortsSetResult{}, ops.Errorf(ops.CodeBackend, "cannot read the stored port list")
	}
	// the service ports stay, except those a platform forward now covers: the platform list wins, so a collision can
	// never make the whole list fail (the control plane keeps both sides apart; this is the last line). The dropped
	// service port is logged and gone from ports.json; the control plane reconciler sees that in port.list.
	st := portsState{Forwards: a.Normalize()}
	var dropped []ops.ServicePort
	for _, sp := range old.Services {
		if forwardHolds(st.Forwards, sp.Proto, sp.PublicPort) {
			slog.Warn("service port dropped: a platform forward takes the host port", "cell", sp.Cell, "service", sp.Service, "proto", sp.Proto, "port", sp.PublicPort)
			dropped = append(dropped, sp)
			continue
		}
		st.Services = append(st.Services, sp)
	}
	if _, err := b.dbForwardTargets(ctx, st.Forwards, true); err != nil {
		return ops.NodePortsSetResult{}, err
	}
	if err := b.commitPorts(ctx, &st); err != nil {
		return ops.NodePortsSetResult{}, err
	}
	for _, sp := range dropped {
		b.closeFlows(ctx, sp.Proto, sp.PublicPort)
	}
	return ops.NodePortsSetResult{Forwards: st.Forwards, AppliedAt: st.AppliedAt}, nil
}

// readPortsState reads ports.json; no file is an empty state.
func (b *Backend) readPortsState() (portsState, error) {
	var st portsState
	data, err := os.ReadFile(b.portsPath(portsFile))
	if os.IsNotExist(err) {
		return st, nil
	} else if err != nil {
		return st, err
	}
	if err := json.Unmarshal(data, &st); err != nil {
		return st, fmt.Errorf("%s: %w", portsFile, err)
	}
	if st.Forwards == nil { // an empty list closes everything; a missing one is refused by Validate
		st.Forwards = []ops.PortForward{}
	}
	return st, nil
}

// commitPorts loads the state and, only when nft accepted it, persists it. The caller holds portsMu.
func (b *Backend) commitPorts(ctx context.Context, st *portsState) error {
	st.AppliedAt = time.Now().UTC().Format(time.RFC3339)
	if err := b.loadPorts(ctx, *st); err != nil {
		return err
	}
	data, _ := json.Marshal(st)
	if err := fsutil.WriteAtomic(b.portsPath(portsFile), data, 0o600); err != nil {
		return ops.Errorf(ops.CodeBackend, "cannot persist the port list")
	}
	return nil
}

// renderPorts renders the one table from the platform forwards and the service ports; forwards whose cell cannot be
// resolved (not strict) are left out.
func (b *Backend) renderPorts(ctx context.Context, st portsState) ([]byte, error) {
	all := append([]ops.PortForward{}, st.Forwards...)
	inst, err := b.imageTargets(ctx, st.Services) // container services: the DNAT leads to the address of the service's own instance
	if err != nil {
		return nil, err
	}
	for _, sp := range st.Services {
		cell := sp.Cell
		if name, isImage := inst[sp.Cell+"/"+sp.Service]; isImage {
			if name == "" { // the ownership check failed: this port stays closed
				continue
			}
			cell = name
		}
		all = append(all, ops.PortForward{Role: serviceRole, Proto: sp.Proto, HostPort: sp.PublicPort, CellPort: sp.TargetPort, From: sp.From, Cell: cell})
	}
	targets, err := b.dbForwardTargets(ctx, all, false)
	if err != nil {
		return nil, err
	}
	all = ops.NodePortsSetArgs{Forwards: withoutUnresolved(all, targets)}.Normalize()
	return []byte(buildPortsRuleset(b.bridge(), all, func(f ops.PortForward) string {
		if leadsToProjectCell(f) {
			return targets[f.Cell]
		}
		return b.platformIP(f.Role)
	})), nil
}

// loadPorts checks, writes the script file and loads it. The platform forwards and the service ports share ONE table.
func (b *Backend) loadPorts(ctx context.Context, st portsState) error {
	script, err := b.renderPorts(ctx, st)
	if err != nil {
		return err
	}
	if _, err := b.Exec.Run(ctx, hostexec.Nft, []string{"-c", "-f", "-"}, script); err != nil {
		return ops.Errorf(ops.CodeBackend, "nftables refused the port rules")
	}
	if err := fsutil.WriteAtomic(b.portsPath(PortsRulesFile), script, 0o600); err != nil {
		return ops.Errorf(ops.CodeBackend, "cannot persist the port rules")
	}
	if _, err := b.Exec.Run(ctx, hostexec.Nft, []string{"-f", "-"}, script); err != nil {
		return ops.Errorf(ops.CodeBackend, "cannot load the port rules")
	}
	return nil
}

// RestorePorts loads the persisted list again (start-up). No file: nothing is forwarded and no table exists.
func (b *Backend) RestorePorts(ctx context.Context) error {
	if _, err := os.Stat(b.portsPath(portsFile)); os.IsNotExist(err) {
		return nil
	}
	b.portsMu.Lock()
	defer b.portsMu.Unlock()
	st, err := b.readPortsState()
	if err != nil {
		return err
	}
	// the stored list is checked like a new one, entry by entry: a damaged or edited entry is skipped and logged and
	// never keeps the others from loading (all-or-nothing would close every forward for one bad line; now only that
	// one port stays closed)
	st = b.sanitizePorts(ctx, st)
	return b.loadPorts(ctx, st)
}

// dbForwardTargets maps the cell names of the `db` and `service` forwards to their addresses. strict (a new list): a missing cell, a
// platform cell or a cell without an address is an error. Not strict (start-up): such a forward is left out, so a cell
// deleted in the meantime never keeps the whole restore from opening the other ports (fail closed for that one port).
func (b *Backend) dbForwardTargets(ctx context.Context, fw []ops.PortForward, strict bool) (map[string]string, error) {
	targets := map[string]string{}
	need := false
	for _, f := range fw {
		need = need || leadsToProjectCell(f)
	}
	if !need {
		return targets, nil
	}
	all, err := b.instances(ctx)
	if err != nil {
		return nil, err
	}
	for _, f := range fw {
		if !leadsToProjectCell(f) {
			continue
		}
		ok := false
		for _, in := range all {
			if in.Name != f.Cell {
				continue
			}
			// only project cells (a platform cell has a role); a quarantined cell stays cut off by the forward chain
			if ip, perr := netip.ParseAddr(in.Config[keyIP]); perr == nil && in.Config[keyRole] == "" {
				targets[f.Cell], ok = ip.String(), true
			}
		}
		if !ok && strict {
			return nil, ops.Errorf(ops.CodePortsForbidden, "cell '%s' is not a usable project cell for a %s forward", f.Cell, f.Role)
		}
	}
	return targets, nil
}

// withoutUnresolved drops the db forwards whose cell could not be resolved (see dbForwardTargets).
func withoutUnresolved(fw []ops.PortForward, targets map[string]string) []ops.PortForward {
	out := make([]ops.PortForward, 0, len(fw))
	for _, f := range fw {
		if leadsToProjectCell(f) && targets[f.Cell] == "" {
			continue
		}
		out = append(out, f)
	}
	return out
}
