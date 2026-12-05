package main

import (
	"bytes"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/imageapproval"
)

const cliDigest = "sha256:cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc"

func imagesRun(t *testing.T, euid int, args ...string) (string, error) {
	t.Helper()
	if len(args) > 0 && args[0] == "approve" {
		args = append(append([]string{}, args...), "--yes")
	}
	return imagesRunIn(t, euid, "", args...)
}

func imagesRunIn(t *testing.T, euid int, stdin string, args ...string) (string, error) {
	t.Helper()
	var out bytes.Buffer
	err := runImagesCmd(args, strings.NewReader(stdin), &out, euid)
	return out.String(), err
}

// BC-04: the host command that approves an image. It must run as the owner of the list (root in production), is idempotent, keeps
// the file in the shape nexusd demands, and refuses what nexusd would refuse.
func TestImagesApproveRevokeList(t *testing.T) {
	dir := filepath.Join(t.TempDir(), "etc")
	file := filepath.Join(dir, "approved-images")
	uid := os.Geteuid()
	base := []string{"--file", file, "--state-dir", t.TempDir(), "--owner-uid", strconv.Itoa(uid)}
	key := "registry.gitlab.com/crafty-controller/crafty-4@" + cliDigest

	// a non-root user cannot approve (the list belongs to root)
	if _, err := imagesRun(t, uid+1, append([]string{"approve", key}, base...)...); err == nil || !strings.Contains(err.Error(), "sudo") {
		t.Fatalf("a caller who is not the owner must be refused: %v", err)
	}
	// flags before the argument, as the flag package wants them
	if out, err := imagesRun(t, uid, append(append([]string{"approve"}, base...), "--comment", "Crafty 4.4", key)...); err != nil || !strings.Contains(out, "approved") {
		t.Fatalf("approve: %q %v", out, err)
	}
	fi, err := os.Stat(file)
	if err != nil || fi.Mode().Perm() != 0o644 {
		t.Fatalf("mode: %v %v", fi, err)
	}
	l := imageapproval.Load(file, imageapproval.Policy{UID: uid})
	if l.State != imageapproval.StateOK || !l.Approved("registry.gitlab.com/crafty-controller/crafty-4", cliDigest) || l.Entries[0].Comment != "Crafty 4.4" {
		t.Fatalf("list after approve: %+v", l)
	}
	// idempotent
	if out, _ := imagesRun(t, uid, append(append([]string{"approve"}, base...), key)...); !strings.Contains(out, "nothing to do") {
		t.Errorf("second approve: %q", out)
	}
	// a registry outside the allowlist, a missing digest and a tag are refused
	for _, bad := range []string{"evil.example.com/x/y@" + cliDigest, "ghcr.io/x/y", "ghcr.io/x/y:latest@" + cliDigest, "ghcr.io/x/y@sha256:abc"} {
		if _, err := imagesRun(t, uid, append(append([]string{"approve"}, base...), bad)...); err == nil {
			t.Errorf("%q must be refused", bad)
		}
	}
	// list shows it; revoke removes it
	if out, _ := imagesRun(t, uid, append([]string{"list"}, base...)...); !strings.Contains(out, key) || !strings.Contains(out, "state: ok") {
		t.Errorf("list: %q", out)
	}
	if out, err := imagesRun(t, uid, append(append([]string{"revoke"}, base...), key)...); err != nil || !strings.Contains(out, "revoked") {
		t.Fatalf("revoke: %q %v", out, err)
	}
	if l := imageapproval.Load(file, imageapproval.Policy{UID: uid}); l.Approved("registry.gitlab.com/crafty-controller/crafty-4", cliDigest) {
		t.Error("revoked")
	}
}

// A list that nexusd would refuse is not edited silently.
func TestImagesApproveRefusesAnInsecureList(t *testing.T) {
	dir := t.TempDir()
	os.Chmod(dir, 0o755)
	file := filepath.Join(dir, "approved-images")
	if err := os.WriteFile(file, []byte("# x\n"), 0o666); err != nil {
		t.Fatal(err)
	}
	os.Chmod(file, 0o666)
	uid := os.Geteuid()
	_, err := imagesRun(t, uid, "approve", "--file", file, "--state-dir", t.TempDir(), "--owner-uid", strconv.Itoa(uid), "ghcr.io/x/y@"+cliDigest)
	if err == nil || !strings.Contains(err.Error(), "cannot be used as it is") {
		t.Fatalf("insecure list: %v", err)
	}
}
