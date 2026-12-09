// Package node holds the identity of a nexusd host (a key set, today one Ed25519 key, plus its self-signed TLS certificate), the join state
// and the local "join --file" flow (ADR-0029). No SSH, no shell, no network: a worker applies a join file that the operator carried to it.
package node

import (
	"crypto/ed25519"
	"crypto/rand"
	"crypto/sha256"
	"crypto/tls"
	"crypto/x509"
	"encoding/hex"
	"encoding/json"
	"encoding/pem"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"runtime"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/fsutil"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pqsig"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pubkey"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/tlspolicy"
)

// File names inside the state directory.
const (
	KeyFile       = "node.key"        // Ed25519, PKCS#8 PEM, 0600; never leaves the node
	PubFile       = "node.pub"        // Ed25519, SPKI PEM
	CertFile      = "node.crt"        // self-signed TLS certificate of the identity key (renewed by nexusd, same key)
	JoinedFile    = "node.json"       // join state; its existence means "joined"
	JoinProofFile = "join-proof.json" // check value and counters of the join proof (0600); removed with the activation
	PeerTLSFile   = "peer-tls.pem"    // pinned transport keys of the relay: the only TLS clients the worker listener lets in

	legacyWGKey  = "wireguard.key" // WireGuard is gone (ADR-0029); old files are removed
	legacyWGJSON = "wireguard.json"
)

// Identity is the public part of the node identity, as a key set (today exactly the Ed25519 key).
type Identity struct {
	Keys         []pubkey.Key
	PublicKeyPEM string // first key, SPKI PEM
	SetFP        [32]byte
}

// Fingerprint is the SHA-256 fingerprint of the key set as 64 hex characters.
func (i Identity) Fingerprint() string { return pubkey.Hex(i.SetFP) }

// Joined is the state written by `nexusd join --file` and completed by node.activate.
type Joined struct {
	NodeID         string   `json:"nodeId"`
	Name           string   `json:"name"`
	Roles          []string `json:"roles"`
	Address        string   `json:"address"` // <IP>:7701 the worker listener binds to (the address the operator entered in the panel)
	PanelAddresses []string `json:"panelAddresses"`
	ControlPlaneFP string   `json:"controlPlaneFingerprint"` // 64 hex, shown at join so the operator can compare
	JoinedAt       string   `json:"joinedAt"`
	Active         bool     `json:"active"`
	ActivatedAt    string   `json:"activatedAt,omitempty"`
}

// WorkerRoles are the roles a worker can have in this release (ADR-0029, O-5): only `web`.
var WorkerRoles = []string{"web"}

// HasRole reports whether the node has the role.
func (j *Joined) HasRole(role string) bool {
	for _, r := range j.Roles {
		if r == role {
			return true
		}
	}
	return false
}

// EnsureIdentity loads or creates the Ed25519 key pair in dir. The private key never leaves the node. Legacy WireGuard files are removed.
func EnsureIdentity(dir string) (Identity, error) {
	if err := os.MkdirAll(dir, 0o750); err != nil {
		return Identity{}, err
	}
	for _, f := range []string{legacyWGKey, legacyWGJSON} { // ADR-0029: WireGuard is gone
		if err := os.Remove(filepath.Join(dir, f)); err != nil && !errors.Is(err, os.ErrNotExist) {
			return Identity{}, err
		}
	}
	keyPath, pubPath := filepath.Join(dir, KeyFile), filepath.Join(dir, PubFile)
	if _, err := os.Stat(keyPath); errors.Is(err, os.ErrNotExist) {
		pub, priv, err := ed25519.GenerateKey(rand.Reader)
		if err != nil {
			return Identity{}, err
		}
		privDER, err := x509.MarshalPKCS8PrivateKey(priv)
		if err != nil {
			return Identity{}, err
		}
		pubDER, err := x509.MarshalPKIXPublicKey(pub)
		if err != nil {
			return Identity{}, err
		}
		if err := writePEM(keyPath, "PRIVATE KEY", privDER, 0o600); err != nil {
			return Identity{}, err
		}
		// MN-40: a new identity is hybrid from the start (Ed25519 for TLS, ML-DSA-65 for the channel proof)
		ml, err := createPQKey(dir)
		if err != nil {
			return Identity{}, err
		}
		edPEM := pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: pubDER})
		if err := fsutil.WriteAtomic(pubPath, append(edPEM, ml.PEM()...), 0o644); err != nil {
			return Identity{}, err
		}
	} else if err != nil {
		return Identity{}, err
	}
	raw, err := os.ReadFile(pubPath)
	if err != nil {
		return Identity{}, err
	}
	keys, err := pubkey.ParseMany(raw, pubkey.Ed25519, pubkey.MLDSA65)
	if err != nil {
		return Identity{}, fmt.Errorf("%s: %w", pubPath, err)
	}
	// node.pub: the Ed25519 key first (the TLS key), optionally one ML-DSA-65 key, nothing else
	if len(keys) == 0 || len(keys) > 2 || keys[0].Algorithm != pubkey.Ed25519 || (len(keys) == 2 && keys[1].Algorithm != pubkey.MLDSA65) {
		return Identity{}, fmt.Errorf("%s: expected an Ed25519 key, optionally followed by one ML-DSA-65 key", pubPath)
	}
	key := keys[0]
	// node.pub must belong to node.key (and node.mldsa.key): the identity others pin is the one that signs
	priv, err := loadPrivate(keyPath)
	if err != nil {
		return Identity{}, err
	}
	if p, _ := key.Ed25519(); !p.Equal(priv.Public()) {
		return Identity{}, fmt.Errorf("%s does not belong to %s", PubFile, KeyFile)
	}
	sk, err := LoadPQKey(dir)
	if err != nil {
		return Identity{}, err
	}
	switch {
	case len(keys) == 2 && sk == nil:
		return Identity{}, fmt.Errorf("%s lists an ML-DSA-65 key but %s is missing", PubFile, PQKeyFile)
	case len(keys) == 1 && sk != nil:
		return Identity{}, fmt.Errorf("%s exists but %s does not list it", PQKeyFile, PubFile)
	case sk != nil:
		if mine, err := pqsig.PublicKey(sk); err != nil || !mine.Equal(keys[1]) {
			return Identity{}, fmt.Errorf("%s does not belong to %s", PubFile, PQKeyFile)
		}
	}
	return Identity{Keys: keys, PublicKeyPEM: string(key.PEM()), SetFP: pubkey.SetFingerprint(keys)}, nil
}

