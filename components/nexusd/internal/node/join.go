package node

import (
	"bytes"
	"context"
	"crypto/ed25519"
	"crypto/x509"
	"encoding/json"
	"encoding/pem"
	"errors"
	"fmt"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/fsutil"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/tlspolicy"
	"io"
	"net/http"
	"net/url"
	"os"
	"path/filepath"
	"runtime"
	"strings"
	"time"
)

// JoinOptions configure Join.
type JoinOptions struct {
	ControlPlane string // base URL of the control plane, e.g. https://panel.example.com
	Token        string // one-time join token (nxjt_...)
	StateDir     string
	TrustedKeys  string // PEM file that receives the control-plane public key
	Hostname     string // optional name suggestion
	Endpoint     string // optional public WireGuard endpoint host:port
	InsecureDev  bool   // allow http:// (development only)
	Client       *http.Client
}

type registration struct {
	Token              string   `json:"token"`
	Hostname           string   `json:"hostname,omitempty"`
	NexusdPublicKey    string   `json:"nexusdPublicKey"`
	WireguardPublicKey string   `json:"wireguardPublicKey"`
	Endpoint           *string  `json:"endpoint"`
	HostInfo           hostInfo `json:"hostInfo"`
}

type hostInfo struct {
	Version       string `json:"version"`
	CPUCount      int    `json:"cpuCount"`
	MemoryTotalMB int    `json:"memoryTotalMB"`
}

// RegistrationResult mirrors NodeRegistrationResult of contracts/openapi.yaml.
type RegistrationResult struct {
	NodeID    string   `json:"nodeId"`
	Name      string   `json:"name"`
	Roles     []string `json:"roles"`
	Wireguard struct {
		Address          string   `json:"address"`
		PeerPublicKey    string   `json:"peerPublicKey"`
		Endpoint         string   `json:"endpoint"`
		AllowedIPs       []string `json:"allowedIps"`
		KeepaliveSeconds int      `json:"keepaliveSeconds"`
	} `json:"wireguard"`
	ControlPlanePublicKey string `json:"controlPlanePublicKey"`
	NexusdListen          string `json:"nexusdListen"`
}

// registerURL validates the control-plane URL and returns the register endpoint.
func registerURL(base string, insecureDev bool) (string, error) {
	u, err := url.Parse(base)
	if err != nil || u.Host == "" || u.User != nil || u.RawQuery != "" || u.Fragment != "" {
		return "", errors.New("invalid control plane URL")
	}
	switch u.Scheme {
	case "https":
	case "http":
		if !insecureDev {
			return "", errors.New("refusing http:// control plane URL: the join token would travel in clear text (use https, or --insecure-dev for local development only)")
		}
	default:
		return "", errors.New("control plane URL must be https://")
	}
	u.Path = strings.TrimRight(u.Path, "/") + "/api/v1/nodes/register"
	return u.String(), nil
}

