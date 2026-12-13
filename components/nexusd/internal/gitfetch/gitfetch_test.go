package gitfetch

import (
	"strings"
	"testing"
)

func TestEnvChecksEveryInput(t *testing.T) {
	good := Params{Mode: ModeFetch, Repo: "ssh://git@github.com/acme/shop.git", Ref: "feature/x-1.2"}
	env, err := good.Env()
	if err != nil {
		t.Fatal(err)
	}
	if env["NX_REPO"] != "acme/shop.git" || env["NX_REF"] != "feature/x-1.2" || env["NX_MODE"] != "fetch" || env["NX_MAX_KB"] != "204800" {
		t.Errorf("env: %v", env)
	}
	for name, p := range map[string]Params{
		"other host":   {Mode: ModeFetch, Repo: "ssh://git@gitlab.com/acme/shop.git", Ref: "main"},
		"https":        {Mode: ModeFetch, Repo: "https://github.com/acme/shop.git", Ref: "main"},
		"credentials":  {Mode: ModeFetch, Repo: "ssh://user:tok@github.com/acme/shop.git", Ref: "main"},
		"dash ref":     {Mode: ModeFetch, Repo: good.Repo, Ref: "-x"},
		"dotdot ref":   {Mode: ModeFetch, Repo: good.Repo, Ref: "a..b"},
		"shell ref":    {Mode: ModeFetch, Repo: good.Repo, Ref: "a;id"},
		"space ref":    {Mode: ModeFetch, Repo: good.Repo, Ref: "a b"},
		"lock ref":     {Mode: ModeFetch, Repo: good.Repo, Ref: "a.lock"},
		"empty ref":    {Mode: ModeFetch, Repo: good.Repo, Ref: ""},
		"bad mode":     {Mode: "x", Repo: good.Repo, Ref: "main"},
		"tiny limit":   {Mode: ModeFetch, Repo: good.Repo, Ref: "main", MaxBytes: 10},
		"huge limit":   {Mode: ModeFetch, Repo: good.Repo, Ref: "main", MaxBytes: MaxBytes + 1},
		"path in repo": {Mode: ModeFetch, Repo: "ssh://git@github.com/../shop.git", Ref: "main"},
	} {
		if _, err := p.Env(); err == nil {
			t.Errorf("%s must be refused", name)
		}
	}
}

func TestParseResult(t *testing.T) {
	c := strings.Repeat("a", 40)
	r, err := ParseResult([]byte("status=ok\ncommit=" + c + "\nbytes=12\n"))
	if err != nil || r.Status != StatusOK || r.Commit != c || r.Bytes != 12 {
		t.Fatalf("%+v %v", r, err)
	}
	for _, s := range []string{StatusAuth, StatusHostKey, StatusNoRef, StatusFailed, StatusTooLarge} {
		if r, err := ParseResult([]byte("status=" + s + "\n")); err != nil || r.Status != s {
			t.Errorf("%s: %+v %v", s, r, err)
		}
	}
	for _, bad := range []string{"", "status=weird\n", "status=ok\ncommit=zz\n", "status=ok\nbytes=-1\n", strings.Repeat("x", 5000)} {
		if _, err := ParseResult([]byte(bad)); err == nil {
			t.Errorf("%q must be refused", bad)
		}
	}
}

// The script is a constant: it must hold the pinned-host-key options and nothing that takes input from anywhere but NX_*.
func TestScriptKeepsTheFixedVector(t *testing.T) {
	for _, want := range []string{"StrictHostKeyChecking=yes", "UserKnownHostsFile=" + KnownHostsPath, "IdentitiesOnly=yes", "BatchMode=yes",
		"mlkem768x25519-sha256", "HostKeyAlgorithms=ssh-ed25519", "protocol.allow=never", "core.hooksPath=/dev/null", "ForwardAgent=no"} {
		if !strings.Contains(Script, want) {
			t.Errorf("the script lacks %q", want)
		}
	}
	for _, bad := range []string{"StrictHostKeyChecking=no", "StrictHostKeyChecking=accept-new", "eval ", "curl", "http://"} {
		if strings.Contains(Script, bad) {
			t.Errorf("the script must not contain %q", bad)
		}
	}
}
