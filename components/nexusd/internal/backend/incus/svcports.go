package incus

import (
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"log/slog"
	"net"
	"net/netip"
	"os"
	"strconv"
	"strings"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/hostexec"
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

// forwardHolds: does a platform forward of the list take this host port?
func forwardHolds(fw []ops.PortForward, proto string, port int) bool {
	for _, f := range fw {
		if f.Proto == proto && f.HostPort == port {
			return true
		}
	}
	return false
}

// reservedHostPorts are the host ports nexusd learns from its own configuration and state, on top of the static list
// of ops.ReservedPublicPort: the port of the approval page (--approval-listen), the ports nexusd listens on
// (--listen), the ports declared as expected listeners (--expected-ports, which host-setup.sh opens with
// --allow-tcp) and the port of the SSH gateway as configured in p-ssh. A service port on one of them would catch
// connections to those listeners with the DNAT in the prerouting hook.
func (b *Backend) reservedHostPorts(ctx context.Context) map[int]string {
	r := map[int]string{}
	if b.ApprovalPort > 0 {
		r[b.ApprovalPort] = "approval page"
	}
	for _, p := range b.ExpectedPorts {
		r[p] = "expected port"
	}
	for _, l := range b.Listen {
		if _, port, err := net.SplitHostPort(l); err == nil {
			if n, err := strconv.Atoi(port); err == nil && n > 0 {
				r[n] = "nexusd listener"
			}
		}
	}
	if gw, ok := b.sshLoadGateway(ctx); ok && gw.Port > 0 {
		r[gw.Port] = "ssh gateway"
	}
	return r
}

// checkTarget refuses a target port the platform uses inside the cell: the static list (ops.TargetPortForbidden)
// and the HTTP port of every service of the cell (the edge routes it with TLS and WAF; published raw it would bypass
// both). port.target_forbidden (400).
func checkTarget(in instance, p ops.ServicePort) error {
	if ops.TargetPortForbidden(p.Proto, p.TargetPort) {
		return ops.Errorf(ops.CodePortTargetForbidden, "target port %d is used by the platform inside the cell", p.TargetPort)
	}
	for k, raw := range in.Config {
		svc, ok := strings.CutPrefix(k, keySvcPre)
		if !ok || raw == "" {
			continue
		}
		var m svcMeta
		if json.Unmarshal([]byte(raw), &m) == nil && m.Port == p.TargetPort {
			return ops.Errorf(ops.CodePortTargetForbidden, "target port %d is the web port of service %s (the edge serves it)", p.TargetPort, svc)
		}
	}
	return nil
}

// sanitizePorts checks the stored lists like new calls, ENTRY BY ENTRY (start-up): an invalid entry, a duplicate, a
// clash with the platform list or a port the configuration reserves is skipped and logged, never fatal for the rest
// (all-or-nothing would turn one damaged line into "nothing is forwarded"). Cells are checked later (not strict
// resolution in loadPorts), the static target rules here.
func (b *Backend) sanitizePorts(ctx context.Context, st portsState) portsState {
	type key struct {
		proto string
		port  int
	}
	seen := map[key]bool{}
	var fw []ops.PortForward
	for _, f := range st.Forwards {
		k := key{f.Proto, f.HostPort}
		if err := (ops.NodePortsSetArgs{Forwards: []ops.PortForward{f}}).Validate(); err != nil || seen[k] {
			slog.Warn("stored forward skipped", "role", f.Role, "proto", f.Proto, "hostPort", f.HostPort, "err", err)
			continue
		}
		seen[k] = true
		fw = append(fw, f)
	}
	st.Forwards = fw
	reserved := b.reservedHostPorts(ctx)
	var sv []ops.ServicePort
	for _, sp := range st.Services {
		k := key{sp.Proto, sp.PublicPort}
		err := sp.Validate()
		if err == nil && reserved[sp.PublicPort] != "" {
			err = fmt.Errorf("host port is reserved (%s)", reserved[sp.PublicPort])
		}
		if err == nil && seen[k] {
			err = fmt.Errorf("host port forwarded twice")
		}
		if err == nil && len(sv) >= ops.MaxServicePorts {
			err = fmt.Errorf("too many service ports")
		}
		if err != nil {
			slog.Warn("stored service port skipped", "cell", sp.Cell, "service", sp.Service, "proto", sp.Proto, "port", sp.PublicPort, "err", err)
			continue
		}
		seen[k] = true
		sv = append(sv, sp)
	}
	st.Services = sv
	return st
}

// closeFlows deletes the tracked flows of a closed (or replaced) service port, so an open connection does not
// outlive the port: conntrack keeps a flow alive after its DNAT rule is gone. Only through the hostexec allowlist
// (flows of ONE port with the mark of this table); best effort, because "nothing to delete" is an error exit of
// conntrack and the port is closed for new flows either way. NOT TESTED ON A REAL HOST.
func (b *Backend) closeFlows(ctx context.Context, proto string, port int) {
	if _, err := b.Exec.Run(ctx, hostexec.Conntrack, []string{"-D", "-p", proto, "--orig-port-dst", strconv.Itoa(port), "--mark", portsMark}, nil); err != nil {
		slog.Debug("conntrack flush of a closed port", "proto", proto, "port", port, "err", err)
	}
}

// refreshPorts keeps the port table in step with the cells that exist (applyNft calls it after every change of the
// cell table). A service port whose cell is gone is dropped (the address may be handed to a NEW cell by allocIP, a
// stale rule would publish that cell's ports), and the table is loaded again when an address changed. It only acts
// when there is a service port or a db forward: no nft call otherwise. Best effort (the caller logs).
func (b *Backend) refreshPorts(ctx context.Context) error {
	b.portsMu.Lock()
	defer b.portsMu.Unlock()
	st, err := b.readPortsState()
	if err != nil {
		return err
	}
	if len(st.Services) == 0 && !hasCellForward(st.Forwards) {
		return nil
	}
	all, err := b.instances(ctx)
	if err != nil {
		return err
	}
	alive := map[string]bool{}
	for _, in := range all {
		if in.Config[keyRole] == "" && in.Config[keyPurge] == "" {
			alive[in.Name] = true
		}
	}
	keep := make([]ops.ServicePort, 0, len(st.Services))
	var gone []ops.ServicePort
	for _, sp := range st.Services {
		if alive[sp.Cell] {
			keep = append(keep, sp)
		} else {
			gone = append(gone, sp)
		}
	}
	if len(gone) == 0 {
		// no port to drop: reload only when the rendered rules differ from the loaded ones (an address changed)
		script, err := b.renderPorts(ctx, st)
		if err != nil {
			return err
		}
		if old, rerr := os.ReadFile(b.portsPath(PortsRulesFile)); rerr == nil && bytes.Equal(old, script) {
			return nil
		}
		return b.commitPorts(ctx, &st)
	}
	for _, sp := range gone {
		slog.Warn("service port dropped: its cell is gone", "cell", sp.Cell, "service", sp.Service, "proto", sp.Proto, "port", sp.PublicPort)
	}
	st.Services = keep
	if err := b.commitPorts(ctx, &st); err != nil {
		return err
	}
	for _, sp := range gone {
		b.closeFlows(ctx, sp.Proto, sp.PublicPort)
	}
	return nil
}

func hasCellForward(fw []ops.PortForward) bool {
	for _, f := range fw {
		if leadsToProjectCell(f) {
			return true
		}
	}
	return false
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
	if why := b.reservedHostPorts(ctx)[p.PublicPort]; why != "" { // what the static list cannot know: nexusd's own configuration
		return ops.PortSetResult{}, ops.Errorf(ops.CodePortsForbidden, "public port %d is reserved (%s)", p.PublicPort, why)
	}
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
	if m, ok := b.meta(in, p.Service); ok && m.Stack != nil { // typed public ports of a stack come with the control plane (ADR-0030 phase 2)
		return ops.PortSetResult{}, ops.Errorf(ops.CodePortsForbidden, "service '%s' is a stack: public ports of a stack are not available yet", p.Service)
	} else if ok && m.Image != nil {
		if err := notLocked(in); err != nil {
			return ops.PortSetResult{}, err
		}
		if err := b.checkImageTarget(ctx, in, m, p); err != nil {
			return ops.PortSetResult{}, err
		}
	} else if err := checkTarget(in, p); err != nil {
		return ops.PortSetResult{}, err
	}
	oldTarget := 0
	if at >= 0 {
		oldTarget = st.Services[at].TargetPort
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
	if oldTarget != 0 && oldTarget != p.TargetPort { // flows to the old target must not live on
		b.closeFlows(ctx, p.Proto, p.PublicPort)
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
	if err := b.commitPorts(ctx, &st); err != nil {
		return ops.Empty{}, err
	}
	b.closeFlows(ctx, a.Proto, a.PublicPort) // open connections end with the port
	return ops.Empty{}, nil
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
	var gone []ops.ServicePort
	for _, sp := range st.Services {
		if sp.Cell != cell {
			keep = append(keep, sp)
		} else {
			gone = append(gone, sp)
		}
	}
	if len(gone) == 0 {
		return nil
	}
	st.Services = keep
	if err := b.commitPorts(ctx, &st); err != nil {
		return err
	}
	for _, sp := range gone {
		b.closeFlows(ctx, sp.Proto, sp.PublicPort)
	}
	return nil
}

// closeServiceFlows ends the tracked flows of every published port of one service (BC-25): after an update the table points at the
// new instance, but a UDP flow that keeps sending stays mapped to the old address in conntrack. Through the hostexec allowlist
// (argv of the conntrack tool, no shell); a netlink call without the tool is [Phase 0]. NOT TESTED ON A REAL HOST.
func (b *Backend) closeServiceFlows(ctx context.Context, cell, service string) {
	b.portsMu.Lock()
	st, err := b.readPortsState()
	b.portsMu.Unlock()
	if err != nil {
		slog.Warn("the ports of a service could not be read to end their flows", "err", err)
		return
	}
	for _, sp := range st.Services {
		if sp.Cell == cell && sp.Service == service {
			b.closeFlows(ctx, sp.Proto, sp.PublicPort)
		}
	}
}
