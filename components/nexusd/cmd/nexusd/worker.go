package main

import (
	"crypto/tls"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/node"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pubkey"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/tlspolicy"
)

// workerTLS builds the TLS config of the worker listener (ADR-0029): TLS 1.3, X25519MLKEM768 only, the certificate of the node identity key,
// a client certificate whose public key is listed in peer-tls.pem (read again on every handshake, so a changed pin file applies without a
// restart and an empty or damaged one lets nobody in), no session tickets.
func workerTLS(stateDir, peerTLS string, now time.Time) (*tls.Config, error) {
	if err := tlspolicy.CheckEnvironment(); err != nil {
		return nil, err
	}
	if peerTLS == "" {
		peerTLS = filepath.Join(stateDir, node.PeerTLSFile)
	}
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
	return tlspolicy.ServerMutual(cert, func() [][]byte {
		pins, err := loadPins(peerTLS)
		if err != nil {
			return nil // fail closed
		}
		return pins
	}), nil
}

func loadPins(path string) ([][]byte, error) {
	data, err := os.ReadFile(path)
	if err != nil {
		return nil, err
	}
	keys, err := pubkey.ParseMany(data, pubkey.Ed25519)
	if err != nil {
		return nil, err
	}
	if len(keys) == 0 {
		return nil, errors.New("no transport key")
	}
	pins := make([][]byte, 0, len(keys))
	for _, k := range keys {
		pins = append(pins, k.DER)
	}
	return pins, nil
}

// startMeta is the metadata of the nexusd.start event; a worker names its transport.
func startMeta(backend, mode string, trustedKeys int, mtls bool) map[string]any {
	m := map[string]any{"backend": backend, "mode": mode, "trusted_keys": trustedKeys}
	if mtls {
		m["transport"] = "tls13/X25519MLKEM768"
	}
	return m
}
