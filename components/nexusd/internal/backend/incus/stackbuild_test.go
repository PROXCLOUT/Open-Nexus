package incus

import (
	"archive/tar"
	"bytes"
	"compress/gzip"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"io"
	"net/netip"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/compose"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/hostexec"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/stackapprove"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/stackfetch"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/stackregistry"
)

// Fetch and build in throw-away instances (ADR-0030 2.2, 4.2), mock-tested: the mock plays the instance (m.onStart writes the files
// the real script or kaniko would write and stops the instance). Nothing here ran against a real Incus (auf echtem Host ungetestet).

const (
	tFetchRef = "docker.io/alpine/git"
	tBuildRef = "ghcr.io/osscontainertools/kaniko"
	tRegAddr  = "127.0.0.1:5810"
)

func tFetchImage() string { return tFetchRef + "@" + tDigest("alpine/git") }
func tBuildImage() string { return tBuildRef + "@" + tDigest("osscontainertools/kaniko") }

// jobEnvSetup is stackEnvSetup with the real Incus-backed fetch (no injected source), both platform images approved and github.com
// resolvable for the firewall.
func jobEnvSetup(t *testing.T) (*mockIncus, *Backend, *hostexec.Fake) {
	t.Helper()
	m, b, _ := stackEnvSetup(t)
	b.StackSource = nil
	b.StackFetchImage, b.StackBuildImage = tFetchImage(), tBuildImage()
	setApproved(t, b, "postgres@"+tDigest("postgres"), "redis@"+tDigest("redis"), "nginx@"+tDigest("nginx"),
		tFetchRef+"@"+tDigest("alpine/git"), tBuildRef+"@"+tDigest("osscontainertools/kaniko"))
	b.lookup = func(_ context.Context, host string) ([]netip.Addr, error) {
		switch host {
		case "github.com":
			return []netip.Addr{netip.MustParseAddr("140.82.112.3")}, nil
		case "api.example.com":
			return []netip.Addr{netip.MustParseAddr("203.0.113.7")}, nil
		case "deb.debian.org":
			return []netip.Addr{netip.MustParseAddr("199.232.190.132")}, nil
		}
		return nil, fmt.Errorf("no such host")
	}
	return m, b, freshFake(b)
}

func repoTar(files map[string]string) []byte {
	var buf bytes.Buffer
	tw := tar.NewWriter(&buf)
	names := make([]string, 0, len(files))
	for n := range files {
		names = append(names, n)
	}
	sortStrings(names)
	for _, n := range names {
		_ = tw.WriteHeader(&tar.Header{Name: n, Typeflag: tar.TypeReg, Mode: 0o644, Size: int64(len(files[n]))})
		_, _ = io.WriteString(tw, files[n])
	}
	tw.Close()
	return buf.Bytes()
}

func sortStrings(s []string) {
	for i := range s {
		for j := i + 1; j < len(s); j++ {
			if s[j] < s[i] {
				s[i], s[j] = s[j], s[i]
			}
		}
	}
}

// dockerArchive is what kaniko writes: manifest.json, the config and one gzip layer per entry.
func dockerArchive(layers ...map[string]string) []byte {
	var diffs, names []string
	blobs := map[string][]byte{}
	for i, files := range layers {
		_ = i
		lt := repoTar(files)
		h := sha256.Sum256(lt)
		diffs = append(diffs, "sha256:"+hex.EncodeToString(h[:]))
		var gz bytes.Buffer
		zw := gzip.NewWriter(&gz)
		_, _ = zw.Write(lt)
		zw.Close()
		n := fmt.Sprintf("layer%d.tar.gz", len(names))
		names = append(names, n)
		blobs[n] = gz.Bytes()
	}
	cfg, _ := json.Marshal(map[string]any{"architecture": "amd64", "os": "linux",
		"config": map[string]any{"User": "1000", "Entrypoint": []string{"/app/run"}, "ExposedPorts": map[string]any{"8080/tcp": map[string]any{}}},
		"rootfs": map[string]any{"type": "layers", "diff_ids": diffs}})
	man, _ := json.Marshal([]map[string]any{{"Config": "cfg.json", "Layers": names}})
	var buf bytes.Buffer
	tw := tar.NewWriter(&buf)
	put := func(n string, b []byte) {
		_ = tw.WriteHeader(&tar.Header{Name: n, Typeflag: tar.TypeReg, Mode: 0o644, Size: int64(len(b))})
		_, _ = tw.Write(b)
	}
	put("manifest.json", man)
	put("cfg.json", cfg)
	for _, n := range names {
		put(n, blobs[n])
	}
	tw.Close()
	return buf.Bytes()
}

