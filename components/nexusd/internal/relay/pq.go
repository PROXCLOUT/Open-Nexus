package relay

import (
	"context"
	"crypto/mldsa"
	"crypto/tls"
	"errors"
	"net"
	"os"
	"path/filepath"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/chanbind"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/fsutil"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pqsig"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pubkey"
)

// PQSuffix names the ML-DSA-65 half of the relay transport identity next to the Ed25519 key (ADR-0029 phase 4, MN-40): relay-tls.key.mldsa.
// The Ed25519 key is the TLS key; the ML-DSA-65 key signs the channel proof (internal/chanbind). It never leaves the host either (0600).
const PQSuffix = ".mldsa"

// EnsurePQKey loads or creates the ML-DSA-65 key of the relay (PKCS #8 seed-only PEM, 0600).
func EnsurePQKey(path string) (*mldsa.PrivateKey, error) {
	raw, err := os.ReadFile(path)
	if errors.Is(err, os.ErrNotExist) {
		sk, gerr := pqsig.GenerateKey()
		if gerr != nil {
			return nil, gerr
		}
		data, merr := pqsig.MarshalPrivateKeyPEM(sk)
		if merr != nil {
			return nil, merr
		}
		if err := os.MkdirAll(filepath.Dir(path), 0o700); err != nil {
			return nil, err
		}
		if err := fsutil.WriteAtomic(path, data, 0o600); err != nil {
			return nil, err
		}
		return sk, nil
	}
	if err != nil {
		return nil, err
	}
	return pqsig.ParsePrivateKeyPEM(raw)
}

// pqPublic is the public half as a pubkey.Key (nil key: ok false).
func pqPublic(sk *mldsa.PrivateKey) (pubkey.Key, bool) {
	if sk == nil {
		return pubkey.Key{}, false
	}
	k, err := pqsig.PublicKey(sk)
	return k, err == nil
}

// secure runs the TLS handshake towards a worker and then the channel proof (MN-41). peer is the pinned key set of the worker (nil at first
// contact: then the caller checks Result.PeerSig against the key set the worker names). A worker whose pinned set holds an ML-DSA-65 key and that
// does not prove with it is refused here, before any HTTP byte.
func (r *Relay) secure(ctx context.Context, raw net.Conn, cfg *tls.Config, nodeID string, peer []pubkey.Key) (*tls.Conn, chanbind.Result, error) {
	cfg = cfg.Clone()
	cfg.NextProtos = chanbind.WithALPN(cfg.NextProtos)
	tc := tls.Client(raw, cfg)
	if err := tc.HandshakeContext(ctx); err != nil {
		raw.Close()
		return nil, chanbind.Result{}, err
	}
	res, err := chanbind.Client(tc, nodeID, r.cfg.PQKey, peer)
	if err != nil {
		tc.Close()
		return nil, res, err
	}
	return tc, res, nil
}

// dialSecure dials addr and runs secure.
func (r *Relay) dialSecure(ctx context.Context, addr string, cfg *tls.Config, nodeID string, peer []pubkey.Key) (*tls.Conn, chanbind.Result, error) {
	raw, err := (&net.Dialer{Timeout: dialTimeout}).DialContext(ctx, "tcp", addr)
	if err != nil {
		return nil, chanbind.Result{}, err
	}
	return r.secure(ctx, raw, cfg, nodeID, peer)
}

// firstContactProof checks the worker's channel signature after it named its key set (join and rekey proof): if the set holds an ML-DSA-65 key,
// the worker must have signed this channel with it.
func firstContactProof(keys []pubkey.Key, nodeID string, res chanbind.Result) bool {
	if !chanbind.HasPQ(keys) {
		return true
	}
	return res.Negotiated && chanbind.VerifyAny(keys, chanbind.Message(chanbind.RoleWorker, nodeID, res.Exporter), res.PeerSig)
}
