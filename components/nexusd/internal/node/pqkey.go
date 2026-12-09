package node

import (
	"crypto/mldsa"
	"errors"
	"fmt"
	"os"
	"path/filepath"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/fsutil"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pqsig"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pubkey"
)

// ML-DSA-65 half of the node identity (ADR-0029 phase 4, MN-40). A NEW identity (first start, `nexusd node rekey`) gets both keys; node.pub
// then lists the Ed25519 key first (the TLS key) and the ML-DSA-65 key second, and the set fingerprint covers both. An identity that was
// admitted classically keeps its set until the operator rekeys: adding a key silently would change the pinned fingerprint.
const (
	PQKeyFile     = "node.mldsa.key"          // PKCS #8 seed-only, 0600
	PrevPQKeyFile = "node.mldsa.key.previous" // kept with node.key.previous during a rekey
)

// LoadPQKey returns the ML-DSA-65 private key of the node, or nil for a classical identity.
func LoadPQKey(dir string) (*mldsa.PrivateKey, error) {
	return loadPQ(filepath.Join(dir, PQKeyFile))
}

func loadPQ(path string) (*mldsa.PrivateKey, error) {
	raw, err := os.ReadFile(path)
	if errors.Is(err, os.ErrNotExist) {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}
	sk, err := pqsig.ParsePrivateKeyPEM(raw)
	if err != nil {
		return nil, fmt.Errorf("%s: %w", path, err)
	}
	return sk, nil
}

// createPQKey writes a fresh ML-DSA-65 key and returns its public half.
func createPQKey(dir string) (pubkey.Key, error) {
	sk, err := pqsig.GenerateKey()
	if err != nil {
		return pubkey.Key{}, err
	}
	pemData, err := pqsig.MarshalPrivateKeyPEM(sk)
	if err != nil {
		return pubkey.Key{}, err
	}
	if err := fsutil.WriteAtomic(filepath.Join(dir, PQKeyFile), pemData, 0o600); err != nil {
		return pubkey.Key{}, err
	}
	return pqsig.PublicKey(sk)
}