// fetchSim plays the fetch instance. It records what the job looked like when it started.
type fetchSim struct {
	status, commit string
	archive        []byte
	noResult       bool
	hang           bool
	// recorded at start
	cfg     map[string]string
	files   map[string][]byte
	hdr     map[string]string
	ruleset string
	nets    int
}

func (s *fetchSim) install(m *mockIncus, f *hostexec.Fake) {
	m.onStart = func(name string, in map[string]any) {
		cfg := in["config"].(map[string]string)
		if cfg["oci.entrypoint"] != stackfetch.Entrypoint {
			return
		}
		s.cfg = map[string]string{}
		for k, v := range cfg {
			s.cfg[k] = v
		}
		s.files, s.hdr = map[string][]byte{}, map[string]string{}
		for k, v := range m.files {
			if strings.HasPrefix(k, name+"\x00") {
				s.files[strings.TrimPrefix(k, name+"\x00")] = v
				s.hdr[strings.TrimPrefix(k, name+"\x00")] = m.fileHdr[k].Get("X-Incus-Mode")
			}
		}
		for i, c := range f.Calls {
			if c == "/usr/sbin/nft -f -" {
				s.ruleset = string(f.Stdin[i])
			}
		}
		s.nets = len(m.networks)
		if s.hang {
			return
		}
		if !s.noResult {
			res := "status=" + s.status + "\n"
			if s.status == "ok" {
				res += "commit=" + s.commit + "\nbytes=" + fmt.Sprint(len(s.archive)) + "\n"
			}
			m.files[name+"\x00"+stackfetch.ResultPath] = []byte(res)
		}
		m.files[name+"\x00"+stackfetch.ErrPath] = []byte("fatal: could not read from remote repository, token=ghp_secretsecretsecretsecret1234")
		if s.archive != nil {
			m.files[name+"\x00"+stackfetch.ArchivePath] = s.archive
		}
		in["status"] = "Stopped"
	}
}

func noJobLeft(t *testing.T, m *mockIncus) {
	t.Helper()
	for n, in := range m.instances {
		if in["config"].(map[string]string)[keyKind] == kindBuild {
			t.Errorf("job instance %s was left behind", n)
		}
	}
	for n, net := range m.networks {
		if net["config"].(map[string]string)[keyKind] == kindBuildNet {
			t.Errorf("build network %s was left behind", n)
		}
	}
}

func fetchReq() StackFetch {
	return StackFetch{StackID: tStack, Cell: cellA, Repo: tRepo, Ref: "refs/heads/main", Commit: tCommit, KeyPath: stackapprove.KeyPath(filepath.Join("x"), tStack)}
}

