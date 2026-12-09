package hostexec

import (
	"fmt"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/pqsig"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pubkey"
)

// VerifyReleasePQ is the second half of the trust decision (HP-08): with an ML-DSA-65 release key on the host, SHA256SUMS must also
// carry a valid ML-DSA-65 signature (pure, empty context, over the exact bytes; `openssl pkeyutl -sign -rawin`). Both halves must
// hold; without a key on the host (nil) there is nothing to check. Called right after VerifyRelease, on the same bytes.
func VerifyReleasePQ(pq *pubkey.Key, sums, pqSig []byte) error {
	if pq == nil {
		return nil
	}
	if len(pqSig) == 0 {
		return fmt.Errorf("%w: SHA256SUMS has no ML-DSA-65 signature, but this host requires one", ErrVerify)
	}
	if !pqsig.Verify(*pq, sums, pqSig) {
		return fmt.Errorf("%w: the ML-DSA-65 signature of SHA256SUMS is not valid for the release key of this host", ErrVerify)
	}
	return nil
}
