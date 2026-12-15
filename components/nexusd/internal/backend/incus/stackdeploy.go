package incus

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"fmt"
	"log/slog"
	"net/netip"
	"sort"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/compose"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/registry"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/stackapprove"
)

// Deploy of an operator compose stack (ADR-0030 sections 4 and 6, contracts/nexusd-ops.md "workload.deploy mit Stack").
// The compose file comes from git through StackSource (the fetch instance, stackbuild.go); a service with build: is built by
// StackBuilder in a throw-away instance and started from the node's local registry (ADR-0030 4.2); every other service uses a PULLED,
// approved image. Everything that can fail without touching the host (fetch, parse, resolve, approve, build) comes first.
//
// The stack is ONE service of the parent cell (the service record user.opennexus.svc.<service> carries a stackMeta); every compose
// service is one OCI instance with the full reduction of ADR-0028 and the keys user.opennexus.stack/.stacknet/.compose_service.
// Ownership is checked in both directions on every operation (ownedInstance), names are never parsed.

// stackMeta is the part of the service record that belongs to a stack.
type stackMeta struct {
	ID         string               `json:"id"`
	Net        string               `json:"net"`
	Ref        string               `json:"ref"`
	Commit     string               `json:"commit"`
	ComposeSHA string               `json:"composeSha256"`
	Egress     []string             `json:"egress,omitempty"`
	Order      []string             `json:"order"` // start order (depends_on)
	Services   map[string]*stackSvc `json:"services"`
	History    []stackRev           `json:"history,omitempty"` // the last three revisions (commit, compose hash, digests)
	Volumes    map[string]int       `json:"volumes,omitempty"` // logical volume name -> sizeGB
}

// stackSvc is one compose service of a deployed stack.
type stackSvc struct {
	Instance    string               `json:"instance"`
	Image       string               `json:"image"` // registry/repo
	Digest      string               `json:"digest"`
	IP          string               `json:"ip"`
	Aliases     []string             `json:"aliases,omitempty"`
	RoutePort   int                  `json:"routePort,omitempty"`
	Limits      ops.Limits           `json:"limits"`
	Health      *ops.StackHealth     `json:"health,omitempty"`
	HC          *stackHC             `json:"hc,omitempty"`
	Restart     string               `json:"restart"`
	DependsOn   []compose.Dependency `json:"dependsOn,omitempty"`
	EnvTemplate []compose.EnvVar     `json:"envTemplate,omitempty"` // the `environment` of the file (templates, no secret values)
	User        *compose.User        `json:"user,omitempty"`
	Command     string               `json:"command,omitempty"`
}

type stackRev struct {
	Revision   string            `json:"revision"`
	Commit     string            `json:"commit"`
	ComposeSHA string            `json:"composeSha256"`
	Digests    map[string]string `json:"digests"`
}

// notYet is the answer for a part of the stack feature that a later package adds (backend.error with params.reason).
func notYet(reason, what string) *ops.Error {
	e := ops.Errorf(ops.CodeBackend, "%s is not available yet in this backend", what)
	e.Params = map[string]any{"reason": reason}
	return e
}

// stackPlanSvc is one service ready to be created: nothing here has touched the host yet except the registry lookup.
type stackPlanSvc struct {
	Built bool // the image was built from the repository (local registry, bound to the stack)
	Name  string
	Sv    *compose.Service
	Spec  ops.StackServiceSpec
	Ref   ops.ImageRef
	Img   registry.Image
	Env   map[string]string
	Cmd   string
	Vols  []volAttach
	UID   *int
	GID   *int
	Ext   *ops.StackHealth
	HC    *stackHC
}

func imageKey(r ops.ImageRef) string { return r.Registry + "/" + r.Repo + "@" + r.Digest }

