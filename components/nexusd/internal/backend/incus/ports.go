package incus

import (
	"context"
	"encoding/json"
	"fmt"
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
	Forwards  []ops.PortForward `json:"forwards"`
	AppliedAt string            `json:"appliedAt"`
}

// buildPortsRuleset renders the whole table. Pure function (tested); ip maps a role to its cell address.
func buildPortsRuleset(bridge string, fw []ops.PortForward, ip func(role string) string) string {
	var s strings.Builder
	s.WriteString("add table inet opennexus_ports\ndelete table inet opennexus_ports\n")
	s.WriteString("table inet opennexus_ports {\n\tchain prerouting {\n\t\ttype nat hook prerouting priority dstnat; policy accept;\n")
	for _, f := range fw {
		src := ""
		if len(f.From) > 0 {
			src = fmt.Sprintf("ip saddr { %s } ", strings.Join(f.From, ", "))
		}
		fmt.Fprintf(&s, "\t\tiifname != %q iifname != \"lo\" %s%s dport %d ct mark set %s dnat ip to %s:%d\n",
			bridge, src, f.Proto, f.HostPort, portsMark, ip(f.Role), f.CellPort)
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
	st := portsState{Forwards: a.Normalize(), AppliedAt: time.Now().UTC().Format(time.RFC3339)}
	if err := b.loadPorts(ctx, st); err != nil {
		return ops.NodePortsSetResult{}, err
	}
	data, _ := json.Marshal(st)
	if err := fsutil.WriteAtomic(b.portsPath(portsFile), data, 0o600); err != nil {
		return ops.NodePortsSetResult{}, ops.Errorf(ops.CodeBackend, "cannot persist the port list")
	}
	return ops.NodePortsSetResult{Forwards: st.Forwards, AppliedAt: st.AppliedAt}, nil
}

// loadPorts checks, writes the script file and loads it.
func (b *Backend) loadPorts(ctx context.Context, st portsState) error {
	script := []byte(buildPortsRuleset(b.bridge(), st.Forwards, b.platformIP))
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
	data, err := os.ReadFile(b.portsPath(portsFile))
	if os.IsNotExist(err) {
		return nil
	} else if err != nil {
		return err
	}
	var st portsState
	if err := json.Unmarshal(data, &st); err != nil {
		return fmt.Errorf("%s: %w", portsFile, err)
	}
	// the stored list is checked like a new one: a damaged or edited file must not open anything the contract forbids
	if err := (ops.NodePortsSetArgs{Forwards: st.Forwards}).Validate(); err != nil {
		return fmt.Errorf("%s: %w", portsFile, err)
	}
	return b.loadPorts(ctx, st)
}
