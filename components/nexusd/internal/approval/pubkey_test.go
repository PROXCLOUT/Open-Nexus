package approval

import (
	"crypto/ecdsa"
	"crypto/ed25519"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/rsa"
	"crypto/x509"
	"encoding/pem"
	"testing"
)

func spkiPEM(t *testing.T, pub any) string {
	t.Helper()
	der, err := x509.MarshalPKIXPublicKey(pub)
	if err != nil {
		t.Fatal(err)
	}
	return string(pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: der}))
}

// Approvers keep {Ed25519, ECDSA P-256} (passkeys); nothing is loosened and one block is exactly one key (HP-23).
func TestParsePublicKeyKeepsItsAllowlistAndIsStrict(t *testing.T) {
	ed, _, _ := ed25519.GenerateKey(rand.Reader)
	p256, _ := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	p384, _ := ecdsa.GenerateKey(elliptic.P384(), rand.Reader)
	r, err := rsa.GenerateKey(rand.Reader, 2048)
	if err != nil {
		t.Fatal(err)
	}
	if k, err := ParsePublicKey(spkiPEM(t, ed)); err != nil {
		t.Fatalf("ed25519: %v", err)
	} else if _, ok := k.(ed25519.PublicKey); !ok {
		t.Fatalf("type %T", k)
	}
	if k, err := ParsePublicKey(spkiPEM(t, &p256.PublicKey)); err != nil {
		t.Fatalf("p256: %v", err)
	} else if _, ok := k.(*ecdsa.PublicKey); !ok {
		t.Fatalf("type %T", k)
	}
	for name, in := range map[string]string{
		"p384":            spkiPEM(t, &p384.PublicKey),
		"rsa":             spkiPEM(t, &r.PublicKey),
		"two blocks":      spkiPEM(t, ed) + spkiPEM(t, &p256.PublicKey),
		"trailing text":   spkiPEM(t, ed) + "x\n",
		"leading text":    "x\n" + spkiPEM(t, ed),
		"empty":           "",
		"private key tag": "-----BEGIN PRIVATE KEY-----\nAAAA\n-----END PRIVATE KEY-----\n",
	} {
		if _, err := ParsePublicKey(in); err == nil {
			t.Errorf("%s: accepted", name)
		}
	}
}
