package relay_test

import (
	"bytes"
	"context"
	"crypto/ed25519"
	"crypto/rand"
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"io"
	"log/slog"
	"net"
	"net/http"
	"net/http/httptest"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/api"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/backend/fake"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/relay"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ws"
)

const (
	cell  = "c-01h00000000000000000000001"
	svc   = "s-01h00000000000000000000001"
	actor = "system:relay-test"
)

type rig struct {
	t     *testing.T
	priv  ed25519.PrivateKey
	nx    *httptest.Server // nexusd with the fake backend
	rs    *httptest.Server // the relay
	now   time.Time
	skew  time.Duration // added to the time the test signs with
	relay *relay.Relay
}

func newRig(t *testing.T, mod func(*relay.Config)) *rig {
	t.Helper()
	pub, priv, _ := ed25519.GenerateKey(rand.Reader)
	dir := t.TempDir()
	b, err := fake.New(dir)
	if err != nil {
		t.Fatal(err)
	}
	h, err := api.New(b, []ed25519.PublicKey{pub}, slog.New(slog.NewTextHandler(io.Discard, nil)), api.Options{StateDir: dir, NodeID: func() string { return "node_test" }})
	if err != nil {
		t.Fatal(err)
	}
	g := &rig{t: t, priv: priv, now: time.Now()}
	g.nx = httptest.NewServer(h)
	cfg := relay.Config{DevPlainLoopback: true, Keys: []ed25519.PublicKey{pub}, Log: slog.New(slog.NewTextHandler(io.Discard, nil)), Now: func() time.Time { return g.now }}
	if mod != nil {
		mod(&cfg)
	}
	g.relay = relay.New(cfg)
	g.rs = httptest.NewServer(g.relay)
	t.Cleanup(func() { g.nx.Close(); g.rs.Close() })
	g.op("cell.create", `{"name":"`+cell+`","isolation":"standard","limits":{"cpu":1,"memoryMB":512,"diskGB":5}}`)
	return g
}

func (g *rig) sign(body []byte) (string, string) {
	ts := strconv.FormatInt(g.now.Add(g.skew).Unix(), 10)
	return ts, base64.StdEncoding.EncodeToString(ed25519.Sign(g.priv, []byte(ts+"\n"+actor+"\n"+string(body))))
}

var seq int

// op calls a signed nexusd operation and returns the result.
func (g *rig) op(name, args string) json.RawMessage {
	g.t.Helper()
	seq++
	body := []byte(`{"requestId":"r` + strconv.Itoa(seq) + `","op":"` + name + `","args":` + args + `}`)
	ts, sig := g.sign(body)
	req, _ := http.NewRequest("POST", g.nx.URL+"/v1/ops", bytes.NewReader(body))
	req.Header.Set("X-Nexus-Timestamp", ts)
	req.Header.Set("X-Nexus-Actor", actor)
	req.Header.Set("X-Nexus-Signature", sig)
	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		g.t.Fatal(err)
	}
	defer resp.Body.Close()
	var out struct {
		OK     bool            `json:"ok"`
		Result json.RawMessage `json:"result"`
	}
	raw, _ := io.ReadAll(resp.Body)
	if json.Unmarshal(raw, &out) != nil || !out.OK {
		g.t.Fatalf("%s: %s", name, raw)
	}
	return out.Result
}

func (g *rig) ticket(name, args string) string {
	g.t.Helper()
	var r struct{ Ticket string }
	if err := json.Unmarshal(g.op(name, args), &r); err != nil || r.Ticket == "" {
		g.t.Fatal("no ticket")
	}
	return r.Ticket
}

// register announces a stream to the relay as the control plane does and returns the browser token.
func (g *rig) register(kind, ticket string, maxBytes int64, fileName string) (token string, status int) {
	g.t.Helper()
	raw := make([]byte, 32)
	_, _ = rand.Read(raw)
	token = base64.RawURLEncoding.EncodeToString(raw)
	sum := sha256.Sum256([]byte(token))
	return token, g.registerRaw(map[string]any{"kind": kind, "tokenHash": hex.EncodeToString(sum[:]), "node": g.nx.URL, "ticket": ticket, "maxBytes": maxBytes, "fileName": fileName}, true)
}

