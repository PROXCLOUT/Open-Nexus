package api

import (
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/eventlog"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

const mkCellA = `{"name":"@cellA","label":"Mein Shop","isolation":"standard","limits":{"cpu":1,"memoryMB":512,"diskGB":5}}`

// getEvents calls GET /v1/events signed over the request URI.
func (e *env) getEvents(query, actor string) (int, map[string]json.RawMessage) {
	uri := "/v1/events" + query
	ts, sig := sign(e.priv, e.now, actor, uri)
	req, _ := http.NewRequest("GET", e.srv.URL+uri, nil)
	req.Header.Set("X-Nexus-Timestamp", ts)
	req.Header.Set("X-Nexus-Actor", actor)
	req.Header.Set("X-Nexus-Signature", sig)
	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		e.t.Fatal(err)
	}
	defer resp.Body.Close()
	b, _ := io.ReadAll(resp.Body)
	m := map[string]json.RawMessage{}
	json.Unmarshal(b, &m)
	return resp.StatusCode, m
}

func TestEveryResultCarriesAChainedEvent(t *testing.T) {
	e := newEnv(t)
	r1 := e.call("cell.create", mkCellA)
	r2 := e.call("cell.create", mkCellA) // fails: exists
	r3 := e.post(`{"requestId":"obo","op":"cell.list"}`, e.now, e.priv)
	if r1.Event == nil || r2.Event == nil || r3.Event == nil {
		t.Fatalf("%+v %+v %+v", r1, r2, r3)
	}
	ev := r1.Event
	if ev.Action != "nexusd.cell.create" || ev.Result != "success" || ev.Layer != "server" || ev.SchemaVersion != 1 ||
		!strings.HasPrefix(ev.EventID, "nev_") || ev.Resource == nil || ev.Resource.Type != "cell" || ev.Resource.ID != "c-01h00000000000000000000001" ||
		ev.Actor.Type != "user" || ev.Actor.ID != "01J0TESTUSER" || ev.NodeID == "" || ev.Category != "resource" {
		t.Fatalf("%+v", ev)
	}
	if r2.Event.Result != "failure" || r2.Event.Metadata["error_code"] != "cell.exists" || r2.Event.Severity != "warning" {
		t.Fatalf("%+v", r2.Event)
	}
	if r2.Event.Seq != r1.Event.Seq+1 || r2.Event.PrevHash != r1.Event.Hash {
		t.Fatalf("chain: %+v -> %+v", r1.Event, r2.Event)
	}
	// "obo" actors are recorded
	body := `{"requestId":"obo2","op":"cell.list"}`
	rr := e.postAs(body, e.now, e.priv, "support:01J0SUP;obo=01J0CUST")
	if rr.Event.Actor.Type != "support" || rr.Event.Actor.OnBehalfOf == nil || *rr.Event.Actor.OnBehalfOf != "01J0CUST" {
		t.Fatalf("%+v", rr.Event.Actor)
	}
	// validation failures are events as well
	bad := e.call("cell.start", `{"name":"Bad"}`)
	if bad.Event == nil || bad.Event.Result != "failure" || bad.Event.Metadata["error_code"] != "args.invalid" {
		t.Fatalf("%+v", bad)
	}
	// the file on disk verifies
	n, _, err := eventlog.Verify(filepath.Join(e.dir, EventLogFile))
	if err != nil || n < 4 {
		t.Fatalf("%d %v", n, err)
	}
}

