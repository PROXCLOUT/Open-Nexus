package incus

import (
	"context"
	"errors"
	"fmt"
	"log/slog"
	"net/http"
	"net/url"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/gitfetch"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/rootfile"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/stackapprove"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/stackfetch"
)

// Private git repositories of customer services (ADR-0031). The repository is read OUTSIDE the customer cell: a throw-away instance
// b-<opaque> on its own network with the egress list github.com:22 (and DNS for that name only) runs the fixed script of package
// gitfetch with the deploy key of the service pushed in as a 0400 file. The fetched tree (git archive, no .git) is then copied into
// the cell; the key never enters the cell and goes with the instance.
//
// The instance is a REGULAR SYSTEM CONTAINER made from a local image (the pinned Debian base plus git and openssh-client), not an
// OCI image: Debian's Incus 6.0.4 has no OCI support. The image is built once per node (gitFetchImage) in the same kind of
// throw-away instance with a strict egress list of the Debian mirrors, then pinned by fingerprint in incus-images.json.
// The network, firewall and cleanup machinery is that of the stack jobs (stackjob.go).

const (
	defaultGitTimeout = 5 * time.Minute
	gitImagePin       = "gitfetch"
	gitImageBuildMax  = 15 * time.Minute
)

// gitImageEgress are the package sources of the one-time image build (Debian's default sources.list of images:debian/13).
var gitImageEgress = []string{"deb.debian.org:80", "deb.debian.org:443", "security.debian.org:80", "security.debian.org:443"}

var gitImageMu sync.Mutex // one image build per node

func (b *Backend) gitTimeout() time.Duration {
	if b.GitFetchTimeout > 0 {
		return b.GitFetchTimeout
	}
	return defaultGitTimeout
}

// gitKeyStore is the store of the keys of the services of one cell: <GitKeysDir>/<cell>/<service>/deploy_key.
func (b *Backend) gitKeyStore(cell string) stackapprove.KeyStore {
	dir := b.GitKeysDir
	if dir == "" {
		dir = "/var/lib/opennexus/nexusd/gitkeys"
	}
	return stackapprove.KeyStore{Dir: filepath.Join(dir, cell), UID: b.StackKeys.UID, ValidID: ops.ValidService, Missing: gitKeyMissing}
}

func gitKeyMissing(service string) error {
	e := ops.Errorf(ops.CodeGitKeyMissing, "no deploy key for this service on this node")
	e.Params = map[string]any{"service": service}
	return e
}

func toGitKey(r ops.StackKeyResult, created bool) ops.GitKeyResult {
	return ops.GitKeyResult{PublicKey: r.PublicKey, Fingerprint: r.Fingerprint, Created: created}
}

// GitKeyCreate makes the deploy key of a service (the same key again when there is one).
func (b *Backend) GitKeyCreate(_ context.Context, a ops.GitKeyArgs) (ops.GitKeyResult, error) {
	ks := b.gitKeyStore(a.Cell)
	_, statErr := os.Lstat(stackapprove.KeyPath(ks.Dir, a.Service))
	r, err := ks.Create(a.Service)
	return toGitKey(r, statErr != nil && err == nil), err
}

// GitKeyRotate replaces the key at once: the old one is deleted, a new one made. Deploys fail with git.auth_failed until the new
// public key is added in GitHub (a rotation is what one does after a leak: the old key must not work on this node any more).
func (b *Backend) GitKeyRotate(_ context.Context, a ops.GitKeyArgs) (ops.GitKeyResult, error) {
	ks := b.gitKeyStore(a.Cell)
	if _, err := os.Lstat(filepath.Join(ks.Dir, a.Service)); err != nil {
		return ops.GitKeyResult{}, gitKeyMissing(a.Service)
	}
	if err := ks.Delete(a.Service); err != nil {
		return ops.GitKeyResult{}, err
	}
	r, err := ks.Create(a.Service)
	return toGitKey(r, err == nil), err
}

// GitKeyDelete removes the key (deleting what is not there is not an error).
func (b *Backend) GitKeyDelete(_ context.Context, a ops.GitKeyArgs) (ops.Empty, error) {
	return ops.Empty{}, b.gitKeyStore(a.Cell).Delete(a.Service)
}

// GitCheck lets the key of the service read the ref of the repository in the throw-away instance and answers the commit.
func (b *Backend) GitCheck(ctx context.Context, a ops.GitCheckArgs) (ops.GitCheckResult, error) {
	res, err := b.gitRun(ctx, gitReq{Cell: a.Cell, Service: a.Service, Repo: a.Git, Ref: a.Ref, Mode: gitfetch.ModeCheck})
	if err != nil {
		return ops.GitCheckResult{}, err
	}
	return ops.GitCheckResult{Commit: res.Commit}, nil
}

