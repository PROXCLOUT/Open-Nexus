package api

import (
	"crypto/ecdsa"
	"crypto/ed25519"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/sha256"
	"crypto/x509"
	"encoding/base64"
	"encoding/binary"
	"encoding/json"
	"encoding/pem"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/approval"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

const (
	testRP     = "panel.example.com"
	testOrigin = "https://panel.example.com"
)

// passkey is a software WebAuthn authenticator for tests.
type passkey struct {
	ec    *ecdsa.PrivateKey
	ed    ed25519.PrivateKey
	cred  string
	count uint32
}

func newPasskey(ed bool) *passkey {
	id := make([]byte, 16)
	rand.Read(id)
	p := &passkey{cred: base64.RawURLEncoding.EncodeToString(id)}
	if ed {
		_, p.ed, _ = ed25519.GenerateKey(rand.Reader)
	} else {
		p.ec, _ = ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	}
	return p
}

func (p *passkey) pubPEM() string {
	var pub any
	if p.ed != nil {
		pub = p.ed.Public()
	} else {
		pub = &p.ec.PublicKey
	}
	der, _ := x509.MarshalPKIXPublicKey(pub)
	return string(pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: der}))
}

func (p *passkey) register(t *testing.T, dir string) {
	t.Helper()
	err := approval.Store{Path: filepath.Join(dir, "approvers.json")}.Add(approval.Approver{
		Name: "Alice", CredentialID: p.cred, PublicKey: p.pubPEM(), RPID: testRP, Origin: testOrigin})
	if err != nil {
		t.Fatal(err)
	}
}

// asrt describes one assertion; zero values mean "correct".
type asrt struct {
	op, target  string
	node        string // "" = this node ("node_unknown" in tests)
	notAfter    time.Time
	envNotAfter time.Time // envelope value differing from the signed one
	nonce       string
	flags       byte   // 0 = UP|UV
	rp, origin  string // "" = registered ones
	typ         string // "" = webauthn.get
	challenge   string // "" = computed
	count       *uint32
	signWith    *passkey // sign with another key
	envType     string
	crossOrigin bool
	targets     []string // batch approval over this set (challenge target = approval.BatchTarget)
}

func (p *passkey) assertion(a asrt) string {
	if a.nonce == "" {
		n := make([]byte, 16)
		rand.Read(n)
		a.nonce = base64.RawURLEncoding.EncodeToString(n)
	}
	if a.flags == 0 {
		a.flags = 0x05
	}
	if a.rp == "" {
		a.rp = testRP
	}
	if a.origin == "" {
		a.origin = testOrigin
	}
	if a.typ == "" {
		a.typ = "webauthn.get"
	}
	if a.node == "" {
		a.node = "node_unknown"
	}
	signedTarget := a.target
	if len(a.targets) > 0 {
		signedTarget = approval.BatchTarget(a.targets)
	}
	if a.challenge == "" {
		a.challenge = approval.Challenge(a.op, a.node, signedTarget, a.nonce, a.notAfter.UTC().Format(time.RFC3339))
	}
	if a.envType == "" {
		a.envType = "webauthn"
	}
	cd := map[string]any{"type": a.typ, "challenge": a.challenge, "origin": a.origin}
	if a.crossOrigin {
		cd["crossOrigin"] = true
	}
	cdj, _ := json.Marshal(cd)
	rp := sha256.Sum256([]byte(a.rp))
	cnt := p.count + 1
	if a.count != nil {
		cnt = *a.count
	}
	p.count = cnt
	ad := append(rp[:], a.flags, 0, 0, 0, 0)
	binary.BigEndian.PutUint32(ad[33:], cnt)
	h := sha256.Sum256(cdj)
	msg := append(append([]byte{}, ad...), h[:]...)
	signer := p
	if a.signWith != nil {
		signer = a.signWith
	}
	var sig []byte
	if signer.ed != nil {
		sig = ed25519.Sign(signer.ed, msg)
	} else {
		d := sha256.Sum256(msg)
		sig, _ = ecdsa.SignASN1(rand.Reader, signer.ec, d[:])
	}
	envNotAfter := a.notAfter
	if !a.envNotAfter.IsZero() {
		envNotAfter = a.envNotAfter // simulates a relay that rewrites the envelope after signing
	}
	b := base64.RawURLEncoding.EncodeToString
	env := map[string]any{
		"type": a.envType, "credentialId": p.cred, "clientDataJSON": b(cdj), "authenticatorData": b(ad), "signature": b(sig),
		"nonce": a.nonce, "notAfter": envNotAfter.UTC().Format(time.RFC3339),
	}
	if len(a.targets) > 0 {
		env["targets"] = a.targets
	}
	out, _ := json.Marshal(env)
	return string(out)
}

