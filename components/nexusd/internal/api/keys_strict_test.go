package api

import (
	"context"
	"crypto/ecdsa"
	"crypto/ed25519"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/x509"
	"encoding/pem"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

func pemOf(t *testing.T, pub any) string {
	t.Helper()
	der, err := x509.MarshalPKIXPublicKey(pub)
	if err != nil {
		t.Fatal(err)
	}
	return string(pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: der}))
}

// HP-23: trusted-keys.pem is read with the strict shared parser: one damaged block fails the whole file (nexusd must not start with fewer keys).
func TestParseKeysIsStrict(t *testing.T) {
	a, _, _ := ed25519.GenerateKey(rand.Reader)
	b, _, _ := ed25519.GenerateKey(rand.Reader)
	k, _ := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	pa, pb := pemOf(t, a), pemOf(t, b)

	got, err := ParseKeys([]byte(pa + pb))
	if err != nil || len(got) != 2 || !got[0].Equal(a) || !got[1].Equal(b) {
		t.Fatalf("two good keys: %v", err)
	}
	for name, data := range map[string]string{
		"truncated second block":  pa + pb[:len(pb)-20],
		"text after the keys":     pa + pb + "rotated by hand\n",
		"text before the keys":    "# keys\n" + pa,
		"an ECDSA key":            pa + pemOf(t, &k.PublicKey),
		"foreign block":           pa + strings.ReplaceAll(pb, "PUBLIC KEY", "CERTIFICATE"),
		"empty":                   "",
		"only white space":        " \n",
		"a certificate-ish block": "-----BEGIN CERTIFICATE-----\nAAAA\n-----END CERTIFICATE-----\n",
	} {
		if _, err := ParseKeys([]byte(data)); err == nil {
			t.Errorf("%s: accepted", name)
		}
	}
}

// host.keys.rotate: every entry is exactly one Ed25519 key.
func TestRotateKeysEntriesAreSingleStrictKeys(t *testing.T) {
	a, _, _ := ed25519.GenerateKey(rand.Reader)
	b, _, _ := ed25519.GenerateKey(rand.Reader)
	h := &Handler{}
	h.keys = []ed25519.PublicKey{a}
	for name, add := range map[string][]string{
		"two blocks in one entry": {pemOf(t, a) + pemOf(t, b)},
		"trailing text":           {pemOf(t, b) + "x"},
		"not a key":               {"nope"},
	} {
		if _, err := h.rotateKeys(context.Background(), ops.HostKeysRotateArgs{Add: add}); err == nil {
			t.Errorf("%s: accepted", name)
		}
	}
}