// planStack validates and resolves everything that needs no change on the host: the file against stack.services/volumes, the
// registry (tags to digests), the node's approved-images set (all missing keys at once), the commands and environments.
func (b *Backend) planStack(ctx context.Context, a ops.DeployArgs, stack *compose.Stack, rev StackRevision) ([]stackPlanSvc, error) {
	st := a.Stack
	// names of the file and of the call must be the same sets (args.invalid)
	for _, sv := range stack.Services {
		if _, ok := st.Services[sv.Name]; !ok {
			return nil, ops.Errorf(ops.CodeArgsInvalid, "stack.services lacks the compose service %q", sv.Name)
		}
	}
	for name := range st.Services {
		if stack.Service(name) == nil {
			return nil, ops.Errorf(ops.CodeArgsInvalid, "stack.services names %q, which is not a service of the compose file", name)
		}
	}
	sizes := map[string]int{}
	for _, v := range stack.Volumes {
		spec, ok := st.Volumes[v.Name]
		if !ok {
			return nil, ops.Errorf(ops.CodeArgsInvalid, "stack.volumes lacks the compose volume %q", v.Name)
		}
		sizes[v.Name] = spec.SizeGB
	}
	for name := range st.Volumes {
		if _, ok := sizes[name]; !ok {
			return nil, ops.Errorf(ops.CodeArgsInvalid, "stack.volumes names %q, which is not a volume of the compose file", name)
		}
	}
	routed := 0
	var builds []string
	for _, sv := range stack.Services {
		if sv.Build != nil {
			builds = append(builds, sv.Name)
		}
		if st.Services[sv.Name].RoutePort > 0 {
			routed++
		}
	}
	var builder StackBuilder
	if len(builds) > 0 { // before anything is resolved or changed
		if builder = b.stackBuilder(); builder == nil {
			sort.Strings(builds)
			e := notYet("build", "building an image from the repository (build:)")
			e.Params["services"] = builds
			return nil, e
		}
	}
	if routed > 1 {
		return nil, ops.Errorf(ops.CodeArgsInvalid, "at most one service of a stack may have a routePort")
	}

	var plan []stackPlanSvc
	for _, name := range stackOrder(stack) {
		sv := stack.Service(name)
		spec := st.Services[name]
		ps := stackPlanSvc{Name: name, Sv: sv, Spec: spec, Built: sv.Build != nil}
		if sv.Build != nil { // built below, after every cheap check has passed
			plan = append(plan, ps)
			continue
		}
		ref := ops.ImageRef{Registry: sv.ImageRef.Registry, Repo: sv.ImageRef.Repo, Tag: sv.ImageRef.Tag, Digest: sv.ImageRef.Digest}
		if !ops.RegistryAllowed(ref.Registry, b.registries()) {
			return nil, ops.Errorf(ops.CodeImageRegistryForbidden, "registry %q is not on the allowlist", ref.Registry)
		}
		img, err := b.resolver().Resolve(ctx, ref) // a tag becomes its digest here
		if err != nil {
			return nil, err
		}
		if ref.Digest != "" && img.Ref.Digest != ref.Digest {
			return nil, ops.Errorf(ops.CodeImageDigestMismatch, "the registry answered with another digest")
		}
		if img.Ref.Digest == "" {
			return nil, ops.Errorf(ops.CodeImageUnpinned, "the image of service %q could not be resolved to a digest", name)
		}
		ps.Ref, ps.Img = img.Ref, img
		plan = append(plan, ps)
	}

	// the approved-images SET: every missing key at once (the panel shows ONE command for all of them)
	var missing []string
	seen := map[string]bool{}
	list := b.approvals()
	for _, p := range plan {
		if p.Built { // built images are bound to the stack, not listed (ADR-0030 4.2)
			continue
		}
		k := imageKey(p.Img.Ref)
		if !seen[k] && !list.Approved(p.Img.Ref.Registry+"/"+p.Img.Ref.Repo, p.Img.Ref.Digest) {
			missing = append(missing, k)
		}
		seen[k] = true
	}
	if len(missing) > 0 {
		sort.Strings(missing)
		e := ops.Errorf(ops.CodeImageNotApproved, "%d image(s) of the stack are not on the approved-images list of this node", len(missing))
		e.Params = map[string]any{"image": missing[0], "images": missing}
		if list != nil && list.State != "ok" {
			e.Params["list"] = list.State
		}
		return nil, e
	}

	// builds: one at a time (the gate of the node), detached from the call; nothing on the host has changed yet
	for i := range plan {
		p := &plan[i]
		if !p.Built {
			continue
		}
		img, err := builder.Build(ctx, StackBuild{StackID: st.ID, Cell: a.Cell, Service: p.Name, Commit: st.Commit, Build: *p.Sv.Build, Tree: rev.Tree, Hosts: st.BuildHosts})
		if err != nil {
			return nil, err
		}
		if img.Ref.Digest == "" || img.Ref.Registry == "" {
			return nil, ops.Errorf(ops.CodeBackend, "the builder returned no image for %q", p.Name)
		}
		p.Ref, p.Img = img.Ref, img
	}

	// the rest of every service needs its image (command, user)
	sizesFor := sizes
	var unset []string // fail closed: a ${NAME} without default that the variable store lacks refuses the whole stack, before anything is created
	for i := range plan {
		p := &plan[i]
		var err error
		var miss []string
		if p.Env, miss, err = stackEnv(p.Sv, a.Env.Nested[p.Name]); err != nil {
			return nil, err
		}
		for _, n := range miss {
			unset = append(unset, p.Name+"."+n)
		}
		if p.Cmd, err = stackCommand(p.Sv, p.Img); err != nil {
			return nil, err
		}
		if p.Vols, _, err = stackMounts(p.Sv, sizesFor); err != nil {
			return nil, err
		}
		p.UID, p.GID = stackUser(p.Sv.User, p.Img.User)
		p.Ext, p.HC = stackHealthOf(p.Sv, p.Spec)
	}
	if len(unset) > 0 {
		return nil, missingVariables(unset)
	}
	return plan, nil
}

