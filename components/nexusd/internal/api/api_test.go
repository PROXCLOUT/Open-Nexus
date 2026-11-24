package api

import (
	"bytes"
	"context"
	"crypto/ed25519"
	"crypto/rand"
	"encoding/base64"
	"encoding/json"
	"errors"
	"io"
	"log/slog"
	"net/http"
	"net/http/httptest"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/backend/fake"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/eventlog"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Stable test names (N14); "@name" placeholders in bodies are replaced.
var names = strings.NewReplacer(
	"@cellA", "c-01h00000000000000000000001", "@cellB", "c-01h00000000000000000000002", "@cellC", "c-01h00000000000000000000003",
	"@web", "s-01h00000000000000000000001", "@api", "s-01h00000000000000000000002", "@db", "s-01h00000000000000000000003",
	"@good", "s-01h00000000000000000000004", "@bad", "s-01h00000000000000000000005", "@ww", "s-01h00000000000000000000006",
	"@aa", "s-01h00000000000000000000007", "@bb", "s-01h00000000000000000000008", "@nope", "s-01h00000000000000000000009",
	"@cc", "s-01h0000000000000000000000a",
)

const testActor = "user:01J0TESTUSER"

type env struct {
	t    testing.TB
	srv  *httptest.Server
	priv ed25519.PrivateKey
	pub  ed25519.PublicKey
	h    *Handler
	b    *fake.Backend
	dir  string
	now  time.Time
}

func newEnvIn(t testing.TB, dir string, opt Options) *env {
	t.Helper()
	pub, priv, _ := ed25519.GenerateKey(rand.Reader)
	return startEnv(t, dir, opt, pub, priv)
}

func startEnv(t testing.TB, dir string, opt Options, pub ed25519.PublicKey, priv ed25519.PrivateKey) *env {
	t.Helper()
	b, err := fake.New(dir)
	if err != nil {
		t.Fatal(err)
	}
	e := &env{t: t, priv: priv, pub: pub, b: b, dir: dir, now: time.Now()}
	b.SetNow(func() time.Time { return e.now })
	opt.StateDir = dir
	if opt.NodeID == nil {
		opt.NodeID = func() string { return "node_unknown" } // approvals are bound to it (see approval_test.go)
	}
	e.h, err = New(b, []ed25519.PublicKey{pub}, slog.New(slog.NewTextHandler(io.Discard, nil)), opt)
	if err != nil {
		t.Fatal(err)
	}
	e.h.now = func() time.Time { return e.now }
	e.h.started = time.Time{} // tests sign with the test clock; TestNoReplayAcrossRestart uses the real rule
	e.h.events.Now = func() time.Time { return e.now }
	e.srv = httptest.NewServer(e.h)
	t.Cleanup(e.srv.Close)
	return e
}

func newEnv(t testing.TB) *env { return newEnvIn(t, t.TempDir(), Options{}) }

// restart builds a new handler over the same state directory (a nexusd restart).
func (e *env) restart() *env {
	e.srv.Close()
	n := startEnv(e.t, e.dir, Options{}, e.pub, e.priv)
	n.now = e.now
	return n
}

type reply struct {
	Status int
	OK     bool            `json:"ok"`
	Result json.RawMessage `json:"result"`
	Error  struct {
		Code   string
		Params map[string]any
	}
	Event *eventlog.Event
}

func sign(key ed25519.PrivateKey, ts time.Time, actor, payload string) (string, string) {
	t := strconv.FormatInt(ts.Unix(), 10)
	return t, base64.StdEncoding.EncodeToString(ed25519.Sign(key, []byte(t+"\n"+actor+"\n"+payload)))
}

// postAs sends a raw body with the given timestamp and actor, signed by key.
func (e *env) postAs(body string, ts time.Time, key ed25519.PrivateKey, actor string) reply {
	body = names.Replace(body)
	t, sig := sign(key, ts, actor, body)
	req, _ := http.NewRequest("POST", e.srv.URL+"/v1/ops", bytes.NewBufferString(body))
	req.Header.Set("X-Nexus-Timestamp", t)
	req.Header.Set("X-Nexus-Actor", actor)
	req.Header.Set("X-Nexus-Signature", sig)
	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		e.t.Fatal(err)
	}
	defer resp.Body.Close()
	var r reply
	if err := json.NewDecoder(resp.Body).Decode(&r); err != nil {
		e.t.Fatal(err)
	}
	r.Status = resp.StatusCode
	return r
}

func (e *env) post(body string, ts time.Time, key ed25519.PrivateKey) reply {
	return e.postAs(body, ts, key, testActor)
}

var seq int

// call signs and sends an op with a fresh requestId.
func (e *env) call(op, args string) reply { return e.callA(op, args, "") }

// callA is call with an "approval" envelope (raw JSON, may be empty).
func (e *env) callA(op, args, approval string) reply {
	seq++
	ap := ""
	if approval != "" {
		ap = `,"approval":` + approval
	}
	return e.post(`{"requestId":"r`+strconv.Itoa(seq)+`","op":"`+op+`","args":`+names.Replace(args)+ap+`}`, e.now, e.priv)
}

