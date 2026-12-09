package node

import (
	"bytes"
	"crypto/hmac"
	"crypto/sha256"
	"crypto/subtle"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/netip"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"sync"
	"time"
	"unicode/utf8"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/fsutil"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pubkey"
)

// The join file (ADR-0029): the operator carries it from the panel to the new server. `nexusd join --file` checks and applies it WITHOUT any
// network connection: trust comes from the file as the operator transported it, and from the fingerprint comparison before admission.
const (
	// FilePrefix starts the single line of a join file; the version is part of it.
	FilePrefix = "nxjoin1."
	// MaxFileBytes bounds the file.
	MaxFileBytes = 16 << 10
	// MaxLifetime is the longest validity of a token; ClockSkew is tolerated on top because the two clocks are not the same.
	MaxLifetime = 60 * time.Minute
	ClockSkew   = 2 * time.Minute
	// WorkerPort is the port of the worker listener.
	WorkerPort = 7701
	// MaxProofAnswers is how often the worker answers the join proof for one join file.
	MaxProofAnswers = 5
	// ExporterLabel is the TLS exporter label that binds the join proof to the channel.
	ExporterLabel = "EXPORTER-opennexus-join-v1"

	checkValuePrefix = "nxjoin-v1"
)

// DefaultBridge is the cell bridge of every node (never routed between nodes); a worker address inside it is refused.
var DefaultBridge = netip.MustParsePrefix("10.77.0.0/24")

// File is the content of a join file.
type File struct {
	V                int      `json:"v"`
	NodeID           string   `json:"nodeId"`
	Name             string   `json:"name"`
	Roles            []string `json:"roles"`
	Address          string   `json:"address"`
	Token            string   `json:"token"`
	ExpiresAt        string   `json:"expiresAt"`
	ControlPlaneKeys []string `json:"controlPlaneKeys"`
	RelayKeys        []string `json:"relayKeys"`
	PanelAddresses   []string `json:"panelAddresses"`
}

// Parsed is a join file that passed every check.
type Parsed struct {
	File
	Expires        time.Time
	AddrPort       netip.AddrPort
	ControlPlane   []pubkey.Key
	Relay          []pubkey.Key
	CheckValueHash [32]byte
}

var (
	nodeIDRe = regexp.MustCompile(`^[A-Za-z0-9_-]{8,64}$`)
	tokenRe  = regexp.MustCompile(`^[A-Za-z0-9_-]{43}$`) // 256 bit, base64url without padding
	nameRe   = regexp.MustCompile(`^[A-Za-z0-9 ._@-]{2,60}$`)
)

// CheckValue is SHA-256("nxjoin-v1" || token) over the token as written in the file (ASCII). The control plane stores only this value; the
// worker keeps it to answer the join proof.
func CheckValue(token string) [32]byte { return sha256.Sum256([]byte(checkValuePrefix + token)) }

