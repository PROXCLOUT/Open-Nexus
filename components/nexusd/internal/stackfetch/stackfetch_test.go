package stackfetch

import (
	"archive/tar"
	"io"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestPinMatchesFingerprint(t *testing.T) {
	if err := CheckPin(); err != nil {
		t.Fatal(err)
	}
	if !strings.HasPrefix(KnownHosts(), "github.com ssh-ed25519 AAAA") || strings.Count(KnownHosts(), "\n") != 1 {
		t.Fatalf("known_hosts must be exactly one pinned line: %q", KnownHosts())
	}
}

func TestRepoPath(t *testing.T) {
	for in, want := range map[string]string{
		"ssh://git@github.com/acme/shop.git": "acme/shop.git",
		"ssh://git@github.com/a-b/c_d.e.git": "a-b/c_d.e.git",
	} {
		if got, err := RepoPath(in); err != nil || got != want {
			t.Errorf("%s: %q %v", in, got, err)
		}
	}
	for _, bad := range []string{"", "https://github.com/a/b.git", "ssh://git@evil.com/a/b.git", "ssh://git@github.com/a/b", "ssh://git@github.com/a/../b.git",
		"ssh://git@github.com/a/b;rm.git", "ssh://git@github.com//b.git", "ssh://git@github.com/a/b/c.git", "ssh://git@github.com/a/$(x).git", "ssh://git@github.com/./b.git"} {
		if _, err := RepoPath(bad); err == nil {
			t.Errorf("%q must be refused", bad)
		}
	}
}

func TestParamsEnv(t *testing.T) {
	c := strings.Repeat("a", 40)
	env, err := Params{Repo: "ssh://git@github.com/acme/shop.git", Ref: "refs/heads/main", Commit: c, Signed: true}.Env()
	if err != nil {
		t.Fatal(err)
	}
	if env["NX_REPO"] != "acme/shop.git" || env["NX_REF"] != "refs/heads/main" || env["NX_COMMIT"] != c || env["NX_SIGNED"] != "1" || env["NX_MAX_KB"] != "204800" {
		t.Fatalf("%v", env)
	}
	if _, err := (Params{Repo: "ssh://git@github.com/acme/shop.git", Commit: c}).Env(); err != nil {
		t.Fatal("a commit alone is a valid handle")
	}
	for name, p := range map[string]Params{
		"nothing":      {Repo: "ssh://git@github.com/a/b.git"},
		"bad repo":     {Repo: "ssh://git@evil.com/a/b.git", Commit: c},
		"bad commit":   {Repo: "ssh://git@github.com/a/b.git", Commit: "ABC"},
		"ref dots":     {Repo: "ssh://git@github.com/a/b.git", Ref: "refs/heads/../x"},
		"ref shell":    {Repo: "ssh://git@github.com/a/b.git", Ref: "refs/heads/a;b"},
		"ref not refs": {Repo: "ssh://git@github.com/a/b.git", Ref: "main"},
		"ref slash":    {Repo: "ssh://git@github.com/a/b.git", Ref: "refs/heads/a//b"},
		"limit small":  {Repo: "ssh://git@github.com/a/b.git", Commit: c, MaxBytes: 10},
		"limit big":    {Repo: "ssh://git@github.com/a/b.git", Commit: c, MaxBytes: MaxBytes + 1},
	} {
		if _, err := p.Env(); err == nil {
			t.Errorf("%s must be refused", name)
		}
	}
}

func TestScriptHasTheFixedVector(t *testing.T) {
	for _, want := range []string{
		"-c protocol.allow=never -c protocol.ssh.allow=always -c core.hooksPath=/dev/null -c submodule.recurse=false",
		"fetch -q --depth=1 --no-tags origin",
		"StrictHostKeyChecking=yes", "UserKnownHostsFile=/nexus/known_hosts", "IdentitiesOnly=yes", "HostKeyAlgorithms=ssh-ed25519",
		"KexAlgorithms=" + KexList,
	} {
		if !strings.Contains(Script, want) {
			t.Errorf("the script lacks %q", want)
		}
	}
	for _, bad := range []string{"accept-new", "StrictHostKeyChecking=no", "StrictHostKeyChecking=accept", "--recurse-submodules", "lfs"} {
		if strings.Contains(Script, bad) {
			t.Errorf("the script must not contain %q", bad)
		}
	}
	if !strings.Contains(KexList, "mlkem768x25519-sha256") || strings.Index(KexList, "mlkem") > strings.Index(KexList, "curve25519-sha256") {
		t.Fatalf("hybrid first: %s", KexList)
	}
}

func TestParseResult(t *testing.T) {
	c := strings.Repeat("b", 40)
	r, err := ParseResult([]byte("status=ok\ncommit=" + c + "\nbytes=1234\n"))
	if err != nil || r.Status != StatusOK || r.Commit != c || r.Bytes != 1234 {
		t.Fatalf("%+v %v", r, err)
	}
	for _, st := range []string{"hostkey", "failed", "toolarge", "unsigned", "unreachable"} {
		if r, err := ParseResult([]byte("status=" + st + "\n")); err != nil || r.Status != st {
			t.Errorf("%s: %+v %v", st, r, err)
		}
	}
	for _, bad := range []string{"", "status=weird\n", "status=ok\n", "status=ok\ncommit=zz\n", "status=ok\ncommit=" + c + "\nbytes=-1\n", strings.Repeat("x", 5000)} {
		if _, err := ParseResult([]byte(bad)); err == nil {
			t.Errorf("%q must be refused", bad)
		}
	}
}

func TestCleanNameAndLinks(t *testing.T) {
	for in, want := range map[string]string{"a/b": "a/b", "a/b/": "a/b", ".": "", "": "", "./": ""} {
		if got, err := CleanName(in); err != nil || got != want {
			t.Errorf("%q: %q %v", in, got, err)
		}
	}
	for _, bad := range []string{"/etc/passwd", "../x", "a/../b", "a//b", "a\\b", "a\x00b", "./a"} {
		if _, err := CleanName(bad); err == nil {
			t.Errorf("%q must be refused", bad)
		}
	}
	for name, tc := range map[string]struct {
		target string
		ok     bool
	}{"a/l": {"b", true}, "x": {"../y", false}, "a/b/l": {"../../c", true}, "a/l ": {"/etc/passwd", false}, "q": {"", false}, "a/m": {"../../x", false}} {
		if got := SafeLinkTarget(name, tc.target); got != tc.ok {
			t.Errorf("%s -> %s: %v", name, tc.target, got)
		}
	}
}

type tarEnt struct {
	name, body, link string
	typ              byte
	mode             int64
}

func makeTar(t *testing.T, ents []tarEnt) string {
	t.Helper()
	p := filepath.Join(t.TempDir(), "src.tar")
	f, err := os.Create(p)
	if err != nil {
		t.Fatal(err)
	}
	tw := tar.NewWriter(f)
	for _, e := range ents {
		if e.typ == 0 {
			e.typ = tar.TypeReg
		}
		h := &tar.Header{Name: e.name, Typeflag: e.typ, Mode: e.mode, Linkname: e.link}
		if e.typ == tar.TypeReg {
			h.Size = int64(len(e.body))
		}
		if h.Mode == 0 {
			h.Mode = 0o644
		}
		if err := tw.WriteHeader(h); err != nil {
			t.Fatal(err)
		}
		if e.typ == tar.TypeReg {
			io.WriteString(tw, e.body)
		}
	}
	tw.Close()
	f.Close()
	return p
}

func TestReadCompose(t *testing.T) {
	p := makeTar(t, []tarEnt{
		{name: "app/", typ: tar.TypeDir}, {name: "app/compose.yaml", body: "nested"},
		{name: "docker-compose.yml", body: "second"}, {name: "compose.yaml", body: "first"}, {name: ".env", body: "A=1"}, {name: "README.md", body: "x"},
	})
	name, c, roots, err := ReadCompose(p)
	if err != nil || name != "compose.yaml" || string(c) != "first" {
		t.Fatalf("%s %q %v", name, c, err)
	}
	if strings.Join(roots, ",") != ".env,README.md,compose.yaml,docker-compose.yml" {
		t.Fatalf("root files: %v", roots)
	}
	if _, _, _, err := ReadCompose(makeTar(t, []tarEnt{{name: "app/compose.yaml", body: "x"}})); err != ErrNoCompose {
		t.Fatalf("a nested file is not found: %v", err)
	}
	if _, _, _, err := ReadCompose(makeTar(t, []tarEnt{{name: "compose.yaml", body: strings.Repeat("x", MaxComposeB+1)}})); err == nil {
		t.Fatal("a compose file over the limit must be refused")
	}
}

func TestWalkPrefixAndFilters(t *testing.T) {
	p := makeTar(t, []tarEnt{
		{name: "app/", typ: tar.TypeDir}, {name: "app/Dockerfile", body: "FROM x"}, {name: "app/run.sh", body: "#!/bin/sh", mode: 0o755},
		{name: "app/l", typ: tar.TypeSymlink, link: "Dockerfile"}, {name: "app/bad", typ: tar.TypeSymlink, link: "../../etc"},
		{name: "app/hard", typ: tar.TypeLink, link: "app/Dockerfile"}, {name: "app/dev", typ: tar.TypeChar},
		{name: "other/x", body: "no"}, {name: "appx/y", body: "no"},
	})
	var got []string
	skipped, err := Walk(p, "app", 1<<20, func(e Entry, r io.Reader) error {
		b, _ := io.ReadAll(r)
		got = append(got, e.Name+":"+string(rune('0'+e.Kind))+":"+string(b))
		if e.Name == "run.sh" && e.Mode != 0o755 {
			t.Errorf("mode %o", e.Mode)
		}
		return nil
	})
	if err != nil {
		t.Fatal(err)
	}
	if skipped != 3 {
		t.Errorf("skipped %d (bad link, hard link, device)", skipped)
	}
	want := ":1:,Dockerfile:0:FROM x,run.sh:0:#!/bin/sh,l:2:"
	if strings.Join(got, ",") != want {
		t.Fatalf("%v", got)
	}
}

func TestWalkRefusesUnsafeAndHuge(t *testing.T) {
	for name, ents := range map[string][]tarEnt{
		"dotdot":   {{name: "../evil", body: "x"}},
		"absolute": {{name: "/evil", body: "x"}},
	} {
		if _, err := Walk(makeTar(t, ents), "", 1<<20, func(Entry, io.Reader) error { return nil }); err == nil {
			t.Errorf("%s must be refused", name)
		}
	}
	if _, err := Walk(makeTar(t, []tarEnt{{name: "a", body: strings.Repeat("x", 100)}}), "", 10, func(Entry, io.Reader) error { return nil }); err == nil {
		t.Error("a total over the limit must be refused")
	}
}