func (g *rig) registerRaw(body map[string]any, signed bool) int {
	b, _ := json.Marshal(body)
	ts, sig := g.sign(b)
	req, _ := http.NewRequest("POST", g.rs.URL+"/v1/streams", bytes.NewReader(b))
	req.Header.Set("X-Nexus-Timestamp", ts)
	req.Header.Set("X-Nexus-Actor", actor)
	if signed {
		req.Header.Set("X-Nexus-Signature", sig)
	}
	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		g.t.Fatal(err)
	}
	resp.Body.Close()
	return resp.StatusCode
}

func TestDownloadThroughTheRelayIsBinaryExactAndOneTime(t *testing.T) {
	g := newRig(t, nil)
	bin := append([]byte{0, 1, 2, 0xff, 0xfe}, bytes.Repeat([]byte{9}, 100000)...)
	up := g.ticket("files.upload.prepare", `{"cell":"`+cell+`","service":"`+svc+`","dir":"/","name":"blob.bin","maxBytes":1000000,"overwrite":false}`)
	if code, _ := putNexusd(g, up, bin); code != 200 {
		t.Fatal("seeding the file failed")
	}
	tk := g.ticket("files.download.prepare", `{"cell":"`+cell+`","service":"`+svc+`","path":"/blob.bin","maxBytes":1000000}`)
	token, st := g.register("download", tk, int64(len(bin)), "Mein Bild äö.bin")
	if st != 200 {
		t.Fatalf("register: %d", st)
	}
	resp, err := http.Get(g.rs.URL + "/stream/download/" + token)
	if err != nil {
		t.Fatal(err)
	}
	got, _ := io.ReadAll(resp.Body)
	resp.Body.Close()
	if resp.StatusCode != 200 || !bytes.Equal(got, bin) {
		t.Fatalf("%d, %d bytes", resp.StatusCode, len(got))
	}
	if cd := resp.Header.Get("Content-Disposition"); !strings.HasPrefix(cd, "attachment; filename*=UTF-8''Mein%20Bild%20%C3%A4%C3%B6.bin") || resp.Header.Get("Content-Type") != "application/octet-stream" || resp.Header.Get("X-Content-Type-Options") != "nosniff" || resp.Header.Get("Cache-Control") != "no-store" {
		t.Errorf("headers: %v", resp.Header)
	}
	// single use
	resp, _ = http.Get(g.rs.URL + "/stream/download/" + token)
	resp.Body.Close()
	if resp.StatusCode != 401 {
		t.Errorf("second use: %d", resp.StatusCode)
	}
}

func putNexusd(g *rig, ticket string, body []byte) (int, string) {
	req, _ := http.NewRequest(http.MethodPut, g.nx.URL+"/v1/files/"+ticket, bytes.NewReader(body))
	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		g.t.Fatal(err)
	}
	defer resp.Body.Close()
	b, _ := io.ReadAll(resp.Body)
	return resp.StatusCode, string(b)
}

