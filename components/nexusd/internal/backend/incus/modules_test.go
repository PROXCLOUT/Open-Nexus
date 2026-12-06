package incus

import (
	"context"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"syscall"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/modblock"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// BC-39: the baseline sees loaded and built-in modules, not only the file.
func TestModulesBlockedSeesLoadedAndBuiltin(t *testing.T) {
	_, b, _ := baselineBackend(t)
	if c := checks(t, b)[checkModules]; !c.OK {
		t.Fatalf("sound host: %+v", c)
	}
	for _, mod := range []string{"af_alg", "algif_skcipher", "vsock", "hv_sock", "qrtr", "pppoe", "sctp"} {
		os.WriteFile(b.ProcModulesPath, []byte("veth 1 0 - Live 0x0\n"+strings.ReplaceAll(mod, "_", "-")+" 16384 0 - Live 0x0\n"), 0o600)
		if c := checks(t, b)[checkModules]; c.OK || !strings.Contains(c.Detail, "loaded now") || !strings.Contains(c.Detail, mod) {
			t.Errorf("%s loaded must fail: %+v", mod, c)
		}
	}
	os.WriteFile(b.ProcModulesPath, nil, 0o600)
	os.WriteFile(b.ModulesBuiltinPath, []byte("kernel/net/vmw_vsock/vsock.ko\nkernel/crypto/af_alg.ko.xz\n"), 0o600)
	if c := checks(t, b)[checkModules]; c.OK || !strings.Contains(c.Detail, "built into") || !strings.Contains(c.Detail, "vsock") || !strings.Contains(c.Detail, "af_alg") {
		t.Errorf("built in must fail: %+v", c)
	}
	// unreadable inputs fail closed
	os.Remove(b.ModulesBuiltinPath)
	if c := checks(t, b)[checkModules]; c.OK {
		t.Errorf("no modules.builtin must fail: %+v", c)
	}
	os.WriteFile(b.ModulesBuiltinPath, nil, 0o600)
	os.Remove(b.ProcModulesPath)
	if c := checks(t, b)[checkModules]; c.OK {
		t.Errorf("no /proc/modules must fail: %+v", c)
	}
}

// BC-39: the whole list is required, a hand-shortened file fails; BC-40: vsock is part of it.
func TestModulesBlockedChecksTheFullListIncludingVsock(t *testing.T) {
	_, b, _ := baselineBackend(t)
	if n := len(modblock.Required(nil)); n < 75 {
		t.Fatalf("the list has %d modules", n)
	}
	data, _ := os.ReadFile(b.ModprobeBlockPath)
	for _, mod := range []string{"vsock", "vhost_vsock", "algif_aead", "qrtr", "nfc", "pppoe", "btusb"} {
		os.WriteFile(b.ModprobeBlockPath, []byte(strings.Replace(string(data), "install "+mod+" /bin/false\n", "", 1)), 0o600)
		if c := checks(t, b)[checkModules]; c.OK || !strings.Contains(c.Detail, mod) {
			t.Errorf("missing %s must fail: %+v", mod, c)
		}
	}
}

// BC-40: the operator opt-out is recorded, accepted and visible; a bad exceptions file fails closed.
func TestModulesBlockedExceptionIsVisible(t *testing.T) {
	_, b, _ := baselineBackend(t)
	os.WriteFile(b.KmodExceptionsPath, []byte("# --allow-vsock 2026-12-06\nvsock\n"), 0o600)
	os.WriteFile(b.ProcModulesPath, []byte("vsock 1 0 - Live 0x0\n"), 0o600)
	c := checks(t, b)[checkModules]
	if !c.OK || !strings.Contains(c.Detail, "EXCEPTION") || !strings.Contains(c.Detail, "vsock") {
		t.Errorf("an excepted vsock host is green and says so: %+v", c)
	}
	// core and af_alg still count
	os.WriteFile(b.ProcModulesPath, []byte("af_alg 1 0 - Live 0x0\n"), 0o600)
	if c := checks(t, b)[checkModules]; c.OK {
		t.Errorf("af_alg loaded must fail even with a vsock exception: %+v", c)
	}
	// af_alg group excepted (BC-43): its modules may be loaded, the rest is still required
	os.WriteFile(b.KmodExceptionsPath, []byte("af_alg\n"), 0o600)
	os.WriteFile(b.ProcModulesPath, []byte("algif_hash 1 0 - Live 0x0\n"), 0o600)
	if c := checks(t, b)[checkModules]; !c.OK || !strings.Contains(c.Detail, "af_alg") {
		t.Errorf("af_alg exception: %+v", c)
	}
	os.WriteFile(b.ProcModulesPath, []byte("vsock 1 0 - Live 0x0\n"), 0o600)
	if c := checks(t, b)[checkModules]; c.OK {
		t.Errorf("vsock loaded without exception must fail: %+v", c)
	}
	os.WriteFile(b.ProcModulesPath, nil, 0o600)
	// a typo is never read as "no exception"
	os.WriteFile(b.KmodExceptionsPath, []byte("vsok\n"), 0o600)
	if c := checks(t, b)[checkModules]; c.OK {
		t.Errorf("unknown exception must fail: %+v", c)
	}
}

// Decision 2026-12-06: while kernel.modules_blocked is red, nexusd refuses image-service deploys and starts.
func TestImageServicesRefusedWhileModulesOpen(t *testing.T) {
	m, b, _ := ociEnv(t)
	ctx := context.Background()
	deployOK(t, b, imgDeploy())
	ref := ops.ServiceRef{Cell: cellA, Service: svcImg}
	if _, err := b.WorkloadStop(ctx, ref); err != nil {
		t.Fatal(err)
	}
	os.WriteFile(b.ProcModulesPath, []byte("af_alg 1 0 - Live 0x0\n"), 0o600) // a blocked module is loaded
	if _, err := b.WorkloadStart(ctx, ref); code(err) != ops.CodeHostModulesOpen {
		t.Fatalf("start must be refused: %v", err)
	}
	name, _ := onlyService(t, m)
	if m.instances[name]["status"] != "Stopped" {
		t.Errorf("the instance must stay stopped: %v", m.instances[name]["status"])
	}
	if _, err := b.WorkloadDeploy(ctx, imgDeploy()); code(err) != ops.CodeHostModulesOpen {
		t.Fatalf("deploy must be refused: %v", err)
	}
	os.WriteFile(b.ProcModulesPath, nil, 0o600)
	if _, err := b.WorkloadStart(ctx, ref); err != nil {
		t.Errorf("start after the fix: %v", err)
	}
	b.WorkloadStop(ctx, ref)
	os.Remove(b.ModprobeBlockPath)
	if _, err := b.WorkloadStart(ctx, ref); code(err) != ops.CodeHostModulesOpen {
		t.Errorf("no block file: %v", err)
	}
}

// The one list: parseable, no duplicates, the groups exist, and host-setup.sh has no list of its own.
func TestBlocklistFileIsTheOnlySource(t *testing.T) {
	data, err := os.ReadFile(filepath.Join("..", "..", "modblock", "blocklist.txt"))
	if err != nil {
		t.Fatal(err)
	}
	g, err := modblock.Parse(string(data))
	if err != nil {
		t.Fatal(err)
	}
	seen := map[string]bool{}
	for _, mods := range g {
		for _, m := range mods {
			if seen[m] {
				t.Errorf("duplicate %s", m)
			}
			seen[m] = true
		}
	}
	for _, grp := range []string{modblock.Core, modblock.AFAlg, modblock.VSock} {
		if len(g[grp]) == 0 {
			t.Errorf("group %s is empty", grp)
		}
	}
	hs, err := os.ReadFile(filepath.Join("..", "..", "..", "..", "..", "scripts", "host-setup.sh"))
	if err != nil {
		t.Fatal(err)
	}
	if regexp.MustCompile(`(?m)^KMOD_BLOCK[A-Z_]*=\(`).Match(hs) {
		t.Error("host-setup.sh must read blocklist.txt, not keep its own list")
	}
	if !strings.Contains(string(hs), "internal/modblock/blocklist.txt") {
		t.Error("host-setup.sh does not name blocklist.txt")
	}
}

// The tests do not run as root: accept the test user's own exceptions file (the uid-0 rule is tested in package modblock).
func init() {
	modblock.OwnerOK = func(fi os.FileInfo) bool { return fi.Sys().(*syscall.Stat_t).Uid == uint32(os.Getuid()) }
}
