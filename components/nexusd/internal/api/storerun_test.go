package api

import (
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"strings"
	"testing"
	"time"
)

// A long script is a detached run: start returns at once, every other operation keeps working while it runs
// (nothing holds the global lock), a retried start attaches, and the result is read with status.
func TestStoreScriptStartStatusOverHTTP(t *testing.T) {
	e := newEnv(t)
	e.call("cell.create", mkCell)
	script := "# fake-duration-ms: 400\ncomposer install\n"
	sum := sha256.Sum256([]byte(script))
	sj, _ := json.Marshal(script)
	env := `"env":{"APP_TOKEN":"supersecret"},"secretKeys":["APP_TOKEN"]`
	start := `{"cell":"@cellA","service":null,"itemId":"local.demo","version":"1.0.0","phase":"install","script":` + string(sj) +
		`,"scriptSha256":"` + hex.EncodeToString(sum[:]) + `",` + env + `,"timeoutSeconds":1800,"runId":"job-run-0001"}`
	status := `{"cell":"@cellA","runId":"job-run-0001",` + env + `}`

	r := e.call("store.script.start", start)
	var started struct {
		State    string `json:"state"`
		Attached bool   `json:"attached"`
	}
	if !r.OK || json.Unmarshal(r.Result, &started) != nil || started.State != "running" || started.Attached {
		t.Fatalf("start: %+v %s", r, r.Result)
	}
	if strings.Contains(strings.Join(metaStrings(r), " "), "supersecret") {
		t.Fatalf("event metadata must never hold env values: %+v", r.Event)
	}
	// the script is running: other operations are not blocked by it
	if l := e.call("cell.list", `{}`); !l.OK {
		t.Fatalf("cell.list while a script runs: %+v", l)
	}
	if r = e.call("store.script.start", start); !r.OK || json.Unmarshal(r.Result, &started) != nil || !started.Attached {
		t.Fatalf("a retried start must attach: %+v %s", r, r.Result)
	}
	var st struct {
		State  string `json:"state"`
		Stdout string `json:"stdout"`
	}
	if r = e.call("store.script.status", status); !r.OK || json.Unmarshal(r.Result, &st) != nil || st.State != "running" || strings.Contains(st.Stdout, "supersecret") {
		t.Fatalf("status running: %+v %s", r, r.Result)
	}
	e.now = e.now.Add(450 * time.Millisecond) // the simulated script is over
	if r = e.call("store.script.status", status); !r.OK || json.Unmarshal(r.Result, &st) != nil || st.State != "finished" || !strings.Contains(st.Stdout, "APP_TOKEN=***") {
		t.Fatalf("status finished: %+v %s", r, r.Result)
	}
	if r = e.call("store.script.status", strings.Replace(status, "job-run-0001", "job-run-0002", 1)); r.OK || r.Error.Code != "store.run_not_found" || r.Status != 404 {
		t.Fatalf("unknown run: %+v", r)
	}
	if r = e.call("store.script.cancel", `{"cell":"@cellA","runId":"job-run-0001"}`); !r.OK {
		t.Fatalf("cancel of a finished run: %+v", r)
	}
}

func metaStrings(r reply) []string {
	var out []string
	if r.Event != nil {
		for k, v := range r.Event.Metadata {
			out = append(out, k, strings.TrimSpace(strings.ReplaceAll(strings.Trim(jsonString(v), `"`), "\n", " ")))
		}
	}
	return out
}

func jsonString(v any) string { b, _ := json.Marshal(v); return string(b) }
