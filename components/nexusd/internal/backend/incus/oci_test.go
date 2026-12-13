package incus

import (
	"context"
	"encoding/json"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/imageapproval"
	"os"
	"path/filepath"
	"sort"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/hostexec"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/registry"
)

// Container services (ADR-0028), mock-tested: the Incus API is the mock of mock_test.go, the registry a fake resolver. Nothing
// here ran against a real Incus with OCI support (auf echtem Host ungetestet).

const (
	svcImg  = "s-01h00000000000000000000009"
	svcImg2 = "s-01h0000000000000000000000a"
)

var imgDigest = "sha256:" + strings.Repeat("a", 64)

type fakeImages struct {
	img registry.Image
	err error
	n   int
}

func (f *fakeImages) Resolve(_ context.Context, ref ops.ImageRef) (registry.Image, error) {
	f.n++
	if f.err != nil {
		return registry.Image{}, f.err
	}
	img := f.img
	img.Ref = ref
	return img, nil
}

// ociSetup makes a mock host that supports OCI (extensions, images volume, free space) and a registry fake.
func ociSetup(m *mockIncus, b *Backend) *fakeImages {
	m.extensions = []string{"instance_oci", "instance_oci_entrypoint"} // Incus 7.0.2 has no digest extension
	m.serverCfg = map[string]string{"storage.images_volume": "default/images"}
	m.imagesVol = map[string]any{"name": "images", "config": map[string]string{"size": "50GiB"}}
	m.poolRes = map[string]any{"space": map[string]any{"used": int64(1) << 30, "total": int64(100) << 30}}
	fi := &fakeImages{img: registry.Image{OS: "linux", Arch: "amd64", User: "1000", Compressed: 50 << 20, Layers: 3}}
	b.Images = fi
	b.dialProbe = func(context.Context, string) error { return nil }
	b.KernelCapPath = filepath.Join(b.NodeDir, "cap_last_cap")
	_ = os.WriteFile(b.KernelCapPath, []byte("40\n"), 0o600)
	b.Approved = imageapproval.FromFile(filepath.Join(b.NodeDir, "approved-images"), imageapproval.Policy{UID: os.Geteuid()})
	setApproved(nil, b, "nginx@"+imgDigest, "nginx@sha256:"+strings.Repeat("d", 64)) // most tests are about something else: the default image is approved (BC-04 has its own tests)
	return fi
}

// setApproved writes the node's list of approved images (the test plays the operator on the host). Without t it ignores errors.
func setApproved(t *testing.T, b *Backend, keys ...string) {
	if t != nil {
		t.Helper()
	}
	var lines []string
	for _, k := range keys {
		n, d, _ := strings.Cut(k, "@")
		key, err := imageapproval.Key(n, d)
		if err != nil && t != nil {
			t.Fatal(err)
		}
		lines = append(lines, key+" # test")
	}
	p := filepath.Join(b.NodeDir, "approved-images")
	if err := os.WriteFile(p, []byte(strings.Join(lines, "\n")+"\n"), 0o644); err != nil && t != nil {
		t.Fatal(err)
	}
	_ = os.Chmod(p, 0o644)
}

func ociEnv(t *testing.T) (*mockIncus, *Backend, *fakeImages) {
	t.Helper()
	m, b := newMock(t)
	fi := ociSetup(m, b)
	m.exec = func([]string) (int, string) { return 0, "" }
	createCell(t, b, cellA)
	return m, b, fi
}

func imgDeploy() ops.DeployArgs {
	port := 8080
	return ops.DeployArgs{Cell: cellA, Service: svcImg, Label: "App", Kind: "app", Runtime: "image", Port: &port,
		Image:  &ops.Image{Name: "nginx", Tag: "1", Digest: imgDigest},
		Limits: &ops.Limits{CPU: 1, MemoryMB: 512, DiskGB: 5},
		Env:    ops.Env{Flat: map[string]string{"A": "b"}},
		Ports:  []ops.ImagePort{{Name: "web", Proto: "tcp", ContainerPort: 8080}}}
}

func deployOK(t *testing.T, b *Backend, a ops.DeployArgs) ops.DeployResult {
	t.Helper()
	res, err := b.WorkloadDeploy(context.Background(), a)
	if err != nil {
		t.Fatalf("deploy: %v", err)
	}
	if res.Outcome != "switched" {
		t.Fatalf("deploy outcome %+v", res)
	}
	return res
}

// serviceInstances returns the instances of container services in the mock (by their owner key).
func serviceInstances(m *mockIncus) map[string]map[string]string {
	out := map[string]map[string]string{}
	for name, in := range m.instances {
		if cfg := in["config"].(map[string]string); cfg[keyKind] == kindService {
			out[name] = cfg
		}
	}
	return out
}

func onlyService(t *testing.T, m *mockIncus) (string, map[string]string) {
	t.Helper()
	s := serviceInstances(m)
	if len(s) != 1 {
		t.Fatalf("want one service instance, have %d", len(s))
	}
	for n, c := range s {
		return n, c
	}
	return "", nil
}

// ---- detection ----------------------------------------------------------------------------------------------------

// ADR-0028 1.1: OCI support is detected from the API extensions, never from a version number. The real host (Incus 6.0.4
// without OCI) must answer incus.oci_unsupported and create nothing.
func TestOCIUnsupportedWithoutTheExtensions(t *testing.T) {
	for _, ext := range [][]string{nil, {"oci_image_digest"}, {"instance_oci_entrypoint"}, {"projects", "version_6_0_4"}} {
		m, b := newMock(t)
		ociSetup(m, b)
		m.extensions = ext
		m.exec = func([]string) (int, string) { return 0, "" }
		createCell(t, b, cellA)
		before := len(m.posts)
		_, err := b.WorkloadDeploy(context.Background(), imgDeploy())
		if code(err) != ops.CodeOCIUnsupported {
			t.Errorf("extensions %v: %v", ext, err)
		}
		if len(m.posts) != before || len(m.ociPulls) != 0 || len(serviceInstances(m)) != 0 {
			t.Errorf("extensions %v: nothing may be pulled or created", ext)
		}
	}
}

// ---- deploy: validation in the backend -------------------------------------------------------------------------------

func TestImageDeployRefusals(t *testing.T) {
	m, b, _ := ociEnv(t)
	ctx := context.Background()
	cases := map[string]func(a *ops.DeployArgs){
		ops.CodeImageUnpinned:          func(a *ops.DeployArgs) { a.Image.Digest = "" },
		ops.CodeImageRegistryForbidden: func(a *ops.DeployArgs) { a.Image.Name = "evil.example.com/x/app" },
		ops.CodeOpInvalid:              func(a *ops.DeployArgs) { a.PolicyExceptions = []string{"compose.no_privileged"} },
		ops.CodeVolumeInvalid:          func(a *ops.DeployArgs) { a.Volumes = []ops.ImageVolume{{Name: "d", Path: "/proc/x", SizeGB: 1}} },
		ops.CodeArgsInvalid:            func(a *ops.DeployArgs) { a.Env = ops.Env{Flat: map[string]string{"bad name": "x"}} },
	}
	for want, mut := range cases {
		a := imgDeploy()
		mut(&a)
		if _, err := b.WorkloadDeploy(ctx, a); code(err) != want {
			t.Errorf("want %s, got %v", want, err)
		}
	}
	if len(m.ociPulls) != 0 || len(serviceInstances(m)) != 0 {
		t.Error("a refused deploy pulls and creates nothing")
	}
}

// ADR-0028 1.1: hardened and dedicated cells are VMs or a different tier: no container service.
func TestImageDeployRefusedInTheHardenedTier(t *testing.T) {
	m, b, _ := ociEnv(t)
	m.instances[cellA]["config"].(map[string]string)[keyIsol] = "hardened"
	if _, err := b.WorkloadDeploy(context.Background(), imgDeploy()); code(err) != ops.CodeRuntimeUnsupportedTier {
		t.Fatalf("%v", err)
	}
	m.instances[cellA]["config"].(map[string]string)[keyIsol] = "standard"
	m.instances[cellA]["type"] = "virtual-machine"
	if _, err := b.WorkloadDeploy(context.Background(), imgDeploy()); code(err) != ops.CodeRuntimeUnsupportedTier {
		t.Fatalf("vm: %v", err)
	}
}

