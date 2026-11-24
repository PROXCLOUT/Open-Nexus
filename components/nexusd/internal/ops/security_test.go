package ops

import (
	"encoding/json"
	"strings"
	"testing"
)

func decodeOp(op, raw string) *Error {
	_, e := Specs[op].Decode([]byte(raw))
	return e
}

func jsonString(s string) string {
	b, _ := json.Marshal(s)
	return string(b)
}

func wafArgs(secLang string) string {
	return `{"sites":[],"crsVersion":"4.8.0","anomalyThreshold":{"inbound":5,"outbound":4},"bodyLimits":{"requestKb":128,"uploadMb":16},` +
		`"customRules":[{"id":9000001,"mode":"block","secLang":` + jsonString(secLang) + `,"scope":{"host":null}}],"validateOnly":true,"dryRun":null}`
}

func TestWafSecLangPolicy(t *testing.T) {
	ok := `SecRule ARGS "@rx foo" "id:9000001,phase:2,deny,status:403"`
	if e := decodeOp("waf.config.set", wafArgs(ok)); e != nil {
		t.Fatal(e)
	}
	forbiddenCases := []string{
		`Include /etc/passwd`, `IncludeOptional x.conf`, `SecRemoteRules key https://x/y`, `SecAuditLogDir /tmp`, `SecDataDir /tmp`, `SecTmpDir /tmp`,
		`SecRuleEngine Off`, `SecRule ARGS "@rx x" "id:9000001,exec:/bin/sh"`, `SecRule ARGS "@inspectFile /bin/x" "id:9000001,deny"`,
		`SecRule ARGS "@pmFromFile /etc/x" "id:9000001,deny"`, `SecRule ARGS "@rsub /etc/passwd" "id:9000001,deny"`,
		`SecRuleRemoveById 942100`, `SecRule ARGS "@rx x" "id:9000001,ctl:ruleEngine=Off"`, `SecFooBar 1`,
	}
	for _, c := range forbiddenCases {
		if e := decodeOp("waf.config.set", wafArgs(c)); e == nil || e.Code != CodeWafDirectiveForbidden || e.Status() != 400 {
			t.Errorf("%q: want waf.directive_forbidden, got %v", c, e)
		}
	}
	for _, c := range []string{
		`SecRule ARGS "@rx x" "id:942100,deny"`, `SecRule ARGS "@rx x" "id:1,deny"`, `SecRule ARGS "@rx x" "id:10000000,deny"`,
		`SecRule ARGS "@rx x" "id:9000005,deny"` + "\n" + `SecRule ARGS "@rx y" "id:9000005,deny"`,
	} {
		if e := decodeOp("waf.config.set", wafArgs(c)); e == nil || e.Code != CodeWafRuleIDConflict {
			t.Errorf("%q: want waf.rule_id_conflict, got %v", c, e)
		}
	}
	// entry id outside the custom range
	if e := decodeOp("waf.config.set", strings.Replace(wafArgs(ok), `"id":9000001,"mode"`, `"id":5,"mode"`, 1)); e == nil || e.Code != CodeWafRuleIDConflict {
		t.Errorf("entry id: %v", e)
	}
}

func TestWafSecLangSyntaxIsCollected(t *testing.T) {
	r, e := ParseSecLang("SecRule ARGS\nSecRule NOPE \"@rx x\" \"id:9000001\"\nSecRule ARGS \"@rx (a+)+\" \"id:9000002,deny\"\nSecRule ARGS \"@rx x\" \"deny\"")
	if e != nil {
		t.Fatal(e)
	}
	codes := map[string]bool{}
	for _, i := range r.Errors {
		codes[i.Code] = true
	}
	if !codes["waf.syntax"] || !codes["waf.variable_unknown"] || !codes["waf.rule_id_missing"] {
		t.Errorf("errors %+v", r.Errors)
	}
	if len(r.Warnings) != 1 || r.Warnings[0].Code != "waf.regex_risky" || *r.Warnings[0].RuleID != 9000002 {
		t.Errorf("warnings %+v", r.Warnings)
	}
}

