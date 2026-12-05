package ops

import (
	"context"
	"strings"
	"testing"
	"time"
)

var testDigest = "sha256:" + strings.Repeat("a", 64)

func imageDeploy() DeployArgs {
	port := 8080
	return DeployArgs{Cell: "c-01h00000000000000000000001", Service: "s-01h00000000000000000000001", Kind: "app", Runtime: "image", Port: &port,
		Image:  &Image{Name: "nginx", Tag: "1", Digest: testDigest},
		Limits: &Limits{CPU: 1, MemoryMB: 512, DiskGB: 5}}
}

func codeOf(err error) string {
	if oe, ok := err.(*Error); ok {
		return oe.Code
	}
	if err != nil {
		return err.Error()
	}
	return ""
}

// ADR-0028 Tests: digest missing, registry outside the allowlist, env regex and control characters, volume path rules,
// policyExceptions never apply, typed ports with reserved-port checks.
func TestImageDeployValidation(t *testing.T) {
	if err := imageDeploy().Validate(); err != nil {
		t.Fatalf("base case: %v", err)
	}
	cases := map[string]struct {
		mut  func(a *DeployArgs)
		code string
	}{
		"digest missing":       {func(a *DeployArgs) { a.Image.Digest = "" }, CodeImageUnpinned},
		"digest malformed":     {func(a *DeployArgs) { a.Image.Digest = "sha256:abc" }, CodeArgsInvalid},
		"registry not allowed": {func(a *DeployArgs) { a.Image.Name = "evil.example.com/x/y" }, CodeImageRegistryForbidden},
		"registry with port":   {func(a *DeployArgs) { a.Image.Name = "ghcr.io:5000/x/y" }, CodeArgsInvalid},
		"policy exceptions":    {func(a *DeployArgs) { a.PolicyExceptions = []string{"compose.no_privileged"} }, CodeOpInvalid},
		"no limits":            {func(a *DeployArgs) { a.Limits = nil }, CodeArgsInvalid},
		"env name":             {func(a *DeployArgs) { a.Env = Env{Flat: map[string]string{"lower": "x"}} }, CodeArgsInvalid},
		"env newline":          {func(a *DeployArgs) { a.Env = Env{Flat: map[string]string{"A": "x\ny"}} }, CodeArgsInvalid},
		"env nul":              {func(a *DeployArgs) { a.Env = Env{Flat: map[string]string{"A": "x\x00"}} }, CodeArgsInvalid},
		"env cr":               {func(a *DeployArgs) { a.Env = Env{Flat: map[string]string{"A": "x\ry"}} }, CodeArgsInvalid},
		"env nested":           {func(a *DeployArgs) { a.Env = Env{Nested: map[string]map[string]string{"web": {"A": "1"}}} }, CodeArgsInvalid},
		"env too long":         {func(a *DeployArgs) { a.Env = Env{Flat: map[string]string{"A": strings.Repeat("x", 5000)}} }, CodeArgsInvalid},
		"volume under /proc":   {func(a *DeployArgs) { a.Volumes = []ImageVolume{{Name: "d", Path: "/proc/x", SizeGB: 1}} }, CodeVolumeInvalid},
		"volume under /dev":    {func(a *DeployArgs) { a.Volumes = []ImageVolume{{Name: "d", Path: "/dev", SizeGB: 1}} }, CodeVolumeInvalid},
		"volume dotdot":        {func(a *DeployArgs) { a.Volumes = []ImageVolume{{Name: "d", Path: "/a/../b", SizeGB: 1}} }, CodeVolumeInvalid},
		"volume relative":      {func(a *DeployArgs) { a.Volumes = []ImageVolume{{Name: "d", Path: "data", SizeGB: 1}} }, CodeVolumeInvalid},
		"volume root":          {func(a *DeployArgs) { a.Volumes = []ImageVolume{{Name: "d", Path: "/", SizeGB: 1}} }, CodeVolumeInvalid},
		"volume no size":       {func(a *DeployArgs) { a.Volumes = []ImageVolume{{Name: "d", Path: "/data"}} }, CodeVolumeInvalid},
		"volume overlap": {func(a *DeployArgs) {
			a.Volumes = []ImageVolume{{Name: "a", Path: "/d", SizeGB: 1}, {Name: "b", Path: "/d/x", SizeGB: 1}}
		}, CodeVolumeInvalid},
		"volume duplicate": {func(a *DeployArgs) {
			a.Volumes = []ImageVolume{{Name: "a", Path: "/d", SizeGB: 1}, {Name: "a", Path: "/e", SizeGB: 1}}
		}, CodeVolumeInvalid},
		"public reserved": {func(a *DeployArgs) {
			a.Ports = []ImagePort{{Name: "ssh", Proto: "tcp", ContainerPort: 2200, Public: true, PublicPort: 22}}
		}, CodePortsForbidden},
		"public port 25": {func(a *DeployArgs) {
			a.Ports = []ImagePort{{Name: "smtp", Proto: "tcp", ContainerPort: 25, Public: true, PublicPort: 25}}
		}, CodePortsForbidden},
		"edge port published": {func(a *DeployArgs) {
			a.Ports = []ImagePort{{Name: "web", Proto: "tcp", ContainerPort: 8080, Public: true, PublicPort: 18080}}
		}, CodePortsForbidden},
		"port both forms": {func(a *DeployArgs) {
			a.Ports = []ImagePort{{Name: "x", Proto: "tcp", ContainerPort: 80, ContainerPortFrom: 80, ContainerPortTo: 81}}
		}, CodeArgsInvalid},
		"range width differs": {func(a *DeployArgs) {
			a.Ports = []ImagePort{{Name: "x", Proto: "udp", ContainerPortFrom: 100, ContainerPortTo: 109, Public: true, PublicPortFrom: 40000, PublicPortTo: 40005}}
		}, CodeArgsInvalid},
		"duplicate port name": {func(a *DeployArgs) {
			a.Ports = []ImagePort{{Name: "x", Proto: "tcp", ContainerPort: 81}, {Name: "x", Proto: "tcp", ContainerPort: 82}}
		}, CodeArgsInvalid},
		"upstream scheme":    {func(a *DeployArgs) { a.Upstream = &ImageUpstream{Scheme: "ftp"} }, CodeArgsInvalid},
		"insecure w/o https": {func(a *DeployArgs) { a.TLSInsecureInternal = true }, CodeOpInvalid},
		"egress port 25":     {func(a *DeployArgs) { a.Egress = []string{"mail.example.com:25"} }, "egress.port25_forbidden"},
		"egress private":     {func(a *DeployArgs) { a.Egress = []string{"10.0.0.0/8:443"} }, "egress.invalid"},
	}
	for name, c := range cases {
		a := imageDeploy()
		c.mut(&a)
		if got := codeOf(a.Validate()); got != c.code {
			t.Errorf("%s: %s, want %s", name, got, c.code)
		}
	}
	// the fields of the image runtime are refused for every other runtime
	a := DeployArgs{Cell: "c-01h00000000000000000000001", Service: "s-01h00000000000000000000001", Kind: "website", Runtime: "static", Limits: &Limits{CPU: 1, MemoryMB: 512, DiskGB: 5}}
	if codeOf(a.Validate()) != CodeOpInvalid {
		t.Errorf("limits on a website: %v", a.Validate())
	}
}