// ---- the instance: allowlist ------------------------------------------------------------------------------------------

// ADR-0028 1.1: every key and device of a generated service instance comes from the allowlist, with the fixed hardening.
func TestImageDeployCreatesAHardenedAllowlistedInstance(t *testing.T) {
	m, b, _ := ociEnv(t)
	a := imgDeploy()
	a.Volumes = []ops.ImageVolume{{Name: "data", Path: "/var/lib/app", SizeGB: 2}}
	a.Egress = []string{"api.example.com:443"}
	deployOK(t, b, a)
	post := m.posts[len(m.posts)-1]
	name := post["name"].(string)
	if !opaqueInst.MatchString(name) || strings.Contains(name, cellA) || strings.Contains(name, svcImg) {
		t.Errorf("instance name %q must be opaque", name)
	}
	if p, _ := post["profiles"].([]any); post["profiles"] == nil || len(p) != 0 {
		t.Errorf("profiles must be an explicit empty list: %v", post["profiles"])
	}
	cfg := m.instances[name]["config"].(map[string]string)
	for k, want := range map[string]string{
		"security.privileged": "false", "security.nesting": "false", "security.guestapi": "false", "security.idmap.isolated": "true",
		"limits.memory.enforce": "hard", "limits.memory.swap": "false", "limits.processes": strconv.Itoa(maxProcesses), "limits.cpu": "1", "limits.memory": "512MiB",
		keyParent: cellA, keyService: svcImg, keyKind: kindService, keyDigest: imgDigest, "environment.A": "b",
		"user.max_user_namespaces": "", "linux.sysctl.user.max_user_namespaces": "0",
	} {
		if cfg[k] != want && !(k == "user.max_user_namespaces") {
			t.Errorf("%s = %q, want %q", k, cfg[k], want)
		}
	}
	if !strings.HasPrefix(cfg["raw.lxc"], "lxc.cap.keep = ") || strings.Contains(cfg["raw.lxc"], "sys_admin") || !strings.HasSuffix(cfg["raw.lxc"], "\nlxc.no_new_privs = 1") || strings.Count(cfg["raw.lxc"], "\n") != 1 {
		t.Errorf("raw.lxc: %q", cfg["raw.lxc"])
	}
	if !strings.Contains(cfg["raw.seccomp"], "ptrace errno 1") || cfg["security.syscalls.deny_default"] != "" || cfg["security.syscalls.deny"] != "" {
		t.Errorf("seccomp: %q", cfg["raw.seccomp"])
	}
	if e := m.instances[name]["config"].(map[string]string)[keyEgress]; !strings.Contains(e, `"strict"`) || !strings.Contains(e, "api.example.com:443") {
		t.Errorf("egress is strict with the manifest entries only: %s", e)
	}
	if cfg["boot.autostart"] != "false" || cfg[keyWant] != "true" { // BC-22: Incus never starts it, nexusd does after its checks
		t.Errorf("a service must never carry boot.autostart=true (have %q, want-marker %q)", cfg["boot.autostart"], cfg[keyWant])
	}
	// the NIC: same filters, static address, port isolation, the cell bridge
	nic := m.instances[name]["expanded_devices"].(map[string]any)["eth0"].(map[string]string)
	for k, v := range nicFilters {
		if nic[k] != v {
			t.Errorf("nic %s = %q", k, nic[k])
		}
	}
	if nic["security.port_isolation"] != "true" || nic["ipv4.address"] != cfg[keyIP] || nic["network"] != "nexusbr0" || cfg[keyIP] == m.instances[cellA]["config"].(map[string]string)[keyIP] {
		t.Errorf("nic %v", nic)
	}
	// the volume is a custom volume made by nexusd with a size and owner keys, attached as an opaque source
	if len(m.volumes) != 1 {
		t.Fatalf("volumes: %v", m.volumes)
	}
	for vn, v := range m.volumes {
		vc := v["config"].(map[string]string)
		if !opaqueVolume.MatchString(vn) || vc["size"] != "2GiB" || vc[keyParent] != cellA || vc[keyService] != svcImg || vc[keyKind] != kindVolume {
			t.Errorf("volume %s: %v", vn, vc)
		}
		d := m.instances[name]["expanded_devices"].(map[string]any)["vol0"].(map[string]string)
		if d["source"] != vn || d["path"] != "/var/lib/app" || d["type"] != "disk" || d["pool"] != "default" {
			t.Errorf("vol device: %v", d)
		}
	}
	root := m.instances[name]["expanded_devices"].(map[string]any)["root"].(map[string]string)
	if root["size"] != "5GiB" {
		t.Errorf("root disk quota: %v", root)
	}
}

// ADR-0028 Tests: "Config-Allowlist verletzt (privilegiert, Host-Netz, Gerät, raw.*, Proxy, Intercept)": each is policy.violation
// with its rule id, and the body is never sent.
func TestServiceAllowlistRejects(t *testing.T) {
	_, b, _ := ociEnv(t)
	good := func() (map[string]string, map[string]map[string]string) {
		sp := svcSpec{Name: opaqueID("s"), Cell: cellA, Service: svcImg, Image: "docker.io/library/nginx", Digest: imgDigest, IP: "10.77.0.11", Limits: ops.Limits{CPU: 1, MemoryMB: 512, DiskGB: 5}}
		body, err := b.serviceBody(sp, "fp")
		if err != nil {
			t.Fatal(err)
		}
		cfg := body["config"].(map[string]string)
		dev := body["devices"].(map[string]map[string]string)
		return cfg, dev
	}
	if cfg, dev := good(); b.checkServiceInstance(cfg, dev) != nil {
		t.Fatal("the generated body must pass its own check")
	}
	cfgCases := map[string][2]string{
		"privileged":     {"security.privileged", "true"},
		"nesting":        {"security.nesting", "true"},
		"guestapi":       {"security.guestapi", "true"},
		"idmap":          {"security.idmap.isolated", "false"},
		"raw.lxc":        {"raw.lxc", "lxc.mount.entry = /etc etc none bind"},
		"raw.apparmor":   {"raw.apparmor", "x"},
		"raw.seccomp":    {"raw.seccomp", "x"},
		"deny":           {"security.syscalls.deny", "ptrace"},
		"deny_compat":    {"security.syscalls.deny_compat", "true"},
		"linux.sysctl":   {"linux.sysctl.net.ipv4.ip_forward", "1"},
		"linux.modules":  {"linux.kernel_modules", "overlay"},
		"nvidia":         {"nvidia.runtime", "true"},
		"intercept":      {"security.syscalls.intercept.mknod", "true"},
		"unprivileged":   {"security.syscalls.deny_default", "true"},
		"swap":           {"limits.memory.swap", "true"},
		"enforce":        {"limits.memory.enforce", "soft"},
		"proc limit":     {"limits.processes", "100000"},
		"cap drop":       {"raw.lxc", "lxc.cap.drop ="},
		"cap keep more":  {"raw.lxc", ociRawLXC() + " sys_admin"},
		"bad env name":   {"environment.bad name", "x"},
		"env newline":    {"environment.A", "x\ny"},
		"foreign parent": {keyParent, "not-a-cell"},
	}
	for name, kv := range cfgCases {
		cfg, dev := good()
		cfg[kv[0]] = kv[1]
		err := b.checkServiceInstance(cfg, dev)
		oe, ok := err.(*ops.Error)
		if !ok || oe.Code != ops.CodePolicyViolation {
			t.Errorf("%s: %v", name, err)
			continue
		}
		if r, _ := oe.Params["rules"].([]string); len(r) == 0 {
			t.Errorf("%s: no rule ids in %v", name, oe.Params)
		}
	}
	devCases := map[string]map[string]string{
		"proxy":          {"type": "proxy", "listen": "tcp:0.0.0.0:80", "connect": "tcp:127.0.0.1:80"},
		"unix-char":      {"type": "unix-char", "path": "/dev/kmsg"},
		"unix-block":     {"type": "unix-block", "path": "/dev/sda"},
		"gpu":            {"type": "gpu"},
		"usb":            {"type": "usb"},
		"disk host":      {"type": "disk", "source": "/etc", "path": "/mnt", "pool": "default"},
		"disk shift":     {"type": "disk", "source": "v-01h00000000000000000000001", "path": "/mnt", "pool": "default", "shift": "true"},
		"disk path":      {"type": "disk", "source": "v-01h00000000000000000000001", "path": "/sys/x", "pool": "default"},
		"host net":       {"type": "nic", "nictype": "physical", "parent": "eth0", "name": "eth0"},
		"other net":      {"type": "nic", "network": "othernet", "name": "eth0"},
		"infiniband":     {"type": "infiniband"},
		"root no size":   {"type": "disk", "path": "/", "pool": "default"},
		"root zero size": {"type": "disk", "path": "/", "pool": "default", "size": "0GiB"},
		"root raw size":  {"type": "disk", "path": "/", "pool": "default", "size": "0"},
		"root unit":      {"type": "disk", "path": "/", "pool": "default", "size": "5TB"},
	}
	for name, d := range devCases {
		cfg, dev := good()
		key := "vol1"
		if d["type"] == "nic" {
			key = "eth0"
		}
		if strings.HasPrefix(name, "root ") {
			key = "root"
		}
		dev[key] = d
		if err := b.checkServiceInstance(cfg, dev); code(err) != ops.CodePolicyViolation {
			t.Errorf("device %s: %v", name, err)
		}
	}
	// a device with an unlisted name is refused too
	cfg, dev := good()
	dev["evil"] = map[string]string{"type": "disk", "path": "/data", "pool": "default", "source": "v-01h00000000000000000000001"}
	if err := b.checkServiceInstance(cfg, dev); code(err) != ops.CodePolicyViolation {
		t.Errorf("unlisted device name: %v", err)
	}
}

