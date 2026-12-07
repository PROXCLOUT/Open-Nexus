package pqsig

import (
	"crypto/ed25519"
	"crypto/mldsa"
	"crypto/rand"
	"crypto/x509"
	"encoding/pem"
	"errors"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/pubkey"
)

func edKey(t *testing.T) (pubkey.Key, ed25519.PrivateKey) {
	t.Helper()
	pub, priv, _ := ed25519.GenerateKey(rand.Reader)
	der, _ := x509.MarshalPKIXPublicKey(pub)
	k, err := pubkey.ParseOne(pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: der}), pubkey.Ed25519)
	if err != nil {
		t.Fatal(err)
	}
	return k, priv
}

func mlKey(t *testing.T) (pubkey.Key, *mldsa.PrivateKey) {
	t.Helper()
	sk, err := GenerateKey()
	if err != nil {
		t.Fatal(err)
	}
	k, err := PublicKey(sk)
	if err != nil {
		t.Fatal(err)
	}
	return k, sk
}

func TestSignVerifyRoundTrip(t *testing.T) {
	k, sk := mlKey(t)
	msg := []byte("hello")
	sig, err := Sign(sk, msg)
	if err != nil || len(sig) != SignatureSize {
		t.Fatalf("sign: %v len %d", err, len(sig))
	}
	if !Verify(k, msg, sig) {
		t.Fatal("valid signature rejected")
	}
	if Verify(k, []byte("hellO"), sig) {
		t.Fatal("signature over another message accepted")
	}
	bad := append([]byte(nil), sig...)
	bad[10] ^= 1
	if Verify(k, msg, bad) {
		t.Fatal("tampered signature accepted")
	}
	if Verify(k, msg, sig[:len(sig)-1]) {
		t.Fatal("short signature accepted")
	}
	ek, _ := edKey(t)
	if Verify(ek, msg, sig) {
		t.Fatal("Ed25519 key used as ML-DSA key")
	}
}

func TestPrivateKeyPEM(t *testing.T) {
	_, sk := mlKey(t)
	p, err := MarshalPrivateKeyPEM(sk)
	if err != nil {
		t.Fatal(err)
	}
	back, err := ParsePrivateKeyPEM(p)
	if err != nil || !back.Equal(sk) {
		t.Fatalf("round trip: %v", err)
	}
	_, edPriv := edKey(t)
	edDER, _ := x509.MarshalPKCS8PrivateKey(edPriv)
	edPEM := pem.EncodeToMemory(&pem.Block{Type: "PRIVATE KEY", Bytes: edDER})
	m44, _ := mldsa.GenerateKey(mldsa.MLDSA44())
	m44DER, _ := x509.MarshalPKCS8PrivateKey(m44)
	m44PEM := pem.EncodeToMemory(&pem.Block{Type: "PRIVATE KEY", Bytes: m44DER})
	for name, data := range map[string][]byte{
		"empty":        nil,
		"text before":  append([]byte("junk\n"), p...),
		"two blocks":   append(append([]byte{}, p...), p...),
		"text after":   append(append([]byte{}, p...), []byte("junk")...),
		"wrong type":   []byte(strings.ReplaceAll(string(p), "PRIVATE KEY", "EC PRIVATE KEY")),
		"ed25519":      edPEM,
		"ml-dsa-44":    m44PEM,
		"public key":   mustPub(t, sk),
		"oversized":    make([]byte, maxPrivatePEM+1),
		"truncated":    p[:len(p)-40],
		"with headers": []byte(strings.Replace(string(p), "-----BEGIN PRIVATE KEY-----\n", "-----BEGIN PRIVATE KEY-----\nProc-Type: 4,ENCRYPTED\n\n", 1)),
	} {
		if _, err := ParsePrivateKeyPEM(data); err == nil {
			t.Errorf("%s: accepted", name)
		}
	}
}

func mustPub(t *testing.T, sk *mldsa.PrivateKey) []byte {
	p, err := MarshalPublicKeyPEM(sk.PublicKey())
	if err != nil {
		t.Fatal(err)
	}
	return p
}

