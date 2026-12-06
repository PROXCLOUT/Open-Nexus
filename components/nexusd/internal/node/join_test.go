package node

import (
	"crypto/ed25519"
	"crypto/rand"
	"crypto/x509"
	"encoding/base64"
	"encoding/json"
	"encoding/pem"
	"net/netip"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

func spkiPEM(t testing.TB) string {
	t.Helper()
	pub, _, _ := ed25519.GenerateKey(rand.Reader)
	der, err := x509.MarshalPKIXPublicKey(pub)
	if err != nil {
		t.Fatal(err)
	}
	return string(pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: der}))
}

func newToken() string {
	b := make([]byte, 32)
	rand.Read(b)
	return base64.RawURLEncoding.EncodeToString(b)
}

func goodFile(t testing.TB, now time.Time) File {
	return File{
		V: 1, NodeID: "01JXXXXXXXXXXXXXXXXXXXXXXX", Name: "worker-1", Roles: []string{"web"}, Address: "203.0.113.7:7701",
		Token: newToken(), ExpiresAt: now.Add(15 * time.Minute).UTC().Format(time.RFC3339),
		ControlPlaneKeys: []string{spkiPEM(t)}, RelayKeys: []string{spkiPEM(t)}, PanelAddresses: []string{"198.51.100.1"},
	}
}

func encode(f File) string {
	js, _ := json.Marshal(f)
	return FilePrefix + base64.RawURLEncoding.EncodeToString(js)
}

type env struct {
	t                     *testing.T
	dir, file, keys, peer string
	now                   time.Time
}

func newEnv(t *testing.T) *env {
	d := t.TempDir()
	return &env{t: t, dir: filepath.Join(d, "state"), file: filepath.Join(d, "join"), keys: filepath.Join(d, "etc", "trusted-keys.pem"), peer: filepath.Join(d, "state", "peer-tls.pem"), now: time.Now()}
}

func (e *env) write(content string, mode os.FileMode) {
	if err := os.WriteFile(e.file, []byte(content), mode); err != nil {
		e.t.Fatal(err)
	}
	os.Chmod(e.file, mode)
}

func (e *env) apply() (*Result, error) {
	return Apply(ApplyOptions{File: e.file, StateDir: e.dir, TrustedKeys: e.keys, PeerTLS: e.peer, Now: func() time.Time { return e.now }})
}

// nothingWritten: a refused join file leaves no trace (not even the identity).
func (e *env) nothingWritten() {
	e.t.Helper()
	for _, p := range []string{e.dir, e.keys, e.peer} {
		if _, err := os.Stat(p); !os.IsNotExist(err) {
			e.t.Errorf("%s was written", p)
		}
	}
}