// ---- pull -------------------------------------------------------------------------------------------------------------

// ADR-0028 3: pull by digest only, auto_update false, our own digest to fingerprint map, one pull per digest.
func TestPullByDigestRecordsTheMappingAndIsReused(t *testing.T) {
	m, b, fi := ociEnv(t)
	deployOK(t, b, imgDeploy())
	if len(m.ociPulls) != 1 {
		t.Fatalf("pulls: %d", len(m.ociPulls))
	}
	body := m.ociPulls[0]
	src := body["source"].(map[string]any)
	if body["auto_update"] != false || src["protocol"] != "oci" || src["server"] != "https://docker.io" || src["alias"] != "library/nginx@"+imgDigest {
		t.Errorf("pull body: %v", body)
	}
	data, err := os.ReadFile(b.ociMapPath())
	if err != nil {
		t.Fatal(err)
	}
	var mp map[string]ociEntry
	if json.Unmarshal(data, &mp) != nil || mp[imgDigest].Fingerprint == "" || mp[imgDigest].Repo != "library/nginx" {
		t.Errorf("map: %s", data)
	}
	if fi.n != 1 {
		t.Errorf("registry resolves: %d", fi.n)
	}
	// a second service with the same digest shares the image: no second pull
	a := imgDeploy()
	a.Service = svcImg2
	deployOK(t, b, a)
	if len(m.ociPulls) != 1 {
		t.Errorf("same digest pulled again: %d", len(m.ociPulls))
	}
}

// The digest Incus stored is checked after the pull; a mismatch removes the image and fails.
func TestPullDigestMismatchIsRefusedAndTheImageDropped(t *testing.T) {
	m, b, _ := ociEnv(t)
	m.ociDigest = "sha256:" + strings.Repeat("b", 64)
	_, err := b.WorkloadDeploy(context.Background(), imgDeploy())
	if code(err) != ops.CodeImageDigestMismatch {
		t.Fatalf("%v", err)
	}
	if len(m.images) != 0 && func() bool {
		for fp := range m.images {
			if strings.HasPrefix(fp, "fp-oci-") {
				return true
			}
		}
		return false
	}() {
		t.Error("the mismatching image must be deleted")
	}
	if _, statErr := os.Stat(b.ociMapPath()); statErr == nil {
		t.Error("a mismatching image is never recorded")
	}
	if len(serviceInstances(m)) != 0 {
		t.Error("no instance from a mismatching image")
	}
}

func TestPullLimits(t *testing.T) {
	// unpacked size over the limit, known only after the pull
	m, b, _ := ociEnv(t)
	m.ociSize = ops.MaxImageUnpackedBytes + 1
	if _, err := b.WorkloadDeploy(context.Background(), imgDeploy()); code(err) != ops.CodeImageTooLarge {
		t.Errorf("too large: %v", err)
	}
	// not enough free space: no pull at all
	m, b, _ = ociEnv(t)
	m.poolRes = map[string]any{"space": map[string]any{"used": int64(99) << 30, "total": int64(100) << 30}}
	if _, err := b.WorkloadDeploy(context.Background(), imgDeploy()); code(err) != ops.CodeImagePullFailed || len(m.ociPulls) != 0 {
		t.Errorf("free space: %v pulls=%d", err, len(m.ociPulls))
	}
	// the images volume is mandatory: unpacked layers must not land on the host root
	m, b, _ = ociEnv(t)
	m.serverCfg = map[string]string{}
	if _, err := b.WorkloadDeploy(context.Background(), imgDeploy()); code(err) != ops.CodeImagePullFailed || len(m.ociPulls) != 0 {
		t.Errorf("images volume: %v", err)
	}
	// the registry client refuses (e.g. too large by manifest): nothing is pulled
	m, b, fi := ociEnv(t)
	fi.err = ops.Errorf(ops.CodeImageTooLarge, "manifest says 99 GiB")
	if _, err := b.WorkloadDeploy(context.Background(), imgDeploy()); code(err) != ops.CodeImageTooLarge || len(m.ociPulls) != 0 {
		t.Errorf("manifest size: %v", err)
	}
	// the registry answers with another digest than the pinned one
	m, b, fi = ociEnv(t)
	fi.img.Ref.Digest = "sha256:" + strings.Repeat("c", 64)
	b.Images = digestSwap{fi}
	if _, err := b.WorkloadDeploy(context.Background(), imgDeploy()); code(err) != ops.CodeImageDigestMismatch || len(m.ociPulls) != 0 {
		t.Errorf("registry digest: %v", err)
	}
}

type digestSwap struct{ *fakeImages }

func (d digestSwap) Resolve(ctx context.Context, ref ops.ImageRef) (registry.Image, error) {
	img, err := d.fakeImages.Resolve(ctx, ref)
	img.Ref.Digest = "sha256:" + strings.Repeat("c", 64)
	return img, err
}

// image.resolve: metadata only, allowlist enforced, nothing pulled or created.
func TestImageResolve(t *testing.T) {
	m, b, fi := ociEnv(t)
	fi.img.Entrypoint = []string{"/app"}
	res, err := b.ImageResolve(context.Background(), ops.ImageResolveArgs{Name: "ghcr.io/org/app", Digest: imgDigest})
	if err != nil || res.Registry != "ghcr.io" || res.Digest != imgDigest || res.Trust != "community" || res.Entrypoint[0] != "/app" {
		t.Fatalf("%+v %v", res, err)
	}
	if len(m.ociPulls) != 0 || len(serviceInstances(m)) != 0 {
		t.Error("resolve must not pull or start anything")
	}
	if _, err := b.ImageResolve(context.Background(), ops.ImageResolveArgs{Name: "evil.example.com/x", Tag: "1"}); code(err) != ops.CodeImageRegistryForbidden {
		t.Errorf("%v", err)
	}
	// a node can narrow the allowlist, never widen it
	b.ImageRegistries = []string{"ghcr.io", "evil.example.com"}
	if got := b.registries(); len(got) != 1 || got[0] != "ghcr.io" {
		t.Errorf("registries: %v", got)
	}
}