// The fixtures were made with OpenSSL 3.5 (`openssl pkeyutl -sign -rawin`) and PHP 8.4 `openssl_sign(..., 0)` with the same key:
// the signers of build scripts and control plane must verify here unchanged.
func TestInteropOpenSSLAndPHP(t *testing.T) {
	read := func(n string) []byte {
		b, err := os.ReadFile(filepath.Join("testdata", n))
		if err != nil {
			t.Fatal(err)
		}
		return b
	}
	k, err := pubkey.ParseOne(read("openssl-mldsa65.spki"), pubkey.MLDSA65)
	if err != nil {
		t.Fatal(err)
	}
	msg := read("message.txt")
	for _, s := range []string{"openssl.sig", "php.sig"} {
		if !Verify(k, msg, read(s)) {
			t.Errorf("%s does not verify", s)
		}
	}
}

// Go -> OpenSSL: a key and a signature made here verify with the openssl CLI, and an OpenSSL private key parses here. Skipped
// without an OpenSSL that knows ML-DSA.
func TestInteropOpenSSLLive(t *testing.T) {
	if _, err := exec.LookPath("openssl"); err != nil {
		t.Skip("openssl missing")
	}
	dir := t.TempDir()
	if out, err := exec.Command("openssl", "genpkey", "-algorithm", "ML-DSA-65", "-out", filepath.Join(dir, "full.pem")).CombinedOutput(); err != nil {
		t.Skipf("openssl without ML-DSA: %s", out)
	}
	// OpenSSL's default PKCS #8 form (seed and expanded key) is refused by the standard library; the seed-only form is the one
	// our key commands write (`-provparam ml-dsa.output_formats=seed-only`).
	raw, _ := os.ReadFile(filepath.Join(dir, "full.pem"))
	if _, err := ParsePrivateKeyPEM(raw); err == nil {
		t.Log("note: this Go reads OpenSSL's seed+expanded form now; the key commands may drop -provparam")
	}
	if out, err := exec.Command("openssl", "genpkey", "-provparam", "ml-dsa.output_formats=seed-only", "-algorithm", "ML-DSA-65",
		"-out", filepath.Join(dir, "k.pem")).CombinedOutput(); err != nil {
		t.Fatalf("openssl seed-only: %v %s", err, out)
	}
	raw, _ = os.ReadFile(filepath.Join(dir, "k.pem"))
	if _, err := ParsePrivateKeyPEM(raw); err != nil {
		t.Fatalf("OpenSSL seed-only private key: %v", err)
	}
	_, sk := mlKey(t)
	msg := []byte("go to openssl")
	sig, _ := Sign(sk, msg)
	os.WriteFile(filepath.Join(dir, "pub.pem"), mustPub(t, sk), 0o600)
	os.WriteFile(filepath.Join(dir, "m"), msg, 0o600)
	os.WriteFile(filepath.Join(dir, "s"), sig, 0o600)
	out, err := exec.Command("openssl", "pkeyutl", "-verify", "-pubin", "-inkey", filepath.Join(dir, "pub.pem"), "-rawin",
		"-in", filepath.Join(dir, "m"), "-sigfile", filepath.Join(dir, "s")).CombinedOutput()
	if err != nil {
		t.Fatalf("openssl rejects a Go signature: %v %s", err, out)
	}
}

