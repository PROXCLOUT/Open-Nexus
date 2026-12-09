package node

import (
	"crypto/tls"
	"errors"
	"fmt"
	"os"
	"path/filepath"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/pubkey"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/tlspolicy"
)

// Checks behind the baseline of a worker (ADR-0029): node.baseline asks them; the same functions are what the fake and the incus backend call.

// CheckTransport is transport.hybrid_only: the policy the listener is built from is TLS 1.3, X25519MLKEM768 only, a client certificate is
// required, no tickets; the process environment does not switch the hybrid group off; the join state and the pinned relay keys exist.
// It looks at the real policy object, not at a copy of the intent.
func CheckTransport(dir, peerTLS string) (string, error) {
	if err := tlspolicy.CheckEnvironment(); err != nil {
		return "", err
	}
	c := tlspolicy.ServerMutual(tls.Certificate{}, nil)
	if c.MinVersion != tls.VersionTLS13 || c.MaxVersion != tls.VersionTLS13 {
		return "", errors.New("the worker policy is not TLS 1.3 only")
	}
	if len(c.CurvePreferences) != 1 || c.CurvePreferences[0] != tls.X25519MLKEM768 {
		return "", errors.New("the worker policy is not X25519MLKEM768 only")
	}
	if c.ClientAuth != tls.RequireAnyClientCert || !c.SessionTicketsDisabled {
		return "", errors.New("the worker policy does not require a client certificate or allows resumption")
	}
	j, err := LoadJoined(dir)
	if err != nil {
		return "", err
	}
	if j == nil {
		return "", errors.New("the node has not joined")
	}
	if _, err := PeerKeys(dir, peerTLS); err != nil {
		return "", err
	}
	return "TLS 1.3, X25519MLKEM768 only, client certificate required, no resumption", nil
}

// PeerKeys reads peer-tls.pem strictly: at least one Ed25519 transport key, nothing else in the file.
func PeerKeys(dir, peerTLS string) ([]pubkey.Key, error) {
	if peerTLS == "" {
		peerTLS = filepath.Join(dir, PeerTLSFile)
	}
	data, err := os.ReadFile(peerTLS)
	if err != nil {
		return nil, fmt.Errorf("%s: %w", peerTLS, err)
	}
	keys, err := pubkey.ParseMany(data, pubkey.Ed25519, pubkey.MLDSA65) // MN-40: the relay key set may hold an ML-DSA-65 key (channel proof)
	if err != nil {
		return nil, fmt.Errorf("%s: %w", peerTLS, err)
	}
	return keys, nil
}

// CheckKeysPinned is keys.pinned: the signing keys of the control plane parse strictly, and (worker) so do the transport keys of the relay.
func CheckKeysPinned(trustedKeys, dir, peerTLS string, worker bool) (string, error) {
	if trustedKeys != "" {
		data, err := os.ReadFile(trustedKeys)
		if err != nil {
			return "", fmt.Errorf("%s: %w", trustedKeys, err)
		}
		if _, err := pubkey.ParseMany(data, pubkey.Ed25519); err != nil {
			return "", fmt.Errorf("%s: %w", trustedKeys, err)
		}
	}
	if !worker {
		return "the trusted keys parse strictly", nil
	}
	keys, err := PeerKeys(dir, peerTLS)
	if err != nil {
		return "", err
	}
	return fmt.Sprintf("trusted keys and %d relay transport key(s) parse strictly", len(keys)), nil
}