// ---- ownership --------------------------------------------------------------------------------------------------------

// ADR-0028 2: ownership is in user.opennexus.parent/.service/.kind and checked on every operation; names are never parsed.
func TestOwnershipIsCheckedOnEveryOperation(t *testing.T) {
	m, b, _ := ociEnv(t)
	createCell(t, b, cellB)
	deployOK(t, b, imgDeploy())
	name, _ := onlyService(t, m)
	ctx := context.Background()

	// the record of cell B points at the instance of cell A's service: every operation answers service.not_found, nothing is touched
	m.instances[cellB]["config"].(map[string]string)[svcKey(svcImg)] = mustJSON(svcMeta{Kind: "app", Runtime: "image", Port: 8080, Image: &imageMeta{Instance: name, Scheme: "http"}})
	ref := ops.ServiceRef{Cell: cellB, Service: svcImg}
	if _, err := b.WorkloadStatus(ctx, ref); code(err) != ops.CodeServiceNotFound {
		t.Errorf("status: %v", err)
	}
	if _, err := b.WorkloadStop(ctx, ref); code(err) != ops.CodeServiceNotFound {
		t.Errorf("stop: %v", err)
	}
	if _, err := b.WorkloadStart(ctx, ref); code(err) != ops.CodeServiceNotFound {
		t.Errorf("start: %v", err)
	}
	if _, err := b.WorkloadRestart(ctx, ops.RestartArgs{Cell: cellB, Service: svcImg}); code(err) != ops.CodeServiceNotFound {
		t.Errorf("restart: %v", err)
	}
	if _, err := b.WorkloadLogs(ctx, ops.LogsArgs{Cell: cellB, Service: svcImg, Lines: 10}); code(err) != ops.CodeServiceNotFound {
		t.Errorf("logs: %v", err)
	}
	if _, err := b.WorkloadDelete(ctx, ops.WorkloadDeleteArgs{Cell: cellB, Service: svcImg, PurgeData: true}); code(err) != ops.CodeServiceNotFound {
		t.Errorf("delete: %v", err)
	}
	if _, ok := m.instances[name]; !ok || m.instances[name]["status"] != "Running" {
		t.Error("the instance of the other cell must be untouched")
	}
	// the service key names the right cell but the wrong service
	m.instances[cellA]["config"].(map[string]string)[svcKey(svcImg2)] = mustJSON(svcMeta{Kind: "app", Runtime: "image", Image: &imageMeta{Instance: name}})
	if _, err := b.WorkloadStatus(ctx, ops.ServiceRef{Cell: cellA, Service: svcImg2}); code(err) != ops.CodeServiceNotFound {
		t.Errorf("service mismatch: %v", err)
	}
	// a service instance is never a cell, whatever a caller sends as the cell name
	if _, err := b.CellStop(ctx, ops.CellRef{Name: name}); code(err) != ops.CodeCellNotFound {
		t.Errorf("service instance as a cell: %v", err)
	}
	// a record pointing at a name that is not an opaque service name is refused without a lookup
	m.instances[cellB]["config"].(map[string]string)[svcKey(svcImg)] = mustJSON(svcMeta{Kind: "app", Runtime: "image", Image: &imageMeta{Instance: cellA}})
	if _, err := b.WorkloadStop(ctx, ref); code(err) != ops.CodeServiceNotFound || m.instances[cellA]["status"] != "Running" {
		t.Errorf("cell as a service instance: %v", err)
	}
}

// ---- volumes ----------------------------------------------------------------------------------------------------------

// ADR-0028 2.1: one instance per volume; an update adopts the volume by its logical name, the old instance gives it up first.
func TestUpdateAdoptsVolumesAndRetiresTheOldInstance(t *testing.T) {
	m, b, _ := ociEnv(t)
	a := imgDeploy()
	a.Volumes = []ops.ImageVolume{{Name: "data", Path: "/data", SizeGB: 1}, {Name: "logs", Path: "/logs", SizeGB: 1}}
	deployOK(t, b, a)
	first, _ := onlyService(t, m)
	vols := map[string]string{}
	for vn, v := range m.volumes {
		vols[v["config"].(map[string]string)[keyVName]] = vn
	}
	// second revision: another digest, "logs" dropped, "data" grown
	a.Image.Digest = "sha256:" + strings.Repeat("d", 64)
	a.Volumes = []ops.ImageVolume{{Name: "data", Path: "/data", SizeGB: 3}}
	var seen []string
	m.startFails = func(in map[string]any) string { // at the start of the new instance the old one holds no volume device
		for n, other := range m.instances {
			if n != in["name"] && other["config"].(map[string]string)[keyKind] == kindService {
				for d := range other["expanded_devices"].(map[string]any) {
					if strings.HasPrefix(d, "vol") {
						seen = append(seen, n+"/"+d)
					}
				}
			}
		}
		return ""
	}
	deployOK(t, b, a)
	if len(seen) != 0 {
		t.Errorf("the old instance still holds volumes at the start of the new one: %v", seen)
	}
	second, cfg := onlyService(t, m)
	if second == first {
		t.Fatal("a new instance per revision")
	}
	if cfg[keyDigest] != a.Image.Digest {
		t.Errorf("digest: %s", cfg[keyDigest])
	}
	dev := m.instances[second]["expanded_devices"].(map[string]any)["vol0"].(map[string]string)
	if dev["source"] != vols["data"] {
		t.Errorf("the volume %s must be adopted, got %s", vols["data"], dev["source"])
	}
	if got := m.volumes[vols["data"]]["config"].(map[string]string)["size"]; got != "3GiB" {
		t.Errorf("size: %s", got)
	}
	if m.volumes[vols["logs"]]["config"].(map[string]string)[keyVPurge] == "" {
		t.Error("a volume that is no longer declared is retired with the grace, not deleted at once")
	}
	if _, ok := m.instances[first]; ok {
		t.Error("the old instance is deleted after the switch")
	}
}

// ADR-0028 Konsequenzen: "Update mit Fehlschlag rolled_back": the old instance runs again with its volumes, the new one is gone.
func TestFailedUpdateRollsBack(t *testing.T) {
	m, b, _ := ociEnv(t)
	a := imgDeploy()
	a.Volumes = []ops.ImageVolume{{Name: "data", Path: "/data", SizeGB: 1}}
	deployOK(t, b, a)
	old, _ := onlyService(t, m)
	oldRev := mustMeta(t, b, m).Revision
	a.Image.Digest = "sha256:" + strings.Repeat("d", 64)
	a.Volumes = []ops.ImageVolume{{Name: "data", Path: "/data", SizeGB: 1}, {Name: "new", Path: "/new", SizeGB: 1}}
	m.startFails = func(in map[string]any) string { // the new instance cannot start
		if in["name"] != old {
			return "container failed to start"
		}
		return ""
	}
	res, err := b.WorkloadDeploy(context.Background(), a)
	if err != nil || res.Outcome != "rolled_back" || res.Verified {
		t.Fatalf("%+v %v", res, err)
	}
	if res.Revision != oldRev {
		t.Errorf("the old revision stays: %s != %s", res.Revision, oldRev)
	}
	name, cfg := onlyService(t, m)
	if name != old || m.instances[old]["status"] != "Running" || cfg[keyDigest] != imgDigest {
		t.Errorf("the old service must run again: %s %v", name, m.instances[old]["status"])
	}
	if _, ok := m.instances[old]["expanded_devices"].(map[string]any)["vol0"]; !ok {
		t.Error("the old instance gets its volume back")
	}
	if len(m.volumes) != 1 {
		t.Errorf("the volume created for the failed revision is removed: %d volumes", len(m.volumes))
	}
	if got := mustMeta(t, b, m); got.Revision != oldRev || got.Image.Instance != old {
		t.Errorf("record: %+v", got)
	}
}