func TestEventsEndpoint(t *testing.T) {
	e := newEnv(t)
	for i := 0; i < 5; i++ {
		e.call("host.info", `null`)
	}
	st, m := e.getEvents("?after=0&limit=3", "system:ingest")
	if st != 200 {
		t.Fatalf("%d %s", st, m)
	}
	var evs []eventlog.Event
	json.Unmarshal(m["events"], &evs)
	var last uint64
	var head string
	json.Unmarshal(m["lastSeq"], &last)
	json.Unmarshal(m["headHash"], &head)
	if len(evs) != 3 || evs[0].Seq != 1 || evs[2].Seq != 3 || last != 5 || !strings.HasPrefix(head, "sha256:") {
		t.Fatalf("%+v last=%d head=%s", evs, last, head)
	}
	_, m = e.getEvents("?after=3", "system:ingest")
	json.Unmarshal(m["events"], &evs)
	if len(evs) != 2 || evs[0].Seq != 4 {
		t.Fatalf("%+v", evs)
	}
	// at the head: empty, not an error
	_, m = e.getEvents("?after=5", "system:ingest")
	json.Unmarshal(m["events"], &evs)
	if len(evs) != 0 {
		t.Fatalf("%+v", evs)
	}
	// beyond the head
	st, m = e.getEvents("?after=6", "system:ingest")
	var er struct{ Code string }
	json.Unmarshal(m["error"], &er)
	if st != 400 || er.Code != "events.after_invalid" {
		t.Fatalf("%d %s", st, m["error"])
	}
	if st, _ := e.getEvents("?limit=0", "system:ingest"); st != 400 {
		t.Fatalf("limit 0: %d", st)
	}
	// only system:ingest reads the stream
	if st, _ := e.getEvents("", "user:01J0X"); st != 401 {
		t.Fatalf("other actor: %d", st)
	}
	// unsigned and query-tampered requests are refused
	resp, _ := http.Get(e.srv.URL + "/v1/events")
	if resp.StatusCode != 401 {
		t.Fatalf("unsigned: %d", resp.StatusCode)
	}
	uri := "/v1/events?after=0"
	ts, sig := sign(e.priv, e.now, "system:ingest", uri)
	req, _ := http.NewRequest("GET", e.srv.URL+"/v1/events?after=1", nil)
	req.Header.Set("X-Nexus-Timestamp", ts)
	req.Header.Set("X-Nexus-Actor", "system:ingest")
	req.Header.Set("X-Nexus-Signature", sig)
	if resp, _ := http.DefaultClient.Do(req); resp.StatusCode != 401 {
		t.Fatalf("tampered query: %d", resp.StatusCode)
	}
}

func TestEventLogSurvivesRestartAndDetectsTampering(t *testing.T) {
	e := newEnv(t)
	for i := 0; i < 4; i++ {
		e.call("host.info", `null`)
	}
	n := e.restart()
	r := n.call("host.info", `null`)
	if r.Event.Seq != 5 {
		t.Fatalf("seq after restart: %d", r.Event.Seq)
	}
	path := filepath.Join(e.dir, EventLogFile)
	if cnt, _, err := eventlog.Verify(path); err != nil || cnt != 5 {
		t.Fatalf("%d %v", cnt, err)
	}
	orig, _ := os.ReadFile(path)
	lines := strings.Split(strings.TrimRight(string(orig), "\n"), "\n")

	check := func(name, content string) {
		t.Helper()
		os.WriteFile(path, []byte(content), 0o600)
		_, _, err := eventlog.Verify(path)
		var be *eventlog.BrokenError
		if err == nil {
			t.Errorf("%s: tampering not detected", name)
		} else if _, ok := err.(*eventlog.BrokenError); !ok {
			t.Errorf("%s: %v (%v)", name, err, be)
		}
	}
	mod := strings.Replace(lines[1], `"result":"success"`, `"result":"failure"`, 1)
	check("modified event", strings.Join([]string{lines[0], mod, lines[2], lines[3], lines[4]}, "\n")+"\n")
	check("deleted event", strings.Join([]string{lines[0], lines[2], lines[3], lines[4]}, "\n")+"\n")
	check("reordered events", strings.Join([]string{lines[0], lines[2], lines[1], lines[3], lines[4]}, "\n")+"\n")
	check("duplicated event", strings.Join([]string{lines[0], lines[1], lines[1], lines[2], lines[3], lines[4]}, "\n")+"\n")
	// rewritten event with a recomputed hash is still caught by the next prev_hash
	var ev map[string]any
	json.Unmarshal([]byte(lines[1]), &ev)
	ev["result"] = "denied"
	ev["hash"] = "sha256:" + strings.Repeat("0", 64)
	forged, _ := eventlog.Canonical(ev)
	check("forged hash", strings.Join([]string{lines[0], string(forged), lines[2], lines[3], lines[4]}, "\n")+"\n")
	os.WriteFile(path, orig, 0o600)
	if _, _, err := eventlog.Verify(path); err != nil {
		t.Fatalf("restored log must verify: %v", err)
	}
}

