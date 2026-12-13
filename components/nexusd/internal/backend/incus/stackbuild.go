package incus

import (
	"bytes"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"fmt"
	"io"
	"log/slog"
	"net/http"
	"os"
	"path"
	"path/filepath"
	"regexp"
	"sort"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/registry"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/rootfile"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/stackfetch"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/stackregistry"
)

// Fetch and build of a stack in throw-away instances (ADR-0030 2.2, 2.3, 4.2). The platform images are configured by the operator
// (--stack-fetch-image, --stack-build-image, each "registry/repo@sha256:<digest>") and must be on the approved-images list like every
// other image: nexusd pins them by digest and checks that approval before it creates an instance. There is no image that ships with
// the release (a release cannot contain an OCI image that Incus pulls without a registry); the contract documents what each image
// must contain.

const (
	defaultFetchTimeout = 10 * time.Minute
	defaultBuildTimeout = 20 * time.Minute // ADR-0030 4.3
	maxBuildTimeout     = 60 * time.Minute
)

// DefaultBuildLimits are the limits of a build (ADR-0030 4.3): 2 GB, 2 CPUs, 20 GB.
var DefaultBuildLimits = ops.Limits{CPU: 2, MemoryMB: 2048, DiskGB: 20}

// jobSource is the Incus implementation of StackSource and StackBuilder.
type jobSource struct{ b *Backend }

// stackSource returns the configured source: an injected one (tests), or the throw-away fetch instance when its image is set.
func (b *Backend) stackSource() StackSource {
	if b.StackSource != nil {
		return b.StackSource
	}
	if b.StackFetchImage != "" {
		return jobSource{b}
	}
	return nil
}

func (b *Backend) stackBuilder() StackBuilder {
	if b.StackBuilder != nil {
		return b.StackBuilder
	}
	if b.StackBuildImage != "" && b.StackRegistry != nil && b.StackRegistryAddr != "" {
		return jobSource{b}
	}
	return nil
}

func (b *Backend) fetchTimeout() time.Duration {
	if b.StackFetchTimeout > 0 {
		return b.StackFetchTimeout
	}
	return defaultFetchTimeout
}

func (b *Backend) buildTimeout() time.Duration {
	if b.StackBuildTimeout > 0 {
		if b.StackBuildTimeout > maxBuildTimeout {
			return maxBuildTimeout
		}
		return b.StackBuildTimeout
	}
	return defaultBuildTimeout
}

func (b *Backend) buildLimits() ops.Limits {
	if b.StackBuildLimits.CPU > 0 {
		return b.StackBuildLimits
	}
	return DefaultBuildLimits
}

func (b *Backend) workDir() (string, error) {
	d := filepath.Join(b.NodeDir, "stack-work")
	if err := os.MkdirAll(d, 0o700); err != nil {
		return "", err
	}
	// leftovers of a crash (a build never runs longer than the maximum)
	if ents, err := os.ReadDir(d); err == nil {
		for _, e := range ents {
			if fi, err := e.Info(); err == nil && time.Since(fi.ModTime()) > 2*maxBuildTimeout {
				_ = os.RemoveAll(filepath.Join(d, e.Name()))
			}
		}
	}
	return d, nil
}

// platformImage resolves a configured "registry/repo@sha256:<digest>" and makes sure Incus has it. The approval of the image is
// checked by ensureImage (image.not_approved with the command the operator needs).
func (b *Backend) platformImage(ctx context.Context, ref, what string) (registry.Image, string, error) {
	name, digest, ok := strings.Cut(ref, "@")
	if !ok || !stackregistry.ValidDigest(digest) {
		return registry.Image{}, "", ops.Errorf(ops.CodeImageUnpinned, "the %s image of stacks must be pinned by digest (registry/repo@sha256:...)", what)
	}
	r, err := ops.ParseImage(name, "", digest)
	if err != nil {
		return registry.Image{}, "", err
	}
	if !ops.RegistryAllowed(r.Registry, b.registries()) {
		return registry.Image{}, "", ops.Errorf(ops.CodeImageRegistryForbidden, "registry %q is not on the allowlist", r.Registry)
	}
	img, err := b.resolver().Resolve(ctx, r)
	if err != nil {
		return registry.Image{}, "", err
	}
	if img.Ref.Digest != digest {
		return registry.Image{}, "", ops.Errorf(ops.CodeImageDigestMismatch, "the registry answered with another digest for the %s image", what)
	}
	fp, err := b.ensureImage(ctx, img)
	if err != nil {
		return registry.Image{}, "", err
	}
	return img, fp, nil
}

