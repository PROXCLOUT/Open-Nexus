package relay_test

import (
	"crypto/ed25519"
	"crypto/rand"
	"crypto/x509"
	"encoding/json"
	"encoding/pem"
	"net"
	"net/http"
	"os"
	"path/filepath"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/admitted"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/node"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pubkey"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/tlspolicy"
)

// rekeyedWorker is a worker after `opennexus node rekey`: a new key in the handshake, the old (admitted) key signs the proof.
type rekeyedWorker struct {
	addr   string
	newPEM string
	newFP  [32]byte
	signer ed25519.PrivateKey // who signs the proof (the old key; a test swaps it)
	ops    int
}

func pemOf(pub ed25519.PublicKey) string {
	der, _ := x509.MarshalPKIXPublicKey(pub)
	return string(pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: der}))
}

func newRekeyedWorker(t *testing.T, relayPub []byte, oldPriv ed25519.PrivateKey) *rekeyedWorker {
	t.Helper()
	pub, priv, _ := ed25519.GenerateKey(rand.Reader)
	cert, _ := tlspolicy.SelfSigned(priv, "worker", time.Now())
	w := &rekeyedWorker{newPEM: pemOf(pub), signer: oldPriv}
	k, _ := pubkey.ParseOne([]byte(w.newPEM), pubkey.Ed25519)
	w.newFP = pubkey.SetFingerprint([]pubkey.Key{k})
	mux := http.NewServeMux()
	mux.HandleFunc("POST /v1/rekey-proof", func(rw http.ResponseWriter, r *http.Request) {
		exp, _ := r.TLS.ExportKeyingMaterial(node.RekeyExporterLabel, nil, 32)
		out, _ := json.Marshal(node.RekeyAnswer{Keys: []string{w.newPEM}, Fingerprint: pubkey.Hex(w.newFP), Signature: ed25519.Sign(w.signer, node.RekeyMessage(nodeID, exp, w.newFP))})
		rw.Write(out)
	})
	mux.HandleFunc("POST /v1/ops", func(rw http.ResponseWriter, r *http.Request) {
		w.ops++
		rw.Write([]byte(`{"ok":true,"result":{}}`))
	})
	ln, _ := net.Listen("tcp", "127.0.0.1:0")
	srv := &http.Server{Handler: mux, TLSConfig: tlspolicy.ServerMutual(cert, tlspolicy.StaticPins(relayPub)), ReadHeaderTimeout: 5 * time.Second}
	go srv.ServeTLS(ln, "", "")
	t.Cleanup(func() { srv.Close() })
	w.addr = ln.Addr().String()
	return w
}

func (n *nodeRig) rekeyProof() (int, string) {
	return n.call("POST", "/v1/nodes/"+nodeID+"/rekey-proof", nodeID, "{}", []byte("{}"), nil)
}

// MN-31: after a rekey the relay never adopts the new key by itself; the old identity's channel-bound signature makes it a candidate for the
// technical check only, and only while the node stays admitted.
func TestRekeyProofMakesACandidateOnly(t *testing.T) {
	n := newNodeRig(t)
	oldPub, oldPriv, _ := ed25519.GenerateKey(rand.Reader)
	w := newRekeyedWorker(t, n.relayKey, oldPriv)
	oldK, _ := pubkey.ParseOne([]byte(pemOf(oldPub)), pubkey.Ed25519)
	entry := admitted.Node{NodeID: nodeID, Address: w.addr, Fingerprint: pubkey.Hex(pubkey.SetFingerprint([]pubkey.Key{oldK})), Keys: []string{pemOf(oldPub)}, AdmittedAt: "2026-12-06T10:00:00Z"}
	writeList := func() {
		raw, _ := json.Marshal(map[string]any{"v": 1, "nodes": []admitted.Node{entry}})
		os.WriteFile(filepath.Join(n.dir, admitted.AdmittedFile), raw, 0o644)
	}
	writeList()
	if st, body := n.ops(nodeID, "node.info"); st != 409 || !has(body, "node.pin_mismatch") {
		t.Fatalf("new key before the proof: %d %s", st, body)
	}
	// signed by somebody else (the new key itself): no candidate
	_, impostor, _ := ed25519.GenerateKey(rand.Reader)
	w.signer = impostor
	if st, body := n.rekeyProof(); st != 200 || !has(body, `"proofValid":false`) {
		t.Fatalf("foreign signature: %d %s", st, body)
	}
	if st, _ := n.ops(nodeID, "node.info"); st != 409 {
		t.Fatal("a foreign signature made a candidate")
	}
	w.signer = oldPriv
	st, body := n.rekeyProof()
	if st != 200 || !has(body, `"proofValid":true`) || !has(body, pubkey.Hex(w.newFP)) {
		t.Fatalf("rekey proof: %d %s", st, body)
	}
	if st, body := n.ops(nodeID, "node.info"); st != 200 {
		t.Fatalf("node.info over the candidate: %d %s", st, body)
	}
	if st, body := n.ops(nodeID, "node.baseline"); st != 200 {
		t.Fatalf("node.baseline over the candidate: %d %s", st, body)
	}
	// everything else still needs the admission of the new key
	before := w.ops
	if st, body := n.ops(nodeID, "cell.list"); st != 409 || !has(body, "node.pin_mismatch") || w.ops != before {
		t.Fatalf("cell.list with the new key before admission: %d %s", st, body)
	}
	// revoked: the candidate is worthless
	os.Remove(filepath.Join(n.dir, admitted.AdmittedFile))
	if st, body := n.ops(nodeID, "node.info"); st != 409 || !has(body, "node.not_admitted") {
		t.Fatalf("after revoke: %d %s", st, body)
	}
	if st, _ := n.rekeyProof(); st != 409 {
		t.Fatalf("rekey proof for a node that is not admitted: %d", st)
	}
	// unsigned or with a body: refused
	writeList()
	if st, _ := n.call("POST", "/v1/nodes/"+nodeID+"/rekey-proof", nodeID, `{"address":"1.2.3.4:7701"}`, []byte(`{"address":"1.2.3.4:7701"}`), nil); st != 400 {
		t.Fatalf("body with an address: %d", st)
	}
	if st, _ := n.call("POST", "/v1/nodes/"+nodeID+"/rekey-proof", nodeID, "{}", []byte("{}"), func(r *http.Request) { r.Header.Del("X-Nexus-Signature") }); st != 401 {
		t.Fatalf("unsigned: %d", st)
	}
}
