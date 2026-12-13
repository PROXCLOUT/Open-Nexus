package incus

import (
	"bytes"
	"context"
	"fmt"
	"io"
	"log/slog"
	"net/http"
	"net/url"
	"os"
	"path"
	"regexp"
	"strconv"
	"strings"
	"sync"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/registry"
)

// Throw-away instances for the fetch and the build of a stack (ADR-0030 2.2, 4.2, measured in
// docs/security/messungen/2026-12-13-compose-spike-lauf3.txt A: kaniko builds under the full reduction of nexusd).
//
// One job = one OCI instance b-<opaque> from a pinned platform image, with the reduction of ADR-0028 (cap.keep, raw.seccomp,
// max_user_namespaces=0, lxc.no_new_privs; checkServiceInstance is the allowlist of the body), an isolated idmap, no nesting, no
// devices but root and one NIC, no volumes, no runtime secrets (the environment holds NX_* values nexusd made), a root disk quota and
// CPU/memory limits. Its NIC sits on its OWN network (n-<random>, kind buildnet, ipv4.nat=false, dnsmasq that answers only the egress
// names): the same machinery as the stack networks, so the firewall rules of the instance are the rules of an instance with a strict
// egress list (stacknft.go: only the listed destinations, port 25 never, nothing to cells, host, platform or other stacks). The
// instance, its network and its rules are removed on every way out of a job, error or not (close).
//
// Why a network per job and not nexusbr0 (ADR-0030 4.2 says nexusbr0 with port isolation): on nexusbr0 the DNS of the instance would
// be the shared dnsmasq that answers every name; the own network gives "DNS only for these names" without touching the cells'
// network. The host input rules for n-* (DHCP and DNS only) are the ones P1a already installs.

const (
	kindBuild    = "build"
	kindBuildNet = "buildnet"

	// jobStaleAfter: an instance of a job that nexusd lost track of (crash) is removed when it is older than this.
	jobStaleAfter = 3 * time.Hour
)

var buildInstName = regexp.MustCompile(`^b-` + ulidChars + `$`)

func isBuild(in instance) bool { return in.Config[keyKind] == kindBuild }

// jobFile is one thing pushed into the instance before it starts.
type jobFile struct {
	Path    string
	Content []byte
	Mode    string // "0400"
	Dir     bool
	Link    string // symlink target
}

type jobSpec struct {
	Label      string // "fetch" or "build" (logs only)
	StackID    string
	Cell       string
	Image      registry.Image
	Limits     ops.Limits
	Entrypoint string
	Env        map[string]string
	// System: a regular system container from a local image (git jobs, gitjob.go) instead of an OCI instance; Entrypoint and Env
	// do not apply, the caller execs its command after ready().
	System bool
	Egress []string
	Files  []jobFile
	// Populate, if set, runs after Files are pushed and before the start (the build context is streamed here, not held in memory).
	Populate func(ctx context.Context, j *job) error
}

// job is a running throw-away instance.
type job struct {
	b    *Backend
	Name string
	Net  string
	once sync.Once
	dirs map[string]bool // directories created in the instance
}

// jobGate bounds how many jobs run and wait at the same time (ADR-0030 4.2: one build per node; build.queue_full beyond the queue).
type jobGate struct {
	mu            sync.Mutex
	max, maxWait  int
	running, wait int
	queue         []chan struct{}
}

func newGate(max, maxWait int) *jobGate { return &jobGate{max: max, maxWait: maxWait} }

func (g *jobGate) acquire(ctx context.Context) (func(), error) {
	g.mu.Lock()
	if g.running < g.max {
		g.running++
		g.mu.Unlock()
		return g.release, nil
	}
	if g.wait >= g.maxWait {
		g.mu.Unlock()
		return nil, ops.Errorf(ops.CodeBuildQueueFull, "too many fetches or builds are running on this node (%d waiting)", g.maxWait)
	}
	g.wait++
	ch := make(chan struct{})
	g.queue = append(g.queue, ch)
	g.mu.Unlock()
	select {
	case <-ch:
		return g.release, nil
	case <-ctx.Done():
		g.mu.Lock()
		for i, c := range g.queue {
			if c == ch {
				g.queue = append(g.queue[:i], g.queue[i+1:]...)
				g.wait--
				g.mu.Unlock()
				return nil, ctx.Err()
			}
		}
		g.mu.Unlock()
		<-ch // the slot was handed over in the meantime: take it and give it back
		g.release()
		return nil, ctx.Err()
	}
}

func (g *jobGate) release() {
	g.mu.Lock()
	defer g.mu.Unlock()
	if len(g.queue) > 0 {
		ch := g.queue[0]
		g.queue = g.queue[1:]
		g.wait--
		close(ch) // the slot passes on
		return
	}
	g.running--
}