func mustMeta(t *testing.T, b *Backend, m *mockIncus) svcMeta {
	t.Helper()
	in, err := b.instance(context.Background(), cellA)
	if err != nil {
		t.Fatal(err)
	}
	sm, ok := b.meta(in, svcImg)
	if !ok || sm.Image == nil {
		t.Fatal("no service record")
	}
	return sm
}

// A volume that does not belong to the service is never adopted, attached, snapshotted or deleted.
func TestVolumeOwnershipIsChecked(t *testing.T) {
	m, b, _ := ociEnv(t)
	ctx := context.Background()
	if _, err := b.createVolume(ctx, cellA, svcImg2, "data", 1); err != nil {
		t.Fatal(err)
	}
	var other string
	for n := range m.volumes {
		other = n
	}
	for _, c := range [][2]string{{cellA, svcImg}, {cellB, svcImg2}} {
		if _, err := b.ownVolume(ctx, other, c[0], c[1]); code(err) != ops.CodeVolumeInvalid {
			t.Errorf("%v: %v", c, err)
		}
	}
	if _, err := b.ownVolume(ctx, "../etc", cellA, svcImg2); code(err) != ops.CodeVolumeInvalid {
		t.Errorf("name: %v", err)
	}
	// the deploy of svcImg does not adopt the volume of svcImg2 even if the logical name matches
	a := imgDeploy()
	a.Volumes = []ops.ImageVolume{{Name: "data", Path: "/data", SizeGB: 1}}
	deployOK(t, b, a)
	_, cfg := onlyService(t, m)
	_ = cfg
	if len(m.volumes) != 2 {
		t.Errorf("a new volume is made for the service: %d", len(m.volumes))
	}
}

// ---- firewall ---------------------------------------------------------------------------------------------------------

// ADR-0028 2.3: the rules of the cell and its services are ONE nft transaction, loaded before the instance starts; the egress is
// strict for the service; the quarantine follows the parent; nothing allows traffic between cell and service.
func TestServiceRulesAreOneTransactionBeforeTheStart(t *testing.T) {
	m, b, _ := ociEnv(t)
	f := freshFake(b)
	var callsAtStart int = -1
	m.startFails = func(in map[string]any) string {
		if in["config"].(map[string]string)[keyKind] == kindService {
			callsAtStart = len(f.Calls)
		}
		return ""
	}
	a := imgDeploy()
	a.Egress = []string{"api.example.com:443"}
	deployOK(t, b, a)
	if callsAtStart < 2 {
		t.Fatalf("the rules must be loaded before the instance starts (calls at start: %d)", callsAtStart)
	}
	var ruleset string
	for i, c := range f.Calls {
		if c == "/usr/sbin/nft -f -" {
			ruleset = string(f.Stdin[i])
		}
	}
	_, cfg := onlyService(t, m)
	ip, cellIP := cfg[keyIP], m.instances[cellA]["config"].(map[string]string)[keyIP]
	if strings.Count(ruleset, "table inet opennexus {") != 1 || !strings.Contains(ruleset, "ip saddr "+ip+" drop") || !strings.Contains(ruleset, "ip saddr "+cellIP+" drop") {
		t.Errorf("cell and service in one table:\n%s", ruleset)
	}
	// strict: the service has the manifest entry, no general 80/443 or DNS accept
	if !strings.Contains(ruleset, "ip saddr "+ip+" ip daddr { 203.0.113.7/32 } tcp dport { 443 } accept") {
		t.Errorf("manifest entry missing:\n%s", ruleset)
	}
	for _, l := range strings.Split(ruleset, "\n") {
		if strings.Contains(l, "ip saddr "+ip+" ip daddr != {") {
			t.Errorf("a strict service has no default egress: %s", l)
		}
		// nothing opens a path between cell and service
		if strings.Contains(l, "accept") && ((strings.Contains(l, "saddr "+ip) && strings.Contains(l, "daddr "+cellIP)) || (strings.Contains(l, "saddr "+cellIP) && strings.Contains(l, "daddr "+ip))) {
			t.Errorf("cell <-> service rule: %s", l)
		}
	}
	// port 25 is never open for a service
	if strings.Contains(ruleset, "ip saddr "+ip+" tcp dport 25 accept") {
		t.Error("port 25")
	}
}

// ADR-0028 2.3: the parent decides quarantine; its mark cuts the service too (rules are rendered from the parent).
func TestServiceFollowsTheQuarantineOfItsParentInTheRules(t *testing.T) {
	m, b, _ := ociEnv(t)
	deployOK(t, b, imgDeploy())
	f := freshFake(b)
	if _, err := b.CellQuarantine(context.Background(), ops.CellQuarantineArgs{Name: cellA}); err != nil {
		t.Fatal(err)
	}
	_, cfg := onlyService(t, m)
	var ruleset string
	for i, c := range f.Calls {
		if c == "/usr/sbin/nft -f -" {
			ruleset = string(f.Stdin[i])
		}
	}
	for _, d := range []string{`iifname "nexusbr0" ip saddr ` + cfg[keyIP] + ` drop`, `oifname "nexusbr0" ip daddr ` + cfg[keyIP] + ` drop`} {
		if !strings.Contains(ruleset, d) {
			t.Errorf("missing %q", d)
		}
	}
	// a service whose parent is gone counts as quarantined
	delete(m.instances, cellA)
	rs := freshFake(b)
	if err := b.applyNft(context.Background()); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(string(rs.Stdin[len(rs.Stdin)-1]), `ip saddr `+cfg[keyIP]+` drop`) || !strings.Contains(string(rs.Stdin[len(rs.Stdin)-1]), `iifname "nexusbr0" ip saddr `+cfg[keyIP]+` drop
		oifname`) {
		t.Errorf("an orphaned service must be cut off:\n%s", rs.Stdin[len(rs.Stdin)-1])
	}
}

// ---- lifecycle --------------------------------------------------------------------------------------------------------

// Quarantine: the services are frozen, never autostart, and have evidence snapshots (root disk and volumes); release thaws.
func TestQuarantineFreezesAndSnapshotsTheServices(t *testing.T) {
	m, b, _ := ociEnv(t)
	a := imgDeploy()
	a.Volumes = []ops.ImageVolume{{Name: "data", Path: "/data", SizeGB: 1}}
	deployOK(t, b, a)
	name, _ := onlyService(t, m)
	ctx := context.Background()
	res, err := b.CellQuarantine(ctx, ops.CellQuarantineArgs{Name: cellA})
	if err != nil {
		t.Fatal(err)
	}
	if m.instances[name]["status"] != "Frozen" || m.instances[name]["config"].(map[string]string)["boot.autostart"] != "false" {
		t.Errorf("service: %v %v", m.instances[name]["status"], m.instances[name]["config"].(map[string]string)["boot.autostart"])
	}
	if len(m.snaps[name]) != 1 || !strings.HasPrefix(m.snaps[name][0], "evidence-") {
		t.Errorf("instance snapshots: %v", m.snaps[name])
	}
	for vn := range m.volumes {
		if len(m.volSnaps[vn]) != 1 || m.volSnaps[vn][0] != m.snaps[name][0] {
			t.Errorf("volume snapshots: %v", m.volSnaps[vn])
		}
	}
	// idempotent
	if again, err := b.CellQuarantine(ctx, ops.CellQuarantineArgs{Name: cellA}); err != nil || again.SnapshotID != res.SnapshotID || len(m.snaps[name]) != 1 {
		t.Errorf("repeat: %+v %v %v", again, err, m.snaps[name])
	}
	// the cell is quarantined: every service operation refuses
	if _, err := b.WorkloadStart(ctx, ops.ServiceRef{Cell: cellA, Service: svcImg}); code(err) != ops.CodeCellQuarantined {
		t.Errorf("start: %v", err)
	}
	if _, err := b.RouteSet(ctx, ops.RouteSetArgs{Host: "a.example.com", Cell: cellA, Service: svcImg, Port: 8080}); err == nil {
		t.Error("route.set must refuse")
	}
	if _, err := b.CellRelease(ctx, ops.CellReleaseArgs{Name: cellA}); err != nil {
		t.Fatal(err)
	}
	if m.instances[name]["status"] != "Running" || m.instances[name]["config"].(map[string]string)["boot.autostart"] != "false" {
		t.Errorf("after release: %v", m.instances[name]["status"])
	}
}