func TestFetchJobHappyPath(t *testing.T) {
	m, b, f := jobEnvSetup(t)
	sim := &fetchSim{status: "ok", commit: tCommit, archive: repoTar(map[string]string{"compose.yaml": tCompose, ".env": "A=1", "app/Dockerfile": "FROM x"})}
	sim.install(m, f)
	req := fetchReq()
	req.KeyPath = stackapprove.KeyPath(b.keyStore().Dir, tStack)
	rev, err := jobSource{b}.Fetch(context.Background(), req)
	if err != nil {
		t.Fatal(err)
	}
	defer rev.Close()
	if rev.Commit != tCommit || string(rev.Compose) != tCompose || rev.ComposeName != "compose.yaml" || rev.Tree == nil {
		t.Fatalf("revision: %+v", rev)
	}
	if strings.Join(rev.RootFiles, ",") != ".env,compose.yaml" {
		t.Errorf("root files: %v", rev.RootFiles)
	}
	// the instance: reduction of ADR-0028, no secrets but NX_*, strict egress to github.com:22 only
	c := sim.cfg
	for k, want := range map[string]string{"security.privileged": "false", "security.nesting": "false", "security.idmap.isolated": "true",
		"linux.sysctl.user.max_user_namespaces": "0", "boot.autostart": "false", keyKind: kindBuild, keyParent: cellA, keyStack: tStack,
		"oci.entrypoint": stackfetch.Entrypoint, "environment.NX_REPO": "acme/shop.git", "environment.NX_COMMIT": tCommit, "environment.NX_REF": "refs/heads/main", "environment.NX_SIGNED": "0"} {
		if c[k] != want {
			t.Errorf("%s = %q, want %q", k, c[k], want)
		}
	}
	if !strings.Contains(c["raw.lxc"], "lxc.no_new_privs = 1") || !strings.Contains(c["raw.lxc"], "lxc.cap.keep") || !strings.Contains(c["raw.seccomp"], "unshare errno 1") {
		t.Errorf("the reduction is missing: %q %q", c["raw.lxc"], c["raw.seccomp"])
	}
	var eg ops.Egress
	_ = json.Unmarshal([]byte(c[keyEgress]), &eg)
	if eg.Mode != "strict" || len(eg.Allow) != 1 || eg.Allow[0] != "github.com:22" {
		t.Errorf("egress: %+v", eg)
	}
	for k := range c {
		if strings.HasPrefix(k, "environment.") && !strings.HasPrefix(k, "environment.NX_") {
			t.Errorf("unexpected environment key %s", k)
		}
		if strings.Contains(c[k], "BEGIN OPENSSH") {
			t.Errorf("the key must never be in the config (%s)", k)
		}
	}
	// the key is a file with 0400, the pin is the one line, the script is nexusd's
	if !strings.Contains(string(sim.files[stackfetch.KeyPath]), "OPENSSH PRIVATE KEY") || sim.hdr[stackfetch.KeyPath] != "0400" {
		t.Errorf("deploy key: mode %q", sim.hdr[stackfetch.KeyPath])
	}
	if string(sim.files[stackfetch.KnownHostsPath]) != stackfetch.KnownHosts() || string(sim.files[stackfetch.ScriptPath]) != stackfetch.Script {
		t.Error("known_hosts or script differ from the built-in ones")
	}
	if _, ok := sim.files[stackfetch.SignersPath]; ok {
		t.Error("no signers file without a signers line")
	}
	// the rules exist before the start: only github.com:22 leaves this network
	if !strings.Contains(sim.ruleset, "140.82.112.3") || !strings.Contains(sim.ruleset, "tcp dport { 22 } accept") || sim.nets != 1 {
		t.Errorf("ruleset at start (nets=%d):\n%s", sim.nets, sim.ruleset)
	}
	// ... and nothing is left behind except the archive
	noJobLeft(t, m)
	if _, err := os.Stat(rev.Tree.Path); err != nil {
		t.Fatal(err)
	}
	rev.Close()
	if _, err := os.Stat(rev.Tree.Path); err == nil {
		t.Error("the archive must go with the last reference")
	}
	last := f.Stdin[len(f.Stdin)-1]
	if strings.Contains(string(last), "140.82.112.3") {
		t.Error("the rules of the job must be gone after it")
	}
}

func TestFetchJobSignaturesRequiredPushesTheSignersFile(t *testing.T) {
	m, b, f := jobEnvSetup(t)
	dir := t.TempDir()
	_ = os.Chmod(dir, 0o755)
	sdir := filepath.Join(dir, "signers")
	_ = os.MkdirAll(sdir, 0o755)
	spath := filepath.Join(sdir, tStack)
	_ = os.WriteFile(spath, []byte("ops@example.com ssh-ed25519 AAAA\n"), 0o644)
	key, _ := b.StackKeys.Create(tStack)
	list := filepath.Join(dir, "approved-stacks")
	_ = os.WriteFile(list, []byte("stack "+tStack+" repo "+tRepo+" ref refs/heads/main key "+key.Fingerprint+" signers "+spath+"\n"), 0o644)
	b.StackApproved = stackapprove.FromFile(list, stackapprove.Policy{UID: os.Geteuid(), SignersDir: sdir})
	if e := b.stackList().Lookup(tStack); e == nil || e.Signers != spath {
		t.Fatalf("setup: %+v", e)
	}
	sim := &fetchSim{status: "unsigned"}
	sim.install(m, f)
	a := stackDeployArgs(tCompose)
	if _, err := b.WorkloadDeploy(context.Background(), a); codeOf(err) != ops.CodeStackCommitUnsigned {
		t.Fatalf("an unsigned commit: %v", err)
	}
	if sim.cfg["environment.NX_SIGNED"] != "1" || !strings.Contains(string(sim.files[stackfetch.SignersPath]), "ops@example.com") {
		t.Errorf("signers: %v %q", sim.cfg["environment.NX_SIGNED"], sim.files[stackfetch.SignersPath])
	}
	noJobLeft(t, m)
	if len(stackInstances(m)) != 0 || len(m.networks) != 0 {
		t.Error("a refused deploy must leave nothing")
	}
}