func TestImageDeployAcceptsDeclaredPortsAndVolumes(t *testing.T) {
	a := imageDeploy()
	a.Ports = []ImagePort{{Name: "web", Proto: "tcp", ContainerPort: 8080}, {Name: "game", Proto: "tcp", ContainerPort: 25565, Public: true, PublicPort: 25565},
		{Name: "voice", Proto: "udp", ContainerPortFrom: 30000, ContainerPortTo: 30009, Public: true, PublicPortFrom: 40000, PublicPortTo: 40009}}
	a.Volumes = []ImageVolume{{Name: "data", Path: "/var/lib/data", SizeGB: 10}, {Name: "logs", Path: "/var/log/app", SizeGB: 1}}
	a.Upstream = &ImageUpstream{Scheme: "https"}
	a.TLSInsecureInternal = true
	a.Egress = []string{"api.example.com:443"}
	if err := a.Validate(); err != nil {
		t.Fatal(err)
	}
}

func TestParseImageAndAllowlist(t *testing.T) {
	for name, want := range map[string]string{"nginx": "docker.io/library/nginx", "grafana/grafana": "docker.io/grafana/grafana",
		"ghcr.io/org/app": "ghcr.io/org/app", "registry.gitlab.com/crafty-controller/crafty-4": "registry.gitlab.com/crafty-controller/crafty-4"} {
		ref, err := ParseImage(name, "1", "")
		if err != nil || ref.Registry+"/"+ref.Repo != want {
			t.Errorf("%s: %+v %v", name, ref, err)
		}
	}
	for _, bad := range []string{"", "a b", "NGINX", "nginx@sha256:aa", "a:b", "x/../y", "ghcr.io/Org/App"} {
		if _, err := ParseImage(bad, "", ""); err == nil {
			t.Errorf("%q must be refused", bad)
		}
	}
	if !RegistryAllowed("quay.io", DefaultRegistryAllowlist) || RegistryAllowed("quay.io.evil.com", DefaultRegistryAllowlist) || RegistryAllowed("*.io", DefaultRegistryAllowlist) {
		t.Error("exact match only")
	}
	if ImageTrust(ImageRef{Registry: "docker.io", Repo: "library/nginx"}) != "official" || ImageTrust(ImageRef{Registry: "docker.io", Repo: "x/y"}) != "community" {
		t.Error("trust")
	}
}