// Stop and start of the cell take the services with it; a service stopped on its own stays stopped.
func TestCellStopAndStartCarryTheServices(t *testing.T) {
	m, b, _ := ociEnv(t)
	deployOK(t, b, imgDeploy())
	a2 := imgDeploy()
	a2.Service = svcImg2
	deployOK(t, b, a2)
	ctx := context.Background()
	if _, err := b.WorkloadStop(ctx, ops.ServiceRef{Cell: cellA, Service: svcImg2}); err != nil {
		t.Fatal(err)
	}
	if _, err := b.CellStop(ctx, ops.CellRef{Name: cellA}); err != nil {
		t.Fatal(err)
	}
	for n, c := range serviceInstances(m) {
		if m.instances[n]["status"] != "Stopped" || c["boot.autostart"] != "false" {
			t.Errorf("%s: %v autostart=%s", n, m.instances[n]["status"], c["boot.autostart"])
		}
	}
	if _, err := b.CellStart(ctx, ops.CellRef{Name: cellA}); err != nil {
		t.Fatal(err)
	}
	running := 0
	for n, c := range serviceInstances(m) {
		if m.instances[n]["status"] == "Running" {
			running++
			if c[keyService] != svcImg {
				t.Errorf("the service that was stopped on its own must stay stopped: %s", c[keyService])
			}
		}
	}
	if running != 1 {
		t.Errorf("running services after the cell start: %d", running)
	}
}

// Delete: routes, ports and the instance go, the record too; volumes stay without purgeData and are retired with it.
func TestDeleteAndPurgeData(t *testing.T) {
	m, b, _ := ociEnv(t)
	ctx := context.Background()
	a := imgDeploy()
	a.Volumes = []ops.ImageVolume{{Name: "data", Path: "/data", SizeGB: 1}}
	a.Ports = append(a.Ports, ops.ImagePort{Name: "game", Proto: "tcp", ContainerPort: 25565, Public: true, PublicPort: 25565})
	deployOK(t, b, a)
	name, cfg := onlyService(t, m)
	if _, err := b.PortSet(ctx, svcPort(cellA, svcImg, "tcp", 25565, 25565)); err != nil {
		t.Fatal(err)
	}
	if list, _ := b.PortList(ctx, ops.PortListArgs{}); len(list.Ports) != 1 {
		t.Fatal("port not published")
	}
	if _, err := b.WorkloadDelete(ctx, ops.WorkloadDeleteArgs{Cell: cellA, Service: svcImg}); err != nil {
		t.Fatal(err)
	}
	if _, ok := m.instances[name]; ok {
		t.Error("instance must be gone")
	}
	if list, _ := b.PortList(ctx, ops.PortListArgs{}); len(list.Ports) != 0 {
		t.Errorf("DNAT must be closed: %+v", list.Ports)
	}
	if m.instances[cellA]["config"].(map[string]string)[svcKey(svcImg)] != "" {
		t.Error("record must be cleared")
	}
	for vn, v := range m.volumes {
		if v["config"].(map[string]string)[keyVPurge] != "" || len(m.volSnaps[vn]) != 0 {
			t.Errorf("without purgeData the volume stays untouched: %v", v)
		}
	}
	// the address of the removed instance rests (BC-01): allocIP does not hand it out again at once
	if ip, err := b.allocIP(ctx); err != nil || ip == cfg[keyIP] {
		t.Errorf("a released service address must not be reused at once: %s %v (service had %s)", ip, err, cfg[keyIP])
	}
	// redeploy adopts the volume; delete with purgeData snapshots and retires it
	deployOK(t, b, a)
	if len(m.volumes) != 1 {
		t.Errorf("the volume is adopted: %d", len(m.volumes))
	}
	if _, err := b.WorkloadDelete(ctx, ops.WorkloadDeleteArgs{Cell: cellA, Service: svcImg, PurgeData: true}); err != nil {
		t.Fatal(err)
	}
	for vn, v := range m.volumes {
		after, err := time.Parse(time.RFC3339, v["config"].(map[string]string)[keyVPurge])
		if err != nil || len(m.volSnaps[vn]) != 1 || !strings.HasPrefix(m.volSnaps[vn][0], "purge-") || !after.After(time.Now().Add(ops.ProtectedGrace-time.Hour)) {
			t.Errorf("purgeData: snapshot first, then the grace: %v %v", v, m.volSnaps[vn])
		}
	}
	// the sweep (SnapshotExpire) removes it only after the grace
	if _, err := b.SnapshotExpire(ctx, time.Now()); err != nil || len(m.volumes) != 1 {
		t.Errorf("before the grace: %v %d", err, len(m.volumes))
	}
	if _, err := b.SnapshotExpire(ctx, time.Now().Add(ops.ProtectedGrace+time.Hour)); err != nil || len(m.volumes) != 0 {
		t.Errorf("after the grace: %v %d", err, len(m.volumes))
	}
}

// cell.purge removes instances, volumes (kept for the grace), routes and ports BEFORE the cell and its address are gone.
func TestCellPurgeCleansTheServicesFirst(t *testing.T) {
	m, b, _ := ociEnv(t)
	ctx := context.Background()
	a := imgDeploy()
	a.Volumes = []ops.ImageVolume{{Name: "data", Path: "/data", SizeGB: 1}}
	a.Ports = append(a.Ports, ops.ImagePort{Name: "game", Proto: "tcp", ContainerPort: 25565, Public: true, PublicPort: 25565})
	deployOK(t, b, a)
	if _, err := b.PortSet(ctx, svcPort(cellA, svcImg, "tcp", 25565, 25565)); err != nil {
		t.Fatal(err)
	}
	if _, err := b.CellDelete(ctx, ops.CellRef{Name: cellA}); err != nil {
		t.Fatal(err)
	}
	if n, _ := onlyService(t, m); m.instances[n]["status"] != "Stopped" || m.instances[n]["config"].(map[string]string)["boot.autostart"] != "false" {
		t.Error("cell.delete stops the services and clears their autostart")
	}
	m.instances[cellA]["config"].(map[string]string)[keyPurge] = time.Now().Add(-time.Hour).UTC().Format(time.RFC3339)
	f := freshFake(b)
	if _, err := b.CellPurge(ctx, ops.CellRef{Name: cellA}); err != nil {
		t.Fatal(err)
	}
	if len(serviceInstances(m)) != 0 {
		t.Error("service instances must be gone")
	}
	if _, ok := m.instances[cellA]; ok {
		t.Error("cell must be gone")
	}
	if list, _ := b.PortList(ctx, ops.PortListArgs{}); len(list.Ports) != 0 {
		t.Error("ports must be closed")
	}
	for vn, v := range m.volumes {
		if v["config"].(map[string]string)[keyVPurge] == "" || len(m.volSnaps[vn]) != 1 {
			t.Errorf("volume: snapshot and grace: %v %v", v, m.volSnaps[vn])
		}
	}
	// the final table no longer names the address
	last := string(f.Stdin[len(f.Stdin)-1])
	if strings.Contains(last, "10.77.0.11") {
		t.Errorf("the address must leave the table:\n%s", last)
	}
}

