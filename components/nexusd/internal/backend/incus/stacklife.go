package incus

import (
	"context"
	"fmt"
	"log/slog"
	"net/url"
	"sort"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/backend/caddy"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/compose"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Status, logs, start, stop, restart and delete of a stack and of its compose services (ADR-0030 7). The addressing is the one of
// the contract: `service` is the stack (a service of the parent cell), `composeService` optionally one of its compose services.

func pathEscape(s string) string { return url.PathEscape(s) }

// stackHandle is the stack record of a service plus its parent; instances are looked up (and their owner keys checked) one by one.
type stackHandle struct {
	cell, service string
	parent        instance
	m             svcMeta
}

func (h *stackHandle) meta() *stackMeta { return h.m.Stack }

// stackHandleOf resolves the record of a stack service.
func (b *Backend) stackHandleOf(parent instance, service string, m svcMeta) *stackHandle {
	return &stackHandle{cell: parent.Name, service: service, parent: parent, m: m}
}

// stackInstance returns the instance of one compose service after the ownership check in both directions: the record names it, it
// names the parent cell, the service, the stack and the compose service back.
func (b *Backend) stackInstance(ctx context.Context, h *stackHandle, name string) (instance, *stackSvc, error) {
	s := h.meta().Services[name]
	if s == nil {
		return instance{}, nil, ops.Errorf(ops.CodeServiceNotFound, "compose service '%s' not found in stack '%s'", name, h.service)
	}
	in, err := b.ownedInstance(ctx, h.cell, h.service, s.Instance)
	if err != nil {
		return in, s, err
	}
	if in.Config[keyStack] != h.meta().ID || in.Config[keyCompose] != name {
		return instance{}, s, ops.Errorf(ops.CodeServiceNotFound, "compose service '%s' not found in stack '%s'", name, h.service)
	}
	return in, s, nil
}

// stackTargets: the compose services an operation applies to, in start order (or the one named).
func (h *stackHandle) targets(compose string) ([]string, error) {
	if compose != "" {
		if h.meta().Services[compose] == nil {
			return nil, ops.Errorf(ops.CodeServiceNotFound, "compose service '%s' not found in stack '%s'", compose, h.service)
		}
		return []string{compose}, nil
	}
	return append([]string{}, h.meta().Order...), nil
}

// stackServiceHealthy: the instance runs and, if the service has a check, the check passes (external tcp/http check of the operator
// or the file's exec check; an exec check runs with the fixed argument vector of the file, as the user of the service).
func (b *Backend) stackServiceHealthy(ctx context.Context, cell, service string, s *stackSvc) bool {
	in, err := b.ownedInstance(ctx, cell, service, s.Instance)
	if err != nil || in.Status != "Running" {
		return false
	}
	switch {
	case s.Health != nil && s.Health.TCP != 0:
		return b.tcpProbe(ctx, s.IP, s.Health.TCP)
	case s.Health != nil:
		return b.probeOnce(ctx, s.IP, s.Health.Port, ops.HealthCheck{Path: s.Health.HTTP, TimeoutSeconds: 3})
	case s.HC != nil:
		o := execOpts{}
		if s.User != nil {
			o.User = s.User.UID
			if s.User.GID != nil {
				o.Group = *s.User.GID
			} else {
				o.Group = s.User.UID
			}
		}
		r, err := b.exec(ctx, in.Name, s.HC.Test, o)
		return err == nil && r.Code == 0
	}
	return true
}

// verifyStack waits for the first all-healthy answer and then watches the stack for observe seconds.
func (b *Backend) verifyStack(ctx context.Context, cell, service string, m *stackMeta, observe int) (bool, int) {
	all := func() bool {
		for _, n := range m.Order {
			if !b.stackServiceHealthy(ctx, cell, service, m.Services[n]) {
				return false
			}
		}
		return true
	}
	if !waitFor(ctx, b.wait, b.poll, all) {
		return false, 0
	}
	for i := 0; i < observe; i++ {
		b.sleep(time.Second)
		if !all() {
			return false, i
		}
	}
	return true, observe
}

// stackSvcState is the state of one compose service.
func (b *Backend) stackSvcState(ctx context.Context, h *stackHandle, name string) ops.StackServiceState {
	st := ops.StackServiceState{Name: name, State: "absent", Health: "unknown"}
	in, s, err := b.stackInstance(ctx, h, name)
	if s != nil {
		st.Instance = s.Instance
	}
	if err != nil {
		return st
	}
	st.State = "stopped"
	if n := len(recentStarts(in.Config[keyStarts], time.Now())); n > 1 {
		st.Restarts = n - 1
	}
	switch in.Status {
	case "Running":
		st.State = "running"
		if s.Health != nil || s.HC != nil {
			st.Health = "unhealthy"
			if b.stackServiceHealthy(ctx, h.cell, h.service, s) {
				st.Health = "healthy"
			}
		}
	case "Stopped":
		if in.Config[keyWant] == "true" { // it should run but ended on its own
			st.State, st.Health = "failed", "unhealthy"
		}
	}
	return st
}

// stackStatus answers workload.status: one compose service, or the whole stack (aggregate plus every service).
func (b *Backend) stackStatus(ctx context.Context, h *stackHandle, compose string) (ops.WorkloadStatus, error) {
	names, err := h.targets(compose)
	if err != nil {
		return ops.WorkloadStatus{}, err
	}
	st := ops.WorkloadStatus{Service: h.service, Label: h.m.Label, Kind: h.m.Kind, State: "stopped", Health: "unknown", Revision: h.m.Revision, StartedAt: h.m.StartedAt}
	running, failed, checked, unhealthy, restarts := 0, 0, 0, 0, 0
	var list []ops.StackServiceState
	for _, n := range names {
		s := b.stackSvcState(ctx, h, n)
		list = append(list, s)
		restarts += s.Restarts
		switch s.State {
		case "running":
			running++
		case "failed", "absent":
			failed++
		}
		if s.Health == "unhealthy" {
			unhealthy++
		}
		if s.Health != "unknown" {
			checked++
		}
	}
	switch {
	case failed > 0:
		st.State = "failed"
	case running == len(names) && len(names) > 0:
		st.State = "running"
	case running > 0:
		st.State = "starting"
	}
	switch {
	case unhealthy > 0:
		st.Health = "unhealthy"
	case checked > 0:
		st.Health = "healthy"
	}
	st.Restarts = restarts
	if compose == "" {
		st.Services = list
	}
	return st, nil
}

// stackLifecycle is workload.start and workload.stop. The whole stack starts in depends_on order (waiting for service_healthy of
// a dependency) and stops in the reverse order.
func (b *Backend) stackLifecycle(ctx context.Context, h *stackHandle, composeService, verb string) (ops.WorkloadStatus, error) {
	if err := notLocked(h.parent); err != nil {
		return ops.WorkloadStatus{}, err
	}
	names, err := h.targets(composeService)
	if err != nil {
		return ops.WorkloadStatus{}, err
	}
	switch verb {
	case "start":
		if _, err := b.runningCell(ctx, h.cell); err != nil {
			return ops.WorkloadStatus{}, err
		}
		if err := b.startStack(ctx, h, names, composeService == ""); err != nil {
			return ops.WorkloadStatus{}, err
		}
	case "stop":
		for i := len(names) - 1; i >= 0; i-- {
			in, _, err := b.stackInstance(ctx, h, names[i])
			if err != nil {
				return ops.WorkloadStatus{}, err
			}
			if err := b.stopInstance(ctx, in); err != nil {
				return ops.WorkloadStatus{}, err
			}
		}
	}
	return b.stackStatus(ctx, h, composeService)
}

// startStack starts the named services in the given order; with waitDeps a service_healthy dependency must be healthy first.
func (b *Backend) startStack(ctx context.Context, h *stackHandle, names []string, waitDeps bool) error {
	for _, n := range names {
		in, s, err := b.stackInstance(ctx, h, n)
		if err != nil {
			return err
		}
		if waitDeps {
			for _, d := range s.DependsOn {
				dep := h.meta().Services[d.Service]
				if d.Condition == "service_healthy" && dep != nil && !waitFor(ctx, b.wait, b.poll, func() bool { return b.stackServiceHealthy(ctx, h.cell, h.service, dep) }) {
					return ops.Errorf(ops.CodeBackend, "service '%s' did not become healthy: '%s' is not started", d.Service, n)
				}
			}
		}
		switch in.Status {
		case "Running":
		case "Frozen":
			return ops.Errorf(ops.CodeBackend, "compose service '%s' is frozen", n)
		default:
			if err := b.startInstance(ctx, in); err != nil {
				return err
			}
		}
	}
	return nil
}

// stackRestart is workload.restart: the processes are restarted (stop in reverse order, start in order). With env (nested per
// compose service) the complete environment of the named services is replaced first, built from the templates of the file and the
// new variables (no new revision, no new build).
func (b *Backend) stackRestart(ctx context.Context, h *stackHandle, a ops.RestartArgs) (ops.WorkloadStatus, error) {
	if err := notLocked(h.parent); err != nil {
		return ops.WorkloadStatus{}, err
	}
	if _, err := b.runningCell(ctx, h.cell); err != nil {
		return ops.WorkloadStatus{}, err
	}
	if a.DocumentRoot != nil {
		return ops.WorkloadStatus{}, ops.Errorf(ops.CodeOpInvalid, "documentRoot is only allowed for websites")
	}
	names, err := h.targets(a.ComposeService)
	if err != nil {
		return ops.WorkloadStatus{}, err
	}
	newEnv := map[string]map[string]string{}
	if a.Env != nil {
		if a.Env.Flat != nil {
			return ops.WorkloadStatus{}, ops.Errorf(ops.CodeArgsInvalid, "a stack needs env per compose service")
		}
		for svc, vars := range a.Env.Nested {
			s := h.meta().Services[svc]
			if s == nil {
				return ops.WorkloadStatus{}, ops.Errorf(ops.CodeArgsInvalid, "env names the compose service %q, which is not in the stack", svc)
			}
			if a.ComposeService != "" && svc != a.ComposeService {
				return ops.WorkloadStatus{}, ops.Errorf(ops.CodeArgsInvalid, "env names a compose service other than composeService")
			}
			env, miss, err := stackEnv(&compose.Service{Name: svc, Environment: s.EnvTemplate}, vars)
			if err != nil {
				return ops.WorkloadStatus{}, err
			}
			if len(miss) > 0 {
				for i := range miss {
					miss[i] = svc + "." + miss[i]
				}
				return ops.WorkloadStatus{}, missingVariables(miss)
			}
			want := map[string]string{}
			for k, v := range env {
				want["environment."+k] = v
			}
			if err := b.checkServiceInstance(want, nil); err != nil {
				return ops.WorkloadStatus{}, err
			}
			newEnv[svc] = want
		}
	}
	for svc, want := range newEnv {
		in, _, err := b.stackInstance(ctx, h, svc)
		if err != nil {
			return ops.WorkloadStatus{}, err
		}
		if err := b.updateInstance(ctx, in.Name, func(cfg map[string]string, _ map[string]any) {
			for k := range cfg {
				if strings.HasPrefix(k, "environment.") {
					delete(cfg, k)
				}
			}
			for k, v := range want {
				cfg[k] = v
			}
		}); err != nil {
			return ops.WorkloadStatus{}, err
		}
	}
	for i := len(names) - 1; i >= 0; i-- {
		in, _, err := b.stackInstance(ctx, h, names[i])
		if err != nil {
			return ops.WorkloadStatus{}, err
		}
		if in.Status != "Stopped" {
			if err := b.stopInstance(ctx, in); err != nil {
				return ops.WorkloadStatus{}, err
			}
		}
	}
	if err := b.startStack(ctx, h, names, a.ComposeService == ""); err != nil {
		return ops.WorkloadStatus{}, err
	}
	return b.stackStatus(ctx, h, a.ComposeService)
}

// stackLogs: the console log of one compose service (a stack has one log per service, so composeService is required).
func (b *Backend) stackLogs(ctx context.Context, h *stackHandle, composeService string, lines int) (ops.LogsResult, error) {
	if composeService == "" {
		return ops.LogsResult{}, ops.Errorf(ops.CodeArgsInvalid, "composeService is required for the logs of a stack")
	}
	in, _, err := b.stackInstance(ctx, h, composeService)
	if err != nil {
		return ops.LogsResult{}, err
	}
	data, err := b.getTail(ctx, "/1.0/instances/"+pathEscape(in.Name)+"/console", 8<<20)
	if err != nil {
		return ops.LogsResult{}, err
	}
	res := ops.SanitizeLog(data.body, lines, time.Now())
	res.Truncated = res.Truncated || data.cut
	return res, nil
}

// stackRecordDNS renders the dnsmasq lines of a stack from its record.
func (b *Backend) stackRecordDNS(m *stackMeta) (string, error) {
	st := &compose.Stack{}
	ips := map[string]string{}
	for n, s := range m.Services {
		st.Services = append(st.Services, &compose.Service{Name: n, Aliases: s.Aliases})
		ips[n] = s.IP
	}
	recs, err := stackDNSRecords(st, ips)
	if err != nil {
		return "", err
	}
	return renderDnsmasq(recs, egressDomains(m.Egress), b.StackDNS)
}

// stackDelete is workload.delete. Without composeService the whole stack goes: routes and ports first (before an address can be
// reused), instances in reverse start order, the record, the network. Volumes STAY (detached, adopted by a later deploy) unless
// purgeData: then every volume gets its snapshot and is kept for the protected grace (ADR-0017). With composeService one instance
// goes and the stack lives on without it.
func (b *Backend) stackDelete(ctx context.Context, h *stackHandle, composeService string, purge bool) error {
	if err := notLocked(h.parent); err != nil {
		return err
	}
	m := h.meta()
	if composeService != "" && len(m.Services) > 1 {
		return b.stackDeleteOne(ctx, h, composeService)
	}
	if composeService != "" && m.Services[composeService] == nil {
		return ops.Errorf(ops.CodeServiceNotFound, "compose service '%s' not found in stack '%s'", composeService, h.service)
	}
	if err := b.dropServiceRoutes(ctx, h.cell, h.service); err != nil {
		return err
	}
	if err := b.dropServicePorts(ctx, h.cell, h.service); err != nil {
		return err
	}
	if purge {
		vols, err := b.serviceVolumes(ctx, h.cell, h.service)
		if err != nil {
			return err
		}
		snap := "purge-" + opaqueID("p")[2:10]
		for _, v := range vols {
			if _, err := b.ownVolume(ctx, v.Name, h.cell, h.service); err != nil {
				return err
			}
			if err := b.snapshotVolume(ctx, v.Name, snap); err != nil {
				return err
			}
			if err := b.tombstone(ctx, v.Name); err != nil {
				return err
			}
		}
	}
	for i := len(m.Order) - 1; i >= 0; i-- {
		s := m.Services[m.Order[i]]
		if s == nil {
			continue
		}
		if in, err := b.ownedInstance(ctx, h.cell, h.service, s.Instance); err == nil && in.Config[keyStack] == m.ID {
			if err := b.removeStackInstance(ctx, in.Name); err != nil {
				return err
			}
		}
	}
	if err := b.patchConfig(ctx, h.cell, map[string]string{svcKey(h.service): ""}); err != nil {
		return err
	}
	if err := b.applyNft(ctx); err != nil { // the instances leave the table before the network does
		return err
	}
	if b.StackRegistry != nil { // the built images of the stack go with it
		if err := b.StackRegistry.DeleteStack(m.ID); err != nil {
			slog.Warn("the built images of a deleted stack could not be removed", "stack", m.ID, "err", err)
		}
	}
	return b.deleteStackNet(ctx, m.Net, m.ID)
}

// stackDeleteOne removes one compose service of a stack with several.
func (b *Backend) stackDeleteOne(ctx context.Context, h *stackHandle, name string) error {
	m := h.meta()
	in, s, err := b.stackInstance(ctx, h, name)
	if err != nil {
		return err
	}
	if s.RoutePort > 0 {
		if err := b.dropServiceRoutes(ctx, h.cell, h.service); err != nil {
			return err
		}
	}
	if err := b.removeStackInstance(ctx, in.Name); err != nil {
		return err
	}
	delete(m.Services, name)
	var order []string
	for _, n := range m.Order {
		if n != name {
			order = append(order, n)
		}
	}
	m.Order = order
	h.m.Stack = m
	if err := b.saveMeta(ctx, h.cell, h.service, h.m); err != nil {
		return err
	}
	if dns, err := b.stackRecordDNS(m); err == nil {
		_ = b.setStackDNS(ctx, m.Net, dns)
	}
	return b.applyNft(ctx)
}

// recordNames: does the service record of the parent name this instance (container service or compose service of a stack)?
func recordNames(m svcMeta, in instance) bool {
	if m.Image != nil {
		return m.Image.Instance == in.Name
	}
	if m.Stack != nil {
		s := m.Stack.Services[in.Config[keyCompose]]
		return s != nil && s.Instance == in.Name && in.Config[keyStack] == m.Stack.ID
	}
	return false
}

// reconcileStackRoutes points the routes of a stack at the address of the instance of its routed service (or drops them when
// that instance cannot be verified).
func (b *Backend) reconcileStackRoutes(ctx context.Context, cell instance, svc string, m svcMeta) error {
	h := b.stackHandleOf(cell, svc, m)
	for _, n := range m.Stack.Order {
		s := m.Stack.Services[n]
		if s == nil || s.RoutePort == 0 {
			continue
		}
		in, _, err := b.stackInstance(ctx, h, n)
		if err != nil {
			if oe, ok := err.(*ops.Error); ok && oe.Code == ops.CodeServiceNotFound {
				return b.dropServiceRoutes(ctx, cell.Name, svc)
			}
			return err
		}
		return b.repointServiceRoutes(ctx, cell.Name, svc, in.Config[keyIP], s.RoutePort, &imageMeta{Scheme: "http"})
	}
	return nil
}

// stackUpstream resolves <instance address>:<route port> for a route to a stack: the port must be the routePort of one of its
// compose services, the address is the one of ITS instance (ownership checked), the transport is plain HTTP.
func (b *Backend) stackUpstream(ctx context.Context, parent instance, m svcMeta, a ops.RouteSetArgs) (string, caddy.Transport, error) {
	h := b.stackHandleOf(parent, a.Service, m)
	names := make([]string, 0, len(m.Stack.Services))
	for n := range m.Stack.Services {
		names = append(names, n)
	}
	sort.Strings(names)
	for _, n := range names {
		s := m.Stack.Services[n]
		if s.RoutePort == 0 || s.RoutePort != a.Port {
			continue
		}
		in, _, err := b.stackInstance(ctx, h, n)
		if err != nil {
			return "", caddy.Transport{}, err
		}
		return fmt.Sprintf("%s:%d", in.Config[keyIP], a.Port), caddy.Transport{}, nil
	}
	return "", caddy.Transport{}, ops.Errorf(ops.CodeArgsInvalid, "stack '%s' has no routable port %d", a.Service, a.Port)
}
