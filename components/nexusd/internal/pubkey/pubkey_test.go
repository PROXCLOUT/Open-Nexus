package pubkey

import (
	"crypto/ecdsa"
	"crypto/ed25519"
	"crypto/elliptic"
	"crypto/mldsa"
	"crypto/rand"
	"crypto/rsa"
	"crypto/x509"
	"encoding/pem"
	"strings"
	"testing"
)

type fixtures struct {
	ed, ed2, p256, p384, rsa, mldsa65, mldsa44 []byte
}

func spki(t testing.TB, pub any) []byte {
	t.Helper()
	der, err := x509.MarshalPKIXPublicKey(pub)
	if err != nil {
		t.Fatal(err)
	}
	return pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: der})
}

func mk(t testing.TB) fixtures {
	t.Helper()
	var f fixtures
	pub, _, _ := ed25519.GenerateKey(rand.Reader)
	f.ed = spki(t, pub)
	pub2, _, _ := ed25519.GenerateKey(rand.Reader)
	f.ed2 = spki(t, pub2)
	k, _ := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	f.p256 = spki(t, &k.PublicKey)
	k4, _ := ecdsa.GenerateKey(elliptic.P384(), rand.Reader)
	f.p384 = spki(t, &k4.PublicKey)
	r, err := rsa.GenerateKey(rand.Reader, 2048)
	if err != nil {
		t.Fatal(err)
	}
	f.rsa = spki(t, &r.PublicKey)
	m, err := mldsa.GenerateKey(mldsa.MLDSA65())
	if err != nil {
		t.Fatal(err)
	}
	f.mldsa65 = spki(t, m.PublicKey())
	m4, err := mldsa.GenerateKey(mldsa.MLDSA44())
	if err != nil {
		t.Fatal(err)
	}
	f.mldsa44 = spki(t, m4.PublicKey())
	return f
}

func cat(parts ...[]byte) []byte {
	var out []byte
	for _, p := range parts {
		out = append(out, p...)
	}
	return out
}

func TestParseOneTable(t *testing.T) {
	f := mk(t)
	edOnly := []Algorithm{Ed25519}
	approver := []Algorithm{Ed25519, ECDSAP256}
	broken := []byte(strings.Replace(string(f.ed), "\n", "", 1)) // BEGIN line and body glued together: not a block any more
	truncated := f.ed[:len(f.ed)-30]
	foreignType := []byte(strings.ReplaceAll(string(f.ed), "PUBLIC KEY", "PRIVATE KEY"))
	headers := []byte(strings.Replace(string(f.ed), "-----BEGIN PUBLIC KEY-----\n", "-----BEGIN PUBLIC KEY-----\nProc-Type: 4,ENCRYPTED\n\n", 1))
	derTrail := func() []byte {
		blk, _ := pem.Decode(f.ed)
		return pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: append(append([]byte{}, blk.Bytes...), 0)})
	}()
	tests := []struct {
		name  string
		data  []byte
		allow []Algorithm
		alg   Algorithm
		ok    bool
	}{
		{"ed25519", f.ed, edOnly, Ed25519, true},
		{"ed25519 with surrounding white space", cat([]byte("\n \r\n"), f.ed, []byte("\r\n\n")), edOnly, Ed25519, true},
		{"ed25519 with CRLF line ends", []byte(strings.ReplaceAll(string(f.ed), "\n", "\r\n")), edOnly, Ed25519, true},
		{"p256 for an approver", f.p256, approver, ECDSAP256, true},
		{"ed25519 for an approver", f.ed, approver, Ed25519, true},
		{"mldsa65 where it is allowed", f.mldsa65, []Algorithm{Ed25519, MLDSA65}, MLDSA65, true},
		{"p256 where only ed25519 is allowed", f.p256, edOnly, "", false},
		{"ed25519 where only p256 is allowed", f.ed, []Algorithm{ECDSAP256}, "", false},
		{"mldsa65 where it is not named", f.mldsa65, approver, "", false},
		{"mldsa44 is never accepted", f.mldsa44, []Algorithm{Ed25519, ECDSAP256, MLDSA65}, "", false},
		{"p384", f.p384, approver, "", false},
		{"rsa", f.rsa, approver, "", false},
		{"no algorithm named", f.ed, nil, "", false},
		{"empty", nil, edOnly, "", false},
		{"only white space", []byte(" \n\n"), edOnly, "", false},
		{"two blocks", cat(f.ed, f.ed2), edOnly, "", false},
		{"the same block twice is still two blocks", cat(f.ed, f.ed), edOnly, "", false},
		{"text before the block", cat([]byte("# the key\n"), f.ed), edOnly, "", false},
		{"text after the block", cat(f.ed, []byte("trailing\n")), edOnly, "", false},
		{"NUL after the block", cat(f.ed, []byte{0}), edOnly, "", false},
		{"truncated block", truncated, edOnly, "", false},
		{"damaged block", broken, edOnly, "", false},
		{"foreign block type", foreignType, edOnly, "", false},
		{"pem headers", headers, edOnly, "", false},
		{"trailing data inside the DER", derTrail, edOnly, "", false},
		{"not base64", []byte("-----BEGIN PUBLIC KEY-----\n!!!!\n-----END PUBLIC KEY-----\n"), edOnly, "", false},
		{"empty block", []byte("-----BEGIN PUBLIC KEY-----\n-----END PUBLIC KEY-----\n"), edOnly, "", false},
		{"raw DER bytes", []byte{0x30, 0x2a, 0x30, 0x05}, edOnly, "", false},
		{"too large", []byte(strings.Repeat(" ", MaxBytes+1)), edOnly, "", false},
	}
	for _, tc := range tests {
		t.Run(tc.name, func(t *testing.T) {
			k, err := ParseOne(tc.data, tc.allow...)
			if tc.ok != (err == nil) {
				t.Fatalf("ok=%v, err=%v", tc.ok, err)
			}
			if tc.ok && k.Algorithm != tc.alg {
				t.Fatalf("algorithm %s, want %s", k.Algorithm, tc.alg)
			}
		})
	}
}