// T-MN-3: expired, damaged, wrong version, address in the bridge network, second application; nothing is written.
func TestJoinFileIsCheckedStrictlyAndNothingIsWrittenOnRefusal(t *testing.T) {
	now := time.Now()
	mod := func(f func(*File)) string {
		g := goodFile(t, now)
		f(&g)
		return encode(g)
	}
	good := encode(goodFile(t, now))
	cases := map[string]string{
		"expired":                         mod(func(f *File) { f.ExpiresAt = now.Add(-time.Minute).UTC().Format(time.RFC3339) }),
		"valid for too long":              mod(func(f *File) { f.ExpiresAt = now.Add(3 * time.Hour).UTC().Format(time.RFC3339) }),
		"not UTC":                         mod(func(f *File) { f.ExpiresAt = now.Add(time.Hour).In(time.FixedZone("x", 3600)).Format(time.RFC3339) }),
		"damaged: cut off":                good[:len(good)-12],
		"damaged: not base64":             FilePrefix + "!!!!",
		"damaged: one character changed":  good[:20] + "~" + good[21:],
		"another version in the prefix":   strings.Replace(good, "nxjoin1.", "nxjoin2.", 1),
		"another version in the content":  mod(func(f *File) { f.V = 2 }),
		"no prefix":                       strings.TrimPrefix(good, FilePrefix),
		"two lines":                       good + "\n" + good,
		"empty":                           "",
		"address in the cell bridge":      mod(func(f *File) { f.Address = "10.77.0.2:7701" }),
		"address is the edge cell":        mod(func(f *File) { f.Address = "10.77.0.2:7701" }),
		"address loopback":                mod(func(f *File) { f.Address = "127.0.0.1:7701" }),
		"address link-local":              mod(func(f *File) { f.Address = "169.254.1.1:7701" }),
		"address IPv6 loopback":           mod(func(f *File) { f.Address = "[::1]:7701" }),
		"address unspecified":             mod(func(f *File) { f.Address = "0.0.0.0:7701" }),
		"address is a name":               mod(func(f *File) { f.Address = "worker.example.org:7701" }),
		"address IPv4-mapped":             mod(func(f *File) { f.Address = "[::ffff:10.77.0.9]:7701" }),
		"address with another port":       mod(func(f *File) { f.Address = "203.0.113.7:22" }),
		"address without port":            mod(func(f *File) { f.Address = "203.0.113.7" }),
		"role mail on a worker":           mod(func(f *File) { f.Roles = []string{"mail"} }),
		"no role":                         mod(func(f *File) { f.Roles = nil }),
		"role twice":                      mod(func(f *File) { f.Roles = []string{"web", "web"} }),
		"short token":                     mod(func(f *File) { f.Token = "abc" }),
		"no token (already applied)":      mod(func(f *File) { f.Token = "" }),
		"no control plane key":            mod(func(f *File) { f.ControlPlaneKeys = nil }),
		"damaged control plane key":       mod(func(f *File) { f.ControlPlaneKeys = []string{f.ControlPlaneKeys[0] + "x"} }),
		"two blocks in one entry":         mod(func(f *File) { f.RelayKeys = []string{f.RelayKeys[0] + f.RelayKeys[0]} }),
		"the same key twice":              mod(func(f *File) { f.RelayKeys = []string{f.RelayKeys[0], f.RelayKeys[0]} }),
		"signing key reused as transport": mod(func(f *File) { f.RelayKeys = f.ControlPlaneKeys }),
		"no panel address":                mod(func(f *File) { f.PanelAddresses = nil }),
		"panel address with a port":       mod(func(f *File) { f.PanelAddresses = []string{"198.51.100.1:443"} }),
		"panel address is the worker":     mod(func(f *File) { f.PanelAddresses = []string{"203.0.113.7"} }),
		"bad node id":                     mod(func(f *File) { f.NodeID = "../x" }),
		"bad name":                        mod(func(f *File) { f.Name = "x\ny" }),
		"unknown field": func() string {
			js, _ := json.Marshal(map[string]any{"v": 1, "extra": true})
			return FilePrefix + base64.RawURLEncoding.EncodeToString(js)
		}(),
		"trailing data after the JSON": func() string {
			js, _ := json.Marshal(goodFile(t, now))
			return FilePrefix + base64.RawURLEncoding.EncodeToString(append(js, []byte(` {"v":1}`)...))
		}(),
		"padding in the base64": good + "=",
	}
	for name, content := range cases {
		t.Run(name, func(t *testing.T) {
			e := newEnv(t)
			e.now = now
			e.write(content, 0o600)
			if _, err := e.apply(); err == nil {
				t.Fatal("the file was accepted")
			}
			e.nothingWritten()
		})
	}
}

func TestJoinFileMustBeAPrivateRegularFile(t *testing.T) {
	e := newEnv(t)
	e.write(encode(goodFile(t, e.now)), 0o644)
	if _, err := e.apply(); err == nil || !strings.Contains(err.Error(), "0600") {
		t.Fatalf("a world-readable join file must be refused: %v", err)
	}
	e.nothingWritten()
	link := filepath.Join(filepath.Dir(e.file), "link")
	e.write(encode(goodFile(t, e.now)), 0o600)
	os.Symlink(e.file, link)
	e.file = link
	if _, err := e.apply(); err == nil {
		t.Fatal("a symlink must be refused")
	}
	e.nothingWritten()
	if _, err := Apply(ApplyOptions{File: filepath.Join(t.TempDir(), "missing"), StateDir: e.dir, TrustedKeys: e.keys}); err == nil {
		t.Fatal("missing file")
	}
}

