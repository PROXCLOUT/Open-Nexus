package modblock

import (
	"os"
	"path/filepath"
	"syscall"
	"testing"
)

func TestEmbeddedListParses(t *testing.T) {
	g, err := Parse(raw)
	if err != nil {
		t.Fatal(err)
	}
	for _, grp := range []string{Core, AFAlg, VSock} {
		if len(g[grp]) == 0 {
			t.Errorf("group %s empty", grp)
		}
	}
	if len(g) != 3 {
		t.Errorf("unexpected groups: %v", g)
	}
	// Required without exceptions is everything; with both exceptions only core
	if len(Required(nil)) != len(g[Core])+len(g[AFAlg])+len(g[VSock]) {
		t.Error("Required(nil) is not the whole list")
	}
	if got := Required(map[string]bool{AFAlg: true, VSock: true, Core: true}); len(got) != len(g[Core]) {
		t.Errorf("core can never be excepted: %d", len(got))
	}
}

// ADR-0029: WireGuard is removed from the system, so the module is blocked on every host and no exception can lift it.
func TestWireGuardIsBlockedInCore(t *testing.T) {
	found := false
	for _, m := range Required(map[string]bool{AFAlg: true, VSock: true, Core: true}) {
		found = found || m == "wireguard"
	}
	if !found {
		t.Fatal("wireguard is not in the core group of the blocklist")
	}
}

func TestParseRejectsGarbage(t *testing.T) {
	for _, in := range []string{"af_alg\n", "[core]\nAF_ALG\n", "[core]\nfoo bar\n", "[core]\nfoo-bar\n"} {
		if _, err := Parse(in); err == nil {
			t.Errorf("%q must fail", in)
		}
	}
}

func TestExceptionsAndKernelFiles(t *testing.T) {
	d := t.TempDir()
	if e, err := ReadExceptions(filepath.Join(d, "none")); err != nil || len(e) != 0 {
		t.Errorf("a missing file is no exception: %v %v", e, err)
	}
	p := filepath.Join(d, "x")
	os.WriteFile(p, []byte("# c\nvsock # why\n\naf_alg\n"), 0o600)
	if e, err := ReadExceptions(p); err != nil || !e[VSock] || !e[AFAlg] {
		t.Errorf("%v %v", e, err)
	}
	os.WriteFile(p, []byte("core\n"), 0o600)
	if _, err := ReadExceptions(p); err == nil {
		t.Error("core cannot be excepted")
	}
	os.WriteFile(p, []byte("vsock_loopback 1 0 - Live 0x0\nnf-tables 2 0 - Live 0x0\n"), 0o600)
	if l, err := Loaded(p); err != nil || !l["vsock_loopback"] || !l["nf_tables"] {
		t.Errorf("%v %v", l, err)
	}
	os.WriteFile(p, []byte("kernel/net/vmw_vsock/vsock.ko\nkernel/a/b-c.ko.zst\n"), 0o600)
	if l, err := BuiltIn(p); err != nil || !l["vsock"] || !l["b_c"] {
		t.Errorf("%v %v", l, err)
	}
}

// The tests do not run as root: accept the test user's own files, the production rule (uid 0) is tested below.
func init() {
	OwnerOK = func(fi os.FileInfo) bool { return fi.Sys().(*syscall.Stat_t).Uid == uint32(os.Getuid()) }
}

func TestExceptionsFileMustBeRootOnly(t *testing.T) {
	d := t.TempDir()
	p := filepath.Join(d, "kmod-exceptions")
	os.WriteFile(p, []byte("vsock\n"), 0o600)
	os.Chmod(p, 0o620)
	if _, err := ReadExceptions(p); err == nil {
		t.Fatal("a group-writable exceptions file must fail closed")
	}
	os.Chmod(p, 0o644)
	link := filepath.Join(d, "link")
	os.Symlink(p, link)
	if _, err := ReadExceptions(link); err == nil {
		t.Fatal("a symlinked exceptions file must fail closed")
	}
	saved := OwnerOK
	OwnerOK = func(fi os.FileInfo) bool { return false }
	defer func() { OwnerOK = saved }()
	if _, err := ReadExceptions(p); err == nil {
		t.Fatal("an exceptions file not owned by root must fail closed")
	}
}