func TestUploadThroughTheRelayHonoursTheLimit(t *testing.T) {
	g := newRig(t, nil)
	data := bytes.Repeat([]byte{0xAB, 0x00}, 5000)
	tk := g.ticket("files.upload.prepare", `{"cell":"`+cell+`","service":null,"dir":"/","name":"up.bin","maxBytes":20000,"overwrite":false}`)
	token, _ := g.register("upload", tk, 20000, "")
	resp, err := http.Post(g.rs.URL+"/stream/upload/"+token, "application/octet-stream", bytes.NewReader(data))
	if err != nil {
		t.Fatal(err)
	}
	out, _ := io.ReadAll(resp.Body)
	resp.Body.Close()
	if resp.StatusCode != 200 || !strings.Contains(string(out), `"size":10000`) {
		t.Fatalf("%d %s", resp.StatusCode, out)
	}
	// back out through nexusd: the same bytes
	dl := g.ticket("files.download.prepare", `{"cell":"`+cell+`","service":null,"path":"/up.bin","maxBytes":20000}`)
	r2, _ := http.Get(g.nx.URL + "/v1/files/" + dl)
	got, _ := io.ReadAll(r2.Body)
	r2.Body.Close()
	if !bytes.Equal(got, data) {
		t.Error("upload corrupted the bytes")
	}
	// announced size over the limit: refused by the relay before anything is sent on
	tk = g.ticket("files.upload.prepare", `{"cell":"`+cell+`","service":null,"dir":"/","name":"big.bin","maxBytes":100,"overwrite":false}`)
	token, _ = g.register("upload", tk, 100, "")
	resp, _ = http.Post(g.rs.URL+"/stream/upload/"+token, "application/octet-stream", bytes.NewReader(data))
	resp.Body.Close()
	if resp.StatusCode != 413 {
		t.Errorf("over the limit: %d", resp.StatusCode)
	}
	// chunked body of unknown size over the limit: cut by the relay / refused by nexusd, nothing stored
	tk = g.ticket("files.upload.prepare", `{"cell":"`+cell+`","service":null,"dir":"/","name":"chunked.bin","maxBytes":100,"overwrite":false}`)
	token, _ = g.register("upload", tk, 100, "")
	req, _ := http.NewRequest("POST", g.rs.URL+"/stream/upload/"+token, io.NopCloser(bytes.NewReader(data))) // unknown length
	resp, err = http.DefaultClient.Do(req)
	if err == nil {
		resp.Body.Close()
		if resp.StatusCode < 400 {
			t.Errorf("chunked oversize: %d", resp.StatusCode)
		}
	}
	// a foreign origin cannot upload
	tk = g.ticket("files.upload.prepare", `{"cell":"`+cell+`","service":null,"dir":"/","name":"x.bin","maxBytes":100,"overwrite":false}`)
	token, _ = g.register("upload", tk, 100, "")
	req, _ = http.NewRequest("POST", g.rs.URL+"/stream/upload/"+token, strings.NewReader("x"))
	req.Header.Set("Origin", "https://evil.example")
	resp, _ = http.DefaultClient.Do(req)
	resp.Body.Close()
	if resp.StatusCode != 403 {
		t.Errorf("foreign origin: %d", resp.StatusCode)
	}
}

func wsDial(t *testing.T, g *rig, path string, hdr http.Header) (*ws.Conn, error) {
	t.Helper()
	nc, err := net.Dial("tcp", strings.TrimPrefix(g.rs.URL, "http://"))
	if err != nil {
		t.Fatal(err)
	}
	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()
	c, err := ws.Dial(ctx, nc, strings.TrimPrefix(g.rs.URL, "http://"), path, hdr, 1<<20)
	if err != nil {
		nc.Close()
	}
	return c, err
}

func readUntil(t *testing.T, c *ws.Conn, want string) {
	t.Helper()
	_ = c.SetReadDeadline(time.Now().Add(5 * time.Second))
	var all strings.Builder
	for !strings.Contains(all.String(), want) {
		_, data, err := c.ReadMessage()
		if err != nil {
			t.Fatalf("waiting for %q: %v (got %q)", want, err, all.String())
		}
		all.Write(data)
	}
}

func TestTerminalThroughTheRelay(t *testing.T) {
	g := newRig(t, nil)
	tk := g.ticket("terminal.open", `{"cell":"`+cell+`","service":null,"cols":100,"rows":30,"maxMinutes":5,"idleMinutes":2,"record":false}`)
	token, st := g.register("terminal", tk, 0, "")
	if st != 200 {
		t.Fatalf("register: %d", st)
	}
	c, err := wsDial(t, g, "/ws/terminal/"+token, nil)
	if err != nil {
		t.Fatal(err)
	}
	defer c.Close(ws.CloseNormal, "")
	readUntil(t, c, "$ ")
	_ = c.WriteMessage(ws.OpBinary, []byte("echo ueber das relay\r"))
	readUntil(t, c, "ueber das relay\r\n")
	_ = c.WriteMessage(ws.OpText, []byte(`{"type":"ping"}`))
	readUntil(t, c, `"type":"pong"`)
	_ = c.WriteMessage(ws.OpBinary, []byte("exit\r"))
	readUntil(t, c, `"reason":"closed_by_user"`)
	// the token is spent
	if _, err := wsDial(t, g, "/ws/terminal/"+token, nil); err == nil {
		t.Error("a used token must not open a terminal")
	}
}