var commitRe = regexp.MustCompile(`^[0-9a-f]{40}$`)

func fetchFailed(reason, format string, a ...any) error {
	e := ops.Errorf(ops.CodeStackFetchFailed, format, a...)
	e.Params = map[string]any{"reason": reason}
	return e
}

// diskGBFor sizes the root quota of a fetch instance: the repository, its archive and the checkout, plus headroom.
func diskGBFor(max int64) int {
	gb := int((3*max + (256 << 20) + (1 << 30) - 1) >> 30)
	if gb < 2 {
		gb = 2
	}
	return gb
}

// Fetch implements StackSource: fetch the commit in a throw-away instance, read the compose file from its archive.
func (s jobSource) Fetch(ctx context.Context, req StackFetch) (StackRevision, error) {
	b := s.b
	ref, commit := req.Ref, req.Commit
	if commitRe.MatchString(ref) { // the approved rule is a commit: there is no ref to follow
		if commit != "" && commit != ref {
			e := ops.Errorf(ops.CodeStackRefNotAllowed, "the commit is not the one the ref names")
			e.Params = map[string]any{"stackId": req.StackID, "ref": ref}
			return StackRevision{}, e
		}
		commit, ref = ref, ""
	}
	max := req.MaxBytes
	if max == 0 {
		max = stackfetch.DefaultMaxBytes
	}
	p := stackfetch.Params{Repo: req.Repo, Ref: ref, Commit: commit, MaxBytes: max, Signed: req.SignersPath != ""}
	env, err := p.Env()
	if err != nil {
		return StackRevision{}, ops.Errorf(ops.CodeArgsInvalid, "%v", err)
	}
	ks := b.keyStore()
	key, st, kerr := rootfile.Read(req.KeyPath, rootfile.Options{UID: ks.UID, Max: 16 << 10, Private: true})
	if st != rootfile.StateOK {
		if st == rootfile.StateMissing {
			e := ops.Errorf(ops.CodeStackKeyMissing, "no deploy key for %s on this node", req.StackID)
			e.Params = map[string]any{"stackId": req.StackID}
			return StackRevision{}, e
		}
		return StackRevision{}, fetchFailed("key_untrusted", "the deploy key file cannot be trusted: %v", kerr)
	}
	files := []jobFile{
		{Path: "/nexus", Dir: true, Mode: "0755"}, {Path: "/work", Dir: true, Mode: "0755"},
		{Path: stackfetch.ScriptPath, Content: []byte(stackfetch.Script), Mode: "0555"},
		{Path: stackfetch.KeyPath, Content: key, Mode: "0400"},
		{Path: stackfetch.KnownHostsPath, Content: []byte(stackfetch.KnownHosts()), Mode: "0444"},
	}
	if req.SignersPath != "" {
		signers, st, serr := rootfile.Read(req.SignersPath, rootfile.Options{UID: ks.UID, Max: 1 << 20})
		if st != rootfile.StateOK {
			return StackRevision{}, ops.Errorf(ops.CodeStackCommitUnsigned, "the signers file of the approval cannot be used (%s: %v): no commit counts as signed", st, serr)
		}
		files = append(files, jobFile{Path: stackfetch.SignersPath, Content: signers, Mode: "0444"})
	}
	work, err := b.workDir()
	if err != nil {
		return StackRevision{}, err
	}
	fetchGate, _ := b.gates()
	release, err := fetchGate.acquire(ctx)
	if err != nil {
		return StackRevision{}, err
	}
	defer release()
	img, fp, err := b.platformImage(ctx, b.StackFetchImage, "fetch")
	if err != nil {
		return StackRevision{}, err
	}
	j, err := b.startJob(ctx, jobSpec{Label: "fetch", StackID: req.StackID, Cell: req.Cell, Image: img,
		Limits: ops.Limits{CPU: 1, MemoryMB: 1024, DiskGB: diskGBFor(max)}, Entrypoint: stackfetch.Entrypoint, Env: env,
		Egress: []string{stackfetch.Host + ":22"}, Files: files}, fp)
	if err != nil {
		return StackRevision{}, err
	}
	defer j.close()
	switch j.wait(ctx, b.fetchTimeout()) {
	case jobCancelled:
		return StackRevision{}, ctx.Err()
	case jobTimeout:
		return StackRevision{}, fetchFailed("timeout", "the fetch did not finish within %s", b.fetchTimeout())
	}
	raw, err := j.read(ctx, stackfetch.ResultPath, 4096)
	if err != nil {
		return StackRevision{}, fetchFailed("no_result", "the fetch instance ended without a result: %s", j.console(ctx))
	}
	res, err := stackfetch.ParseResult(raw)
	if err != nil {
		return StackRevision{}, fetchFailed("bad_result", "the fetch instance wrote an unusable result")
	}
	switch res.Status {
	case stackfetch.StatusOK:
	case stackfetch.StatusHostKey:
		slog.Warn("SECURITY: github.com did not present the pinned host key", "stack", req.StackID, "expected", stackfetch.HostFingerprint)
		ops.AddMeta(ctx, "stack_host_key_mismatch", true)
		ops.AddMeta(ctx, "stack_expected_fingerprint", stackfetch.HostFingerprint)
		e := ops.Errorf(ops.CodeStackHostKeyMismatch, "github.com did not present the host key this node has pinned")
		e.Params = map[string]any{"stackId": req.StackID, "expected": stackfetch.HostFingerprint}
		return StackRevision{}, e
	case stackfetch.StatusTooLarge:
		e := ops.Errorf(ops.CodeStackFetchTooLarge, "the revision is larger than %d bytes", max)
		e.Params = map[string]any{"limit": max}
		return StackRevision{}, e
	case stackfetch.StatusUnsigned:
		e := ops.Errorf(ops.CodeStackCommitUnsigned, "the commit has no valid signature from the signers of the approval")
		e.Params = map[string]any{"stackId": req.StackID}
		return StackRevision{}, e
	case stackfetch.StatusUnreachable:
		e := ops.Errorf(ops.CodeStackRefNotAllowed, "the commit is not reachable from the ref %s", req.Ref)
		e.Params = map[string]any{"stackId": req.StackID, "ref": req.Ref, "reason": "unreachable"}
		return StackRevision{}, e
	default:
		detail := ""
		if data, err := j.read(ctx, stackfetch.ErrPath, 8192); err == nil {
			detail = ": " + tail(data, 300)
		}
		return StackRevision{}, fetchFailed("git", "git could not fetch the revision (is the deploy key added in GitHub, read only?)%s", detail)
	}
	if commit != "" && res.Commit != commit {
		return StackRevision{}, fetchFailed("commit_mismatch", "the fetch returned another commit than the one asked for")
	}
	dir, err := os.MkdirTemp(work, "tree-")
	if err != nil {
		return StackRevision{}, err
	}
	tarPath := filepath.Join(dir, "src.tar")
	n, err := j.readTo(ctx, stackfetch.ArchivePath, tarPath, max+(1<<20))
	if err != nil || n != res.Bytes {
		_ = os.RemoveAll(dir)
		return StackRevision{}, fetchFailed("archive", "the archive of the revision could not be read back")
	}
	name, content, roots, err := stackfetch.ReadCompose(tarPath)
	if err != nil {
		_ = os.RemoveAll(dir)
		return StackRevision{}, fetchFailed("no_compose_file", "%v", err)
	}
	return StackRevision{Commit: res.Commit, Compose: content, ComposeName: name, RootFiles: roots, Tree: NewSourceTree(dir, tarPath)}, nil
}