// ParseFile checks a join file strictly. Nothing is trusted that is not named here: unknown or missing fields, a wrong version, an expired or too
// long token, a damaged key, an address inside the cell bridge, loopback or link-local: all are errors.
func ParseFile(raw []byte, now time.Time, bridge netip.Prefix) (*Parsed, error) {
	if len(raw) > MaxFileBytes {
		return nil, fmt.Errorf("join file larger than %d bytes", MaxFileBytes)
	}
	line := strings.TrimSpace(string(raw))
	if strings.ContainsAny(line, "\r\n \t") {
		return nil, errors.New("join file: more than one line")
	}
	body, ok := strings.CutPrefix(line, FilePrefix)
	if !ok {
		return nil, fmt.Errorf("join file: does not start with %q (damaged file or other version)", FilePrefix)
	}
	js, err := base64.RawURLEncoding.Strict().DecodeString(body)
	if err != nil {
		return nil, errors.New("join file: damaged (not base64url)")
	}
	if !utf8.Valid(js) {
		return nil, errors.New("join file: not UTF-8")
	}
	var f File
	dec := json.NewDecoder(bytes.NewReader(js))
	dec.DisallowUnknownFields()
	if err := dec.Decode(&f); err != nil {
		return nil, fmt.Errorf("join file: %w", err)
	}
	if _, err := dec.Token(); err != io.EOF {
		return nil, errors.New("join file: trailing data")
	}
	if f.V != 1 {
		return nil, fmt.Errorf("join file: version %d is not supported", f.V)
	}
	p := &Parsed{File: f}
	if !nodeIDRe.MatchString(f.NodeID) {
		return nil, errors.New("join file: invalid nodeId")
	}
	if !nameRe.MatchString(f.Name) {
		return nil, errors.New("join file: invalid name")
	}
	if len(f.Roles) == 0 || len(f.Roles) > len(WorkerRoles) {
		return nil, errors.New("join file: roles")
	}
	seen := map[string]bool{}
	for _, r := range f.Roles {
		known := false
		for _, w := range WorkerRoles {
			known = known || r == w
		}
		if !known || seen[r] {
			return nil, fmt.Errorf("join file: role %q is not allowed on a worker", r)
		}
		seen[r] = true
	}
	ap, err := ParseWorkerAddress(f.Address, bridge)
	if err != nil {
		return nil, fmt.Errorf("join file: %w", err)
	}
	p.AddrPort = ap
	if !tokenRe.MatchString(f.Token) {
		return nil, errors.New("join file: invalid token (already applied, or damaged)")
	}
	exp, err := time.Parse(time.RFC3339, f.ExpiresAt)
	if err != nil || !strings.HasSuffix(f.ExpiresAt, "Z") {
		return nil, errors.New("join file: expiresAt must be an RFC 3339 UTC time")
	}
	if !exp.After(now) {
		return nil, fmt.Errorf("join file: expired at %s; create a new one in the panel", f.ExpiresAt)
	}
	if exp.After(now.Add(MaxLifetime + ClockSkew)) {
		return nil, fmt.Errorf("join file: valid for more than %s", MaxLifetime)
	}
	p.Expires = exp
	if p.ControlPlane, err = parseKeys("controlPlaneKeys", f.ControlPlaneKeys); err != nil {
		return nil, err
	}
	if p.Relay, err = parseKeys("relayKeys", f.RelayKeys); err != nil {
		return nil, err
	}
	for _, c := range p.ControlPlane { // the signing key of the control plane and the transport key of the relay are two keys
		for _, r := range p.Relay {
			if c.Equal(r) {
				return nil, errors.New("join file: a key is listed as signing key and as transport key")
			}
		}
	}
	if n := len(f.PanelAddresses); n == 0 || n > 8 {
		return nil, errors.New("join file: panelAddresses must list 1 to 8 addresses")
	}
	for _, a := range f.PanelAddresses {
		ip, err := netip.ParseAddr(a)
		if err != nil || ip.Zone() != "" || ip.Unmap() != ip || ip.IsLoopback() || ip.IsUnspecified() || ip.IsMulticast() || ip.IsLinkLocalUnicast() {
			return nil, fmt.Errorf("join file: panel address %q is not usable", a)
		}
		if ip == ap.Addr() {
			return nil, errors.New("join file: the address of the worker is listed as address of the panel")
		}
	}
	p.CheckValueHash = CheckValue(f.Token)
	return p, nil
}