// approvalEnv has a node with a cell that is pending deletion past its grace
// period, a registered approver and a snapshot to delete.
type approvalEnv struct {
	*env
	key *passkey
}

func newApprovalEnv(t *testing.T, ed bool) *approvalEnv {
	t.Helper()
	e := newEnv(t)
	k := newPasskey(ed)
	k.register(t, e.dir)
	e.must("cell.create", `{"name":"@cellA","isolation":"standard","limits":{"cpu":1,"memoryMB":512,"diskGB":5}}`)
	return &approvalEnv{env: e, key: k}
}

func (a *approvalEnv) valid(op, target string) string {
	return a.key.assertion(asrt{op: op, target: target, notAfter: a.now.Add(5 * time.Minute)})
}

func (a *approvalEnv) snapshot() string {
	var s struct{ ID string }
	json.Unmarshal(a.must("snapshot.create", `{"cell":"@cellA","label":"x","quiesce":false}`).Result, &s)
	return s.ID
}

func TestApprovalValidAndRequired(t *testing.T) {
	for _, ed := range []bool{false, true} {
		a := newApprovalEnv(t, ed)
		id := a.snapshot()
		args := `{"cell":"@cellA","id":"` + id + `"}`
		target := names.Replace("@cellA/" + id)
		if r := a.call("snapshot.delete", args); r.Status != 403 || r.Error.Code != "approval.required" || r.Event.Result != "denied" {
			t.Fatalf("ed=%v missing approval: %+v", ed, r)
		}
		if r := a.callA("snapshot.delete", args, "null"); r.Error.Code != "approval.required" {
			t.Fatalf("explicit null: %+v", r)
		}
		r := a.callA("snapshot.delete", args, a.valid("snapshot.delete", target))
		if !r.OK || r.Event.Result != "success" || r.Event.Metadata["approver"] != "Alice" || r.Event.Metadata["credential_id"] != a.key.cred {
			t.Fatalf("ed=%v valid approval: %+v %+v", ed, r, r.Event)
		}
	}
}

