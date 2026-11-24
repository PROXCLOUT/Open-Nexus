package api

import (
	"bytes"
	"crypto/ed25519"
	"crypto/rand"
	"encoding/base64"
	"encoding/json"
	"io"
	"log/slog"
	"net/http"
	"net/http/httptest"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/backend/fake"
)

// raw sends a signed request with the real clock; node, if set, is the
// X-Nexus-Node binding that goes into the signed material.
func raw(t *testing.T, url string, priv ed25519.PrivateKey, ts time.Time, node, body string) reply {
	t.Helper()
	tss := strconv.FormatInt(ts.Unix(), 10)
	msg := tss + "\n" + testActor + "\n"
	if node != "" {
		msg += "node:" + node + "\n"
	}
	sig := base64.StdEncoding.EncodeToString(ed25519.Sign(priv, []byte(msg+body)))
	req, _ := http.NewRequest("POST", url+"/v1/ops", bytes.NewBufferString(body))
	req.Header.Set("X-Nexus-Timestamp", tss)
	req.Header.Set("X-Nexus-Actor", testActor)
	req.Header.Set("X-Nexus-Signature", sig)
	if node != "" {
		req.Header.Set("X-Nexus-Node", node)
	}
	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		t.Fatal(err)
	}
	defer resp.Body.Close()
	data, _ := io.ReadAll(resp.Body)
	var r reply
	if err := json.Unmarshal(data, &r); err != nil {
		t.Fatalf("%s: %v", data, err)
	}
	r.Status = resp.StatusCode
	return r
}

// realHandler is a handler with the real clock and the real startup rule.
func realHandler(t *testing.T, dir string, pub ed25519.PublicKey, opt Options) *httptest.Server {
	t.Helper()
	b, err := fake.New(dir)
	if err != nil {
		t.Fatal(err)
	}
	opt.StateDir = dir
	opt.NodeID = func() string { return "node_alpha" }
	h, err := New(b, []ed25519.PublicKey{pub}, slog.New(slog.NewTextHandler(io.Discard, nil)), opt)
	if err != nil {
		t.Fatal(err)
	}
	srv := httptest.NewServer(h)
	t.Cleanup(srv.Close)
	return srv
}

// T-16 (B-16): a request that was signed before nexusd started (captured,
// then nexusd restarted: the replay cache is empty) is refused; a fresh one passes.
func TestNoReplayAcrossRestart(t *testing.T) {
	pub, priv, _ := ed25519.GenerateKey(rand.Reader)
	dir := t.TempDir()
	body := `{"requestId":"cap1","op":"host.info","args":null}`

	// before the "restart": captured request, signed 5 s in the past (but inside the skew window)
	captured := time.Now().Add(-5 * time.Second)
	time.Sleep(10 * time.Millisecond)
	srv := realHandler(t, dir, pub, Options{}) // nexusd (re)starts now
	if r := raw(t, srv.URL, priv, captured, "", body); r.Status != 401 || r.Error.Code != "auth.stale_timestamp" {
		t.Fatalf("captured request must be refused after the start: %+v", r)
	}
	// even with the replay cache empty a legitimate fresh request works
	time.Sleep(1100 * time.Millisecond) // the first second after the start is still "before"
	if r := raw(t, srv.URL, priv, time.Now(), "", `{"requestId":"fresh1","op":"host.info","args":null}`); !r.OK {
		t.Fatalf("fresh request: %+v", r)
	}
}

// T-05/B-16: with a node binding a signed request is valid on exactly one node.
func TestRequestIsBoundToTheNode(t *testing.T) {
	pub, priv, _ := ed25519.GenerateKey(rand.Reader)
	time.Sleep(10 * time.Millisecond)
	alpha := realHandler(t, t.TempDir(), pub, Options{})
	time.Sleep(1100 * time.Millisecond)
	now := time.Now()
	body := `{"requestId":"b1","op":"host.info","args":null}`

	if r := raw(t, alpha.URL, priv, now, "node_alpha", body); !r.OK {
		t.Fatalf("bound to this node: %+v", r)
	}
	// the same signed request sent to another node (header is part of the signature)
	if r := raw(t, alpha.URL, priv, now, "node_beta", `{"requestId":"b2","op":"host.info","args":null}`); r.Status != 401 || r.Error.Code != "auth.node_mismatch" {
		t.Fatalf("bound to another node: %+v", r)
	}
	// header stripped from a bound request: the signature no longer matches
	ts := strconv.FormatInt(now.Unix(), 10)
	sig := base64.StdEncoding.EncodeToString(ed25519.Sign(priv, []byte(ts+"\n"+testActor+"\nnode:node_alpha\n"+`{"requestId":"b3","op":"host.info","args":null}`)))
	req, _ := http.NewRequest("POST", alpha.URL+"/v1/ops", strings.NewReader(`{"requestId":"b3","op":"host.info","args":null}`))
	req.Header.Set("X-Nexus-Timestamp", ts)
	req.Header.Set("X-Nexus-Actor", testActor)
	req.Header.Set("X-Nexus-Signature", sig)
	resp, _ := http.DefaultClient.Do(req)
	if resp.StatusCode != 401 {
		t.Fatalf("stripped binding must not verify: %d", resp.StatusCode)
	}
}

// With RequireNodeBinding (the incus backend) an unbound request is refused,
// except node.info, which tells the client the id.
func TestNodeBindingRequired(t *testing.T) {
	pub, priv, _ := ed25519.GenerateKey(rand.Reader)
	time.Sleep(10 * time.Millisecond)
	srv := realHandler(t, t.TempDir(), pub, Options{RequireNodeBinding: true})
	time.Sleep(1100 * time.Millisecond)
	now := time.Now()
	if r := raw(t, srv.URL, priv, now, "", `{"requestId":"n1","op":"host.info","args":null}`); r.Status != 401 || r.Error.Code != "auth.node_mismatch" {
		t.Fatalf("unbound op must be refused: %+v", r)
	}
	r := raw(t, srv.URL, priv, now, "", `{"requestId":"n2","op":"node.info","args":null}`)
	if !r.OK || !strings.Contains(string(r.Result), `"nodeId":"node_`) {
		t.Fatalf("node.info stays unbound: %+v", r)
	}
	if r := raw(t, srv.URL, priv, now, "node_alpha", `{"requestId":"n3","op":"host.info","args":null}`); !r.OK {
		t.Fatalf("bound op: %+v", r)
	}
}
