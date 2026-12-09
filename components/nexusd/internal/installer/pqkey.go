package installer

import (
	"errors"
	"os"
	"path/filepath"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/pubkey"
)

// PQPubKeyName is the ML-DSA-65 release key next to release.pub (HP-08): SPKI PEM, written by scripts/host-setup.sh from the
// RELEASE_PQ_PUBKEY embedded in the verified install.sh. With it, SHA256SUMS needs the second signature SHA256SUMS.mldsa.sig.
const PQPubKeyName = "release-mldsa.pub"

// PQSigName is the ML-DSA-65 signature of SHA256SUMS in a release.
const PQSigName = "SHA256SUMS.mldsa.sig"

// PQPubKeyPathFor is the ML-DSA-65 key that belongs to the given release.pub (same directory).
func PQPubKeyPathFor(pubPath string) string {
	return filepath.Join(filepath.Dir(pubPath), PQPubKeyName)
}

// ReadPQKey reads the ML-DSA-65 release key with the same trust rules as release.pub. No file: (nil, nil), the host is classical.
// A file that exists but is not a root-owned, strictly parsed ML-DSA-65 SPKI is an error (fail closed, never silently classical).
func ReadPQKey(path string) (*pubkey.Key, error) {
	if _, err := os.Lstat(path); errors.Is(err, os.ErrNotExist) {
		return nil, nil
	}
	raw, err := ReadTrusted(path, 8192)
	if err != nil {
		return nil, err
	}
	k, err := pubkey.ParseOne(raw, pubkey.MLDSA65)
	if err != nil {
		return nil, err
	}
	return &k, nil
}