func codeOf(err error) string {
	if oe, ok := err.(*ops.Error); ok {
		return oe.Code
	}
	return ""
}

func TestFetchJobFailuresAreClassifiedAndCleanedUp(t *testing.T) {
	for name, tc := range map[string]struct {
		sim  fetchSim
		want string
		par  string
	}{
		"host key":    {fetchSim{status: "hostkey"}, ops.CodeStackHostKeyMismatch, ""},
		"git failed":  {fetchSim{status: "failed"}, ops.CodeStackFetchFailed, "git"},
		"too large":   {fetchSim{status: "toolarge"}, ops.CodeStackFetchTooLarge, ""},
		"unsigned":    {fetchSim{status: "unsigned"}, ops.CodeStackCommitUnsigned, ""},
		"unreachable": {fetchSim{status: "unreachable"}, ops.CodeStackRefNotAllowed, ""},
		"no result":   {fetchSim{noResult: true}, ops.CodeStackFetchFailed, "no_result"},
		"hangs":       {fetchSim{hang: true}, ops.CodeStackFetchFailed, "timeout"},
		"other commit": {fetchSim{status: "ok", commit: strings.Repeat("e", 40), archive: repoTar(map[string]string{"compose.yaml": tCompose})},
			ops.CodeStackFetchFailed, "commit_mismatch"},
		"no compose": {fetchSim{status: "ok", commit: tCommit, archive: repoTar(map[string]string{"README": "x"})}, ops.CodeStackFetchFailed, "no_compose_file"},
	} {
		t.Run(name, func(t *testing.T) {
			m, b, f := jobEnvSetup(t)
			b.StackFetchTimeout = 80 * time.Millisecond
			sim := tc.sim
			sim.install(m, f)
			req := fetchReq()
			req.KeyPath = stackapprove.KeyPath(b.keyStore().Dir, tStack)
			_, err := jobSource{b}.Fetch(context.Background(), req)
			oe, ok := err.(*ops.Error)
			if !ok || oe.Code != tc.want {
				t.Fatalf("got %v, want %s", err, tc.want)
			}
			if tc.par != "" && oe.Params["reason"] != tc.par {
				t.Errorf("reason %v, want %s", oe.Params["reason"], tc.par)
			}
			if strings.Contains(oe.Error(), "ghp_secret") {
				t.Errorf("a token reached the error: %v", oe)
			}
			noJobLeft(t, m)
			if e, _ := os.ReadDir(filepath.Join(b.NodeDir, "stack-work")); len(e) != 0 {
				t.Errorf("the work dir keeps %d entries", len(e))
			}
		})
	}
}

func TestFetchWithoutImageOrWithUnapprovedImage(t *testing.T) {
	m, b, f := jobEnvSetup(t)
	sim := &fetchSim{status: "ok", commit: tCommit, archive: repoTar(map[string]string{"compose.yaml": tCompose})}
	sim.install(m, f)
	// not approved: image.not_approved, nothing created
	setApproved(t, b, "postgres@"+tDigest("postgres"))
	req := fetchReq()
	req.KeyPath = stackapprove.KeyPath(b.keyStore().Dir, tStack)
	if _, err := (jobSource{b}).Fetch(context.Background(), req); codeOf(err) != ops.CodeImageNotApproved {
		t.Fatalf("an unapproved platform image: %v", err)
	}
	noJobLeft(t, m)
	if len(m.networks) != 0 {
		t.Error("no network may be made before the image is checked")
	}
	// not pinned
	b.StackFetchImage = "docker.io/alpine/git:latest"
	if _, err := (jobSource{b}).Fetch(context.Background(), req); codeOf(err) != ops.CodeImageUnpinned {
		t.Fatalf("an unpinned platform image: %v", err)
	}
	// no key
	b.StackFetchImage = tFetchImage()
	kd := t.TempDir()
	_ = os.Chmod(kd, 0o700)
	req.KeyPath = filepath.Join(kd, "nokey")
	if _, err := (jobSource{b}).Fetch(context.Background(), req); codeOf(err) != ops.CodeStackKeyMissing {
		t.Fatalf("no key: %v", err)
	}
	// a deploy without any source configured
	b.StackFetchImage = ""
	if _, err := b.WorkloadDeploy(context.Background(), stackDeployArgs(tCompose)); err == nil || err.(*ops.Error).Params["reason"] != "fetch" {
		t.Fatalf("no source: %v", err)
	}
}