// ---- build ----------------------------------------------------------------------------------------------------------------------

// defaultPackageHosts are the package sources a build may reach unless the stack says more (ADR-0030 4.2).
var defaultPackageHosts = []string{"deb.debian.org", "security.debian.org", "dl-cdn.alpinelinux.org", "registry.npmjs.org", "pypi.org", "files.pythonhosted.org", "proxy.golang.org"}

// registryHosts are the names behind each allowlisted registry (API, token service, blob storage). PROVISIONAL: measured per host.
var registryHosts = map[string][]string{
	"docker.io":           {"registry-1.docker.io", "auth.docker.io", "production.cloudflare.docker.com"},
	"ghcr.io":             {"ghcr.io", "pkg-containers.githubusercontent.com"},
	"quay.io":             {"quay.io", "cdn.quay.io", "cdn01.quay.io", "cdn02.quay.io", "cdn03.quay.io"},
	"registry.gitlab.com": {"registry.gitlab.com", "gitlab.com"},
}

// internalName: names that never leave the machine or the provider's network, whatever they resolve to.
func internalName(h string) bool {
	h = strings.ToLower(strings.TrimSuffix(h, "."))
	for _, suf := range []string{".internal", ".local", ".localhost", ".lan", ".home.arpa", ".svc"} {
		if strings.HasSuffix(h, suf) {
			return true
		}
	}
	return h == "localhost" || !strings.Contains(h, ".")
}