func TestWafArgsBounds(t *testing.T) {
	base := wafArgs(`SecRule ARGS "@rx x" "id:9000001,deny"`)
	site := func(s string) string { return strings.Replace(base, `"sites":[]`, `"sites":[`+s+`]`, 1) }
	for name, bad := range map[string]string{
		"crs":       strings.Replace(base, `"4.8.0"`, `"latest"`, 1),
		"threshold": strings.Replace(base, `"inbound":5`, `"inbound":0`, 1),
		"mode":      strings.Replace(base, `"mode":"block"`, `"mode":"off"`, 1),
		"site":      site(`{"host":"A_b","mode":"block","paranoia":1,"exclusions":[]}`),
		"paranoia":  site(`{"host":"a.example.com","mode":"block","paranoia":5,"exclusions":[]}`),
		"exclusion": site(`{"host":"a.example.com","mode":"block","paranoia":1,"exclusions":[{"ruleId":1,"ruleTag":"x","target":{},"expiresAt":"2030-01-01T00:00:00Z"}]}`),
		"unknown":   strings.Replace(base, `"sites"`, `"extra":1,"sites"`, 1),
		"oversized": wafArgs(strings.Repeat("#", MaxWafSecLang+1)),
	} {
		if e := decodeOp("waf.config.set", bad); e == nil {
			t.Errorf("%s accepted", name)
		}
	}
}

func TestIpsValidation(t *testing.T) {
	good := `{"engine":"crowdsec","scenarios":[{"id":"sshd","enabled":true}],"banDurationSeconds":3600,"allowlist":["10.0.0.1"],"communityBlocklist":false,"shareSignals":false,"console":null,"protectedServices":["web"]}`
	if e := decodeOp("ips.config.set", good); e != nil {
		t.Fatal(e)
	}
	f2b := strings.Replace(good, `"crowdsec"`, `"fail2ban"`, 1)
	for name, bad := range map[string]string{
		"engine":     strings.Replace(good, `"crowdsec"`, `"snort"`, 1),
		"jail":       strings.Replace(good, `"sshd"`, `"nope"`, 1),
		"f2b-jail":   strings.Replace(f2b, `"sshd"`, `"http-cve"`, 1),
		"f2b-cs":     strings.Replace(f2b, `"communityBlocklist":false`, `"communityBlocklist":true`, 1),
		"ban":        strings.Replace(good, `3600`, `5`, 1),
		"allowlist":  strings.Replace(good, `"10.0.0.1"`, `"10.0.0.0/8"`, 1),
		"host bits":  strings.Replace(good, `"10.0.0.1"`, `"10.0.0.1/24"`, 1),
		"service":    strings.Replace(good, `"web"`, `"telnet"`, 1),
		"dup":        strings.Replace(good, `"10.0.0.1"`, `"10.0.0.1","10.0.0.1"`, 1),
		"enroll key": strings.Replace(good, `"console":null`, `"console":{"enrollmentKey":"short","enabled":true}`, 1),
	} {
		if e := decodeOp("ips.config.set", bad); e == nil {
			t.Errorf("%s accepted", name)
		}
	}
	for _, tgt := range []string{"203.0.113.7", "203.0.113.0/24", "198.51.0.0/16", "2001:db8::1", "2001:db8::/48"} {
		if e := decodeOp("ips.ban", `{"target":"`+tgt+`","durationSeconds":3600,"reason":"Brute force: ssh."}`); e != nil {
			t.Errorf("%s: %v", tgt, e)
		}
	}
	for _, tgt := range []string{"203.0.0.0/15", "2001:db8::/32", "203.0.113.7/24", "::ffff:1.2.3.4", "1.2.3", "x", "0.0.0.0/0", "203.0.113.007"} {
		if e := decodeOp("ips.ban", `{"target":"`+tgt+`","durationSeconds":3600,"reason":"x"}`); e == nil {
			t.Errorf("%s accepted", tgt)
		}
	}
	for _, reason := range []string{"", "a;b", "a$b", "a'b", strings.Repeat("a", 201), `line\nbreak`} {
		if e := decodeOp("ips.ban", `{"target":"203.0.113.7","durationSeconds":3600,"reason":"`+reason+`"}`); e == nil {
			t.Errorf("reason %q accepted", reason)
		}
	}
	if e := decodeOp("ips.decisions.list", `{"active":true,"limit":1001}`); e == nil {
		t.Error("limit 1001")
	}
	if e := decodeOp("ips.decisions.list", `{"active":true,"limit":5,"origin":"x"}`); e == nil {
		t.Error("origin")
	}
}