// Restart-loop cap and drift: a service started too often is refused; a service whose hardening was edited does not start.
func TestRestartLimitAndDrift(t *testing.T) {
	m, b, _ := ociEnv(t)
	ctx := context.Background()
	deployOK(t, b, imgDeploy())
	ref := ops.ServiceRef{Cell: cellA, Service: svcImg}
	var err error
	for i := 0; i < maxStarts+1 && err == nil; i++ {
		if _, e := b.WorkloadStop(ctx, ref); e != nil {
			t.Fatal(e)
		}
		_, err = b.WorkloadStart(ctx, ref)
	}
	if code(err) != ops.CodeWorkloadBusy {
		t.Fatalf("restart limit: %v", err)
	}
	name, cfg := onlyService(t, m)
	cfg[keyStarts] = "[]"
	cfg["raw.lxc"] = "lxc.mount.entry = /etc etc none bind"
	if _, err := b.WorkloadStart(ctx, ref); code(err) != ops.CodePolicyViolation || m.instances[name]["status"] != "Stopped" {
		t.Errorf("drift: %v %v", err, m.instances[name]["status"])
	}
	cfg["raw.lxc"] = ociRawLXC()
	m.instances[name]["expanded_devices"].(map[string]any)["evil"] = map[string]string{"type": "proxy"}
	if _, err := b.WorkloadStart(ctx, ref); code(err) != ops.CodePolicyViolation {
		t.Errorf("device drift: %v", err)
	}
}

// restart with env replaces the whole environment through the allowlisted keys only.
func TestRestartReplacesTheEnvironment(t *testing.T) {
	m, b, _ := ociEnv(t)
	deployOK(t, b, imgDeploy())
	_, err := b.WorkloadRestart(context.Background(), ops.RestartArgs{Cell: cellA, Service: svcImg, Env: &ops.Env{Flat: map[string]string{"NEW": "1"}}})
	if err != nil {
		t.Fatal(err)
	}
	_, cfg := onlyService(t, m)
	if cfg["environment.NEW"] != "1" || cfg["environment.A"] != "" {
		t.Errorf("env: %v", cfg)
	}
	if _, err := b.WorkloadRestart(context.Background(), ops.RestartArgs{Cell: cellA, Service: svcImg, Env: &ops.Env{Flat: map[string]string{"bad name": "1"}}}); err == nil {
		t.Error("an invalid name must be refused")
	}
}

// ---- ports and routes -------------------------------------------------------------------------------------------------

// ADR-0028 2.2: a port is published only if declared, with the declared host port; the edge-routed port is never published as
// well; the DNAT leads to the address of the service's own instance.
func TestPortSetOfAContainerService(t *testing.T) {
	m, b, _ := ociEnv(t)
	ctx := context.Background()
	a := imgDeploy()
	a.Ports = append(a.Ports, ops.ImagePort{Name: "game", Proto: "tcp", ContainerPort: 25565, Public: true, PublicPort: 25565},
		ops.ImagePort{Name: "voice", Proto: "udp", ContainerPortFrom: 30000, ContainerPortTo: 30009, Public: true, PublicPortFrom: 40000, PublicPortTo: 40009})
	deployOK(t, b, a)
	_, cfg := onlyService(t, m)
	cellIP := m.instances[cellA]["config"].(map[string]string)[keyIP]
	f := freshFake(b)
	if _, err := b.PortSet(ctx, svcPort(cellA, svcImg, "tcp", 25565, 25565)); err != nil {
		t.Fatal(err)
	}
	rs := string(f.Stdin[len(f.Stdin)-1])
	if !strings.Contains(rs, "dnat ip to "+cfg[keyIP]+":25565") || strings.Contains(rs, cellIP+":25565") {
		t.Errorf("DNAT must lead to the service instance:\n%s", rs)
	}
	if _, err := b.PortSet(ctx, svcPort(cellA, svcImg, "udp", 40003, 30003)); err != nil {
		t.Errorf("range member: %v", err)
	}
	for name, p := range map[string]ops.PortSetArgs{
		"undeclared":      svcPort(cellA, svcImg, "tcp", 25566, 25566),
		"wrong host port": svcPort(cellA, svcImg, "tcp", 30000, 25565),
		"edge port":       svcPort(cellA, svcImg, "tcp", 18080, 8080),
		"wrong proto":     svcPort(cellA, svcImg, "udp", 25565, 25565),
		"private port":    svcPort(cellA, svcImg, "tcp", 18081, 8080),
	} {
		if _, err := b.PortSet(ctx, p); code(err) != ops.CodePortsForbidden {
			t.Errorf("%s: %v", name, err)
		}
	}
}

// route.set resolves the upstream itself and derives the TLS mode from the declaration.
func TestRouteSetOfAContainerService(t *testing.T) {
	m, b, calls := edgeWithCaddy(t)
	ociSetup(m, b)
	ctx := context.Background()
	createCell(t, b, cellA)
	a := imgDeploy()
	a.Upstream = &ops.ImageUpstream{Scheme: "https"}
	a.TLSInsecureInternal = true
	deployOK(t, b, a)
	_, cfg := onlyService(t, m)
	*calls = nil
	if _, err := b.RouteSet(ctx, ops.RouteSetArgs{Host: "a.example.com", Cell: cellA, Service: svcImg, Port: 8080}); err != nil {
		t.Fatal(err)
	}
	joined := strings.Join(*calls, "\n")
	if !strings.Contains(joined, `"dial":"`+cfg[keyIP]+`:8080"`) || !strings.Contains(joined, `"insecure_skip_verify":true`) || !strings.Contains(joined, `"protocol":"http"`) {
		t.Errorf("upstream and transport:\n%s", joined)
	}
	// only the declared edge port can be routed
	if _, err := b.RouteSet(ctx, ops.RouteSetArgs{Host: "b.example.com", Cell: cellA, Service: svcImg, Port: 22}); code(err) != ops.CodeArgsInvalid {
		t.Errorf("foreign port: %v", err)
	}
	// without the flag the certificate is checked
	a.TLSInsecureInternal = false
	deployOK(t, b, a)
	*calls = nil
	if _, err := b.RouteSet(ctx, ops.RouteSetArgs{Host: "a.example.com", Cell: cellA, Service: svcImg, Port: 8080}); err != nil {
		t.Fatal(err)
	}
	if joined = strings.Join(*calls, "\n"); strings.Contains(joined, "insecure_skip_verify") || !strings.Contains(joined, `"tls":{}`) {
		t.Errorf("verified TLS:\n%s", joined)
	}
}

// ---- logs -------------------------------------------------------------------------------------------------------------

func TestLogsAreBoundedAndCleaned(t *testing.T) {
	m, b, _ := ociEnv(t)
	deployOK(t, b, imgDeploy())
	name, _ := onlyService(t, m)
	var sb strings.Builder
	for i := 0; i < 500; i++ {
		sb.WriteString("line\n")
	}
	sb.WriteString("\x1b[31mred\x1b[0m \x1b]0;title\x07done\r\n")
	sb.WriteString(strings.Repeat("x", 5000) + "\n")
	sb.WriteString("bell\x07 nul\x00 esc\x1b[2J end\n")
	m.console = map[string]string{name: sb.String()}
	res, err := b.WorkloadLogs(context.Background(), ops.LogsArgs{Cell: cellA, Service: svcImg, Lines: 5})
	if err != nil || len(res.Lines) != 5 || !res.Truncated {
		t.Fatalf("%v %+v", err, res)
	}
	var all strings.Builder
	for _, l := range res.Lines {
		all.WriteString(l.Text + "\n")
		if len([]rune(l.Text)) > ops.MaxLogLineRune {
			t.Errorf("line too long: %d", len(l.Text))
		}
		if strings.ContainsAny(l.Text, "\x1b\x07\x00\r") {
			t.Errorf("control character in %q", l.Text)
		}
	}
	if !strings.Contains(all.String(), "red done") || !strings.Contains(all.String(), "bell nul esc end") {
		t.Errorf("text kept:\n%s", all.String())
	}
}

// ---- terminal ---------------------------------------------------------------------------------------------------------