// buildEgress is the egress list of a build instance: the allowlisted registries (base images, https), the default and the stack's
// package hosts (http and https). Never an internal network, the panel, nexusd or a metadata service: ForbiddenEgressHost and the
// firewall (parseAllow) refuse those anyway.
func (b *Backend) buildEgress(stackHosts []string) []string {
	var out []string
	add := func(host string, ports ...string) {
		if ops.ForbiddenEgressHost(host) || internalName(host) {
			return
		}
		for _, p := range ports {
			out = append(out, host+":"+p)
		}
	}
	for _, r := range b.registries() {
		for _, h := range registryHosts[r] {
			add(h, "443")
		}
	}
	for _, h := range append(append([]string{}, defaultPackageHosts...), stackHosts...) {
		add(h, "80", "443")
	}
	sort.Strings(out)
	uniq := out[:0]
	for i, e := range out {
		if i == 0 || e != out[i-1] {
			uniq = append(uniq, e)
		}
	}
	return uniq
}

// Paths in the build instance.
const (
	buildCtxDir  = "/workspace/ctx"
	buildOutTar  = "/workspace/out.tar"
	builderEntry = "/kaniko/executor"
)

// kanikoArgv is the whole command of the build instance. The context is the directory nexusd filled, the Dockerfile and the build
// args come from the compose model only (no secrets: the model has none), the output is a docker-format archive in the instance.
// Measured: this vector with kaniko v1.29.3 under the full reduction (docs/security/messungen/2026-12-13-compose-spike-lauf3.txt A).
func kanikoArgv(b stackBuildSpec) []string {
	argv := []string{builderEntry, "--context", "dir://" + buildCtxDir, "--dockerfile", path.Join(buildCtxDir, b.Dockerfile),
		"--no-push", "--tar-path", buildOutTar, "--destination", "opennexus/build:1"}
	keys := make([]string, 0, len(b.Args))
	for k := range b.Args {
		keys = append(keys, k)
	}
	sort.Strings(keys)
	for _, k := range keys {
		argv = append(argv, "--build-arg", k+"="+b.Args[k])
	}
	if b.Target != "" {
		argv = append(argv, "--target", b.Target)
	}
	return argv
}