func TestDestructiveRateLimit(t *testing.T) {
	e := newEnv(t)
	cells := make([]string, 12)
	for i := range cells {
		cells[i] = fmt.Sprintf("c-01h%023d", i+1)
		e.must("cell.create", `{"name":"`+cells[i]+`","isolation":"standard","limits":{"cpu":1,"memoryMB":512,"diskGB":5}}`)
	}
	for i := 0; i < 10; i++ {
		if r := e.call("cell.delete", `{"name":"`+cells[i]+`"}`); !r.OK {
			t.Fatalf("delete %d: %+v", i, r)
		}
	}
	r := e.call("cell.delete", `{"name":"`+cells[10]+`"}`)
	if r.Status != 429 || r.Error.Code != "destructive.rate_limited" || r.Event.Result != "denied" || r.Event.Severity != "critical" {
		t.Fatalf("%+v %+v", r, r.Event)
	}
	// non-destructive operations are not affected, and the cell was not deleted
	if r := e.call("cell.list", `null`); !r.OK {
		t.Fatalf("%+v", r)
	}
	var l struct {
		Cells []struct{ Name, State string }
	}
	json.Unmarshal(e.must("cell.list", `null`).Result, &l)
	for _, c := range l.Cells {
		if c.Name == cells[10] && c.State != "running" {
			t.Fatalf("rate limited op ran: %+v", c)
		}
	}
	// the limit survives a restart (persisted)
	n := e.restart()
	if r := n.call("cell.delete", `{"name":"`+cells[10]+`"}`); r.Error.Code != "destructive.rate_limited" {
		t.Fatalf("after restart: %+v", r)
	}
	// an idempotent replay of an accepted request does not count
	// and the window slides
	n.now = n.now.Add(61 * time.Minute)
	if r := n.call("cell.delete", `{"name":"`+cells[10]+`"}`); !r.OK {
		t.Fatalf("after the window: %+v", r)
	}
}

// The limit is host config (root), never set by the control plane: default 10, root may raise it up to 200.
func TestRateLimitIsHostConfigCapped(t *testing.T) {
	if e := newEnvIn(t, t.TempDir(), Options{}); e.h.rl.Limit() != 10 {
		t.Fatalf("default %d", e.h.rl.Limit())
	}
	if e := newEnvIn(t, t.TempDir(), Options{DestructiveLimit: 100}); e.h.rl.Limit() != 100 {
		t.Fatalf("limit %d", e.h.rl.Limit())
	}
	e := newEnvIn(t, t.TempDir(), Options{DestructiveLimit: 1000})
	if e.h.rl.Limit() != 200 {
		t.Fatalf("cap %d", e.h.rl.Limit())
	}
	e = newEnvIn(t, t.TempDir(), Options{DestructiveLimit: 2})
	if e.h.rl.Limit() != 2 {
		t.Fatalf("limit %d", e.h.rl.Limit())
	}
}

func TestWorkloadDeleteRateLimitedOnlyWithPurgeData(t *testing.T) {
	e := newEnvIn(t, t.TempDir(), Options{DestructiveLimit: 1})
	e.must("cell.create", mkCellA)
	for _, s := range []string{"@web", "@api", "@aa"} {
		e.must("workload.deploy", `{"cell":"@cellA","service":"`+s+`","kind":"website","runtime":"static"}`)
	}
	if r := e.call("workload.delete", `{"cell":"@cellA","service":"@web","purgeData":false}`); !r.OK {
		t.Fatalf("%+v", r)
	}
	if r := e.call("workload.delete", `{"cell":"@cellA","service":"@api","purgeData":true}`); !r.OK {
		t.Fatalf("%+v", r)
	}
	if r := e.call("workload.delete", `{"cell":"@cellA","service":"@aa","purgeData":true}`); r.Error.Code != "destructive.rate_limited" {
		t.Fatalf("%+v", r)
	}
}