func TestFetchCommitRuleSkipsTheRef(t *testing.T) {
	m, b, f := jobEnvSetup(t)
	sim := &fetchSim{status: "ok", commit: tCommit, archive: repoTar(map[string]string{"compose.yaml": tCompose})}
	sim.install(m, f)
	req := fetchReq()
	req.KeyPath = stackapprove.KeyPath(b.keyStore().Dir, tStack)
	req.Ref, req.Commit = tCommit, ""
	rev, err := jobSource{b}.Fetch(context.Background(), req)
	if err != nil {
		t.Fatal(err)
	}
	rev.Close()
	if _, has := sim.cfg["environment.NX_REF"]; has || sim.cfg["environment.NX_COMMIT"] != tCommit {
		t.Errorf("a commit rule has no ref: %v", sim.cfg)
	}
	req.Ref, req.Commit = tCommit, strings.Repeat("a", 40)
	if _, err := (jobSource{b}).Fetch(context.Background(), req); codeOf(err) != ops.CodeStackRefNotAllowed {
		t.Fatalf("another commit than the ref: %v", err)
	}
}

// ---- gate ---------------------------------------------------------------------------------------------------------------------

func TestJobGateQueueAndFull(t *testing.T) {
	g := newGate(1, 1)
	ctx := context.Background()
	rel1, err := g.acquire(ctx)
	if err != nil {
		t.Fatal(err)
	}
	got := make(chan error, 1)
	go func() {
		rel, err := g.acquire(ctx)
		if err == nil {
			rel()
		}
		got <- err
	}()
	deadline := time.Now().Add(2 * time.Second)
	for {
		g.mu.Lock()
		w := g.wait
		g.mu.Unlock()
		if w == 1 {
			break
		}
		if time.Now().After(deadline) {
			t.Fatal("the second caller did not queue")
		}
		time.Sleep(time.Millisecond)
	}
	if _, err := g.acquire(ctx); codeOf(err) != ops.CodeBuildQueueFull {
		t.Fatalf("a third caller must get build.queue_full: %v", err)
	}
	rel1()
	if err := <-got; err != nil {
		t.Fatal(err)
	}
	// a waiter that gives up leaves the queue
	rel, _ := g.acquire(ctx)
	cctx, cancel := context.WithCancel(ctx)
	done := make(chan error, 1)
	go func() { _, err := g.acquire(cctx); done <- err }()
	for {
		g.mu.Lock()
		w := g.wait
		g.mu.Unlock()
		if w == 1 {
			break
		}
		time.Sleep(time.Millisecond)
	}
	cancel()
	if err := <-done; err == nil {
		t.Fatal("a cancelled waiter must fail")
	}
	rel()
	rel2, err := g.acquire(ctx)
	if err != nil {
		t.Fatalf("the queue must be empty again: %v", err)
	}
	rel2()
}

// ---- build --------------------------------------------------------------------------------------------------------------------

const tBuildCompose = `services:
  app:
    build:
      context: ./app
      dockerfile: Dockerfile.prod
      args:
        VERSION: "1.2 beta"
    depends_on:
      db:
        condition: service_healthy
      redis:
        condition: service_started
    environment:
      DATABASE_URL: "postgres://app:${DB_PASSWORD}@db:5432/app"
  db:
    image: postgres:16
    volumes:
      - pgdata:/var/lib/postgresql/data
    environment:
      POSTGRES_PASSWORD: "${DB_PASSWORD}"
    healthcheck:
      test: ["CMD", "pg_isready", "-U", "app"]
      interval: 5s
  redis:
    image: redis:7
volumes:
  pgdata: {}
`

// kanikoSim plays the build instance.
type kanikoSim struct {
	archive []byte
	console string
	hang    bool
	noOut   bool
	starts  int
	// recorded
	entry string
	files map[string][]byte
	cfg   map[string]string
	root  string
}

