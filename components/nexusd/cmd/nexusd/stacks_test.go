package main

import (
	"bytes"
	"crypto/ed25519"
	"crypto/rand"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/stackapprove"
)

const cliStack = "st-01jabcdefghjkmnpqrstvwxyz0"

func stacksRunIn(t *testing.T, euid int, stdin string, args ...string) (string, error) {
	t.Helper()
	var out bytes.Buffer
	err := runStacksCmd(args, strings.NewReader(stdin), &out, euid)
	return out.String(), err
}

// stackFixture creates a deploy key for cliStack the way stack.key.create will (0700 directory, 0600 file) and returns the
// common flags and the key's fingerprint.
func stackFixture(t *testing.T) ([]string, string, string) {
	t.Helper()
	root := t.TempDir()
	keys := filepath.Join(root, "keys")
	if err := os.MkdirAll(filepath.Join(keys, cliStack), 0o700); err != nil {
		t.Fatal(err)
	}
	_ = os.Chmod(keys, 0o755)
	_, priv, _ := ed25519.GenerateKey(rand.Reader)
	data, err := stackapprove.MarshalPrivateKey(priv, "opennexus-"+cliStack)
	if err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(stackapprove.KeyPath(keys, cliStack), data, 0o600); err != nil {
		t.Fatal(err)
	}
	signers := filepath.Join(root, "signers")
	if err := os.MkdirAll(signers, 0o755); err != nil {
		t.Fatal(err)
	}
	file := filepath.Join(root, "etc", "approved-stacks")
	base := []string{"--file", file, "--keys-dir", keys, "--signers-dir", signers, "--state-dir", t.TempDir(), "--owner-uid", strconv.Itoa(os.Geteuid())}
	return base, file, stackapprove.Fingerprint(priv.Public().(ed25519.PublicKey))
}

func TestStacksApproveRevokeList(t *testing.T) {
	base, file, fp := stackFixture(t)
	uid := os.Geteuid()
	pol := stackapprove.Policy{UID: uid, SignersDir: base[5]}
	approve := append([]string{"approve", cliStack, "--repo", "git@github.com:acme/shop.git", "--ref", "refs/heads/main"}, base...)

	if _, err := stacksRunIn(t, uid+1, "", approve...); err == nil || !strings.Contains(err.Error(), "sudo") {
		t.Fatalf("a caller who is not the owner must be refused: %v", err)
	}
	// without terminal input nothing is approved
	if _, err := stacksRunIn(t, uid, "", approve...); err == nil {
		t.Fatal("approve without confirmation must fail")
	}
	// a wrong confirmation changes nothing
	if _, err := stacksRunIn(t, uid, "00000000\n", approve...); err == nil {
		t.Fatal("wrong confirmation must fail")
	}
	if l := stackapprove.Load(file, pol); l.Lookup(cliStack) != nil {
		t.Fatal("nothing may be approved yet")
	}
	// the right confirmation: the last 8 characters of the set hash shown
	line := "stack " + cliStack + " repo ssh://git@github.com/acme/shop.git ref refs/heads/main key " + fp
	h := lineHash(line)
	out, err := stacksRunIn(t, uid, h[len(h)-8:]+"\n", approve...)
	if err != nil || !strings.Contains(out, "approved "+cliStack) || !strings.Contains(out, fp) || !strings.Contains(out, h) {
		t.Fatalf("approve: %q %v", out, err)
	}
	fi, err := os.Stat(file)
	if err != nil || fi.Mode().Perm() != 0o644 {
		t.Fatalf("mode: %v %v", fi, err)
	}
	l := stackapprove.Load(file, pol)
	if _, err := l.Authorize(cliStack, "ssh://git@github.com/acme/shop.git", fp, "refs/heads/main"); err != nil {
		t.Fatalf("authorize after approve: %v (%v)", err, l.Err)
	}
	// idempotent
	if out, _ := stacksRunIn(t, uid, "", append(approve, "--yes")...); !strings.Contains(out, "nothing to do") {
		t.Errorf("second approve: %q", out)
	}
	// a new ref replaces the line
	if _, err := stacksRunIn(t, uid, "", append([]string{"approve", cliStack, "--repo", "ssh://git@github.com/acme/shop.git", "--ref", "refs/tags/v*", "--yes"}, base...)...); err != nil {
		t.Fatal(err)
	}
	if e := stackapprove.Load(file, pol).Lookup(cliStack); e == nil || e.Ref != "refs/tags/v*" {
		t.Fatalf("replaced: %+v", e)
	}
	if out, _ := stacksRunIn(t, uid, "", append([]string{"list"}, base...)...); !strings.Contains(out, cliStack) || !strings.Contains(out, "state: ok") {
		t.Errorf("list: %q", out)
	}
	if out, err := stacksRunIn(t, uid, "", append([]string{"revoke", cliStack}, base...)...); err != nil || !strings.Contains(out, "revoked") || !strings.Contains(out, "Deploy keys") {
		t.Fatalf("revoke: %q %v", out, err)
	}
	if stackapprove.Load(file, pol).Lookup(cliStack) != nil {
		t.Fatal("revoked stack still listed")
	}
	if out, _ := stacksRunIn(t, uid, "", append([]string{"revoke", cliStack}, base...)...); !strings.Contains(out, "nothing to do") {
		t.Errorf("second revoke: %q", out)
	}
}

