package incus

import (
	"context"
	"fmt"
	"net/netip"
	"sort"
	"strconv"
	"strings"
)

// Firewall rules of the stack networks, part of the ONE ruleset that applyNft renders from the instances (table inet opennexus, one
// atomic transaction together with the cells and every instance, loaded before an instance starts and persisted for boot). Typed
// values only: bridge names that match stackNetName, netip addresses, port numbers.
//
//	inside a stack            free (as in Compose)
//	stack -> other stack, cell, platform cell, host (forward), internet     dropped, except what the egress list of the stack allows
//	anything -> stack         dropped, except the edge to the route port of the one routed instance
//	port 25                   never leaves a stack
//
// The host's own input is scripts/host-setup.sh's job (iifname "n-*": DHCP and DNS only). Egress needs a masquerade because the
// network has ipv4.nat=false: the nat chain below rewrites the source of what the forward rules let out.

// nftStackInst is one stack instance as the ruleset sees it.
type nftStackInst struct {
	IP          netip.Addr
	Allow       []nftAllow
	RoutePort   int // 0: no edge access
	Quarantined bool
}

// nftStack is one stack network with its instances.
type nftStack struct {
	Bridge string
	Subnet netip.Prefix
	Insts  []nftStackInst
}

// stackRules renders the forward rules (placed after "ct state established,related accept") and the quarantine lines (placed before
// it) and the nat chain body. cellBridge and edge describe where the edge reaches the stack from.
func stackRules(stacks []nftStack, cellBridge string, edge netip.Addr) (quarantine, forward, nat []string) {
	sort.Slice(stacks, func(i, j int) bool { return stacks[i].Bridge < stacks[j].Bridge })
	for _, s := range stacks {
		br := s.Bridge
		insts := append([]nftStackInst{}, s.Insts...)
		sort.Slice(insts, func(i, j int) bool { return insts[i].IP.Less(insts[j].IP) })
		for _, in := range insts {
			if in.Quarantined { // a quarantined parent: no packet in either direction (as for cells, B-22)
				quarantine = append(quarantine, fmt.Sprintf("iifname %q ip saddr %s drop", br, in.IP), fmt.Sprintf("oifname %q ip daddr %s drop", br, in.IP))
			}
		}
		forward = append(forward, fmt.Sprintf("iifname %q oifname %q accept", br, br))
		forward = append(forward, fmt.Sprintf("iifname %q meta l4proto { tcp, udp } th dport 25 drop", br))
		for _, in := range insts {
			if in.RoutePort > 0 && edge.IsValid() && cellBridge != "" {
				forward = append(forward, fmt.Sprintf("iifname %q ip saddr %s oifname %q ip daddr %s tcp dport %d ct state new accept", cellBridge, edge, br, in.IP, in.RoutePort))
			}
		}
		for _, in := range insts {
			for _, a := range in.Allow {
				if len(a.Dst) == 0 || len(a.Ports) == 0 {
					continue
				}
				dst := make([]string, len(a.Dst))
				for i, p := range a.Dst {
					dst[i] = p.String()
				}
				forward = append(forward, fmt.Sprintf("iifname %q ip saddr %s ip daddr { %s } tcp dport { %s } accept", br, in.IP, strings.Join(dst, ", "), strings.Join(a.Ports, ", ")))
			}
		}
		forward = append(forward, fmt.Sprintf("iifname %q drop", br), fmt.Sprintf("oifname %q drop", br))
		nat = append(nat, fmt.Sprintf("ip saddr %s oifname != %q masquerade", s.Subnet.Masked(), br))
	}
	return
}

// nftStacks reads the stack networks and their instances for the ruleset. Every network of nexusd gets its rules, also one without
// instances (a bridge that nobody uses must not forward anything either). The egress entries are resolved like those of a cell
// (parseAllow: IPv4 only, never a private or forbidden destination, never port 25).
func (b *Backend) nftStacks(ctx context.Context, all []instance, parents map[string]instance) ([]nftStack, error) {
	nets, err := b.stackNets(ctx)
	if err != nil {
		return nil, err
	}
	bnets, err := b.buildNets(ctx) // the throw-away networks of fetches and builds (stackjob.go): the same rules
	if err != nil {
		return nil, err
	}
	nets = append(nets, bnets...)
	byNet := map[string]*nftStack{}
	owner := map[string]string{}
	var out []*nftStack
	for _, n := range nets {
		sub := n.subnet()
		if !sub.IsValid() {
			continue
		}
		s := &nftStack{Bridge: n.Name, Subnet: sub}
		byNet[n.Name] = s
		owner[n.Name] = n.Config[keyStack]
		out = append(out, s)
	}
	for _, in := range all {
		id := in.Config[keyStack]
		s := byNet[in.Config[keyStackNet]]
		if id == "" || s == nil || owner[s.Bridge] != id || (!isService(in) && !isBuild(in)) {
			continue
		}
		ip, perr := netip.ParseAddr(in.Config[keyIP])
		if perr != nil || !s.Subnet.Contains(ip) {
			continue
		}
		p, ok := parents[in.Config[keyParent]]
		ni := nftStackInst{IP: ip, Quarantined: !ok || p.Config[keyQuar] != "" || p.Config[keyPurge] != ""}
		ni.RoutePort, _ = strconv.Atoi(in.Config[keyRoutePort])
		for _, e := range in.egress().Allow {
			if a, ok := parseAllow(ctx, e, b.lookup); ok {
				ni.Allow = append(ni.Allow, a)
			}
		}
		s.Insts = append(s.Insts, ni)
	}
	res := make([]nftStack, 0, len(out))
	for _, s := range out {
		res = append(res, *s)
	}
	return res, nil
}

// stackNatChain wraps the nat lines into the chain; empty when there is no stack.
func stackNatChain(nat []string) string {
	if len(nat) == 0 {
		return ""
	}
	var s strings.Builder
	s.WriteString("\tchain stack_nat {\n\t\ttype nat hook postrouting priority srcnat; policy accept;\n")
	for _, l := range nat {
		fmt.Fprintf(&s, "\t\t%s\n", l)
	}
	s.WriteString("\t}\n")
	return s.String()
}