// ADR-0028 Phase 2: the shell is looked for through the file API; the vector is one of two fixed ones; user and directory come
// from the instance config; no shell is terminal.no_shell.
func TestTerminalOfAContainerService(t *testing.T) {
	m, b, _ := ociEnv(t)
	deployOK(t, b, imgDeploy())
	name, cfg := onlyService(t, m)
	cfg["oci.uid"], cfg["oci.gid"], cfg["oci.cwd"] = "1000", "1001", "/srv/app"
	ctx := context.Background()
	svc := svcImg
	open := func(root bool) (ops.TicketResult, error) {
		return b.TerminalOpen(ctx, ops.TerminalOpenArgs{FilesBase: ops.FilesBase{Cell: cellA, Service: &svc}, Cols: 80, Rows: 24, MaxMinutes: 5, IdleMinutes: 5, AsRoot: root})
	}
	if _, err := open(false); code(err) != ops.CodeTerminalNoShell {
		t.Fatalf("no shell: %v", err)
	}
	execBody := func(root bool) map[string]any {
		in, _ := b.instanceAs(ctx, name, "x", "x")
		raw, err := b.serviceExec(ctx, in, root, 80, 24)
		if err != nil {
			t.Fatal(err)
		}
		var body map[string]any
		json.Unmarshal(raw, &body)
		return body
	}
	m.files[name+"\x00/bin/sh"] = []byte("x")
	m.headType = map[string]string{name + "\x00/bin/sh": "symlink"}
	if _, err := open(false); err != nil {
		t.Fatalf("sh fallback: %v", err)
	}
	body := execBody(false)
	if c := body["command"].([]any); len(c) != 1 || c[0] != "/bin/sh" {
		t.Errorf("fallback vector: %v", c)
	}
	m.files[name+"\x00/bin/bash"] = []byte("x")
	body = execBody(false)
	if c := body["command"].([]any); len(c) != 2 || c[0] != "/bin/bash" || c[1] != "-l" {
		t.Errorf("bash vector: %v", c)
	}
	if body["user"] != float64(1000) || body["group"] != float64(1001) || body["cwd"] != "/srv/app" {
		t.Errorf("identity from the instance config: %v", body)
	}
	if env := body["environment"].(map[string]any); len(env) != 1 || env["TERM"] == nil {
		t.Errorf("the environment is TERM only (the instance config adds the rest): %v", env)
	}
	if root := execBody(true); root["user"] != float64(0) || root["group"] != float64(0) {
		t.Errorf("asRoot: %v", root)
	}
	// a directory is no shell
	m.headType[name+"\x00/bin/bash"] = "directory"
	m.files[name+"\x00/bin/bash"] = []byte("x")
	if c := execBody(false)["command"].([]any); c[0] != "/bin/sh" {
		t.Errorf("a directory is not a shell: %v", c)
	}
	// the audit event carries the effective uid
	sink := map[string]any{}
	if _, err := b.TerminalOpen(ops.WithMeta(ctx, sink), ops.TerminalOpenArgs{FilesBase: ops.FilesBase{Cell: cellA, Service: &svc}, Cols: 80, Rows: 24, MaxMinutes: 5, IdleMinutes: 5, AsRoot: true}); err != nil || sink["terminal_uid"] != 0 {
		t.Errorf("event metadata: %v %v", sink, err)
	}
}

// The quarantine is checked at the parent, at open and again at attach; a stopped service has no terminal.
func TestTerminalOfAContainerServiceFollowsTheParent(t *testing.T) {
	m, b, _ := ociEnv(t)
	deployOK(t, b, imgDeploy())
	name, cfg := onlyService(t, m)
	cfg["oci.uid"], cfg["oci.gid"] = "1000", "1000"
	m.files[name+"\x00/bin/sh"] = []byte("x")
	ctx := context.Background()
	svc := svcImg
	args := ops.TerminalOpenArgs{FilesBase: ops.FilesBase{Cell: cellA, Service: &svc}, Cols: 80, Rows: 24, MaxMinutes: 5, IdleMinutes: 5}
	tk, err := b.TerminalOpen(ctx, args)
	if err != nil {
		t.Fatal(err)
	}
	if _, err := b.CellQuarantine(ctx, ops.CellQuarantineArgs{Name: cellA}); err != nil {
		t.Fatal(err)
	}
	if _, err := b.TerminalOpen(ctx, args); code(err) != ops.CodeCellQuarantined {
		t.Errorf("open in quarantine: %v", err)
	}
	if _, _, err := b.TerminalAttach(ctx, tk.Ticket); code(err) != ops.CodeCellQuarantined {
		t.Errorf("attach in quarantine: %v", err)
	}
}

// A container service has no files in the cell: files and cron (filesRoot) refuse it.
func TestNoFilesRootForAContainerService(t *testing.T) {
	m, b, _ := ociEnv(t)
	deployOK(t, b, imgDeploy())
	_ = m
	svc := svcImg
	if _, err := b.filesRoot(context.Background(), ops.FilesBase{Cell: cellA, Service: &svc}); code(err) != ops.CodeOpInvalid {
		t.Errorf("%v", err)
	}
}

// ---- export, clone, backup --------------------------------------------------------------------------------------------

// ADR-0028 Konsequenzen "Backup/Export mit Volumes oder Ablehnung": export, clone and backup of a cell with container services are
// refused (they would silently leave the volumes out).
func TestExportCloneAndBackupRefuseCellsWithServices(t *testing.T) {
	_, b, _ := ociEnv(t)
	ctx := context.Background()
	deployOK(t, b, imgDeploy())
	snap, err := b.SnapshotCreate(ctx, ops.SnapshotCreateArgs{Cell: cellA, Label: "x"})
	if err != nil {
		t.Fatal(err)
	}
	if _, err := b.CellExport(ctx, ops.ExportArgs{Name: cellA, SnapshotID: snap.ID}); code(err) != ops.CodeOpInvalid {
		t.Errorf("export: %v", err)
	}
	clone := ops.CellCloneArgs{Name: cellB}
	clone.From.Cell, clone.From.SnapshotID = cellA, snap.ID
	if _, err := b.CellClone(ctx, clone); code(err) != ops.CodeOpInvalid {
		t.Errorf("clone: %v", err)
	}
	id := snap.ID
	if _, err := b.ResticBackup(ctx, ops.ResticBackupArgs{Cell: cellA, SnapshotID: &id}); code(err) != ops.CodeOpInvalid {
		t.Errorf("backup: %v", err)
	}
}

// ---- tests of the helpers ----------------------------------------------------------------------------------------------

func TestOpaqueIDs(t *testing.T) {
	seen := map[string]bool{}
	for i := 0; i < 200; i++ {
		s, v := opaqueID("s"), opaqueID("v")
		if !opaqueInst.MatchString(s) || !opaqueVolume.MatchString(v) || seen[s] {
			t.Fatalf("%s %s", s, v)
		}
		seen[s] = true
	}
}

// The ruleset sorts by address; this guards the sort of ownedServices users against map order (determinism of the tests above).
func TestServiceListIsStable(t *testing.T) {
	m, b, _ := ociEnv(t)
	deployOK(t, b, imgDeploy())
	a2 := imgDeploy()
	a2.Service = svcImg2
	deployOK(t, b, a2)
	list, err := b.ownedServices(context.Background(), cellA)
	if err != nil || len(list) != 2 {
		t.Fatalf("%v %d", err, len(list))
	}
	var names []string
	for _, in := range list {
		names = append(names, in.Config[keyService])
	}
	sort.Strings(names)
	if names[0] != svcImg || names[1] != svcImg2 {
		t.Errorf("%v", names)
	}
	_ = m
	var _ hostexec.Runner = b.Exec
}

// Root disk bound (measured 2026-12-13: Incus 7.0.2 unpacks OCI images into the instance root volume, not into the images volume):
// a service body without a usable root quota is never built.
func TestServiceBodyRefusesMissingRootQuota(t *testing.T) {
	_, b, _ := ociEnv(t)
	for _, gb := range []int{0, -1} {
		sp := svcSpec{Name: opaqueID("s"), Cell: cellA, Service: svcImg, Image: "docker.io/library/nginx", Digest: imgDigest, IP: "10.77.0.11", Limits: ops.Limits{CPU: 1, MemoryMB: 512, DiskGB: gb}}
		if _, err := b.serviceBody(sp, "fp"); code(err) != ops.CodePolicyViolation {
			t.Errorf("DiskGB %d: %v", gb, err)
		}
	}
}
