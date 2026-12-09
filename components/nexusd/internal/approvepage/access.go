package approvepage

// Access ticket (ADR-0017 addendum 2026-11-28, "Zugangsticket"): the approval page only works when it was opened from the panel by a signed-in operator
// with the right capability. The control plane signs a short-lived, single-use ticket with the Ed25519 key nexusd already trusts (--trusted-keys) and puts
// it into the URL FRAGMENT (never sent to a server, so not into Cloudflare logs). The page hands it to POST /approve/info, where nexusd verifies it
// itself: signature, audience (this page's origin), expiry, purpose and the bound operation, target, nonce and expiry, and finally single use.
//
// Wire format: base64url(JSON claims) "." base64url(Ed25519 signature over "opennexus.approval-ticket.v1\n" + the first part). The domain prefix
// keeps a request signature of the control plane from ever being a ticket (and the reverse). HP-08: a third part base64url(ML-DSA-65 signature
// over the same message) follows when the control plane has an ML-DSA-65 key; it is mandatory as soon as --trusted-keys holds one (pqsig).

import (
	"crypto/ed25519"
	"encoding/base64"
	"encoding/json"
	"errors"
	"os"
	"strings"
	"sync"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/fsutil"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pqsig"
)

// TicketDomain is the signature domain separator.
const TicketDomain = "opennexus.approval-ticket.v1\n"

// MaxTicketLifetime is the longest validity (exp - iat) a ticket may claim.
const MaxTicketLifetime = 5 * time.Minute

// Purposes of a ticket.
const (
	PurposeApprove  = "approve"
	PurposeRegister = "register"
)

// Claims is what the control plane binds the ticket to.
type Claims struct {
	V        int    `json:"v"`
	Purpose  string `json:"p"`
	Audience string `json:"aud"` // origin of the approval page the ticket is for
	UserID   string `json:"u"`
	Email    string `json:"e"`
	Op       string `json:"op,omitempty"` // approve only
	Target   string `json:"t,omitempty"`  // approve only: the signed target string ("batch:a,b" for a batch)
	Nonce    string `json:"n,omitempty"`  // approve only: nonce of the approval challenge
	NotAfter string `json:"na,omitempty"` // approve only: notAfter of the approval challenge
	JTI      string `json:"j"`
	Issued   int64  `json:"iat"`
	Expires  int64  `json:"x"`
}

// Ticket errors (the reason codes the page may learn).
var (
	ErrTicketRequired = errors.New("ticket_required")
	ErrTicketInvalid  = errors.New("ticket_invalid")
	ErrTicketExpired  = errors.New("ticket_expired")
	ErrTicketUsed     = errors.New("ticket_used")
	ErrTicketMismatch = errors.New("ticket_mismatch")
)

// MaxTicketBytes bounds a ticket (claims, Ed25519 and ML-DSA-65 signature in base64url).
const MaxTicketBytes = 12 << 10

// VerifyTicket checks signature (hybrid rule of the trusted key set), claim version, audience, lifetime and expiry. It does not check the
// binding to a request nor single use.
func VerifyTicket(ticket string, keys *pqsig.Verifier, audience string, now time.Time) (Claims, error) {
	var c Claims
	parts := strings.Split(ticket, ".")
	if keys == nil || len(parts) < 2 || len(parts) > 3 || parts[0] == "" || len(ticket) > MaxTicketBytes {
		return c, ErrTicketInvalid
	}
	payload := parts[0]
	raw, err1 := base64.RawURLEncoding.DecodeString(payload)
	sigBytes, err2 := base64.RawURLEncoding.DecodeString(parts[1])
	if err1 != nil || err2 != nil || len(sigBytes) != ed25519.SignatureSize {
		return c, ErrTicketInvalid
	}
	var pqSig []byte
	if len(parts) == 3 {
		var err error
		if pqSig, err = base64.RawURLEncoding.DecodeString(parts[2]); err != nil || len(pqSig) == 0 {
			return c, ErrTicketInvalid
		}
	}
	verified := keys.Verify([]byte(TicketDomain+payload), sigBytes, pqSig) == nil
	if !verified || json.Unmarshal(raw, &c) != nil || c.V != 1 || c.JTI == "" || len(c.JTI) > 128 || c.UserID == "" {
		return Claims{}, ErrTicketInvalid
	}
	if c.Purpose != PurposeApprove && c.Purpose != PurposeRegister {
		return Claims{}, ErrTicketInvalid
	}
	if !strings.EqualFold(strings.TrimRight(c.Audience, "/"), strings.TrimRight(audience, "/")) || c.Expires-c.Issued <= 0 || c.Expires-c.Issued > int64(MaxTicketLifetime/time.Second) {
		return Claims{}, ErrTicketInvalid
	}
	if now.Unix() >= c.Expires {
		return Claims{}, ErrTicketExpired
	}
	if c.Issued > now.Add(time.Minute).Unix() {
		return Claims{}, ErrTicketInvalid // from the future (clock skew beyond a minute)
	}
	return c, nil
}

