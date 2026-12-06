package api

import (
	"context"
	"crypto/ed25519"
	"crypto/rand"
	"crypto/x509"
	"encoding/json"
	"encoding/pem"
	"net/netip"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/admitted"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pubkey"
)

func workerKeyPEM(t *testing.T) (string, string) {
	t.Helper()
	pub, _, _ := ed25519.GenerateKey(rand.Reader)
	der, _ := x509.MarshalPKIXPublicKey(pub)
	p := string(pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: der}))
	k, err := pubkey.ParseOne([]byte(p), pubkey.Ed25519)
	if err != nil {
		t.Fatal(err)
	}
	return p, pubkey.Hex(pubkey.SetFingerprint([]pubkey.Key{k}))
}

type admitEnv struct {
	*approvalEnv
	store *admitted.Store
	fw    int
}

func newAdmitEnv(t *testing.T) *admitEnv {
	t.Helper()
	dir := t.TempDir()
	ae := &admitEnv{store: &admitted.Store{Dir: filepath.Join(dir, "relay"), Bridge: netip.MustParsePrefix("10.77.0.0/24")}}
	e := newEnvIn(t, dir, Options{Admitted: ae.store, AdmittedChanged: func(context.Context) error { ae.fw++; return nil }})
	k := newPasskey(true)
	k.register(t, dir)
	ae.approvalEnv = &approvalEnv{env: e, key: k}
	return ae
}

func jstr(s string) string { b, _ := json.Marshal(s); return string(b) }

// T-MN-7: node.admit needs the second signature for exactly this node, fingerprint and address; node.revoke does not.
func TestNodeAdmitRevokeAndSecondSignature(t *testing.T) {
	a := newAdmitEnv(t)
	keyPEM, fp := workerKeyPEM(t)
	args := `{"nodeId":"node_w1","address":"203.0.113.7:7701","fingerprint":"` + fp + `","keys":[` + jstr(keyPEM) + `]}`
	target := "node/node_w1/" + fp + "/203.0.113.7:7701"

	if r := a.call("node.admit", args); r.Status != 403 || r.Error.Code != "approval.required" {
		t.Fatalf("without the second signature: %+v", r)
	}
	if l, _ := a.store.Admitted(); len(l) != 0 {
		t.Fatal("admitted without the second signature")
	}
	for name, tg := range map[string]string{
		"other node":        "node/node_w2/" + fp + "/203.0.113.7:7701",
		"other fingerprint": "node/node_w1/" + strings.Repeat("0", 64) + "/203.0.113.7:7701",
		"other address":     "node/node_w1/" + fp + "/203.0.113.8:7701",
	} {
		if r := a.callA("node.admit", args, a.valid("node.admit", tg)); r.OK || r.Error.Code != "approval.invalid" {
			t.Fatalf("%s: %+v", name, r)
		}
	}
	// the fingerprint in the arguments must be the one of the keys, even with a valid signature for it
	bad := strings.Repeat("a", 64)
	badArgs := `{"nodeId":"node_w1","address":"203.0.113.7:7701","fingerprint":"` + bad + `","keys":[` + jstr(keyPEM) + `]}`
	if r := a.callA("node.admit", badArgs, a.valid("node.admit", "node/node_w1/"+bad+"/203.0.113.7:7701")); r.OK || r.Error.Code != "args.invalid" {
		t.Fatalf("fingerprint of other keys: %+v", r)
	}
	// an address inside the cell bridge is never admitted
	brArgs := `{"nodeId":"node_w1","address":"10.77.0.2:7701","fingerprint":"` + fp + `","keys":[` + jstr(keyPEM) + `]}`
	if r := a.callA("node.admit", brArgs, a.valid("node.admit", "node/node_w1/"+fp+"/10.77.0.2:7701")); r.OK {
		t.Fatalf("bridge address admitted: %+v", r)
	}
	if l, _ := a.store.Admitted(); len(l) != 0 {
		t.Fatal("a refused admission left an entry")
	}

	r := a.callA("node.admit", args, a.valid("node.admit", target))
	if !r.OK || r.Event.Metadata["approver"] != "Alice" || a.fw == 0 {
		t.Fatalf("admit: %+v (firewall updates %d)", r, a.fw)
	}
	raw, _ := os.ReadFile(filepath.Join(a.dir, "relay", admitted.AdmittedFile))
	if !strings.Contains(string(raw), "node_w1") {
		t.Fatalf("list: %s", raw)
	}
	var lst struct{ Nodes []ops.AdmittedNode }
	json.Unmarshal(a.must("node.admitted.list", `null`).Result, &lst)
	if len(lst.Nodes) != 1 || lst.Nodes[0].Fingerprint != fp || lst.Nodes[0].Address != "203.0.113.7:7701" {
		t.Fatalf("list op: %+v", lst)
	}

	before := a.fw
	rv := a.call("node.revoke", `{"nodeId":"node_w1"}`) // no second signature
	if !rv.OK || a.fw != before+1 {
		t.Fatalf("revoke: %+v", rv)
	}
	if l, _ := a.store.Admitted(); len(l) != 0 {
		t.Fatal("revoked node is still listed")
	}
	if rv := a.call("node.revoke", `{"nodeId":"node_w1"}`); !rv.OK { // idempotent
		t.Fatalf("second revoke: %+v", rv)
	}
}

func TestNodeJoinExpect(t *testing.T) {
	a := newAdmitEnv(t)
	r := a.call("node.join.expect", `{"nodeId":"node_w1","address":"203.0.113.7:7701","ttlSeconds":900}`)
	if !r.OK {
		t.Fatalf("%+v", r)
	}
	if j, _ := a.store.Active(); len(j) != 1 || j[0].Address != "203.0.113.7:7701" {
		t.Fatalf("joining: %+v", j)
	}
	for _, bad := range []string{
		`{"nodeId":"node_w1","address":"203.0.113.7:7702","ttlSeconds":900}`,
		`{"nodeId":"node_w1","address":"example.com:7701","ttlSeconds":900}`,
		`{"nodeId":"node_w1","address":"127.0.0.1:7701","ttlSeconds":900}`,
		`{"nodeId":"node_w1","address":"10.77.0.2:7701","ttlSeconds":900}`,
		`{"nodeId":"node_w1","address":"203.0.113.7:7701","ttlSeconds":10}`,
		`{"nodeId":"node_w1","address":"203.0.113.7:7701","ttlSeconds":900,"x":1}`,
	} {
		if r := a.call("node.join.expect", bad); r.OK {
			t.Errorf("accepted %s", bad)
		}
	}
	a.call("node.revoke", `{"nodeId":"node_w1"}`)
	if j, _ := a.store.Active(); len(j) != 0 {
		t.Fatal("revoke must drop the first-contact target")
	}
}

// A worker (and a main server without the list) never answers these operations.
func TestAdmissionOnlyOnTheMainServer(t *testing.T) {
	e := newEnv(t) // no list configured
	if r := e.call("node.admitted.list", `null`); r.OK || r.Status != 500 {
		t.Fatalf("%+v", r)
	}
	if !ops.MainOnly("node.join.expect") || !ops.MainOnly("node.admitted.list") || !ops.MainOnly("node.admit") || !ops.MainOnly("node.revoke") {
		t.Fatal("admission ops must be refused on a worker")
	}
	_ = time.Now
}