type jobState struct {
	once        sync.Once
	fetch, bld  *jobGate
	buildMu     sync.Mutex
	buildFlight map[string]*buildCall
	fresh       map[string]time.Time // build networks just made by this process
}

func (b *Backend) gates() (fetch, build *jobGate) {
	b.jobs.once.Do(func() {
		b.jobs.fetch = newGate(2, 4)
		b.jobs.bld = newGate(1, 2)
		b.jobs.buildFlight = map[string]*buildCall{}
	})
	return b.jobs.fetch, b.jobs.bld
}

// ---- networks ---------------------------------------------------------------------------------------------------------------------

// buildNets lists the networks nexusd made for jobs.
func (b *Backend) buildNets(ctx context.Context) ([]stackNet, error) {
	all, err := b.allNetworks(ctx)
	if err != nil {
		return nil, err
	}
	var out []stackNet
	for _, n := range all {
		if stackNetName.MatchString(n.Name) && n.Config[keyKind] == kindBuildNet && ops.ValidStackID(n.Config[keyStack]) == nil {
			out = append(out, n)
		}
	}
	return out, nil
}

func (b *Backend) deleteBuildNet(ctx context.Context, name string) error {
	var n stackNet
	if err := b.do(ctx, http.MethodGet, netPath(name), nil, &n); err != nil {
		if se, ok := err.(*statusError); ok && se.status == http.StatusNotFound {
			return nil
		}
		return err
	}
	if !stackNetName.MatchString(name) || n.Config[keyKind] != kindBuildNet {
		return ops.Errorf(ops.CodeBackend, "refusing to delete a network that is not a build network")
	}
	return b.do(ctx, http.MethodDelete, netPath(name), nil, nil)
}

// ---- the instance -----------------------------------------------------------------------------------------------------------------

var jobEnvName = regexp.MustCompile(`^NX_[A-Z0-9_]{1,40}$`)

// jobBody builds the instance of a job. Everything in it comes from the fixed reduction of ADR-0028, numbers, and the NX_* values
// nexusd validated; the body is checked against the same allowlist as a service instance.
func (b *Backend) jobBody(name string, s jobSpec, net stackNet, ip, fingerprint string) (map[string]any, error) {
	cfg := map[string]string{
		"limits.cpu":    strconv.Itoa(s.Limits.CPU),
		"limits.memory": fmt.Sprintf("%dMiB", s.Limits.MemoryMB),
		keyParent:       s.Cell, keyKind: kindBuild, keyStack: s.StackID, keyStackNet: net.Name,
		keyImage: s.Image.Ref.Registry + "/" + s.Image.Ref.Repo, keyDigest: s.Image.Ref.Digest, keyIP: ip,
		keyEgress: mustJSON(ops.Egress{Mode: "strict", Allow: nonNil(s.Egress)}),
	}
	for k, f := range serviceConfigFixed {
		cfg[k] = f()
	}
	if s.Cell == "" { // a probe fetch of a key rotation belongs to no cell
		delete(cfg, keyParent)
	}
	if s.Entrypoint != "" {
		cfg["oci.entrypoint"] = s.Entrypoint
	}
	for k, v := range s.Env {
		if !jobEnvName.MatchString(k) {
			return nil, ops.Errorf(ops.CodeBackend, "invalid job environment name")
		}
		cfg["environment."+k] = v
	}
	nic := map[string]string{"type": "nic", "network": net.Name, "name": "eth0", "ipv4.address": ip}
	for k, v := range nicFilters {
		nic[k] = v
	}
	devices := map[string]map[string]string{
		"root": {"type": "disk", "path": "/", "pool": b.Pool, "size": fmt.Sprintf("%dGiB", s.Limits.DiskGB)},
		"eth0": nic,
	}
	if err := b.checkServiceInstance(cfg, devices); err != nil {
		return nil, err
	}
	return map[string]any{
		"name": name, "type": "container", "start": false, "profiles": []string{},
		"source":  map[string]any{"type": "image", "fingerprint": fingerprint},
		"config":  cfg,
		"devices": devices,
	}, nil
}