// Join registers this node at the control plane. It generates the key pairs
// if missing, sends the one-time token, writes the returned control-plane
// public key to the trusted keys file and the assigned node id to the state
// directory. WireGuard is not configured here; its parameters are stored in
// wireguard.json for the host image to apply.
func Join(ctx context.Context, o JoinOptions) (*RegistrationResult, error) {
	if o.Token == "" {
		return nil, errors.New("--token is required")
	}
	endpoint, err := registerURL(o.ControlPlane, o.InsecureDev)
	if err != nil {
		return nil, err
	}
	if j, err := LoadJoined(o.StateDir); err != nil {
		return nil, err
	} else if j != nil {
		return nil, fmt.Errorf("this node already joined as %s (%s)", j.NodeID, j.Name)
	}
	id, err := EnsureIdentity(o.StateDir)
	if err != nil {
		return nil, err
	}
	total, _ := memory()
	reg := registration{
		Token: o.Token, Hostname: o.Hostname, NexusdPublicKey: id.PublicKeyPEM, WireguardPublicKey: id.WireguardPublicKey,
		HostInfo: hostInfo{Version: "0.1.0", CPUCount: runtime.NumCPU(), MemoryTotalMB: total},
	}
	if o.Endpoint != "" {
		reg.Endpoint = &o.Endpoint
	}
	body, err := json.Marshal(reg)
	if err != nil {
		return nil, err
	}

	client := o.Client
	if client == nil {
		// both ends are ours (the control plane sits behind our edge): hybrid-only, TLS 1.3
		client = &http.Client{Timeout: 30 * time.Second, Transport: &http.Transport{Proxy: http.ProxyFromEnvironment, TLSClientConfig: tlspolicy.Client(true), TLSHandshakeTimeout: 15 * time.Second}}
	}
	c := *client // never follow redirects: the token must go only where the operator pointed us
	c.CheckRedirect = func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, endpoint, bytes.NewReader(body))
	if err != nil {
		return nil, err
	}
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("Accept", "application/json")
	resp, err := c.Do(req)
	if err != nil {
		var ue *url.Error
		if errors.As(err, &ue) {
			err = ue.Err // url.Error would repeat the URL
		}
		return nil, fmt.Errorf("register: %w", err)
	}
	defer resp.Body.Close()
	data, err := io.ReadAll(io.LimitReader(resp.Body, 1<<20))
	if err != nil {
		return nil, err
	}
	if resp.StatusCode != http.StatusCreated {
		var p struct {
			Code string `json:"code"`
		}
		json.Unmarshal(data, &p)
		return nil, fmt.Errorf("control plane rejected the registration: HTTP %d %s", resp.StatusCode, p.Code)
	}
	var res RegistrationResult
	if err := json.Unmarshal(data, &res); err != nil {
		return nil, fmt.Errorf("invalid registration response: %w", err)
	}
	if res.NodeID == "" || res.NexusdListen == "" {
		return nil, errors.New("invalid registration response: nodeId or nexusdListen missing")
	}
	cpKey, err := publicKeyPEM(res.ControlPlanePublicKey)
	if err != nil {
		return nil, fmt.Errorf("invalid registration response: controlPlanePublicKey: %w", err)
	}

	if err := addTrustedKey(o.TrustedKeys, cpKey); err != nil {
		return nil, err
	}
	wg, _ := json.MarshalIndent(res.Wireguard, "", "  ")
	if err := fsutil.WriteAtomic(filepath.Join(o.StateDir, WireguardFile), wg, 0o640); err != nil {
		return nil, err
	}
	state, _ := json.MarshalIndent(Joined{
		NodeID: res.NodeID, Name: res.Name, Roles: res.Roles, NexusdListen: res.NexusdListen,
		ControlPlane: strings.TrimRight(o.ControlPlane, "/"), JoinedAt: time.Now().UTC().Format(time.RFC3339),
	}, "", "  ")
	// written last: its existence marks the node as joined
	if err := fsutil.WriteAtomic(filepath.Join(o.StateDir, JoinedFile), state, 0o640); err != nil {
		return nil, err
	}
	return &res, nil
}

// publicKeyPEM checks that s is exactly one Ed25519 SPKI public key in PEM
// and returns it normalised.
func publicKeyPEM(s string) ([]byte, error) {
	blk, rest := pem.Decode([]byte(s))
	if blk == nil || blk.Type != "PUBLIC KEY" || len(bytes.TrimSpace(rest)) != 0 {
		return nil, errors.New("not a single PUBLIC KEY PEM block")
	}
	pub, err := x509.ParsePKIXPublicKey(blk.Bytes)
	if err != nil {
		return nil, err
	}
	if _, ok := pub.(ed25519.PublicKey); !ok {
		return nil, errors.New("not an Ed25519 key")
	}
	return pem.EncodeToMemory(blk), nil
}

// addTrustedKey appends key to the trusted keys file unless already present.
func addTrustedKey(path string, key []byte) error {
	if err := os.MkdirAll(filepath.Dir(path), 0o755); err != nil {
		return err
	}
	existing, err := os.ReadFile(path)
	if err != nil && !errors.Is(err, os.ErrNotExist) {
		return err
	}
	if bytes.Contains(existing, key) {
		return nil
	}
	if len(existing) > 0 && !bytes.HasSuffix(existing, []byte("\n")) {
		existing = append(existing, '\n')
	}
	return fsutil.WriteAtomic(path, append(existing, key...), 0o644)
}
