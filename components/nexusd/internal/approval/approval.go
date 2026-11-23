// Package approval verifies the second signature (N5): a WebAuthn assertion
// of a registered approver over one specific action on one specific target.
// nexusd checks it itself and does not trust the control plane for it.
package approval

import (
	"bytes"
	"crypto/ecdsa"
	"crypto/ed25519"
	"crypto/elliptic"
	"crypto/sha256"
	"crypto/subtle"
	"crypto/x509"
	"encoding/base64"
	"encoding/binary"
	"encoding/json"
	"encoding/pem"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"sync"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// MaxLifetime is the longest allowed validity of an approval.
const MaxLifetime = 10 * time.Minute

// Envelope is the "approval" field of a request.
type Envelope struct {
	Type              string `json:"type"`
	CredentialID      string `json:"credentialId"`
	ClientDataJSON    string `json:"clientDataJSON"`
	AuthenticatorData string `json:"authenticatorData"`
	Signature         string `json:"signature"`
	Nonce             string `json:"nonce"`
	NotAfter          string `json:"notAfter"`
}

// Approver is a registered approver (approvers.json).
type Approver struct {
	Name         string `json:"name"`
	CredentialID string `json:"credentialId"`
	PublicKey    string `json:"publicKey"` // SPKI PEM, ECDSA P-256 or Ed25519
	RPID         string `json:"rpId"`
	Origin       string `json:"origin"`
}

var (
	nameRe  = regexp.MustCompile(`^[A-Za-z0-9 ._@-]{1,64}$`)
	credRe  = regexp.MustCompile(`^[A-Za-z0-9_-]{1,1000}$`)
	nonceRe = regexp.MustCompile(`^[A-Za-z0-9_-]{16,128}$`)
	rpRe    = regexp.MustCompile(`^[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?$`)
)

// ParsePublicKey reads an SPKI PEM ECDSA P-256 or Ed25519 key.
func ParsePublicKey(p string) (any, error) {
	blk, _ := pem.Decode([]byte(p))
	if blk == nil || blk.Type != "PUBLIC KEY" {
		return nil, errors.New("not a PEM PUBLIC KEY")
	}
	k, err := x509.ParsePKIXPublicKey(blk.Bytes)
	if err != nil {
		return nil, err
	}
	switch t := k.(type) {
	case ed25519.PublicKey:
		return t, nil
	case *ecdsa.PublicKey:
		if t.Curve == elliptic.P256() {
			return t, nil
		}
	}
	return nil, errors.New("only ECDSA P-256 and Ed25519 keys are supported")
}

// Validate checks an approver entry.
func (a Approver) Validate() error {
	if !nameRe.MatchString(a.Name) || !credRe.MatchString(a.CredentialID) || !rpRe.MatchString(a.RPID) {
		return errors.New("invalid name, credentialId or rpId")
	}
	if !strings.HasPrefix(a.Origin, "https://") || len(a.Origin) > 255 || strings.ContainsAny(a.Origin, " \t\r\n") {
		return errors.New("origin must be an https:// origin")
	}
	_, err := ParsePublicKey(a.PublicKey)
	return err
}

// Store reads and writes the approvers file. Registration happens only
// here (console command or file edit), never through an operation.
type Store struct{ Path string }

// List returns the registered approvers (empty if the file is missing).
func (s Store) List() ([]Approver, error) {
	data, err := os.ReadFile(s.Path)
	if errors.Is(err, os.ErrNotExist) {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}
	var out []Approver
	if err := json.Unmarshal(data, &out); err != nil {
		return nil, fmt.Errorf("%s: %w", s.Path, err)
	}
	return out, nil
}

func (s Store) write(list []Approver) error {
	data, err := json.MarshalIndent(list, "", "  ")
	if err != nil {
		return err
	}
	if err := os.MkdirAll(filepath.Dir(s.Path), 0o750); err != nil {
		return err
	}
	return writeAtomic(s.Path, append(data, '\n'), 0o640)
}

// Add registers an approver; the credential id must be new.
func (s Store) Add(a Approver) error {
	if err := a.Validate(); err != nil {
		return err
	}
	list, err := s.List()
	if err != nil {
		return err
	}
	for _, x := range list {
		if x.CredentialID == a.CredentialID {
			return errors.New("credential already registered")
		}
	}
	return s.write(append(list, a))
}

// Remove deletes the approver with the credential id.
func (s Store) Remove(credentialID string) (Approver, error) {
	list, err := s.List()
	if err != nil {
		return Approver{}, err
	}
	for i, x := range list {
		if x.CredentialID == credentialID {
			return x, s.write(append(list[:i:i], list[i+1:]...))
		}
	}
	return Approver{}, errors.New("credential not found")
}

func writeAtomic(path string, data []byte, mode os.FileMode) error {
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

// Challenge computes the expected WebAuthn challenge (base64url, unpadded):
// SHA-256(op + "\n" + target + "\n" + nonce + "\n" + notAfter). Binding notAfter
// keeps the control plane from extending an approval it relays.
func Challenge(op, target, nonce, notAfter string) string {
	sum := sha256.Sum256([]byte(op + "\n" + target + "\n" + nonce + "\n" + notAfter))
	return base64.RawURLEncoding.EncodeToString(sum[:])
}

type persisted struct {
	SignCounts map[string]uint32 `json:"signCounts"`
	Nonces     map[string]int64  `json:"nonces"` // nonce -> unix expiry
}

// Verifier checks approvals and remembers used nonces and sign counters
// (persisted in StatePath so a restart does not reopen replays).
type Verifier struct {
	Approvers Store
	StatePath string
	Now       func() time.Time

	mu sync.Mutex
}

func b64(s string) ([]byte, error) {
	return base64.RawURLEncoding.DecodeString(strings.TrimRight(s, "="))
}

func fail(code, format string, a ...any) *ops.Error { return ops.Errorf(code, format, a...) }

// Verify checks env for op on target. On success it records nonce and
// signCount and returns the approver. Errors: approval.required,
// approval.unknown_credential, approval.invalid.
func (v *Verifier) Verify(env *Envelope, op, target string) (*Approver, *ops.Error) {
	if env == nil {
		return nil, fail(ops.CodeApprovalRequired, "%s requires a second signature", op)
	}
	if env.Type != "webauthn" {
		return nil, fail(ops.CodeApprovalInvalid, "approval type must be webauthn")
	}
	v.mu.Lock()
	defer v.mu.Unlock()
	list, err := v.Approvers.List()
	if err != nil {
		return nil, fail(ops.CodeBackend, "approvers unreadable")
	}
	var ap *Approver
	for i := range list {
		if list[i].CredentialID == env.CredentialID {
			ap = &list[i]
		}
	}
	if ap == nil {
		return nil, fail(ops.CodeApprovalUnknownCred, "credential is not a registered approver")
	}
	now := v.Now()

	// notAfter and nonce
	na, err := time.Parse(time.RFC3339, env.NotAfter)
	if err != nil || !now.Before(na) {
		return nil, fail(ops.CodeApprovalInvalid, "approval expired or notAfter malformed")
	}
	if na.Sub(now) > MaxLifetime {
		return nil, fail(ops.CodeApprovalInvalid, "notAfter is more than %s away", MaxLifetime)
	}
	if !nonceRe.MatchString(env.Nonce) {
		return nil, fail(ops.CodeApprovalInvalid, "malformed nonce")
	}

	// clientDataJSON
	cdj, err := b64(env.ClientDataJSON)
	if err != nil || len(cdj) > 4096 {
		return nil, fail(ops.CodeApprovalInvalid, "clientDataJSON malformed")
	}
	var cd struct {
		Type      string `json:"type"`
		Challenge string `json:"challenge"`
		Origin    string `json:"origin"`
	}
	if json.Unmarshal(cdj, &cd) != nil {
		return nil, fail(ops.CodeApprovalInvalid, "clientDataJSON malformed")
	}
	if cd.Type != "webauthn.get" {
		return nil, fail(ops.CodeApprovalInvalid, "clientData type must be webauthn.get")
	}
	if cd.Origin != ap.Origin {
		return nil, fail(ops.CodeApprovalInvalid, "origin does not match the approver")
	}
	want := Challenge(op, target, env.Nonce, env.NotAfter)
	if subtle.ConstantTimeCompare([]byte(strings.TrimRight(cd.Challenge, "=")), []byte(want)) != 1 {
		return nil, fail(ops.CodeApprovalInvalid, "challenge does not bind this operation and target")
	}

	// authenticatorData: rpIdHash(32) flags(1) signCount(4)
	ad, err := b64(env.AuthenticatorData)
	if err != nil || len(ad) < 37 {
		return nil, fail(ops.CodeApprovalInvalid, "authenticatorData malformed")
	}
	rp := sha256.Sum256([]byte(ap.RPID))
	if !bytes.Equal(ad[:32], rp[:]) {
		return nil, fail(ops.CodeApprovalInvalid, "rpIdHash does not match rp_id")
	}
	const up, uv = 0x01, 0x04
	if ad[32]&up == 0 || ad[32]&uv == 0 {
		return nil, fail(ops.CodeApprovalInvalid, "user presence and verification flags are required")
	}
	count := binary.BigEndian.Uint32(ad[33:37])

	// signature over authenticatorData || SHA-256(clientDataJSON)
	sig, err := b64(env.Signature)
	if err != nil {
		return nil, fail(ops.CodeApprovalInvalid, "signature malformed")
	}
	cdh := sha256.Sum256(cdj)
	msg := append(append([]byte{}, ad...), cdh[:]...)
	pub, err := ParsePublicKey(ap.PublicKey)
	if err != nil {
		return nil, fail(ops.CodeApprovalInvalid, "approver key unusable")
	}
	switch k := pub.(type) {
	case *ecdsa.PublicKey:
		d := sha256.Sum256(msg)
		if !ecdsa.VerifyASN1(k, d[:], sig) {
			return nil, fail(ops.CodeApprovalInvalid, "signature invalid")
		}
	case ed25519.PublicKey:
		if !ed25519.Verify(k, msg, sig) {
			return nil, fail(ops.CodeApprovalInvalid, "signature invalid")
		}
	}

	// replay protection: nonce unused, signCount increasing
	st := v.load()
	for n, exp := range st.Nonces {
		if exp < now.Unix() {
			delete(st.Nonces, n)
		}
	}
	if _, used := st.Nonces[env.Nonce]; used {
		return nil, fail(ops.CodeApprovalInvalid, "nonce already used")
	}
	prev := st.SignCounts[ap.CredentialID]
	if (count != 0 || prev != 0) && count <= prev {
		return nil, fail(ops.CodeApprovalInvalid, "signCount did not increase (cloned credential?)")
	}
	st.Nonces[env.Nonce] = na.Add(time.Minute).Unix()
	st.SignCounts[ap.CredentialID] = count
	if err := v.save(st); err != nil {
		return nil, fail(ops.CodeBackend, "cannot persist approval state")
	}
	return ap, nil
}

func (v *Verifier) load() persisted {
	st := persisted{SignCounts: map[string]uint32{}, Nonces: map[string]int64{}}
	if data, err := os.ReadFile(v.StatePath); err == nil {
		json.Unmarshal(data, &st)
	}
	if st.SignCounts == nil {
		st.SignCounts = map[string]uint32{}
	}
	if st.Nonces == nil {
		st.Nonces = map[string]int64{}
	}
	return st
}

func (v *Verifier) save(st persisted) error {
	data, err := json.Marshal(st)
	if err != nil {
		return err
	}
	return writeAtomic(v.StatePath, data, 0o600)
}