func TestVerifierHybridRule(t *testing.T) {
	ek, ePriv := edKey(t)
	ek2, ePriv2 := edKey(t)
	mk, mPriv := mlKey(t)
	mk2, mPriv2 := mlKey(t)
	msg := []byte("ts\nactor\n{}")
	edSig := ed25519.Sign(ePriv, msg)
	pqSig, _ := Sign(mPriv, msg)

	if _, err := NewVerifier([]pubkey.Key{mk}); !errors.Is(err, ErrNoClassicalKey) {
		t.Fatalf("ML-DSA only set: %v", err)
	}

	classic, err := NewVerifier([]pubkey.Key{ek, ek2})
	if err != nil || classic.RequiresPQ() {
		t.Fatalf("classic set: %v", err)
	}
	if err := classic.Verify(msg, edSig, nil); err != nil {
		t.Fatalf("classic: %v", err)
	}
	if err := classic.Verify(msg, ed25519.Sign(ePriv2, msg), pqSig); err != nil {
		t.Fatalf("classic set ignores a PQ signature it cannot check: %v", err)
	}

	hybrid, err := NewVerifier([]pubkey.Key{ek, mk, mk2})
	if err != nil || !hybrid.RequiresPQ() {
		t.Fatalf("hybrid set: %v", err)
	}
	pqSig2, _ := Sign(mPriv2, msg)
	otherPQ, _ := Sign(mPriv, []byte("other"))
	cases := []struct {
		name     string
		ed, pq   []byte
		want     error
		wantPass bool
	}{
		{"both valid", edSig, pqSig, nil, true},
		{"both valid, rotated ML key", edSig, pqSig2, nil, true},
		{"PQ stripped (downgrade)", edSig, nil, ErrPQMissing, false},
		{"PQ over another message", edSig, otherPQ, ErrPQ, false},
		{"Ed missing", nil, pqSig, ErrClassical, false},
		{"Ed of unknown key", ed25519.Sign(ePriv2, msg), pqSig, ErrClassical, false},
		{"Ed signature in PQ slot", edSig, edSig, ErrPQ, false},
	}
	for _, c := range cases {
		err := hybrid.Verify(msg, c.ed, c.pq)
		if c.wantPass != (err == nil) || (c.want != nil && !errors.Is(err, c.want)) {
			t.Errorf("%s: got %v", c.name, err)
		}
	}
}

func TestParseVerifierStrict(t *testing.T) {
	ek, _ := edKey(t)
	mk, _ := mlKey(t)
	v, err := ParseVerifier(append(ek.PEM(), mk.PEM()...))
	if err != nil || !v.RequiresPQ() || len(v.Ed25519Keys()) != 1 {
		t.Fatalf("parse: %v", err)
	}
	if _, err := ParseVerifier(append(ek.PEM(), []byte("garbage")...)); err == nil {
		t.Fatal("trailing garbage accepted")
	}
	if _, err := ParseVerifier(mk.PEM()); err == nil {
		t.Fatal("set without Ed25519 accepted")
	}
	if _, err := NewVerifier([]pubkey.Key{ek, {Algorithm: pubkey.ECDSAP256}}); err == nil {
		t.Fatal("ECDSA key accepted in a hybrid set")
	}
}

func TestSignerSignBoth(t *testing.T) {
	ek, ePriv := edKey(t)
	mk, mPriv := mlKey(t)
	v, _ := NewVerifier([]pubkey.Key{ek, mk})
	msg := []byte("m")
	e, p, err := Signer{Ed: ePriv, ML: mPriv}.SignBoth(msg)
	if err != nil || v.Verify(msg, e, p) != nil {
		t.Fatalf("SignBoth: %v", err)
	}
	e, p, err = Signer{Ed: ePriv}.SignBoth(msg)
	if err != nil || p != nil || v.Verify(msg, e, p) == nil {
		t.Fatalf("classical signer against hybrid set must fail: %v", err)
	}
	if _, _, err := (Signer{}).SignBoth(msg); err == nil {
		t.Fatal("signer without key")
	}
}

func FuzzParsePrivateKeyPEM(f *testing.F) {
	sk, _ := GenerateKey()
	p, _ := MarshalPrivateKeyPEM(sk)
	f.Add(p)
	f.Add([]byte("-----BEGIN PRIVATE KEY-----\n-----END PRIVATE KEY-----\n"))
	f.Fuzz(func(t *testing.T, data []byte) {
		k, err := ParsePrivateKeyPEM(data)
		if err == nil && k.PublicKey().Parameters() != mldsa.MLDSA65() {
			t.Fatal("non ML-DSA-65 key accepted")
		}
	})
}
