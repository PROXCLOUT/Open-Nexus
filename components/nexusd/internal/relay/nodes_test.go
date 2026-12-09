package relay_test

import (
	"bytes"
	"crypto/ed25519"
	"crypto/rand"
	"crypto/tls"
	"crypto/x509"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"encoding/pem"
	"io"
	"log/slog"
	"net"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/admitted"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/node"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pubkey"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/relay"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/tlspolicy"
)

const nodeID = "node_worker1"

// fakeWorker is a worker listener (mTLS 1.3 hybrid, only the relay key accepted) with canned answers: what the relay does with the bytes is
// what is tested here; the real worker side has its own tests (cmd/nexusd).
type fakeWorker struct {
	addr     string
	spki     []byte
	setPEM   string
	setFP    [32]byte
	token    string
	seen     []http.Header
	proofFor func(exporter []byte) []byte // nil: the right proof
	keysOver []string                     // keys named in the answer (nil: the worker's own)
	status   int
	cert     tls.Certificate
}

func newFakeWorker(t *testing.T, relayPub []byte, token string) *fakeWorker {
	t.Helper()
	pub, priv, _ := ed25519.GenerateKey(rand.Reader)
	cert, err := tlspolicy.SelfSigned(priv, "worker", time.Now())
	if err != nil {
		t.Fatal(err)
	}
	der, _ := x509.MarshalPKIXPublicKey(pub)
	w := &fakeWorker{spki: der, token: token, status: 200, cert: cert}
	w.setPEM = string(pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: der}))
	k, _ := pubkey.ParseOne([]byte(w.setPEM), pubkey.Ed25519)
	w.setFP = pubkey.SetFingerprint([]pubkey.Key{k})
	mux := http.NewServeMux()
	mux.HandleFunc("POST /v1/ops", func(rw http.ResponseWriter, r *http.Request) {
		w.seen = append(w.seen, r.Header.Clone())
		body, _ := io.ReadAll(r.Body)
		rw.Header().Set("Content-Type", "application/json")
		rw.WriteHeader(w.status)
		rw.Write([]byte(`{"ok":true,"result":{"echo":` + strconv.Itoa(len(body)) + `}}`))
	})
	mux.HandleFunc("GET /v1/events", func(rw http.ResponseWriter, r *http.Request) {
		w.seen = append(w.seen, r.Header.Clone())
		rw.Write([]byte(`{"ok":true,"result":{"events":[],"query":"` + r.URL.RawQuery + `"}}`))
	})
	mux.HandleFunc("POST /v1/join-proof", func(rw http.ResponseWriter, r *http.Request) {
		exp, _ := r.TLS.ExportKeyingMaterial(node.ExporterLabel, nil, 32)
		proof := mac(w.token, exp, w.setFP)
		if w.proofFor != nil {
			proof = w.proofFor(exp)
		}
		keys := []string{w.setPEM}
		fp := pubkey.Hex(w.setFP)
		if w.keysOver != nil {
			keys = w.keysOver
			ks, _, _ := admitted.ParseKeys(keys)
			fp = pubkey.Hex(pubkey.SetFingerprint(ks))
		}
		out, _ := json.Marshal(map[string]any{"keys": keys, "fingerprint": fp, "proof": base64.StdEncoding.EncodeToString(proof)})
		rw.Write(out)
	})
	ln, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	srv := &http.Server{Handler: mux, TLSConfig: tlspolicy.ServerMutual(cert, tlspolicy.StaticPins(relayPub)), ReadHeaderTimeout: 5 * time.Second}
	go srv.ServeTLS(ln, "", "")
	t.Cleanup(func() { srv.Close() })
	w.addr = ln.Addr().String()
	return w
}

type nodeRig struct {
	*rig
	dir      string
	relayKey []byte
	w        *fakeWorker
	token    string
}

func newNodeRig(t *testing.T) *nodeRig {
	t.Helper()
	dir := t.TempDir()
	keyPath := filepath.Join(t.TempDir(), "relay-tls.key")
	cert, err := relay.EnsureTransportKey(keyPath, time.Now())
	if err != nil {
		t.Fatal(err)
	}
	leaf, _ := x509.ParseCertificate(cert.Certificate[0])
	tok := make([]byte, 32)
	rand.Read(tok)
	token := base64.RawURLEncoding.EncodeToString(tok)
	nr := &nodeRig{dir: dir, relayKey: leaf.RawSubjectPublicKeyInfo, token: token}
	nr.w = newFakeWorker(t, nr.relayKey, token)
	nr.rig = newRig(t, func(c *relay.Config) { c.AdmittedDir, c.TLSCert = dir, cert })
	return nr
}

