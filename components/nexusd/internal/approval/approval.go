// Package approval verifies the second signature (N5): a WebAuthn assertion
// of a registered approver over one specific action on one specific target.
// nexusd checks it itself and does not trust the control plane for it.
package approval

import (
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
	"github.com/opennexus/opennexus-os/components/nexusd/internal/fsutil"
	"os"
	"path/filepath"
	"regexp"
	"sort"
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
	// Targets makes this a batch approval (ADR-0017 addendum): one signature
	// over operation, node and the whole set of targets, accepted once for
	// each listed target. Empty = the classic approval for exactly one target.
	Targets []string `json:"targets,omitempty"`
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
//
// LoginOrigins are the origins of the control plane login (ADR-0017 #1):
// approvers must live on a different origin and rpId, so that a login
// passkey (which the control plane's own page can make the browser use) is
// never accepted as a second signature.
type Store struct {
	Path         string
	LoginOrigins []string
}

func normOrigin(o string) string {
	return strings.TrimRight(strings.ToLower(strings.TrimSpace(o)), "/")
}

func originHost(o string) string {
	h := strings.TrimPrefix(normOrigin(o), "https://")
	h = strings.TrimPrefix(h, "http://")
	if i := strings.IndexAny(h, ":/"); i >= 0 {
		h = h[:i]
	}
	return h
}

// related reports whether two rpIds are equal or one is a parent domain of
// the other: a credential of one is then usable by pages of the other.
func related(a, b string) bool {
	return a == b || strings.HasSuffix(a, "."+b) || strings.HasSuffix(b, "."+a)
}

// ConflictsWithLogin reports whether a registered origin or rpId is (or is
// related to) the control plane login.
func (s Store) ConflictsWithLogin(origin, rpID string) bool {
	for _, l := range s.LoginOrigins {
		if normOrigin(l) == normOrigin(origin) || related(strings.ToLower(rpID), originHost(l)) {
			return true
		}
	}
	return false
}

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
	return fsutil.WriteAtomic(s.Path, append(data, '\n'), 0o640)
}