func (s *kanikoSim) install(m *mockIncus) {
	m.onStart = func(name string, in map[string]any) {
		cfg := in["config"].(map[string]string)
		if !strings.HasPrefix(cfg["oci.entrypoint"], "/kaniko/executor") {
			return
		}
		s.starts++
		if d, ok := in["expanded_devices"].(map[string]any)["root"].(map[string]string); ok {
			s.root = d["size"]
		}
		s.entry = cfg["oci.entrypoint"]
		s.cfg = map[string]string{}
		for k, v := range cfg {
			s.cfg[k] = v
		}
		s.files = map[string][]byte{}
		for k, v := range m.files {
			if strings.HasPrefix(k, name+"\x00") {
				s.files[strings.TrimPrefix(k, name+"\x00")] = v
			}
		}
		if s.hang {
			return
		}
		if !s.noOut {
			m.files[name+"\x00"+buildOutTar] = s.archive
		}
		if m.console == nil {
			m.console = map[string]string{}
		}
		m.console[name] = s.console
		in["status"] = "Stopped"
	}
}

func buildEnvSetup(t *testing.T) (*mockIncus, *Backend, *hostexec.Fake, *kanikoSim, *stackregistry.Store) {
	t.Helper()
	m, b, f := jobEnvSetup(t)
	st, err := stackregistry.Open(filepath.Join(b.NodeDir, "registry"))
	if err != nil {
		t.Fatal(err)
	}
	b.StackRegistry, b.StackRegistryAddr = st, tRegAddr
	k := &kanikoSim{archive: dockerArchive(map[string]string{"app/run": "#!/bin/sh"}, map[string]string{"etc/os": "x"})}
	k.install(m)
	return m, b, f, k, st
}

func tree(t *testing.T, files map[string]string) *SourceTree {
	t.Helper()
	dir := t.TempDir()
	p := filepath.Join(dir, "src.tar")
	if err := os.WriteFile(p, repoTar(files), 0o600); err != nil {
		t.Fatal(err)
	}
	return NewSourceTree(dir, p)
}

func buildReq(t *testing.T) StackBuild {
	return StackBuild{StackID: tStack, Cell: cellA, Service: "app", Commit: tCommit,
		Build: composeBuild("app", "Dockerfile.prod", map[string]string{"VERSION": "1.2 beta", "A": "b"}, ""),
		Tree:  tree(t, map[string]string{"compose.yaml": "x", "app/Dockerfile.prod": "FROM busybox", "app/src/main.go": "package main", "other/secret.txt": "NOT IN CONTEXT"}),
		Hosts: []string{"packages.example.org"}}
}

func TestBuildRunsKanikoInAJobAndStoresTheImage(t *testing.T) {
	m, b, f, k, st := buildEnvSetup(t)
	req := buildReq(t)
	img, err := jobSource{b}.Build(context.Background(), req)
	if err != nil {
		t.Fatal(err)
	}
	// the digest is the one nexusd computed from the blobs, the image belongs to the stack
	mb, err := os.ReadFile(st.BlobPath(img.Ref.Digest))
	if err != nil {
		t.Fatal(err)
	}
	if h := sha256.Sum256(mb); "sha256:"+hex.EncodeToString(h[:]) != img.Ref.Digest {
		t.Fatal("the digest is not the hash of the manifest")
	}
	if img.Ref.Registry != tRegAddr || img.Ref.Repo != tStack+"/app" || img.User != "1000" || strings.Join(img.Entrypoint, " ") != "/app/run" || img.Layers != 2 {
		t.Fatalf("image: %+v", img)
	}
	if !st.Has(tStack, img.Ref.Digest) || st.Has("st-02jabcdefghjkmnpqrstvwxyz0", img.Ref.Digest) {
		t.Fatal("bound to the stack")
	}
	// the command is the measured vector plus the args of the model, quoted
	for _, want := range []string{"/kaniko/executor --context dir:///workspace/ctx --dockerfile /workspace/ctx/Dockerfile.prod --no-push --tar-path /workspace/out.tar",
		"--build-arg A=b --build-arg 'VERSION=1.2 beta'"} {
		if !strings.Contains(k.entry, want) {
			t.Errorf("entrypoint lacks %q: %s", want, k.entry)
		}
	}
	// only the context directory was pushed, with its tree; nothing from outside
	for _, want := range []string{"/workspace/ctx/Dockerfile.prod", "/workspace/ctx/src/main.go"} {
		if _, ok := k.files[want]; !ok {
			t.Errorf("%s was not pushed", want)
		}
	}
	for p := range k.files {
		if strings.Contains(p, "secret") || strings.Contains(p, "compose.yaml") || strings.Contains(p, "other") {
			t.Errorf("%s is outside the build context", p)
		}
	}
	// the instance: full reduction, no secrets, limits of ADR-0030 4.3, egress without github and without anything internal
	c := k.cfg
	if c["limits.cpu"] != "2" || c["limits.memory"] != "2048MiB" || c["security.nesting"] != "false" || !strings.Contains(c["raw.lxc"], "lxc.no_new_privs = 1") {
		t.Errorf("build instance config: %v", c)
	}
	for key := range c {
		if strings.HasPrefix(key, "environment.") {
			t.Errorf("a build instance has no environment (%s)", key)
		}
	}
	if k.root != "20GiB" {
		t.Errorf("root quota %q", k.root)
	}
	var eg ops.Egress
	_ = json.Unmarshal([]byte(c[keyEgress]), &eg)
	joined := strings.Join(eg.Allow, " ")
	for _, want := range []string{"registry-1.docker.io:443", "ghcr.io:443", "deb.debian.org:80", "pypi.org:443", "packages.example.org:443"} {
		if !strings.Contains(joined, want) {
			t.Errorf("egress lacks %s: %s", want, joined)
		}
	}
	if strings.Contains(joined, "github.com:22") || strings.Contains(joined, "127.0.0.1") {
		t.Errorf("egress: %s", joined)
	}
	noJobLeft(t, m)
	if e, _ := os.ReadDir(filepath.Join(b.NodeDir, "stack-work")); len(e) != 0 {
		t.Errorf("the work dir keeps %d entries", len(e))
	}
	_ = f
	// a repeated build of the same inputs finds the finished image: no second instance
	again, err := jobSource{b}.Build(context.Background(), req)
	if err != nil || again.Ref.Digest != img.Ref.Digest || k.starts != 1 {
		t.Fatalf("again: %v starts=%d", err, k.starts)
	}
}

