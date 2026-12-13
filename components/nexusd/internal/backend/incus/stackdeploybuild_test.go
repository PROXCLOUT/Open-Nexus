package incus

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"fmt"
	"strings"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/hostexec"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/stackregistry"
)

// chainStarts lets the fetch and the build simulation share the one onStart hook of the mock.
func chainStarts(m *mockIncus, hooks ...func(string, map[string]any)) {
	m.onStart = func(name string, in map[string]any) {
		for _, h := range hooks {
			h(name, in)
		}
	}
}

// deployWithBuild: "app (build) + postgres:16 + redis:7" end to end through the real fetch and build jobs (mock instances).
func deployWithBuild(t *testing.T) (*mockIncus, *Backend, *hostexec.Fake, *kanikoSim, *stackregistry.Store, ops.DeployArgs) {
	t.Helper()
	m, b, f, k, st := buildEnvSetup(t)
	fs := &fetchSim{status: "ok", commit: tCommit, archive: repoTar(map[string]string{"compose.yaml": tBuildCompose, "app/Dockerfile.prod": "FROM busybox\n"})}
	fs.install(m, f)
	fh := m.onStart
	k.install(m)
	chainStarts(m, fh, m.onStart)
	return m, b, f, k, st, stackDeployArgs(tBuildCompose)
}

func TestStackDeployBuildsAndStartsFromTheLocalRegistry(t *testing.T) {
	m, b, _, k, st, a := deployWithBuild(t)
	res, err := b.WorkloadDeploy(context.Background(), a)
	if err != nil {
		t.Fatal(err)
	}
	if len(res.Services) != 3 || k.starts != 1 {
		t.Fatalf("services %+v, builds %d", res.Services, k.starts)
	}
	insts := stackInstances(m)
	app := insts["app"]
	img := st.Images()
	if len(img) != 1 {
		t.Fatalf("store: %+v", img)
	}
	if app[keyBuilt] != tCommit || app[keyDigest] != img[0].Digest || app[keyImage] != "opennexus-local/"+tStack+"/app" {
		t.Errorf("app config: %v", app)
	}
	if insts["db"][keyBuilt] != "" || insts["db"][keyImage] != "docker.io/library/postgres" {
		t.Errorf("a pulled service has no built marker: %v", insts["db"])
	}
	var local map[string]any
	for _, p := range m.ociPulls {
		if p["source"].(map[string]any)["server"] == "https://"+tRegAddr {
			local = p
		}
	}
	if local == nil || !strings.HasPrefix(fmt.Sprint(local["source"].(map[string]any)["alias"]), tStack+"/app@sha256:") {
		t.Errorf("the built image must be pulled from the local registry by digest: %v", local)
	}
	noJobLeft(t, m)
	// only this stack may start the built image: the same digest on another stack's instance is refused
	in := instance{Name: "x", Config: map[string]string{keyStack: "st-02jabcdefghjkmnpqrstvwxyz0", keyBuilt: tCommit, keyDigest: img[0].Digest, keyImage: app[keyImage]}}
	if err := b.checkApproved(in); err == nil {
		t.Error("another stack must not start a built image of this stack")
	}
	in.Config[keyStack] = tStack
	if err := b.checkApproved(in); err != nil {
		t.Errorf("the own stack: %v", err)
	}
	// a second deploy of the same commit finds the finished build
	if _, err := b.WorkloadDeploy(context.Background(), a); err != nil || k.starts != 1 {
		t.Fatalf("redeploy: %v builds=%d", err, k.starts)
	}
}

func TestStackDeployBuildFailureChangesNothing(t *testing.T) {
	for name, mut := range map[string]func(*kanikoSim){
		"failed":  func(k *kanikoSim) { k.noOut = true; k.console = "error" },
		"oom":     func(k *kanikoSim) { k.noOut = true; k.console = "Killed" },
		"timeout": func(k *kanikoSim) { k.hang = true },
	} {
		t.Run(name, func(t *testing.T) {
			m, b, _, k, st, a := deployWithBuild(t)
			b.StackBuildTimeout = 80 * time.Millisecond
			mut(k)
			if _, err := b.WorkloadDeploy(context.Background(), a); err == nil {
				t.Fatal("the deploy must fail")
			}
			if len(stackInstances(m)) != 0 || len(m.networks) != 0 || len(m.volumes) != 0 || len(st.Images()) != 0 {
				t.Errorf("a failed build must leave nothing: inst=%d nets=%d vols=%d", len(stackInstances(m)), len(m.networks), len(m.volumes))
			}
			noJobLeft(t, m)
		})
	}
}

