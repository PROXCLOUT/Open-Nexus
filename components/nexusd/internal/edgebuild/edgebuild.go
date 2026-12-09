// Package edgebuild reads what the reproducible edge Caddy build (components/edge-caddy) declares and produces:
//
//   - pins.json: the pinned versions and source hashes (validated here, compared with the files by the tests and by build.sh),
//   - caddy.entry.json + caddy.entry.json.sig: the store/feed entry of the built binary, signed with Ed25519 over the raw
//     bytes (Base64 signature, as contracts/update-feed.md). nexusd verifies the signature and the SHA-256 of the binary
//     before it puts the binary into p-edge.
package edgebuild

import (
	"bytes"
	"crypto/ed25519"
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"regexp"
	"strings"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/pqsig"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pubkey"
)

var (
	semver    = regexp.MustCompile(`^v[0-9]+\.[0-9]+\.[0-9]+$`)
	goVersion = regexp.MustCompile(`^[0-9]+\.[0-9]+(\.[0-9]+)?$`)
	crsRe     = regexp.MustCompile(`^[0-9]{1,2}\.[0-9]{1,2}\.[0-9]{1,3}$`)
	hexSHA    = regexp.MustCompile(`^[0-9a-f]{64}$`)
)

// Module is a pinned Go module.
type Module struct {
	Path       string `json:"path"`
	Version    string `json:"version"`
	CRSVersion string `json:"crsVersion,omitempty"`
}

// Pins is pins.json.
type Pins struct {
	Schema   int `json:"schema"`
	Artifact struct {
		Name        string `json:"name"`
		Role        string `json:"role"`
		InstallPath string `json:"installPath"`
		GOOS        string `json:"goos"`
		GOARCH      string `json:"goarch"`
	} `json:"artifact"`
	Toolchain struct {
		Go         string   `json:"go"`
		CGO        bool     `json:"cgo"`
		BuildFlags []string `json:"buildFlags"`
		GoProxy    string   `json:"goproxy"`
		GoSumDB    string   `json:"gosumdb"`
	} `json:"toolchain"`
	Modules         map[string]Module `json:"modules"`
	Embedded        map[string]Module `json:"embedded"`
	Sources         map[string]string `json:"sources"`
	RequiredModules []string          `json:"requiredModules"`
}

// ParsePins decodes and checks pins.json (unknown fields are refused).
func ParsePins(raw []byte) (Pins, error) {
	var p Pins
	dec := json.NewDecoder(bytes.NewReader(raw))
	dec.DisallowUnknownFields()
	if err := dec.Decode(&p); err != nil {
		return p, fmt.Errorf("pins.json: %w", err)
	}
	return p, p.Validate()
}

// LoadPins reads and checks the file.
func LoadPins(path string) (Pins, error) {
	raw, err := os.ReadFile(path)
	if err != nil {
		return Pins{}, err
	}
	return ParsePins(raw)
}