func TestApprovalRejections(t *testing.T) {
	a := newApprovalEnv(t, false)
	id := a.snapshot()
	args := `{"cell":"@cellA","id":"` + id + `"}`
	target := names.Replace("@cellA/" + id)
	na := a.now.Add(5 * time.Minute)
	other := newPasskey(false) // not registered
	cases := []struct {
		name string
		env  string
		code string
	}{
		{"unknown credential", other.assertion(asrt{op: "snapshot.delete", target: target, notAfter: na}), "approval.unknown_credential"},
		{"signed by another key", a.key.assertion(asrt{op: "snapshot.delete", target: target, notAfter: na, signWith: other}), "approval.invalid"},
		{"expired", a.key.assertion(asrt{op: "snapshot.delete", target: target, notAfter: a.now.Add(-time.Second)}), "approval.invalid"},
		{"more than 10 minutes", a.key.assertion(asrt{op: "snapshot.delete", target: target, notAfter: a.now.Add(11 * time.Minute)}), "approval.invalid"},
		{"other target (wrong body)", a.key.assertion(asrt{op: "snapshot.delete", target: "c-01h00000000000000000000002/" + id, notAfter: na}), "approval.invalid"},
		{"notAfter extended after signing", a.key.assertion(asrt{op: "snapshot.delete", target: target, notAfter: na, envNotAfter: na.Add(4 * time.Minute)}), "approval.invalid"},
		{"approval made for another node (B-05)", a.key.assertion(asrt{op: "snapshot.delete", node: "node_0123456789abcdef", target: target, notAfter: na}), "approval.invalid"},
		{"cross-origin assertion", a.key.assertion(asrt{op: "snapshot.delete", target: target, notAfter: na, crossOrigin: true}), "approval.invalid"},
		{"other op", a.key.assertion(asrt{op: "cell.purge", target: target, notAfter: na}), "approval.invalid"},
		{"foreign challenge", a.key.assertion(asrt{op: "snapshot.delete", target: target, notAfter: na, challenge: "AAAA"}), "approval.invalid"},
		{"wrong rp id", a.key.assertion(asrt{op: "snapshot.delete", target: target, notAfter: na, rp: "evil.example.com"}), "approval.invalid"},
		{"wrong origin", a.key.assertion(asrt{op: "snapshot.delete", target: target, notAfter: na, origin: "https://evil.example.com"}), "approval.invalid"},
		{"no user presence", a.key.assertion(asrt{op: "snapshot.delete", target: target, notAfter: na, flags: 0x04}), "approval.invalid"},
		{"no user verification", a.key.assertion(asrt{op: "snapshot.delete", target: target, notAfter: na, flags: 0x01}), "approval.invalid"},
		{"wrong clientData type", a.key.assertion(asrt{op: "snapshot.delete", target: target, notAfter: na, typ: "webauthn.create"}), "approval.invalid"},
		{"wrong envelope type", a.key.assertion(asrt{op: "snapshot.delete", target: target, notAfter: na, envType: "totp"}), "approval.invalid"},
		{"short nonce", a.key.assertion(asrt{op: "snapshot.delete", target: target, notAfter: na, nonce: "abc"}), "approval.invalid"},
		{"garbage", `{"type":"webauthn","credentialId":"` + a.key.cred + `","clientDataJSON":"!!","authenticatorData":"!!","signature":"!!","nonce":"aaaaaaaaaaaaaaaaaaaa","notAfter":"` + na.Format(time.RFC3339) + `"}`, "approval.invalid"},
	}
	for _, c := range cases {
		r := a.callA("snapshot.delete", args, c.env)
		if r.Status != 403 || r.Error.Code != c.code || r.Event.Result != "denied" || r.Event.Severity != "warning" {
			t.Errorf("%s: %+v", c.name, r)
		}
	}
	// none of the denials deleted the snapshot
	var l struct{ Snapshots []struct{ ID string } }
	json.Unmarshal(a.must("snapshot.list", `{"cell":"@cellA"}`).Result, &l)
	if len(l.Snapshots) != 1 {
		t.Fatalf("snapshot gone: %+v", l)
	}
}

func TestApprovalNonceReplayAndSignCount(t *testing.T) {
	a := newApprovalEnv(t, false)
	id1, id2 := a.snapshot(), a.snapshot()
	na := a.now.Add(5 * time.Minute)
	t1 := names.Replace("@cellA/" + id1)
	good := a.key.assertion(asrt{op: "snapshot.delete", target: t1, notAfter: na, nonce: "nonce-0123456789abcdef"})
	if r := a.callA("snapshot.delete", `{"cell":"@cellA","id":"`+id1+`"}`, good); !r.OK {
		t.Fatalf("%+v", r)
	}
	// same approval again (new requestId, so not an idempotent replay): nonce is used up
	if r := a.callA("snapshot.delete", `{"cell":"@cellA","id":"`+id1+`"}`, good); r.Error.Code != "approval.invalid" {
		t.Fatalf("replayed approval: %+v", r)
	}
	// a fresh approval for another snapshot, but reusing the nonce
	t2 := names.Replace("@cellA/" + id2)
	reuse := a.key.assertion(asrt{op: "snapshot.delete", target: t2, notAfter: na, nonce: "nonce-0123456789abcdef"})
	if r := a.callA("snapshot.delete", `{"cell":"@cellA","id":"`+id2+`"}`, reuse); r.Error.Code != "approval.invalid" {
		t.Fatalf("nonce reuse: %+v", r)
	}
	// signCount must increase (cloned authenticator)
	low := uint32(1)
	cloned := a.key.assertion(asrt{op: "snapshot.delete", target: t2, notAfter: na, count: &low})
	if r := a.callA("snapshot.delete", `{"cell":"@cellA","id":"`+id2+`"}`, cloned); r.Error.Code != "approval.invalid" {
		t.Fatalf("stale signCount: %+v", r)
	}
	high := uint32(100)
	if r := a.callA("snapshot.delete", `{"cell":"@cellA","id":"`+id2+`"}`, a.key.assertion(asrt{op: "snapshot.delete", target: t2, notAfter: na, count: &high})); !r.OK {
		t.Fatalf("%+v", r)
	}
}

