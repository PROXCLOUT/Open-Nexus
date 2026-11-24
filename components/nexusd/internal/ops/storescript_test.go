package ops

import (
	"crypto/sha256"
	"encoding/hex"
	"strings"
	"testing"
)

func TestStoreScriptArgsValidation(t *testing.T) {
	good := storeSeed("install", "echo hi\n", "null")
	dec := func(raw string) *Error {
		_, e := Specs["store.script.run"].Decode([]byte(raw))
		return e
	}
	if e := dec(good); e != nil {
		t.Fatal(e)
	}
	bad := map[string]string{
		"phase":       strings.Replace(good, `"phase":"install"`, `"phase":"deploy"`, 1),
		"hash":        strings.Replace(good, `"script":"echo hi\n"`, `"script":"echo evil\n"`, 1),
		"item":        strings.Replace(good, `local.demo`, `../etc`, 1),
		"version":     strings.Replace(good, `"1.0.0"`, `"1..0"`, 1),
		"timeout":     strings.Replace(good, `"timeoutSeconds":120`, `"timeoutSeconds":1801`, 1),
		"envreserved": strings.Replace(good, `"APP_TOKEN":"secret-value"`, `"PATH":"/tmp"`, 1),
		"envld":       strings.Replace(good, `"APP_TOKEN":"secret-value"`, `"LD_PRELOAD":"/tmp/x.so"`, 1),
		"secretkey":   strings.Replace(good, `"secretKeys":["APP_TOKEN"]`, `"secretKeys":["OTHER"]`, 1),
		"argv":        strings.Replace(good, `"timeoutSeconds":120`, `"timeoutSeconds":120,"argv":["/bin/id"]`, 1),
	}
	for name, raw := range bad {
		if dec(raw) == nil {
			t.Errorf("%s: must be refused", name)
		}
	}
	big := strings.Repeat("a", MaxStoreScript+1)
	sum := sha256.Sum256([]byte(big))
	raw := strings.Replace(good, `"script":"echo hi\n"`, `"script":"`+big+`"`, 1)
	i := strings.Index(raw, `"scriptSha256":"`) + len(`"scriptSha256":"`)
	raw = raw[:i] + hex.EncodeToString(sum[:]) + raw[i+64:]
	if dec(raw) == nil {
		t.Error("a 64 KiB + 1 script must be refused")
	}
}

func TestStoreScriptProtectsOnlyUninstall(t *testing.T) {
	sp := Specs["store.script.run"]
	for phase, want := range map[string]string{"install": "", "update": "", "healthcheck": "", "uninstall": testCell} {
		a, e := sp.Decode([]byte(storeSeed(phase, "true\n", "null")))
		if e != nil {
			t.Fatal(e)
		}
		if got := sp.Protect(a); got != want {
			t.Errorf("%s: protect %q want %q", phase, got, want)
		}
	}
	if !sp.Async || ReadOnly("store.script.run") {
		t.Error("async and not read-only")
	}
}

func TestRedact(t *testing.T) {
	out, tr := Redact("a hunter2 b hunter2", []string{"hunter2"})
	if out != "a *** b ***" || tr {
		t.Fatal(out)
	}
	out, tr = Redact(strings.Repeat("x", MaxStoreOutput+10), nil)
	if len(out) != MaxStoreOutput || !tr {
		t.Fatal(len(out), tr)
	}
}