func (n *nodeRig) writeAdmitted(t *testing.T, w *fakeWorker, id string) {
	t.Helper()
	ap, _ := net.ResolveTCPAddr("tcp", w.addr)
	_ = ap
	entry := admitted.Node{NodeID: id, Address: w.addr, Fingerprint: pubkey.Hex(w.setFP), Keys: []string{w.setPEM}, AdmittedAt: "2026-12-06T10:00:00Z"}
	raw, _ := json.Marshal(map[string]any{"v": 1, "nodes": []admitted.Node{entry}})
	os.WriteFile(filepath.Join(n.dir, admitted.AdmittedFile), raw, 0o644)
}

func (n *nodeRig) writeJoining(t *testing.T, addr, id string) {
	t.Helper()
	raw, _ := json.Marshal(map[string]any{"v": 1, "joining": []admitted.Joining{{NodeID: id, Address: addr, ExpiresAt: n.now.Add(10 * time.Minute).UTC().Format(time.RFC3339)}}})
	os.WriteFile(filepath.Join(n.dir, admitted.JoiningFile), raw, 0o644)
}

// call sends a signed node call to the relay. payload is what the signature covers (body, or the worker URI for a GET).
func (n *nodeRig) call(method, path, id, payload string, body []byte, tamper func(*http.Request)) (int, string) {
	n.t.Helper()
	ts := strconv.FormatInt(n.now.Unix(), 10)
	sig := base64.StdEncoding.EncodeToString(ed25519.Sign(n.priv, []byte(ts+"\n"+actor+"\nnode:"+id+"\n"+payload)))
	req, _ := http.NewRequest(method, n.rs.URL+path, bytes.NewReader(body))
	req.Header.Set("X-Nexus-Timestamp", ts)
	req.Header.Set("X-Nexus-Actor", actor)
	req.Header.Set("X-Nexus-Node", id)
	req.Header.Set("X-Nexus-Signature", sig)
	if tamper != nil {
		tamper(req)
	}
	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		n.t.Fatal(err)
	}
	defer resp.Body.Close()
	out, _ := io.ReadAll(resp.Body)
	return resp.StatusCode, string(out)
}

func (n *nodeRig) ops(id, op string) (int, string) {
	body := []byte(`{"requestId":"r1","op":"` + op + `","args":{}}`)
	return n.call("POST", "/v1/nodes/"+id+"/ops", id, string(body), body, nil)
}

func mac(token string, exp []byte, fp [32]byte) []byte {
	cv := node.CheckValue(token)
	return node.JoinProofMAC(cv[:], exp, fp)
}

func has(s, sub string) bool { return strings.Contains(s, sub) }

// T-MN-7: targets and keys come from the list only.
func TestNodeOpsOnlyForAdmittedNodes(t *testing.T) {
	n := newNodeRig(t)
	if st, body := n.ops(nodeID, "cell.list"); st != 409 || !has(body, "node.not_admitted") {
		t.Fatalf("no list: %d %s", st, body)
	}
	n.writeAdmitted(t, n.w, nodeID)
	st, body := n.ops(nodeID, "cell.list")
	if st != 200 || !has(body, `"echo"`) {
		t.Fatalf("admitted: %d %s", st, body)
	}
	if h := n.w.seen[len(n.w.seen)-1]; h.Get("X-Nexus-Node") != nodeID || h.Get("X-Nexus-Signature") == "" || h.Get("X-Nexus-Actor") != actor {
		t.Fatalf("the signature headers were not forwarded unchanged: %v", h)
	}
	// another node id is not in the list
	if st, body := n.ops("node_other", "cell.list"); st != 409 || !has(body, "node.not_admitted") {
		t.Fatalf("other node: %d %s", st, body)
	}
	// the worker's own status codes and error bodies pass through
	n.w.status = 409
	if st, _ := n.ops(nodeID, "cell.list"); st != 409 {
		t.Fatalf("status not passed through: %d", st)
	}
	n.w.status = 200
	// revocation: the next call fails and nothing connects (the file is read on every request)
	n.w.seen = nil
	os.Remove(filepath.Join(n.dir, admitted.AdmittedFile))
	if st, body := n.ops(nodeID, "cell.list"); st != 409 || !has(body, "node.not_admitted") || len(n.w.seen) != 0 {
		t.Fatalf("after revoke: %d %s (worker saw %d)", st, body, len(n.w.seen))
	}
}