func TestApprovalStateSurvivesRestart(t *testing.T) {
	a := newApprovalEnv(t, false)
	id := a.snapshot()
	target := names.Replace("@cellA/" + id)
	good := a.key.assertion(asrt{op: "snapshot.delete", target: target, notAfter: a.now.Add(5 * time.Minute), nonce: "nonce-persisted-0123456"})
	if r := a.callA("snapshot.delete", `{"cell":"@cellA","id":"`+id+`"}`, good); !r.OK {
		t.Fatalf("%+v", r)
	}
	n := a.env.restart()
	if r := n.callA("snapshot.delete", `{"cell":"@cellA","id":"`+id+`"}`, good); r.Error.Code != "approval.invalid" {
		t.Fatalf("a restart must not reopen a used nonce: %+v", r)
	}
}

func TestSecondSignatureRequiredForAllListedOps(t *testing.T) {
	a := newApprovalEnv(t, false)
	pk := string(mustPEM(t))
	for op, args := range map[string]string{
		"cell.purge":        `{"name":"@cellA"}`,
		"snapshot.delete":   `{"cell":"@cellA","id":"snap-1"}`,
		"node.decommission": `{}`,
		"host.keys.rotate":  `{"add":["` + strings.ReplaceAll(pk, "\n", `\n`) + `"],"remove":[]}`,
	} {
		r := a.call(op, args)
		if r.Status != 403 || r.Error.Code != "approval.required" {
			t.Errorf("%s: %+v", op, r)
		}
	}
	// the control plane alone cannot do these: the node still trusts its key
	if r := a.call("host.info", `null`); !r.OK {
		t.Fatalf("%+v", r)
	}
}

func mustPEM(t *testing.T) []byte {
	t.Helper()
	pub, _, _ := ed25519.GenerateKey(rand.Reader)
	der, _ := x509.MarshalPKIXPublicKey(pub)
	return pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: der})
}

