package incus

import (
	"context"
	"encoding/json"
	"fmt"
	"log/slog"
	"net"
	"net/http"
	"net/url"
	"strconv"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Lifecycle of a container service: one Incus OCI instance per service, owned by its parent cell. The parent holds the
// service record (user.opennexus.svc.<service>, field image) and names the instance; the instance names the parent back
// (user.opennexus.parent/.service/.kind). BOTH directions are checked before every operation (ownedInstance); names are never
// parsed. The state of the cell (quarantine, pending deletion) is the only state: a service has none of its own.

// imageMeta is the part of the service record that belongs to runtime image.
type imageMeta struct {
	Instance string            `json:"instance"`
	Name     string            `json:"name"` // registry/repo, display only
	Digest   string            `json:"digest"`
	Ports    []ops.ImagePort   `json:"ports,omitempty"`
	Volumes  []ops.ImageVolume `json:"volumes,omitempty"`
	Scheme   string            `json:"scheme,omitempty"` // how the edge talks to the service: http | https
	Insecure bool              `json:"insecure,omitempty"`
	Health   *ops.HealthCheck  `json:"health,omitempty"`
	Limits   ops.Limits        `json:"limits"`
	NonRoot  bool              `json:"nonRoot,omitempty"` // runAsNonRoot was asked for: the instance must carry oci.uid > 0 (checked at every start)
}

type svcHandle struct {
	cell, service string
	parent, inst  instance
	m             svcMeta
}

// instanceAs reads an instance by name; a missing one is reported with the given code (service.not_found for a service).
func (b *Backend) instanceAs(ctx context.Context, name, code, msg string) (instance, error) {
	var in instance
	err := b.do(ctx, http.MethodGet, "/1.0/instances/"+url.PathEscape(name)+"?recursion=1", nil, &in)
	return in, mapNotFound(err, code, msg)
}

// ownedInstance returns the instance of a service after checking that it names exactly this cell and service as its owner.
func (b *Backend) ownedInstance(ctx context.Context, cell, service, name string) (instance, error) {
	notFound := ops.Errorf(ops.CodeServiceNotFound, "service '%s' not found in cell '%s'", service, cell)
	if !opaqueInst.MatchString(name) {
		return instance{}, notFound
	}
	in, err := b.instanceAs(ctx, name, ops.CodeServiceNotFound, notFound.Message)
	if err != nil {
		return in, err
	}
	if in.Config[keyKind] != kindService || in.Config[keyParent] != cell || in.Config[keyService] != service {
		slog.Warn("service record points at an instance that is not owned by it", "cell", cell, "service", service)
		return instance{}, notFound
	}
	return in, nil
}

// imageHandle resolves the instance of a container service after the ownership check (both directions, see ownedInstance).
func (b *Backend) imageHandle(ctx context.Context, parent instance, service string, m svcMeta) (*svcHandle, error) {
	inst, err := b.ownedInstance(ctx, parent.Name, service, m.Image.Instance)
	if err != nil {
		return nil, err
	}
	return &svcHandle{cell: parent.Name, service: service, parent: parent, inst: inst, m: m}, nil
}

// notLocked: the parent must not be quarantined or pending deletion (the only state a service has).
func notLocked(parent instance) error {
	if parent.Config[keyPurge] != "" {
		return ops.Errorf(ops.CodeCellPendingDeletion, "cell '%s' is pending deletion", parent.Name)
	}
	if parent.Config[keyQuar] != "" {
		return ops.Errorf(ops.CodeCellQuarantined, "cell '%s' is quarantined", parent.Name)
	}
	return nil
}

// updateInstance reads the instance, lets mutate change config and devices and writes the whole thing back.
func (b *Backend) updateInstance(ctx context.Context, name string, mutate func(cfg map[string]string, dev map[string]any)) error {
	var cur map[string]any
	p := "/1.0/instances/" + url.PathEscape(name)
	if err := b.do(ctx, http.MethodGet, p, nil, &cur); err != nil {
		return err
	}
	cfg := map[string]string{}
	if c, ok := cur["config"].(map[string]any); ok {
		for k, v := range c {
			cfg[k] = fmt.Sprint(v)
		}
	}
	dev, _ := cur["devices"].(map[string]any)
	if dev == nil {
		dev = map[string]any{}
	}
	mutate(cfg, dev)
	body := map[string]any{"config": cfg, "devices": dev}
	for _, k := range []string{"architecture", "ephemeral", "profiles", "stateful", "description"} {
		if v, ok := cur[k]; ok {
			body[k] = v
		}
	}
	return b.do(ctx, http.MethodPut, p, body, nil)
}

// patchService changes keys of a service instance; the keys must be on the allowlist (the same check as at creation).
func (b *Backend) patchService(ctx context.Context, name string, cfg map[string]string) error {
	if err := b.checkServiceInstance(cfg, nil); err != nil {
		return err
	}
	return b.patchConfig(ctx, name, cfg)
}

// checkDrift is run before every start: the hardening keys must still have their fixed values, no forbidden key family may
// have appeared and every device must be one nexusd would set. A service somebody edited by hand does not start.
func (b *Backend) checkDrift(in instance) error {
	rules, detail := map[string]bool{}, ""
	flag := func(what string) { rules[ops.RuleConfigForbidden], detail = true, what }
	// BC-34: what counts is the EXPANDED config (own keys over those of the attached profiles) and the profile list itself. nexusd
	// creates the instance with an explicit empty profile list; a profile somebody attached by hand (raw.apparmor, raw.idmap,
	// security.syscalls.intercept.*, limits.kernel.*, security.idmap.base, ...) is drift. Incus always sends expanded_config: a
	// missing one is not trusted.
	if in.ExpandedConfig == nil {
		flag("expanded_config")
	}
	for _, p := range in.Profiles {
		if !serviceProfiles[p] {
			flag("profile " + p)
		}
	}
	cfg := in.ExpandedConfig
	for k, fix := range serviceConfigFixed { // every hardening key must be there with its fixed value (a removed key is a change as well)
		if v, ok := cfg[k]; !ok || !fixedValueMatches(k, v, fix()) {
			flag(k)
		}
	}
	for k := range cfg {
		if _, fixed := serviceConfigFixed[k]; fixed {
			continue
		}
		for _, p := range []string{"raw.", "linux.", "nvidia.", "security.syscalls."} {
			if strings.HasPrefix(k, p) {
				flag(k)
			}
		}
	}
	if cfg[keyNonRoot] == "true" {
		if uid, ok := instanceUID(in); !ok || uid == 0 {
			flag("oci.uid")
		}
	}
	if len(rules) > 0 {
		return serviceViolation(rules, detail)
	}
	return b.checkServiceInstance(allowlistedConfig(cfg), in.ExpandedDevices)
}

// serviceProfiles are the profiles a service instance may carry: none. nexusd sets everything on the instance itself.
var serviceProfiles = map[string]bool{}

// fixedValueMatches compares a fixed key with the value nexusd would set. Byte-exact, with ONE exception (BC-37): raw.seccomp may
// come back from Incus with or without exactly one trailing newline (the probe set it through `incus init -c`, nexusd through the
// API); one "\n" is cut from both sides, any other difference (two newlines, other whitespace) still fails.
func fixedValueMatches(key, got, want string) bool {
	if key == "raw.seccomp" {
		return strings.TrimSuffix(got, "\n") == strings.TrimSuffix(want, "\n")
	}
	return got == want
}

// allowlistedConfig is the config of an instance without the keys Incus manages itself (volatile.*, image.*, oci.*) and without
// environment variables that came from the image (names that are not ours): every other key must be on the allowlist (BC-13).
func allowlistedConfig(cfg map[string]string) map[string]string {
	out := map[string]string{}
	for k, v := range cfg {
		if strings.HasPrefix(k, "volatile.") || strings.HasPrefix(k, "image.") || strings.HasPrefix(k, "oci.") {
			continue
		}
		if strings.HasPrefix(k, "environment.") && !envConfigKey.MatchString(k) {
			continue
		}
		out[k] = v
	}
	return out
}

// recentStarts parses the list of start times (Unix seconds) and keeps those inside the window.
func recentStarts(raw string, now time.Time) []int64 {
	var all []int64
	_ = json.Unmarshal([]byte(raw), &all)
	var keep []int64
	for _, t := range all {
		if now.Unix()-t < startWindow {
			keep = append(keep, t)
		}
	}
	return keep
}

// preStartChecks are the three checks every way to a running service instance goes through (start, restart, start with the
// cell, boot pass, release of a quarantine): drift, approval (BC-04), capabilities of the kernel (BC-12).
func (b *Backend) preStartChecks(in instance) error {
	if err := b.requireModulesBlocked(); err != nil { // BC-39: the module block is red, no image service starts
		return err
	}
	if err := b.checkDrift(in); err != nil {
		return err
	}
	if err := b.checkApproved(in); err != nil { // BC-04: only an image on the node's own list starts, whatever the control plane's record says
		return err
	}
	return nil
}

// startInstance starts a service instance: drift check, restart-loop cap, firewall rules first, then the start.
func (b *Backend) startInstance(ctx context.Context, in instance) error {
	if err := b.preStartChecks(in); err != nil {
		return err
	}
	if id := in.Config[keyStack]; id != "" { // the network the NIC names must be the one nexusd made for THIS stack
		n, err := b.stackNetOf(ctx, id)
		if err != nil {
			return err
		}
		if n == nil || n.Name != in.Config[keyStackNet] {
			return serviceViolation(map[string]bool{ops.RuleConfigForbidden: true}, "the network of stack instance "+in.Name+" is not the network of its stack")
		}
	}
	now := time.Now()
	starts := recentStarts(in.Config[keyStarts], now)
	if len(starts) >= maxStarts {
		return ops.Errorf(ops.CodeWorkloadBusy, "service was started %d times in %d minutes: restart limit reached", len(starts), startWindow/60)
	}
	if err := b.applyNft(ctx); err != nil { // the rules exist before the instance can send a single packet
		return err
	}
	if err := b.stateAction(ctx, in.Name, "start"); err != nil {
		return err
	}
	starts = append(starts, now.Unix())
	data, _ := json.Marshal(starts)
	return b.patchService(ctx, in.Name, map[string]string{keyWant: "true", keyStarts: string(data), keyPrev: ""})
}

// stopInstance stops (or thaws and stops) a service instance; boot.autostart goes to false first (B-07).
func (b *Backend) stopInstance(ctx context.Context, in instance) error {
	if err := b.patchService(ctx, in.Name, map[string]string{keyWant: "false"}); err != nil {
		return err
	}
	if in.Status == "Stopped" {
		return nil
	}
	return b.do(ctx, http.MethodPut, "/1.0/instances/"+url.PathEscape(in.Name)+"/state",
		map[string]any{"action": "stop", "timeout": 60, "force": true}, nil)
}

// numericNonRoot reads the user of an image (uid[:gid]) and accepts it as "not root" ONLY if the uid is a number above 0.
// A name ("app") is not enough: /etc/passwd of the image may map it to uid 0 (BC-08).
func numericNonRoot(user string) bool {
	u, _, _ := strings.Cut(user, ":")
	n, err := strconv.Atoi(u)
	return err == nil && n > 0
}

// instanceUID reads oci.uid of an instance: a number, or ok=false (never a silent 0).
func instanceUID(in instance) (int, bool) {
	n, err := strconv.Atoi(in.Config["oci.uid"])
	return n, err == nil && n >= 0
}

// tcpProbe is one TCP connect to the service.
func (b *Backend) tcpProbe(ctx context.Context, ip string, port int) bool {
	if b.dialProbe != nil {
		return b.dialProbe(ctx, net.JoinHostPort(ip, strconv.Itoa(port))) == nil
	}
	d := net.Dialer{Timeout: 3 * time.Second}
	c, err := d.DialContext(ctx, "tcp", net.JoinHostPort(ip, strconv.Itoa(port)))
	if err != nil {
		return false
	}
	c.Close()
	return true
}

// serviceProbe runs the health check of the service once; without a check "healthy" is "the instance runs".
func (b *Backend) serviceProbe(ctx context.Context, name, ip string, im *imageMeta, port int) bool {
	if hc := im.Health; hc != nil {
		if hc.TCP != nil {
			return b.tcpProbe(ctx, ip, *hc.TCP)
		}
		h := *hc
		h.TLS = im.Scheme == "https"
		return port != 0 && b.probeOnce(ctx, ip, port, h)
	}
	in, err := b.instanceAs(ctx, name, ops.CodeServiceNotFound, "gone")
	return err == nil && in.Status == "Running"
}

// verifyService waits for the first healthy answer and then observes (as the deploy of the other runtimes does).
func (b *Backend) verifyService(ctx context.Context, name, ip string, im *imageMeta, port, observe int) (bool, int) {
	probe := func() bool { return b.serviceProbe(ctx, name, ip, im, port) }
	if !waitFor(ctx, b.wait, b.poll, probe) {
		return false, 0
	}
	for i := 0; i < observe; i++ {
		b.sleep(time.Second)
		if !probe() {
			return false, i
		}
	}
	return true, observe
}

// ---- deploy ---------------------------------------------------------------

// cleanupTimeout bounds rollback and the closing steps of a deploy; they run on their own deadline, detached from the call.
const cleanupTimeout = 2 * time.Minute

func cleanupContext(ctx context.Context) (context.Context, context.CancelFunc) {
	return context.WithTimeout(context.WithoutCancel(ctx), cleanupTimeout)
}

func (b *Backend) deployImage(ctx context.Context, parent instance, a ops.DeployArgs) (ops.DeployResult, error) {
	started := time.Now().UTC()
	if err := a.Validate(); err != nil { // the pipeline checked already; this layer holds on its own
		return ops.DeployResult{}, err
	}
	if parent.Type == "virtual-machine" || parent.Config[keyIsol] != "standard" { // an image on the host kernel would undo the isolation of this tier
		return ops.DeployResult{}, ops.Errorf(ops.CodeRuntimeUnsupportedTier, "container services are not available in the hardened or dedicated tier")
	}
	if err := b.requireOCI(ctx); err != nil {
		return ops.DeployResult{}, err
	}
	b.KernelCapsNote()
	ref, err := ops.ParseImage(a.Image.Name, a.Image.Tag, a.Image.Digest)
	if err != nil {
		return ops.DeployResult{}, err
	}
	if ref.Digest == "" {
		return ops.DeployResult{}, ops.Errorf(ops.CodeImageUnpinned, "runtime image needs image.digest")
	}
	if !ops.RegistryAllowed(ref.Registry, b.registries()) {
		return ops.DeployResult{}, ops.Errorf(ops.CodeImageRegistryForbidden, "registry %q is not on the allowlist", ref.Registry)
	}
	if err := b.requireModulesBlocked(); err != nil { // BC-39: before anything is resolved, pulled or created
		return ops.DeployResult{}, err
	}
	if err := b.approvals().Check(ref.Registry+"/"+ref.Repo, ref.Digest); err != nil { // BC-04: before anything is resolved, pulled or created
		return ops.DeployResult{}, err
	}
	hc := a.HealthCheck
	if hc != nil && hc.TCP == nil && a.Port == nil {
		return ops.DeployResult{}, ops.Errorf(ops.CodeArgsInvalid, "an http health check needs port")
	}
	old, hadOld := b.meta(parent, a.Service)
	var oldInst instance
	if hadOld {
		if old.Image == nil {
			return ops.DeployResult{}, ops.Errorf(ops.CodeArgsInvalid, "service exists with another runtime: delete it first")
		}
		if oldInst, err = b.ownedInstance(ctx, a.Cell, a.Service, old.Image.Instance); err != nil {
			return ops.DeployResult{}, err
		}
		if err := b.requireRouteAccess(ctx); err != nil { // an update must be able to move the routes (BC-01): refuse before anything changes
			return ops.DeployResult{}, err
		}
	}
	img, err := b.resolver().Resolve(ctx, ref)
	if err != nil {
		return ops.DeployResult{}, err
	}
	if img.Ref.Digest != ref.Digest {
		return ops.DeployResult{}, ops.Errorf(ops.CodeImageDigestMismatch, "the registry answered with another digest")
	}
	if a.RunAsNonRoot && !numericNonRoot(img.User) {
		return ops.DeployResult{}, ops.Errorf(ops.CodeArgsInvalid, "runAsNonRoot is set but the image does not declare a numeric user other than 0")
	}
	fp, err := b.ensureImage(ctx, img)
	if err != nil {
		return ops.DeployResult{}, err
	}

	// volumes: adopt the ones this service already has (by logical name), create the new ones, retire the ones no longer declared
	have, err := b.serviceVolumes(ctx, a.Cell, a.Service)
	if err != nil {
		return ops.DeployResult{}, err
	}
	var attach []volAttach
	var created []string
	cleanup := func() { // works when the caller's context is gone (BC-03): own deadline, no cancellation
		cctx, cancel := cleanupContext(ctx)
		defer cancel()
		for _, v := range created {
			_ = b.deleteVolume(cctx, v)
		}
	}
	for _, v := range a.Volumes {
		if ev, ok := have[v.Name]; ok {
			if _, err := b.ownVolume(ctx, ev.Name, a.Cell, a.Service); err != nil {
				cleanup()
				return ops.DeployResult{}, err
			}
			if want := fmt.Sprintf("%dGiB", v.SizeGB); ev.Config["size"] != want {
				if err := b.do(ctx, http.MethodPatch, b.volPath(ev.Name), map[string]any{"config": map[string]string{"size": want}}, nil); err != nil {
					cleanup()
					return ops.DeployResult{}, err
				}
			}
			attach = append(attach, volAttach{Vol: ev.Name, Path: v.Path})
			continue
		}
		name, err := b.createVolume(ctx, a.Cell, a.Service, v.Name, v.SizeGB)
		if err != nil {
			cleanup()
			return ops.DeployResult{}, err
		}
		created = append(created, name)
		attach = append(attach, volAttach{Vol: name, Path: v.Path})
	}

	ip, err := b.allocIP(ctx)
	if err != nil {
		cleanup()
		return ops.DeployResult{}, err
	}
	sp := svcSpec{Name: opaqueID("s"), Cell: a.Cell, Service: a.Service, Image: ref.Registry + "/" + ref.Repo, Digest: ref.Digest, IP: ip, Limits: *a.Limits, Env: a.Env.Flat, Egress: a.Egress, Vols: attach, NonRoot: a.RunAsNonRoot}
	body, err := b.serviceBody(sp, fp)
	if err != nil {
		cleanup()
		return ops.DeployResult{}, err
	}
	// exclusive volumes: the old instance gives its volumes up before the new one gets them (one instance per volume)
	oldDevices := map[string]any{}
	if hadOld {
		if err := b.stopInstance(ctx, oldInst); err != nil {
			cleanup()
			return ops.DeployResult{}, err
		}
		if err := b.updateInstance(ctx, oldInst.Name, func(_ map[string]string, dev map[string]any) {
			for k, d := range dev {
				if strings.HasPrefix(k, "vol") {
					oldDevices[k] = d
					delete(dev, k)
				}
			}
		}); err != nil {
			cleanup()
			return ops.DeployResult{}, err
		}
	}
	repointed, saved := false, false
	rollback := func() {
		cctx, cancel := cleanupContext(ctx) // BC-03: an expired call context must not leave the new instance running
		defer cancel()
		if saved && hadOld { // the record names the old instance again before anything is rendered from it (BC-25)
			if err := b.saveMeta(cctx, a.Cell, a.Service, old); err != nil {
				slog.Error("the service record could not be set back to the old instance", "cell", a.Cell, "service", a.Service, "err", err)
			}
		}
		if repointed { // the routes go back to the old instance before the new address is released
			if err := b.repointServiceRoutes(cctx, a.Cell, a.Service, oldInst.Config[keyIP], old.Port, old.Image); err != nil {
				slog.Error("routes could not be pointed back at the old service instance", "cell", a.Cell, "service", a.Service, "err", err)
			}
		}
		_ = b.removeInstance(cctx, sp.Name)
		cleanup()
		if hadOld {
			_ = b.updateInstance(cctx, oldInst.Name, func(_ map[string]string, dev map[string]any) {
				for k, d := range oldDevices {
					dev[k] = d
				}
			})
			if cur, err := b.instanceAs(cctx, oldInst.Name, ops.CodeServiceNotFound, "gone"); err == nil {
				_ = b.startInstance(cctx, cur)
			}
		}
		_ = b.applyNft(cctx)
		if saved && hadOld { // the DNAT follows the old instance again, and the flows that were mapped to the new address end
			if err := b.refreshPorts(cctx); err != nil {
				slog.Error("the port table could not be pointed back at the old service instance", "cell", a.Cell, "service", a.Service, "err", err)
			}
			b.closeServiceFlows(cctx, a.Cell, a.Service)
		}
	}
	if err := b.do(ctx, http.MethodPost, "/1.0/instances", body, nil); err != nil {
		rollback()
		return ops.DeployResult{}, err
	}
	fresh, err := b.instanceAs(ctx, sp.Name, ops.CodeServiceNotFound, "the new instance vanished")
	if err == nil && a.RunAsNonRoot { // what Incus made of the image decides, not the text of the registry (BC-08)
		if uid, ok := instanceUID(fresh); !ok || uid == 0 {
			rollback()
			return ops.DeployResult{}, ops.Errorf(ops.CodeArgsInvalid, "runAsNonRoot is set but the instance does not run as a numeric user other than 0")
		}
	}
	if err == nil {
		err = b.startInstance(ctx, fresh)
	}
	rev := newRevision()
	im := &imageMeta{Instance: sp.Name, Name: ref.Registry + "/" + ref.Repo, Digest: ref.Digest, Ports: a.Ports, Volumes: a.Volumes, Scheme: "http",
		Health: hc, Limits: *a.Limits, NonRoot: a.RunAsNonRoot}
	if a.Upstream != nil {
		im.Scheme = a.Upstream.Scheme
	}
	im.Insecure = a.TLSInsecureInternal
	port := 0
	if a.Port != nil {
		port = *a.Port
	}
	observe := 5
	if hc != nil {
		if observe = hc.ObserveSeconds; observe == 0 {
			observe = 60
		}
	}
	ok, observed := false, 0
	if err == nil {
		ok, observed = b.verifyService(ctx, sp.Name, ip, im, port, observe)
	}
	if err != nil || !ok {
		rollback()
		res := ops.DeployResult{Revision: old.Revision, Outcome: "rolled_back", Verified: false, ObservedFor: observed}
		if err != nil && ctx.Err() != nil {
			return ops.DeployResult{}, err
		}
		return res, nil
	}

	// switched. From here the steps run with their own deadline (BC-03): a call context that ends now must not leave a half switch.
	sctx, scancel := cleanupContext(ctx)
	defer scancel()
	// 1. routes and DNAT follow the new instance BEFORE the old one (and its address) goes (BC-01): a hostname never points at an
	// address that can belong to another tenant. A failure keeps the old instance and its address.
	if hadOld {
		if err := b.repointServiceRoutes(sctx, a.Cell, a.Service, ip, port, im); err != nil {
			repointed = true // a part of the routes may have moved already
			rollback()
			return ops.DeployResult{}, err
		}
		repointed = true
	}
	m := svcMeta{Kind: "app", Runtime: "image", Label: a.Label, Port: port, Revision: rev, StartedAt: time.Now().UTC().Format(time.RFC3339), Image: im}
	if err := b.saveMeta(sctx, a.Cell, a.Service, m); err != nil {
		rollback()
		return ops.DeployResult{}, err
	}
	saved = true
	// the record names the new instance now: the DNAT follows it (the old address is still in the table, nothing points at it)
	if err := b.applyNft(sctx); err != nil {
		slog.Warn("firewall refresh after a service switch failed", "err", err)
	}
	if hadOld {
		// like a route (BC-25): a DNAT that cannot follow the new instance keeps the old one; the old instance is deleted only
		// when the published ports lead to the new one
		if err := b.refreshPorts(sctx); err != nil {
			rollback()
			return ops.DeployResult{}, ops.Errorf(ops.CodeBackend, "the published ports of service '%s' could not be moved to its new instance: the old instance stays", a.Service)
		}
		b.closeServiceFlows(sctx, a.Cell, a.Service) // a flow of an open port stays mapped to the old address in conntrack
	}
	// 2. volumes that are no longer declared are retired, the old instance goes
	declared := map[string]bool{}
	for _, v := range a.Volumes {
		declared[v.Name] = true
	}
	for name, v := range have {
		if !declared[name] {
			_ = b.tombstone(sctx, v.Name)
		}
	}
	if hadOld {
		if err := b.removeInstance(sctx, oldInst.Name); err != nil {
			slog.Warn("old service instance could not be removed", "cell", a.Cell, "service", a.Service, "err", err)
		}
		ops.AddMeta(ctx, "image_old_digest", old.Image.Digest)
		ops.AddMeta(ctx, "image_new_digest", ref.Digest)
	}
	if err := b.applyNft(sctx); err != nil { // the old address leaves the firewall table
		slog.Warn("firewall refresh after a service switch failed", "err", err)
	}
	b.pruneServicePorts(sctx, a.Cell, a.Service, im)
	return ops.DeployResult{Revision: rev, StartedAt: started.Format(time.RFC3339), FinishedAt: time.Now().UTC().Format(time.RFC3339),
		Outcome: "switched", Verified: true, ObservedFor: observed, Restarts: 0}, nil
}

// removeInstance stops and deletes a service instance (its snapshots go with it; volumes stay).
func (b *Backend) removeInstance(ctx context.Context, name string) error {
	in, err := b.instanceAs(ctx, name, ops.CodeServiceNotFound, "gone")
	if err != nil {
		if oe, ok := err.(*ops.Error); ok && oe.Code == ops.CodeServiceNotFound {
			return nil
		}
		return err
	}
	if in.Config[keyKind] != kindService { // never delete what is not a service instance, whatever the name says
		return ops.Errorf(ops.CodeBackend, "refusing to delete an instance that is not a container service")
	}
	if in.Status != "Stopped" {
		if err := b.stopInstance(ctx, in); err != nil {
			return err
		}
	}
	if err := b.releaseIP(in.Config[keyIP]); err != nil { // allocIP does not hand the address out again for a while (BC-01); written first (BC-26)
		return err
	}
	return b.do(ctx, http.MethodDelete, "/1.0/instances/"+url.PathEscape(name), nil, nil)
}

// ---- status, logs, lifecycle ----------------------------------------------

func (b *Backend) imageStatus(ctx context.Context, h *svcHandle) ops.WorkloadStatus {
	st := ops.WorkloadStatus{Service: h.service, Label: h.m.Label, Kind: h.m.Kind, State: "stopped", Health: "unknown", Revision: h.m.Revision, StartedAt: h.m.StartedAt}
	if n := len(recentStarts(h.inst.Config[keyStarts], time.Now())); n > 1 {
		st.Restarts = n - 1
	}
	switch h.inst.Status {
	case "Running":
		st.State = "running"
		if h.m.Image.Health != nil {
			st.Health = "unhealthy"
			if b.serviceProbe(ctx, h.inst.Name, h.inst.Config[keyIP], h.m.Image, h.m.Port) {
				st.Health = "healthy"
			}
		}
	case "Stopped":
		if h.inst.Config[keyWant] == "true" { // it should run but does not: it ended on its own
			st.State, st.Health = "failed", "unhealthy"
		}
	}
	return st
}

// WorkloadLogs of a container service: the console log of the instance (what the application wrote), bounded and cleaned.
func (b *Backend) imageLogs(ctx context.Context, h *svcHandle, lines int) (ops.LogsResult, error) {
	data, err := b.getTail(ctx, "/1.0/instances/"+url.PathEscape(h.inst.Name)+"/console", 8<<20)
	if err != nil {
		return ops.LogsResult{}, err
	}
	res := ops.SanitizeLog(data.body, lines, time.Now())
	res.Truncated = res.Truncated || data.cut
	return res, nil
}

type tailResult struct {
	body []byte
	cut  bool
}

// getTail reads at most max bytes of a text resource and keeps the END; cut says that the beginning was dropped.
func (b *Backend) getTail(ctx context.Context, p string, max int64) (tailResult, error) {
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, "http://incus"+p, nil)
	if err != nil {
		return tailResult{}, err
	}
	resp, err := b.http.Do(req)
	if err != nil {
		return tailResult{}, err
	}
	defer resp.Body.Close()
	if resp.StatusCode >= 400 {
		return tailResult{}, &statusError{resp.StatusCode, fmt.Sprintf("incus GET %s: %s", p, resp.Status)}
	}
	buf := make([]byte, 0, 64<<10)
	chunk := make([]byte, 32<<10)
	var res tailResult
	for {
		n, err := resp.Body.Read(chunk)
		buf = append(buf, chunk[:n]...)
		if int64(len(buf)) > max { // keep the newest max bytes
			buf, res.cut = append([]byte(nil), buf[int64(len(buf))-max:]...), true
		}
		if err != nil {
			break
		}
	}
	res.body = buf
	return res, nil
}