// ParseWorkerAddress checks `<IP>:7701`: an IP literal (a name is never resolved: DNS is no trust anchor), the worker port, and none of
// loopback, unspecified, multicast, link-local, or the cell bridge (HP-03 c: the first worker must never get the address of p-edge).
func ParseWorkerAddress(s string, bridge netip.Prefix) (netip.AddrPort, error) {
	ap, err := netip.ParseAddrPort(s)
	if err != nil {
		return netip.AddrPort{}, errors.New("address must be <IP>:7701 (an IP address, no name)")
	}
	ip := ap.Addr()
	if ip.Zone() != "" || ip.Unmap() != ip {
		return netip.AddrPort{}, errors.New("address: no zone and no IPv4-mapped IPv6 address")
	}
	if ap.Port() != WorkerPort {
		return netip.AddrPort{}, fmt.Errorf("address: the port must be %d", WorkerPort)
	}
	if ip.IsLoopback() || ip.IsUnspecified() || ip.IsMulticast() || ip.IsLinkLocalUnicast() || ip.IsLinkLocalMulticast() {
		return netip.AddrPort{}, errors.New("address: loopback, unspecified, multicast and link-local addresses are not allowed")
	}
	if !bridge.IsValid() {
		bridge = DefaultBridge
	}
	if bridge.Contains(ip) {
		return netip.AddrPort{}, fmt.Errorf("address: inside the cell bridge %s", bridge)
	}
	return ap, nil
}

func parseKeys(field string, in []string) ([]pubkey.Key, error) {
	if n := len(in); n == 0 || n > 8 {
		return nil, fmt.Errorf("join file: %s must list 1 to 8 keys", field)
	}
	var keys []pubkey.Key
	for _, p := range in {
		k, err := pubkey.ParseOne([]byte(p), pubkey.Ed25519, pubkey.MLDSA65) // MN-40: {Ed25519, ML-DSA-65}
		if err != nil {
			return nil, fmt.Errorf("join file: %s: %w", field, err)
		}
		for _, o := range keys {
			if o.Equal(k) {
				return nil, fmt.Errorf("join file: %s lists a key twice", field)
			}
		}
		keys = append(keys, k)
	}
	ed := false
	for _, k := range keys {
		ed = ed || k.Algorithm == pubkey.Ed25519
	}
	if !ed { // the classical half is always there: TLS pins it, and the hybrid rule needs both (pqsig)
		return nil, fmt.Errorf("join file: %s needs an Ed25519 key", field)
	}
	return keys, nil
}

// ApplyOptions configure Apply.
type ApplyOptions struct {
	File        string // path of the join file
	StateDir    string
	TrustedKeys string // trusted-keys.pem
	PeerTLS     string // peer-tls.pem (default <StateDir>/peer-tls.pem)
	Bridge      netip.Prefix
	Now         func() time.Time
}

// Result is what Apply reports for the operator.
type Result struct {
	NodeID, Name, Address   string
	NodeFingerprint         string // 64 hex
	ControlPlaneFingerprint string // 64 hex
	RelayFingerprint        string // 64 hex
	TokenRemoved            bool   // the token was deleted from the join file
}

// proofState is join-proof.json.
type proofState struct {
	CheckValue string `json:"checkValue"` // hex SHA-256("nxjoin-v1" || token)
	ExpiresAt  string `json:"expiresAt"`
	Answers    int    `json:"answers"`
}

