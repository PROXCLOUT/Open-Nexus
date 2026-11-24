package incus

import (
	"context"
	"crypto/ed25519"
	"crypto/rand"
	"crypto/x509"
	"encoding/base64"
	"encoding/json"
	"encoding/pem"
	"os"
	"path/filepath"
	"reflect"
	"strings"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/backend"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/backend/fake"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/edgebuild"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

func wafArgs(mutate func(*ops.WafConfigSetArgs)) ops.WafConfigSetArgs {
	future := time.Now().Add(48 * time.Hour).UTC().Format(time.RFC3339)
	past := time.Now().Add(-48 * time.Hour).UTC().Format(time.RFC3339)
	a := ops.WafConfigSetArgs{
		Sites: []ops.WafSite{
			{Host: "shop.example.com", Mode: "block", Paranoia: 2, Exclusions: []ops.WafExclusion{
				{RuleID: ptr(942100), Target: ops.WafTarget{PathPrefix: ptr("/checkout")}, ExpiresAt: future},
				{RuleTag: ptr("attack-sqli"), Target: ops.WafTarget{Variable: ptr("ARGS"), Name: ptr("comment")}, ExpiresAt: future},
				{RuleID: ptr(941100), Target: ops.WafTarget{}, ExpiresAt: past}, // expired: never written
			}},
			{Host: "blog.example.com", Mode: "detect", Paranoia: 1, Exclusions: []ops.WafExclusion{}},
			{Host: "off.example.com", Mode: "off", Paranoia: 1, Exclusions: []ops.WafExclusion{}},
		},
		CrsVersion:       "4.25.0",
		AnomalyThreshold: ops.WafThreshold{Inbound: 5, Outbound: 4},
		BodyLimits:       ops.WafBodyLimits{RequestKb: 128, UploadMb: 16},
		CustomRules: []ops.WafCustomRule{
			{ID: 9000001, Mode: "block", SecLang: `SecRule REQUEST_URI "@contains /wp-login.php" "id:9000001,phase:1,deny,status:403,msg:'no wp login'"`, Scope: ops.WafScope{Host: ptr("shop.example.com")}},
			{ID: 9000002, Mode: "detect", SecLang: `SecRule REQUEST_HEADERS:User-Agent "@contains curl" "id:9000002,phase:1,deny,msg:'curl seen'"`, Scope: ops.WafScope{}},
		},
	}
	if mutate != nil {
		mutate(&a)
	}
	return a
}

func TestWafConfigBecomesCorazaDirectives(t *testing.T) {
	e := newEdge(t)
	ctx := context.Background()
	// the edge already has the deny route, a session route and a customer route: the WAF routes go between the first two and the last
	e.cm.mu.Lock()
	e.cm.routes = []json.RawMessage{
		json.RawMessage(`{"@id":"nexus-deny-cells"}`), json.RawMessage(`{"@id":"nexus-session.dbadmin.x.y"}`),
		json.RawMessage(`{"@id":"nexus-waf.stale.example.com"}`), json.RawMessage(`{"@id":"nexus-route.c.s.shop.example.com"}`),
	}
	e.cm.mu.Unlock()
	res, err := e.b.WafConfigSet(ctx, wafArgs(nil))
	if err != nil {
		t.Fatalf("%v %+v", err, res)
	}
	if !res.Applied || res.ReloadedAt == nil || len(res.Hash) != 64 || res.Errors == nil || len(res.Errors) != 0 {
		t.Errorf("result %+v", res)
	}
	var ids []string
	for _, r := range e.cm.Routes() {
		var id idHolder
		_ = json.Unmarshal(r, &id)
		ids = append(ids, id.ID)
	}
	want := []string{"nexus-deny-cells", "nexus-session.dbadmin.x.y", "nexus-waf.blog.example.com", "nexus-waf.shop.example.com", "nexus-route.c.s.shop.example.com"}
	if !reflect.DeepEqual(ids, want) {
		t.Fatalf("route order %v, want %v", ids, want)
	}
	var shop, blog struct {
		Handle []struct {
			Handler    string `json:"handler"`
			Directives string `json:"directives"`
			LoadCRS    bool   `json:"load_owasp_crs"`
		} `json:"handle"`
	}
	rs := e.cm.Routes()
	_ = json.Unmarshal(rs[2], &blog)
	_ = json.Unmarshal(rs[3], &shop)
	if len(shop.Handle) != 2 || shop.Handle[0].Handler != "waf" || !shop.Handle[0].LoadCRS {
		t.Fatalf("shop handlers: %+v", shop.Handle)
	}
	main, detect := shop.Handle[0].Directives, shop.Handle[1].Directives
	for _, w := range []string{
		"SecRuleEngine On", "Include @owasp_crs/*.conf", "SecRequestBodyLimit 16777216", "SecRequestBodyNoFilesLimit 131072",
		"setvar:tx.blocking_paranoia_level=2", "setvar:tx.inbound_anomaly_score_threshold=5", "setvar:tx.outbound_anomaly_score_threshold=4",
		`@beginsWith /checkout" "id:8000100,phase:1,pass,nolog,t:none,ctl:ruleRemoveById=942100"`,
		"ctl:ruleRemoveTargetByTag=attack-sqli;ARGS:comment", "no wp login", "SecAuditLogParts ABKZ", "SecAuditLog /var/log/caddy/waf-audit.json",
	} {
		if !strings.Contains(main, w) {
			t.Errorf("main directives lack %q:\n%s", w, main)
		}
	}
	if strings.Contains(main, "941100") || strings.Contains(main, "curl seen") {
		t.Errorf("an expired exclusion or a detect-only rule is in the blocking instance:\n%s", main)
	}
	// the exclusions precede the CRS rules (ctl only acts on later rules); the custom block rule follows them
	if strings.Index(main, "ctl:ruleRemoveById") > strings.Index(main, "Include @owasp_crs") || strings.Index(main, "no wp login") < strings.Index(main, "Include @owasp_crs") {
		t.Errorf("order of the directives:\n%s", main)
	}
	if !strings.Contains(detect, "SecRuleEngine DetectionOnly") || !strings.Contains(detect, "curl seen") || strings.Contains(detect, "owasp_crs") {
		t.Errorf("a detect rule runs alone in a detection-only instance:\n%s", detect)
	}
	// blog is in detect mode: one instance, DetectionOnly, with the global rule inside
	if len(blog.Handle) != 1 || !strings.Contains(blog.Handle[0].Directives, "SecRuleEngine DetectionOnly") || !strings.Contains(blog.Handle[0].Directives, "curl seen") || strings.Contains(blog.Handle[0].Directives, "no wp login") {
		t.Errorf("blog handlers: %+v", blog.Handle)
	}
	// stored with 0600, so a re-created edge gets it back
	if fi, err := os.Stat(filepath.Join(e.b.NodeDir, wafStateFile)); err != nil || fi.Mode().Perm() != 0o600 {
		t.Errorf("state file: %v %v", fi, err)
	}
	e.cm.mu.Lock()
	e.cm.routes = e.cm.routes[:2]
	e.cm.mu.Unlock()
	if err := e.b.applyWafStored(ctx); err != nil || len(e.cm.Routes()) != 4 {
		t.Errorf("reload of the stored configuration: %v %d", err, len(e.cm.Routes()))
	}
}

type idHolder struct {
	ID string `json:"@id"`
}

func TestWafConfigFailureKeepsTheOldConfiguration(t *testing.T) {
	e := newEdge(t)
	ctx := context.Background()
	if _, err := e.b.WafConfigSet(ctx, wafArgs(nil)); err != nil {
		t.Fatal(err)
	}
	before, _ := os.ReadFile(filepath.Join(e.b.NodeDir, wafStateFile))
	routesBefore := e.cm.Routes()
	// Caddy refuses the new configuration
	e.cm.mu.Lock()
	e.cm.failPath = "/config/apps/http/servers/nexus/routes"
	e.cm.mu.Unlock()
	_, err := e.b.WafConfigSet(ctx, wafArgs(func(a *ops.WafConfigSetArgs) { a.Sites = a.Sites[:1] }))
	if err == nil || err.(*ops.Error).Code != ops.CodeWafApplyFailed {
		t.Fatalf("error %v", err)
	}
	after, _ := os.ReadFile(filepath.Join(e.b.NodeDir, wafStateFile))
	if string(before) != string(after) || !reflect.DeepEqual(routesBefore, e.cm.Routes()) {
		t.Error("the previous configuration must stay active and stored")
	}
	// an edge without the module cannot load anything
	e.cm.mu.Lock()
	e.cm.failPath = ""
	e.cm.mu.Unlock()
	e.modules = "tls.issuance.acme\n"
	e.b.forgetModules()
	if _, err := e.b.WafConfigSet(ctx, wafArgs(nil)); err == nil || err.(*ops.Error).Code != ops.CodeWafApplyFailed || !strings.Contains(err.Error(), "no Coraza module") {
		t.Errorf("edge without Coraza: %v", err)
	}
	// validateOnly never touches the edge, with or without the module
	if res, err := e.b.WafConfigSet(ctx, wafArgs(func(a *ops.WafConfigSetArgs) { a.ValidateOnly = true })); err != nil || res.Applied {
		t.Errorf("validateOnly: %v %+v", err, res)
	}
}

// The fake and the Incus backend start from the same code: the same input is accepted or refused, with the same issues.
func TestWafInputIsJudgedLikeTheFake(t *testing.T) {
	e := newEdge(t)
	ctx := context.Background()
	fb, err := fake.New(t.TempDir())
	if err != nil {
		t.Fatal(err)
	}
	cases := map[string]func(*ops.WafConfigSetArgs){
		"valid": nil,
		"syntax": func(a *ops.WafConfigSetArgs) {
			a.CustomRules[0].SecLang = `SecRule REQUEST_URI "@rx (" "id:9000001,phase:1,deny"`
		},
		"unknown": func(a *ops.WafConfigSetArgs) {
			a.CustomRules[0].SecLang = `SecRule NOPE "@rx a" "id:9000001,phase:1,deny"`
		},
		"include": func(a *ops.WafConfigSetArgs) { a.CustomRules[0].SecLang = `Include /etc/passwd` },
		"engine":  func(a *ops.WafConfigSetArgs) { a.CustomRules[0].SecLang = `SecRuleEngine Off` },
		"exec": func(a *ops.WafConfigSetArgs) {
			a.CustomRules[0].SecLang = `SecRule ARGS "@inspectFile /bin/x" "id:9000001,phase:2,deny"`
		},
		"idrange": func(a *ops.WafConfigSetArgs) { a.CustomRules[0].SecLang = `SecRule ARGS "@rx a" "id:12,phase:2,deny"` },
	}
	for name, mutate := range cases {
		a := wafArgs(mutate)
		a.ValidateOnly = true
		got, gerr := e.b.WafConfigSet(ctx, a)
		want, werr := fb.WafConfigSet(ctx, a)
		code := func(err error) string {
			if err == nil {
				return ""
			}
			return err.(*ops.Error).Code
		}
		if code(gerr) != code(werr) || !reflect.DeepEqual(got.Errors, want.Errors) || got.Hash != want.Hash {
			t.Errorf("%s: incus %q %+v, fake %q %+v", name, code(gerr), got.Errors, code(werr), want.Errors)
		}
		// warnings: Incus adds its own (crs pinning, no dry run); the parser's warnings are the same
		for _, w := range want.Warnings {
			found := false
			for _, g := range got.Warnings {
				found = found || reflect.DeepEqual(g, w)
			}
			if !found {
				t.Errorf("%s: warning %+v missing", name, w)
			}
		}
	}
	// samples need a separate Coraza instance: said clearly, not faked
	a := wafArgs(func(a *ops.WafConfigSetArgs) {
		a.ValidateOnly = true
		a.DryRun = &ops.WafDryRun{SecLang: "", Paranoia: 2, IncludeCrs: true, Samples: []ops.WafSample{{Method: "GET", Path: "/", Headers: map[string]string{}}}}
	})
	res, err := e.b.WafConfigSet(ctx, a)
	if err != nil || res.Results != nil {
		t.Fatalf("dry run: %v %+v", err, res)
	}
	found := false
	for _, w := range res.Warnings {
		found = found || w.Code == "waf.dryrun_unavailable"
	}
	if !found {
		t.Errorf("warnings %+v", res.Warnings)
	}
}

func TestWafCrsVersionIsPinnedByTheBuild(t *testing.T) {
	e := newEdge(t)
	e.b.CaddyEntry = &edgebuild.Entry{CRS: "4.25.0", Coraza: "v3.8.1"}
	a := wafArgs(func(a *ops.WafConfigSetArgs) { a.CrsVersion = "4.8.0"; a.ValidateOnly = true })
	res, err := e.b.WafConfigSet(context.Background(), a)
	if err != nil {
		t.Fatal(err)
	}
	found := false
	for _, w := range res.Warnings {
		found = found || w.Code == "waf.crs_version_pinned"
	}
	if !found || res.CoreVersion != "coraza 3.8.1, crs 4.25.0" {
		t.Errorf("%+v", res)
	}
}

const corazaLine = `{"transaction":{"timestamp":"2026/11/24 10:15:00","unix_timestamp":1795601700,"id":"tx-0001","client_ip":"127.0.0.1","client_port":41000,` +
	`"request":{"method":"post","protocol":"HTTP/1.1","uri":"/checkout/pay?card=4111111111111111&token=SECRET","headers":{"Host":["Shop.Example.com:443"],"X-Forwarded-For":["203.0.113.9, 10.0.0.1"],"Cookie":["session=SECRET"]},"body":"card=4111111111111111"},` +
	`"response":{"status":403},"is_interrupted":true},` +
	`"messages":[{"actionset":"","message":"SQL Injection [data \"4111111111111111\"]","data":{"id":942100,"msg":"SQL Injection Attack Detected via libinjection","data":"4111111111111111","severity":2}},` +
	`{"message":"x","data":{"id":949110,"msg":"Inbound Anomaly Score Exceeded (Total Score: 5)"}}]}`

func TestWafAuditLineBecomesABoundedEventWithoutRequestData(t *testing.T) {
	ev, id, ok := ParseWafAuditLine([]byte(corazaLine))
	if !ok || id != "tx-0001" {
		t.Fatalf("%v %q", ok, id)
	}
	if ev.Host != "shop.example.com" || ev.Method != "POST" || ev.Path != "/checkout/pay" || ev.ClientIP != "203.0.113.9" || ev.Action != "blocked" || ev.Status != 403 {
		t.Errorf("event %+v", ev)
	}
	if len(ev.Rules) != 2 || ev.Rules[0].ID != 942100 || ev.Rules[0].Msg != "SQL Injection Attack Detected via libinjection" {
		t.Errorf("rules %+v", ev.Rules)
	}
	raw, _ := json.Marshal(ev)
	for _, leak := range []string{"4111", "SECRET", "card=", "token", "Cookie", "session"} {
		if strings.Contains(string(raw), leak) {
			t.Errorf("event leaks %q: %s", leak, raw)
		}
	}
	for _, bad := range []string{``, `not json`, `{}`, `{"transaction":{"id":"x"},"messages":[]}`, `{"transaction":{"id":"x"},"messages":[{"data":{"id":0}}]}`} {
		if _, _, ok := ParseWafAuditLine([]byte(bad)); ok {
			t.Errorf("%q accepted", bad)
		}
	}
	// a remote client that is no address
	if got := clientAddr("not-an-ip", "1.2.3.4"); got != "" {
		t.Errorf("client %q", got)
	}
}

func FuzzParseWafAuditLine(f *testing.F) {
	f.Add([]byte(corazaLine))
	f.Add([]byte(`{"transaction":{"id":"a","request":{"uri":"\u0000?\n"}},"messages":[{"data":{"id":1,"msg":"\n"}}]}`))
	f.Fuzz(func(t *testing.T, b []byte) {
		ev, _, ok := ParseWafAuditLine(b)
		if !ok {
			return
		}
		if len(ev.Path) > 200 || len(ev.Rules) > 8 || strings.ContainsAny(ev.Path, "\n?") {
			t.Fatalf("unbounded event %+v", ev)
		}
		for _, r := range ev.Rules {
			if len(r.Msg) > 120 || strings.ContainsAny(r.Msg, "\n") {
				t.Fatalf("rule %+v", r)
			}
		}
	})
}

func TestWafEventsAreDeliveredOnceAndTheLogIsBounded(t *testing.T) {
	e := newEdge(t)
	ctx := context.Background()
	size := "100"
	e.m.exec = func(argv []string) (int, string) {
		switch argv[0] {
		case "/usr/bin/stat":
			return 0, size + "\n"
		case "/usr/bin/tail":
			return 0, "garbage\n" + corazaLine + "\n" + corazaLine + "\n"
		}
		return 0, ""
	}
	evs := e.b.WafEvents(ctx)
	if len(evs) != 1 || evs[0].Host != "shop.example.com" {
		t.Fatalf("first poll: %+v", evs)
	}
	if again := e.b.WafEvents(ctx); len(again) != 0 {
		t.Errorf("the same transaction twice: %+v", again)
	}
	size = "9999999"
	truncated := false
	e.m.mu.Lock()
	e.m.exec = func(argv []string) (int, string) {
		if argv[0] == "/usr/bin/stat" {
			return 0, size
		}
		if argv[0] == "/usr/bin/truncate" {
			truncated = true
		}
		return 0, ""
	}
	e.m.mu.Unlock()
	e.b.WafEvents(ctx)
	if !truncated {
		t.Error("an audit log over its bound must be truncated")
	}
	var _ backend.WafEventSource = e.b
}

// A signed entry and a hash-checked binary are installed into the cell with the unit that keeps secrets out of the journal.
func TestEdgeProvisioningWithTheBuiltCaddy(t *testing.T) {
	m, b := newMock(t)
	ctx := context.Background()
	startCaddyMock(t, b, nil)
	dir := t.TempDir()
	bin := filepath.Join(dir, "caddy")
	if err := os.WriteFile(bin, []byte("\x7fELF pretend caddy"), 0o755); err != nil {
		t.Fatal(err)
	}
	sum, size, _ := edgebuild.FileSHA256(bin)
	entry := edgebuild.Entry{Schema: 1, Kind: "platform-binary", Name: "opennexus-edge-caddy", Role: "edge", InstallPath: "/usr/local/bin/caddy", GOOS: "linux", GOARCH: "amd64",
		SHA256: sum, Size: size, Caddy: "v2.11.9", WAF: "v2.6.2", DNSCloudflare: "v0.2.4", Coraza: "v3.8.1", CRS: "4.25.0", Toolchain: "1.27.4"}
	raw, _ := json.Marshal(entry)
	pub, priv, _ := ed25519.GenerateKey(rand.Reader)
	der, _ := x509.MarshalPKIXPublicKey(pub)
	keyFile := filepath.Join(dir, "pub.pem")
	_ = os.WriteFile(keyFile, pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: der}), 0o644)
	_ = os.WriteFile(bin+".entry.json", raw, 0o644)
	_ = os.WriteFile(bin+".entry.json.sig", []byte(base64.StdEncoding.EncodeToString(ed25519.Sign(priv, raw))), 0o644)
	loaded, err := edgebuild.LoadEntry(bin+".entry.json", keyFile)
	if err != nil {
		t.Fatal(err)
	}
	b.CaddyBinary, b.CaddyEntry = bin, &loaded
	// not provisioned yet: `test -f` fails; list-modules answers like the built Caddy
	m.exec = func(argv []string) (int, string) {
		switch {
		case argv[0] == "/usr/bin/test":
			return 1, ""
		case len(argv) > 1 && argv[1] == "list-modules":
			return 0, edgeModules
		case argv[0] == "/usr/bin/getent":
			return 0, "ok"
		}
		return 0, ""
	}
	if _, err := b.PlatformCellEnsure(ctx, edgeArgs); err != nil {
		t.Fatal(err)
	}
	f := func(p string) []byte { return m.files[edgeName+"\x00"+p] }
	if string(f(edgeCaddyBin)) != "\x7fELF pretend caddy" || m.fileHdr[edgeName+"\x00"+edgeCaddyBin].Get("X-Incus-mode") != "0755" {
		t.Error("the verified binary was not put into the cell")
	}
	unit := string(f(edgeUnit))
	if !strings.Contains(unit, "ExecStart=/usr/local/bin/caddy run --resume --config /etc/caddy/nexus.json") || strings.Contains(unit, "--environ") || !strings.Contains(unit, "EnvironmentFile=-/etc/opennexus/caddy.env") || !strings.Contains(unit, "User=caddy") {
		t.Errorf("unit:\n%s", unit)
	}
	if m.fileHdr[edgeName+"\x00"+edgeEnvFile].Get("X-Incus-mode") != "0600" {
		t.Error("the environment file must be 0600")
	}
	for _, x := range m.execs {
		if strings.Contains(strings.Join(x, " "), "install -y -q --no-install-recommends caddy") {
			t.Error("with the built Caddy the Debian package must not be installed")
		}
	}
	if string(f(edgeDropIn)) != "" {
		t.Error("the Debian drop-in belongs to the Debian Caddy only")
	}
	// a swapped binary is refused before anything is pushed
	m2, b2 := newMock(t)
	startCaddyMock(t, b2, nil)
	b2.CaddyBinary, b2.CaddyEntry = bin, &loaded
	_ = os.WriteFile(bin, []byte("another binary"), 0o755)
	m2.exec = func(argv []string) (int, string) {
		if argv[0] == "/usr/bin/test" {
			return 1, ""
		}
		return 0, ""
	}
	if _, err := b2.PlatformCellEnsure(ctx, edgeArgs); err == nil || err.(*ops.Error).Code != ops.CodeImageUnverified {
		t.Errorf("binary that does not match the signed entry: %v", err)
	}
	if len(m2.files[edgeName+"\x00"+edgeCaddyBin]) != 0 {
		t.Error("nothing may be pushed for an unverified binary")
	}
}
