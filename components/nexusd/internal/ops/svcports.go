package ops

import (
	"net/netip"
	"sort"
)

// port.set, port.delete, port.list: public TCP/UDP ports of ONE service of a project cell (a game server, a custom
// protocol). Unlike node.ports.set (the whole list of platform forwards) these ops change ONE entry and leave the
// platform list alone; on Incus both lists end up in the same nftables table (backend/incus/svcports.go).
//
// The customer never names a host address or a range: the host port is ONE number, the target is the cell of the
// service, and only the two protocols below exist. System ports and every port the platform uses stay closed.

// CodePortInUse answers a public port that already leads somewhere else (409).
const CodePortInUse = "port.in_use"

// MaxServicePorts bounds the list of one node (the rule set is rebuilt completely at every change).
const MaxServicePorts = 1024

func init() { securityStatus[CodePortInUse] = 409 }

// ServicePort is one published port of a service.
type ServicePort struct {
	Cell       string   `json:"cell"`
	Service    string   `json:"service"`
	Proto      string   `json:"proto"`
	PublicPort int      `json:"publicPort"`
	TargetPort int      `json:"targetPort"`
	From       []string `json:"from,omitempty"` // IPv4 CIDRs that may connect (empty: everybody)
}

// reservedPublicPort lists host ports a service port must never take: system ports, the ports of the platform
// (nexusd and dev stack, tunnel origins, cloudflared metrics, dev UI), the default SSH gateway and the database
// forwards. The forward is a DNAT in the prerouting hook, so it would also catch connections to the host's own
// services on that port.
func reservedPublicPort(p int) bool {
	return reservedHostPort(p) || p == 2222 || p == 3306 || p == 5432
}

// Validate checks names, protocol, ports and sources. It is also the check the stored list gets at start-up, so a
// damaged or edited file cannot open anything the contract forbids.
func (p ServicePort) Validate() error {
	if err := (ServiceRef{p.Cell, p.Service}).Validate(); err != nil {
		return err
	}
	if p.Proto != "tcp" && p.Proto != "udp" {
		return invalid("proto must be tcp or udp")
	}
	if p.PublicPort < 1 || p.PublicPort > 65535 || p.TargetPort < 1 || p.TargetPort > 65535 {
		return invalid("ports must be 1-65535")
	}
	if len(p.From) > MaxPortFrom {
		return invalid("at most %d sources", MaxPortFrom)
	}
	for _, c := range p.From {
		pf, err := netip.ParsePrefix(c)
		if err != nil || !pf.Addr().Is4() {
			return invalid("from must hold IPv4 CIDRs (the cell network has no IPv6)")
		}
	}
	if reservedPublicPort(p.PublicPort) {
		return Errorf(CodePortsForbidden, "public port %d is reserved", p.PublicPort)
	}
	return nil
}

// Normalized returns the port with masked, sorted, de-duplicated source prefixes (stable result, stable rule set).
func (p ServicePort) Normalized() ServicePort {
	seen := map[string]bool{}
	var from []string
	for _, c := range p.From {
		if pf, err := netip.ParsePrefix(c); err == nil {
			c = pf.Masked().String()
		}
		if !seen[c] {
			seen[c] = true
			from = append(from, c)
		}
	}
	sort.Strings(from)
	p.From = from
	return p
}

// PortSetArgs are the arguments of port.set. Idempotent: the same call again changes nothing; a call for a port the
// same service holds already replaces its target (and sources).
type PortSetArgs struct {
	Cell       string   `json:"cell"`
	Service    string   `json:"service"`
	Proto      string   `json:"proto"`
	PublicPort int      `json:"publicPort"`
	TargetPort int      `json:"targetPort"`
	From       []string `json:"from,omitempty"`
}

// Validate checks names, protocol, ports and sources; reserved ports are `ports.forbidden` (400).
func (a PortSetArgs) Validate() error { return a.Port().Validate() }

// Port is the entry the call describes.
func (a PortSetArgs) Port() ServicePort {
	return ServicePort{Cell: a.Cell, Service: a.Service, Proto: a.Proto, PublicPort: a.PublicPort, TargetPort: a.TargetPort, From: a.From}
}

// PortSetResult is the stored entry.
type PortSetResult struct {
	Port ServicePort `json:"port"`
}

// PortDeleteArgs are the arguments of port.delete. A port that is not there is not an error (idempotent); a port that
// belongs to ANOTHER service is `port.in_use` (409), so a service cannot close the port of a neighbour.
type PortDeleteArgs struct {
	Cell       string `json:"cell"`
	Service    string `json:"service"`
	Proto      string `json:"proto"`
	PublicPort int    `json:"publicPort"`
}

// Validate checks names, protocol and port.
func (a PortDeleteArgs) Validate() error {
	if err := (ServiceRef{a.Cell, a.Service}).Validate(); err != nil {
		return err
	}
	if a.Proto != "tcp" && a.Proto != "udp" {
		return invalid("proto must be tcp or udp")
	}
	if a.PublicPort < 1 || a.PublicPort > 65535 {
		return invalid("publicPort must be 1-65535")
	}
	return nil
}

// PortListArgs are the arguments of port.list; an empty Service lists every service port of the node.
type PortListArgs struct {
	Service string `json:"service,omitempty"`
}

// Validate checks the optional service name.
func (a PortListArgs) Validate() error {
	if a.Service == "" {
		return nil
	}
	return ValidService(a.Service)
}

// PortList is the result of port.list, sorted by protocol and public port.
type PortList struct {
	Ports []ServicePort `json:"ports"`
}

// SortServicePorts orders by protocol, then public port.
func SortServicePorts(p []ServicePort) {
	sort.Slice(p, func(i, j int) bool {
		if p[i].Proto != p[j].Proto {
			return p[i].Proto < p[j].Proto
		}
		return p[i].PublicPort < p[j].PublicPort
	})
}

func init() {
	def[PortSetArgs]("port.set", Spec{Resource: func(a any) (string, string) { return "service", a.(PortSetArgs).Service }})
	def[PortDeleteArgs]("port.delete", Spec{Resource: func(a any) (string, string) { return "service", a.(PortDeleteArgs).Service }})
	def[PortListArgs]("port.list", Spec{Resource: resNode})
	readOnly["port.list"] = true
}