func TestHostKeysRotate(t *testing.T) {
	dir := t.TempDir()
	keysFile := filepath.Join(dir, "trusted-keys.pem")
	e := newEnvIn(t, dir, Options{TrustedKeysPath: keysFile})
	k := newPasskey(false)
	k.register(t, dir)
	newPub, newPriv, _ := ed25519.GenerateKey(rand.Reader)
	newDER, _ := x509.MarshalPKIXPublicKey(newPub)
	newPEM := string(pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: newDER}))
	oldDER, _ := x509.MarshalPKIXPublicKey(e.pub)
	oldPEM := string(pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: oldDER}))
	j := func(s string) string { b, _ := json.Marshal(s); return string(b) }

	add := ops.HostKeysRotateArgs{Add: []string{newPEM}}
	body := `{"add":[` + j(newPEM) + `],"remove":[]}`
	r := e.callA("host.keys.rotate", body, k.assertion(asrt{op: "host.keys.rotate", target: add.RotateTarget(), notAfter: e.now.Add(time.Minute)}))
	if !r.OK {
		t.Fatalf("%+v", r)
	}
	// the new key works, and the keys file was written
	if r := e.post(`{"requestId":"n1","op":"host.info"}`, e.now, newPriv); !r.OK {
		t.Fatalf("new key: %+v", r)
	}
	if data, _ := os.ReadFile(keysFile); strings.Count(string(data), "BEGIN PUBLIC KEY") != 2 {
		t.Fatalf("keys file: %s", data)
	}
	// the approval is bound to the exact key set: another set does not verify
	rm := ops.HostKeysRotateArgs{Remove: []string{oldPEM}}
	bad := e.callA("host.keys.rotate", `{"add":[],"remove":[`+j(oldPEM)+`]}`, k.assertion(asrt{op: "host.keys.rotate", target: add.RotateTarget(), notAfter: e.now.Add(time.Minute)}))
	if bad.Error.Code != "approval.invalid" {
		t.Fatalf("wrong key set: %+v", bad)
	}
	good := e.callA("host.keys.rotate", `{"add":[],"remove":[`+j(oldPEM)+`]}`, k.assertion(asrt{op: "host.keys.rotate", target: rm.RotateTarget(), notAfter: e.now.Add(time.Minute)}))
	if !good.OK {
		t.Fatalf("%+v", good)
	}
	if r := e.post(`{"requestId":"n2","op":"host.info"}`, e.now, e.priv); r.Status != 401 {
		t.Fatalf("removed key must not work: %+v", r)
	}
	// the last key cannot be removed
	last := ops.HostKeysRotateArgs{Remove: []string{newPEM}}
	r = e.postApproved(newPriv, "host.keys.rotate", `{"add":[],"remove":[`+j(newPEM)+`]}`, k.assertion(asrt{op: "host.keys.rotate", target: last.RotateTarget(), notAfter: e.now.Add(time.Minute)}))
	if r.Error.Code != "args.invalid" {
		t.Fatalf("last key: %+v", r)
	}
}

func (e *env) postApproved(key ed25519.PrivateKey, op, args, approval string) reply {
	seq++
	return e.post(`{"requestId":"p`+strconv.Itoa(seq)+`","op":"`+op+`","args":`+args+`,"approval":`+approval+`}`, e.now, key)
}

func TestNodeDecommission(t *testing.T) {
	dir := t.TempDir()
	keysFile := filepath.Join(dir, "trusted-keys.pem")
	os.WriteFile(keysFile, []byte("x"), 0o600)
	called := false
	e := newEnvIn(t, dir, Options{TrustedKeysPath: keysFile, Decommission: func() error { called = true; return nil }})
	k := newPasskey(true)
	k.register(t, dir)
	r := e.callA("node.decommission", `{}`, k.assertion(asrt{op: "node.decommission", target: "node", notAfter: e.now.Add(time.Minute)}))
	if !r.OK || !called {
		t.Fatalf("%+v %v", r, called)
	}
	if _, err := os.Stat(keysFile); err == nil {
		t.Fatal("trusted keys must be removed")
	}
	if r := e.call("host.info", `null`); r.Status != 401 {
		t.Fatalf("a decommissioned node trusts nobody: %+v", r)
	}
}

// T-05 (B-05): the same approval is accepted on the node it was made for and
// refused by another node.
func TestApprovalIsBoundToTheNode(t *testing.T) {
	mk := func(id string) *approvalEnv {
		dir := t.TempDir()
		e := newEnvIn(t, dir, Options{NodeID: func() string { return id }})
		k := newPasskey(false)
		k.register(t, dir)
		e.must("cell.create", `{"name":"@cellA","isolation":"standard","limits":{"cpu":1,"memoryMB":512,"diskGB":5}}`)
		return &approvalEnv{env: e, key: k}
	}
	n1, n2 := mk("node_aaaaaaaaaaaaaaaa"), mk("node_bbbbbbbbbbbbbbbb")
	id1, id2 := n1.snapshot(), n2.snapshot()
	n2.key = n1.key // the same human, registered on both nodes
	n2.key.register(t, n2.dir)
	na := n1.now.Add(5 * time.Minute)
	nonce := "nonce-nodebinding-0123456"
	// same snapshot id in both fakes is not guaranteed; the target is what the approval names
	asr := n1.key.assertion(asrt{op: "snapshot.delete", node: "node_aaaaaaaaaaaaaaaa", target: names.Replace("@cellA/" + id1), notAfter: na, nonce: nonce})
	if r := n2.callA("snapshot.delete", `{"cell":"@cellA","id":"`+id1+`"}`, asr); r.Error.Code != "approval.invalid" {
		t.Fatalf("node 2 must refuse an approval made for node 1: %+v", r)
	}
	if r := n1.callA("snapshot.delete", `{"cell":"@cellA","id":"`+id1+`"}`, asr); !r.OK {
		t.Fatalf("node 1: %+v", r)
	}
	_ = id2
}