// stackAuthorize is steps 1 of the contract: the node's own approval of the stack (listed, repository, key, ref rule).
func (b *Backend) stackAuthorize(a ops.DeployArgs) error {
	return b.stackAuthorizeRef(a.Stack.ID, a.Source.Git, a.Stack.Ref)
}

// stackAuthorizeRef is the same check for a stack id, a repository and a concrete ref (also used by stack.inspect).
func (b *Backend) stackAuthorizeRef(stackID, repo, ref string) error {
	list := b.stackList()
	ks := b.keyStore()
	if list.Lookup(stackID) == nil {
		_, err := list.Authorize(stackID, repo, "", ref) // not_listed / list_missing / list_insecure
		return err
	}
	_, fp, err := stackapprove.ReadKeyFingerprint(ks.Dir, stackID, ks.UID)
	if err != nil {
		return err
	}
	_, err = list.Authorize(stackID, repo, fp, ref)
	return err
}

// stackObserveSeconds is how long the deployed stack is watched before the old one is given up (ADR-0030 6, observeSeconds).
const stackObserveSeconds = 60

func (b *Backend) deployStack(ctx context.Context, parent instance, a ops.DeployArgs) (ops.DeployResult, error) {
	started := time.Now().UTC()
	if err := a.Validate(); err != nil {
		return ops.DeployResult{}, err
	}
	st := a.Stack
	if parent.Type == "virtual-machine" || parent.Config[keyIsol] != "standard" {
		return ops.DeployResult{}, ops.Errorf(ops.CodeRuntimeUnsupportedTier, "stacks are not available in the hardened or dedicated tier")
	}
	if err := b.stackAuthorize(a); err != nil { // 1. the approval of the stack, before anything else
		return ops.DeployResult{}, err
	}
	if err := b.requireOCI(ctx); err != nil {
		return ops.DeployResult{}, err
	}
	if err := b.requireModulesBlocked(); err != nil { // 2. the base check
		return ops.DeployResult{}, err
	}
	b.KernelCapsNote()
	old, hadOld := b.meta(parent, a.Service)
	if hadOld {
		if old.Stack == nil || old.Stack.ID != st.ID {
			return ops.DeployResult{}, ops.Errorf(ops.CodeArgsInvalid, "the service exists as something else (or as another stack): delete it first")
		}
		if err := b.requireRouteAccess(ctx); err != nil { // an update must be able to move the routes (BC-01)
			return ops.DeployResult{}, err
		}
	}
	// 3. the compose file of exactly this commit (P1b: git in the build instance)
	src := b.stackSource()
	if src == nil {
		return ops.DeployResult{}, notYet("fetch", "fetching a stack from git")
	}
	ks := b.keyStore()
	signers := ""
	if e := b.stackList().Lookup(st.ID); e != nil {
		signers = e.Signers
	}
	rev, err := src.Fetch(ctx, StackFetch{StackID: st.ID, Cell: a.Cell, Repo: a.Source.Git, Ref: st.Ref, Commit: st.Commit, KeyPath: stackapprove.KeyPath(ks.Dir, st.ID), SignersPath: signers, BuildHosts: st.BuildHosts})
	if err != nil {
		return ops.DeployResult{}, err
	}
	defer rev.Close() // the archive of the commit goes when the deploy and a build that still runs are done with it
	if rev.Commit != st.Commit {
		return ops.DeployResult{}, ops.Errorf(ops.CodeStackFetchFailed, "the fetch returned another commit than the one asked for")
	}
	sum := sha256.Sum256(rev.Compose)
	if hex.EncodeToString(sum[:]) != st.ComposeSHA256 {
		e := ops.Errorf(ops.CodeArgsInvalid, "the compose file of the commit does not match stack.composeSha256")
		e.Params = map[string]any{"reason": "compose_sha256_mismatch"}
		return ops.DeployResult{}, e
	}
	res, err := compose.Parse(string(rev.Compose))
	if err != nil {
		return ops.DeployResult{}, err
	}
	if err := res.Err(); err != nil {
		return ops.DeployResult{}, err
	}
	plan, err := b.planStack(ctx, a, res.Stack, rev)
	if err != nil {
		return ops.DeployResult{}, err
	}
	return b.switchStack(ctx, parent, a, res.Stack, plan, old, hadOld, started)
}

