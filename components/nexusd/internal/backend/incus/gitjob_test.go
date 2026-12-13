package incus

import (
	"context"
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/gitfetch"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/hostexec"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/stackfetch"
)

// Private git repositories (ADR-0031), mock-tested: the mock plays the fetch instance (m.onStart writes the result files the real
// script would write). Nothing here ran against a real Incus (auf echtem Host ungetestet).

const (
	gitSvc  = "s-01h0000000000000000000000a"
	gitRepo = "ssh://git@github.com/acme/shop.git"
	gitFP   = "fp-gitfetch-0123456789abcdef"
)

func gitEnv(t *testing.T) (*mockIncus, *Backend, *hostexec.Fake) {
	t.Helper()
	m, b, f := jobEnvSetup(t)
	b.GitKeysDir = t.TempDir()
	b.GitFetchTimeout = time.Second
	m.images[gitFP] = true
	if err := b.pinImage(gitImagePin, gitFP); err != nil {
		t.Fatal(err)
	}
	return m, b, f
}

// gitSim plays the fetch instance of a private git job.
type gitSim struct {
	status, commit string
	archive        []byte
	noResult       bool
	cfg            map[string]string
	files          map[string][]byte
	hdr            map[string]string
	ruleset        string
	jobs           int
}

func (s *gitSim) install(m *mockIncus, f *hostexec.Fake) {
	m.onStart = func(name string, in map[string]any) {
		cfg := in["config"].(map[string]string)
		if cfg[keyKind] != kindBuild {
			return
		}
		s.jobs++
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
		if s.noResult {
			return
		}
		res := "status=" + s.status + "\n"
		if s.commit != "" {
			res += "commit=" + s.commit + "\n"
		}
		if s.status == "ok" && s.archive != nil {
			res += fmt.Sprintf("bytes=%d\n", len(s.archive))
			m.files[name+"\x00"+gitfetch.ArchivePath] = s.archive
		}
		m.files[name+"\x00"+gitfetch.ResultPath] = []byte(res)
		m.files[name+"\x00"+gitfetch.ErrPath] = []byte("fatal: could not read from remote repository, token=ghp_secretsecretsecretsecret1234")
	}
}

func gitReqOf(mode string) gitReq {
	return gitReq{Cell: cellA, Service: gitSvc, Repo: gitRepo, Ref: "main", Mode: mode}
}

func TestGitKeyLifecycle(t *testing.T) {
	_, b, _ := gitEnv(t)
	ctx := context.Background()
	a := ops.GitKeyArgs{Cell: cellA, Service: gitSvc}
	if _, err := b.GitKeyRotate(ctx, a); codeOf(err) != ops.CodeGitKeyMissing {
		t.Fatalf("rotate without a key: %v", err)
	}
	k1, err := b.GitKeyCreate(ctx, a)
	if err != nil {
		t.Fatal(err)
	}
	if !strings.HasPrefix(k1.PublicKey, "ssh-ed25519 ") || !strings.HasPrefix(k1.Fingerprint, "SHA256:") || !k1.Created {
		t.Fatalf("key: %+v", k1)
	}
	if again, _ := b.GitKeyCreate(ctx, a); again.Fingerprint != k1.Fingerprint || again.Created {
		t.Error("create must be idempotent")
	}
	path := filepath.Join(b.GitKeysDir, cellA, gitSvc, "deploy_key")
	fi, err := os.Stat(path)
	if err != nil || fi.Mode().Perm() != 0o600 {
		t.Fatalf("private key file: %v %v", fi, err)
	}
	priv, _ := os.ReadFile(path)
	if strings.Contains(fmt.Sprint(k1), string(priv[:40])) {
		t.Error("the private key must never be in an answer")
	}
	// the key of another service is another key
	other, _ := b.GitKeyCreate(ctx, ops.GitKeyArgs{Cell: cellA, Service: "s-01h0000000000000000000000b"})
	if other.Fingerprint == k1.Fingerprint {
		t.Error("keys are per service")
	}
	k2, err := b.GitKeyRotate(ctx, a)
	if err != nil || k2.Fingerprint == k1.Fingerprint || !k2.Created {
		t.Fatalf("rotate: %+v %v", k2, err)
	}
	if _, err := b.GitKeyDelete(ctx, a); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(filepath.Join(b.GitKeysDir, cellA, gitSvc)); err == nil {
		t.Error("delete must remove the directory")
	}
	if _, err := b.GitKeyDelete(ctx, a); err != nil {
		t.Errorf("deleting what is not there is no error: %v", err)
	}
}