// startJob creates the network and the instance, pushes the files and starts it. On any error everything made so far is removed.
func (b *Backend) startJob(ctx context.Context, s jobSpec, fingerprint string) (*job, error) {
	b.reapJobs(ctx)
	dns, err := renderDnsmasq(nil, egressDomains(s.Egress), b.StackDNS)
	if err != nil {
		return nil, ops.Errorf(ops.CodeArgsInvalid, "%v", err)
	}
	net, err := b.createNet(ctx, kindBuildNet, s.StackID, s.Cell, dns)
	if err != nil {
		return nil, err
	}
	j := &job{b: b, Net: net.Name}
	ip, err := allocStackIP(net.subnet(), map[string]bool{})
	if err != nil {
		j.close()
		return nil, err
	}
	j.Name = opaqueID("b")
	var body map[string]any
	if s.System {
		body, err = b.systemJobBody(j.Name, s, net, ip.String(), fingerprint)
	} else {
		body, err = b.jobBody(j.Name, s, net, ip.String(), fingerprint)
	}
	if err != nil {
		j.close()
		return nil, err
	}
	if err := b.do(ctx, http.MethodPost, "/1.0/instances", body, nil); err != nil {
		j.close()
		return nil, err
	}
	if err := j.push(ctx, s.Files); err != nil {
		j.close()
		return nil, err
	}
	if s.Populate != nil {
		if err := s.Populate(ctx, j); err != nil {
			j.close()
			return nil, err
		}
	}
	if err := b.applyNft(ctx); err != nil { // the rules exist before the instance can send a packet
		j.close()
		return nil, err
	}
	if err := b.stateAction(ctx, j.Name, "start"); err != nil {
		j.close()
		return nil, err
	}
	return j, nil
}

func (j *job) path(p string) string {
	return "/1.0/instances/" + url.PathEscape(j.Name) + "/files?path=" + url.QueryEscape(p)
}

// push creates directories and writes files; every path is absolute and clean (made by nexusd or checked by stackfetch.CleanName).
func (j *job) push(ctx context.Context, files []jobFile) error {
	for _, f := range files {
		if !path.IsAbs(f.Path) || path.Clean(f.Path) != f.Path || strings.ContainsRune(f.Path, 0) {
			return ops.Errorf(ops.CodeBackend, "invalid path for a job file")
		}
		hdr := map[string]string{"Content-Type": "application/octet-stream", "X-Incus-uid": "0", "X-Incus-gid": "0", "X-Incus-write": "overwrite"}
		var body io.Reader
		switch {
		case f.Dir:
			hdr["X-Incus-type"], hdr["X-Incus-mode"] = "directory", orMode(f.Mode, "0755")
			if j.dirs == nil {
				j.dirs = map[string]bool{}
			}
			j.dirs[f.Path] = true
		case f.Link != "":
			hdr["X-Incus-type"] = "symlink"
			body = strings.NewReader(f.Link)
		default:
			hdr["X-Incus-type"], hdr["X-Incus-mode"] = "file", orMode(f.Mode, "0644")
			body = bytes.NewReader(f.Content)
		}
		if _, err := j.b.request(ctx, http.MethodPost, j.path(f.Path), body, hdr); err != nil {
			return err
		}
	}
	return nil
}

func orMode(m, def string) string {
	if m == "" {
		return def
	}
	return m
}

// state reads the status of the instance ("Running", "Stopped", ...).
func (j *job) state(ctx context.Context) (string, error) {
	var in instance
	if err := j.b.do(ctx, http.MethodGet, "/1.0/instances/"+url.PathEscape(j.Name), nil, &in); err != nil {
		return "", err
	}
	return in.Status, nil
}

// Job outcomes of wait.
const (
	jobDone      = "stopped"
	jobTimeout   = "timeout"
	jobCancelled = "cancelled"
)

// wait polls until the instance has stopped (the entrypoint ended), the limit passes or the call ends.
func (j *job) wait(ctx context.Context, limit time.Duration) string {
	deadline := time.Now().Add(limit)
	poll := j.b.poll
	if poll <= 0 {
		poll = time.Second
	}
	for {
		st, err := j.state(ctx)
		if err == nil && st == "Stopped" {
			return jobDone
		}
		if ctx.Err() != nil {
			return jobCancelled
		}
		if time.Now().After(deadline) {
			return jobTimeout
		}
		select {
		case <-ctx.Done():
			return jobCancelled
		case <-time.After(poll):
		}
	}
}

// read returns a small file of the instance (at most max bytes).
func (j *job) read(ctx context.Context, p string, max int64) ([]byte, error) {
	return j.b.getRaw(ctx, j.path(p), max)
}

// readTo streams a file of the instance to dest and returns its size; more than max bytes is an error.
func (j *job) readTo(ctx context.Context, p, dest string, max int64) (int64, error) {
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, "http://incus"+j.path(p), nil)
	if err != nil {
		return 0, err
	}
	resp, err := j.b.http.Do(req)
	if err != nil {
		return 0, err
	}
	defer resp.Body.Close()
	if resp.StatusCode >= 400 {
		return 0, &statusError{resp.StatusCode, fmt.Sprintf("incus GET %s: %s", p, resp.Status)}
	}
	f, err := os.OpenFile(dest, os.O_WRONLY|os.O_CREATE|os.O_TRUNC, 0o600)
	if err != nil {
		return 0, err
	}
	n, err := io.Copy(f, io.LimitReader(resp.Body, max+1))
	if cerr := f.Close(); err == nil {
		err = cerr
	}
	if err != nil {
		return n, err
	}
	if n > max {
		return n, fmt.Errorf("%s is larger than %d bytes", p, max)
	}
	return n, nil
}