func TestBuildFailuresAreMappedAndCleanedUp(t *testing.T) {
	for name, tc := range map[string]struct {
		sim   kanikoSim
		files map[string]string
		want  string
		par   string
	}{
		"no dockerfile": {kanikoSim{}, map[string]string{"app/main.go": "x"}, ops.CodeBuildFailed, "dockerfile_missing"},
		"builder error": {kanikoSim{noOut: true, console: "error building image: dockerfile parse error"}, nil, ops.CodeBuildFailed, "builder"},
		"out of memory": {kanikoSim{noOut: true, console: "Killed"}, nil, ops.CodeBuildOOM, ""},
		"timeout":       {kanikoSim{hang: true}, nil, ops.CodeBuildTimeout, ""},
		"not an image":  {kanikoSim{archive: repoTar(map[string]string{"junk": "x"})}, nil, "", ""},
	} {
		t.Run(name, func(t *testing.T) {
			m, b, _, k, st := buildEnvSetup(t)
			b.StackBuildTimeout = 80 * time.Millisecond
			sim := tc.sim
			if sim.archive == nil {
				sim.archive = k.archive
			}
			sim.install(m)
			req := buildReq(t)
			if tc.files != nil {
				req.Tree = tree(t, tc.files)
			}
			_, err := jobSource{b}.Build(context.Background(), req)
			if err == nil {
				t.Fatal("the build must fail")
			}
			if tc.want != "" {
				oe, ok := err.(*ops.Error)
				if !ok || oe.Code != tc.want || (tc.par != "" && oe.Params["reason"] != tc.par) {
					t.Fatalf("got %v, want %s %s", err, tc.want, tc.par)
				}
			}
			noJobLeft(t, m)
			if len(st.Images()) != 0 {
				t.Error("a failed build must not leave an image")
			}
			if e, _ := os.ReadDir(filepath.Join(b.NodeDir, "stack-work")); len(e) != 0 {
				t.Errorf("the work dir keeps %d entries", len(e))
			}
		})
	}
}

func TestBuildTooLargeOutput(t *testing.T) {
	m, b, _, k, _ := buildEnvSetup(t)
	k.archive = dockerArchive(map[string]string{"a": strings.Repeat("A", 200000)})
	k.install(m)
	old := stackregistry.DefaultLimits
	_ = old
	// a layer count over the limit
	var layers []map[string]string
	for i := 0; i < 128; i++ {
		layers = append(layers, map[string]string{fmt.Sprintf("f%d", i): "x"})
	}
	k.archive = dockerArchive(layers...)
	_, err := jobSource{b}.Build(context.Background(), buildReq(t))
	if codeOf(err) != ops.CodeImageTooLarge {
		t.Fatalf("128 layers: %v", err)
	}
	noJobLeft(t, m)
}