func loadPrivate(path string) (ed25519.PrivateKey, error) {
	raw, err := os.ReadFile(path)
	if err != nil {
		return nil, err
	}
	blk, rest := pem.Decode(raw)
	if blk == nil || blk.Type != "PRIVATE KEY" || len(strings.TrimSpace(string(rest))) != 0 {
		return nil, fmt.Errorf("%s: not a single PRIVATE KEY block", path)
	}
	k, err := x509.ParsePKCS8PrivateKey(blk.Bytes)
	if err != nil {
		return nil, fmt.Errorf("%s: %w", path, err)
	}
	priv, ok := k.(ed25519.PrivateKey)
	if !ok {
		return nil, fmt.Errorf("%s: not an Ed25519 key", path)
	}
	return priv, nil
}

// Certificate returns the TLS certificate of the identity key: the stored one while it matches the key and has more than 30 days left,
// otherwise a new self-signed one for the same key (so peers that pinned the key keep trusting it). now is injectable for tests.
func Certificate(dir string, now time.Time) (tls.Certificate, error) {
	if _, err := EnsureIdentity(dir); err != nil {
		return tls.Certificate{}, err
	}
	priv, err := loadPrivate(filepath.Join(dir, KeyFile))
	if err != nil {
		return tls.Certificate{}, err
	}
	path := filepath.Join(dir, CertFile)
	if raw, err := os.ReadFile(path); err == nil {
		if blk, _ := pem.Decode(raw); blk != nil && blk.Type == "CERTIFICATE" {
			if c, err := x509.ParseCertificate(blk.Bytes); err == nil {
				if pk, ok := c.PublicKey.(ed25519.PublicKey); ok && pk.Equal(priv.Public()) && c.NotAfter.After(now.Add(30*24*time.Hour)) && c.NotBefore.Before(now) {
					return tls.Certificate{Certificate: [][]byte{blk.Bytes}, PrivateKey: priv}, nil
				}
			}
		}
	}
	host, _ := os.Hostname()
	cert, err := tlspolicy.SelfSigned(priv, "nexusd-"+host, now)
	if err != nil {
		return tls.Certificate{}, err
	}
	if err := fsutil.WriteAtomic(path, pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: cert.Certificate[0]}), 0o644); err != nil {
		return tls.Certificate{}, err
	}
	return cert, nil
}

// LoadJoined returns the join state, or nil if the node has not joined.
func LoadJoined(dir string) (*Joined, error) {
	data, err := os.ReadFile(filepath.Join(dir, JoinedFile))
	if errors.Is(err, os.ErrNotExist) {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}
	var j Joined
	if err := json.Unmarshal(data, &j); err != nil {
		return nil, fmt.Errorf("%s: %w", JoinedFile, err)
	}
	return &j, nil
}