func TestNodeCallsAreSignedAndBound(t *testing.T) {
	n := newNodeRig(t)
	n.writeAdmitted(t, n.w, nodeID)
	body := []byte(`{"requestId":"r1","op":"cell.list","args":{}}`)
	path := "/v1/nodes/" + nodeID + "/ops"
	for name, tamper := range map[string]func(*http.Request){
		"no signature": func(r *http.Request) { r.Header.Del("X-Nexus-Signature") },
		"other node":   func(r *http.Request) { r.Header.Set("X-Nexus-Node", "node_other") },
		"no binding":   func(r *http.Request) { r.Header.Del("X-Nexus-Node") },
		"bad signature": func(r *http.Request) {
			r.Header.Set("X-Nexus-Signature", base64.StdEncoding.EncodeToString(make([]byte, 64)))
		},
		"stale": func(r *http.Request) {
			r.Header.Set("X-Nexus-Timestamp", strconv.FormatInt(n.now.Add(-10*time.Minute).Unix(), 10))
		},
	} {
		if st, _ := n.call("POST", path, nodeID, string(body), body, tamper); st != 401 {
			t.Errorf("%s: %d", name, st)
		}
	}
	// a signature made for another node does not work on this path
	if st, _ := n.call("POST", path, "node_other", string(body), body, func(r *http.Request) { r.Header.Set("X-Nexus-Node", nodeID) }); st != 401 {
		t.Errorf("signature of another node: %d", st)
	}
	if len(n.w.seen) != 0 {
		t.Fatal("an unsigned or wrongly bound call reached the worker")
	}
	// body size limit
	big := bytes.Repeat([]byte("a"), 9<<20)
	if st, _ := n.call("POST", path, nodeID, string(big), big, nil); st != 413 {
		t.Errorf("oversize body: %d", st)
	}
}

func TestNodePinMismatchAndUnreachable(t *testing.T) {
	n := newNodeRig(t)
	other := newFakeWorker(t, n.relayKey, n.token) // another key behind the admitted address
	entry := *n.w
	entry.addr = other.addr // the list names the address of a server that holds a different key
	n.writeAdmitted(t, &entry, nodeID)
	if st, body := n.ops(nodeID, "cell.list"); st != 409 || !has(body, "node.pin_mismatch") {
		t.Fatalf("key change behind the address: %d %s", st, body)
	}
	if len(other.seen) != 0 {
		t.Fatal("a request was sent to a server with a key that is not pinned")
	}
	// nothing listens: node.unreachable
	ln, _ := net.Listen("tcp", "127.0.0.1:0")
	dead := ln.Addr().String()
	ln.Close()
	entry.addr = dead
	n.writeAdmitted(t, &entry, nodeID)
	if st, body := n.ops(nodeID, "cell.list"); st != 502 || !has(body, "node.unreachable") {
		t.Fatalf("unreachable: %d %s", st, body)
	}
}

func TestNodeRefusesClientWithoutTheRelayKey(t *testing.T) {
	// the worker only lets the pinned relay key in: a plain TLS client with another key is turned away at the handshake
	n := newNodeRig(t)
	_, priv, _ := ed25519.GenerateKey(rand.Reader)
	cert, _ := tlspolicy.SelfSigned(priv, "intruder", time.Now())
	cfg := tlspolicy.ClientFirstContact(cert)
	conn, err := tls.Dial("tcp", n.w.addr, cfg)
	if err == nil {
		// TLS 1.3: the server's rejection arrives with the first read
		conn.SetDeadline(time.Now().Add(2 * time.Second))
		conn.Write([]byte("GET /v1/health HTTP/1.1\r\nHost: x\r\n\r\n"))
		if k, rerr := conn.Read(make([]byte, 16)); rerr == nil || k > 0 {
			t.Fatal("the worker answered a client with a foreign key")
		}
		conn.Close()
	}
}

func (n *nodeRig) proof(token string) (int, string) {
	cv := node.CheckValue(token) // the control plane sends only the check value, never the token
	b, _ := json.Marshal(map[string]string{"checkValue": hex.EncodeToString(cv[:])})
	return n.call("POST", "/v1/nodes/"+nodeID+"/join-proof", nodeID, string(b), b, nil)
}