// Apply checks the join file and applies it. It makes NO network connection. Everything is checked before the first byte is written; a file
// that is damaged, expired or already applied changes nothing. node.json is written last: its existence marks the node as joined.
func Apply(o ApplyOptions) (*Result, error) {
	now := time.Now
	if o.Now != nil {
		now = o.Now
	}
	if o.PeerTLS == "" {
		o.PeerTLS = filepath.Join(o.StateDir, PeerTLSFile)
	}
	raw, err := readJoinFile(o.File)
	if err != nil {
		return nil, err
	}
	p, err := ParseFile(raw, now(), o.Bridge)
	if err != nil {
		return nil, err
	}
	if j, err := LoadJoined(o.StateDir); err != nil {
		return nil, err
	} else if j != nil {
		return nil, fmt.Errorf("this node already joined as %s (%s); a join file is applied once", j.NodeID, j.Name)
	}
	cpPEM, relayPEM := joinPEM(p.ControlPlane), joinPEM(p.Relay)
	for path, want := range map[string][]byte{o.TrustedKeys: cpPEM, o.PeerTLS: relayPEM} {
		have, err := os.ReadFile(path)
		if errors.Is(err, os.ErrNotExist) {
			continue
		}
		if err != nil {
			return nil, err
		}
		if !bytes.Equal(have, want) {
			return nil, fmt.Errorf("%s exists and differs: it is not overwritten (remove it on purpose if this host is to be re-purposed)", path)
		}
	}
	id, err := EnsureIdentity(o.StateDir)
	if err != nil {
		return nil, fmt.Errorf("node identity: %w", err)
	}
	cv := hex.EncodeToString(p.CheckValueHash[:])
	proof, _ := json.MarshalIndent(proofState{CheckValue: cv, ExpiresAt: p.ExpiresAt}, "", "  ")
	state, _ := json.MarshalIndent(Joined{
		NodeID: p.NodeID, Name: p.Name, Roles: p.Roles, Address: p.AddrPort.String(), PanelAddresses: p.PanelAddresses,
		ControlPlaneFP: pubkey.Hex(pubkey.SetFingerprint(p.ControlPlane)), JoinedAt: now().UTC().Format(time.RFC3339),
	}, "", "  ")

	var written []string
	rollback := func() {
		for _, w := range written {
			os.Remove(w)
		}
	}
	for _, w := range []struct {
		path string
		data []byte
		mode os.FileMode
	}{
		{o.TrustedKeys, cpPEM, 0o644}, {o.PeerTLS, relayPEM, 0o644}, {filepath.Join(o.StateDir, JoinProofFile), proof, 0o600}, {filepath.Join(o.StateDir, JoinedFile), state, 0o640},
	} {
		if err := os.MkdirAll(filepath.Dir(w.path), 0o755); err != nil {
			rollback()
			return nil, err
		}
		_, statErr := os.Stat(w.path)
		existed := statErr == nil
		if err := fsutil.WriteAtomic(w.path, w.data, w.mode); err != nil {
			rollback()
			return nil, err
		}
		if !existed {
			written = append(written, w.path)
		}
	}
	// the token has done its job on this host: it goes from the file (the operator may keep the file for reference)
	stripped := p.File
	stripped.Token = ""
	js, _ := json.Marshal(stripped)
	tokenRemoved := fsutil.WriteAtomic(o.File, []byte(FilePrefix+base64.RawURLEncoding.EncodeToString(js)+"\n"), 0o600) == nil

	return &Result{
		NodeID: p.NodeID, Name: p.Name, Address: p.AddrPort.String(), NodeFingerprint: id.Fingerprint(),
		ControlPlaneFingerprint: pubkey.Hex(pubkey.SetFingerprint(p.ControlPlane)), RelayFingerprint: pubkey.Hex(pubkey.SetFingerprint(p.Relay)), TokenRemoved: tokenRemoved,
	}, nil
}

func joinPEM(keys []pubkey.Key) []byte {
	var out []byte
	for _, k := range keys {
		out = append(out, k.PEM()...)
	}
	return out
}

// readJoinFile reads the file: a regular file (no symlink), readable by the owner only (it carries a token), bounded.
func readJoinFile(path string) ([]byte, error) {
	fi, err := os.Lstat(path)
	if err != nil {
		return nil, err
	}
	if !fi.Mode().IsRegular() {
		return nil, errors.New("join file: not a regular file")
	}
	if fi.Mode().Perm()&0o077 != 0 {
		return nil, fmt.Errorf("join file: mode %04o; it carries a token, make it 0600 (chmod 600 %s)", fi.Mode().Perm(), path)
	}
	if fi.Size() > MaxFileBytes {
		return nil, fmt.Errorf("join file larger than %d bytes", MaxFileBytes)
	}
	return os.ReadFile(path)
}