// switchStack is the stop/start switch with fallback of ADR-0030 6 (no zero-downtime): prepare without effect on the running stack,
// snapshot the volumes, stop the old instances, create and start the new ones in depends_on order, watch, then give the old ones up.
func (b *Backend) switchStack(ctx context.Context, parent instance, a ops.DeployArgs, stack *compose.Stack, plan []stackPlanSvc, old svcMeta, hadOld bool, started time.Time) (ops.DeployResult, error) {
	st := a.Stack
	cell := a.Cell
	revision := newRevision()

	// 2. prepare: images (pull, digest check), volumes, the network. Nothing of the running stack changes yet.
	fps := map[string]string{}
	for _, p := range plan {
		if _, done := fps[p.Img.Ref.Digest]; done {
			continue
		}
		fp, err := b.ensureImage(ctx, p.Img)
		if err != nil {
			return ops.DeployResult{}, err
		}
		fps[p.Img.Ref.Digest] = fp
	}
	have, err := b.serviceVolumes(ctx, cell, a.Service)
	if err != nil {
		return ops.DeployResult{}, err
	}
	var createdVols []string
	cctxFn := func() (context.Context, context.CancelFunc) { return cleanupContext(ctx) }
	cleanVols := func() {
		cctx, cancel := cctxFn()
		defer cancel()
		for _, v := range createdVols {
			_ = b.deleteVolume(cctx, v)
		}
	}
	volName := map[string]string{} // logical -> opaque
	for _, v := range stack.Volumes {
		size := st.Volumes[v.Name].SizeGB
		if ev, ok := have[v.Name]; ok {
			if _, err := b.ownVolume(ctx, ev.Name, cell, a.Service); err != nil {
				cleanVols()
				return ops.DeployResult{}, err
			}
			if want := fmt.Sprintf("%dGiB", size); ev.Config["size"] != want {
				if err := b.patchVolumeSize(ctx, ev.Name, want); err != nil {
					cleanVols()
					return ops.DeployResult{}, err
				}
			}
			volName[v.Name] = ev.Name
			continue
		}
		name, err := b.createVolume(ctx, cell, a.Service, v.Name, size)
		if err != nil {
			cleanVols()
			return ops.DeployResult{}, err
		}
		createdVols = append(createdVols, name)
		volName[v.Name] = name
	}
	net, err := b.stackNetOf(ctx, st.ID)
	if err != nil {
		cleanVols()
		return ops.DeployResult{}, err
	}
	createdNet := false
	if net == nil {
		n, err := b.createStackNet(ctx, st.ID, cell, "no-resolv\n")
		if err != nil {
			cleanVols()
			return ops.DeployResult{}, err
		}
		net, createdNet = &n, true
	}
	if hadOld && old.Stack.Net != net.Name {
		cleanVols()
		return ops.DeployResult{}, ops.Errorf(ops.CodeBackend, "the network of the stack is not the one of its record: refusing to go on")
	}
	sub := net.subnet()
	if !sub.IsValid() {
		cleanVols()
		return ops.DeployResult{}, ops.Errorf(ops.CodeBackend, "the stack network has no subnet")
	}

	// addresses: the lowest free ones above the gateway; the old instances keep theirs until they are removed
	all, err := b.instances(ctx)
	if err != nil {
		cleanVols()
		return ops.DeployResult{}, err
	}
	used := map[string]bool{}
	for _, in := range all {
		if in.Config[keyStackNet] == net.Name {
			used[in.Config[keyIP]] = true
		}
	}
	ips := map[string]string{}
	for _, p := range plan {
		ip, err := allocStackIP(sub, used)
		if err != nil {
			cleanVols()
			return ops.DeployResult{}, err
		}
		used[ip.String()] = true
		ips[p.Name] = ip.String()
	}
	newRecs, err := stackDNSRecords(stack, ips)
	if err != nil {
		cleanVols()
		return ops.DeployResult{}, ops.Errorf(ops.CodeBackend, "%v", err)
	}
	newDNS, err := renderDnsmasq(newRecs, egressDomains(st.Egress), b.StackDNS)
	if err != nil {
		cleanVols()
		return ops.DeployResult{}, ops.Errorf(ops.CodeArgsInvalid, "%v", err)
	}
	var oldDNS string
	if hadOld {
		oldIPs := map[string]string{}
		for n, s := range old.Stack.Services {
			oldIPs[n] = s.IP
		}
		oldStack := &compose.Stack{}
		for n, s := range old.Stack.Services {
			oldStack.Services = append(oldStack.Services, &compose.Service{Name: n, Aliases: s.Aliases})
		}
		if recs, err := stackDNSRecords(oldStack, oldIPs); err == nil {
			oldDNS, _ = renderDnsmasq(recs, egressDomains(old.Stack.Egress), b.StackDNS)
		}
	}

	// build the instance bodies BEFORE anything is stopped: a body the allowlist refuses changes nothing
	bodies := map[string]map[string]any{}
	names := map[string]string{}
	for _, p := range plan {
		att := make([]volAttach, len(p.Vols))
		for i, v := range p.Vols {
			att[i] = volAttach{Vol: volName[v.Vol], Path: v.Path, ReadOnly: v.ReadOnly}
		}
		name := opaqueID("s")
		names[p.Name] = name
		built := ""
		if p.Built {
			built = st.Commit
		}
		sp := svcSpec{Name: name, Cell: cell, Service: a.Service, Image: b.imageLabel(p.Img.Ref), Digest: p.Img.Ref.Digest, IP: ips[p.Name],
			Limits: p.Spec.Limits, Env: p.Env, Egress: st.Egress, Vols: att,
			Stack: &stackSpec{ID: st.ID, Net: net.Name, Service: p.Name, Revision: revision, Built: built, RoutePort: p.Spec.RoutePort, Entrypoint: p.Cmd, UID: p.UID, GID: p.GID, Cwd: p.Sv.WorkingDir}}
		body, err := b.serviceBody(sp, fps[p.Img.Ref.Digest])
		if err != nil {
			cleanVols()
			return ops.DeployResult{}, err
		}
		bodies[p.Name] = body
	}

	// 3. snapshot of the volumes the stack already has (ADR-0017 pattern; named with the revision)
	snap := "rev-" + strings.ReplaceAll(revision, "_", "-")
	for _, v := range stack.Volumes {
		if ev, ok := have[v.Name]; ok {
			if err := b.snapshotVolume(ctx, ev.Name, snap); err != nil {
				cleanVols()
				return ops.DeployResult{}, err
			}
		}
	}

	// 4. switch: the old instances give their volumes up (one instance per volume), the new ones come in depends_on order
	var olds []stackOld
	if hadOld {
		order := old.Stack.Order
		for i := len(order) - 1; i >= 0; i-- { // stop in reverse start order
			s := old.Stack.Services[order[i]]
			if s == nil {
				continue
			}
			olds = append(olds, stackOld{name: s.Instance, svc: order[i], devs: map[string]any{}})
		}
		for i := range olds {
			in, err := b.ownedInstance(ctx, cell, a.Service, olds[i].name)
			if err != nil {
				b.restoreOlds(ctx, cell, a.Service, olds[:i])
				cleanVols()
				return ops.DeployResult{}, err
			}
			olds[i].wasRunning = in.Status == "Running"
			if err := b.stopInstance(ctx, in); err != nil {
				b.restoreOlds(ctx, cell, a.Service, olds[:i+1])
				cleanVols()
				return ops.DeployResult{}, err
			}
			od := olds[i].devs
			if err := b.updateInstance(ctx, in.Name, func(_ map[string]string, dev map[string]any) {
				for k, d := range dev {
					if strings.HasPrefix(k, "vol") {
						od[k] = d
						delete(dev, k)
					}
				}
			}); err != nil {
				b.restoreOlds(ctx, cell, a.Service, olds[:i+1])
				cleanVols()
				return ops.DeployResult{}, err
			}
		}
	}

	var newInsts []string
	repointed, saved := false, false
	rollback := func() {
		cctx, cancel := cctxFn()
		defer cancel()
		if saved && hadOld {
			if err := b.saveMeta(cctx, cell, a.Service, old); err != nil {
				slog.Error("the stack record could not be set back", "cell", cell, "service", a.Service, "err", err)
			}
		}
		if repointed {
			for _, s := range old.Stack.Services {
				if s.RoutePort > 0 {
					if err := b.repointServiceRoutes(cctx, cell, a.Service, s.IP, s.RoutePort, &imageMeta{Scheme: "http"}); err != nil {
						slog.Error("routes could not be pointed back at the old stack instance", "cell", cell, "service", a.Service, "err", err)
					}
				}
			}
		}
		for i := len(newInsts) - 1; i >= 0; i-- {
			_ = b.removeStackInstance(cctx, newInsts[i])
		}
		cleanVols()
		if hadOld {
			if oldDNS != "" {
				_ = b.setStackDNS(cctx, net.Name, oldDNS)
			}
			b.restoreOlds(cctx, cell, a.Service, olds)
		} else if createdNet {
			_ = b.applyNft(cctx) // the instances are gone; the network follows
			_ = b.deleteStackNet(cctx, net.Name, st.ID)
		}
		_ = b.applyNft(cctx)
	}

	if err := b.setStackDNS(ctx, net.Name, newDNS); err != nil {
		rollback()
		return ops.DeployResult{}, err
	}
	failed := false
	var failErr error
	healthy := map[string]bool{}
	for _, p := range plan {
		if err := b.do(ctx, "POST", "/1.0/instances", bodies[p.Name], nil); err != nil {
			failErr, failed = err, true
			break
		}
		newInsts = append(newInsts, names[p.Name])
	}
	meta := &stackMeta{ID: st.ID, Net: net.Name, Ref: st.Ref, Commit: st.Commit, ComposeSHA: st.ComposeSHA256, Egress: st.Egress, Order: nil, Services: map[string]*stackSvc{}, Volumes: map[string]int{}}
	for _, v := range stack.Volumes {
		meta.Volumes[v.Name] = st.Volumes[v.Name].SizeGB
	}
	for _, p := range plan {
		meta.Order = append(meta.Order, p.Name)
		meta.Services[p.Name] = &stackSvc{Instance: names[p.Name], Image: b.imageLabel(p.Img.Ref), Digest: p.Img.Ref.Digest, IP: ips[p.Name],
			Aliases: p.Sv.Aliases, RoutePort: p.Spec.RoutePort, Limits: p.Spec.Limits, Health: p.Ext, HC: p.HC, Restart: p.Sv.Restart,
			DependsOn: p.Sv.DependsOn, EnvTemplate: p.Sv.Environment, User: p.Sv.User, Command: p.Cmd}
	}
	if !failed {
		for _, p := range plan { // start in depends_on order; service_healthy waits for the dependency
			for _, d := range p.Sv.DependsOn {
				if d.Condition == "service_healthy" {
					dep := meta.Services[d.Service]
					if dep == nil || !waitFor(ctx, b.wait, b.poll, func() bool { return b.stackServiceHealthy(ctx, cell, a.Service, dep) }) {
						failed = true
					}
				}
			}
			if failed {
				break
			}
			in, err := b.ownedInstance(ctx, cell, a.Service, names[p.Name])
			if err == nil {
				err = b.startInstance(ctx, in)
			}
			if err != nil {
				failErr, failed = err, true
				break
			}
		}
	}
	observed := 0
	if !failed {
		var ok bool
		ok, observed = b.verifyStack(ctx, cell, a.Service, meta, stackObserveSeconds)
		failed = !ok
	}
	if failed {
		rollback()
		if failErr != nil && ctx.Err() != nil {
			return ops.DeployResult{}, failErr
		}
		if hadOld {
			return ops.DeployResult{Revision: old.Revision, Outcome: "rolled_back", Verified: false, ObservedFor: observed}, nil
		}
		if failErr != nil {
			if _, isOps := failErr.(*ops.Error); isOps {
				return ops.DeployResult{}, failErr
			}
		}
		return ops.DeployResult{Outcome: "rolled_back", Verified: false, ObservedFor: observed}, nil
	}

	// switched. From here the steps run with their own deadline (BC-03).
	sctx, scancel := cleanupContext(ctx)
	defer scancel()
	routeSvc := ""
	for _, n := range meta.Order {
		if meta.Services[n].RoutePort > 0 {
			routeSvc = n
		}
	}
	if hadOld {
		// the routes follow the new instance BEFORE the old one goes (BC-01); a stack that has no routed service any more drops them
		var err error
		if routeSvc != "" {
			s := meta.Services[routeSvc]
			err = b.repointServiceRoutes(sctx, cell, a.Service, s.IP, s.RoutePort, &imageMeta{Scheme: "http"})
		} else {
			err = b.dropServiceRoutes(sctx, cell, a.Service)
		}
		repointed = true
		if err != nil {
			rollback()
			return ops.DeployResult{}, err
		}
	}
	m := svcMeta{Kind: "app", Runtime: "compose", Label: a.Label, Revision: revision, StartedAt: time.Now().UTC().Format(time.RFC3339), Stack: meta}
	if routeSvc != "" {
		m.Port = meta.Services[routeSvc].RoutePort
	}
	if hadOld {
		meta.History = old.Stack.History
	}
	digests := map[string]string{}
	for n, s := range meta.Services {
		digests[n] = s.Digest
	}
	meta.History = append(meta.History, stackRev{Revision: revision, Commit: st.Commit, ComposeSHA: st.ComposeSHA256, Digests: digests})
	if len(meta.History) > 3 {
		meta.History = meta.History[len(meta.History)-3:]
	}
	if err := b.saveMeta(sctx, cell, a.Service, m); err != nil {
		rollback()
		return ops.DeployResult{}, err
	}
	saved = true
	if b.StackRegistry != nil { // the built images of the last three revisions stay local, older ones go (ADR-0030 6)
		keep := map[string]bool{}
		for _, h := range meta.History {
			for _, d := range h.Digests {
				keep[d] = true
			}
		}
		if _, _, err := b.StackRegistry.Prune(st.ID, keep); err != nil {
			slog.Warn("old built images could not be pruned", "stack", st.ID, "err", err)
		}
	}
	if hadOld { // the record names the new instances now: the old ones and their addresses go
		for _, o := range olds {
			if err := b.removeStackInstance(sctx, o.name); err != nil {
				slog.Warn("old stack instance could not be removed", "cell", cell, "service", a.Service, "err", err)
			}
		}
		declared := map[string]bool{}
		for _, v := range stack.Volumes {
			declared[v.Name] = true
		}
		for name, v := range have {
			if !declared[name] {
				_ = b.tombstone(sctx, v.Name)
			}
		}
		ops.AddMeta(ctx, "stack_old_commit", old.Stack.Commit)
		ops.AddMeta(ctx, "stack_new_commit", st.Commit)
	}
	if err := b.applyNft(sctx); err != nil {
		slog.Warn("firewall refresh after a stack switch failed", "err", err)
	}
	for _, p := range plan {
		healthy[p.Name] = true
	}
	var svcs []ops.StackServiceResult
	for _, n := range meta.Order {
		s := meta.Services[n]
		svcs = append(svcs, ops.StackServiceResult{Name: n, Instance: s.Instance, Digest: s.Digest, Healthy: healthy[n]})
	}
	return ops.DeployResult{Revision: revision, StartedAt: started.Format(time.RFC3339), FinishedAt: time.Now().UTC().Format(time.RFC3339),
		Outcome: "switched", Verified: true, ObservedFor: observed, Services: svcs}, nil
}