// Validate checks that everything the build needs is pinned exactly.
func (p Pins) Validate() error {
	if p.Schema != 1 {
		return errors.New("pins.json: unknown schema")
	}
	if p.Artifact.Name == "" || p.Artifact.Role != "edge" || !strings.HasPrefix(p.Artifact.InstallPath, "/") || p.Artifact.GOOS != "linux" || p.Artifact.GOARCH == "" {
		return errors.New("pins.json: artifact incomplete")
	}
	if !goVersion.MatchString(p.Toolchain.Go) || p.Toolchain.CGO {
		return errors.New("pins.json: toolchain must pin the Go version and build without cgo")
	}
	flags := strings.Join(p.Toolchain.BuildFlags, " ")
	for _, want := range []string{"-trimpath", "-buildvcs=false", "-buildid="} {
		if !strings.Contains(flags, want) {
			return fmt.Errorf("pins.json: build flag %s is required for a reproducible build", want)
		}
	}
	if !strings.HasPrefix(p.Toolchain.GoProxy, "https://") || p.Toolchain.GoSumDB == "" || p.Toolchain.GoSumDB == "off" {
		return errors.New("pins.json: module proxy over https and a checksum database are required")
	}
	want := map[string]string{"caddy": "github.com/caddyserver/caddy/v2", "waf": "github.com/corazawaf/coraza-caddy/v2", "dnsCloudflare": "github.com/caddy-dns/cloudflare"}
	for k, path := range want {
		m, ok := p.Modules[k]
		if !ok || m.Path != path || !semver.MatchString(m.Version) {
			return fmt.Errorf("pins.json: module %s must be %s at an exact version", k, path)
		}
	}
	if len(p.Modules) != len(want) {
		return errors.New("pins.json: unexpected module (the edge Caddy carries exactly three)")
	}
	for k, path := range map[string]string{"coraza": "github.com/corazawaf/coraza/v3", "coreRuleSet": "github.com/corazawaf/coraza-coreruleset/v4"} {
		m, ok := p.Embedded[k]
		if !ok || m.Path != path || !semver.MatchString(m.Version) {
			return fmt.Errorf("pins.json: embedded %s must be %s at an exact version", k, path)
		}
	}
	if !crsRe.MatchString(p.Embedded["coreRuleSet"].CRSVersion) {
		return errors.New("pins.json: crsVersion missing")
	}
	for _, f := range []string{"go.mod", "go.sum", "main.go"} {
		if !hexSHA.MatchString(p.Sources[f]) {
			return fmt.Errorf("pins.json: sha256 of %s missing", f)
		}
	}
	need := map[string]bool{"http.handlers.waf": false, "dns.providers.cloudflare": false, "tls.issuance.acme": false}
	for _, m := range p.RequiredModules {
		if _, ok := need[m]; ok {
			need[m] = true
		}
	}
	for m, ok := range need {
		if !ok {
			return fmt.Errorf("pins.json: requiredModules lacks %s", m)
		}
	}
	return nil
}

// Entry is caddy.entry.json, the store/feed entry of one built binary.
type Entry struct {
	Schema        int               `json:"schema"`
	Kind          string            `json:"kind"`
	Name          string            `json:"name"`
	Role          string            `json:"role"`
	InstallPath   string            `json:"installPath"`
	GOOS          string            `json:"goos"`
	GOARCH        string            `json:"goarch"`
	SHA256        string            `json:"sha256"`
	Size          int64             `json:"size"`
	Caddy         string            `json:"caddy"`
	WAF           string            `json:"waf"`
	DNSCloudflare string            `json:"dnsCloudflare"`
	Coraza        string            `json:"coraza"`
	CRS           string            `json:"crs"`
	Toolchain     string            `json:"toolchain"`
	Sources       map[string]string `json:"sources"`
	Modules       []string          `json:"modules"`
}

// Validate checks the shape of an entry.
func (e Entry) Validate() error {
	switch {
	case e.Schema != 1 || e.Kind != "platform-binary" || e.Role != "edge" || e.Name == "":
		return errors.New("edge entry: wrong kind")
	case !strings.HasPrefix(e.InstallPath, "/") || e.GOOS != "linux" || e.GOARCH == "":
		return errors.New("edge entry: wrong target")
	case !hexSHA.MatchString(e.SHA256) || e.Size < 1:
		return errors.New("edge entry: sha256 or size missing")
	case !semver.MatchString(e.Caddy) || !semver.MatchString(e.WAF) || !semver.MatchString(e.DNSCloudflare) || !semver.MatchString(e.Coraza) || !crsRe.MatchString(e.CRS):
		return errors.New("edge entry: versions missing")
	}
	return nil
}

// CoreVersion is the text of waf.config.set's `coreVersion`.
func (e Entry) CoreVersion() string {
	return "coraza " + strings.TrimPrefix(e.Coraza, "v") + ", crs " + e.CRS
}

