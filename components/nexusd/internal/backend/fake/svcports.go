package fake

import (
	"context"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// port.set, port.delete, port.list of the simulation (memory only, nothing is opened). Same rules as the Incus
// backend: idempotent, a port of another service or of the platform list is port.in_use.

// PortSet publishes one service port.
func (b *Backend) PortSet(_ context.Context, a ops.PortSetArgs) (ops.PortSetResult, error) {
	if err := a.Validate(); err != nil {
		return ops.PortSetResult{}, err
	}
	p := a.Port().Normalized()
	b.mu.Lock()
	defer b.mu.Unlock()
	for _, f := range b.ports {
		if f.Proto == p.Proto && f.HostPort == p.PublicPort {
			return ops.PortSetResult{}, ops.Errorf(ops.CodePortInUse, "host port %d/%s is used by the platform", p.PublicPort, p.Proto)
		}
	}
	at := -1
	for i, sp := range b.svcPorts {
		if sp.Proto == p.Proto && sp.PublicPort == p.PublicPort {
			if sp.Cell != p.Cell || sp.Service != p.Service {
				return ops.PortSetResult{}, ops.Errorf(ops.CodePortInUse, "host port %d/%s is used by another service", p.PublicPort, p.Proto)
			}
			at = i
		}
	}
	if _, err := b.cell(p.Cell); err != nil {
		return ops.PortSetResult{}, err
	}
	if s := b.st.Services[p.Cell][p.Service]; s != nil && s.Runtime == "image" {
		if err := imagePortAllowed(s, p); err != nil {
			return ops.PortSetResult{}, err
		}
	}
	if at >= 0 {
		b.svcPorts[at] = p
	} else {
		b.svcPorts = append(b.svcPorts, p)
	}
	ops.SortServicePorts(b.svcPorts)
	return ops.PortSetResult{Port: p}, nil
}

// PortDelete closes one service port; a missing port is fine.
func (b *Backend) PortDelete(_ context.Context, a ops.PortDeleteArgs) (ops.Empty, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	keep := make([]ops.ServicePort, 0, len(b.svcPorts))
	for _, sp := range b.svcPorts {
		if sp.Proto == a.Proto && sp.PublicPort == a.PublicPort {
			if sp.Cell != a.Cell || sp.Service != a.Service {
				return ops.Empty{}, ops.Errorf(ops.CodePortInUse, "host port %d/%s belongs to another service", a.PublicPort, a.Proto)
			}
			continue
		}
		keep = append(keep, sp)
	}
	b.svcPorts = keep
	return ops.Empty{}, nil
}

// PortList lists the service ports, optionally of one service.
func (b *Backend) PortList(_ context.Context, a ops.PortListArgs) (ops.PortList, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	out := ops.PortList{Ports: []ops.ServicePort{}}
	for _, sp := range b.svcPorts {
		if a.Service == "" || sp.Service == a.Service {
			out.Ports = append(out.Ports, sp)
		}
	}
	return out, nil
}

// dropSvcPorts closes the service ports of a purged cell (the caller holds b.mu).
func (b *Backend) dropSvcPorts(cell string) {
	keep := make([]ops.ServicePort, 0, len(b.svcPorts))
	for _, sp := range b.svcPorts {
		if sp.Cell != cell {
			keep = append(keep, sp)
		}
	}
	b.svcPorts = keep
}

// dropSvcPortsOf closes the service ports of one service (the caller holds b.mu).
func (b *Backend) dropSvcPortsOf(cell, service string) {
	keep := make([]ops.ServicePort, 0, len(b.svcPorts))
	for _, sp := range b.svcPorts {
		if sp.Cell != cell || sp.Service != service {
			keep = append(keep, sp)
		}
	}
	b.svcPorts = keep
}

// imagePortAllowed: a container service publishes only its declared public ports with the declared host port, and never the
// port the edge routes (same rule as the incus backend).
func imagePortAllowed(s *service, p ops.ServicePort) error {
	if p.Proto == "tcp" && s.Port != 0 && p.TargetPort == s.Port {
		return ops.Errorf(ops.CodePortsForbidden, "port %d is routed by the edge and may not be published as well", p.TargetPort)
	}
	for _, e := range s.Ports {
		if !e.Public || e.Proto != p.Proto || !e.Covers(p.TargetPort) {
			continue
		}
		pub := e.PublicPort
		if e.ContainerPort == 0 {
			pub = e.PublicPortFrom + (p.TargetPort - e.ContainerPortFrom)
		}
		if pub == p.PublicPort {
			return nil
		}
	}
	return ops.Errorf(ops.CodePortsForbidden, "container port %d/%s is not a declared public port of the service", p.TargetPort, p.Proto)
}