// stackOld is an instance of the stack that is being replaced: what is needed to put it back.
type stackOld struct {
	name, svc  string
	devs       map[string]any // the volume devices it gave up
	wasRunning bool
}

// restoreOlds puts the volumes back on the old instances and starts the ones that ran, in start order (olds is in stop order, the
// reverse). Best effort: used by the fallback and when stopping the old stack fails half way. A start that fails a check stays
// stopped (an operator decides), exactly like the fallback of a single service.
func (b *Backend) restoreOlds(ctx context.Context, cell, service string, olds []stackOld) {
	for i := len(olds) - 1; i >= 0; i-- {
		o := olds[i]
		if len(o.devs) > 0 {
			if err := b.updateInstance(ctx, o.name, func(_ map[string]string, dev map[string]any) {
				for k, d := range o.devs {
					dev[k] = d
				}
			}); err != nil {
				slog.Error("a volume could not be given back to the old stack instance", "cell", cell, "service", service, "err", err)
			}
		}
		if !o.wasRunning {
			continue
		}
		in, err := b.ownedInstance(ctx, cell, service, o.name)
		if err == nil {
			err = b.startInstance(ctx, in)
		}
		if err != nil {
			slog.Error("the old stack instance could not be started again", "cell", cell, "service", service, "err", err)
		}
	}
}