func TestTerminalOriginIsChecked(t *testing.T) {
	g := newRig(t, func(c *relay.Config) { c.AllowedOrigins = []string{"https://panel.example.com"} })
	open := func() string {
		tk := g.ticket("terminal.open", `{"cell":"`+cell+`","service":null,"cols":100,"rows":30,"maxMinutes":5,"idleMinutes":2,"record":false}`)
		token, _ := g.register("terminal", tk, 0, "")
		return token
	}
	if _, err := wsDial(t, g, "/ws/terminal/"+open(), http.Header{"Origin": {"https://evil.example"}}); err == nil {
		t.Error("a foreign origin must be refused")
	}
	c, err := wsDial(t, g, "/ws/terminal/"+open(), http.Header{"Origin": {"https://panel.example.com"}})
	if err != nil {
		t.Fatal(err)
	}
	c.Close(ws.CloseNormal, "")
}

func TestRegistrationIsSignedAndStrict(t *testing.T) {
	g := newRig(t, nil)
	sum := sha256.Sum256([]byte("x"))
	ok := map[string]any{"kind": "terminal", "tokenHash": hex.EncodeToString(sum[:]), "node": g.nx.URL, "ticket": strings.Repeat("a", 43), "maxBytes": 0, "fileName": ""}
	with := func(k string, v any) map[string]any {
		m := map[string]any{}
		for a, b := range ok {
			m[a] = b
		}
		m[k] = v
		return m
	}
	if st := g.registerRaw(ok, false); st != 401 {
		t.Errorf("unsigned: %d", st)
	}
	g.skew = -5 * time.Minute // signed with a clock that is five minutes off
	if st := g.registerRaw(ok, true); st != 401 {
		t.Errorf("stale timestamp: %d", st)
	}
	g.skew = 0
	for name, body := range map[string]map[string]any{
		"public node":      with("node", "http://203.0.113.9:7701"),
		"name as node":     with("node", "http://nexusd.example:7701"),
		"https node":       with("node", "https://127.0.0.1:7701"),
		"node with path":   with("node", "http://127.0.0.1:7701/x"),
		"short hash":       with("tokenHash", "abc"),
		"bad ticket":       with("ticket", "a b"),
		"unknown kind":     with("kind", "shell"),
		"upload no limit":  with("kind", "upload"),
		"download no name": with("kind", "download"),
	} {
		if st := g.registerRaw(body, true); st != 400 {
			t.Errorf("%s: %d", name, st)
		}
	}
	if st := g.registerRaw(map[string]any{"kind": "terminal", "extra": 1}, true); st != 400 {
		t.Errorf("unknown field: %d", st)
	}
	if st := g.registerRaw(ok, true); st != 200 {
		t.Fatalf("valid: %d", st)
	}
	if st := g.registerRaw(ok, true); st != 409 {
		t.Errorf("the same token twice: %d", st)
	}
}

func TestExpiredAndForeignTokensAreRefused(t *testing.T) {
	g := newRig(t, nil)
	tk := g.ticket("files.download.prepare", `{"cell":"`+cell+`","service":null,"path":"/README.txt","maxBytes":1000}`)
	token, _ := g.register("download", tk, 0, "r.txt")
	g.now = g.now.Add(relay.MaxTTL + time.Second)
	resp, _ := http.Get(g.rs.URL + "/stream/download/" + token)
	resp.Body.Close()
	if resp.StatusCode != 401 {
		t.Errorf("expired: %d", resp.StatusCode)
	}
	g.now = time.Now()
	// a download token cannot open a terminal (and is burnt by the attempt)
	tk = g.ticket("files.download.prepare", `{"cell":"`+cell+`","service":null,"path":"/README.txt","maxBytes":1000}`)
	token, _ = g.register("download", tk, 0, "r.txt")
	if _, err := wsDial(t, g, "/ws/terminal/"+token, nil); err == nil {
		t.Error("wrong kind")
	}
	resp, _ = http.Get(g.rs.URL + "/stream/download/" + token)
	resp.Body.Close()
	if resp.StatusCode != 401 {
		t.Errorf("burnt token: %d", resp.StatusCode)
	}
	// guesses
	for _, tkn := range []string{"short", strings.Repeat("a", 43), strings.Repeat("%25", 40)} {
		resp, _ = http.Get(g.rs.URL + "/stream/download/" + tkn)
		resp.Body.Close()
		if resp.StatusCode != 401 {
			t.Errorf("%q: %d", tkn, resp.StatusCode)
		}
	}
}