// LoadEntry reads the entry, verifies `<path>.sig` with the Ed25519 public key in pubkeyPEM and checks the shape. HP-08: if the key file
// also holds an ML-DSA-65 key, `<path>.mldsa.sig` (Base64, like .sig) must verify too; there is no fallback to Ed25519 alone.
func LoadEntry(path, pubkeyPEM string) (Entry, error) {
	raw, err := os.ReadFile(path)
	if err != nil {
		return Entry{}, err
	}
	sigText, err := os.ReadFile(path + ".sig")
	if err != nil {
		return Entry{}, fmt.Errorf("edge entry signature: %w", err)
	}
	keyRaw, err := os.ReadFile(pubkeyPEM)
	if err != nil {
		return Entry{}, err
	}
	pqText, err := os.ReadFile(path + ".mldsa.sig")
	if err != nil && !errors.Is(err, os.ErrNotExist) {
		return Entry{}, fmt.Errorf("edge entry ML-DSA-65 signature: %w", err)
	}
	if err := verifyHybrid(raw, sigText, pqText, keyRaw); err != nil {
		return Entry{}, err
	}
	var e Entry
	dec := json.NewDecoder(bytes.NewReader(raw))
	dec.DisallowUnknownFields()
	if err := dec.Decode(&e); err != nil {
		return Entry{}, fmt.Errorf("edge entry: %w", err)
	}
	return e, e.Validate()
}

func verify(msg, sigB64, pubPEM []byte) error { return verifyHybrid(msg, sigB64, nil, pubPEM) }

// verifyHybrid: the store key file holds exactly one Ed25519 key and at most one ML-DSA-65 key, nothing else (HP-23, HP-08).
func verifyHybrid(msg, sigB64, pqB64, pubPEM []byte) error {
	keys, err := pubkey.ParseMany(pubPEM, pubkey.Ed25519, pubkey.MLDSA65)
	if err != nil {
		return fmt.Errorf("edge entry: public key: %w", err)
	}
	var nEd, nPQ int
	for _, k := range keys {
		if k.Algorithm == pubkey.Ed25519 {
			nEd++
		} else {
			nPQ++
		}
	}
	if nEd != 1 || nPQ > 1 {
		return errors.New("edge entry: public key: want exactly one Ed25519 key and at most one ML-DSA-65 key")
	}
	v, err := pqsig.NewVerifier(keys)
	if err != nil {
		return fmt.Errorf("edge entry: public key: %w", err)
	}
	sig, err := base64.StdEncoding.DecodeString(strings.TrimSpace(string(sigB64)))
	if err != nil || len(sig) != ed25519.SignatureSize {
		return errors.New("edge entry: malformed signature")
	}
	var pq []byte
	if len(bytes.TrimSpace(pqB64)) > 0 {
		if pq, err = base64.StdEncoding.DecodeString(strings.TrimSpace(string(pqB64))); err != nil {
			return errors.New("edge entry: malformed ML-DSA-65 signature")
		}
	}
	switch err := v.Verify(msg, sig, pq); {
	case err == nil:
		return nil
	case errors.Is(err, pqsig.ErrPQMissing):
		return errors.New("edge entry: the store key requires the ML-DSA-65 signature (.mldsa.sig)")
	default:
		return errors.New("edge entry: signature does not match")
	}
}

// FileSHA256 hashes a file (streaming).
func FileSHA256(path string) (string, int64, error) {
	f, err := os.Open(path)
	if err != nil {
		return "", 0, err
	}
	defer f.Close()
	h := sha256.New()
	n, err := io.Copy(h, f)
	return hex.EncodeToString(h.Sum(nil)), n, err
}

// VerifyBytes checks binary content already in memory against the entry.
func (e Entry) VerifyBytes(b []byte) error {
	sum := sha256.Sum256(b)
	if hex.EncodeToString(sum[:]) != e.SHA256 || int64(len(b)) != e.Size {
		return errors.New("the edge Caddy binary does not match its signed entry")
	}
	return nil
}

// VerifyBinary checks the binary against the entry.
func (e Entry) VerifyBinary(path string) error {
	sum, n, err := FileSHA256(path)
	if err != nil {
		return err
	}
	if sum != e.SHA256 || n != e.Size {
		return errors.New("the edge Caddy binary does not match its signed entry")
	}
	return nil
}
