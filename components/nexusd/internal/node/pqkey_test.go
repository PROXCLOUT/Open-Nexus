package node

import (
	"os"
	"path/filepath"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/pqsig"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pubkey"
)

// MN-40: a new identity is {Ed25519, ML-DSA-65}; node.pub, node.key and node.mldsa.key must belong together.
func TestNewIdentityIsHybrid(t *testing.T) {
	dir := t.TempDir()
	id, err := EnsureIdentity(dir)
	if err != nil {
		t.Fatal(err)
	}
	if len(id.Keys) != 2 || id.Keys[0].Algorithm != pubkey.Ed25519 || id.Keys[1].Algorithm != pubkey.MLDSA65 {
		t.Fatalf("keys: %+v", id.Keys)
	}
	if fi, err := os.Stat(filepath.Join(dir, PQKeyFile)); err != nil || fi.Mode().Perm() != 0o600 {
		t.Fatalf("ML-DSA-65 key file: %v", err)
	}
	sk, err := LoadPQKey(dir)
	if err != nil || sk == nil {
		t.Fatal(err)
	}
	again, err := EnsureIdentity(dir)
	if err != nil || again.SetFP != id.SetFP {
		t.Fatal("identity not stable")
	}
	// a foreign ML-DSA-65 key next to node.pub is refused (the set others pin must be the one that signs)
	other, _ := pqsig.GenerateKey()
	raw, _ := pqsig.MarshalPrivateKeyPEM(other)
	os.WriteFile(filepath.Join(dir, PQKeyFile), raw, 0o600)
	if _, err := EnsureIdentity(dir); err == nil {
		t.Fatal("a foreign ML-DSA-65 key was accepted")
	}
	// node.pub lists an ML-DSA-65 key whose private half is gone
	os.Remove(filepath.Join(dir, PQKeyFile))
	if _, err := EnsureIdentity(dir); err == nil {
		t.Fatal("missing ML-DSA-65 key accepted")
	}
}

// An identity admitted classically keeps its set (no silent change of the pinned fingerprint).
func TestClassicalIdentityStaysClassical(t *testing.T) {
	dir := t.TempDir()
	id, _ := EnsureIdentity(dir)
	os.Remove(filepath.Join(dir, PQKeyFile))
	if err := os.WriteFile(filepath.Join(dir, PubFile), id.Keys[0].PEM(), 0o644); err != nil {
		t.Fatal(err)
	}
	cl, err := EnsureIdentity(dir)
	if err != nil || len(cl.Keys) != 1 {
		t.Fatalf("classical identity: %v %d", err, len(cl.Keys))
	}
	if sk, _ := LoadPQKey(dir); sk != nil {
		t.Fatal("an ML-DSA-65 key appeared by itself")
	}
}
