package incus

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"os"
	"path/filepath"
	"sort"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/registry"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/stackapprove"
)

// Stacks of pulled images (ADR-0030 phase 1a), mock-tested like the container services of oci_test.go. Nothing here ran against a
// real Incus (auf echtem Host ungetestet; the measured facts are in the ADR).

const (
	tStack  = "st-01jabcdefghjkmnpqrstvwxyz0"
	tRepo   = "ssh://git@github.com/acme/shop.git"
	tCommit = "0123456789abcdef0123456789abcdef01234567"
)

const tCompose = `services:
  app:
    image: nginx:1
    user: "1000:1000"
    command: ["nginx", "-g", "daemon off;"]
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

// stackImages resolves every tag to a digest derived from the repository name.
type stackImages struct{ n int }

func tDigest(repo string) string {
	s := sha256.Sum256([]byte(filepath.Base(repo)))
	return "sha256:" + hex.EncodeToString(s[:])
}

func (s *stackImages) Resolve(_ context.Context, ref ops.ImageRef) (registry.Image, error) {
	s.n++
	ref.Digest = tDigest(ref.Repo)
	return registry.Image{Ref: ref, OS: "linux", Arch: "amd64", User: "999", Compressed: 50 << 20, Layers: 3}, nil
}

type tSource struct {
	compose string
	err     error
	calls   int
}

func (s *tSource) Fetch(_ context.Context, f StackFetch) (StackRevision, error) {
	s.calls++
	if s.err != nil {
		return StackRevision{}, s.err
	}
	return StackRevision{Commit: f.Commit, Compose: []byte(s.compose)}, nil
}

// stackEnvSetup makes the mock host, a listed stack with a key, the three images approved and a source that serves tCompose.
func stackEnvSetup(t *testing.T) (*mockIncus, *Backend, *tSource) {
	t.Helper()
	m, b, _ := ociEnv(t)
	b.Images = &stackImages{}
	setApproved(t, b, "postgres@"+tDigest("postgres"), "redis@"+tDigest("redis"), "nginx@"+tDigest("nginx"))
	dir := t.TempDir()
	_ = os.Chmod(dir, 0o755) // the list must not sit in a directory only its owner can enter... and must not be writable by others
	b.StackKeys = stackapprove.KeyStore{Dir: filepath.Join(dir, "keys"), UID: os.Geteuid()}
	key, err := b.StackKeys.Create(tStack)
	if err != nil {
		t.Fatal(err)
	}
	list := filepath.Join(dir, "approved-stacks")
	if err := os.WriteFile(list, []byte("stack "+tStack+" repo "+tRepo+" ref refs/heads/main key "+key.Fingerprint+"\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	_ = os.Chmod(list, 0o644)
	b.StackApproved = stackapprove.FromFile(list, stackapprove.Policy{UID: os.Geteuid(), SignersDir: filepath.Join(dir, "signers")})
	src := &tSource{compose: tCompose}
	b.StackSource = src
	return m, b, src
}

func stackDeployArgs(compose string) ops.DeployArgs {
	sum := sha256.Sum256([]byte(compose))
	lim := ops.Limits{CPU: 1, MemoryMB: 256, DiskGB: 2}
	return ops.DeployArgs{Cell: cellA, Service: svcImg, Label: "Shop", Kind: "app", Runtime: "compose",
		Source: &ops.Source{Git: tRepo, Ref: tCommit},
		Env:    ops.Env{Nested: map[string]map[string]string{"app": {"DB_PASSWORD": "s3cret-pw"}, "db": {"DB_PASSWORD": "s3cret-pw"}}},
		Stack: &ops.StackDeploy{ID: tStack, Ref: "refs/heads/main", Commit: tCommit, ComposeSHA256: hex.EncodeToString(sum[:]),
			Services: map[string]ops.StackServiceSpec{
				"app":   {Limits: lim, RoutePort: 8080},
				"db":    {Limits: ops.Limits{CPU: 1, MemoryMB: 512, DiskGB: 5}},
				"redis": {Limits: lim},
			},
			Volumes: map[string]ops.StackVolumeSpec{"pgdata": {SizeGB: 3}},
			Egress:  []string{"api.example.com:443"}}}
}

func stackInstances(m *mockIncus) map[string]map[string]string { // compose service -> config
	out := map[string]map[string]string{}
	for _, cfg := range serviceInstances(m) {
		if cfg[keyStack] != "" {
			out[cfg[keyCompose]] = cfg
		}
	}
	return out
}

func TestStackDeployCreatesOneInstancePerServiceOnItsOwnNetwork(t *testing.T) {
	m, b, src := stackEnvSetup(t)
	f := freshFake(b)
	a := stackDeployArgs(tCompose)
	res, err := b.WorkloadDeploy(context.Background(), a)
	if err != nil || res.Outcome != "switched" || !res.Verified {
		t.Fatalf("deploy: %+v %v", res, err)
	}
	if src.calls != 1 || len(res.Services) != 3 {
		t.Fatalf("source calls %d, services %+v", src.calls, res.Services)
	}
	insts := stackInstances(m)
	if len(insts) != 3 {
		t.Fatalf("instances: %v", insts)
	}
	if len(m.networks) != 1 {
		t.Fatalf("networks: %v", m.networks)
	}
	var netName string
	for n := range m.networks {
		netName = n
	}
	if !stackNetName.MatchString(netName) || strings.Contains(netName, tStack) {
		t.Errorf("network name %q must be opaque", netName)
	}
	nc := m.networks[netName]["config"].(map[string]string)
	if nc["ipv4.nat"] != "false" || nc["ipv6.address"] != "none" || nc[keyStack] != tStack {
		t.Errorf("network config: %v", nc)
	}
	for _, want := range []string{"host-record=app,", "host-record=db,", "host-record=redis,"} {
		if !strings.Contains(nc["raw.dnsmasq"], want) {
			t.Errorf("dnsmasq lacks %s: %q", want, nc["raw.dnsmasq"])
		}
	}
	seen := map[string]bool{}
	for svc, cfg := range insts {
		name := ""
		for n, c := range m.instances {
			if cfg[keyIP] == c["config"].(map[string]string)[keyIP] && c["config"].(map[string]string)[keyCompose] == svc {
				name = n
			}
		}
		if !opaqueInst.MatchString(name) || strings.Contains(name, svc) {
			t.Errorf("instance name %q must be opaque", name)
		}
		if cfg[keyStackNet] != netName || cfg[keyParent] != cellA || cfg[keyService] != svcImg || cfg["security.privileged"] != "false" || cfg[keyDigest] != tDigest(strings.Split(map[string]string{"app": "nginx", "db": "postgres", "redis": "redis"}[svc], "/")[0]) {
			t.Errorf("%s config: %v", svc, cfg)
		}
		nic := m.instances[name]["expanded_devices"].(map[string]any)["eth0"].(map[string]string)
		if nic["network"] != netName || nic["security.port_isolation"] != "" {
			t.Errorf("%s nic: %v", svc, nic)
		}
		if seen[cfg[keyIP]] {
			t.Errorf("address %s twice", cfg[keyIP])
		}
		seen[cfg[keyIP]] = true
		if strings.Contains(cfg["oci.entrypoint"], "s3cret") {
			t.Errorf("a secret in the entrypoint")
		}
	}
	if e := insts["app"]["oci.entrypoint"]; e != "nginx -g 'daemon off;'" {
		t.Errorf("entrypoint %q", e)
	}
	if insts["app"]["oci.uid"] != "1000" || insts["app"]["oci.gid"] != "1000" {
		t.Errorf("uid/gid: %v", insts["app"])
	}
	if insts["db"]["environment.POSTGRES_PASSWORD"] != "s3cret-pw" || insts["app"]["environment.DATABASE_URL"] != "postgres://app:s3cret-pw@db:5432/app" {
		t.Errorf("env: db=%v app=%v", insts["db"], insts["app"])
	}
	if len(m.volumes) != 1 {
		t.Fatalf("volumes: %v", m.volumes)
	}
	for _, v := range m.volumes {
		if v["config"].(map[string]string)["size"] != "3GiB" {
			t.Errorf("volume: %v", v)
		}
	}
	// the rules (instances, stack rules and the edge access to the routed service) go in one transaction before the first start
	var ruleset string
	for i, c := range f.Calls {
		if c == "/usr/sbin/nft -f -" {
			ruleset = string(f.Stdin[i])
		}
	}
	appIP := insts["app"][keyIP]
	for _, want := range []string{"table inet opennexus {", `iifname "` + netName + `" drop`, "ip daddr " + appIP + " tcp dport 8080", "masquerade"} {
		if !strings.Contains(ruleset, want) {
			t.Errorf("ruleset lacks %q:\n%s", want, ruleset)
		}
	}
	// status: the whole stack and one service
	st, err := b.WorkloadStatus(context.Background(), ops.ServiceRef{Cell: cellA, Service: svcImg})
	if err != nil || st.State != "running" || len(st.Services) != 3 {
		t.Fatalf("status: %+v %v", st, err)
	}
	one, err := b.WorkloadStatus(context.Background(), ops.ServiceRef{Cell: cellA, Service: svcImg, ComposeService: "db"})
	if err != nil || one.State != "running" || one.Services != nil {
		t.Fatalf("status of one: %+v %v", one, err)
	}
	if _, err := b.WorkloadStatus(context.Background(), ops.ServiceRef{Cell: cellA, Service: svcImg, ComposeService: "nope"}); code(err) != ops.CodeServiceNotFound {
		t.Errorf("unknown compose service: %v", err)
	}
}

func TestStackDeployStartsInDependsOnOrder(t *testing.T) {
	m, b, _ := stackEnvSetup(t)
	var order []string
	m.startFails = func(in map[string]any) string {
		if cfg := in["config"].(map[string]string); cfg[keyStack] != "" {
			order = append(order, cfg[keyCompose])
		}
		return ""
	}
	if _, err := b.WorkloadDeploy(context.Background(), stackDeployArgs(tCompose)); err != nil {
		t.Fatal(err)
	}
	pos := map[string]int{}
	for i, n := range order {
		pos[n] = i
	}
	if len(pos) != 3 || pos["db"] > pos["app"] || pos["redis"] > pos["app"] {
		t.Errorf("start order %v: app must come after db and redis", order)
	}
}

func TestStackDeployRefusesVariablesTheStoreLacks(t *testing.T) {
	m, b, _ := stackEnvSetup(t)
	a := stackDeployArgs(tCompose)
	a.Env.Nested = map[string]map[string]string{"app": {}, "db": {"DB_PASSWORD": "set"}} // app has no DB_PASSWORD
	_, err := b.WorkloadDeploy(context.Background(), a)
	oe, _ := err.(*ops.Error)
	if oe == nil || oe.Code != ops.CodeStackVariablesMissing || oe.Params["variables"] != "app.DB_PASSWORD" {
		t.Fatalf("want stack.variables_missing for app.DB_PASSWORD, got %v", err)
	}
	if oe.Status() != 422 || strings.Contains(oe.Message, "set") && strings.Contains(oe.Message, "s3cret") {
		t.Errorf("status %d", oe.Status())
	}
	if len(serviceInstances(m)) != 0 || len(m.networks) != 0 || len(m.volumes) != 0 {
		t.Error("a refused deploy must leave nothing behind")
	}
	// nothing at all provided: every service.NAME is listed once
	a.Env.Nested = nil
	_, err = b.WorkloadDeploy(context.Background(), a)
	if oe, _ := err.(*ops.Error); oe == nil || oe.Params["variables"] != "app.DB_PASSWORD,db.DB_PASSWORD" {
		t.Fatalf("got %v", err)
	}
	// an explicitly empty value is the operator's choice
	a.Env.Nested = map[string]map[string]string{"app": {"DB_PASSWORD": ""}, "db": {"DB_PASSWORD": ""}}
	if res, err := b.WorkloadDeploy(context.Background(), a); err != nil || res.Outcome != "switched" {
		t.Fatalf("empty but provided must deploy: %+v %v", res, err)
	}
}

func TestStackDeployRefusals(t *testing.T) {
	ctx := context.Background()
	t.Run("build is not yet implemented and changes nothing", func(t *testing.T) {
		m, b, src := stackEnvSetup(t)
		compose := strings.Replace(tCompose, "image: nginx:1", "build: .", 1)
		src.compose = compose
		_, err := b.WorkloadDeploy(ctx, stackDeployArgs(compose))
		oe, _ := err.(*ops.Error)
		if oe == nil || oe.Code != ops.CodeBackend || oe.Params["reason"] != "build" {
			t.Fatalf("want backend.error reason build, got %v", err)
		}
		if len(serviceInstances(m)) != 0 || len(m.networks) != 0 || len(m.volumes) != 0 {
			t.Error("a refused build must leave nothing behind")
		}
	})
	t.Run("without a source the fetch is not yet implemented", func(t *testing.T) {
		_, b, _ := stackEnvSetup(t)
		b.StackSource = nil
		_, err := b.WorkloadDeploy(ctx, stackDeployArgs(tCompose))
		if oe, _ := err.(*ops.Error); oe == nil || oe.Code != ops.CodeBackend || oe.Params["reason"] != "fetch" {
			t.Fatalf("got %v", err)
		}
	})
	t.Run("an unlisted stack is refused before anything", func(t *testing.T) {
		_, b, src := stackEnvSetup(t)
		b.StackApproved = nil
		if _, err := b.WorkloadDeploy(ctx, stackDeployArgs(tCompose)); code(err) != ops.CodeStackNotApproved || src.calls != 0 {
			t.Fatalf("got %v, fetches %d", err, src.calls)
		}
	})
	t.Run("another repository than the listed one", func(t *testing.T) {
		_, b, src := stackEnvSetup(t)
		a := stackDeployArgs(tCompose)
		a.Source.Git = "ssh://git@github.com/evil/shop.git"
		if _, err := b.WorkloadDeploy(ctx, a); code(err) != ops.CodeStackNotApproved || src.calls != 0 {
			t.Fatalf("got %v", err)
		}
	})
	t.Run("a ref that is not the approved rule", func(t *testing.T) {
		_, b, _ := stackEnvSetup(t)
		a := stackDeployArgs(tCompose)
		a.Stack.Ref = "refs/heads/evil"
		if _, err := b.WorkloadDeploy(ctx, a); code(err) != ops.CodeStackRefNotAllowed {
			t.Fatalf("got %v", err)
		}
	})
	t.Run("no deploy key on the node", func(t *testing.T) {
		_, b, _ := stackEnvSetup(t)
		if _, err := b.StackKeyDelete(ctx, ops.StackKeyArgs{StackID: tStack}); err != nil {
			t.Fatal(err)
		}
		if _, err := b.WorkloadDeploy(ctx, stackDeployArgs(tCompose)); code(err) != ops.CodeStackKeyMissing {
			t.Fatalf("got %v", err)
		}
	})
	t.Run("the compose file must be the one that was approved by hash", func(t *testing.T) {
		m, b, src := stackEnvSetup(t)
		src.compose = tCompose + "# changed\n"
		if _, err := b.WorkloadDeploy(ctx, stackDeployArgs(tCompose)); code(err) != ops.CodeArgsInvalid {
			t.Fatalf("got %v", err)
		}
		if len(serviceInstances(m)) != 0 {
			t.Error("nothing may be created")
		}
	})
	t.Run("the set of unapproved images is answered at once", func(t *testing.T) {
		m, b, _ := stackEnvSetup(t)
		setApproved(t, b, "nginx@"+tDigest("nginx"))
		_, err := b.WorkloadDeploy(ctx, stackDeployArgs(tCompose))
		oe, _ := err.(*ops.Error)
		if oe == nil || oe.Code != ops.CodeImageNotApproved {
			t.Fatalf("got %v", err)
		}
		imgs, _ := oe.Params["images"].([]string)
		sort.Strings(imgs)
		if len(imgs) != 2 || !strings.Contains(imgs[0], "postgres@") || !strings.Contains(imgs[1], "redis@") {
			t.Errorf("missing set: %v", oe.Params)
		}
		if len(serviceInstances(m)) != 0 || len(m.networks) != 0 {
			t.Error("nothing may be created")
		}
	})
	t.Run("stack.services must match the compose file", func(t *testing.T) {
		_, b, _ := stackEnvSetup(t)
		a := stackDeployArgs(tCompose)
		delete(a.Stack.Services, "redis")
		if _, err := b.WorkloadDeploy(ctx, a); code(err) != ops.CodeArgsInvalid {
			t.Fatalf("got %v", err)
		}
	})
	t.Run("a stack never runs in the hardened tier", func(t *testing.T) {
		m, b, _ := stackEnvSetup(t)
		m.instances[cellA]["config"].(map[string]string)[keyIsol] = "hardened"
		if _, err := b.WorkloadDeploy(ctx, stackDeployArgs(tCompose)); code(err) != ops.CodeRuntimeUnsupportedTier {
			t.Fatalf("got %v", err)
		}
	})
}

func TestStackLifecycleOfWholeStackAndOneService(t *testing.T) {
	ctx := context.Background()
	m, b, _ := stackEnvSetup(t)
	if _, err := b.WorkloadDeploy(ctx, stackDeployArgs(tCompose)); err != nil {
		t.Fatal(err)
	}
	ref := ops.ServiceRef{Cell: cellA, Service: svcImg}
	st, err := b.WorkloadStop(ctx, ops.ServiceRef{Cell: cellA, Service: svcImg, ComposeService: "redis"})
	if err != nil || st.State != "stopped" {
		t.Fatalf("stop one: %+v %v", st, err)
	}
	all, _ := b.WorkloadStatus(ctx, ref)
	if all.State == "running" || len(all.Services) != 3 {
		t.Errorf("one stopped service: %+v", all)
	}
	if st, err = b.WorkloadStop(ctx, ref); err != nil || st.State != "stopped" {
		t.Fatalf("stop all: %+v %v", st, err)
	}
	for svc, cfg := range stackInstances(m) {
		if cfg[keyWant] != "false" {
			t.Errorf("%s still wanted running", svc)
		}
	}
	if st, err = b.WorkloadStart(ctx, ref); err != nil || st.State != "running" {
		t.Fatalf("start all: %+v %v", st, err)
	}
	if st, err = b.WorkloadRestart(ctx, ops.RestartArgs{Cell: cellA, Service: svcImg, ComposeService: "db"}); err != nil || st.State != "running" {
		t.Fatalf("restart one: %+v %v", st, err)
	}
	// env: nested only, names of the stack only, rewritten from the templates of the file
	if _, err := b.WorkloadRestart(ctx, ops.RestartArgs{Cell: cellA, Service: svcImg, Env: &ops.Env{Flat: map[string]string{"A": "b"}}}); code(err) != ops.CodeArgsInvalid {
		t.Errorf("flat env on a stack: %v", err)
	}
	if _, err := b.WorkloadRestart(ctx, ops.RestartArgs{Cell: cellA, Service: svcImg, Env: &ops.Env{Nested: map[string]map[string]string{"nope": {"A": "b"}}}}); code(err) != ops.CodeArgsInvalid {
		t.Errorf("env of an unknown service: %v", err)
	}
	if _, err := b.WorkloadRestart(ctx, ops.RestartArgs{Cell: cellA, Service: svcImg, Env: &ops.Env{Nested: map[string]map[string]string{"db": {"DB_PASSWORD": "new-pw"}}}}); err != nil {
		t.Fatalf("restart with env: %v", err)
	}
	if got := stackInstances(m)["db"]["environment.POSTGRES_PASSWORD"]; got != "new-pw" {
		t.Errorf("env after restart: %q", got)
	}
	// logs: one log per compose service, so composeService is required
	m.console = map[string]string{}
	if _, err := b.WorkloadLogs(ctx, ops.LogsArgs{Cell: cellA, Service: svcImg, Lines: 10}); code(err) != ops.CodeArgsInvalid {
		t.Errorf("logs of a whole stack: %v", err)
	}
	if _, err := b.WorkloadLogs(ctx, ops.LogsArgs{Cell: cellA, Service: svcImg, ComposeService: "db", Lines: 10}); err != nil {
		t.Errorf("logs of db: %v", err)
	}
}

func TestStackDeleteKeepsVolumesAndRemovesTheNetwork(t *testing.T) {
	ctx := context.Background()
	m, b, _ := stackEnvSetup(t)
	if _, err := b.WorkloadDeploy(ctx, stackDeployArgs(tCompose)); err != nil {
		t.Fatal(err)
	}
	if _, err := b.WorkloadDelete(ctx, ops.WorkloadDeleteArgs{Cell: cellA, Service: svcImg, ComposeService: "redis"}); err != nil {
		t.Fatal(err)
	}
	if got := stackInstances(m); len(got) != 2 || got["redis"] != nil {
		t.Fatalf("after deleting one: %v", got)
	}
	if st, _ := b.WorkloadStatus(ctx, ops.ServiceRef{Cell: cellA, Service: svcImg}); len(st.Services) != 2 {
		t.Errorf("status after deleting one: %+v", st)
	}
	if _, err := b.WorkloadDelete(ctx, ops.WorkloadDeleteArgs{Cell: cellA, Service: svcImg}); err != nil {
		t.Fatal(err)
	}
	if len(stackInstances(m)) != 0 || len(m.networks) != 0 {
		t.Errorf("instances %v networks %v", stackInstances(m), m.networks)
	}
	if len(m.volumes) != 1 {
		t.Errorf("the data volume must survive a delete without purgeData: %v", m.volumes)
	}
}

func TestStackRedeployAdoptsTheVolumeAndReplacesTheInstances(t *testing.T) {
	ctx := context.Background()
	m, b, _ := stackEnvSetup(t)
	if _, err := b.WorkloadDeploy(ctx, stackDeployArgs(tCompose)); err != nil {
		t.Fatal(err)
	}
	var first []string
	for n, c := range serviceInstances(m) {
		if c[keyStack] != "" {
			first = append(first, n)
		}
	}
	vols := map[string]bool{}
	for v := range m.volumes {
		vols[v] = true
	}
	res, err := b.WorkloadDeploy(ctx, stackDeployArgs(tCompose))
	if err != nil || res.Outcome != "switched" {
		t.Fatalf("redeploy: %+v %v", res, err)
	}
	if len(m.volumes) != 1 {
		t.Fatalf("volumes: %v", m.volumes)
	}
	for v := range m.volumes {
		if !vols[v] {
			t.Errorf("the volume %s was not adopted by name", v)
		}
	}
	for _, n := range first {
		if m.instances[n] != nil {
			t.Errorf("the old instance %s must be gone", n)
		}
	}
	if len(stackInstances(m)) != 3 || len(m.networks) != 1 {
		t.Errorf("instances %d networks %d", len(stackInstances(m)), len(m.networks))
	}
	if len(m.volSnaps) == 0 {
		t.Error("the volume must be snapshotted before the switch")
	}
}

func TestStackFailedRedeployRestoresTheOldStack(t *testing.T) {
	ctx := context.Background()
	m, b, _ := stackEnvSetup(t)
	if _, err := b.WorkloadDeploy(ctx, stackDeployArgs(tCompose)); err != nil {
		t.Fatal(err)
	}
	old := map[string]bool{}
	for n, c := range serviceInstances(m) {
		if c[keyStack] != "" {
			old[n] = true
		}
	}
	m.exec = func(argv []string) (int, string) { // the new db never becomes healthy
		if len(argv) > 0 && argv[0] == "pg_isready" {
			return 1, ""
		}
		return 0, ""
	}
	res, err := b.WorkloadDeploy(ctx, stackDeployArgs(tCompose))
	if err != nil || res.Outcome != "rolled_back" || res.Verified {
		t.Fatalf("failed redeploy: %+v %v", res, err)
	}
	now := map[string]bool{}
	for n, c := range serviceInstances(m) {
		if c[keyStack] != "" {
			now[n] = true
		}
	}
	if len(now) != len(old) {
		t.Fatalf("instances after rollback: %v (before %v)", now, old)
	}
	for n := range now {
		if !old[n] {
			t.Errorf("new instance %s survived the rollback", n)
		}
	}
	if len(m.volumes) != 1 {
		t.Errorf("volumes: %v", m.volumes)
	}
	st, _ := b.WorkloadStatus(ctx, ops.ServiceRef{Cell: cellA, Service: svcImg})
	if len(st.Services) != 3 {
		t.Errorf("status: %+v", st)
	}
}

func TestStackFirstFailedDeployLeavesNoNetworkBehind(t *testing.T) {
	ctx := context.Background()
	m, b, _ := stackEnvSetup(t)
	m.exec = func(argv []string) (int, string) {
		if len(argv) > 0 && argv[0] == "pg_isready" {
			return 1, ""
		}
		return 0, ""
	}
	res, err := b.WorkloadDeploy(ctx, stackDeployArgs(tCompose))
	if err != nil || res.Outcome != "rolled_back" {
		t.Fatalf("got %+v %v", res, err)
	}
	if len(stackInstances(m)) != 0 || len(m.networks) != 0 {
		t.Errorf("instances %v networks %v", stackInstances(m), m.networks)
	}
}

func TestStackRevokedApprovalHaltsTheInstances(t *testing.T) {
	ctx := context.Background()
	m, b, _ := stackEnvSetup(t)
	if _, err := b.WorkloadDeploy(ctx, stackDeployArgs(tCompose)); err != nil {
		t.Fatal(err)
	}
	b.StackApproved = func() *stackapprove.List { return &stackapprove.List{State: stackapprove.StateOK} } // the stack is gone from the list
	stopped, err := b.ReconcileApprovals(ctx)
	if err != nil || len(stopped) != 3 {
		t.Fatalf("stopped %v %v", stopped, err)
	}
	for svc, cfg := range stackInstances(m) {
		if cfg[keyWant] == "true" {
			t.Errorf("%s still wanted", svc)
		}
	}
	if _, err := b.WorkloadStart(ctx, ops.ServiceRef{Cell: cellA, Service: svcImg}); code(err) != ops.CodeStackNotApproved {
		t.Errorf("start of a revoked stack: %v", err)
	}
}

func TestStackNetworkAllowlist(t *testing.T) {
	_, b, _ := stackEnvSetup(t)
	nic := func(net string, extra map[string]string) map[string]string {
		d := map[string]string{"type": "nic", "network": net, "name": "eth0", "ipv4.address": "10.80.0.34"}
		for k, v := range nicFilters {
			d[k] = v
		}
		for k, v := range extra {
			d[k] = v
		}
		return d
	}
	stackCfg := map[string]string{keyStack: tStack, keyStackNet: "n-abcdefghjkmn"}
	if !b.nicAllowed(nic("n-abcdefghjkmn", nil), stackCfg) {
		t.Error("a stack instance may sit on its own stack network")
	}
	for name, d := range map[string]map[string]string{
		"another stack network": nic("n-zzzzzzzzzzzz", nil),
		"the cell bridge":       nic(b.Network, nil),
		"port isolation":        nic("n-abcdefghjkmn", map[string]string{"security.port_isolation": "true"}),
		"a parent device":       nic("n-abcdefghjkmn", map[string]string{"parent": "eth0"}),
		"an unfiltered nic":     nic("n-abcdefghjkmn", map[string]string{"security.mac_filtering": "false"}),
	} {
		if b.nicAllowed(d, stackCfg) {
			t.Errorf("%s must be refused", name)
		}
	}
	// a stack instance whose config names the cell bridge as its stack network is refused as well
	if b.nicAllowed(nic(b.Network, nil), map[string]string{keyStack: tStack, keyStackNet: b.Network}) {
		t.Error("the cell bridge is never a stack network")
	}
	// a cell service (no stack key) can never sit on a stack network
	if b.nicAllowed(nic("n-abcdefghjkmn", map[string]string{"security.port_isolation": "true"}), map[string]string{}) {
		t.Error("a cell service on a stack network must be refused")
	}
}

func TestStackKeyOpsThroughTheBackend(t *testing.T) {
	ctx := context.Background()
	_, b, _ := stackEnvSetup(t)
	k1, err := b.StackKeyCreate(ctx, ops.StackKeyArgs{StackID: tStack})
	if err != nil || !strings.HasPrefix(k1.PublicKey, "ssh-ed25519 ") || !strings.HasPrefix(k1.Fingerprint, "SHA256:") {
		t.Fatalf("%+v %v", k1, err)
	}
	if k2, _ := b.StackKeyCreate(ctx, ops.StackKeyArgs{StackID: tStack}); k2.Fingerprint != k1.Fingerprint {
		t.Error("create is idempotent")
	}
	r, err := b.StackKeyRotate(ctx, ops.StackKeyArgs{StackID: tStack})
	if err != nil || !r.Pending || r.Fingerprint == k1.Fingerprint {
		t.Fatalf("rotate: %+v %v", r, err)
	}
	if _, err := b.StackKeyDelete(ctx, ops.StackKeyArgs{StackID: tStack}); err != nil {
		t.Fatal(err)
	}
	if _, err := b.StackKeyDelete(ctx, ops.StackKeyArgs{StackID: tStack}); err != nil {
		t.Errorf("delete is idempotent: %v", err)
	}
	if _, err := b.StackKeyRotate(ctx, ops.StackKeyArgs{StackID: tStack}); code(err) != ops.CodeStackKeyMissing {
		t.Errorf("rotate without a key: %v", err)
	}
	res, err := b.StackApprovals(ctx, ops.NoArgs{})
	if err != nil || len(res.Entries) != 1 || res.Entries[0].StackID != tStack {
		t.Errorf("approvals: %+v %v", res, err)
	}
}

func TestComposeServiceOnANormalServiceIsRefused(t *testing.T) {
	ctx := context.Background()
	_, b, _ := ociEnv(t)
	deployOK(t, b, imgDeploy())
	if _, err := b.WorkloadStatus(ctx, ops.ServiceRef{Cell: cellA, Service: svcImg, ComposeService: "db"}); code(err) != ops.CodeArgsInvalid {
		t.Errorf("status: %v", err)
	}
	if _, err := b.WorkloadDelete(ctx, ops.WorkloadDeleteArgs{Cell: cellA, Service: svcImg, ComposeService: "db"}); code(err) != ops.CodeArgsInvalid {
		t.Errorf("delete: %v", err)
	}
}