func TestStacksApproveRefuses(t *testing.T) {
	base, _, _ := stackFixture(t)
	uid := os.Geteuid()
	run := func(extra ...string) error {
		_, err := stacksRunIn(t, uid, "", append(append([]string{"approve"}, extra...), append(base, "--yes")...)...)
		return err
	}
	cases := map[string][]string{
		"bad id":         {"st-x", "--repo", "git@github.com:a/b.git", "--ref", "refs/heads/main"},
		"other host":     {cliStack, "--repo", "git@gitlab.com:a/b.git", "--ref", "refs/heads/main"},
		"https":          {cliStack, "--repo", "https://github.com/a/b.git", "--ref", "refs/heads/main"},
		"bad ref":        {cliStack, "--repo", "git@github.com:a/b.git", "--ref", "main"},
		"no key":         {"st-01jabcdefghjkmnpqrstvwxyz9", "--repo", "git@github.com:a/b.git", "--ref", "refs/heads/main"},
		"signers absent": {cliStack, "--repo", "git@github.com:a/b.git", "--ref", "refs/heads/main", "--signers"},
	}
	for name, args := range cases {
		if err := run(args...); err == nil {
			t.Errorf("%s: must be refused", name)
		}
	}
	// a deploy key that others can read is not trusted
	keys := base[3]
	if err := os.Chmod(stackapprove.KeyPath(keys, cliStack), 0o644); err != nil {
		t.Fatal(err)
	}
	if err := run(cliStack, "--repo", "git@github.com:a/b.git", "--ref", "refs/heads/main"); err == nil {
		t.Error("world-readable key must be refused")
	}
	_ = os.Chmod(stackapprove.KeyPath(keys, cliStack), 0o600)
	// with a root-owned (here: own) signers file, --signers works
	signers := filepath.Join(base[5], cliStack)
	if err := os.WriteFile(signers, []byte("alice@example.com ssh-ed25519 AAAA\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	if err := run(cliStack, "--repo", "git@github.com:a/b.git", "--ref", "refs/heads/main", "--signers"); err != nil {
		t.Fatalf("signers: %v", err)
	}
}

// A list that nexusd would refuse is not edited silently.
func TestStacksApproveRefusesAnInsecureList(t *testing.T) {
	base, file, _ := stackFixture(t)
	if err := os.MkdirAll(filepath.Dir(file), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(file, []byte("stack garbage\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	_, err := stacksRunIn(t, os.Geteuid(), "", append([]string{"approve", cliStack, "--repo", "git@github.com:a/b.git", "--ref", "refs/heads/main", "--yes"}, base...)...)
	if err == nil || !strings.Contains(err.Error(), "cannot be used") {
		t.Fatalf("insecure list: %v", err)
	}
}
