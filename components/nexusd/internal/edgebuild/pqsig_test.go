package edgebuild

import (
	"crypto/ed25519"
	"crypto/rand"
	"encoding/base64"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/pqsig"
)

// HP-08: a store key file with an ML-DSA-65 key makes the second signature of the entry mandatory.
func TestVerifyHybridStoreKey(t *testing.T) {
	pub, priv, _ := ed25519.GenerateKey(rand.Reader)
	sk, _ := pqsig.GenerateKey()
	sk2, _ := pqsig.GenerateKey()
	mlPEM, _ := pqsig.MarshalPublicKeyPEM(sk.PublicKey())
	ml2PEM, _ := pqsig.MarshalPublicKeyPEM(sk2.PublicKey())
	msg := []byte("entry")
	sig := []byte(base64.StdEncoding.EncodeToString(ed25519.Sign(priv, msg)))
	raw, _ := pqsig.Sign(sk, msg)
	pq := []byte(base64.StdEncoding.EncodeToString(raw) + "\n")
	set := append(spki(t, pub), mlPEM...)

	if err := verifyHybrid(msg, sig, pq, set); err != nil {
		t.Fatalf("both valid: %v", err)
	}
	if err := verifyHybrid(msg, sig, nil, set); err == nil {
		t.Fatal("missing ML-DSA signature accepted")
	}
	other, _ := pqsig.Sign(sk2, msg)
	if err := verifyHybrid(msg, sig, []byte(base64.StdEncoding.EncodeToString(other)), set); err == nil {
		t.Fatal("ML-DSA signature of another key accepted")
	}
	if err := verifyHybrid(msg, sig, pq, append(append([]byte{}, set...), ml2PEM...)); err == nil {
		t.Fatal("two ML-DSA keys accepted")
	}
	if err := verifyHybrid(msg, sig, pq, spki(t, pub)); err != nil {
		t.Fatalf("classical key file must ignore the extra signature: %v", err)
	}
	if err := verifyHybrid(msg, sig, pq, mlPEM); err == nil {
		t.Fatal("ML-DSA only key file accepted")
	}
}