func TestSoftDeleteLifecycleOverHTTP(t *testing.T) {
	a := newApprovalEnv(t, false)
	r := a.must("cell.delete", `{"name":"@cellA"}`)
	var del struct{ State, PurgeAfter string }
	json.Unmarshal(r.Result, &del)
	pa, err := time.Parse(time.RFC3339, del.PurgeAfter)
	if del.State != "pending_deletion" || err != nil || pa.Sub(a.now) < 24*time.Hour {
		t.Fatalf("%+v %v", del, err)
	}
	for _, op := range []string{"cell.start", "cell.stop"} {
		if r := a.call(op, `{"name":"@cellA"}`); r.Status != 409 || r.Error.Code != "cell.pending_deletion" {
			t.Fatalf("%s: %+v", op, r)
		}
	}
	if r := a.call("workload.deploy", `{"cell":"@cellA","service":"@web","kind":"website","runtime":"static"}`); r.Error.Code != "cell.pending_deletion" {
		t.Fatalf("%+v", r)
	}
	// purge inside the grace period: approval is fine, the grace period holds
	purge := func() reply {
		return a.callA("cell.purge", `{"name":"@cellA"}`, a.key.assertion(asrt{op: "cell.purge", target: names.Replace("@cellA"), notAfter: a.now.Add(5 * time.Minute)}))
	}
	if r := purge(); r.Status != 409 || r.Error.Code != "cell.grace_period_active" {
		t.Fatalf("%+v", r)
	}
	// undelete brings the cell back; purge then says "not pending"
	if r := a.must("cell.undelete", `{"name":"@cellA"}`); !strings.Contains(string(r.Result), `"state":"running"`) || !strings.Contains(string(r.Result), `"purgeAfter":null`) {
		t.Fatalf("%s", r.Result)
	}
	if r := a.call("cell.undelete", `{"name":"@cellA"}`); r.Error.Code != "cell.not_pending_deletion" {
		t.Fatalf("%+v", r)
	}
	if r := purge(); r.Error.Code != "cell.not_pending_deletion" {
		t.Fatalf("%+v", r)
	}
	// delete again, wait out the grace period, purge for good
	a.must("cell.delete", `{"name":"@cellA"}`)
	a.now = a.now.Add(8 * 24 * time.Hour)
	if r := purge(); !r.OK {
		t.Fatalf("%+v", r)
	}
	if r := a.call("cell.start", `{"name":"@cellA"}`); r.Error.Code != "cell.not_found" {
		t.Fatalf("%+v", r)
	}
}

func TestEgressPort25RejectedOverHTTP(t *testing.T) {
	e := newEnv(t)
	e.must("cell.create", mkCellA)
	for _, allow := range []string{`["mail.example.com:25"]`, `["a.example.com:443","*.example.com:20-30"]`, `["x.example.com:*"]`} {
		r := e.call("cell.egress.set", `{"name":"@cellA","mode":"default","allow":`+allow+`}`)
		if r.Status != 400 || r.Error.Code != "egress.port25_forbidden" || r.Event.Result != "failure" || r.Event.PolicyID != "egress.port25_blocked" {
			t.Fatalf("%s: %+v %+v", allow, r, r.Event)
		}
	}
	if r := e.call("cell.egress.set", `{"name":"@cellA","mode":"loose","allow":[]}`); r.Error.Code != "egress.invalid" {
		t.Fatalf("%+v", r)
	}
	r := e.must("cell.egress.set", `{"name":"@cellA","mode":"strict","allow":["api.example.com:443","192.0.2.0/24:8080"]}`)
	if !strings.Contains(string(r.Result), `"mode":"strict"`) || !strings.Contains(string(r.Result), "appliedAt") {
		t.Fatalf("%s", r.Result)
	}
	if !strings.Contains(string(e.must("cell.list", `null`).Result), `"allow":["api.example.com:443","192.0.2.0/24:8080"]`) {
		t.Fatal("egress not in the cell")
	}
}

func TestComposeCheckOverHTTP(t *testing.T) {
	e := newEnv(t)
	spec := "services:\n  web:\n    image: x\n    privileged: true\n    volumes:\n      - /var/run/docker.sock:/var/run/docker.sock\n  db:\n    image: mariadb\n    ports: [\"3306:3306\"]\n    cap_add: [SYS_ADMIN]\n    network_mode: host\n"
	b, _ := json.Marshal(map[string]any{"spec": spec, "exceptions": []string{}})
	r := e.call("compose.check", string(b))
	var res struct {
		OK         bool
		Violations []struct{ Rule, Service, Path string }
	}
	json.Unmarshal(r.Result, &res)
	rules := map[string]bool{}
	for _, v := range res.Violations {
		rules[v.Rule] = true
	}
	if !r.OK || res.OK || len(rules) != 5 {
		t.Fatalf("%+v %+v", r, res)
	}
	b, _ = json.Marshal(map[string]any{"spec": spec, "exceptions": []string{"compose.no_privileged", "compose.no_host_mounts", "compose.no_host_network", "compose.no_added_caps", "compose.no_public_db_ports"}})
	if r := e.call("compose.check", string(b)); !strings.Contains(string(r.Result), `"ok":true`) {
		t.Fatalf("%s", r.Result)
	}
	if r := e.call("compose.check", `{"spec":"a: *b","exceptions":[]}`); r.Error.Code != "args.invalid" {
		t.Fatalf("unreadable specs fail closed: %+v", r)
	}
}