func TestMalwareValidation(t *testing.T) {
	start := func(paths string) string {
		return `{"scanId":"scan-0001abcd","cell":"` + testCell + `","paths":` + paths + `,"exclude":[],"maxFileSizeMb":25,"maxScanSizeMb":1024,"maxFiles":1000,"timeoutSeconds":600,"engines":["clamav"],"concurrency":2}`
	}
	if e := decodeOp("malware.scan.start", start(`["www","."]`)); e != nil {
		t.Fatal(e)
	}
	for _, p := range []string{`"../x"`, `"a/../b"`, `"/etc"`, `"/"`} {
		if e := decodeOp("malware.scan.start", start(`[`+p+`]`)); e == nil || e.Code != CodeFilesPathDenied {
			t.Errorf("%s: %v", p, e)
		}
	}
	for _, p := range []string{`"a//b"`, `"a/b/"`, `"a;b"`, `""`} {
		if e := decodeOp("malware.scan.start", start(`[`+p+`]`)); e == nil {
			t.Errorf("%s accepted", p)
		}
	}
	if e := decodeOp("malware.scan.start", strings.Replace(start(`["a"]`), `"concurrency":2`, `"concurrency":9`, 1)); e == nil {
		t.Error("concurrency 9")
	}
	if e := decodeOp("malware.scan.start", strings.Replace(start(`["a"]`), `["clamav"]`, `["clamav","clamav"]`, 1)); e == nil {
		t.Error("duplicate engine")
	}
	for _, u := range []string{"http://m.example.com/x", "https://user:pw@m.example.com", "https://localhost/x", "https://127.0.0.1/x", "https://10.1.2.3/x",
		"https://intranet/x", "https://m.internal/x", "https://m.example.com:8443/x", "ftp://m.example.com", "https://[::1]/x", "https://m.example.com/x?a=1"} {
		if e := decodeOp("malware.signatures.update", `{"mirrorUrl":"`+u+`"}`); e == nil || e.Code != CodeMalwareSignatureSourceInvalid || e.Status() != 400 {
			t.Errorf("%s: %v", u, e)
		}
	}
	if e := decodeOp("malware.signatures.update", `{"mirrorUrl":"https://mirror.example.com/clamav"}`); e != nil {
		t.Fatal(e)
	}
	mv := func(sha string) string {
		return `{"cell":"` + testCell + `","path":"www/a.php","sha256":"` + sha + `","scanId":"scan-0001abcd"}`
	}
	if e := decodeOp("malware.quarantine.move", mv(strings.Repeat("a", 64))); e != nil {
		t.Fatal(e)
	}
	if e := decodeOp("malware.quarantine.move", mv(strings.Repeat("A", 64))); e == nil {
		t.Error("upper-case hash")
	}
	if e := decodeOp("malware.quarantine.restore", `{"cell":"`+testCell+`","quarantineId":"../x","keepNonExecutable":true}`); e == nil {
		t.Error("quarantine id")
	}
}

func TestSecurityOpsMetadata(t *testing.T) {
	for _, op := range []string{"ips.decisions.list", "malware.scan.status", "malware.scan.report"} {
		if !ReadOnly(op) {
			t.Errorf("%s must be read-only", op)
		}
	}
	for _, op := range []string{"waf.config.set", "ips.config.set", "ips.ban", "ips.unban", "malware.scan.start", "malware.scan.cancel",
		"malware.signatures.update", "malware.quarantine.move", "malware.quarantine.restore", "malware.quarantine.delete"} {
		if ReadOnly(op) {
			t.Errorf("%s changes state", op)
		}
	}
	s := Specs["malware.quarantine.delete"]
	a, _ := s.Decode([]byte(`{"cell":"` + testCell + `","quarantineId":"q-aaaaaaaa-0001"}`))
	if !s.Destructive(a) || s.Target != nil {
		t.Error("quarantine.delete: rate limit yes, second signature no")
	}
	if typ, id := s.Resource(a); typ != "cell" || id != testCell {
		t.Errorf("resource %s %s", typ, id)
	}
	for code, st := range map[string]int{CodeWafApplyFailed: 409, CodeIpsEngineConflict: 409, CodeIpsTargetProtected: 400, CodeMalwareScannerUnavailable: 409,
		CodeMalwareHashMismatch: 409, CodeMalwareRestoreTargetExists: 409, CodeIpsAllowlistRequired: 400, CodeMalwareNotFound: 404} {
		if got := Errorf(code, "x").Status(); got != st {
			t.Errorf("%s: %d, want %d", code, got, st)
		}
	}
}
