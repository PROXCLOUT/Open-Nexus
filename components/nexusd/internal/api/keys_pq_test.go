package api

import (
	"bytes"
	"context"
	"crypto/ed25519"
	"crypto/mldsa"
	"crypto/rand"
	"encoding/base64"
	"encoding/json"
	"net/http"
	"os"
	"path/filepath"
	"strconv"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pqsig"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pubkey"
)

func mlPair(t *testing.T) (pubkey.Key, *mldsa.PrivateKey) {
	t.Helper()
	sk, err := pqsig.GenerateKey()
	if err != nil {
		t.Fatal(err)
	}
	k, err := pqsig.PublicKey(sk)
	if err != nil {
		t.Fatal(err)
	}
	return k, sk
}

// postPQ sends node.info signed with Ed25519 and, if ml is set, with the ML-DSA-65 header.
func (e *env) postPQ(ml *mldsa.PrivateKey, pqOverride string) reply {
	seq++
	body := `{"requestId":"pq` + strconv.Itoa(seq) + `","op":"node.info","args":{}}`
	ts := strconv.FormatInt(e.now.Unix(), 10)
	msg := []byte(ts + "\n" + testActor + "\n" + body)
	req, _ := http.NewRequest("POST", e.srv.URL+"/v1/ops", bytes.NewBufferString(body))
	req.Header.Set("X-Nexus-Timestamp", ts)
	req.Header.Set("X-Nexus-Actor", testActor)
	req.Header.Set("X-Nexus-Signature", base64.StdEncoding.EncodeToString(ed25519.Sign(e.priv, msg)))
	if ml != nil {
		s, err := pqsig.Sign(ml, msg)
		if err != nil {
			e.t.Fatal(err)
		}
		req.Header.Set("X-Nexus-Signature-PQ", base64.StdEncoding.EncodeToString(s))
	}
	if pqOverride != "" {
		req.Header.Set("X-Nexus-Signature-PQ", pqOverride)
	}
	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		e.t.Fatal(err)
	}
	defer resp.Body.Close()
	var r reply
	_ = json.NewDecoder(resp.Body).Decode(&r)
	r.Status = resp.StatusCode
	return r
}

// HP-08/P7: once trusted-keys.pem holds an ML-DSA-65 key, a request needs both signatures; stripping the PQ header is a refusal.
func TestRequestSigningHybrid(t *testing.T) {
	mk, ml := mlPair(t)
	_, otherML := mlPair(t)
	e := newEnvIn(t, t.TempDir(), Options{PQKeys: []pubkey.Key{mk}})
	if r := e.postPQ(ml, ""); !r.OK {
		t.Fatalf("both signatures: %d %s", r.Status, r.Error.Code)
	}
	for name, c := range map[string]struct {
		ml       *mldsa.PrivateKey
		override string
	}{
		"PQ header stripped": {nil, ""},
		"PQ of another key":  {otherML, ""},
		"PQ not base64":      {nil, "%%%"},
		"PQ truncated":       {nil, base64.StdEncoding.EncodeToString(make([]byte, 100))},
	} {
		if r := e.postPQ(c.ml, c.override); r.OK || r.Error.Code != ops.CodeInvalidSignature {
			t.Errorf("%s: %d %s", name, r.Status, r.Error.Code)
		}
	}
	// a classical set accepts the hybrid sender (rollout order: control plane first, then the key file)
	c := newEnv(t)
	if r := c.postPQ(ml, ""); !r.OK {
		t.Fatalf("classical set with PQ header: %d %s", r.Status, r.Error.Code)
	}
}

func TestParseKeySet(t *testing.T) {
	a, _, _ := ed25519.GenerateKey(rand.Reader)
	mk, _ := mlPair(t)
	ed, pq, err := ParseKeySet([]byte(pemOf(t, a) + string(mk.PEM())))
	if err != nil || len(ed) != 1 || len(pq) != 1 {
		t.Fatalf("mixed set: %v", err)
	}
	if _, _, err := ParseKeySet(mk.PEM()); err == nil {
		t.Fatal("set without Ed25519 accepted")
	}
	if _, err := ParseKeys([]byte(pemOf(t, a) + string(mk.PEM()))); err == nil {
		t.Fatal("Ed25519-only parser must refuse a file with an ML-DSA key (fail closed for old callers)")
	}
}

// host.keys.rotate with ML-DSA-65: add works, the file holds both kinds, the last ML-DSA key cannot be removed (no downgrade), and an
// ML-DSA key can be exchanged in one call.
func TestRotateKeysHybrid(t *testing.T) {
	a, _, _ := ed25519.GenerateKey(rand.Reader)
	m1, _ := mlPair(t)
	m2, _ := mlPair(t)
	path := filepath.Join(t.TempDir(), "trusted-keys.pem")
	h := &Handler{opt: Options{TrustedKeysPath: path}, keys: []ed25519.PublicKey{a}}
	h.verifier = VerifierOf(h.keys, nil)
	ctx := context.Background()
	if _, err := h.rotateKeys(ctx, ops.HostKeysRotateArgs{Add: []string{string(m1.PEM())}}); err != nil {
		t.Fatal(err)
	}
	if !h.verifier.RequiresPQ() {
		t.Fatal("verifier not switched to hybrid")
	}
	raw, _ := os.ReadFile(path)
	if ed, pq, err := ParseKeySet(raw); err != nil || len(ed) != 1 || len(pq) != 1 {
		t.Fatalf("file after add: %v", err)
	}
	if _, err := h.rotateKeys(ctx, ops.HostKeysRotateArgs{Remove: []string{string(m1.PEM())}}); err == nil {
		t.Fatal("last ML-DSA key removed (downgrade)")
	}
	if _, err := h.rotateKeys(ctx, ops.HostKeysRotateArgs{Add: []string{string(m2.PEM())}, Remove: []string{string(m1.PEM())}}); err != nil {
		t.Fatalf("exchange: %v", err)
	}
	if _, err := h.rotateKeys(ctx, ops.HostKeysRotateArgs{Remove: []string{pemOf(t, a)}}); err == nil {
		t.Fatal("last Ed25519 key removed")
	}
	if len(h.pq) != 1 || !h.pq[0].Equal(m2) {
		t.Fatal("ML-DSA key not exchanged")
	}
}