func TestStackDeployBuildWithoutBuilderStillSaysBuild(t *testing.T) {
	m, b, _, _, _, a := deployWithBuild(t)
	b.StackBuildImage = ""
	_, err := b.WorkloadDeploy(context.Background(), a)
	if oe, ok := err.(*ops.Error); !ok || oe.Params["reason"] != "build" {
		t.Fatalf("want reason build: %v", err)
	}
	if len(stackInstances(m)) != 0 || len(m.networks) != 0 {
		t.Error("nothing may be created")
	}
}

func TestStackInspect(t *testing.T) {
	m, b, f := jobEnvSetup(t)
	fs := &fetchSim{status: "ok", commit: tCommit, archive: repoTar(map[string]string{"compose.yaml": tBuildCompose, ".env": "A=1", "app/Dockerfile.prod": "x"})}
	fs.install(m, f)
	setApproved(t, b, "redis@"+tDigest("redis"), tFetchRef+"@"+tDigest("alpine/git")) // postgres is not approved
	args := ops.StackInspectArgs{Cell: cellA, StackID: tStack, Repo: tRepo, Ref: "refs/heads/main"}
	res, err := b.StackInspect(context.Background(), args)
	if err != nil {
		t.Fatal(err)
	}
	sum := sha256.Sum256([]byte(tBuildCompose))
	if res.Commit != tCommit || res.ComposeSHA256 != hex.EncodeToString(sum[:]) || len(res.Violations) != 0 || res.Compose == nil {
		t.Fatalf("result: %+v", res)
	}
	got := map[string]bool{}
	for _, i := range res.Images {
		got[i.Service] = i.Approved
		if i.Digest == "" {
			t.Errorf("%s has no digest", i.Service)
		}
	}
	if len(got) != 2 || got["db"] || !got["redis"] {
		t.Errorf("images: %+v", res.Images)
	}
	if len(res.Builds) != 1 || res.Builds[0].Service != "app" || res.Builds[0].Context != "app" || res.Builds[0].Dockerfile != "Dockerfile.prod" {
		t.Errorf("builds: %+v", res.Builds)
	}
	if strings.Join(res.Warnings, ",") != ops.StackWarnDotenvInRepo {
		t.Errorf("warnings: %v", res.Warnings)
	}
	if len(stackInstances(m)) != 0 || len(m.networks) != 0 || len(m.volumes) != 0 {
		t.Error("inspect must not leave instances, networks or volumes")
	}
	noJobLeft(t, m)
	args.Repo = "ssh://git@github.com/acme/other.git"
	if _, err := b.StackInspect(context.Background(), args); err == nil {
		t.Error("another repository must be refused")
	}
	args.Repo, args.StackID = tRepo, "st-02jabcdefghjkmnpqrstvwxyz0"
	if _, err := b.StackInspect(context.Background(), args); codeOf(err) != ops.CodeStackNotApproved {
		t.Errorf("unlisted stack: %v", err)
	}
}

func TestStackInspectReportsViolationsAndNothingElse(t *testing.T) {
	m, b, f := jobEnvSetup(t)
	bad := "services:\n  app:\n    image: nginx:1\n    privileged: true\n"
	fs := &fetchSim{status: "ok", commit: tCommit, archive: repoTar(map[string]string{"compose.yaml": bad})}
	fs.install(m, f)
	res, err := b.StackInspect(context.Background(), ops.StackInspectArgs{Cell: cellA, StackID: tStack, Repo: tRepo, Ref: "refs/heads/main"})
	if err != nil {
		t.Fatal(err)
	}
	if len(res.Violations) == 0 || res.Compose != nil || len(res.Images) != 0 {
		t.Fatalf("a violating file reports only the violations: %+v", res)
	}
}

// The probe of a key rotation is a fetch with the NEXT key: promoted when it passes, pending when it does not.
func TestKeyRotationProbeIsAFetchWithTheNextKey(t *testing.T) {
	m, b, f := jobEnvSetup(t)
	fs := &fetchSim{status: "failed"}
	fs.install(m, f)
	ctx := context.Background()
	first, err := b.StackKeyRotate(ctx, ops.StackKeyArgs{StackID: tStack})
	if err != nil || !first.Pending {
		t.Fatalf("first rotate: %+v %v", first, err)
	}
	if r, _ := b.StackKeyRotate(ctx, ops.StackKeyArgs{StackID: tStack}); !r.Pending {
		t.Fatal("a failing probe must not promote")
	}
	noJobLeft(t, m)
	fs.status, fs.commit, fs.archive = "ok", tCommit, repoTar(map[string]string{"compose.yaml": tCompose})
	done, err := b.StackKeyRotate(ctx, ops.StackKeyArgs{StackID: tStack})
	if err != nil || done.Pending || done.Fingerprint != first.Fingerprint {
		t.Fatalf("promotion: %+v %v", done, err)
	}
	if _, has := fs.cfg[keyParent]; has {
		t.Error("a probe belongs to no cell")
	}
	noJobLeft(t, m)
}