func TestBuildWithoutBuilderImageOrRegistry(t *testing.T) {
	_, b, _, _, _ := buildEnvSetup(t)
	b.StackBuildImage = ""
	if b.stackBuilder() != nil {
		t.Fatal("no builder image: no builder")
	}
	b.StackBuildImage = tBuildImage()
	b.StackRegistry = nil
	if b.stackBuilder() != nil {
		t.Fatal("no registry: no builder")
	}
}

func TestBuildEgressNeverNamesInternalTargets(t *testing.T) {
	_, b, _, _, _ := buildEnvSetup(t)
	got := strings.Join(b.buildEgress([]string{"packages.example.org", "169.254.169.254", "localhost", "metadata.google.internal"}), " ")
	for _, bad := range []string{"169.254", "localhost", "metadata"} {
		if strings.Contains(got, bad) {
			t.Errorf("egress names %s: %s", bad, got)
		}
	}
	if err := ops.ValidateEgressAllow(b.buildEgress(nil)); err != nil {
		t.Errorf("the default build egress must be a valid egress list: %v", err)
	}
}

func TestStaleJobsAreReaped(t *testing.T) {
	m, b, f := jobEnvSetup(t)
	_ = f
	old := time.Now().Add(-5 * time.Hour).UTC().Format(time.RFC3339)
	fresh := time.Now().UTC().Format(time.RFC3339)
	m.instances["b-0123456789abcdefghjkmnpqrs"] = map[string]any{"name": "b-0123456789abcdefghjkmnpqrs", "status": "Stopped", "type": "container",
		"config": map[string]string{keyKind: kindBuild, keyStackNet: "n-aaaaaaaaaaaa"}, "expanded_devices": map[string]any{}, "created_at": old}
	m.instances["b-1123456789abcdefghjkmnpqrs"] = map[string]any{"name": "b-1123456789abcdefghjkmnpqrs", "status": "Running", "type": "container",
		"config": map[string]string{keyKind: kindBuild, keyStackNet: "n-bbbbbbbbbbbb"}, "expanded_devices": map[string]any{}, "created_at": fresh}
	m.networks = map[string]map[string]any{
		"n-aaaaaaaaaaaa": {"name": "n-aaaaaaaaaaaa", "config": map[string]string{keyKind: kindBuildNet, keyStack: tStack, "ipv4.address": "10.80.0.1/27"}},
		"n-bbbbbbbbbbbb": {"name": "n-bbbbbbbbbbbb", "config": map[string]string{keyKind: kindBuildNet, keyStack: tStack, "ipv4.address": "10.80.0.33/27"}},
		"n-cccccccccccc": {"name": "n-cccccccccccc", "config": map[string]string{keyKind: kindBuildNet, keyStack: tStack, "ipv4.address": "10.80.0.65/27"}},
		"n-dddddddddddd": {"name": "n-dddddddddddd", "config": map[string]string{keyKind: kindStackNet, keyStack: tStack, "ipv4.address": "10.80.0.97/27"}},
	}
	b.reapJobs(context.Background())
	if _, ok := m.instances["b-0123456789abcdefghjkmnpqrs"]; ok {
		t.Error("the stale job instance must go")
	}
	if _, ok := m.instances["b-1123456789abcdefghjkmnpqrs"]; !ok {
		t.Error("a young job instance must stay (it may be running)")
	}
	if _, ok := m.networks["n-aaaaaaaaaaaa"]; ok {
		t.Error("the network of the stale instance has no instance any more and goes")
	}
	if _, ok := m.networks["n-bbbbbbbbbbbb"]; !ok {
		t.Error("the network of the running job must stay")
	}
	if _, ok := m.networks["n-cccccccccccc"]; ok {
		t.Error("a build network without an instance goes")
	}
	if _, ok := m.networks["n-dddddddddddd"]; !ok {
		t.Error("a stack network is never touched by the reaper")
	}
}

func composeBuild(ctx, dockerfile string, args map[string]string, target string) compose.Build {
	return compose.Build{Context: ctx, Dockerfile: dockerfile, Args: args, Target: target}
}