// T-MN-4: first contact.
func TestJoinProof(t *testing.T) {
	n := newNodeRig(t)
	n.writeJoining(t, n.w.addr, nodeID)
	// before the proof only a candidate with the proof gets node.info / node.baseline - nobody else
	if st, _ := n.ops(nodeID, "node.info"); st != 409 {
		t.Fatalf("a node that has not proven the token got node.info: %d", st)
	}
	st, body := n.proof(n.token)
	var r struct {
		Keys        []string
		Fingerprint string
		ProofValid  bool
	}
	json.Unmarshal([]byte(body), &r)
	if st != 200 || !r.ProofValid || len(r.Keys) != 1 || r.Fingerprint != pubkey.Hex(n.w.setFP) {
		t.Fatalf("right proof: %d %s", st, body)
	}
	// the candidate answers the technical check only
	if st, _ := n.ops(nodeID, "node.info"); st != 200 {
		t.Fatalf("candidate node.info: %d", st)
	}
	if st, _ := n.ops(nodeID, "node.baseline"); st != 200 {
		t.Fatalf("candidate node.baseline: %d", st)
	}
	for _, op := range []string{"cell.create", "node.activate", "host.keys.rotate", "node.decommission"} {
		if st, body := n.ops(nodeID, op); st != 409 || !has(body, "node.not_admitted") {
			t.Fatalf("candidate %s: %d %s", op, st, body)
		}
	}
	// a wrong token: no candidate, proofValid false
	n2 := newNodeRig(t)
	n2.writeJoining(t, n2.w.addr, nodeID)
	if _, body := n2.proof("x" + n2.token[1:]); !has(body, `"proofValid":false`) {
		t.Fatalf("wrong token: %s", body)
	}
	if st, _ := n2.ops(nodeID, "node.info"); st != 409 {
		t.Fatalf("a failed proof made a candidate: %d", st)
	}
}

func TestJoinProofRefusesForgeries(t *testing.T) {
	// a man in the middle that relays the real worker's proof from ANOTHER TLS session
	real := newNodeRig(t)
	var stolen []byte
	real.w.proofFor = func(exp []byte) []byte { return mac(real.token, exp, real.w.setFP) }
	real.writeJoining(t, real.w.addr, nodeID)
	if _, body := real.proof(real.token); !has(body, `"proofValid":true`) {
		t.Fatal("setup")
	}
	stolen = mac(real.token, bytes.Repeat([]byte{1}, 32), real.w.setFP)

	cases := map[string]func(n *nodeRig){
		"proof of another session": func(n *nodeRig) { n.w.proofFor = func([]byte) []byte { return stolen } },
		"keys without the handshake key": func(n *nodeRig) {
			pub, _, _ := ed25519.GenerateKey(rand.Reader)
			der, _ := x509.MarshalPKIXPublicKey(pub)
			n.w.keysOver = []string{string(pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: der}))}
		},
		"garbage keys": func(n *nodeRig) { n.w.keysOver = []string{"junk"} },
	}
	for name, mod := range cases {
		n := newNodeRig(t)
		n.writeJoining(t, n.w.addr, nodeID)
		mod(n)
		st, body := n.proof(n.token)
		if has(body, `"proofValid":true`) {
			t.Errorf("%s: accepted (%d %s)", name, st, body)
		}
		if st2, _ := n.ops(nodeID, "node.info"); st2 == 200 {
			t.Errorf("%s: became a candidate", name)
		}
	}
}

func TestJoinProofTargetComesFromTheListNotTheCall(t *testing.T) {
	n := newNodeRig(t)
	// no first-contact entry: the relay does not connect anywhere
	if st, body := n.proof(n.token); st != 409 || !has(body, "node.not_admitted") {
		t.Fatalf("no joining entry: %d %s", st, body)
	}
	// expired entry
	raw, _ := json.Marshal(map[string]any{"v": 1, "joining": []admitted.Joining{{NodeID: nodeID, Address: n.w.addr, ExpiresAt: n.now.Add(-time.Minute).UTC().Format(time.RFC3339)}}})
	os.WriteFile(filepath.Join(n.dir, admitted.JoiningFile), raw, 0o644)
	if st, _ := n.proof(n.token); st != 409 {
		t.Fatalf("expired entry: %d", st)
	}
	// a body that names an address is a malformed request
	n.writeJoining(t, n.w.addr, nodeID)
	b := []byte(`{"token":"` + n.token + `","address":"203.0.113.9:7701"}`)
	if st, _ := n.call("POST", "/v1/nodes/"+nodeID+"/join-proof", nodeID, string(b), b, nil); st != 400 {
		t.Fatalf("address in the call: %d", st)
	}
}