func TestParseManyAllOrNothing(t *testing.T) {
	f := mk(t)
	keys, err := ParseMany(cat(f.ed, []byte("\n"), f.ed2), Ed25519)
	if err != nil || len(keys) != 2 {
		t.Fatalf("two good blocks: %v %d", err, len(keys))
	}
	if dup, err := ParseMany(cat(f.ed, f.ed), Ed25519); err != nil || len(dup) != 1 {
		t.Fatalf("a key listed twice is one key: %v %d", err, len(dup))
	}
	// HP-23: a damaged second block used to lose that key silently; now the whole file is refused
	for name, data := range map[string][]byte{
		"truncated second block": cat(f.ed, f.ed2[:len(f.ed2)-25]),
		"junk between blocks":    cat(f.ed, []byte("junk\n"), f.ed2),
		"foreign second block":   cat(f.ed, []byte(strings.ReplaceAll(string(f.ed2), "PUBLIC KEY", "CERTIFICATE"))),
		"wrong algorithm second": cat(f.ed, f.p256),
	} {
		if _, err := ParseMany(data, Ed25519); err == nil {
			t.Errorf("%s: accepted", name)
		}
	}
	many := make([]byte, 0)
	for i := 0; i < MaxKeys+1; i++ {
		pub, _, _ := ed25519.GenerateKey(rand.Reader)
		many = append(many, spki(t, pub)...)
	}
	if _, err := ParseMany(many, Ed25519); err == nil {
		t.Error("more than MaxKeys accepted")
	}
}

func TestFingerprints(t *testing.T) {
	f := mk(t)
	a, _ := ParseOne(f.ed, Ed25519)
	b, _ := ParseOne(f.ed2, Ed25519)
	if SetFingerprint([]Key{a, b}) != SetFingerprint([]Key{b, a}) {
		t.Error("the fingerprint of a key set must not depend on the order")
	}
	if SetFingerprint([]Key{a}) == SetFingerprint([]Key{a, b}) || SetFingerprint([]Key{a}) == SetFingerprint([]Key{b}) {
		t.Error("different sets share a fingerprint")
	}
	d := Display(SetFingerprint([]Key{a}))
	if len(d) != 8*4+7 || strings.Count(d, " ") != 7 {
		t.Errorf("display %q: want 8 blocks of 4", d)
	}
	if !strings.HasPrefix(Hex(SetFingerprint([]Key{a})), strings.ReplaceAll(d, " ", "")) || len(Hex(SetFingerprint([]Key{a}))) != 64 {
		t.Error("display is not the prefix of the 64 hex characters")
	}
	if got := Hex(a.Fingerprint()); len(got) != 64 {
		t.Error("single fingerprint")
	}
	if !a.Equal(a) || a.Equal(b) {
		t.Error("Equal")
	}
	if p, _ := ParseOne(a.PEM(), Ed25519); !p.Equal(a) {
		t.Error("PEM round trip")
	}
}

func FuzzParseMany(f *testing.F) {
	fx := mk(f)
	for _, seed := range [][]byte{fx.ed, fx.p256, fx.rsa, fx.mldsa65, cat(fx.ed, fx.ed2), nil, []byte("-----BEGIN PUBLIC KEY-----"), fx.ed[:40]} {
		f.Add(seed)
	}
	f.Fuzz(func(t *testing.T, data []byte) {
		keys, err := ParseMany(data, Ed25519, ECDSAP256)
		if err != nil {
			return
		}
		// whatever is accepted is canonical: every key re-encodes to something that parses to the same key, and only allowed algorithms came out
		if len(keys) == 0 || len(keys) > MaxKeys {
			t.Fatalf("%d keys", len(keys))
		}
		for _, k := range keys {
			if k.Algorithm != Ed25519 && k.Algorithm != ECDSAP256 {
				t.Fatalf("algorithm %s slipped through", k.Algorithm)
			}
			back, err := ParseOne(k.PEM(), k.Algorithm)
			if err != nil || !back.Equal(k) {
				t.Fatalf("not canonical: %v", err)
			}
		}
	})
}
