package imageapproval

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
)

const dg = "sha256:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"

func write(t *testing.T, dir, body string, mode os.FileMode) string {
	os.Chmod(dir, 0o755)
	t.Helper()
	p := filepath.Join(dir, "approved-images")
	if err := os.WriteFile(p, []byte(body), 0o644); err != nil {
		t.Fatal(err)
	}
	if err := os.Chmod(p, mode); err != nil {
		t.Fatal(err)
	}
	return p
}

func TestLoadAndMatch(t *testing.T) {
	dir := t.TempDir()
	pol := Policy{UID: os.Geteuid()}
	p := write(t, dir, "# header\nregistry.gitlab.com/crafty-controller/crafty-4@"+dg+" # crafty\nnginx@"+dg+"\nnot an entry\nghcr.io/x/y@sha256:short\n", 0o644)
	l := Load(p, pol)
	if l.State != StateOK || len(l.Entries) != 2 {
		t.Fatalf("%+v", l)
	}
	for _, c := range []struct {
		name, digest string
		ok           bool
	}{
		{"registry.gitlab.com/crafty-controller/crafty-4", dg, true},
		{"docker.io/library/nginx", dg, true},
		{"nginx", dg, true},
		{"registry.gitlab.com/crafty-controller/crafty-4", "sha256:" + strings.Repeat("b", 64), false}, // tag moved
		{"registry.gitlab.com/other/crafty-4", dg, false},                                              // same digest, other name
		{"nginx", "", false},
	} {
		if got := l.Approved(c.name, c.digest); got != c.ok {
			t.Errorf("%s@%s: %v", c.name, c.digest, got)
		}
	}
	if err := l.Check("ghcr.io/x/y", dg); err == nil || !strings.Contains(err.Error(), "image.not_approved") {
		t.Errorf("check: %v", err)
	}
}

func TestUntrustedFileApprovesNothing(t *testing.T) {
	dir := t.TempDir()
	pol := Policy{UID: os.Geteuid()}
	p := write(t, dir, "nginx@"+dg+"\n", 0o666)
	if l := Load(p, pol); l.State != StateInsecure || l.Approved("nginx", dg) {
		t.Errorf("0666: %+v", l)
	}
	os.Chmod(p, 0o644)
	if l := Load(p, Policy{UID: os.Geteuid() + 1}); l.State != StateInsecure || l.Approved("nginx", dg) {
		t.Errorf("owner: %+v", l)
	}
	os.Chmod(dir, 0o755)
	if l := Load(filepath.Join(dir, "nope"), pol); l.State != StateMissing || l.Approved("nginx", dg) {
		t.Errorf("missing: %+v", l)
	}
	if l := Load("", pol); l.Approved("nginx", dg) {
		t.Error("no path")
	}
	var nilList *List
	if nilList.Approved("nginx", dg) || nilList.Check("nginx", dg) == nil {
		t.Error("nil list approves nothing")
	}
	if err := os.WriteFile(p, []byte("nginx@"+dg+"\x00\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	if l := Load(p, pol); l.State != StateInsecure {
		t.Errorf("NUL: %+v", l)
	}
}

// The package has no way to write: the daemon, and so everything the control plane can reach, only reads the list.
func TestPackageCannotWrite(t *testing.T) {
	src, err := os.ReadFile("imageapproval.go")
	if err != nil {
		t.Fatal(err)
	}
	for _, bad := range []string{"WriteFile", "os.Rename", "os.Create", "O_WRONLY", "O_RDWR", "O_APPEND", "O_CREATE", "os.Remove", "Chmod", "Chown", "os/exec"} {
		if strings.Contains(string(src), bad) {
			t.Errorf("imageapproval must not write or run anything: found %s", bad)
		}
	}
}
