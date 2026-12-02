package ops

import (
	"strings"
	"testing"
)

func TestStoreScriptStartArgsValidation(t *testing.T) {
	good := storeStartSeed("install", "echo hi\n", "null")
	dec := func(op, raw string) *Error {
		_, e := Specs[op].Decode([]byte(raw))
		return e
	}
	if e := dec("store.script.start", good); e != nil {
		t.Fatal(e)
	}
	bad := map[string]string{
		"no run id":    strings.Replace(good, `,"runId":"job-12345678"`, ``, 1),
		"short run id": strings.Replace(good, `job-12345678`, `job-1`, 1),
		"path run id":  strings.Replace(good, `job-12345678`, `../../etc/x1234`, 1),
		"upper run id": strings.Replace(good, `job-12345678`, `JOB-12345678`, 1),
		"hash":         strings.Replace(good, `"script":"echo hi\n"`, `"script":"echo evil\n"`, 1),
		"env":          strings.Replace(good, `"APP_TOKEN":"secret-value"`, `"LD_PRELOAD":"/tmp/x.so"`, 1),
		"argv":         strings.Replace(good, `"runId"`, `"argv":["/bin/id"],"runId"`, 1),
	}
	for name, raw := range bad {
		if dec("store.script.start", raw) == nil {
			t.Errorf("%s: must be refused", name)
		}
	}
	if e := dec("store.script.status", `{"cell":"`+testCell+`","runId":"job-12345678","env":{"APP_TOKEN":"x-secret"},"secretKeys":["APP_TOKEN"]}`); e != nil {
		t.Fatal(e)
	}
	for name, raw := range map[string]string{
		"secret not in env": `{"cell":"` + testCell + `","runId":"job-12345678","env":{},"secretKeys":["APP_TOKEN"]}`,
		"reserved env":      `{"cell":"` + testCell + `","runId":"job-12345678","env":{"PATH":"/tmp"}}`,
		"cell":              `{"cell":"x","runId":"job-12345678"}`,
	} {
		if dec("store.script.status", raw) == nil {
			t.Errorf("status %s: must be refused", name)
		}
	}
	if dec("store.script.cancel", `{"cell":"`+testCell+`","runId":"job-12345678"}`) != nil || dec("store.script.cancel", `{"cell":"`+testCell+`","runId":"x"}`) == nil {
		t.Error("cancel validation")
	}
}

func TestStoreScriptStartSpecs(t *testing.T) {
	for _, op := range []string{"store.script.start", "store.script.status", "store.script.cancel"} {
		if !Specs[op].Async {
			t.Errorf("%s must not hold the global lock", op)
		}
	}
	if !ReadOnly("store.script.status") || ReadOnly("store.script.start") || ReadOnly("store.script.cancel") {
		t.Error("only status is read-only")
	}
	sp := Specs["store.script.start"]
	for phase, want := range map[string]string{"install": "", "uninstall": testCell} {
		a, e := sp.Decode([]byte(storeStartSeed(phase, "true\n", "null")))
		if e != nil {
			t.Fatal(e)
		}
		if got := sp.Protect(a); got != want {
			t.Errorf("%s: protect %q want %q", phase, got, want)
		}
	}
	if (&Error{Code: CodeStoreRunNotFound}).Status() != 404 || (&Error{Code: CodeStoreRunConflict}).Status() != 409 {
		t.Error("status codes")
	}
}