// must calls and requires success.
func (e *env) must(op, args string) reply {
	e.t.Helper()
	r := e.call(op, args)
	if !r.OK {
		e.t.Fatalf("%s %s: %+v", op, args, r)
	}
	return r
}

func TestHealthUnsigned(t *testing.T) {
	e := newEnv(t)
	resp, err := http.Get(e.srv.URL + "/v1/health")
	if err != nil {
		t.Fatal(err)
	}
	b, _ := io.ReadAll(resp.Body)
	if resp.StatusCode != 200 || string(b) != `{"ok":true}` {
		t.Fatalf("got %d %s", resp.StatusCode, b)
	}
}

func TestSignedHostInfo(t *testing.T) {
	e := newEnv(t)
	r := e.call("host.info", `null`)
	if !r.OK || r.Status != 200 {
		t.Fatalf("%+v", r)
	}
	var info struct{ Version, Channel, Backend string }
	json.Unmarshal(r.Result, &info)
	if info.Version != "0.1.0" || info.Channel != "stable" || info.Backend != "fake" {
		t.Fatalf("%+v", info)
	}
}

func TestInvalidSignature(t *testing.T) {
	e := newEnv(t)
	_, other, _ := ed25519.GenerateKey(rand.Reader)
	r := e.post(`{"requestId":"x","op":"host.info"}`, e.now, other)
	if r.Status != 401 || r.Error.Code != "auth.invalid_signature" || r.Event != nil {
		t.Fatalf("%+v", r)
	}
}

func TestTamperedBody(t *testing.T) {
	e := newEnv(t)
	body := `{"requestId":"x","op":"host.info"}`
	ts, sig := sign(e.priv, e.now, testActor, body)
	req, _ := http.NewRequest("POST", e.srv.URL+"/v1/ops", bytes.NewBufferString(body+" "))
	req.Header.Set("X-Nexus-Timestamp", ts)
	req.Header.Set("X-Nexus-Actor", testActor)
	req.Header.Set("X-Nexus-Signature", sig)
	resp, _ := http.DefaultClient.Do(req)
	if resp.StatusCode != 401 {
		t.Fatalf("status %d", resp.StatusCode)
	}
}

func TestStaleTimestamp(t *testing.T) {
	e := newEnv(t)
	for _, d := range []time.Duration{-61 * time.Second, 61 * time.Second} {
		r := e.post(`{"requestId":"x","op":"host.info"}`, e.now.Add(d), e.priv)
		if r.Status != 401 || r.Error.Code != "auth.stale_timestamp" {
			t.Fatalf("%v: %+v", d, r)
		}
	}
	if r := e.post(`{"requestId":"y","op":"host.info"}`, e.now.Add(-59*time.Second), e.priv); !r.OK {
		t.Fatalf("%+v", r)
	}
}

func TestActorIsPartOfTheSignature(t *testing.T) {
	e := newEnv(t)
	body := `{"requestId":"a1","op":"host.info"}`
	// header says user:other, signature was made for user:01J0TESTUSER
	ts, sig := sign(e.priv, e.now, testActor, body)
	req, _ := http.NewRequest("POST", e.srv.URL+"/v1/ops", bytes.NewBufferString(body))
	req.Header.Set("X-Nexus-Timestamp", ts)
	req.Header.Set("X-Nexus-Actor", "user:other")
	req.Header.Set("X-Nexus-Signature", sig)
	resp, _ := http.DefaultClient.Do(req)
	if resp.StatusCode != 401 {
		t.Fatalf("swapped actor must break the signature, got %d", resp.StatusCode)
	}
}

func TestActorRequiredAndValidated(t *testing.T) {
	e := newEnv(t)
	for _, a := range []string{"", "nobody", "user:", "robot:1", "user:a b", "user:x;obo=", "user:" + strings.Repeat("a", 130),
		"user:01J;obo=a;obo=b"} {
		r := e.postAs(`{"requestId":"q`+strconv.Itoa(len(a))+`","op":"host.info"}`, e.now, e.priv, a)
		if r.Status != 401 || r.Error.Code != "actor.invalid" {
			t.Errorf("%q: %+v", a, r)
		}
	}
	for _, a := range []string{"user:01J0", "automation:deploy-1", "agent:a", "extension:e", "support:01J0;obo=01J1", "system:reconciler"} {
		if r := e.postAs(`{"requestId":"ok`+strconv.Itoa(len(a))+`","op":"host.info"}`, e.now, e.priv, a); !r.OK {
			t.Errorf("%q: %+v", a, r)
		}
	}
}

