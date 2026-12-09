package relay_test

import (
	"crypto/ed25519"
	"crypto/mldsa"
	"crypto/rand"
	"crypto/x509"
	"encoding/base64"
	"encoding/json"
	"encoding/pem"
	"net"
	"net/http"
	"os"
	"path/filepath"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/admitted"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/chanbind"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/node"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pqsig"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pubkey"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/relay"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/tlspolicy"
)

// pqRig: a relay with the hybrid transport identity {Ed25519, ML-DSA-65} (MN-40).
type pqRig struct {
	*nodeRig
	relayML  *mldsa.PrivateKey
	relaySet []pubkey.Key
}

func newPQRig(t *testing.T, withRelayML bool) *pqRig {
	t.Helper()
	dir := t.TempDir()
	keyPath := filepath.Join(t.TempDir(), "relay-tls.key")
	cert, err := relay.EnsureTransportKey(keyPath, time.Now())
	if err != nil {
		t.Fatal(err)
	}
	leaf, _ := x509.ParseCertificate(cert.Certificate[0])
	ed, _ := pubkey.ParseOne(pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: leaf.RawSubjectPublicKeyInfo}), pubkey.Ed25519)
	p := &pqRig{relaySet: []pubkey.Key{ed}}
	if withRelayML {
		p.relayML, err = relay.EnsurePQKey(keyPath + relay.PQSuffix)
		if err != nil {
			t.Fatal(err)
		}
		mlk, _ := pqsig.PublicKey(p.relayML)
		p.relaySet = append(p.relaySet, mlk)
	}
	nr := &nodeRig{dir: dir, relayKey: leaf.RawSubjectPublicKeyInfo}
	nr.rig = newRig(t, func(c *relay.Config) {
		c.AdmittedDir, c.TLSCert, c.PQKey = dir, cert, p.relayML
	})
	p.nodeRig = nr
	return p
}

// hybridWorker is a worker with the identity {Ed25519, ML-DSA-65} behind the chanbind listener, as cmd/nexusd runs it.
type hybridWorker struct {
	addr   string
	keys   []pubkey.Key
	pems   []string
	ml     *mldsa.PrivateKey // what the worker signs the channel with (a test swaps it)
	plain  bool              // serve without the proof (an old or forged worker)
	answer func(exp []byte) []byte
}

func newHybridWorker(t *testing.T, relaySet []pubkey.Key, plain bool) *hybridWorker {
	t.Helper()
	pub, priv, _ := ed25519.GenerateKey(rand.Reader)
	cert, _ := tlspolicy.SelfSigned(priv, "worker", time.Now())
	der, _ := x509.MarshalPKIXPublicKey(pub)
	ed, _ := pubkey.ParseOne(pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: der}), pubkey.Ed25519)
	sk, _ := pqsig.GenerateKey()
	mlk, _ := pqsig.PublicKey(sk)
	w := &hybridWorker{keys: []pubkey.Key{ed, mlk}, pems: []string{string(ed.PEM()), string(mlk.PEM())}, ml: sk, plain: plain}
	mux := http.NewServeMux()
	mux.HandleFunc("POST /v1/ops", func(rw http.ResponseWriter, r *http.Request) {
		rw.Write([]byte(`{"ok":true,"result":{}}`))
	})
	mux.HandleFunc("POST /v1/join-proof", func(rw http.ResponseWriter, r *http.Request) {
		exp, _ := r.TLS.ExportKeyingMaterial(node.ExporterLabel, nil, 32)
		fp := pubkey.SetFingerprint(w.keys)
		out, _ := json.Marshal(map[string]any{"keys": w.pems, "fingerprint": pubkey.Hex(fp), "proof": base64.StdEncoding.EncodeToString(w.answer(exp))})
		rw.Write(out)
	})
	var relayPins [][]byte
	for _, k := range relaySet {
		if k.Algorithm == pubkey.Ed25519 {
			relayPins = append(relayPins, k.DER)
		}
	}
	cfg := tlspolicy.ServerMutual(cert, tlspolicy.StaticPins(relayPins...))
	ln, _ := net.Listen("tcp", "127.0.0.1:0")
	srv := &http.Server{Handler: mux, ReadHeaderTimeout: 5 * time.Second}
	if plain {
		srv.TLSConfig = cfg
		go srv.ServeTLS(ln, "", "")
	} else {
		cfg.NextProtos = chanbind.WithALPN(cfg.NextProtos)
		srv.TLSConfig = cfg
		srv.ConnContext, srv.Handler = chanbind.ConnContext, chanbind.Handler(mux) // as cmd/nexusd
		go srv.Serve(chanbind.Listen(ln, cfg, func() (string, *mldsa.PrivateKey, []pubkey.Key, error) {
			return nodeID, w.ml, relaySet, nil
		}, func(err error) { t.Log("worker refused:", err) }))
	}
	t.Cleanup(func() { srv.Close() })
	w.addr = ln.Addr().String()
	return w
}

