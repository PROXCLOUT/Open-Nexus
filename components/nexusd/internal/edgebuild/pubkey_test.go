package edgebuild

import (
	"crypto/ecdsa"
	"crypto/ed25519"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/x509"
	"encoding/base64"
	"encoding/pem"
	"testing"
)

func spki(t *testing.T, pub any) []byte {
	t.Helper()
	der, err := x509.MarshalPKIXPublicKey(pub)
	if err != nil {
		t.Fatal(err)
	}
	return pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: der})
}

// The store key is exactly one Ed25519 key (HP-23): a second block, trailing text, an other block type or another algorithm are refused
// (verify used to take the first block and ignore the rest, and never looked at the block type).
func TestVerifyTakesExactlyOneEd25519Key(t *testing.T) {
	pub, priv, _ := ed25519.GenerateKey(rand.Reader)
	other, _, _ := ed25519.GenerateKey(rand.Reader)
	ec, _ := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	msg := []byte("entry")
	sig := []byte(base64.StdEncoding.EncodeToString(ed25519.Sign(priv, msg)))

	if err := verify(msg, sig, spki(t, pub)); err != nil {
		t.Fatalf("a good key: %v", err)
	}
	if err := verify([]byte("other"), sig, spki(t, pub)); err == nil {
		t.Error("a wrong message verified")
	}
	good := spki(t, pub)
	for name, key := range map[string][]byte{
		"second block appended":  append(append([]byte{}, good...), spki(t, other)...),
		"new key before the old": append(spki(t, other), good...),
		"trailing text":          append(append([]byte{}, good...), "x\n"...),
		"ecdsa key":              spki(t, &ec.PublicKey),
		"empty":                  nil,
		"foreign block type":     []byte("-----BEGIN CERTIFICATE-----\nAAAA\n-----END CERTIFICATE-----\n"),
	} {
		if err := verify(msg, sig, key); err == nil {
			t.Errorf("%s: accepted", name)
		}
	}
}
