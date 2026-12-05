package incus

import (
	"context"
	"fmt"
	"log/slog"
	"net/netip"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/backend/caddy"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Network of container services: routes, published ports and the firewall. The address of a service is the static address of
// ITS instance, resolved here after the ownership check; no caller ever names one.

// isService reports whether the instance is a container service of nexusd.
func isService(in instance) bool { return in.Config[keyKind] == kindService }

// imageUpstream resolves <instance address>:<port> for a route to a container service and derives how the edge talks to it.
// The caller's port must be the service's declared edge port: the edge never gets an arbitrary port of the instance.
func (b *Backend) imageUpstream(ctx context.Context, cell instance, m svcMeta, a ops.RouteSetArgs) (string, caddy.Transport, error) {
	inst, err := b.ownedInstance(ctx, cell.Name, a.Service, m.Image.Instance)
	if err != nil {
		return "", caddy.Transport{}, err
	}
	if m.Port == 0 || a.Port != m.Port {
		return "", caddy.Transport{}, ops.Errorf(ops.CodeArgsInvalid, "service '%s' has no routable port %d", a.Service, a.Port)
	}
	ip := inst.Config[keyIP]
	if _, err := netip.ParseAddr(ip); err != nil {
		return "", caddy.Transport{}, ops.Errorf(ops.CodeBackend, "service '%s' has no address", a.Service)
	}
	return fmt.Sprintf("%s:%d", ip, a.Port), caddy.Transport{HTTPS: m.Image.Scheme == "https", Insecure: m.Image.Scheme == "https" && m.Image.Insecure}, nil
}

// checkImageTarget is checkTarget for a container service: the target must be a declared, public container port with the
// declared host port, and never the port the edge routes (it would reach the service twice, around the WAF).
func (b *Backend) checkImageTarget(ctx context.Context, cell instance, m svcMeta, p ops.ServicePort) error {
	if _, err := b.ownedInstance(ctx, cell.Name, p.Service, m.Image.Instance); err != nil {
		return err
	}
	if p.Proto == "tcp" && m.Port != 0 && p.TargetPort == m.Port {
		return ops.Errorf(ops.CodePortsForbidden, "port %d is routed by the edge and may not be published as well", p.TargetPort)
	}
	for _, e := range m.Image.Ports {
		if !e.Public || e.Proto != p.Proto || !e.Covers(p.TargetPort) {
			continue
		}
		pub := e.PublicPort
		if e.ContainerPort == 0 {
			pub = e.PublicPortFrom + (p.TargetPort - e.ContainerPortFrom)
		}
		if pub != p.PublicPort {
			return ops.Errorf(ops.CodePortsForbidden, "container port %d is declared for host port %d", p.TargetPort, pub)
		}
		return nil
	}
	return ops.Errorf(ops.CodePortsForbidden, "container port %d/%s is not a declared public port of the service", p.TargetPort, p.Proto)
}

// imageTargets maps "cell/service" of every stored service port that belongs to a container service to the NAME of its instance
// ("" when the ownership check fails: such a port is left out, never redirected to the cell).
func (b *Backend) imageTargets(ctx context.Context, sps []ops.ServicePort) (map[string]string, error) {
	out := map[string]string{}
	if len(sps) == 0 {
		return out, nil
	}
	all, err := b.instances(ctx)
	if err != nil {
		return nil, err
	}
	byName := map[string]instance{}
	for _, in := range all {
		byName[in.Name] = in
	}
	for _, sp := range sps {
		m, ok := b.meta(byName[sp.Cell], sp.Service)
		if !ok || m.Image == nil {
			continue
		}
		key := sp.Cell + "/" + sp.Service
		out[key] = ""
		if in, ok := byName[m.Image.Instance]; ok && opaqueInst.MatchString(in.Name) && isService(in) && in.Config[keyParent] == sp.Cell && in.Config[keyService] == sp.Service {
			out[key] = in.Name
		}
	}
	return out, nil
}

// dropServicePorts closes the published ports of one service (before its address can be reused).
func (b *Backend) dropServicePorts(ctx context.Context, cell, service string) error {
	b.portsMu.Lock()
	defer b.portsMu.Unlock()
	st, err := b.readPortsState()
	if err != nil {
		return ops.Errorf(ops.CodeBackend, "cannot read the stored port list")
	}
	keep := make([]ops.ServicePort, 0, len(st.Services))
	var gone []ops.ServicePort
	for _, sp := range st.Services {
		if sp.Cell == cell && sp.Service == service {
			gone = append(gone, sp)
		} else {
			keep = append(keep, sp)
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

// pruneServicePorts, after a deploy: the published ports that the new declaration no longer allows are closed, and the table is
// loaded again so the remaining ones follow the address of the new instance. Best effort (the deploy is done), logged.
func (b *Backend) pruneServicePorts(ctx context.Context, cell, service string, im *imageMeta) {
	b.portsMu.Lock()
	st, err := b.readPortsState()
	if err != nil {
		b.portsMu.Unlock()
		slog.Warn("service ports could not be read after a deploy", "err", err)
		return
	}
	probe := svcMeta{Image: im}
	keep := make([]ops.ServicePort, 0, len(st.Services))
	var gone []ops.ServicePort
	for _, sp := range st.Services {
		if sp.Cell == cell && sp.Service == service && b.checkImageTargetMeta(probe, sp) != nil {
			gone = append(gone, sp)
		} else {
			keep = append(keep, sp)
		}
	}
	st.Services = keep
	if len(st.Services) == 0 && len(gone) == 0 && !hasCellForward(st.Forwards) {
		b.portsMu.Unlock()
		return
	}
	err = b.commitPorts(ctx, &st)
	b.portsMu.Unlock()
	if err != nil {
		slog.Warn("service ports could not be reloaded after a deploy", "err", err)
		return
	}
	for _, sp := range gone {
		b.closeFlows(ctx, sp.Proto, sp.PublicPort)
	}
}

// checkImageTargetMeta is the declaration part of checkImageTarget (no instance lookup).
func (b *Backend) checkImageTargetMeta(m svcMeta, p ops.ServicePort) error {
	for _, e := range m.Image.Ports {
		if e.Public && e.Proto == p.Proto && e.Covers(p.TargetPort) {
			pub := e.PublicPort
			if e.ContainerPort == 0 {
				pub = e.PublicPortFrom + (p.TargetPort - e.ContainerPortFrom)
			}
			if pub == p.PublicPort {
				return nil
			}
		}
	}
	return ops.Errorf(ops.CodePortsForbidden, "not declared")
}

// dropServiceRoutes removes the edge routes that point at one service (before its address can be reused). An edge that is not
// running has none. An error stops the caller: the service stays until the routes are gone.
func (b *Backend) dropServiceRoutes(ctx context.Context, cell, service string) error {
	if in, err := b.instance(ctx, edgeName); err != nil || in.Status != "Running" {
		return nil
	}
	list, err := b.RouteList(ctx, ops.NoArgs{})
	if err != nil {
		return err
	}
	for _, r := range list.Routes {
		if r.Cell == cell && r.Service == service {
			if _, err := b.RouteDelete(ctx, ops.RouteDeleteArgs{Host: r.Host}); err != nil {
				return err
			}
		}
	}
	return nil
}
