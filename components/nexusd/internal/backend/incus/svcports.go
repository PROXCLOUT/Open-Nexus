package incus

import (
	"context"
	"fmt"
	"net/netip"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// port.set, port.delete, port.list on Incus: public TCP/UDP ports of a service (e.g. a Minecraft server).
//
// Mechanism: the SAME nftables DNAT table as node.ports.set (ports.go), one rule per port, role "service". The
// recommended alternative (an Incus proxy device with listen=tcp:0.0.0.0:<p>) was NOT used, for the reasons in the
// header of ports.go: a listening socket on the host needs an accept rule in the host table (`policy drop`, owned by
// host-setup.sh, nexusd must not edit it), it hides the real client address (the intrusion prevention and any
// per-IP rule of the game server would see the host), and a user-space proxy per port costs a process each. With DNAT
// the host table stays untouched and exactly the ports of this list are open; the forward chain of the cell table
// lets only these marked flows into the bridge, after the quarantine cuts.
//
// The service list lives in ports.json next to the platform list (field servicePorts), so node.ports.set (the whole
// platform list) can never wipe it and vice versa; both are rendered into one table and re-applied at start
// (RestorePorts). The service inside the cell must listen on the cell address (0.0.0.0), not only on 127.0.0.1.
//
// NOT TESTED ON A REAL HOST (auf echtem Host ungetestet): the tests check the generated rules and the nft calls
// against a fake runner.

// serviceRole marks the forwards that come from port.set (never from node.ports.set: its table has no such pair).
const serviceRole = "service"

// leadsToProjectCell: the forward targets a project cell by name (db forwards and service ports).
func leadsToProjectCell(f ops.PortForward) bool { return f.Role == "db" || f.Role == serviceRole }

// checkServicePorts validates the stored service list like a new call and refuses duplicates and clashes with the
// platform list (a damaged or edited ports.json must not open anything port.set would refuse).
func checkServicePorts(st portsState) error {
	if len(st.Services) > ops.MaxServicePorts {
		return fmt.Errorf("too many service ports")
	}
	type key struct {
		proto string
		port  int
	}
	seen := map[key]bool{}
	for _, f := range st.Forwards {
		seen[key{f.Proto, f.HostPort}] = true
	}
	for _, sp := range st.Services {
		if err := sp.Validate(); err != nil {
			return err
		}
		k := key{sp.Proto, sp.PublicPort}
		if seen[k] {
			return fmt.Errorf("host port %d/%s is forwarded twice", sp.PublicPort, sp.Proto)
		}
		seen[k] = true
	}
	return nil
}

func sameServicePort(a, b ops.ServicePort) bool {
	if a.Cell != b.Cell || a.Service != b.Service || a.Proto != b.Proto || a.PublicPort != b.PublicPort ||
		a.TargetPort != b.TargetPort || len(a.From) != len(b.From) {
		return false
	}
	for i := range a.From {
		if a.From[i] != b.From[i] {
			return false
		}
	}
	return true
}

// PortSet publishes one port. Idempotent; a port another service (or the platform) holds is port.in_use (409).
func (b *Backend) PortSet(ctx context.Context, a ops.PortSetArgs) (ops.PortSetResult, error) {
	if err := a.Validate(); err != nil { // the pipeline validated already; the rule text never trusts that
		return ops.PortSetResult{}, err
	}
	p := a.Port().Normalized()
	b.portsMu.Lock()
	defer b.portsMu.Unlock()
	st, err := b.readPortsState()
	if err != nil {
		return ops.PortSetResult{}, ops.Errorf(ops.CodeBackend, "cannot read the stored port list")
	}
	for _, f := range st.Forwards {
		if f.Proto == p.Proto && f.HostPort == p.PublicPort {
			return ops.PortSetResult{}, ops.Errorf(ops.CodePortInUse, "host port %d/%s is used by the platform", p.PublicPort, p.Proto)
		}
	}
	at := -1
	for i, sp := range st.Services {
		if sp.Proto != p.Proto || sp.PublicPort != p.PublicPort {
			continue
		}
		if sp.Cell != p.Cell || sp.Service != p.Service {
			return ops.PortSetResult{}, ops.Errorf(ops.CodePortInUse, "host port %d/%s is used by another service", p.PublicPort, p.Proto)
		}
		at = i
	}
	if at >= 0 && sameServicePort(st.Services[at], p) {
		return ops.PortSetResult{Port: p}, nil // nothing to do
	}
	in, err := b.instance(ctx, p.Cell)
	if err != nil {
		return ops.PortSetResult{}, err
	}
	// only a project cell (a platform cell has a role) with an address that is not pending deletion
	if _, perr := netip.ParseAddr(in.Config[keyIP]); perr != nil || in.Config[keyRole] != "" || in.Config[keyPurge] != "" {
		return ops.PortSetResult{}, ops.Errorf(ops.CodePortsForbidden, "cell '%s' is not a usable project cell for a service port", p.Cell)
	}
	if at < 0 {
		if len(st.Services) >= ops.MaxServicePorts {
			return ops.PortSetResult{}, ops.Errorf(ops.CodePortsForbidden, "at most %d service ports per node", ops.MaxServicePorts)
		}
		st.Services = append(st.Services, p)
	} else {
		st.Services[at] = p
	}
	ops.SortServicePorts(st.Services)
	if err := b.commitPorts(ctx, &st); err != nil {
		return ops.PortSetResult{}, err
	}
	return ops.PortSetResult{Port: p}, nil
}

// PortDelete closes one port. A port that is not there is fine; one that belongs to another service is port.in_use.
func (b *Backend) PortDelete(ctx context.Context, a ops.PortDeleteArgs) (ops.Empty, error) {
	if err := a.Validate(); err != nil {
		return ops.Empty{}, err
	}
	b.portsMu.Lock()
	defer b.portsMu.Unlock()
	st, err := b.readPortsState()
	if err != nil {
		return ops.Empty{}, ops.Errorf(ops.CodeBackend, "cannot read the stored port list")
	}
	keep := make([]ops.ServicePort, 0, len(st.Services))
	found := false
	for _, sp := range st.Services {
		if sp.Proto == a.Proto && sp.PublicPort == a.PublicPort {
			if sp.Cell != a.Cell || sp.Service != a.Service {
				return ops.Empty{}, ops.Errorf(ops.CodePortInUse, "host port %d/%s belongs to another service", a.PublicPort, a.Proto)
			}
			found = true
			continue
		}
		keep = append(keep, sp)
	}
	if !found {
		return ops.Empty{}, nil
	}
	st.Services = keep
	return ops.Empty{}, b.commitPorts(ctx, &st)
}

// PortList lists the service ports, optionally of one service.
func (b *Backend) PortList(_ context.Context, a ops.PortListArgs) (ops.PortList, error) {
	b.portsMu.Lock()
	defer b.portsMu.Unlock()
	st, err := b.readPortsState()
	if err != nil {
		return ops.PortList{}, ops.Errorf(ops.CodeBackend, "cannot read the stored port list")
	}
	out := ops.PortList{Ports: []ops.ServicePort{}}
	for _, sp := range st.Services {
		if a.Service == "" || sp.Service == a.Service {
			out.Ports = append(out.Ports, sp)
		}
	}
	ops.SortServicePorts(out.Ports)
	return out, nil
}

// dropCellPorts closes every service port of a cell that is about to be purged: its address could be handed to a
// NEW cell, and a stale rule would then publish that cell's ports. No port: no nft call.
func (b *Backend) dropCellPorts(ctx context.Context, cell string) error {
	b.portsMu.Lock()
	defer b.portsMu.Unlock()
	st, err := b.readPortsState()
	if err != nil {
		return ops.Errorf(ops.CodeBackend, "cannot read the stored port list")
	}
	keep := make([]ops.ServicePort, 0, len(st.Services))
	for _, sp := range st.Services {
		if sp.Cell != cell {
			keep = append(keep, sp)
		}
	}
	if len(keep) == len(st.Services) {
		return nil
	}
	st.Services = keep
	return b.commitPorts(ctx, &st)
}