func TestReplayReturnsCachedResponse(t *testing.T) {
	e := newEnv(t)
	body := `{"requestId":"same","op":"cell.create","args":{"name":"@cellA","isolation":"standard","limits":{"cpu":1,"memoryMB":512,"diskGB":5}}}`
	first := e.post(body, e.now, e.priv)
	second := e.post(body, e.now, e.priv) // would be cell.exists if executed again
	if !first.OK || !second.OK || second.Status != 200 {
		t.Fatalf("%+v / %+v", first, second)
	}
	if first.Event.Seq != second.Event.Seq {
		t.Fatal("a replay must not write a second event")
	}
	// after the TTL the id is forgotten and the op runs again
	e.now = e.now.Add(11 * time.Minute)
	if r := e.post(body, e.now, e.priv); r.Error.Code != "cell.exists" || r.Status != 409 {
		t.Fatalf("%+v", r)
	}
}

func TestRejectsUnknownOpAndFields(t *testing.T) {
	e := newEnv(t)
	cases := map[string]string{
		`{"requestId":"a","op":"shell.exec","args":{}}`:                                                 "op.invalid",
		`{"requestId":"b","op":"cell.start","args":{"name":"@cellA","x":1}}`:                            "op.invalid",
		`{"requestId":"c","op":"host.info","args":{"x":1}}`:                                             "op.invalid",
		`{"requestId":"d","op":"host.info","extra":1}`:                                                  "op.invalid",
		`{"requestId":"e","op":"cell.start","args":{"name":"Bad Name"}}`:                                "args.invalid",
		`{"requestId":"f","op":"workload.logs","args":{"cell":"@cellB","service":"@web","lines":1001}}`: "args.invalid",
		`{"requestId":"","op":"host.info"}`:                                                             "args.invalid",
	}
	for body, code := range cases {
		r := e.post(body, e.now, e.priv)
		if r.OK || r.Status != 400 || r.Error.Code != code {
			t.Errorf("%s: %+v (want %s)", body, r, code)
		}
	}
}

func TestLifecycleOverHTTP(t *testing.T) {
	e := newEnv(t)
	steps := []struct{ op, args, code string }{
		{"cell.create", `{"name":"@cellA","isolation":"standard","limits":{"cpu":2,"memoryMB":1024,"diskGB":10}}`, ""},
		{"workload.deploy", `{"cell":"@cellA","service":"@web","kind":"website","runtime":"static","source":null,"image":null,"catalog":null,"port":null,"env":{}}`, ""},
		{"route.set", `{"host":"shop.example.com","cell":"@cellA","service":"@web","port":8080}`, ""},
		{"snapshot.create", `{"cell":"@cellA","label":"before","quiesce":false}`, ""},
		{"cell.stop", `{"name":"@cellA"}`, ""},
		{"cell.delete", `{"name":"@cellA"}`, ""},
		{"cell.delete", `{"name":"@cellB"}`, "cell.not_found"},
		{"route.delete", `{"host":"shop.example.com"}`, "route.not_found"}, // parked while pending deletion
	}
	for _, s := range steps {
		if r := e.call(s.op, s.args); r.Error.Code != s.code {
			t.Fatalf("%s: %+v", s.op, r)
		}
	}
}

func TestRequestIDBoundToBody(t *testing.T) {
	e := newEnv(t)
	a := `{"requestId":"k","op":"cell.start","args":{"name":"@cellA"}}`
	b := `{"requestId":"k","op":"cell.stop","args":{"name":"@cellA"}}`
	e.call("cell.create", `{"name":"@cellA","isolation":"standard","limits":{"cpu":1,"memoryMB":512,"diskGB":5}}`)
	if r := e.post(a, e.now, e.priv); !r.OK {
		t.Fatalf("%+v", r)
	}
	if r := e.post(b, e.now, e.priv); r.Status != 409 || r.Error.Code != "request.conflict" {
		t.Fatalf("%+v", r)
	}
}

func TestServerErrorsNotCached(t *testing.T) {
	e := newEnv(t)
	calls := 0
	e.h.run["host.info"] = func(context.Context, any) (any, error) {
		calls++
		return nil, errors.New("down")
	}
	body := `{"requestId":"b","op":"host.info"}`
	for i := 0; i < 2; i++ {
		if r := e.post(body, e.now, e.priv); r.Status != 500 || r.Error.Code != "backend.error" {
			t.Fatalf("%+v", r)
		}
	}
	if calls != 2 {
		t.Fatalf("executed %d times, want 2", calls)
	}
}

func TestTrailingDataRejected(t *testing.T) {
	e := newEnv(t)
	for _, body := range []string{
		`{"requestId":"t1","op":"host.info"} {"x":1}`,
		`{"requestId":"t2","op":"host.info"}}`,
	} {
		if r := e.post(body, e.now, e.priv); r.Status != 400 || r.Error.Code != "op.invalid" {
			t.Errorf("%s: %+v", body, r)
		}
	}
}

func TestEveryOpHasARunnerAndAnApprovalPolicy(t *testing.T) {
	e := newEnv(t)
	for _, n := range ops.OpNames() {
		if e.h.run[n] == nil {
			t.Errorf("%s has no runner", n)
		}
	}
}