// nexusd on the same host listens on a unix socket; the registration names it as unix:/path.
func TestUnixSocketNode(t *testing.T) {
	g := newRig(t, nil)
	sock := t.TempDir() + "/nexusd.sock"
	ln, err := net.Listen("unix", sock)
	if err != nil {
		t.Fatal(err)
	}
	srv := &http.Server{Handler: g.nx.Config.Handler}
	go srv.Serve(ln)
	t.Cleanup(func() { srv.Close() })
	tk := g.ticket("files.download.prepare", `{"cell":"`+cell+`","service":null,"path":"/README.txt","maxBytes":1000}`)
	raw := make([]byte, 32)
	_, _ = rand.Read(raw)
	token := base64.RawURLEncoding.EncodeToString(raw)
	sum := sha256.Sum256([]byte(token))
	if st := g.registerRaw(map[string]any{"kind": "download", "tokenHash": hex.EncodeToString(sum[:]), "node": "unix:" + sock, "ticket": tk, "maxBytes": 0, "fileName": "r.txt"}, true); st != 200 {
		t.Fatalf("register: %d", st)
	}
	resp, err := http.Get(g.rs.URL + "/stream/download/" + token)
	if err != nil {
		t.Fatal(err)
	}
	body, _ := io.ReadAll(resp.Body)
	resp.Body.Close()
	if resp.StatusCode != 200 || !strings.Contains(string(body), "Umgebungs-Wurzel") {
		t.Fatalf("%d %q", resp.StatusCode, body)
	}
	other := sha256.Sum256([]byte("other"))
	if st := g.registerRaw(map[string]any{"kind": "terminal", "tokenHash": hex.EncodeToString(other[:]), "node": "unix:/run/../etc/x", "ticket": tk, "maxBytes": 0, "fileName": ""}, true); st != 400 {
		t.Errorf("a socket path with .. is refused: %d", st)
	}
}

// A node that ends the stream without telling why is "node_offline" for the browser; the sub-protocol of the UI is answered.
func TestNodeVanishingIsNodeOfflineAndTheSubprotocolIsAnswered(t *testing.T) {
	g := newRig(t, nil)
	stub := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		c, err := ws.Upgrade(w, r, 1<<20, nil)
		if err != nil {
			return
		}
		_ = c.WriteMessage(ws.OpBinary, []byte("hello"))
		c.Close(ws.CloseGoingAway, "")
	}))
	defer stub.Close()
	raw := make([]byte, 32)
	_, _ = rand.Read(raw)
	token := base64.RawURLEncoding.EncodeToString(raw)
	sum := sha256.Sum256([]byte(token))
	if st := g.registerRaw(map[string]any{"kind": "terminal", "tokenHash": hex.EncodeToString(sum[:]), "node": stub.URL, "ticket": strings.Repeat("a", 43), "maxBytes": 0, "fileName": ""}, true); st != 200 {
		t.Fatalf("register: %d", st)
	}
	// raw handshake, the way a browser asks with `new WebSocket(url, 'nexus.terminal.v1')`
	nc, err := net.Dial("tcp", strings.TrimPrefix(g.rs.URL, "http://"))
	if err != nil {
		t.Fatal(err)
	}
	defer nc.Close()
	_, _ = nc.Write([]byte("GET /ws/terminal/" + token + " HTTP/1.1\r\nHost: x\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\nSec-WebSocket-Version: 13\r\nSec-WebSocket-Protocol: nexus.terminal.v1\r\n\r\n"))
	_ = nc.SetReadDeadline(time.Now().Add(5 * time.Second))
	got, _ := io.ReadAll(nc)
	text := string(got)
	if !strings.HasPrefix(text, "HTTP/1.1 101") || !strings.Contains(text, "Sec-WebSocket-Protocol: nexus.terminal.v1") {
		t.Fatalf("handshake: %q", text)
	}
	if !strings.Contains(text, `"reason":"node_offline"`) {
		t.Errorf("the browser must be told: %q", text)
	}
}

func TestNodeDownIsABadGateway(t *testing.T) {
	g := newRig(t, nil)
	tk := g.ticket("files.download.prepare", `{"cell":"`+cell+`","service":null,"path":"/README.txt","maxBytes":1000}`)
	token, _ := g.register("download", tk, 0, "r.txt")
	g.nx.Close()
	resp, _ := http.Get(g.rs.URL + "/stream/download/" + token)
	resp.Body.Close()
	if resp.StatusCode != 502 {
		t.Errorf("node down: %d", resp.StatusCode)
	}
}