func TestImageResolveArgs(t *testing.T) {
	ok := []ImageResolveArgs{{Name: "nginx", Tag: "1.27"}, {Name: "ghcr.io/o/a", Digest: testDigest}}
	for _, a := range ok {
		if err := a.Validate(); err != nil {
			t.Errorf("%+v: %v", a, err)
		}
	}
	for _, a := range []ImageResolveArgs{{Name: "nginx"}, {Name: "nginx", Tag: "1", Digest: testDigest}, {Name: "evil.example.com/x", Tag: "1"}} {
		if err := a.Validate(); err == nil {
			t.Errorf("%+v must be refused", a)
		}
	}
}

func TestNewCodesHaveTheirStatus(t *testing.T) {
	for code, want := range map[string]int{CodeImageUnpinned: 400, CodeImageRegistryForbidden: 400, CodeImageTooLarge: 400, CodeImageOperatorOnly: 403,
		CodeImagePullFailed: 409, CodeImageDigestMismatch: 409, CodeOCIUnsupported: 409, CodeTerminalNoShell: 409, CodeVolumeInvalid: 400, CodeRuntimeUnsupportedTier: 409} {
		if got := Errorf(code, "x").Status(); got != want {
			t.Errorf("%s: %d, want %d", code, got, want)
		}
	}
}

func TestMetaSink(t *testing.T) {
	AddMeta(context.Background(), "k", 1) // no sink: no effect, no panic
	sink := map[string]any{}
	AddMeta(WithMeta(context.Background(), sink), "k", 1)
	if sink["k"] != 1 {
		t.Error("meta")
	}
}

func TestStripControl(t *testing.T) {
	for in, want := range map[string]string{
		"plain":                    "plain",
		"\x1b[31mred\x1b[0m":       "red",
		"a\x1b]0;title\x07b":       "ab",
		"a\x1b]0;title\x1b\\b":     "ab",
		"\x1b[2J\x1b[Hx":           "x",
		"bell\x07 nul\x00 del\x7f": "bell nul del",
		"tab\tkept":                "tab\tkept",
		"c1\u0085\u009bx":          "c1x",
		"trail\x1b":                "trail",
		"\x1bPdcs\x1b\\after":      "after",
		"bad\xffutf":               "bad�utf",
		"\x1b[1;2":                 "",
		// BC-17: bidirectional controls, marks, zero-width characters, byte order mark and line separators are dropped
		"a\u202eb\u202ac\u202dd\u202ce\u202bf": "abcdef",
		"x\u2066y\u2067z\u2068w\u2069":         "xyzw",
		"l\u200er\u200fm\u061cn":               "lrmn",
		"z\u200bw\u200cj\u200d\ufeffk":         "zwjk",
		"line\u2028two\u2029three":             "linetwothree",
		"ünï ☃ 日本":                             "ünï ☃ 日本",
	} {
		if got := StripControl(in); got != want {
			t.Errorf("%q: %q, want %q", in, got, want)
		}
	}
}

func TestSanitizeLogBounds(t *testing.T) {
	now := time.Date(2026, 12, 5, 12, 0, 0, 0, time.UTC)
	var sb strings.Builder
	for i := 0; i < 1000; i++ {
		sb.WriteString("l\n")
	}
	res := SanitizeLog([]byte(sb.String()), 10, now)
	if len(res.Lines) != 10 || !res.Truncated {
		t.Errorf("lines: %d %v", len(res.Lines), res.Truncated)
	}
	long := SanitizeLog([]byte(strings.Repeat("x", MaxLogLineRune*3)+"\n"), 10, now)
	if len(long.Lines) != 1 || len([]rune(long.Lines[0].Text)) != MaxLogLineRune || !long.Truncated {
		t.Errorf("line length: %+v", long)
	}
	big := SanitizeLog([]byte(strings.Repeat("0123456789\n", MaxLogBytes/5)), 1000000, now)
	if !big.Truncated {
		t.Error("input over the byte limit must report truncation")
	}
	total := 0
	for _, l := range big.Lines {
		total += len(l.Text) + 1
	}
	if total > MaxLogBytes {
		t.Errorf("output %d bytes", total)
	}
	small := SanitizeLog([]byte("a\r\nb\n\n"), 10, now)
	if small.Truncated || len(small.Lines) != 2 || small.Lines[0].Text != "a" || small.Lines[0].Stream != "stdout" || small.Lines[0].Time != "2026-12-05T12:00:00Z" {
		t.Errorf("%+v", small)
	}
	if empty := SanitizeLog(nil, 10, now); empty.Lines == nil || len(empty.Lines) != 0 {
		t.Error("empty result is [] not null")
	}
}