type stackBuildSpec struct {
	Context, Dockerfile, Target string
	Args                        map[string]string
}

// buildKey identifies a build by everything that decides its result: a repeated deploy of the same commit finds the finished image.
func buildKey(req StackBuild, builder string) string {
	h := sha256.New()
	fmt.Fprintf(h, "v1\n%s\n%s\n%s\n%s\n%s\n%s\n%s\n", req.StackID, req.Service, req.Commit, req.Build.Context, req.Build.Dockerfile, req.Build.Target, builder)
	keys := make([]string, 0, len(req.Build.Args))
	for k := range req.Build.Args {
		keys = append(keys, k)
	}
	sort.Strings(keys)
	for _, k := range keys {
		fmt.Fprintf(h, "%s=%s\n", k, req.Build.Args[k])
	}
	return hex.EncodeToString(h.Sum(nil))
}

type buildCall struct {
	done chan struct{}
	img  registry.Image
	err  error
}

// builtImage describes a stored image as the registry client would: it comes from the node's own registry.
func (b *Backend) builtImage(im stackregistry.Image) (registry.Image, error) {
	d, err := b.StackRegistry.Describe(im.Digest)
	if err != nil {
		return registry.Image{}, err
	}
	return registry.Image{Ref: ops.ImageRef{Registry: b.StackRegistryAddr, Repo: im.Repo, Digest: im.Digest}, OS: d.Config.OS, Arch: d.Config.Arch,
		Entrypoint: d.Config.Entrypoint, Cmd: d.Config.Cmd, User: d.Config.User, ExposedPorts: d.Config.ExposedPorts, Volumes: d.Config.Volumes,
		Compressed: d.Compressed, Layers: d.Layers}, nil
}

// Build implements StackBuilder. The build runs DETACHED from the call (like a pull, BC-03): a call lasts at most 140 s, a build up
// to 20 minutes. When the call ends first it answers backend.error with params.reason "build_running"; the build goes on, a repeated
// workload.deploy joins it or finds the finished image (the store is keyed by the build inputs).
func (s jobSource) Build(ctx context.Context, req StackBuild) (registry.Image, error) {
	b := s.b
	if b.StackRegistry == nil || b.StackBuildImage == "" {
		return registry.Image{}, notYet("build", "building an image from the repository (build:)")
	}
	_, digest, _ := strings.Cut(b.StackBuildImage, "@")
	key := buildKey(req, digest)
	if im, ok := b.StackRegistry.FindBuild(req.StackID, req.Service, key); ok {
		return b.builtImage(im)
	}
	b.gates()
	b.jobs.buildMu.Lock()
	c := b.jobs.buildFlight[key]
	if c == nil {
		c = &buildCall{done: make(chan struct{})}
		b.jobs.buildFlight[key] = c
		req.Tree.Retain()
		base := context.WithoutCancel(ctx)
		go func() {
			bctx, cancel := context.WithTimeout(base, b.buildTimeout()+10*time.Minute)
			defer cancel()
			c.img, c.err = b.runBuild(bctx, req, key)
			if c.err != nil {
				slog.Warn("stack build failed", "stack", req.StackID, "service", req.Service, "err", c.err)
			}
			b.jobs.buildMu.Lock()
			delete(b.jobs.buildFlight, key)
			b.jobs.buildMu.Unlock()
			close(c.done)
			req.Tree.Release()
		}()
	}
	b.jobs.buildMu.Unlock()
	select {
	case <-c.done:
		return c.img, c.err
	case <-ctx.Done():
		e := ops.Errorf(ops.CodeBackend, "the build of %q goes on in the background (up to %s): repeat workload.deploy", req.Service, b.buildTimeout())
		e.Params = map[string]any{"reason": "build_running", "service": req.Service}
		return registry.Image{}, e
	}
}