func TestDeployEnforcesComposeRulesItself(t *testing.T) {
	e := newEnv(t)
	e.must("cell.create", mkCellA)
	e.b.ComposeSpec = func(a ops.DeployArgs) (string, bool) {
		return "services:\n  w:\n    privileged: true\n    cap_add: [X]\n", true
	}
	deploy := func(exc string) reply {
		return e.call("workload.deploy", `{"cell":"@cellA","service":"@web","kind":"app","runtime":"compose","source":{"git":"https://h.example/x.git","ref":"main"},"port":80,"env":{},"policyExceptions":`+exc+`}`)
	}
	r := deploy(`[]`)
	rules, _ := r.Error.Params["rules"].([]any)
	if r.Status != 400 || r.Error.Code != "policy.violation" || len(rules) != 2 || r.Event.PolicyID != "compose.no_added_caps" {
		t.Fatalf("%+v %+v", r, r.Event)
	}
	if r := deploy(`["compose.no_privileged"]`); r.Error.Code != "policy.violation" {
		t.Fatalf("partial exception: %+v", r)
	}
	if r := deploy(`["compose.no_privileged","compose.no_added_caps"]`); !r.OK || r.Event.Metadata["policy_exceptions"] == nil {
		t.Fatalf("exceptions travel in the event: %+v %+v", r, r.Event)
	}
}

func TestQuarantineReleaseOverHTTP(t *testing.T) {
	e := newEnv(t)
	e.must("cell.create", mkCellA)
	e.must("cell.create", `{"name":"@cellB","isolation":"standard","limits":{"cpu":1,"memoryMB":512,"diskGB":5}}`)
	e.must("workload.deploy", `{"cell":"@cellA","service":"@web","kind":"website","runtime":"static"}`)
	e.must("route.set", `{"host":"shop.example.com","cell":"@cellA","service":"@web","port":80}`)
	r := e.must("cell.quarantine", `{"name":"@cellA","evidence":{"memory":true}}`)
	var q struct {
		SnapshotID    string
		MemoryDumpRef *string
		QuarantinedAt string
	}
	json.Unmarshal(r.Result, &q)
	if q.SnapshotID == "" || q.MemoryDumpRef == nil || q.QuarantinedAt == "" || r.Event.Severity != "warning" || r.Event.Category != "security" {
		t.Fatalf("%s %+v", r.Result, r.Event)
	}
	for _, c := range []struct{ op, args string }{
		{"cell.start", `{"name":"@cellA"}`}, {"cell.stop", `{"name":"@cellA"}`},
		{"workload.restart", `{"cell":"@cellA","service":"@web"}`}, {"workload.deploy", `{"cell":"@cellA","service":"@api","kind":"website","runtime":"static"}`},
		{"snapshot.create", `{"cell":"@cellA","label":"x","quiesce":false}`}, {"cell.delete", `{"name":"@cellA"}`},
	} {
		if r := e.call(c.op, c.args); r.Status != 409 || r.Error.Code != "cell.quarantined" {
			t.Errorf("%s: %+v", c.op, r)
		}
	}
	// the evidence snapshot is protected
	if r := e.call("snapshot.delete", `{"cell":"@cellA","id":"`+q.SnapshotID+`"}`); r.Status != 403 { // approval required first
		t.Fatalf("%+v", r)
	}
	// idempotent
	r2 := e.must("cell.quarantine", `{"name":"@cellA","evidence":{"memory":false}}`)
	var q2 struct{ SnapshotID string }
	json.Unmarshal(r2.Result, &q2)
	if q2.SnapshotID != q.SnapshotID {
		t.Fatal("quarantine must be idempotent")
	}
	// clone a clean state into a new cell, then release into the replacement
	var snap struct{ ID string }
	e.must("cell.release", `{"name":"@cellA"}`) // false alarm: lifts the block
	json.Unmarshal(e.must("snapshot.create", `{"cell":"@cellA","label":"clean","quiesce":false}`).Result, &snap)
	e.must("cell.quarantine", `{"name":"@cellA","evidence":{"memory":false}}`)
	if r := e.call("cell.release", `{"name":"@cellB"}`); r.Error.Code != "cell.not_quarantined" {
		t.Fatalf("%+v", r)
	}
	e.must("cell.clone", `{"name":"@cellC","label":"clean","from":{"cell":"@cellA","snapshotId":"`+snap.ID+`"},"copyData":true}`)
	rel := e.must("cell.release", `{"name":"@cellA","replacement":"@cellC"}`)
	if !strings.Contains(string(rel.Result), `"retired":"c-01h00000000000000000000001"`) {
		t.Fatalf("%s", rel.Result)
	}
	var routes struct{ Routes []struct{ Host, Cell string } }
	json.Unmarshal(e.must("route.list", `null`).Result, &routes)
	if len(routes.Routes) != 1 || routes.Routes[0].Cell != "c-01h00000000000000000000003" {
		t.Fatalf("routes must move to the replacement: %+v", routes)
	}
	if !strings.Contains(string(e.must("cell.list", `null`).Result), `"name":"c-01h00000000000000000000001","label":"Mein Shop","state":"quarantined"`) {
		t.Fatal("old cell must stay quarantined")
	}
}

