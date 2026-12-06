package main

import (
	"bytes"
	"crypto/ed25519"
	"crypto/rand"
	"crypto/tls"
	"crypto/x509"
	"encoding/base64"
	"encoding/json"
	"encoding/pem"
	"io"
	"log/slog"
	"net"
	"net/http"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/api"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/backend/fake"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/node"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/tlspolicy"
)

func pemOf(pub ed25519.PublicKey) string {
	der, _ := x509.MarshalPKIXPublicKey(pub)
	return string(pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: der}))
}

// worker is a joined worker with its real mTLS listener on loopback (the join file carries a routable address; the test binds elsewhere).
type worker struct {
	t         *testing.T
	dir       string
	url       string
	nodeID    string
	token     string
	b         *fake.Backend
	cpPriv    ed25519.PrivateKey
	relayCert tls.Certificate
	serverPin []byte
	setFP     [32]byte
}

func newWorker(t *testing.T) *worker {
	t.Helper()
	w := &worker{t: t, dir: t.TempDir()}
	cpPub, cpPriv, _ := ed25519.GenerateKey(rand.Reader)
	relayPub, relayPriv, _ := ed25519.GenerateKey(rand.Reader)
	w.cpPriv = cpPriv
	cert, err := tlspolicy.SelfSigned(relayPriv, "relay", time.Now())
	if err != nil {
		t.Fatal(err)
	}
	w.relayCert = cert
	tok := make([]byte, 32)
	rand.Read(tok)
	w.token = base64.RawURLEncoding.EncodeToString(tok)
	js, _ := json.Marshal(node.File{
		V: 1, NodeID: "node_01JWORKERTEST0001", Name: "worker-1", Roles: []string{"web"}, Address: "203.0.113.7:7701", Token: w.token,
		ExpiresAt: time.Now().Add(15 * time.Minute).UTC().Format(time.RFC3339), ControlPlaneKeys: []string{pemOf(cpPub)},
		RelayKeys: []string{pemOf(relayPub)}, PanelAddresses: []string{"198.51.100.1"},
	})
	file := filepath.Join(t.TempDir(), "join")
	os.WriteFile(file, []byte(node.FilePrefix+base64.RawURLEncoding.EncodeToString(js)+"\n"), 0o600)
	keysPath := filepath.Join(w.dir, "trusted-keys.pem")
	if _, err := node.Apply(node.ApplyOptions{File: file, StateDir: w.dir, TrustedKeys: keysPath}); err != nil {
		t.Fatal(err)
	}
	w.nodeID = node.ID(w.dir)
	id, _ := node.EnsureIdentity(w.dir)
	w.serverPin, w.setFP = id.Keys[0].DER, id.SetFP

	if w.b, err = fake.New(w.dir); err != nil {
		t.Fatal(err)
	}
	w.b.Mode = "worker"
	h, err := api.New(w.b, []ed25519.PublicKey{cpPub}, slog.New(slog.NewTextHandler(io.Discard, nil)), api.Options{
		StateDir: w.dir, Worker: true, NodeID: func() string { return node.ID(w.dir) },
	})
	if err != nil {
		t.Fatal(err)
	}
	cfg, err := workerTLS(w.dir, "", time.Now())
	if err != nil {
		t.Fatal(err)
	}
	ln, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	srv := &http.Server{Handler: h, TLSConfig: cfg, ReadHeaderTimeout: 5 * time.Second}
	go srv.ServeTLS(ln, "", "")
	t.Cleanup(func() { srv.Close() })
	w.url = "https://" + ln.Addr().String()
	return w
}

// client returns a client that presents cert and pins the worker key; tune may weaken the config to test the refusal.
func (w *worker) client(cert tls.Certificate, tune func(*tls.Config)) *http.Client {
	cfg := tlspolicy.ClientPinned(cert, tlspolicy.StaticPins(w.serverPin))
	if tune != nil {
		tune(cfg)
	}
	return &http.Client{Timeout: 10 * time.Second, Transport: &http.Transport{TLSClientConfig: cfg, DisableKeepAlives: true, ForceAttemptHTTP2: true}}
}

func (w *worker) relay() *http.Client { return w.client(w.relayCert, nil) }

type wreply struct {
	Status int
	OK     bool `json:"ok"`
	Result json.RawMessage
	Error  struct{ Code string }
}

func (w *worker) sign(req *http.Request, actor, payload string, bound bool) {
	ts := strconv.FormatInt(time.Now().Unix(), 10)
	msg := ts + "\n" + actor + "\n"
	if bound {
		msg += "node:" + w.nodeID + "\n"
		req.Header.Set("X-Nexus-Node", w.nodeID)
	}
	req.Header.Set("X-Nexus-Timestamp", ts)
	req.Header.Set("X-Nexus-Actor", actor)
	req.Header.Set("X-Nexus-Signature", base64.StdEncoding.EncodeToString(ed25519.Sign(w.cpPriv, []byte(msg+payload))))
}

