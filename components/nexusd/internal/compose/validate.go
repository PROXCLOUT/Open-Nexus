package compose

import (
	"fmt"
	"sort"
)

// crossCheck applies the rules that span services: names in DNS, networks, volumes (one service per volume), depends_on
// (known services, health for service_healthy, no cycles) and computes the start order.
func (p *parser) crossCheck() {
	st := p.stack
	names := map[string]string{} // DNS name -> service
	for _, sv := range st.Services {
		names[sv.Name] = sv.Name
	}
	for _, sv := range st.Services {
		for _, a := range sv.Aliases {
			if _, dup := names[a]; dup {
				p.fail("services."+sv.Name+".networks", "alias %s is already a service name or alias", a)
			}
			names[a] = sv.Name
		}
		if n, ok := p.svcNet[sv.Name]; ok && n != "default" && n != st.Network {
			p.fail("services."+sv.Name+".networks", "network %s is not declared at the top level", n)
		}
	}
	users := map[string]string{}
	for _, sv := range st.Services {
		for i, m := range sv.Mounts {
			vol := p.volume(m.Volume)
			if vol == nil {
				p.fail("services."+sv.Name+".volumes", "volume %s is not declared at the top level", m.Volume)
			}
			if first, taken := users[m.Volume]; taken && first != sv.Name {
				p.violate(RuleVolumeShared, sv.Name, fmt.Sprintf("services.%s.volumes[%d]", sv.Name, i))
				continue
			}
			users[m.Volume] = sv.Name
			vol.UsedBy = sv.Name
		}
	}
	for _, sv := range st.Services {
		for _, d := range sv.DependsOn {
			dep := st.Service(d.Service)
			if dep == nil {
				p.fail("services."+sv.Name+".depends_on", "unknown service %s", d.Service)
			}
			if d.Condition == "service_healthy" && dep.Health == nil && (dep.Healthcheck == nil || dep.Healthcheck.Disable) {
				p.fail("services."+sv.Name+".depends_on", "service_healthy needs a healthcheck on %s", d.Service)
			}
		}
	}
	st.StartOrder = p.startOrder()
}

// startOrder is a topological order of depends_on (Kahn, ties by name). Services on or behind a cycle are reported once each
// as compose.dependency_cycle and appended at the end (the result is not deployable anyway).
func (p *parser) startOrder() []string {
	st := p.stack
	indeg := map[string]int{}
	next := map[string][]string{}
	for _, sv := range st.Services {
		indeg[sv.Name] += len(sv.DependsOn)
		for _, d := range sv.DependsOn {
			next[d.Service] = append(next[d.Service], sv.Name)
		}
	}
	ready := []string{}
	for n, d := range indeg {
		if d == 0 {
			ready = append(ready, n)
		}
	}
	order := []string{}
	for len(ready) > 0 {
		sort.Strings(ready)
		n := ready[0]
		ready = ready[1:]
		order = append(order, n)
		for _, m := range next[n] {
			if indeg[m]--; indeg[m] == 0 {
				ready = append(ready, m)
			}
		}
	}
	if len(order) < len(st.Services) {
		var rest []string
		for n, d := range indeg {
			if d > 0 {
				rest = append(rest, n)
			}
		}
		sort.Strings(rest)
		for _, n := range rest {
			p.violate(RuleDependencyCycle, n, "services."+n+".depends_on")
		}
		order = append(order, rest...)
	}
	return order
}