func TestNodeIsolateBaselineRelease(t *testing.T) {
	e := newEnv(t)
	e.must("cell.create", mkCellA)
	e.must("cell.create", `{"name":"@cellB","isolation":"standard","limits":{"cpu":1,"memoryMB":512,"diskGB":5}}`)
	r := e.must("node.isolate", `{"evidence":{"memory":false}}`)
	if strings.Count(string(r.Result), `"snapshotId"`) != 2 || r.Event.Severity != "warning" {
		t.Fatalf("%s", r.Result)
	}
	if r := e.call("cell.create", `{"name":"@cellC","isolation":"standard","limits":{"cpu":1,"memoryMB":512,"diskGB":5}}`); r.Error.Code != "node.isolated" {
		t.Fatalf("%+v", r)
	}
	if r := e.call("cell.start", `{"name":"@cellA"}`); r.Error.Code != "cell.quarantined" {
		t.Fatalf("%+v", r)
	}
	e.b.BaselineFail["ssh.absent"] = "sshd running"
	bl := e.must("node.baseline", `null`)
	if !strings.Contains(string(bl.Result), `"ok":false`) || !strings.Contains(string(bl.Result), "sshd running") {
		t.Fatalf("%s", bl.Result)
	}
	if r := e.call("node.release", `{}`); r.Status != 409 || r.Error.Code != "node.baseline_failed" {
		t.Fatalf("release needs a passing baseline: %+v", r)
	}
	delete(e.b.BaselineFail, "ssh.absent")
	e.now = e.now.Add(time.Second)
	if bl := e.must("node.baseline", `null`); !strings.Contains(string(bl.Result), `"ok":true`) || strings.Count(string(bl.Result), `"id"`) != 7 {
		t.Fatalf("%s", bl.Result)
	}
	e.must("node.release", `{}`)
	if r := e.call("cell.stop", `{"name":"@cellA"}`); !r.OK {
		t.Fatalf("cells return to service: %+v", r)
	}
}

