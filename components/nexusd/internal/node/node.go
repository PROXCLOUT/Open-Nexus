// Package node holds the identity of a nexusd host (Ed25519 key, WireGuard
// key, join state) and the local "join" flow. No SSH, no shell: a worker
// registers itself at the control plane with a one-time token.
package node

import (
	"crypto/ecdh"
	"crypto/ed25519"
	"crypto/rand"
	"crypto/sha256"
	"crypto/x509"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"encoding/pem"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"runtime"
	"strings"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// File names inside the state directory.
const (
	KeyFile       = "node.key"       // Ed25519, PKCS#8 PEM, 0600
	PubFile       = "node.pub"       // Ed25519, SPKI PEM
	WGKeyFile     = "wireguard.key"  // X25519 private key, base64, 0600
	JoinedFile    = "node.json"      // join state; its existence means "joined"
	WireguardFile = "wireguard.json" // WireGuard parameters from the control plane (no private key)
)

// Identity is the public part of the node identity.
type Identity struct {
	PublicKeyPEM       string
	WireguardPublicKey string // base64
}

// Joined is the state written by a successful join.
type Joined struct {
	NodeID       string   `json:"nodeId"`
	Name         string   `json:"name"`
	Roles        []string `json:"roles"`
	NexusdListen string   `json:"nexusdListen"`
	ControlPlane string   `json:"controlPlane"`
	JoinedAt     string   `json:"joinedAt"`
}

// EnsureIdentity loads or creates the Ed25519 and WireGuard key pairs in dir.
// Private keys never leave the node.
func EnsureIdentity(dir string) (Identity, error) {
	if err := os.MkdirAll(dir, 0o750); err != nil {
		return Identity{}, err
	}
	var id Identity
	keyPath, pubPath := filepath.Join(dir, KeyFile), filepath.Join(dir, PubFile)
	if _, err := os.Stat(keyPath); errors.Is(err, os.ErrNotExist) {
		pub, priv, err := ed25519.GenerateKey(rand.Reader)
		if err != nil {
			return id, err
		}
		privDER, err := x509.MarshalPKCS8PrivateKey(priv)
		if err != nil {
			return id, err
		}
		pubDER, err := x509.MarshalPKIXPublicKey(pub)
		if err != nil {
			return id, err
		}
		if err := writePEM(keyPath, "PRIVATE KEY", privDER, 0o600); err != nil {
			return id, err
		}
		if err := writePEMReplace(pubPath, "PUBLIC KEY", pubDER, 0o644); err != nil {
			return id, err
		}
	} else if err != nil {
		return id, err
	}
	pubPEM, err := os.ReadFile(pubPath)
	if err != nil {
		return id, err
	}
	id.PublicKeyPEM = string(pubPEM)

	wgPath := filepath.Join(dir, WGKeyFile)
	raw, err := os.ReadFile(wgPath)
	if errors.Is(err, os.ErrNotExist) {
		k, err := ecdh.X25519().GenerateKey(rand.Reader)
		if err != nil {
			return id, err
		}
		raw = []byte(base64.StdEncoding.EncodeToString(k.Bytes()) + "\n")
		f, err := os.OpenFile(wgPath, os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0o600)
		if err != nil {
			return id, err
		}
		if _, err := f.Write(raw); err != nil {
			f.Close()
			return id, err
		}
		if err := f.Close(); err != nil {
			return id, err
		}
	} else if err != nil {
		return id, err
	}
	b, err := base64.StdEncoding.DecodeString(strings.TrimSpace(string(raw)))
	if err != nil {
		return id, fmt.Errorf("%s: %w", wgPath, err)
	}
	k, err := ecdh.X25519().NewPrivateKey(b)
	if err != nil {
		return id, fmt.Errorf("%s: %w", wgPath, err)
	}
	id.WireguardPublicKey = base64.StdEncoding.EncodeToString(k.PublicKey().Bytes())
	return id, nil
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
	return ops.NodeInfo{
		Hostname: host, Version: ops.DefaultVersion, Channel: ops.DefaultChannel, Backend: "",
		PublicKey: id.PublicKeyPEM, WireguardPublicKey: id.WireguardPublicKey,
		Mode: mode, Joined: j != nil, CPUCount: runtime.NumCPU(), MemoryTotalMB: total,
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
	return writeFileAtomic(path, pem.EncodeToMemory(&pem.Block{Type: typ, Bytes: der}), mode)
}

// writeFileAtomic writes via temp file and rename.
func writeFileAtomic(path string, data []byte, mode os.FileMode) error {
	tmp, err := os.CreateTemp(filepath.Dir(path), ".tmp-*")
	if err != nil {
		return err
	}
	defer os.Remove(tmp.Name())
	if err := tmp.Chmod(mode); err != nil {
		tmp.Close()
		return err
	}
	if _, err := tmp.Write(data); err != nil {
		tmp.Close()
		return err
	}
	if err := tmp.Sync(); err != nil {
		tmp.Close()
		return err
	}
	if err := tmp.Close(); err != nil {
		return err
	}
	return os.Rename(tmp.Name(), path)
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

// Decommission removes the join state and the WireGuard configuration
// (node.decommission). The node identity keys stay.
func Decommission(dir string) error {
	for _, f := range []string{JoinedFile, WireguardFile} {
		if err := os.Remove(filepath.Join(dir, f)); err != nil && !errors.Is(err, os.ErrNotExist) {
			return err
		}
	}
	return nil
}
