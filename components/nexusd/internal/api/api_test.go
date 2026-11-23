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
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/backend/fake"
)

type env struct {
	t    *testing.T
	srv  *httptest.Server
	priv ed25519.PrivateKey
	h    *Handler
	now  time.Time
}

func newEnv(t *testing.T) *env {
	t.Helper()
	pub, priv, _ := ed25519.GenerateKey(rand.Reader)
	b, err := fake.New(t.TempDir())
	if err != nil {
		t.Fatal(err)
	}
	e := &env{t: t, priv: priv, now: time.Now()}
	e.h = New(b, []ed25519.PublicKey{pub}, slog.New(slog.NewTextHandler(io.Discard, nil)))
	e.h.now = func() time.Time { return e.now }
	e.srv = httptest.NewServer(e.h)
	t.Cleanup(e.srv.Close)
	return e
}

type reply struct {
	Status int
	OK     bool            `json:"ok"`
	Result json.RawMessage `json:"result"`
	Error  struct{ Code string }
}

// post sends a raw body with the given timestamp, signed by key.
func (e *env) post(body string, ts time.Time, key ed25519.PrivateKey) reply {
	t := strconv.FormatInt(ts.Unix(), 10)
	req, _ := http.NewRequest("POST", e.srv.URL+"/v1/ops", bytes.NewBufferString(body))
	req.Header.Set("X-Nexus-Timestamp", t)
	req.Header.Set("X-Nexus-Signature", base64.StdEncoding.EncodeToString(ed25519.Sign(key, []byte(t+"\n"+body))))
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

var seq int

// call signs and sends an op with a fresh requestId.
func (e *env) call(op, args string) reply {
	seq++
	return e.post(`{"requestId":"r`+strconv.Itoa(seq)+`","op":"`+op+`","args":`+args+`}`, e.now, e.priv)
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
	if r.Status != 401 || r.Error.Code != "auth.invalid_signature" {
		t.Fatalf("%+v", r)
	}
}

func TestTamperedBody(t *testing.T) {
	e := newEnv(t)
	body := `{"requestId":"x","op":"host.info"}`
	ts := strconv.FormatInt(e.now.Unix(), 10)
	req, _ := http.NewRequest("POST", e.srv.URL+"/v1/ops", bytes.NewBufferString(body+" "))
	req.Header.Set("X-Nexus-Timestamp", ts)
	req.Header.Set("X-Nexus-Signature", base64.StdEncoding.EncodeToString(ed25519.Sign(e.priv, []byte(ts+"\n"+body))))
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

func TestReplayReturnsCachedResponse(t *testing.T) {
	e := newEnv(t)
	body := `{"requestId":"same","op":"cell.create","args":{"name":"p-shop","isolation":"standard","limits":{"cpu":1,"memoryMB":512,"diskGB":5}}}`
	first := e.post(body, e.now, e.priv)
	second := e.post(body, e.now, e.priv) // would be cell.exists if executed again
	if !first.OK || !second.OK || second.Status != 200 {
		t.Fatalf("%+v / %+v", first, second)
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
		`{"requestId":"a","op":"shell.exec","args":{}}`:                                             "op.invalid",
		`{"requestId":"b","op":"cell.start","args":{"name":"ab","x":1}}`:                            "op.invalid",
		`{"requestId":"c","op":"host.info","args":{"x":1}}`:                                         "op.invalid",
		`{"requestId":"d","op":"host.info","extra":1}`:                                              "op.invalid",
		`{"requestId":"e","op":"cell.start","args":{"name":"Bad Name"}}`:                            "args.invalid",
		`{"requestId":"f","op":"workload.logs","args":{"cell":"abc","service":"web","lines":1001}}`: "args.invalid",
		`{"requestId":"","op":"host.info"}`:                                                         "args.invalid",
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
		{"cell.create", `{"name":"p-shop","isolation":"standard","limits":{"cpu":2,"memoryMB":1024,"diskGB":10}}`, ""},
		{"workload.deploy", `{"cell":"p-shop","service":"web","kind":"website","runtime":"static","source":null,"image":null,"catalog":null,"port":null,"env":{}}`, ""},
		{"route.set", `{"host":"shop.example.com","cell":"p-shop","service":"web","port":8080}`, ""},
		{"snapshot.create", `{"cell":"p-shop","label":"before"}`, ""},
		{"cell.stop", `{"name":"p-shop"}`, ""},
		{"cell.delete", `{"name":"p-shop"}`, ""},
		{"cell.delete", `{"name":"p-shop"}`, "cell.not_found"},
		{"route.delete", `{"host":"shop.example.com"}`, "route.not_found"},
	}
	for _, s := range steps {
		if r := e.call(s.op, s.args); r.Error.Code != s.code {
			t.Fatalf("%s: %+v", s.op, r)
		}
	}
}

func TestRequestIDBoundToBody(t *testing.T) {
	e := newEnv(t)
	a := `{"requestId":"k","op":"cell.start","args":{"name":"ab"}}`
	b := `{"requestId":"k","op":"cell.stop","args":{"name":"ab"}}`
	e.call("cell.create", `{"name":"ab","isolation":"standard","limits":{"cpu":1,"memoryMB":512,"diskGB":5}}`)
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
	e.h.ops["boom"] = func(context.Context, json.RawMessage) (any, error) {
		calls++
		return nil, errors.New("down")
	}
	body := `{"requestId":"b","op":"boom"}`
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