// Add registers an approver; the credential id must be new.
func (s Store) Add(a Approver) error {
	if err := a.Validate(); err != nil {
		return err
	}
	if s.ConflictsWithLogin(a.Origin, a.RPID) {
		return errors.New("approver origin/rpId must differ from the control plane login origin (ADR-0017): register a separate approver credential")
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

// Challenge computes the expected WebAuthn challenge (base64url, unpadded):
// SHA-256(op "\n" nodeID "\n" target "\n" nonce "\n" notAfter). Binding notAfter
// keeps the control plane from extending an approval it relays; binding the
// node id makes an approval valid on exactly one server (B-05, ADR-0017 #1).
func Challenge(op, nodeID, target, nonce, notAfter string) string {
	sum := sha256.Sum256([]byte(op + "\n" + nodeID + "\n" + target + "\n" + nonce + "\n" + notAfter))
	return base64.RawURLEncoding.EncodeToString(sum[:])
}

// MaxBatch bounds the number of targets of one batch approval.
const MaxBatch = 64

// BatchOps are the operations one signature may cover for several targets (contract: "Sammelfreigabe"). Every other operation with a second
// signature (node.decommission, host.shell.open, host.keys.rotate, snapshot.delete, mail.purge…) is signed for exactly one target.
var BatchOps = map[string]bool{"cell.purge": true, "cell.purge_now": true}

// BatchTarget is the target part of the challenge of a batch approval:
// "batch:" and the sorted, comma separated target names. Single targets never
// contain ':' (cell names, "cell/id", "node"), so the two forms cannot collide.
func BatchTarget(targets []string) string {
	s := append([]string(nil), targets...)
	sort.Strings(s)
	return "batch:" + strings.Join(s, ",")
}

// validBatch checks a target list: 1..MaxBatch distinct, plain names.
func validBatch(targets []string) bool {
	if len(targets) == 0 || len(targets) > MaxBatch {
		return false
	}
	seen := map[string]bool{}
	for _, t := range targets {
		if t == "" || len(t) > 200 || strings.ContainsAny(t, ", \t\r\n:") || seen[t] {
			return false
		}
		seen[t] = true
	}
	return true
}

func contains(list []string, s string) bool {
	for _, x := range list {
		if x == s {
			return true
		}
	}
	return false
}

// batchState remembers which targets of a batch approval were already used.
type batchState struct {
	Key   string   `json:"key"` // BatchTarget of the signed set
	Count uint32   `json:"count"`
	Used  []string `json:"used"`
}

type persisted struct {
	SignCounts map[string]uint32     `json:"signCounts"`
	Nonces     map[string]int64      `json:"nonces"` // nonce -> unix expiry
	Batches    map[string]batchState `json:"batches,omitempty"`
}

// Verifier checks approvals and remembers used nonces and sign counters
// (persisted in StatePath so a restart does not reopen replays).
type Verifier struct {
	Approvers Store
	StatePath string
	Now       func() time.Time
	// NodeID returns the id of this node; it is part of the challenge.
	NodeID func() string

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

	// batch: the signature covers the whole set, this request names one of it
	challengeTarget := target
	batch := len(env.Targets) > 0
	if batch {
		if !BatchOps[op] { // a list of targets is for deleting several cells; nothing else is ever signed "for all of these" (checkpoint 2, ST-07)
			return nil, fail(ops.CodeApprovalInvalid, "%s takes no batch approval", op)
		}
		if !validBatch(env.Targets) {
			return nil, fail(ops.CodeApprovalInvalid, "malformed batch target list")
		}
		if !contains(env.Targets, target) {
			return nil, fail(ops.CodeApprovalInvalid, "target is not part of this batch approval")
		}
		challengeTarget = BatchTarget(env.Targets)
	}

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
		Type        string `json:"type"`
		Challenge   string `json:"challenge"`
		Origin      string `json:"origin"`
		CrossOrigin bool   `json:"crossOrigin"`
	}
	if json.Unmarshal(cdj, &cd) != nil {
		return nil, fail(ops.CodeApprovalInvalid, "clientDataJSON malformed")
	}
	if cd.Type != "webauthn.get" {
		return nil, fail(ops.CodeApprovalInvalid, "clientData type must be webauthn.get")
	}
	if cd.CrossOrigin {
		return nil, fail(ops.CodeApprovalInvalid, "cross-origin assertions are not accepted")
	}
	if cd.Origin != ap.Origin {
		return nil, fail(ops.CodeApprovalInvalid, "origin does not match the approver")
	}
	if v.Approvers.ConflictsWithLogin(cd.Origin, ap.RPID) { // also catches an approvers.json edited by hand
		return nil, fail(ops.CodeApprovalInvalid, "a control plane login credential is not an approver")
	}
	nodeID := "node_unknown"
	if v.NodeID != nil {
		nodeID = v.NodeID()
	}
	want := Challenge(op, nodeID, challengeTarget, env.Nonce, env.NotAfter)
	if subtle.ConstantTimeCompare([]byte(strings.TrimRight(cd.Challenge, "=")), []byte(want)) != 1 {
		return nil, fail(ops.CodeApprovalInvalid, "challenge does not bind this operation and target")
	}

	// authenticatorData: rpIdHash(32) flags(1) signCount(4)
	ad, err := b64(env.AuthenticatorData)
	if err != nil || len(ad) < 37 {
		return nil, fail(ops.CodeApprovalInvalid, "authenticatorData malformed")
	}
	rp := sha256.Sum256([]byte(ap.RPID))
	if subtle.ConstantTimeCompare(ad[:32], rp[:]) != 1 {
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
	st, lerr := v.load()
	if lerr != nil { // fail closed: forgetting used nonces and counters would reopen replays (B-19)
		return nil, fail(ops.CodeBackend, "approval state unreadable")
	}
	for n, exp := range st.Nonces {
		if exp < now.Unix() {
			delete(st.Nonces, n)
			delete(st.Batches, n)
		}
	}
	if _, used := st.Nonces[env.Nonce]; used {
		// the only legitimate second use: another target of the same batch
		// approval, with the very same assertion (same counter), once per target
		b, ok := st.Batches[env.Nonce]
		if !batch || !ok || b.Key != challengeTarget || b.Count != count || contains(b.Used, target) {
			return nil, fail(ops.CodeApprovalInvalid, "nonce already used")
		}
		b.Used = append(b.Used, target)
		st.Batches[env.Nonce] = b
		if err := v.save(st); err != nil {
			return nil, fail(ops.CodeBackend, "cannot persist approval state")
		}
		return ap, nil
	}
	if len(st.Nonces) >= maxNonces { // only validly signed approvals get here
		return nil, fail(ops.CodeApprovalInvalid, "too many outstanding approval nonces")
	}
	prev := st.SignCounts[ap.CredentialID]
	if (count != 0 || prev != 0) && count <= prev {
		return nil, fail(ops.CodeApprovalInvalid, "signCount did not increase (cloned credential?)")
	}
	st.Nonces[env.Nonce] = na.Add(time.Minute).Unix()
	if batch {
		st.Batches[env.Nonce] = batchState{Key: challengeTarget, Count: count, Used: []string{target}}
	}
	st.SignCounts[ap.CredentialID] = count
	if err := v.save(st); err != nil {
		return nil, fail(ops.CodeBackend, "cannot persist approval state")
	}
	return ap, nil
}

// maxNonces bounds the persisted nonce set (each lives at most ~2 minutes).
const maxNonces = 4096

// load reads the state. A missing file is an empty state (fresh node); an
// unreadable or corrupt file is an error and the approval is refused (B-19).
func (v *Verifier) load() (persisted, error) {
	st := persisted{SignCounts: map[string]uint32{}, Nonces: map[string]int64{}, Batches: map[string]batchState{}}
	data, err := os.ReadFile(v.StatePath)
	switch {
	case errors.Is(err, os.ErrNotExist):
	case err != nil:
		return st, err
	default:
		if err := json.Unmarshal(data, &st); err != nil {
			return persisted{}, fmt.Errorf("%s: %w", v.StatePath, err)
		}
	}
	if st.SignCounts == nil {
		st.SignCounts = map[string]uint32{}
	}
	if st.Nonces == nil {
		st.Nonces = map[string]int64{}
	}
	if st.Batches == nil {
		st.Batches = map[string]batchState{}
	}
	return st, nil
}

func (v *Verifier) save(st persisted) error {
	data, err := json.Marshal(st)
	if err != nil {
		return err
	}
	return fsutil.WriteAtomic(v.StatePath, data, 0o600)
}
