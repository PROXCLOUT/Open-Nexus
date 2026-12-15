package ops

import (
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/nodeapp"
)

func TestSystemPackageAllowlistIsExactlyTheChromiumDeps(t *testing.T) {
	want := "fonts-liberation fonts-noto-color-emoji libasound2t64 libatk-bridge2.0-0t64 libatk1.0-0t64 libatspi2.0-0t64 libcairo2 libcups2t64 libdrm2 libgbm1 libnspr4 libnss3 libpango-1.0-0 libxcomposite1 libxdamage1 libxfixes3 libxkbcommon0 libxrandr2"
	if got := strings.Join(SystemPackageNames(), " "); got != want {
		t.Fatalf("the allowlist changed (a reviewed change):\n%s\n%s", got, want)
	}
}

func TestStorePrepareValidate(t *testing.T) {
	ok := StorePrepare{Node: "22", SystemPackages: []string{"libnss3", "libgbm1"}}
	if err := ok.Validate(); err != nil {
		t.Fatal(err)
	}
	for name, p := range map[string]StorePrepare{
		"unknown package": {SystemPackages: []string{"curl"}},
		"glob":            {SystemPackages: []string{"libnss3*"}},
		"version pin":     {SystemPackages: []string{"libnss3=1"}},
		"option":          {SystemPackages: []string{"--allow-unauthenticated"}},
		"duplicate":       {SystemPackages: []string{"libnss3", "libnss3"}},
		"debian node":     {Node: "20"},
		"unknown node":    {Node: "18"},
	} {
		if p.Validate() == nil {
			t.Errorf("%s must be refused", name)
		}
	}
	if (&StorePrepare{}).Empty() != true || (*StorePrepare)(nil).Empty() != true || ok.Empty() {
		t.Error("Empty")
	}
}

func TestStoreScriptPrepareOnlyForInstallAndUpdate(t *testing.T) {
	dec := func(phase, prep string) *Error {
		_, e := Specs["store.script.run"].Decode([]byte(strings.Replace(storeSeed(phase, "echo hi\n", "null"), `"timeoutSeconds":120`, `"timeoutSeconds":120,"prepare":`+prep, 1)))
		return e
	}
	good := `{"node":"22","systemPackages":["libnss3"]}`
	if e := dec("install", good); e != nil {
		t.Fatal(e)
	}
	if e := dec("update", good); e != nil {
		t.Fatal(e)
	}
	if dec("healthcheck", good) == nil || dec("uninstall", good) == nil {
		t.Error("prepare is only for install and update")
	}
	if e := dec("install", `{"systemPackages":["git"]}`); e == nil || e.Code != CodeSystemPackageForbidden {
		t.Errorf("want %s, got %v", CodeSystemPackageForbidden, e)
	}
}

func TestStackStartCommand(t *testing.T) {
	for _, argv := range [][]string{
		{"sh", "/srv/project/app/opennexus/start.sh"},
		{"node", "server.js"},
		{"npm", "start"},
	} {
		if err := nodeapp.ValidateStackStart(argv); err != nil {
			t.Errorf("%v: %v", argv, err)
		}
	}
	for _, argv := range [][]string{
		{"sh"},
		{"sh", "-c", "id"},
		{"sh", "-c", "/srv/project/x.sh"},
		{"sh", "/srv/project/app/start.sh", "extra"},
		{"sh", "/etc/passwd"},
		{"sh", "/srv/project/../etc/x.sh"},
		{"sh", "/srv/project//x.sh"},
		{"sh", "/srv/project/app/start.py"},
		{"sh", "relative.sh"},
		{"sh", "/srv/project/a b.sh"},
		{"bash", "/srv/project/x.sh"},
		{"/bin/sh", "/srv/project/x.sh"},
	} {
		if nodeapp.ValidateStackStart(argv) == nil {
			t.Errorf("%v must be refused", argv)
		}
	}
	// the plain validator (uploads, git) never accepts sh
	if nodeapp.ValidateStart([]string{"sh", "/srv/project/app/opennexus/start.sh"}) == nil {
		t.Error("sh is a stack-only start command")
	}
}

func TestDeployStackSource(t *testing.T) {
	node := `{"version":"22","packageManager":"npm","installCommand":[],"buildCommand":null,"startCommand":["sh","/srv/project/app/opennexus/start.sh"],"requireLockfile":false,"workingDirectory":".","nodeEnv":"production"}`
	d := func(source, nd string) *Error {
		return decodeDeploy(`{"cell":"` + testCell + `","service":"` + testSvc + `","kind":"app","runtime":"node","source":` + source + `,"port":3000,"env":{},"node":` + nd + `}`)
	}
	if e := d(`{"stack":true}`, node); e != nil {
		t.Fatal(e)
	}
	if d(`{"git":"https://h/x.git","ref":"main"}`, node) == nil {
		t.Error("sh start needs source.stack")
	}
	if d(`{"stack":true,"git":"https://h/x.git","ref":"main"}`, node) == nil {
		t.Error("stack excludes git")
	}
	if d(`{"stack":true}`, strings.Replace(node, `"installCommand":[]`, `"installCommand":["npm","ci"]`, 1)) == nil {
		t.Error("a stack app is not installed by nexusd")
	}
	if d(`{"stack":true}`, strings.Replace(node, `["sh","/srv/project/app/opennexus/start.sh"]`, `["sh","-c","id"]`, 1)) == nil {
		t.Error("sh -c")
	}
	raw := `{"cell":"` + testCell + `","service":"` + testSvc + `","kind":"app","runtime":"auto","source":{"stack":true},"port":3000,"env":{}}`
	if decodeDeploy(raw) == nil {
		t.Error("stack only for runtime node")
	}
}