func (b *Backend) imageLifecycle(ctx context.Context, h *svcHandle, verb string) (ops.WorkloadStatus, error) {
	if err := notLocked(h.parent); err != nil {
		return ops.WorkloadStatus{}, err
	}
	switch verb {
	case "start":
		if _, err := b.runningCell(ctx, h.cell); err != nil {
			return ops.WorkloadStatus{}, err
		}
		if h.inst.Status != "Running" {
			if h.inst.Status == "Frozen" {
				return ops.WorkloadStatus{}, ops.Errorf(ops.CodeBackend, "service is frozen")
			}
			if err := b.startInstance(ctx, h.inst); err != nil {
				return ops.WorkloadStatus{}, err
			}
		}
	case "stop":
		if err := b.stopInstance(ctx, h.inst); err != nil {
			return ops.WorkloadStatus{}, err
		}
	}
	in, err := b.ownedInstance(ctx, h.cell, h.service, h.m.Image.Instance)
	if err != nil {
		return ops.WorkloadStatus{}, err
	}
	h.inst = in
	return b.imageStatus(ctx, h), nil
}

// imageRestart restarts the instance; with env the complete environment is replaced first (no new revision).
func (b *Backend) imageRestart(ctx context.Context, h *svcHandle, a ops.RestartArgs) (ops.WorkloadStatus, error) {
	if err := notLocked(h.parent); err != nil {
		return ops.WorkloadStatus{}, err
	}
	if _, err := b.runningCell(ctx, h.cell); err != nil {
		return ops.WorkloadStatus{}, err
	}
	if a.DocumentRoot != nil {
		return ops.WorkloadStatus{}, ops.Errorf(ops.CodeOpInvalid, "documentRoot is only allowed for websites")
	}
	if a.Env != nil {
		if err := ops.ValidateImageEnv(*a.Env); err != nil {
			return ops.WorkloadStatus{}, err
		}
		want := map[string]string{}
		for k, v := range a.Env.Flat {
			want["environment."+k] = v
		}
		if err := b.checkServiceInstance(want, nil); err != nil {
			return ops.WorkloadStatus{}, err
		}
		if err := b.updateInstance(ctx, h.inst.Name, func(cfg map[string]string, _ map[string]any) {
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
	if h.inst.Status != "Stopped" {
		if err := b.stopInstance(ctx, h.inst); err != nil {
			return ops.WorkloadStatus{}, err
		}
	}
	in, err := b.ownedInstance(ctx, h.cell, h.service, h.m.Image.Instance)
	if err != nil {
		return ops.WorkloadStatus{}, err
	}
	if err := b.startInstance(ctx, in); err != nil {
		return ops.WorkloadStatus{}, err
	}
	if in, err = b.ownedInstance(ctx, h.cell, h.service, h.m.Image.Instance); err != nil {
		return ops.WorkloadStatus{}, err
	}
	h.inst = in
	return b.imageStatus(ctx, h), nil
}

// imageDelete removes the instance. Routes go first (before the address can be handed out again), the published ports with them.
// Without purgeData the volumes stay (a later deploy of the service adopts them); with purgeData every volume gets its snapshot
// and is kept for the protected grace (ADR-0017), then SnapshotExpire removes it.
func (b *Backend) imageDelete(ctx context.Context, h *svcHandle, purge bool) error {
	if err := notLocked(h.parent); err != nil {
		return err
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
	if err := b.removeInstance(ctx, h.inst.Name); err != nil {
		return err
	}
	if err := b.patchConfig(ctx, h.cell, map[string]string{svcKey(h.service): ""}); err != nil {
		return err
	}
	return b.applyNft(ctx) // the address leaves the firewall table
}