// console returns the tail of the console log (what the entrypoint printed), scrubbed.
func (j *job) console(ctx context.Context) string {
	data, err := j.b.getRaw(ctx, "/1.0/instances/"+url.PathEscape(j.Name)+"/console", 1<<20)
	if err != nil {
		return ""
	}
	return tail(data, 400)
}

// close removes the instance, its network and the firewall rules. Idempotent, runs on its own deadline.
func (j *job) close() {
	j.once.Do(func() {
		ctx, cancel := context.WithTimeout(context.Background(), cleanupTimeout)
		defer cancel()
		b := j.b
		if j.Name != "" {
			if err := b.do(ctx, http.MethodPut, "/1.0/instances/"+url.PathEscape(j.Name)+"/state", map[string]any{"action": "stop", "timeout": 30, "force": true}, nil); err != nil {
				if se, ok := err.(*statusError); !ok || (se.status != http.StatusNotFound && se.status != http.StatusBadRequest) {
					slog.Warn("a job instance could not be stopped", "instance", j.Name, "err", err)
				}
			}
			if err := b.do(ctx, http.MethodDelete, "/1.0/instances/"+url.PathEscape(j.Name), nil, nil); err != nil {
				if se, ok := err.(*statusError); !ok || se.status != http.StatusNotFound {
					slog.Error("a job instance could not be deleted", "instance", j.Name, "err", err)
				}
			}
		}
		if j.Net != "" {
			_ = b.applyNft(ctx) // the instance is gone: its rules go before the network does
			if err := b.deleteBuildNet(ctx, j.Net); err != nil {
				slog.Error("a build network could not be deleted", "network", j.Net, "err", err)
			}
		}
		_ = b.applyNft(ctx)
	})
}

// reapJobs removes job instances and networks that nexusd lost track of (a crash in the middle of a job): instances of kind build
// older than jobStaleAfter, and build networks without an instance. Best effort; it never touches anything that is not nexusd's.
func (b *Backend) reapJobs(ctx context.Context) {
	all, err := b.instances(ctx)
	if err != nil {
		return
	}
	cutoff := time.Now().Add(-jobStaleAfter)
	live := map[string]bool{}
	for _, in := range all {
		if !isBuild(in) || !buildInstName.MatchString(in.Name) {
			continue
		}
		if !in.CreatedAt.IsZero() && in.CreatedAt.Before(cutoff) {
			slog.Warn("removing a stale job instance", "instance", in.Name)
			_ = b.do(ctx, http.MethodPut, "/1.0/instances/"+url.PathEscape(in.Name)+"/state", map[string]any{"action": "stop", "timeout": 30, "force": true}, nil)
			_ = b.do(ctx, http.MethodDelete, "/1.0/instances/"+url.PathEscape(in.Name), nil, nil)
			continue
		}
		live[in.Config[keyStackNet]] = true
	}
	nets, err := b.buildNets(ctx)
	if err != nil {
		return
	}
	for _, n := range nets {
		if !live[n.Name] && !b.jobNetBusy(n.Name) {
			slog.Warn("removing a stale build network", "network", n.Name)
			_ = b.deleteBuildNet(ctx, n.Name)
		}
	}
}

// jobNetBusy: a network that a job of THIS process just created and has not yet put an instance on must survive a concurrent reap.
func (b *Backend) jobNetBusy(name string) bool {
	b.jobs.buildMu.Lock()
	defer b.jobs.buildMu.Unlock()
	return b.jobs.fresh[name].After(time.Now().Add(-2 * time.Minute))
}

func (b *Backend) markJobNet(name string) {
	b.jobs.buildMu.Lock()
	defer b.jobs.buildMu.Unlock()
	if b.jobs.fresh == nil {
		b.jobs.fresh = map[string]time.Time{}
	}
	b.jobs.fresh[name] = time.Now()
	for n, t := range b.jobs.fresh { // forget old marks
		if time.Since(t) > time.Hour {
			delete(b.jobs.fresh, n)
		}
	}
}

// createNet is createStackNet for any kind of nexusd network (stack or build).
func (b *Backend) createNet(ctx context.Context, kind, stackID, cell, rawDNS string) (stackNet, error) {
	n, err := b.createNetKind(ctx, kind, stackID, cell, rawDNS)
	if err == nil && kind == kindBuildNet {
		b.markJobNet(n.Name)
	}
	return n, err
}