type gitReq struct {
	Cell, Service, Repo, Ref, Mode string
	MaxBytes                       int64
	Dest                           string // fetch mode: the archive is copied here (a file the caller removes)
}

func gitFailed(reason, format string, a ...any) error {
	e := ops.Errorf(ops.CodeGitFetchFailed, format, a...)
	e.Params = map[string]any{"reason": reason}
	return e
}

// gitRun runs one check or fetch. Whatever happens, the instance, its network and its rules are gone when it returns.
func (b *Backend) gitRun(ctx context.Context, r gitReq) (gitfetch.Result, error) {
	max := r.MaxBytes
	if max == 0 {
		max = gitfetch.DefaultMaxBytes
	}
	env, err := gitfetch.Params{Mode: r.Mode, Repo: r.Repo, Ref: r.Ref, MaxBytes: max}.Env()
	if err != nil {
		return gitfetch.Result{}, ops.Errorf(ops.CodeArgsInvalid, "%v", err)
	}
	ks := b.gitKeyStore(r.Cell)
	key, st, kerr := rootfile.Read(stackapprove.KeyPath(ks.Dir, r.Service), rootfile.Options{UID: ks.UID, Max: 16 << 10, Private: true})
	if st != rootfile.StateOK {
		if st == rootfile.StateMissing {
			return gitfetch.Result{}, gitKeyMissing(r.Service)
		}
		return gitfetch.Result{}, gitFailed("key_untrusted", "the deploy key file cannot be trusted: %v", kerr)
	}
	fetchGate, _ := b.gates()
	release, err := fetchGate.acquire(ctx)
	if err != nil {
		return gitfetch.Result{}, err
	}
	defer release()
	fp, err := b.gitFetchImage(ctx, r.Cell)
	if err != nil {
		return gitfetch.Result{}, err
	}
	j, err := b.startJob(ctx, jobSpec{Label: "git", StackID: opaqueID("st"), Cell: r.Cell, System: true,
		Limits: ops.Limits{CPU: 1, MemoryMB: 1024, DiskGB: diskGBFor(max)}, Egress: []string{stackfetch.Host + ":22"},
		Files: []jobFile{
			{Path: "/nexus", Dir: true, Mode: "0755"}, {Path: "/work", Dir: true, Mode: "0755"},
			{Path: gitfetch.ScriptPath, Content: []byte(gitfetch.Script), Mode: "0555"},
			{Path: gitfetch.KeyPath, Content: key, Mode: "0400"},
			{Path: gitfetch.KnownHostsPath, Content: []byte(stackfetch.KnownHosts()), Mode: "0444"},
		}}, fp)
	if err != nil {
		return gitfetch.Result{}, err
	}
	defer j.close()
	if err := j.ready(ctx, stackfetch.Host); err != nil {
		return gitfetch.Result{}, err
	}
	rctx, cancel := context.WithTimeout(ctx, b.gitTimeout())
	defer cancel()
	_, xerr := b.exec(rctx, j.Name, gitfetch.Entrypoint, execOpts{Env: env})
	if xerr != nil {
		if ctx.Err() != nil {
			return gitfetch.Result{}, ctx.Err()
		}
		if rctx.Err() != nil {
			e := ops.Errorf(ops.CodeGitTimeout, "the fetch did not finish within %s", b.gitTimeout())
			e.Params = map[string]any{"limitSeconds": int(b.gitTimeout().Seconds())}
			return gitfetch.Result{}, e
		}
		return gitfetch.Result{}, gitFailed("exec", "the fetch instance could not run the fetch step")
	}
	raw, err := j.read(ctx, gitfetch.ResultPath, 4096)
	if err != nil {
		return gitfetch.Result{}, gitFailed("no_result", "the fetch instance ended without a result")
	}
	res, err := gitfetch.ParseResult(raw)
	if err != nil {
		return gitfetch.Result{}, gitFailed("bad_result", "the fetch instance wrote an unusable result")
	}
	switch res.Status {
	case gitfetch.StatusOK:
	case gitfetch.StatusHostKey:
		slog.Warn("SECURITY: github.com did not present the pinned host key", "service", r.Service, "expected", stackfetch.HostFingerprint)
		ops.AddMeta(ctx, "git_host_key_mismatch", true)
		ops.AddMeta(ctx, "git_expected_fingerprint", stackfetch.HostFingerprint)
		e := ops.Errorf(ops.CodeGitHostKeyMismatch, "github.com did not present the host key this node has pinned")
		e.Params = map[string]any{"expected": stackfetch.HostFingerprint}
		return gitfetch.Result{}, e
	case gitfetch.StatusAuth:
		e := ops.Errorf(ops.CodeGitAuthFailed, "GitHub did not accept the deploy key of this service for the repository")
		e.Params = map[string]any{"hint": "add_deploy_key"}
		return gitfetch.Result{}, e
	case gitfetch.StatusNoRef:
		return gitfetch.Result{}, ops.Errorf(ops.CodeGitRefNotFound, "the repository has no such branch or tag")
	case gitfetch.StatusTooLarge:
		e := ops.Errorf(ops.CodeGitTooLarge, "the repository is larger than %d bytes", max)
		e.Params = map[string]any{"limit": max}
		return gitfetch.Result{}, e
	default:
		detail := ""
		if data, rerr := j.read(ctx, gitfetch.ErrPath, 8192); rerr == nil {
			detail = tail(data, 300)
		}
		slog.Warn("a private git fetch failed", "service", r.Service, "detail", detail)
		return gitfetch.Result{}, gitFailed("git", "git could not read the repository (network or GitHub unreachable)")
	}
	if r.Mode == gitfetch.ModeFetch {
		n, err := j.readTo(ctx, gitfetch.ArchivePath, r.Dest, max+(1<<20))
		if err != nil || n != res.Bytes {
			return gitfetch.Result{}, gitFailed("archive", "the archive of the checkout could not be read back")
		}
	}
	return res, nil
}