// Activate marks the joined node active (node.activate, after the baseline check) and drops the join proof: the check value has done its job.
func Activate(dir string, now time.Time) (*Joined, error) {
	j, err := LoadJoined(dir)
	if err != nil {
		return nil, err
	}
	if j == nil {
		return nil, errors.New("node has not joined")
	}
	if j.Active {
		return j, nil
	}
	j.Active, j.ActivatedAt = true, now.UTC().Format(time.RFC3339)
	data, err := json.MarshalIndent(j, "", "  ")
	if err != nil {
		return nil, err
	}
	if err := fsutil.WriteAtomic(filepath.Join(dir, JoinedFile), data, 0o640); err != nil {
		return nil, err
	}
	if err := os.Remove(filepath.Join(dir, JoinProofFile)); err != nil && !errors.Is(err, os.ErrNotExist) {
		return nil, err
	}
	if err := clearRekey(dir); err != nil { // the new identity is admitted: the previous key has done its job
		return nil, err
	}
	return j, nil
}

// Info assembles the identity part of node.info for the state directory.
// The caller overrides version, channel, backend and capacity as needed.
func Info(dir, mode string) (ops.NodeInfo, error) {
	id, err := EnsureIdentity(dir)
	if err != nil {
		return ops.NodeInfo{}, err
	}
	j, err := LoadJoined(dir)
	if err != nil {
		return ops.NodeInfo{}, err
	}
	host, _ := os.Hostname()
	total, _ := memory()
	keys := make([]string, len(id.Keys))
	for i, k := range id.Keys {
		keys[i] = string(k.PEM())
	}
	return ops.NodeInfo{
		NodeID: ID(dir), Hostname: host, Version: ops.DefaultVersion, Channel: ops.DefaultChannel, Backend: "",
		PublicKey: id.PublicKeyPEM, Keys: keys, Fingerprint: id.Fingerprint(), APILevel: ops.APILevel,
		Mode: mode, Joined: j != nil, Active: j != nil && j.Active, CPUCount: runtime.NumCPU(), MemoryTotalMB: total,
		UptimeSeconds: Uptime(),
	}, nil
}

// Uptime reads the host uptime from /proc (0 if unavailable).
func Uptime() int64 {
	data, err := os.ReadFile("/proc/uptime")
	if err != nil {
		return 0
	}
	var f float64
	fmt.Sscanf(string(data), "%f", &f)
	return int64(f)
}

// memory returns total and available memory in MB from /proc/meminfo.
func memory() (total, avail int) {
	data, err := os.ReadFile("/proc/meminfo")
	if err != nil {
		return 0, 0
	}
	for _, l := range strings.Split(string(data), "\n") {
		fmt.Sscanf(l, "MemTotal: %d kB", &total)
		fmt.Sscanf(l, "MemAvailable: %d kB", &avail)
	}
	return total / 1024, avail / 1024
}

func writePEM(path, typ string, der []byte, mode os.FileMode) error {
	f, err := os.OpenFile(path, os.O_WRONLY|os.O_CREATE|os.O_EXCL, mode)
	if err != nil {
		return err
	}
	if err := pem.Encode(f, &pem.Block{Type: typ, Bytes: der}); err != nil {
		f.Close()
		return err
	}
	return f.Close()
}

func writePEMReplace(path, typ string, der []byte, mode os.FileMode) error {
	return fsutil.WriteAtomic(path, pem.EncodeToMemory(&pem.Block{Type: typ, Bytes: der}), mode)
}

// ID returns the node id for events: the id assigned at join, or a stable
// fingerprint of the node key for a standalone node.
func ID(dir string) string {
	if j, err := LoadJoined(dir); err == nil && j != nil && j.NodeID != "" {
		return j.NodeID
	}
	if data, err := os.ReadFile(filepath.Join(dir, PubFile)); err == nil {
		sum := sha256.Sum256(data)
		return "node_" + hex.EncodeToString(sum[:])[:16]
	}
	return "node_unknown"
}

// Decommission removes the join state, the join proof and the pinned relay key (node.decommission); the worker listener is closed by the
// caller. The node identity keys stay (they identify the host, not the membership).
func Decommission(dir, peerTLSPath string) error {
	if peerTLSPath == "" {
		peerTLSPath = filepath.Join(dir, PeerTLSFile)
	}
	for _, f := range []string{filepath.Join(dir, JoinedFile), filepath.Join(dir, JoinProofFile), peerTLSPath, filepath.Join(dir, PrevKeyFile), filepath.Join(dir, PrevPQKeyFile), filepath.Join(dir, RekeyFile)} {
		if err := os.Remove(f); err != nil && !errors.Is(err, os.ErrNotExist) {
			return err
		}
	}
	return nil
}