// patchVolumeSize raises or lowers the quota of a volume.
func (b *Backend) patchVolumeSize(ctx context.Context, name, size string) error {
	return b.do(ctx, "PATCH", b.volPath(name), map[string]any{"config": map[string]string{"size": size}}, nil)
}

// removeStackInstance stops and deletes an instance of a stack. Unlike a cell service it does NOT put its address into the
// cool-down: the address lives in the private network of the stack, the NIC filter binds it to the instance, and the routes are
// moved before the old instance goes (a long rest would exhaust the 29 addresses of a /27 after a few deploys).
func (b *Backend) removeStackInstance(ctx context.Context, name string) error {
	in, err := b.instanceAs(ctx, name, ops.CodeServiceNotFound, "gone")
	if err != nil {
		if oe, ok := err.(*ops.Error); ok && oe.Code == ops.CodeServiceNotFound {
			return nil
		}
		return err
	}
	if in.Config[keyKind] != kindService || in.Config[keyStack] == "" {
		return ops.Errorf(ops.CodeBackend, "refusing to delete an instance that is not a stack instance")
	}
	if in.Status != "Stopped" {
		if err := b.stopInstance(ctx, in); err != nil {
			return err
		}
	}
	return b.do(ctx, "DELETE", "/1.0/instances/"+pathEscape(name), nil, nil)
}

func parseStackAddr(s string) (netip.Addr, error) { return netip.ParseAddr(s) }
