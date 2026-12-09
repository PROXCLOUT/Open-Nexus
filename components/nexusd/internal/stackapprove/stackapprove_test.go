package stackapprove

import (
	"crypto/ed25519"
	"crypto/rand"
	"errors"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

const (
	sid  = "st-01jabcdefghjkmnpqrstvwxyz0"
	sid2 = "st-01jabcdefghjkmnpqrstvwxyz1"
	fp   = "SHA256:+DiY3wvvV6TuJJhbpZisF/zLDA0zPMSvHdkr4UvCOqU"
	repo = "ssh://git@github.com/acme/shop.git"
)

func writeList(t *testing.T, content string, mode os.FileMode) (string, Policy) {
	t.Helper()
	dir := t.TempDir()
	if err := os.Chmod(dir, 0o755); err != nil {
		t.Fatal(err)
	}
	p := filepath.Join(dir, "approved-stacks")
	if err := os.WriteFile(p, []byte(content), mode); err != nil {
		t.Fatal(err)
	}
	if err := os.Chmod(p, mode); err != nil {
		t.Fatal(err)
	}
	return p, Policy{UID: os.Geteuid(), SignersDir: "/etc/opennexus/stack-signers"}
}

func code(err error) string {
	var e *ops.Error
	if errors.As(err, &e) {
		return e.Code
	}
	return ""
}

func TestLoadAndAuthorize(t *testing.T) {
	content := "# OpenNexus approved stacks\n" +
		"stack " + sid + " repo " + repo + " ref refs/heads/main key " + fp + " # shop by alice\n" +
		"stack " + sid2 + " repo ssh://git@github.com/acme/api.git ref refs/tags/v* key " + fp + " signers /etc/opennexus/stack-signers/" + sid2 + "\n"
	p, pol := writeList(t, content, 0o644)
	l := Load(p, pol)
	if l.State != StateOK || len(l.Entries) != 2 {
		t.Fatalf("state %s err %v entries %d", l.State, l.Err, len(l.Entries))
	}
	if e := l.Lookup(sid); e == nil || e.Comment != "shop by alice" || e.RefKind != RefBranch {
		t.Fatalf("lookup %+v", e)
	}
	if _, err := l.Authorize(sid, repo, fp, "refs/heads/main"); err != nil {
		t.Fatal(err)
	}
	// the short form of the repository is the same repository
	if _, err := l.Authorize(sid, "git@github.com:acme/shop.git", fp, "refs/heads/main"); err != nil {
		t.Fatal(err)
	}
	cases := []struct {
		name, id, repo, key, ref, code string
	}{
		{"unknown stack", "st-01jabcdefghjkmnpqrstvwxyz9", repo, fp, "refs/heads/main", ops.CodeStackNotApproved},
		{"other repo", sid, "ssh://git@github.com/acme/other.git", fp, "refs/heads/main", ops.CodeStackNotApproved},
		{"other host", sid, "ssh://git@gitlab.com/acme/shop.git", fp, "refs/heads/main", ops.CodeStackNotApproved},
		{"other key", sid, repo, "SHA256:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA", "refs/heads/main", ops.CodeStackNotApproved},
		{"other branch", sid, repo, fp, "refs/heads/dev", ops.CodeStackRefNotAllowed},
		{"tag instead of branch", sid, repo, fp, "refs/tags/main", ops.CodeStackRefNotAllowed},
		{"tag pattern mismatch", sid2, "ssh://git@github.com/acme/api.git", fp, "refs/tags/release-1", ops.CodeStackRefNotAllowed},
		{"tag pattern crosses /", sid2, "ssh://git@github.com/acme/api.git", fp, "refs/tags/v1/x", ops.CodeStackRefNotAllowed},
		{"tag with star", sid2, "ssh://git@github.com/acme/api.git", fp, "refs/tags/v*", ops.CodeStackRefNotAllowed},
	}
	for _, c := range cases {
		if _, err := l.Authorize(c.id, c.repo, c.key, c.ref); code(err) != c.code {
			t.Errorf("%s: got %v, want %s", c.name, err, c.code)
		}
	}
	e, err := l.Authorize(sid2, "ssh://git@github.com/acme/api.git", fp, "refs/tags/v1.2.3")
	if err != nil || e.Signers == "" {
		t.Fatalf("tag rule: %v %+v", err, e)
	}
	if res := l.Result(); res.State != StateOK || len(res.Entries) != 2 || res.Entries[1].Signers == "" {
		t.Fatalf("result %+v", res)
	}
}

func TestCommitRule(t *testing.T) {
	c := strings.Repeat("ab", 20)
	p, pol := writeList(t, "stack "+sid+" repo "+repo+" ref "+c+" key "+fp+"\n", 0o644)
	l := Load(p, pol)
	if _, err := l.Authorize(sid, repo, fp, c); err != nil {
		t.Fatal(err)
	}
	if _, err := l.Authorize(sid, repo, fp, strings.Repeat("cd", 20)); code(err) != ops.CodeStackRefNotAllowed {
		t.Fatalf("other commit: %v", err)
	}
}

// One bad line makes the whole list unusable: nothing is approved (fail closed), not even the good lines.
func TestStrictParse(t *testing.T) {
	good := "stack " + sid + " repo " + repo + " ref refs/heads/main key " + fp + "\n"
	bad := []string{
		"stack " + sid + " repo " + repo + " ref refs/heads/main\n",                                                      // key missing
		"stack " + sid2 + " repo " + repo + " key " + fp + " ref refs/heads/main\n",                                      // order
		"stack ST-01 repo " + repo + " ref refs/heads/main key " + fp + "\n",                                             // id
		"stack " + sid2 + " repo https://github.com/acme/shop.git ref refs/heads/main key " + fp + "\n",                  // https
		"stack " + sid2 + " repo git@github.com:acme/shop.git ref refs/heads/main key " + fp + "\n",                      // not canonical
		"stack " + sid2 + " repo ssh://git@github.com/acme/shop.git ref main key " + fp + "\n",                           // ref rule
		"stack " + sid2 + " repo ssh://git@github.com/acme/shop.git ref refs/heads/a..b key " + fp + "\n",                // ref name
		"stack " + sid2 + " repo ssh://git@github.com/acme/shop.git ref refs/heads/main key MD5:aa\n",                    // fingerprint
		"stack " + sid2 + " repo ssh://git@github.com/acme/shop.git ref refs/heads/main key " + fp + " signers /tmp/x\n", // signers path
		"stack " + sid2 + " repo ssh://git@github.com/acme/shop.git ref refs/heads/main key " + fp + " extra word\n",
		good, // duplicate id
		"stack \x00\n",
	}
	for i, b := range bad {
		p, pol := writeList(t, good+b, 0o644)
		l := Load(p, pol)
		if l.State != StateInsecure || l.Lookup(sid) != nil || l.Err == nil {
			t.Errorf("case %d: state %s (%v)", i, l.State, l.Err)
		}
		if _, err := l.Authorize(sid, repo, fp, "refs/heads/main"); code(err) != ops.CodeStackNotApproved {
			t.Errorf("case %d: authorize %v", i, err)
		}
	}
}

func TestUntrustedFileApprovesNothing(t *testing.T) {
	content := "stack " + sid + " repo " + repo + " ref refs/heads/main key " + fp + "\n"
	p, pol := writeList(t, content, 0o666)
	if l := Load(p, pol); l.State != StateInsecure || l.Lookup(sid) != nil {
		t.Fatalf("world-writable: %s", l.State)
	}
	p, pol = writeList(t, content, 0o644)
	if l := Load(p, Policy{UID: pol.UID + 1}); l.State != StateInsecure {
		t.Fatalf("wrong owner: %s", l.State)
	}
	link := filepath.Join(filepath.Dir(p), "link")
	if err := os.Symlink(p, link); err != nil {
		t.Fatal(err)
	}
	if l := Load(link, pol); l.State != StateInsecure {
		t.Fatalf("symlink: %s", l.State)
	}
	if err := os.Chmod(filepath.Dir(p), 0o777); err != nil {
		t.Fatal(err)
	}
	if l := Load(p, pol); l.State != StateInsecure {
		t.Fatalf("writable directory: %s", l.State)
	}
	empty := t.TempDir()
	if err := os.Chmod(empty, 0o755); err != nil { // t.TempDir follows the umask (0775 with umask 002)
		t.Fatal(err)
	}
	if l := Load(filepath.Join(empty, "none"), pol); l.State != StateMissing {
		t.Fatalf("missing: %s (%v)", l.State, l.Err)
	}
	var nilList *List
	if _, err := nilList.Authorize(sid, repo, fp, "refs/heads/main"); code(err) != ops.CodeStackNotApproved {
		t.Fatalf("nil list: %v", err)
	}
}

func TestNormalizeRepoAndRef(t *testing.T) {
	for in, want := range map[string]string{
		"ssh://git@github.com/acme/shop.git": repo,
		"ssh://git@github.com/acme/shop":     repo,
		"git@github.com:acme/shop.git":       repo,
		"git@github.com:acme/shop":           repo,
	} {
		if got, err := NormalizeRepo(in); err != nil || got != want {
			t.Errorf("NormalizeRepo(%q) = %q, %v", in, got, err)
		}
	}
	for _, bad := range []string{"https://github.com/acme/shop.git", "ssh://git@github.com.evil.com/a/b.git", "git@github.com:acme", "git@github.com:acme/shop/x.git", "git@github.com:-x/shop", "git@github.com:acme/..", "ssh://evil@github.com/a/b.git", "ssh://git@github.com:22/a/b.git"} {
		if _, err := NormalizeRepo(bad); err == nil {
			t.Errorf("NormalizeRepo(%q) must fail", bad)
		}
	}
	for _, ok := range []string{"refs/heads/main", "refs/heads/release/1.x", "refs/tags/v*", "refs/tags/v1.2.3", strings.Repeat("a", 40)} {
		if _, err := ParseRef(ok); err != nil {
			t.Errorf("ParseRef(%q): %v", ok, err)
		}
	}
	for _, bad := range []string{"main", "refs/heads/", "refs/heads/a..b", "refs/heads/.hidden", "refs/heads/x.lock", "refs/heads/a@{1}", "refs/heads/*", "refs/heads/a b", "refs/remotes/origin/main", strings.Repeat("A", 40), strings.Repeat("a", 39)} {
		if _, err := ParseRef(bad); err == nil {
			t.Errorf("ParseRef(%q) must fail", bad)
		}
	}
}

func TestDeployKeyRoundTrip(t *testing.T) {
	pub, priv, err := ed25519.GenerateKey(rand.Reader)
	if err != nil {
		t.Fatal(err)
	}
	data, err := MarshalPrivateKey(priv, "opennexus-"+sid)
	if err != nil {
		t.Fatal(err)
	}
	got, err := ParsePrivateKey(data)
	if err != nil || !got.Equal(pub) {
		t.Fatalf("round trip: %v", err)
	}
	if !ValidFingerprint(Fingerprint(pub)) {
		t.Fatalf("fingerprint %s", Fingerprint(pub))
	}
	keys := t.TempDir()
	if err := os.Chmod(keys, 0o755); err != nil {
		t.Fatal(err)
	}
	dir := filepath.Join(keys, sid)
	if err := os.Mkdir(dir, 0o700); err != nil {
		t.Fatal(err)
	}
	kp := KeyPath(keys, sid)
	if err := os.WriteFile(kp, data, 0o600); err != nil {
		t.Fatal(err)
	}
	if _, f, err := ReadKeyFingerprint(keys, sid, os.Geteuid()); err != nil || f != Fingerprint(pub) {
		t.Fatalf("ReadKeyFingerprint: %s %v", f, err)
	}
	// a key readable by others is not trusted
	if err := os.Chmod(kp, 0o644); err != nil {
		t.Fatal(err)
	}
	if _, _, err := ReadKeyFingerprint(keys, sid, os.Geteuid()); err == nil {
		t.Fatal("0644 key must be refused")
	}
	if _, _, err := ReadKeyFingerprint(keys, sid2, os.Geteuid()); code(err) != ops.CodeStackKeyMissing {
		t.Fatalf("missing key: %v", err)
	}
	// ssh-keygen agrees on the fingerprint and reads the file (when installed)
	if _, err := exec.LookPath("ssh-keygen"); err == nil {
		_ = os.Chmod(kp, 0o600)
		out, err := exec.Command("ssh-keygen", "-l", "-f", kp).CombinedOutput()
		if err != nil || !strings.Contains(string(out), Fingerprint(pub)) {
			t.Fatalf("ssh-keygen -l: %s %v (want %s)", out, err, Fingerprint(pub))
		}
		gen := filepath.Join(t.TempDir(), "k")
		if out, err := exec.Command("ssh-keygen", "-q", "-t", "ed25519", "-N", "", "-C", "x", "-f", gen).CombinedOutput(); err != nil {
			t.Fatalf("ssh-keygen: %s", out)
		}
		raw, _ := os.ReadFile(gen)
		gp, err := ParsePrivateKey(raw)
		if err != nil {
			t.Fatalf("parse ssh-keygen key: %v", err)
		}
		out, _ = exec.Command("ssh-keygen", "-l", "-f", gen).CombinedOutput()
		if !strings.Contains(string(out), Fingerprint(gp)) {
			t.Fatalf("fingerprint %s not in %s", Fingerprint(gp), out)
		}
	}
	// tampering: the private half of another key behind this public key
	_, other, _ := ed25519.GenerateKey(rand.Reader)
	mixed := append(append([]byte{}, other[:32]...), pub...)
	bad, _ := MarshalPrivateKey(ed25519.PrivateKey(mixed), "x")
	if _, err := ParsePrivateKey(bad); err == nil {
		t.Fatal("inconsistent key must be refused")
	}
	for _, junk := range [][]byte{nil, []byte("ssh-ed25519 AAAA"), []byte("-----BEGIN OPENSSH PRIVATE KEY-----\nAAAA\n-----END OPENSSH PRIVATE KEY-----\n")} {
		if _, err := ParsePrivateKey(junk); err == nil {
			t.Fatalf("junk %q accepted", junk)
		}
	}
}

func FuzzParseList(f *testing.F) {
	f.Add("stack " + sid + " repo " + repo + " ref refs/heads/main key " + fp + " # c\n")
	f.Add("stack " + sid + " repo " + repo + " ref refs/tags/v* key " + fp + " signers /etc/opennexus/stack-signers/" + sid + "\n")
	f.Fuzz(func(t *testing.T, s string) {
		entries, err := Parse([]byte(s), RootPolicy)
		if err != nil {
			return
		}
		for _, e := range entries {
			again, err := ParseLine(e.Line(), RootPolicy)
			if err != nil || again.Line() != e.Line() {
				t.Fatalf("canonical line does not round-trip: %q", e.Line())
			}
		}
	})
}

func FuzzParsePrivateKey(f *testing.F) {
	_, priv, _ := ed25519.GenerateKey(rand.Reader)
	data, _ := MarshalPrivateKey(priv, "c")
	f.Add(data)
	f.Fuzz(func(t *testing.T, b []byte) {
		if pub, err := ParsePrivateKey(b); err == nil && len(pub) != ed25519.PublicKeySize {
			t.Fatal("bad key accepted")
		}
	})
}