// fetchPrivate puts the commit of src.Ref into dir of the cell: fetched outside, copied in. No .git, no key in the cell.
func (b *Backend) fetchPrivate(ctx context.Context, cell, service, dir string, src ops.Source) error {
	work, err := b.workDir()
	if err != nil {
		return err
	}
	tmp, err := os.MkdirTemp(work, "git-")
	if err != nil {
		return err
	}
	defer os.RemoveAll(tmp)
	tarPath := filepath.Join(tmp, "src.tar")
	if _, err := b.gitRun(ctx, gitReq{Cell: cell, Service: service, Repo: src.Git, Ref: src.Ref, Mode: gitfetch.ModeFetch, Dest: tarPath}); err != nil {
		return err
	}
	asProj := execOpts{User: projectUID, Group: projectUID, Cwd: projectRoot}
	if _, err := b.run(ctx, cell, []string{"/usr/bin/mkdir", "-p", dir}, asProj); err != nil {
		return err
	}
	f, err := os.Open(tarPath)
	if err != nil {
		return err
	}
	defer f.Close()
	inCell := dir + "/.nexus-src.tar"
	hdr := map[string]string{"Content-Type": "application/octet-stream", "X-Incus-uid": fmt.Sprint(projectUID), "X-Incus-gid": fmt.Sprint(projectUID),
		"X-Incus-type": "file", "X-Incus-mode": "0600", "X-Incus-write": "overwrite"}
	p := "/1.0/instances/" + url.PathEscape(cell) + "/files?path=" + url.QueryEscape(inCell)
	if _, err := b.request(ctx, http.MethodPost, p, f, hdr); err != nil {
		return err
	}
	_, err = b.run(ctx, cell, []string{"/usr/bin/tar", "-xf", inCell, "-C", dir, "--no-same-owner", "--no-same-permissions"}, asProj)
	_, _ = b.exec(ctx, cell, []string{"/usr/bin/rm", "-f", "--", inCell}, asProj)
	return err
}

// ---- the instance -----------------------------------------------------------------------------------------------------------------