func TestJoinAppliesOnceAndRemovesTheToken(t *testing.T) {
	e := newEnv(t)
	f := goodFile(t, e.now)
	e.write(encode(f), 0o600)
	res, err := e.apply()
	if err != nil {
		t.Fatal(err)
	}
	if res.NodeID != f.NodeID || res.Address != "203.0.113.7:7701" || len(res.NodeFingerprint) != 64 || len(res.ControlPlaneFingerprint) != 64 || !res.TokenRemoved {
		t.Fatalf("%+v", res)
	}
	j, _ := LoadJoined(e.dir)
	if j == nil || j.Active || j.NodeID != f.NodeID || j.Address != res.Address || ID(e.dir) != f.NodeID || !j.HasRole("web") {
		t.Fatalf("%+v", j)
	}
	if b, _ := os.ReadFile(e.keys); string(b) != f.ControlPlaneKeys[0] {
		t.Error("trusted-keys.pem does not hold the signing key of the control plane")
	}
	if b, _ := os.ReadFile(e.peer); string(b) != f.RelayKeys[0] {
		t.Error("peer-tls.pem does not hold the transport key of the relay")
	}
	for path, mode := range map[string]os.FileMode{filepath.Join(e.dir, JoinProofFile): 0o600, filepath.Join(e.dir, KeyFile): 0o600} {
		if fi, err := os.Stat(path); err != nil || fi.Mode().Perm() != mode {
			t.Errorf("%s: %v %v", path, fi, err)
		}
	}
	// the token is gone from the file and from every file the node wrote
	after, _ := os.ReadFile(e.file)
	if strings.Contains(string(after), f.Token) || !strings.HasPrefix(string(after), FilePrefix) {
		t.Fatal("the join file still holds the token")
	}
	js, _ := base64.RawURLEncoding.DecodeString(strings.TrimSpace(strings.TrimPrefix(string(after), FilePrefix)))
	if strings.Contains(string(js), f.Token) {
		t.Fatal("the token is still in the file")
	}
	for _, p := range []string{filepath.Join(e.dir, JoinedFile), filepath.Join(e.dir, JoinProofFile)} {
		if b, _ := os.ReadFile(p); strings.Contains(string(b), f.Token) {
			t.Errorf("%s holds the token itself, not only the check value", p)
		}
	}
	// second application: the stripped file, and the original file, change nothing
	before, _ := os.ReadFile(filepath.Join(e.dir, JoinedFile))
	if _, err := e.apply(); err == nil {
		t.Fatal("the stripped file was applied again")
	}
	e.write(encode(f), 0o600)
	if _, err := e.apply(); err == nil || !strings.Contains(err.Error(), "already joined") {
		t.Fatalf("a second application must be refused: %v", err)
	}
	if now, _ := os.ReadFile(filepath.Join(e.dir, JoinedFile)); string(now) != string(before) {
		t.Fatal("the join state changed")
	}
}

func TestJoinNeverOverwritesOtherKeyFiles(t *testing.T) {
	e := newEnv(t)
	os.MkdirAll(filepath.Dir(e.keys), 0o755)
	os.WriteFile(e.keys, []byte(spkiPEM(t)), 0o644) // a standalone node's own trusted key
	e.write(encode(goodFile(t, e.now)), 0o600)
	if _, err := e.apply(); err == nil || !strings.Contains(err.Error(), "differs") {
		t.Fatalf("an existing different trusted-keys.pem must not be replaced silently: %v", err)
	}
	if _, err := os.Stat(filepath.Join(e.dir, JoinedFile)); !os.IsNotExist(err) {
		t.Fatal("joined despite the refusal")
	}
}

// T-MN-3: join makes no network connection - the package that does it imports no network package.
func TestJoinMakesNoNetworkConnection(t *testing.T) {
	for _, f := range []string{"join.go", "node.go"} {
		src, err := os.ReadFile(f)
		if err != nil {
			t.Fatal(err)
		}
		for _, bad := range []string{`"net"`, `"net/http"`, `"net/url"`, `"net/rpc"`} {
			if strings.Contains(string(src), "\t"+bad+"\n") {
				t.Errorf("%s imports %s", f, bad)
			}
		}
	}
}