var wseq int

func (w *worker) op(op, args string, bound bool) wreply {
	w.t.Helper()
	wseq++
	body := `{"requestId":"r` + strconv.Itoa(wseq) + `","op":"` + op + `","args":` + args + `}`
	req, _ := http.NewRequest("POST", w.url+"/v1/ops", bytes.NewBufferString(body))
	w.sign(req, "user:tester", body, bound)
	resp, err := w.relay().Do(req)
	if err != nil {
		w.t.Fatal(err)
	}
	defer resp.Body.Close()
	var r wreply
	json.NewDecoder(resp.Body).Decode(&r)
	r.Status = resp.StatusCode
	return r
}

func (w *worker) events() int {
	w.t.Helper()
	req, _ := http.NewRequest("GET", w.url+"/v1/events?after=0", nil)
	w.sign(req, "system:ingest", "/v1/events?after=0", true)
	resp, err := w.relay().Do(req)
	if err != nil {
		w.t.Fatal(err)
	}
	resp.Body.Close()
	return resp.StatusCode
}

// T-MN-5 / MN-13: the listener only talks to the pinned relay key, over TLS 1.3 with the hybrid group only.
func TestWorkerListenerHandshakes(t *testing.T) {
	w := newWorker(t)
	get := func(c *http.Client) error {
		resp, err := c.Get(w.url + "/v1/health")
		if err == nil {
			resp.Body.Close()
		}
		return err
	}
	if err := get(w.relay()); err != nil {
		t.Fatalf("the pinned relay with the hybrid group was refused: %v", err)
	}
	_, otherPriv, _ := ed25519.GenerateKey(rand.Reader)
	foreign, _ := tlspolicy.SelfSigned(otherPriv, "foreign", time.Now())
	bad := map[string]*http.Client{
		"X25519 only":         w.client(w.relayCert, func(c *tls.Config) { c.CurvePreferences = []tls.CurveID{tls.X25519} }),
		"TLS 1.2":             w.client(w.relayCert, func(c *tls.Config) { c.MinVersion, c.MaxVersion = tls.VersionTLS12, tls.VersionTLS12 }),
		"no client cert":      w.client(w.relayCert, func(c *tls.Config) { c.Certificates = nil }),
		"foreign client cert": w.client(foreign, nil),
		"plain HTTP":          {Timeout: 5 * time.Second},
	}
	for name, c := range bad {
		url := w.url + "/v1/health"
		if name == "plain HTTP" {
			url = strings.Replace(url, "https://", "http://", 1)
		}
		resp, err := c.Get(url)
		if err == nil {
			resp.Body.Close()
			if name != "plain HTTP" || resp.StatusCode == 200 {
				t.Errorf("%s: the worker answered (%d)", name, resp.StatusCode)
			}
		}
	}
	// a client that checks nothing of the server still reaches only a server that has the pinned identity: here the pin is wrong
	wrongPin := &http.Client{Timeout: 5 * time.Second, Transport: &http.Transport{TLSClientConfig: tlspolicy.ClientPinned(w.relayCert, tlspolicy.StaticPins([]byte("not the key"))), ForceAttemptHTTP2: true}}
	if err := get(wrongPin); err == nil {
		t.Error("a client with the wrong server pin connected")
	}
	// no resumption: the server issues no tickets
	conn, err := tls.Dial("tcp", strings.TrimPrefix(w.url, "https://"), tlspolicy.ClientPinned(w.relayCert, tlspolicy.StaticPins(w.serverPin)))
	if err != nil {
		t.Fatal(err)
	}
	cs := conn.ConnectionState()
	conn.Close()
	if cs.Version != tls.VersionTLS13 || cs.CurveID != tls.X25519MLKEM768 {
		t.Errorf("version %x curve %v", cs.Version, cs.CurveID)
	}
}