// ErrProofRefused: the worker does not answer the join proof (no join file applied, expired, or answered too often).
var ErrProofRefused = errors.New("join proof refused")

// ErrProofExpired and ErrProofExhausted refine ErrProofRefused (both match it with errors.Is).
var (
	ErrProofExpired   = fmt.Errorf("%w: the join file has expired", ErrProofRefused)
	ErrProofExhausted = fmt.Errorf("%w: answered too often", ErrProofRefused)
)

var proofMu sync.Mutex

// ProofAnswers returns how often the join proof has been answered for the current join (for the event; 0 if none is in progress).
func ProofAnswers(dir string) (int, error) {
	proofMu.Lock()
	defer proofMu.Unlock()
	data, err := os.ReadFile(filepath.Join(dir, JoinProofFile))
	if err != nil {
		return 0, err
	}
	var st proofState
	if err := json.Unmarshal(data, &st); err != nil {
		return 0, err
	}
	return st.Answers, nil
}

// AnswerJoinProof is the worker side of the first contact (ADR-0029 step 4): HMAC-SHA256(check value, exporter || fingerprint of the key set).
// exporter comes from the TLS connection the question arrived on, so the answer is useless on any other connection. The answer is counted
// BEFORE it is given (fail closed); after expiry or MaxProofAnswers answers the worker is silent.
func AnswerJoinProof(dir string, now time.Time, exporter []byte, setFP [32]byte) ([]byte, error) {
	proofMu.Lock()
	defer proofMu.Unlock()
	path := filepath.Join(dir, JoinProofFile)
	data, err := os.ReadFile(path)
	if err != nil {
		return nil, fmt.Errorf("%w: no join in progress", ErrProofRefused)
	}
	var st proofState
	if err := json.Unmarshal(data, &st); err != nil {
		return nil, fmt.Errorf("%w: unreadable state", ErrProofRefused)
	}
	exp, err := time.Parse(time.RFC3339, st.ExpiresAt)
	if err != nil || !now.Before(exp) {
		return nil, ErrProofExpired
	}
	if st.Answers >= MaxProofAnswers {
		return nil, ErrProofExhausted
	}
	cv, err := hex.DecodeString(st.CheckValue)
	if err != nil || len(cv) != sha256.Size {
		return nil, fmt.Errorf("%w: unreadable state", ErrProofRefused)
	}
	st.Answers++
	out, _ := json.MarshalIndent(st, "", "  ")
	if err := fsutil.WriteAtomic(path, out, 0o600); err != nil {
		return nil, err
	}
	return JoinProofMAC(cv, exporter, setFP), nil
}

// JoinProofMAC is HMAC-SHA256(checkValue, exporter || setFP).
func JoinProofMAC(checkValue, exporter []byte, setFP [32]byte) []byte {
	m := hmac.New(sha256.New, checkValue)
	m.Write(exporter)
	m.Write(setFP[:])
	return m.Sum(nil)
}

// VerifyJoinProof is the other side (relay / control plane): it knows the token, derives the check value and compares in constant time with
// ITS OWN exporter of the connection. A proof from another connection does not match.
func VerifyJoinProof(token string, exporter []byte, setFP [32]byte, proof []byte) bool {
	cv := CheckValue(token)
	return subtle.ConstantTimeCompare(JoinProofMAC(cv[:], exporter, setFP), proof) == 1
}

// VerifyJoinProofCheckValue is VerifyJoinProof for the relay, which gets only the check value (64 hex) from the control plane: the control plane
// never keeps the token, and the check value is the HMAC key of the proof.
func VerifyJoinProofCheckValue(checkValueHex string, exporter []byte, setFP [32]byte, proof []byte) bool {
	cv, err := hex.DecodeString(checkValueHex)
	if err != nil || len(cv) != sha256.Size {
		return false
	}
	return subtle.ConstantTimeCompare(JoinProofMAC(cv, exporter, setFP), proof) == 1
}