func TestJoinProofTries(t *testing.T) {
	n := newNodeRig(t)
	n.writeJoining(t, n.w.addr, nodeID)
	for i := 0; i < 5; i++ {
		n.proof("x" + n.token[1:])
	}
	if st, body := n.proof(n.token); st != 409 || !has(body, "node.join_proof_failed") {
		t.Fatalf("sixth try: %d %s", st, body)
	}
}

func TestNodeEvents(t *testing.T) {
	n := newNodeRig(t)
	n.writeAdmitted(t, n.w, nodeID)
	uri := "/v1/events?after=5&limit=10"
	st, body := n.call("GET", "/v1/nodes/"+nodeID+"/events?after=5&limit=10", nodeID, uri, nil, nil)
	if st != 200 || !has(body, "after=5&limit=10") {
		t.Fatalf("%d %s", st, body)
	}
	if st, _ := n.call("GET", "/v1/nodes/"+nodeID+"/events?after=x", nodeID, "/v1/events?after=x", nil, nil); st != 400 {
		t.Fatalf("bad after: %d", st)
	}
	if st, _ := n.call("GET", "/v1/nodes/"+nodeID+"/events?evil=1", nodeID, "/v1/events?evil=1", nil, nil); st != 400 {
		t.Fatalf("unknown parameter: %d", st)
	}
	// signed over another URI
	if st, _ := n.call("GET", "/v1/nodes/"+nodeID+"/events?after=5&limit=10", nodeID, "/v1/events?after=6&limit=10", nil, nil); st != 401 {
		t.Fatalf("signature for another query: %d", st)
	}
}

func TestStreamsToWorkersNeedAnAdmittedNode(t *testing.T) {
	n := newNodeRig(t)
	reg := func(node string) int {
		return n.registerRaw(map[string]any{"kind": "terminal", "tokenHash": strings.Repeat("a", 64), "node": node, "ticket": strings.Repeat("a", 43), "maxBytes": 0, "fileName": ""}, true)
	}
	if st := reg("node:" + nodeID); st != 409 {
		t.Fatalf("not admitted: %d", st)
	}
	n.writeAdmitted(t, n.w, nodeID)
	if st := reg("node:" + nodeID); st != 200 {
		t.Fatalf("admitted: %d", st)
	}
	// no plain http target to a routable address, and no `http://127.0.0.1` without the development switch
	strict := relay.New(relay.Config{Keys: []ed25519.PublicKey{n.priv.Public().(ed25519.PublicKey)}, Log: slog.New(slog.NewTextHandler(io.Discard, nil)), Now: func() time.Time { return n.now }})
	srv := httptest.NewServer(strict)
	defer srv.Close()
	body, _ := json.Marshal(map[string]any{"kind": "terminal", "tokenHash": strings.Repeat("b", 64), "node": "http://127.0.0.1:7701", "ticket": strings.Repeat("a", 43), "maxBytes": 0, "fileName": ""})
	ts, sig := n.sign(body)
	req, _ := http.NewRequest("POST", srv.URL+"/v1/streams", bytes.NewReader(body))
	req.Header.Set("X-Nexus-Timestamp", ts)
	req.Header.Set("X-Nexus-Actor", actor)
	req.Header.Set("X-Nexus-Signature", sig)
	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		t.Fatal(err)
	}
	resp.Body.Close()
	if resp.StatusCode != 400 {
		t.Fatalf("plain http target accepted by a production relay: %d", resp.StatusCode)
	}
}

func TestTransportKeyEndpoint(t *testing.T) {
	n := newNodeRig(t)
	resp, err := http.Get(n.rs.URL + "/v1/transport-key")
	if err != nil {
		t.Fatal(err)
	}
	defer resp.Body.Close()
	var out struct {
		Keys        []string
		Fingerprint string
	}
	json.NewDecoder(resp.Body).Decode(&out)
	ks, fp, err := admitted.ParseKeys(out.Keys)
	if err != nil || len(ks) != 1 || out.Fingerprint != pubkey.Hex(fp) || !bytes.Equal(ks[0].DER, n.relayKey) {
		t.Fatalf("%+v %v", out, err)
	}
}