// Matches reports whether the ticket was made for exactly this request of the page.
func (c Claims) Matches(register bool, op, target, nonce, notAfter string) bool {
	if register {
		return c.Purpose == PurposeRegister
	}
	return c.Purpose == PurposeApprove && c.Op == op && c.Target == target && c.Nonce == nonce && c.NotAfter == notAfter && op != "" && target != "" && nonce != ""
}

// Replay remembers used tickets. Use must return ErrTicketUsed for a known id and any other error when it cannot be sure (the caller then refuses: fail closed).
type Replay interface {
	Use(jti string, expires time.Time) error
}

// FileReplay is a Replay persisted in a JSON file (jti -> expiry), so a restart of nexusd does not make tickets usable again.
type FileReplay struct {
	Path string
	Now  func() time.Time

	mu   sync.Mutex
	seen map[string]int64
}

// Use records jti or reports ErrTicketUsed. A failure to persist is an error (the ticket is then not accepted).
func (r *FileReplay) Use(jti string, expires time.Time) error {
	r.mu.Lock()
	defer r.mu.Unlock()
	now := time.Now
	if r.Now != nil {
		now = r.Now
	}
	if r.seen == nil {
		seen := map[string]int64{}
		data, err := os.ReadFile(r.Path)
		switch {
		case err == nil:
			if err := json.Unmarshal(data, &seen); err != nil {
				return err
			}
		case errors.Is(err, os.ErrNotExist):
		default:
			return err
		}
		r.seen = seen
	}
	for id, exp := range r.seen {
		if exp < now().Unix()-60 {
			delete(r.seen, id)
		}
	}
	if _, used := r.seen[jti]; used {
		return ErrTicketUsed
	}
	r.seen[jti] = expires.Unix()
	data, err := json.Marshal(r.seen)
	if err == nil {
		err = fsutil.WriteAtomic(r.Path, data, 0o600)
	}
	if err != nil {
		delete(r.seen, jti)
		return err
	}
	return nil
}

// failLimiter counts failed ticket checks: per client and overall, in a sliding minute.
type failLimiter struct {
	mu     sync.Mutex
	perKey map[string][]time.Time
	all    []time.Time
}

const (
	failsPerClient = 10
	failsOverall   = 100
)

func pruneMinute(list []time.Time, now time.Time) []time.Time {
	i := 0
	for i < len(list) && now.Sub(list[i]) > time.Minute {
		i++
	}
	return list[i:]
}

// blocked reports whether the client (or everybody) has used up the failures of the last minute.
func (l *failLimiter) blocked(key string, now time.Time) bool {
	l.mu.Lock()
	defer l.mu.Unlock()
	l.perKey[key] = pruneMinute(l.perKey[key], now)
	l.all = pruneMinute(l.all, now)
	return len(l.perKey[key]) >= failsPerClient || len(l.all) >= failsOverall
}

func (l *failLimiter) fail(key string, now time.Time) {
	l.mu.Lock()
	defer l.mu.Unlock()
	if len(l.perKey) > 4096 {
		l.perKey = map[string][]time.Time{}
	}
	l.perKey[key] = append(l.perKey[key], now)
	l.all = append(l.all, now)
}