func TestGitCheckHappyPath(t *testing.T) {
	m, b, f := gitEnv(t)
	if _, err := b.GitKeyCreate(context.Background(), ops.GitKeyArgs{Cell: cellA, Service: gitSvc}); err != nil {
		t.Fatal(err)
	}
	sim := &gitSim{status: "ok", commit: tCommit}
	sim.install(m, f)
	res, err := b.GitCheck(context.Background(), ops.GitCheckArgs{Cell: cellA, Service: gitSvc, Git: gitRepo, Ref: "main"})
	if err != nil || res.Commit != tCommit {
		t.Fatalf("check: %+v %v", res, err)
	}
	c := sim.cfg
	for k, want := range map[string]string{"security.privileged": "false", "security.nesting": "false", "security.idmap.isolated": "true",
		"boot.autostart": "false", "limits.memory.swap": "false", keyKind: kindBuild, keyParent: cellA} {
		if c[k] != want {
			t.Errorf("%s = %q, want %q", k, c[k], want)
		}
	}
	for k, v := range c {
		if strings.HasPrefix(k, "oci.") || strings.HasPrefix(k, "environment.") || k == keyImage || k == keyDigest {
			t.Errorf("a system container has no OCI or environment key (%s)", k)
		}
		if strings.Contains(v, "OPENSSH PRIVATE KEY") {
			t.Errorf("the key must never be in the config (%s)", k)
		}
	}
	var eg ops.Egress
	_ = json.Unmarshal([]byte(c[keyEgress]), &eg)
	if eg.Mode != "strict" || len(eg.Allow) != 1 || eg.Allow[0] != "github.com:22" {
		t.Errorf("egress: %+v", eg)
	}
	if !strings.Contains(string(sim.files[gitfetch.KeyPath]), "OPENSSH PRIVATE KEY") || sim.hdr[gitfetch.KeyPath] != "0400" {
		t.Errorf("deploy key: mode %q", sim.hdr[gitfetch.KeyPath])
	}
	if string(sim.files[gitfetch.KnownHostsPath]) != stackfetch.KnownHosts() || string(sim.files[gitfetch.ScriptPath]) != gitfetch.Script {
		t.Error("known_hosts or script differ from the built-in ones")
	}
	if !strings.Contains(sim.ruleset, "140.82.112.3") || !strings.Contains(sim.ruleset, "tcp dport { 22 } accept") {
		t.Errorf("ruleset at start:\n%s", sim.ruleset)
	}
	// the step runs with one fixed vector; the only inputs are NX_* values
	var ran bool
	for i, e := range m.execs {
		if len(e) == 2 && e[1] == gitfetch.ScriptPath {
			ran = true
			env, _ := m.execOpts[i]["environment"].(map[string]any)
			if env["NX_MODE"] != "check" || env["NX_REPO"] != "acme/shop.git" || env["NX_REF"] != "main" {
				t.Errorf("env of the step: %v", env)
			}
		}
	}
	if !ran {
		t.Error("the fetch step did not run")
	}
	noJobLeft(t, m)
	if last := f.Stdin[len(f.Stdin)-1]; strings.Contains(string(last), "140.82.112.3") {
		t.Error("the rules of the job must be gone after it")
	}
}

func TestGitFailuresAreClassifiedAndCleanedUp(t *testing.T) {
	for name, tc := range map[string]struct {
		sim  gitSim
		want string
		hint string
	}{
		"auth failed": {gitSim{status: "auth"}, ops.CodeGitAuthFailed, "add_deploy_key"},
		"host key":    {gitSim{status: "hostkey"}, ops.CodeGitHostKeyMismatch, ""},
		"no ref":      {gitSim{status: "noref"}, ops.CodeGitRefNotFound, ""},
		"too large":   {gitSim{status: "toolarge"}, ops.CodeGitTooLarge, ""},
		"network":     {gitSim{status: "failed"}, ops.CodeGitFetchFailed, ""},
		"no result":   {gitSim{noResult: true}, ops.CodeGitFetchFailed, ""},
		"garbage":     {gitSim{status: "weird"}, ops.CodeGitFetchFailed, ""},
	} {
		t.Run(name, func(t *testing.T) {
			m, b, f := gitEnv(t)
			_, _ = b.GitKeyCreate(context.Background(), ops.GitKeyArgs{Cell: cellA, Service: gitSvc})
			sim := tc.sim
			sim.install(m, f)
			_, err := b.GitCheck(context.Background(), ops.GitCheckArgs{Cell: cellA, Service: gitSvc, Git: gitRepo, Ref: "main"})
			oe, ok := err.(*ops.Error)
			if !ok || oe.Code != tc.want {
				t.Fatalf("got %v, want %s", err, tc.want)
			}
			if tc.hint != "" && oe.Params["hint"] != tc.hint {
				t.Errorf("params: %v", oe.Params)
			}
			if strings.Contains(oe.Error(), "ghp_") {
				t.Errorf("a token from the git output reached the error: %v", oe)
			}
			noJobLeft(t, m)
		})
	}
}