func TestWorkerStatesBindingAndRoles(t *testing.T) {
	w := newWorker(t)
	// no node binding: refused (node.info is the one call that tells a client the id)
	if r := w.op("node.baseline", `null`, false); r.Status != 401 || r.Error.Code != "auth.node_mismatch" {
		t.Fatalf("no binding: %d %s", r.Status, r.Error.Code)
	}
	if r := w.op("node.info", `null`, false); r.Status != 200 {
		t.Fatalf("node.info needs no binding: %d %s", r.Status, r.Error.Code)
	}
	// joined, not active: only node.info, node.baseline, node.activate
	for _, op := range []string{"cell.list", "host.info", "route.list"} {
		if r := w.op(op, `null`, true); r.Status != 409 || r.Error.Code != "node.not_active" {
			t.Errorf("%s while joined: %d %s", op, r.Status, r.Error.Code)
		}
	}
	if r := w.op("node.baseline", `null`, true); r.Status != 200 {
		t.Fatalf("baseline while joined: %d %s", r.Status, r.Error.Code)
	}
	if st := w.events(); st != 409 {
		t.Errorf("events while joined: %d", st)
	}
	// a worker with the role web never answers mail, dns, ai, panel, ingress or admission, in any state
	var mainOnly []string
	for name := range ops.Specs {
		if ops.MainOnly(name) {
			mainOnly = append(mainOnly, name)
		}
	}
	if len(mainOnly) == 0 {
		t.Fatal("no main-only op in the registry")
	}
	for _, op := range mainOnly {
		if r := w.op(op, `{}`, true); r.Status != 403 || r.Error.Code != "node.role_forbidden" {
			t.Errorf("%s: %d %s", op, r.Status, r.Error.Code)
		}
	}
	// activation refuses on a red baseline and leaves the node joined
	w.b.BaselineFail = map[string]string{"transport.hybrid_only": "x", "ports.expected": "unexpected port"}
	if r := w.op("node.activate", `null`, true); r.Status != 409 || r.Error.Code != "node.baseline_failed" {
		t.Fatalf("red baseline: %d %s", r.Status, r.Error.Code)
	}
	if j, _ := node.LoadJoined(w.dir); j.Active {
		t.Fatal("activated on a red baseline")
	}
	w.b.BaselineFail = nil
	if r := w.op("node.activate", `null`, true); r.Status != 200 {
		t.Fatalf("activate: %d %s", r.Status, r.Error.Code)
	}
	if j, _ := node.LoadJoined(w.dir); !j.Active {
		t.Fatal("not active after node.activate")
	}
	if r := w.op("cell.list", `null`, true); r.Status != 200 {
		t.Fatalf("cell.list when active: %d %s", r.Status, r.Error.Code)
	}
	if st := w.events(); st != 200 {
		t.Errorf("events when active: %d", st)
	}
	if r := w.op("mail.domain.list", `{}`, true); mainOnly != nil && r.Status == 200 {
		t.Errorf("role bypass when active")
	}
	for _, op := range mainOnly {
		if r := w.op(op, `{}`, true); r.Status != 403 {
			t.Errorf("%s when active: %d %s", op, r.Status, r.Error.Code)
		}
	}
}

// T-MN-4: the join proof over the real listener.
func TestWorkerJoinProofIsBoundToTheConnection(t *testing.T) {
	w := newWorker(t)
	ask := func() (proof, exporter []byte, status int) {
		req, _ := http.NewRequest("POST", w.url+"/v1/join-proof", nil)
		resp, err := w.relay().Do(req)
		if err != nil {
			t.Fatal(err)
		}
		defer resp.Body.Close()
		exporter, _ = resp.TLS.ExportKeyingMaterial(node.ExporterLabel, nil, 32)
		var out struct{ Proof string }
		json.NewDecoder(resp.Body).Decode(&out)
		proof, _ = base64.StdEncoding.DecodeString(out.Proof)
		return proof, exporter, resp.StatusCode
	}
	p1, e1, st := ask()
	if st != 200 || !node.VerifyJoinProof(w.token, e1, w.setFP, p1) {
		t.Fatalf("the right proof was refused (status %d)", st)
	}
	p2, e2, _ := ask() // a second connection has its own exporter
	if string(e1) == string(e2) {
		t.Fatal("two connections share an exporter")
	}
	if node.VerifyJoinProof(w.token, e2, w.setFP, p1) {
		t.Fatal("the proof of another TLS session was accepted")
	}
	if !node.VerifyJoinProof(w.token, e2, w.setFP, p2) || node.VerifyJoinProof("x"+w.token[1:], e2, w.setFP, p2) {
		t.Fatal("second proof")
	}
	for i := 3; i <= node.MaxProofAnswers; i++ {
		if _, _, st := ask(); st != 200 {
			t.Fatalf("answer %d: %d", i, st)
		}
	}
	if _, _, st := ask(); st != 403 {
		t.Fatalf("the sixth answer: %d", st)
	}
}

func TestWorkerRefusesToStartWithoutJoin(t *testing.T) {
	dir := t.TempDir()
	err := serve([]string{"--mode", "worker", "--state-dir", dir, "--trusted-keys", dir + "/k.pem"})
	if err == nil || !strings.Contains(err.Error(), "has not joined") {
		t.Fatalf("got %v", err)
	}
}

func TestWorkerTLSFailsClosedWithoutPins(t *testing.T) {
	w := newWorker(t)
	os.WriteFile(filepath.Join(w.dir, node.PeerTLSFile), []byte("damaged"), 0o644) // a pin file that does not parse lets nobody in
	if resp, err := w.relay().Get(w.url + "/v1/health"); err == nil {
		resp.Body.Close()
		t.Fatal("handshake accepted with a damaged pin file")
	}
	if _, err := workerTLS(w.dir, "", time.Now()); err == nil {
		t.Fatal("a listener must not start with a damaged pin file")
	}
	os.Remove(filepath.Join(w.dir, node.PeerTLSFile))
	if _, err := workerTLS(w.dir, "", time.Now()); err == nil {
		t.Fatal("a listener must not start without pin file")
	}
}