func (p *pqRig) admit(t *testing.T, w *hybridWorker) {
	t.Helper()
	entry := admitted.Node{NodeID: nodeID, Address: w.addr, Fingerprint: pubkey.Hex(pubkey.SetFingerprint(w.keys)), Keys: w.pems, AdmittedAt: "2026-12-09T10:00:00Z"}
	raw, _ := json.Marshal(map[string]any{"v": 1, "nodes": []admitted.Node{entry}})
	if err := os.WriteFile(filepath.Join(p.dir, admitted.AdmittedFile), raw, 0o644); err != nil {
		t.Fatal(err)
	}
}

// MN-41: a hybrid worker and a hybrid relay prove both ways; anything less is refused, and the refusal is a pin mismatch (not the admitted node).
func TestHybridWorkerMustProveOnTheChannel(t *testing.T) {
	p := newPQRig(t, true)
	w := newHybridWorker(t, p.relaySet, false)
	p.admit(t, w)
	if st, body := p.ops(nodeID, "node.info"); st != 200 {
		t.Fatalf("hybrid proof both ways: %d %s", st, body)
	}

	// the same admitted hybrid set, but the server behind the address does not speak the proof (old binary, or someone with only the TLS key)
	p2 := newPQRig(t, true)
	plain := newHybridWorker(t, p2.relaySet, true)
	p2.admit(t, plain)
	if st, body := p2.ops(nodeID, "node.info"); st != 409 || !has(body, "node.pin_mismatch") {
		t.Fatalf("no proof from a hybrid worker: %d %s", st, body)
	}

	// it speaks the proof but signs with another ML-DSA-65 key
	p3 := newPQRig(t, true)
	forged := newHybridWorker(t, p3.relaySet, false)
	forged.ml, _ = pqsig.GenerateKey()
	p3.admit(t, forged)
	if st, body := p3.ops(nodeID, "node.info"); st != 409 || !has(body, "node.pin_mismatch") {
		t.Fatalf("foreign ML-DSA-65 key: %d %s", st, body)
	}

	// the worker pins a hybrid relay, the relay has lost its ML-DSA-65 key: the worker closes the connection
	p4 := newPQRig(t, false)
	ed := p4.relaySet[0]
	sk, _ := pqsig.GenerateKey()
	mlk, _ := pqsig.PublicKey(sk)
	strict := newHybridWorker(t, []pubkey.Key{ed, mlk}, false)
	p4.admit(t, strict)
	if st, _ := p4.ops(nodeID, "node.info"); st == 200 {
		t.Fatal("a worker that pins a hybrid relay accepted a relay without the proof")
	}
}

func TestHybridTransportKeySet(t *testing.T) {
	p := newPQRig(t, true)
	resp, err := http.Get(p.rs.URL + "/v1/transport-key")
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
	if err != nil || len(ks) != 2 || ks[1].Algorithm != pubkey.MLDSA65 || out.Fingerprint != pubkey.Hex(fp) || pubkey.SetFingerprint(p.relaySet) != fp {
		t.Fatalf("%+v %v", out, err)
	}
}

// MN-41 at first contact: a key set that names an ML-DSA-65 key counts only if that key signed the channel of the join proof.
func TestJoinProofOfAHybridWorkerNeedsItsChannelSignature(t *testing.T) {
	tok := make([]byte, 32)
	rand.Read(tok)
	token := base64.RawURLEncoding.EncodeToString(tok)
	for name, swap := range map[string]bool{"own key": false, "foreign key": true} {
		p := newPQRig(t, true)
		w := newHybridWorker(t, p.relaySet, false)
		w.answer = func(exp []byte) []byte { return mac(token, exp, pubkey.SetFingerprint(w.keys)) }
		if swap {
			w.ml, _ = pqsig.GenerateKey()
		}
		p.writeJoining(t, w.addr, nodeID)
		_, body := p.proof(token)
		if want := `"proofValid":` + map[bool]string{false: "true", true: "false"}[swap]; !has(body, want) {
			t.Fatalf("%s: %s", name, body)
		}
	}
}
