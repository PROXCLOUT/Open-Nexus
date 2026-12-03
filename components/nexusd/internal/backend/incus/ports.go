package incus

import (
	"context"
	"encoding/json"
	"fmt"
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

// buildPortsRuleset renders the whole table. Pure function (tested); ip maps a forward to the address it leads to
// (the cell of its role, or the project cell of a `db` forward).
func buildPortsRuleset(bridge string, fw []ops.PortForward, ip func(f ops.PortForward) string) string {
	var s strings.Builder
	s.WriteString("add table inet opennexus_ports\ndelete table inet opennexus_ports\n")
	s.WriteString("table inet opennexus_ports {\n\tchain prerouting {\n\t\ttype nat hook prerouting priority dstnat; policy accept;\n")
	for _, f := range fw {
		src := ""
		if len(f.From) > 0 {
			src = fmt.Sprintf("ip saddr { %s } ", strings.Join(f.From, ", "))
		}
		fmt.Fprintf(&s, "\t\tiifname != %q iifname != \"lo\" %s%s dport %d ct mark set %s dnat ip to %s:%d\n",
			bridge, src, f.Proto, f.HostPort, portsMark, ip(f), f.CellPort)
	}
	s.WriteString("\t}\n}\n")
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
	// the service ports stay; a platform forward may not shadow one of them (a duplicate dport would silently lose)
	st := portsState{Forwards: a.Normalize(), Services: old.Services}
	for _, f := range st.Forwards {
		for _, sp := range st.Services {
			if sp.Proto == f.Proto && sp.PublicPort == f.HostPort {
				return ops.NodePortsSetResult{}, ops.Errorf(ops.CodePortInUse, "host port %d/%s belongs to a service", f.HostPort, f.Proto)
			}
		}
	}
	if _, err := b.dbForwardTargets(ctx, st.Forwards, true); err != nil {
		return ops.NodePortsSetResult{}, err
	}
	if err := b.commitPorts(ctx, &st); err != nil {
		return ops.NodePortsSetResult{}, err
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

// loadPorts checks, writes the script file and loads it. The platform forwards and the service ports share ONE table.
func (b *Backend) loadPorts(ctx context.Context, st portsState) error {
	all := append([]ops.PortForward{}, st.Forwards...)
	for _, sp := range st.Services {
		all = append(all, ops.PortForward{Role: serviceRole, Proto: sp.Proto, HostPort: sp.PublicPort, CellPort: sp.TargetPort, From: sp.From, Cell: sp.Cell})
	}
	targets, err := b.dbForwardTargets(ctx, all, false)
	if err != nil {
		return err
	}
	all = ops.NodePortsSetArgs{Forwards: withoutUnresolved(all, targets)}.Normalize()
	script := []byte(buildPortsRuleset(b.bridge(), all, func(f ops.PortForward) string {
		if leadsToProjectCell(f) {
			return targets[f.Cell]
		}
		return b.platformIP(f.Role)
	}))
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
	// the stored list is checked like a new one: a damaged or edited file must not open anything the contract forbids
	if err := (ops.NodePortsSetArgs{Forwards: st.Forwards}).Validate(); err != nil {
		return fmt.Errorf("%s: %w", portsFile, err)
	}
	if err := checkServicePorts(st); err != nil {
		return fmt.Errorf("%s: %w", portsFile, err)
	}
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