// T-04 (B-04, ADR-0017 #1): a credential on the control plane login origin
// (or rpId) is not accepted as approver, neither at registration nor when
// the approvers file was edited by hand.
func TestApproverMustNotShareTheLoginOrigin(t *testing.T) {
	dir := t.TempDir()
	login := []string{testOrigin}
	st := approval.Store{Path: filepath.Join(dir, "approvers.json"), LoginOrigins: login}
	k := newPasskey(false)
	for _, c := range []struct{ origin, rp string }{
		{testOrigin, testRP}, {testOrigin + "/", "other.example.com"}, {"https://approve.example.com", testRP},
		{"https://approve.example.com", "example.com"}, {"https://approve.panel.example.com", "approve.panel.example.com"},
	} {
		err := st.Add(approval.Approver{Name: "A", CredentialID: k.cred, PublicKey: k.pubPEM(), RPID: c.rp, Origin: c.origin})
		if err == nil {
			t.Errorf("%+v must be refused", c)
		}
	}
	if err := st.Add(approval.Approver{Name: "A", CredentialID: k.cred, PublicKey: k.pubPEM(), RPID: "approve.example.org", Origin: "https://approve.example.org"}); err != nil {
		t.Fatalf("a separate origin is fine: %v", err)
	}
	// hand-edited file: approver with the login origin; the assertion is refused
	e := newEnvIn(t, t.TempDir(), Options{LoginOrigins: login})
	k2 := newPasskey(false)
	k2.register(t, e.dir) // plain Store without login origins: the file is edited "by hand"
	e.must("cell.create", `{"name":"@cellA","isolation":"standard","limits":{"cpu":1,"memoryMB":512,"diskGB":5}}`)
	a := &approvalEnv{env: e, key: k2}
	id := a.snapshot()
	r := a.callA("snapshot.delete", `{"cell":"@cellA","id":"`+id+`"}`, a.valid("snapshot.delete", names.Replace("@cellA/"+id)))
	if r.Error.Code != "approval.invalid" {
		t.Fatalf("a login credential must not approve: %+v", r)
	}
}

// T-22 (B-19): a corrupt or unreadable approval state fails closed.
func TestCorruptApprovalStateFailsClosed(t *testing.T) {
	a := newApprovalEnv(t, false)
	id := a.snapshot()
	args := `{"cell":"@cellA","id":"` + id + `"}`
	good := a.valid("snapshot.delete", names.Replace("@cellA/"+id))
	if r := a.callA("snapshot.delete", args, good); !r.OK {
		t.Fatalf("%+v", r)
	}
	state := filepath.Join(a.dir, ApprovalStateFile)
	if err := os.WriteFile(state, []byte("{garbage"), 0o600); err != nil {
		t.Fatal(err)
	}
	id2 := a.snapshot()
	r := a.callA("snapshot.delete", `{"cell":"@cellA","id":"`+id2+`"}`, a.valid("snapshot.delete", names.Replace("@cellA/"+id2)))
	if r.OK || r.Error.Code != "backend.error" || r.Event == nil || r.Event.Severity != "critical" {
		t.Fatalf("corrupt state must fail closed and be critical: %+v", r)
	}
	// the snapshot is still there, and the file was not silently reset
	if data, _ := os.ReadFile(state); string(data) != "{garbage" {
		t.Fatalf("state was rewritten: %s", data)
	}
	// a missing file is a fresh node, not an error
	os.Remove(state)
	if r := a.callA("snapshot.delete", `{"cell":"@cellA","id":"`+id2+`"}`, a.valid("snapshot.delete", names.Replace("@cellA/"+id2))); !r.OK {
		t.Fatalf("missing state = empty: %+v", r)
	}
}
