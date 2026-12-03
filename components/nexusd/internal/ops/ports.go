package ops

import (
	"net/netip"
	"sort"
)

// node.ports.set (contracts/nexusd-ops.md, "Plattform-Zellen"): the WHOLE list of host ports that are forwarded to
// platform cells. Only the pairs of the contract table exist; everything else is `ports.forbidden`.

// CodePortsForbidden answers a forward that is not on the table of the contract (400).
const CodePortsForbidden = "ports.forbidden"

// MaxPortForwards bounds the list; MaxPortFrom the source list of one forward.
const (
	MaxPortForwards = 32
	MaxPortFrom     = 32
)

func init() { securityStatus[CodePortsForbidden] = 400 }

// PortForward is one forward of a platform role.
type PortForward struct {
	Role     string   `json:"role"`
	Proto    string   `json:"proto"`
	HostPort int      `json:"hostPort"`
	CellPort int      `json:"cellPort"`
	From     []string `json:"from,omitempty"` // IPv4 sources that may use the forward (empty: everybody; role db: mandatory)
	// Cell names the project cell a `db` forward leads to (database.access.set opened its engine for the cell address).
	// Platform roles lead to their own cell and must not carry one.
	Cell string `json:"cell,omitempty"`
}

// portPair is one allowed pair; HostFree means the host port may differ (ssh).
type portPair struct {
	Role, Proto string
	Port        int
	HostFree    bool
}

// allowedPorts is the table of the contract: role, protocol, port (host = cell port unless HostFree).
var allowedPorts = []portPair{
	{"edge", "tcp", 80, false}, {"edge", "tcp", 443, false}, {"edge", "udp", 443, false},
	// the control plane listener of the edge in direct mode (caddy.PanelPort): the host port is free (installer --panel-port)
	{"edge", "tcp", 4200, true},
	{"dns", "tcp", 53, false}, {"dns", "udp", 53, false},
	{"mail", "tcp", 25, false}, {"mail", "tcp", 465, false}, {"mail", "tcp", 587, false}, {"mail", "tcp", 993, false},
	{"ssh", "tcp", 22, true},
	// ADR-0024: a database of a project cell, opened for ONE subscription by an operator switch. The host port is free
	// (one per service), the cell port is the engine port, `cell` and a non-empty `from` are mandatory.
	{"db", "tcp", 3306, true}, {"db", "tcp", 5432, true},
}

// edgeMailHostPort lists the host ports of the fixed platform forwards (a db forward must never shadow them).
func edgeMailHostPort(p int) bool {
	for _, a := range allowedPorts {
		if a.Role != "db" && !a.HostFree && a.Port == p {
			return true
		}
	}
	return false
}

// reservedHostPort lists host ports of an ssh forward that would shadow the host itself: nexusd and the dev stack
// (7700-7799), the tunnel origin range (18000-18999), cloudflared metrics, the dev UI. The forward is a DNAT in the
// prerouting hook, so it would also catch connections to the host's own services on that port.
func reservedHostPort(p int) bool {
	return p < 1024 || (p >= 7700 && p <= 7799) || (p >= 18000 && p <= 18999) || p == 20241 || p == 5173
}

// NodePortsSetArgs are the arguments of node.ports.set.
type NodePortsSetArgs struct {
	Forwards []PortForward `json:"forwards"`
}

// Validate checks every forward against the table; duplicates (protocol and host port) are refused.
func (a NodePortsSetArgs) Validate() error {
	if a.Forwards == nil {
		return invalid("forwards is required (an empty list closes everything)")
	}
	if len(a.Forwards) > MaxPortForwards {
		return invalid("at most %d forwards", MaxPortForwards)
	}
	type key struct {
		proto string
		port  int
	}
	seen := map[key]bool{}
	for _, f := range a.Forwards {
		if f.Proto != "tcp" && f.Proto != "udp" {
			return invalid("proto must be tcp or udp")
		}
		if f.HostPort < 1 || f.HostPort > 65535 || f.CellPort < 1 || f.CellPort > 65535 {
			return invalid("ports must be 1-65535")
		}
		if len(f.From) > MaxPortFrom {
			return invalid("at most %d sources per forward", MaxPortFrom)
		}
		for _, c := range f.From {
			p, err := netip.ParsePrefix(c)
			if err != nil || !p.Addr().Is4() {
				return invalid("from must hold IPv4 CIDRs (the cell network has no IPv6)")
			}
		}
		if err := f.allowed(); err != nil {
			return err
		}
		k := key{f.Proto, f.HostPort}
		if seen[k] {
			return invalid("host port %d/%s is forwarded twice", f.HostPort, f.Proto)
		}
		seen[k] = true
	}
	return nil
}

func (f PortForward) allowed() error {
	if f.Role == "db" {
		if err := ValidName(f.Cell); err != nil {
			return Errorf(CodePortsForbidden, "a db forward names the cell it leads to")
		}
		if len(f.From) == 0 {
			return Errorf(CodePortsForbidden, "a db forward needs a source allowlist (from)")
		}
		if reservedHostPort(f.HostPort) || edgeMailHostPort(f.HostPort) {
			return Errorf(CodePortsForbidden, "host port %d is reserved", f.HostPort)
		}
	} else if f.Cell != "" {
		return Errorf(CodePortsForbidden, "only a db forward leads to a project cell")
	}
	for _, p := range allowedPorts {
		if p.Role != f.Role || p.Proto != f.Proto || p.Port != f.CellPort {
			continue
		}
		if p.HostFree {
			if reservedHostPort(f.HostPort) {
				return Errorf(CodePortsForbidden, "host port %d is reserved", f.HostPort)
			}
			return nil
		}
		if f.HostPort == p.Port {
			return nil
		}
	}
	return Errorf(CodePortsForbidden, "forward %s %s/%d is not on the allowed list", f.Role, f.Proto, f.CellPort)
}

// Normalize returns the forwards sorted (role, proto, host port) with masked, sorted source prefixes, for a stable
// result and a stable rule set.
func (a NodePortsSetArgs) Normalize() []PortForward {
	out := make([]PortForward, len(a.Forwards))
	for i, f := range a.Forwards {
		f.From = append([]string(nil), f.From...)
		for j, c := range f.From {
			if p, err := netip.ParsePrefix(c); err == nil {
				f.From[j] = p.Masked().String()
			}
		}
		sort.Strings(f.From)
		if len(f.From) == 0 {
			f.From = nil
		}
		out[i] = f
	}
	sort.Slice(out, func(i, j int) bool {
		a, b := out[i], out[j]
		if a.Role != b.Role {
			return a.Role < b.Role
		}
		if a.Proto != b.Proto {
			return a.Proto < b.Proto
		}
		return a.HostPort < b.HostPort
	})
	return out
}

// NodePortsSetResult is the result of node.ports.set.
type NodePortsSetResult struct {
	Forwards  []PortForward `json:"forwards"`
	AppliedAt string        `json:"appliedAt"`
}

func init() {
	def[NodePortsSetArgs]("node.ports.set", Spec{Resource: resNode})
}
