package ops

import "testing"

const tgSvc = "s-01jabcdefghjkmnpqrstvwxyz0"

func TestGitURLCredentialsAreRefused(t *testing.T) {
	for g, ok := range map[string]bool{
		"https://github.com/acme/shop.git":              true,
		"ssh://git@github.com/acme/shop.git":            true,
		"ssh://git@host.example/x.git":                  true,
		"https://user:token@github.com/acme/shop.git":   false,
		"https://ghp_abcdef@github.com/acme/shop.git":   false,
		"https://x-access-token:abc@github.com/a/b.git": false,
		"https://:token@github.com/a/b.git":             false,
		"ssh://git:secret@github.com/a/b.git":           false,
		"ssh://deploy@github.com/a/b.git":               false,
		"https://git@github.com/a/b.git":                false,
	} {
		err := validGit(g)
		if (err == nil) != ok {
			t.Errorf("validGit(%q) = %v, want ok=%v", g, err, ok)
		}
		if HasURLCredentials(g) == ok && g != "ssh://git@host.example/x.git" {
			t.Errorf("HasURLCredentials(%q) disagrees with validGit", g)
		}
	}
}

func TestPrivateSourceNeedsTheCanonicalGitHubURL(t *testing.T) {
	for g, ok := range map[string]bool{
		"ssh://git@github.com/acme/shop.git":      true,
		"ssh://git@github.com/acme/shop":          false,
		"ssh://git@github.com/acme/shop.git/x":    false,
		"ssh://git@gitlab.com/acme/shop.git":      false,
		"https://github.com/acme/shop.git":        false,
		"ssh://git@github.com/ac me/shop.git":     false,
		"ssh://git@github.com/../shop.git":        false,
		"ssh://git@github.com:2222/acme/shop.git": false,
	} {
		a := DeployArgs{Cell: testCell, Service: testSvc, Kind: "website", Runtime: "static", Source: &Source{Git: g, Ref: "main", Private: true}}
		if (a.Validate() == nil) != ok {
			t.Errorf("private %q: want ok=%v, got %v", g, ok, a.Validate())
		}
	}
}

func TestGitKeyOpsSpecs(t *testing.T) {
	args := `{"cell":"` + testCell + `","service":"` + tgSvc + `"`
	for _, op := range []string{"git.key.create", "git.key.rotate", "git.key.delete"} {
		if _, err := Specs[op].Decode([]byte(args + `}`)); err != nil {
			t.Errorf("%s: %v", op, err)
		}
		if _, err := Specs[op].Decode([]byte(`{"cell":"` + testCell + `","service":"../x"}`)); err == nil {
			t.Errorf("%s: a path in service must be refused", op)
		}
		if _, err := Specs[op].Decode([]byte(args + `,"extra":1}`)); err == nil {
			t.Errorf("%s: unknown fields must be refused", op)
		}
		if ReadOnly(op) {
			t.Errorf("%s changes the node", op)
		}
	}
	if d := Specs["git.key.delete"].Destructive; d == nil || !d(nil) {
		t.Error("git.key.delete is destructive")
	}
	ok := args + `,"git":"ssh://git@github.com/acme/shop.git","ref":"main"}`
	if _, err := Specs["git.check"].Decode([]byte(ok)); err != nil {
		t.Errorf("git.check: %v", err)
	}
	for _, bad := range []string{
		`,"git":"https://github.com/acme/shop.git","ref":"main"}`,
		`,"git":"https://u:t@github.com/acme/shop.git","ref":"main"}`,
		`,"git":"ssh://git@github.com/acme/shop.git","ref":"-x"}`,
	} {
		if _, err := Specs["git.check"].Decode([]byte(args + bad)); err == nil {
			t.Errorf("git.check must refuse %s", bad)
		}
	}
}