func TestGitWithoutKeyStartsNothing(t *testing.T) {
	m, b, f := gitEnv(t)
	sim := &gitSim{status: "ok", commit: tCommit}
	sim.install(m, f)
	_, err := b.GitCheck(context.Background(), ops.GitCheckArgs{Cell: cellA, Service: gitSvc, Git: gitRepo, Ref: "main"})
	if codeOf(err) != ops.CodeGitKeyMissing || sim.jobs != 0 {
		t.Fatalf("%v (jobs %d)", err, sim.jobs)
	}
	noJobLeft(t, m)
}

func TestGitJobIsCleanedUpWhenTheStartFails(t *testing.T) {
	m, b, f := gitEnv(t)
	_, _ = b.GitKeyCreate(context.Background(), ops.GitKeyArgs{Cell: cellA, Service: gitSvc})
	sim := &gitSim{status: "ok", commit: tCommit}
	sim.install(m, f)
	m.startFails = func(in map[string]any) string { return "cannot start" }
	if _, err := b.GitCheck(context.Background(), ops.GitCheckArgs{Cell: cellA, Service: gitSvc, Git: gitRepo, Ref: "main"}); err == nil {
		t.Fatal("a failed start must be an error")
	}
	noJobLeft(t, m)
}

func TestGitJobIsCleanedUpWhenTheStepCannotRun(t *testing.T) {
	m, b, f := gitEnv(t)
	_, _ = b.GitKeyCreate(context.Background(), ops.GitKeyArgs{Cell: cellA, Service: gitSvc})
	sim := &gitSim{status: "ok", commit: tCommit}
	sim.install(m, f)
	m.exec = func(argv []string) (int, string) {
		if len(argv) > 0 && argv[0] == "/usr/bin/getent" {
			return 2, "" // the name never resolves: the instance does not come up
		}
		return 0, ""
	}
	b.wait, b.poll = 20*time.Millisecond, 5*time.Millisecond
	ctx, cancel := context.WithTimeout(context.Background(), 300*time.Millisecond)
	defer cancel()
	if _, err := b.GitCheck(ctx, ops.GitCheckArgs{Cell: cellA, Service: gitSvc, Git: gitRepo, Ref: "main"}); err == nil {
		t.Fatal("an instance that does not come up must be an error")
	}
	noJobLeft(t, m)
}

func TestFetchPrivateCopiesTheTreeIntoTheCellWithoutTheKey(t *testing.T) {
	m, b, f := gitEnv(t)
	_, _ = b.GitKeyCreate(context.Background(), ops.GitKeyArgs{Cell: cellA, Service: gitSvc})
	tree := repoTar(map[string]string{"package.json": "{}", "index.js": "x"})
	sim := &gitSim{status: "ok", commit: tCommit, archive: tree}
	sim.install(m, f)
	dir := projectRoot + "/.releases/" + gitSvc + "/r1"
	if err := b.fetchSource(context.Background(), cellA, gitSvc, dir, ops.Source{Git: gitRepo, Ref: "main", Private: true}); err != nil {
		t.Fatal(err)
	}
	// the archive was streamed into the cell and unpacked as the project user, then removed
	if len(m.files[cellA+"\x00"+dir+"/.nexus-src.tar"]) == 0 {
		t.Error("the archive must be streamed into the cell")
	}
	if !m.saw("/usr/bin/rm -f -- " + dir + "/.nexus-src.tar") {
		t.Error("the archive must be removed from the cell after the unpack")
	}
	var untar bool
	for i, e := range m.execs {
		if e[0] == cellA && len(e) > 2 && e[1] == "/usr/bin/tar" {
			untar = true
			if m.execOpts[i]["user"] != float64(projectUID) {
				t.Errorf("tar must run as the project user: %v", m.execOpts[i]["user"])
			}
		}
	}
	if !untar {
		t.Error("no unpack in the cell")
	}
	// the key is nowhere in the cell: no file, no exec, no environment
	for k, v := range m.files {
		if strings.HasPrefix(k, cellA+"\x00") && strings.Contains(string(v), "OPENSSH PRIVATE KEY") {
			t.Errorf("the key reached the cell: %s", k)
		}
	}
	for i, e := range m.execs {
		if e[0] == cellA && strings.Contains(fmt.Sprint(e, m.execOpts[i]), "OPENSSH") {
			t.Errorf("the key reached an exec in the cell")
		}
	}
	noJobLeft(t, m)
	if ents, _ := os.ReadDir(filepath.Join(b.NodeDir, "stack-work")); len(ents) != 0 {
		t.Errorf("the work directory must be empty: %v", ents)
	}
}