func TestN14NamesOverHTTP(t *testing.T) {
	e := newEnv(t)
	for _, n := range []string{"p-shop", "shop", "c-shop", "C-01H00000000000000000000001", "c-01h0000000000000000000000", "s-01h00000000000000000000001"} {
		r := e.call("cell.create", `{"name":"`+n+`","isolation":"standard","limits":{"cpu":1,"memoryMB":512,"diskGB":5}}`)
		if r.Status != 400 || r.Error.Code != "args.invalid" {
			t.Errorf("cell %q: %+v", n, r)
		}
	}
	e.must("cell.create", mkCellA)
	if r := e.call("workload.deploy", `{"cell":"@cellA","service":"web","kind":"website","runtime":"static"}`); r.Error.Code != "args.invalid" {
		t.Fatalf("service display names are not identifiers: %+v", r)
	}
	if r := e.call("cell.start", `{"name":"Mein Shop"}`); r.Error.Code != "args.invalid" {
		t.Fatalf("a label never addresses a cell: %+v", r)
	}
	// labels travel along and come back in lists; invalid labels are refused
	e.must("workload.deploy", `{"cell":"@cellA","service":"@web","label":"Frontend","kind":"website","runtime":"static"}`)
	if st := e.must("workload.status", `{"cell":"@cellA","service":"@web"}`); !strings.Contains(string(st.Result), `"label":"Frontend"`) {
		t.Fatalf("%s", st.Result)
	}
	if !strings.Contains(string(e.must("cell.list", `null`).Result), `"label":"Mein Shop"`) {
		t.Fatal("cell label missing")
	}
	if r := e.call("cell.create", `{"name":"@cellB","label":"x;rm -rf","isolation":"standard","limits":{"cpu":1,"memoryMB":512,"diskGB":5}}`); r.Error.Code != "args.invalid" {
		t.Fatalf("%+v", r)
	}
}

func TestSecretsNeverReachTheEventLog(t *testing.T) {
	e := newEnv(t)
	e.must("cell.create", mkCellA)
	e.must("workload.deploy", `{"cell":"@cellA","service":"@web","kind":"website","runtime":"static","env":{"DB_PASSWORD":"SUPER-SECRET-VALUE-1"}}`)
	e.must("workload.restart", `{"cell":"@cellA","service":"@web","env":{"API_TOKEN":"SUPER-SECRET-VALUE-2"}}`)
	r := e.must("database.create", `{"cell":"@cellA","service":"@db","engine":"mariadb","version":"11","database":"shop"}`)
	var db struct{ Password string }
	json.Unmarshal(r.Result, &db)
	e.must("database.rotate_password", `{"cell":"@cellA","service":"@db"}`)
	log, _ := os.ReadFile(filepath.Join(e.dir, EventLogFile))
	for _, secret := range []string{"SUPER-SECRET-VALUE-1", "SUPER-SECRET-VALUE-2", db.Password, "DB_PASSWORD", "API_TOKEN"} {
		if strings.Contains(string(log), secret) {
			t.Errorf("%q found in events.log", secret)
		}
	}
	state, _ := os.ReadFile(filepath.Join(e.dir, "approval-state.json"))
	_ = state
}

func TestBuildRunOverHTTP(t *testing.T) {
	e := newEnv(t)
	e.must("cell.create", mkCellA)
	build := func(ref string) string {
		return `{"buildId":"b-01h00000000000000000000001","cell":"@cellA","source":{"git":"https://h.example/x.git","ref":"` + ref + `"},"limits":{"cpu":2,"memoryMB":2048,"diskGB":10,"timeoutSeconds":600}}`
	}
	r := e.must("build.run", build("main"))
	if !strings.Contains(string(r.Result), `"outcome":"succeeded"`) || !strings.Contains(string(r.Result), `"imageDigest":"sha256:`) || r.Event.Category != "deployment" ||
		r.Event.Metadata["result_outcome"] != "succeeded" {
		t.Fatalf("%s %+v", r.Result, r.Event)
	}
	// N8: an OOM build ends only the build; websites keep answering
	e.must("workload.deploy", `{"cell":"@cellA","service":"@web","kind":"website","runtime":"static"}`)
	if r := e.must("build.run", build("fake-oom")); !strings.Contains(string(r.Result), `"outcome":"oom"`) || !strings.Contains(string(r.Result), `"imageDigest":null`) {
		t.Fatalf("%s", r.Result)
	}
	if r := e.must("build.run", build("fake-timeout")); !strings.Contains(string(r.Result), `"outcome":"timeout"`) || !strings.Contains(string(r.Result), `"durationSeconds":600`) {
		t.Fatalf("%s", r.Result)
	}
	e.now = e.now.Add(3 * time.Second) // past the startup window
	if st := e.must("workload.status", `{"cell":"@cellA","service":"@web"}`); !strings.Contains(string(st.Result), `"state":"running"`) {
		t.Fatalf("website must keep running: %s", st.Result)
	}
	if r := e.call("build.run", strings.Replace(build("main"), `"timeoutSeconds":600`, `"timeoutSeconds":0`, 1)); r.Error.Code != "args.invalid" {
		t.Fatalf("%+v", r)
	}
}