func TestWorkerAddress(t *testing.T) {
	for _, ok := range []string{"203.0.113.7:7701", "[2001:db8::7]:7701", "10.78.0.2:7701", "192.168.1.5:7701"} {
		if _, err := ParseWorkerAddress(ok, netip.Prefix{}); err != nil {
			t.Errorf("%s: %v", ok, err)
		}
	}
	custom := netip.MustParsePrefix("192.168.1.0/24")
	if _, err := ParseWorkerAddress("192.168.1.5:7701", custom); err == nil {
		t.Error("a custom bridge subnet must be honoured")
	}
	if _, err := ParseWorkerAddress("10.77.0.1:7701", netip.Prefix{}); err == nil {
		t.Error("the default bridge must be honoured")
	}
}

// T-MN-4 (the part that does not need TLS): the proof, the exporter binding, expiry and the answer limit.
func TestJoinProof(t *testing.T) {
	e := newEnv(t)
	f := goodFile(t, e.now)
	e.write(encode(f), 0o600)
	if _, err := e.apply(); err != nil {
		t.Fatal(err)
	}
	id, _ := EnsureIdentity(e.dir)
	exp1, exp2 := make([]byte, 32), make([]byte, 32)
	rand.Read(exp1)
	rand.Read(exp2)

	proof, err := AnswerJoinProof(e.dir, e.now, exp1, id.SetFP)
	if err != nil {
		t.Fatal(err)
	}
	if !VerifyJoinProof(f.Token, exp1, id.SetFP, proof) {
		t.Fatal("the right proof was refused")
	}
	if VerifyJoinProof(f.Token, exp2, id.SetFP, proof) {
		t.Fatal("a proof from another TLS session (man in the middle) was accepted")
	}
	if VerifyJoinProof(newToken(), exp1, id.SetFP, proof) {
		t.Fatal("a proof under another token was accepted")
	}
	other := id.SetFP
	other[0] ^= 1
	if VerifyJoinProof(f.Token, exp1, other, proof) {
		t.Fatal("the proof does not bind the key set")
	}
	if VerifyJoinProof(f.Token, exp1, id.SetFP, proof[:31]) || VerifyJoinProof(f.Token, exp1, id.SetFP, nil) {
		t.Fatal("a short proof was accepted")
	}
	// the answer limit: answers 2..5 are given, the sixth is refused (and stays refused)
	for i := 2; i <= MaxProofAnswers; i++ {
		if _, err := AnswerJoinProof(e.dir, e.now, exp1, id.SetFP); err != nil {
			t.Fatalf("answer %d: %v", i, err)
		}
	}
	for i := 0; i < 2; i++ {
		if _, err := AnswerJoinProof(e.dir, e.now, exp1, id.SetFP); err == nil {
			t.Fatal("the sixth answer was given")
		}
	}
}

func TestJoinProofExpiresAndEndsWithTheActivation(t *testing.T) {
	e := newEnv(t)
	e.write(encode(goodFile(t, e.now)), 0o600)
	if _, err := e.apply(); err != nil {
		t.Fatal(err)
	}
	id, _ := EnsureIdentity(e.dir)
	exp := make([]byte, 32)
	if _, err := AnswerJoinProof(e.dir, e.now.Add(16*time.Minute), exp, id.SetFP); err == nil {
		t.Fatal("answered after expiry")
	}
	if _, err := AnswerJoinProof(e.dir, e.now.Add(14*time.Minute), exp, id.SetFP); err != nil {
		t.Fatalf("answer before expiry: %v", err)
	}
	if _, err := Activate(e.dir, e.now); err != nil {
		t.Fatal(err)
	}
	if _, err := AnswerJoinProof(e.dir, e.now, exp, id.SetFP); err == nil {
		t.Fatal("answered after activation")
	}
	if _, err := AnswerJoinProof(t.TempDir(), e.now, exp, id.SetFP); err == nil {
		t.Fatal("answered on a node that never joined")
	}
}