// systemJobBody is the body of a system-container job: the isolation of ADR-0028 that applies to a system container (isolated idmap,
// unprivileged, no nesting, no guest API, hard memory limit without swap, process limit, no autostart), one NIC on the job's own
// network, one root disk with a quota. The reduction of raw.lxc/raw.seccomp is the one of an OCI entrypoint and would stop systemd,
// so it is not set here; the instance has no secret but the one key of the one service and reaches nothing but github.com:22.
func (b *Backend) systemJobBody(name string, s jobSpec, net stackNet, ip, fingerprint string) (map[string]any, error) {
	cfg := map[string]string{
		"limits.cpu":    fmt.Sprint(s.Limits.CPU),
		"limits.memory": fmt.Sprintf("%dMiB", s.Limits.MemoryMB),
		keyParent:       s.Cell, keyKind: kindBuild, keyStack: s.StackID, keyStackNet: net.Name, keyIP: ip,
		keyEgress: mustJSON(ops.Egress{Mode: "strict", Allow: nonNil(s.Egress)}),
	}
	for k, f := range serviceConfigFixed {
		switch k {
		case "raw.lxc", "raw.seccomp":
			continue
		}
		cfg[k] = f()
	}
	if s.Cell == "" {
		delete(cfg, keyParent)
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

// ready waits until the system container answers an exec and resolves host (DHCP and DNS of its network are up).
func (j *job) ready(ctx context.Context, host string) error {
	poll := j.b.poll
	if poll <= 0 {
		poll = time.Second
	}
	ok := waitFor(ctx, 90*time.Second, poll, func() bool {
		r, err := j.b.exec(ctx, j.Name, []string{"/usr/bin/getent", "hosts", host}, execOpts{})
		return err == nil && r.Code == 0
	})
	if !ok {
		if ctx.Err() != nil {
			return ctx.Err()
		}
		return gitFailed("not_ready", "the fetch instance did not come up (network or name resolution)")
	}
	return nil
}

// ---- the image --------------------------------------------------------------------------------------------------------------------

// gitFetchImage returns the fingerprint of the local fetch image (base + git + openssh-client), building it on first use.
func (b *Backend) gitFetchImage(ctx context.Context, cell string) (string, error) {
	gitImageMu.Lock()
	defer gitImageMu.Unlock()
	pins := b.readPins()
	if p, ok := pins[gitImagePin]; ok {
		err := b.do(ctx, http.MethodGet, "/1.0/images/"+url.PathEscape(p.Fingerprint), nil, nil)
		if err == nil {
			return p.Fingerprint, nil
		}
		var se *statusError
		if !errors.As(err, &se) || se.status != http.StatusNotFound {
			return "", err
		}
	}
	base, err := b.baseImage(ctx, false)
	if err != nil {
		return "", err
	}
	bctx, cancel := context.WithTimeout(ctx, gitImageBuildMax)
	defer cancel()
	j, err := b.startJob(bctx, jobSpec{Label: "gitimage", StackID: opaqueID("st"), Cell: cell, System: true,
		Limits: ops.Limits{CPU: 1, MemoryMB: 1024, DiskGB: 4}, Egress: gitImageEgress}, base)
	if err != nil {
		return "", err
	}
	defer j.close()
	if err := j.ready(bctx, "deb.debian.org"); err != nil {
		return "", err
	}
	env := execOpts{Env: map[string]string{"DEBIAN_FRONTEND": "noninteractive"}}
	apt := []string{"/usr/bin/apt-get", "-o", "Acquire::Retries=3", "-o", "DPkg::Lock::Timeout=300"}
	for _, argv := range [][]string{
		append(append([]string{}, apt...), "update", "-q"),
		append(append(append([]string{}, apt...), "install", "-y", "-q", "--no-install-recommends"), gitfetch.Packages...),
		append(append([]string{}, apt...), "clean"),
	} {
		if _, err := b.run(bctx, j.Name, argv, env); err != nil {
			return "", gitFailed("image_build", "the fetch image could not be built: %v", err)
		}
	}
	if err := b.do(bctx, http.MethodPut, "/1.0/instances/"+url.PathEscape(j.Name)+"/state", map[string]any{"action": "stop", "timeout": 60, "force": true}, nil); err != nil {
		return "", err
	}
	var meta struct {
		Fingerprint string `json:"fingerprint"`
	}
	body := map[string]any{
		"source":      map[string]any{"type": "instance", "name": j.Name},
		"properties":  map[string]string{"description": "OpenNexus git fetch image (Debian + git + openssh-client)"},
		"auto_update": false, "public": false,
	}
	if err := b.do(bctx, http.MethodPost, "/1.0/images", body, &meta); err != nil {
		return "", fmt.Errorf("publishing the fetch image: %w", err)
	}
	if len(meta.Fingerprint) < 12 || strings.ContainsAny(meta.Fingerprint, "/ ") {
		return "", ops.Errorf(ops.CodeBackend, "publishing the fetch image returned no fingerprint")
	}
	if err := b.pinImage(gitImagePin, meta.Fingerprint); err != nil {
		return "", err
	}
	slog.Info("git fetch image built", "fingerprint", meta.Fingerprint)
	return meta.Fingerprint, nil
}