func buildFailed(service, reason, format string, a ...any) error {
	e := ops.Errorf(ops.CodeBuildFailed, format, a...)
	e.Params = map[string]any{"service": service, "reason": reason}
	return e
}

// oomHint: what the console of an instance whose process was killed for memory looks like. PROVISIONAL: the signature is a guess until
// the operator's measurement (how Incus 7.0.2 reports the kill of an OCI entrypoint).
func oomHint(console string) bool {
	c := strings.ToLower(console)
	return strings.Contains(c, "out of memory") || strings.Contains(c, "oom") || strings.Contains(c, "signal: killed") || strings.Contains(c, "killed")
}

func (b *Backend) runBuild(ctx context.Context, req StackBuild, key string) (registry.Image, error) {
	_, gate := b.gates()
	release, err := gate.acquire(ctx)
	if err != nil {
		return registry.Image{}, err
	}
	defer release()
	if im, ok := b.StackRegistry.FindBuild(req.StackID, req.Service, key); ok { // another call finished it while this one waited
		return b.builtImage(im)
	}
	work, err := b.workDir()
	if err != nil {
		return registry.Image{}, err
	}
	img, fp, err := b.platformImage(ctx, b.StackBuildImage, "build")
	if err != nil {
		return registry.Image{}, err
	}
	spec := stackBuildSpec{Context: req.Build.Context, Dockerfile: req.Build.Dockerfile, Target: req.Build.Target, Args: req.Build.Args}
	entry, err := entrypointString(kanikoArgv(spec), "build")
	if err != nil {
		return registry.Image{}, err
	}
	lim := b.buildLimits()
	seenDockerfile := false
	js := jobSpec{Label: "build", StackID: req.StackID, Cell: req.Cell, Image: img, Limits: lim, Entrypoint: entry,
		Egress: b.buildEgress(req.Hosts), Files: []jobFile{{Path: "/workspace", Dir: true, Mode: "0755"}, {Path: buildCtxDir, Dir: true, Mode: "0755"}}}
	js.Populate = func(ctx context.Context, j *job) error {
		df, err := stackfetch.CleanName(req.Build.Dockerfile)
		if err != nil || df == "" {
			return buildFailed(req.Service, "dockerfile", "the Dockerfile path is not usable")
		}
		_, err = stackfetch.Walk(req.Tree.Path, req.Build.Context, stackfetch.MaxBytes, func(e stackfetch.Entry, r io.Reader) error {
			if e.Name == df && e.Kind == stackfetch.KindFile {
				seenDockerfile = true
			}
			return j.pushEntry(ctx, buildCtxDir, e, r)
		})
		if err != nil {
			return buildFailed(req.Service, "context", "the build context could not be copied into the build instance: %v", err)
		}
		if !seenDockerfile {
			return buildFailed(req.Service, "dockerfile_missing", "the Dockerfile %q is not in the build context", req.Build.Dockerfile)
		}
		return nil
	}
	j, err := b.startJob(ctx, js, fp)
	if err != nil {
		return registry.Image{}, err
	}
	defer j.close()
	started := time.Now()
	switch j.wait(ctx, b.buildTimeout()) {
	case jobTimeout, jobCancelled:
		e := ops.Errorf(ops.CodeBuildTimeout, "the build of %q ran longer than %s", req.Service, b.buildTimeout())
		e.Params = map[string]any{"service": req.Service, "limitSeconds": int(b.buildTimeout().Seconds())}
		return registry.Image{}, e
	}
	dir, err := os.MkdirTemp(work, "build-")
	if err != nil {
		return registry.Image{}, err
	}
	defer os.RemoveAll(dir)
	out := filepath.Join(dir, "out.tar")
	maxTar := stackregistry.DefaultLimits.MaxUnpacked + (1 << 30)
	if _, err := j.readTo(ctx, buildOutTar, out, maxTar); err != nil {
		if se, ok := err.(*statusError); ok && se.status == http.StatusNotFound { // the builder ended without writing an archive
			con := j.console(ctx)
			if oomHint(con) {
				e := ops.Errorf(ops.CodeBuildOOM, "the build of %q ran out of memory (limit %d MiB)", req.Service, lim.MemoryMB)
				e.Params = map[string]any{"service": req.Service, "limitMB": lim.MemoryMB}
				return registry.Image{}, e
			}
			return registry.Image{}, buildFailed(req.Service, "builder", "the build of %q failed: %s", req.Service, con)
		}
		var oe *ops.Error
		if asOps(err, &oe) {
			return registry.Image{}, err
		}
		e := ops.Errorf(ops.CodeImageTooLarge, "the build output of %q is larger than the limit", req.Service)
		e.Params = map[string]any{"reason": "unpacked", "service": req.Service}
		return registry.Image{}, e
	}
	conv, err := b.StackRegistry.ImportDockerArchive(out, stackregistry.DefaultLimits)
	if err != nil {
		return registry.Image{}, err
	}
	rec := stackregistry.Image{Stack: req.StackID, Service: req.Service, Commit: req.Commit, Repo: stackregistry.RepoName(req.StackID, req.Service),
		Digest: conv.Digest, Key: key, Blobs: conv.Blobs, Size: conv.Compressed, Unpacked: conv.Unpacked}
	if err := b.StackRegistry.Add(rec); err != nil {
		return registry.Image{}, err
	}
	slog.Info("stack image built", "stack", req.StackID, "service", req.Service, "digest", conv.Digest, "seconds", int(time.Since(started).Seconds()))
	return b.builtImage(rec)
}