func TestFetchPrivateFailureLeavesNothingInTheCell(t *testing.T) {
	m, b, f := gitEnv(t)
	_, _ = b.GitKeyCreate(context.Background(), ops.GitKeyArgs{Cell: cellA, Service: gitSvc})
	sim := &gitSim{status: "auth"}
	sim.install(m, f)
	dir := projectRoot + "/.releases/" + gitSvc + "/r1"
	err := b.fetchSource(context.Background(), cellA, gitSvc, dir, ops.Source{Git: gitRepo, Ref: "main", Private: true})
	if codeOf(err) != ops.CodeGitAuthFailed {
		t.Fatalf("%v", err)
	}
	for _, e := range m.execs {
		if e[0] == cellA && len(e) > 1 && e[1] == "/usr/bin/mkdir" {
			t.Error("a failed fetch must not touch the cell")
		}
	}
	noJobLeft(t, m)
}

func TestPublicSourceKeepsTheCellFetch(t *testing.T) {
	m, b, _ := gitEnv(t)
	m.exec = func([]string) (int, string) { return 0, "" }
	if err := b.fetchSource(context.Background(), cellA, gitSvc, projectRoot+"/.releases/x/r", ops.Source{Git: "https://github.com/acme/pub.git", Ref: "main"}); err != nil {
		t.Fatal(err)
	}
	var gitRan bool
	for _, e := range m.execs {
		if e[0] == cellA && len(e) > 1 && e[1] == "/usr/bin/git" {
			gitRan = true
		}
	}
	if !gitRan || m.imagePost > 0 && len(m.posts) > 0 && m.posts[len(m.posts)-1]["name"] != nil && strings.HasPrefix(fmt.Sprint(m.posts[len(m.posts)-1]["name"]), "b-") {
		t.Error("a public repository is fetched in the cell, as before, with no job instance")
	}
}

func TestGitFetchImageIsBuiltOnceAndPinned(t *testing.T) {
	m, b, f := jobEnvSetup(t)
	b.GitKeysDir = t.TempDir()
	m.imageFP = "fp-gitbuilt-0123456789abcdef"
	var apt []string
	m.exec = func(argv []string) (int, string) {
		if len(argv) > 0 && argv[0] == "/usr/bin/apt-get" {
			apt = append(apt, strings.Join(argv[1:], " "))
		}
		return 0, ""
	}
	// base image first (first pull is pinned), then the build of the fetch image
	sim := &gitSim{status: "ok"}
	sim.install(m, f)
	fp, err := b.gitFetchImage(context.Background(), cellA)
	if err != nil {
		t.Fatal(err)
	}
	if fp != m.imageFP || b.readPins()[gitImagePin].Fingerprint != fp {
		t.Errorf("pin: %v %v", fp, b.readPins())
	}
	if len(apt) != 3 || !strings.Contains(apt[1], "git") || !strings.Contains(apt[1], "openssh-client") || !strings.Contains(apt[1], "--no-install-recommends") {
		t.Errorf("apt calls: %v", apt)
	}
	var eg ops.Egress
	_ = json.Unmarshal([]byte(sim.cfg[keyEgress]), &eg)
	for _, a := range eg.Allow {
		if !strings.HasPrefix(a, "deb.debian.org:") && !strings.HasPrefix(a, "security.debian.org:") {
			t.Errorf("the image build may reach the Debian mirrors only, not %s", a)
		}
	}
	noJobLeft(t, m)
	n := len(apt)
	if again, err := b.gitFetchImage(context.Background(), cellA); err != nil || again != fp || len(apt) != n {
		t.Errorf("the second call must reuse the image: %v %v", again, err)
	}
}

func TestGitFetchImageBuildFailureLeavesNothing(t *testing.T) {
	m, b, f := jobEnvSetup(t)
	m.exec = func(argv []string) (int, string) {
		if len(argv) > 0 && argv[0] == "/usr/bin/apt-get" {
			return 100, ""
		}
		return 0, ""
	}
	(&gitSim{status: "ok"}).install(m, f)
	if _, err := b.gitFetchImage(context.Background(), cellA); codeOf(err) != ops.CodeGitFetchFailed {
		t.Fatalf("%v", err)
	}
	if _, ok := b.readPins()[gitImagePin]; ok {
		t.Error("a failed build must not be pinned")
	}
	noJobLeft(t, m)
}

func TestWorkloadDeleteRemovesTheDeployKey(t *testing.T) {
	_, b, _ := ociEnv(t)
	b.GitKeysDir = t.TempDir()
	ctx := context.Background()
	_, _ = b.GitKeyCreate(ctx, ops.GitKeyArgs{Cell: cellA, Service: svcImg})
	deployOK(t, b, imgDeploy())
	if _, err := b.WorkloadDelete(ctx, ops.WorkloadDeleteArgs{Cell: cellA, Service: svcImg}); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(filepath.Join(b.GitKeysDir, cellA, svcImg)); err == nil {
		t.Error("the deploy key must go with the service")
	}
}
