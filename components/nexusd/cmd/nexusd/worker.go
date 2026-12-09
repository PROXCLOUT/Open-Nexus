package main

import (
	"crypto/mldsa"
	"crypto/tls"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/chanbind"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/node"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pubkey"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/tlspolicy"
)

// workerTLS builds the TLS config of the worker listener (ADR-0029): TLS 1.3, X25519MLKEM768 only, the certificate of the node identity key,
// a client certificate whose public key is listed in peer-tls.pem (read again on every handshake, so a changed pin file applies without a
// restart and an empty or damaged one lets nobody in), no session tickets. The ALPN list offers the channel proof first (MN-41).
func workerTLS(stateDir, peerTLS string, now time.Time) (*tls.Config, error) {
	if err := tlspolicy.CheckEnvironment(); err != nil {
		return nil, err
	}
	peerTLS = peerPath(stateDir, peerTLS)
	if _, err := loadPins(peerTLS); err != nil {
		return nil, fmt.Errorf("%s: %w", peerTLS, err)
	}
	if _, err := node.EnsureIdentity(stateDir); err != nil {
		return nil, fmt.Errorf("node identity: %w", err)
	}
	cert, err := node.Certificate(stateDir, now)
	if err != nil {
		return nil, fmt.Errorf("node certificate: %w", err)
	}
	cfg := tlspolicy.ServerMutual(cert, func() [][]byte {
		pins, err := loadPins(peerTLS)
		if err != nil {
			return nil // fail closed
		}
		return pins
	})
	cfg.NextProtos = chanbind.WithALPN(cfg.NextProtos)
	return cfg, nil
}

func peerPath(stateDir, peerTLS string) string {
	if peerTLS == "" {
		return filepath.Join(stateDir, node.PeerTLSFile)
	}
	return peerTLS
}

// loadPeer reads the relay key set strictly ({Ed25519, ML-DSA-65}, at least one Ed25519 key).
func loadPeer(path string) ([]pubkey.Key, error) {
	data, err := os.ReadFile(path)
	if err != nil {
		return nil, err
	}
	keys, err := pubkey.ParseMany(data, pubkey.Ed25519, pubkey.MLDSA65) // MN-40: the relay key set may hold an ML-DSA-65 key (channel proof)
	if err != nil {
		return nil, err
	}
	for _, k := range keys {
		if k.Algorithm == pubkey.Ed25519 {
			return keys, nil
		}
	}
	return nil, errors.New("no transport key")
}

// loadPins returns the TLS pins: the Ed25519 keys of the relay (the ML-DSA-65 key proves on the channel, it is never a TLS key).
func loadPins(path string) ([][]byte, error) {
	keys, err := loadPeer(path)
	if err != nil {
		return nil, err
	}
	var pins [][]byte
	for _, k := range keys {
		if k.Algorithm == pubkey.Ed25519 {
			pins = append(pins, k.DER)
		}
	}
	return pins, nil
}

// workerProof is the per-connection state of the channel proof (MN-41): node id, own ML-DSA-65 key (nil for a classical identity) and the
// pinned relay keys, read fresh for every connection. A damaged file refuses the connection.
func workerProof(stateDir, peerTLS string) chanbind.ServerState {
	peerTLS = peerPath(stateDir, peerTLS)
	return func() (string, *mldsa.PrivateKey, []pubkey.Key, error) {
		peer, err := loadPeer(peerTLS)
		if err != nil {
			return "", nil, nil, err
		}
		own, err := node.LoadPQKey(stateDir)
		if err != nil {
			return "", nil, nil, err
		}
		j, err := node.LoadJoined(stateDir)
		if err != nil || j == nil {
			return "", nil, nil, errors.New("not joined")
		}
		return j.NodeID, own, peer, nil
	}
}

// startMeta is the metadata of the nexusd.start event; a worker names its transport.
func startMeta(backend, mode string, trustedKeys int, mtls bool) map[string]any {
	m := map[string]any{"backend": backend, "mode": mode, "trusted_keys": trustedKeys}
	if mtls {
		m["transport"] = "tls13/X25519MLKEM768"
	}
	return m
}