func asOps(err error, target **ops.Error) bool {
	oe, ok := err.(*ops.Error)
	if ok {
		*target = oe
	}
	return ok
}

// pushEntry writes one entry of the build context below root: parents first, small files from memory, large ones streamed.
func (j *job) pushEntry(ctx context.Context, root string, e stackfetch.Entry, r io.Reader) error {
	p := root
	if e.Name != "" {
		p = path.Join(root, e.Name)
	}
	if j.dirs == nil {
		j.dirs = map[string]bool{}
	}
	mk := func(dir string) error {
		var chain []string
		for d := dir; d != "/" && d != "." && !j.dirs[d]; d = path.Dir(d) {
			chain = append(chain, d)
		}
		for i := len(chain) - 1; i >= 0; i-- {
			if err := j.push(ctx, []jobFile{{Path: chain[i], Dir: true, Mode: "0755"}}); err != nil {
				return err
			}
			j.dirs[chain[i]] = true
		}
		return nil
	}
	switch e.Kind {
	case stackfetch.KindDir:
		return mk(p)
	case stackfetch.KindSymlink:
		if err := mk(path.Dir(p)); err != nil {
			return err
		}
		return j.push(ctx, []jobFile{{Path: p, Link: e.Target}})
	}
	if err := mk(path.Dir(p)); err != nil {
		return err
	}
	if e.Size > 4<<20 { // streamed (chunked) instead of held in memory
		hdr := map[string]string{"Content-Type": "application/octet-stream", "X-Incus-uid": "0", "X-Incus-gid": "0", "X-Incus-write": "overwrite",
			"X-Incus-type": "file", "X-Incus-mode": fmt.Sprintf("%04o", e.Mode)}
		_, err := j.b.request(ctx, http.MethodPost, j.path(p), io.LimitReader(r, e.Size), hdr)
		return err
	}
	data, err := io.ReadAll(io.LimitReader(r, e.Size))
	if err != nil {
		return err
	}
	return j.push(ctx, []jobFile{{Path: p, Content: bytes.Clone(data), Mode: fmt.Sprintf("%04o", e.Mode)}})
}
