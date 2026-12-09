// Package approvepage serves the approval page of nexusd (B-04, ADR-0017 no. 1):
// a small static page on its OWN origin (own host name, therefore own WebAuthn
// rpId), which the control plane neither serves nor can change. The page
//
//   - shows what is about to be signed: operation, target, node (asked from
//     nexusd itself, never from the link) and expiry,
//   - computes the challenge itself from exactly these values,
//   - performs the WebAuthn assertion with a registered approver credential,
//   - hands the result (the "approval" envelope of nexusd) to the panel window
//     that opened it (postMessage, only to the login origin nexusd knows, never
//     "*"); fallback: the human copies it. The control plane only relays.
//   - also signs batch approvals (several cells of this server, one signature).
//
// The page has no other endpoint than GET (plus POST /approve/info, which only
// redeems the access ticket): it cannot execute anything and holds no secret
// (the data of the link and the ticket live in the URL fragment, which a
// browser never sends). Without a valid access ticket of the control plane
// (signed in operator, access.go) it shows and offers nothing. A second page mode registers a
// credential and prints the console command for `nexusd approver add`.
//
// The page is only as trustworthy as the way it reaches the browser: serve it
// directly with TLS (--approval-tls-cert/--approval-tls-key) or behind a
// terminator the operator controls, not through a provider account the
// operator does not control (docs/security/reviews/2026-11-pruefpunkt-1.md, B-12).
package approvepage

import (
	"embed"
	"encoding/json"
	"errors"
	"io"
	"io/fs"
	"net"
	"net/http"
	"net/url"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/approval"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pqsig"
)

//go:embed web
var assets embed.FS

// Config configures the page.
type Config struct {
	// Origin is the https origin of the page (https://approve.example.com);
	// its host is the rpId of the approver credentials.
	Origin string
	// NodeID returns the id of this node (part of the challenge).
	NodeID func() string
	// LoginOrigins are the origins of the control plane login (--login-origin): the only
	// origins the page posts a finished approval to (window.opener.postMessage).
	LoginOrigins []string
	// Approvers lists the registered approvers.
	Approvers func() ([]approval.Approver, error)
	// Keys returns the trusted control plane key set (--trusted-keys, re-read so a key rotation applies). The access ticket is signed with it
	// (Ed25519, plus ML-DSA-65 once the set holds such a key: HP-08). Without Keys (or Replay) no ticket is ever valid: the page then offers
	// nothing (fail closed).
	Keys func() (*pqsig.Verifier, error)
	// Replay remembers used tickets (single use).
	Replay Replay
	// Install is what the console command of the registration names.
	Install Install
	// Now is the clock (tests).
	Now func() time.Time
}

// Install are the real paths of THIS installation, printed in the `nexusd approver add` command after a registration.
type Install struct {
	Binary        string // os.Executable()
	ApproversPath string // --approvers
	StateDir      string // --state-dir
}

// PublicKeyPlaceholder is the path of the saved key in the printed command: ABSOLUTE (sudo and the shell of the operator do not share a working
// directory, "open ./approver-key.pem: no such file"). `<benutzer>` is to be replaced; the page says so.
const PublicKeyPlaceholder = "/home/<benutzer>/approver-key.pem"

// RegisterCommand is the console command that enters the new approver. {{CREDENTIAL_ID}} is filled in by the page.
func (c Config) RegisterCommand(name string) string {
	bin := c.Install.Binary
	if bin == "" {
		bin = "nexusd"
	}
	logins := make([]string, 0, len(c.LoginOrigins))
	for _, l := range c.LoginOrigins {
		if l = strings.TrimRight(strings.TrimSpace(l), "/"); l != "" {
			logins = append(logins, l)
		}
	}
	parts := []string{"sudo", shq(bin), "approver", "add", "--name", dq(name), "--credential-id", "{{CREDENTIAL_ID}}", "--public-key", PublicKeyPlaceholder,
		"--rp-id", shq(c.RPID()), "--origin", shq(strings.TrimRight(c.Origin, "/"))}
	if len(logins) > 0 {
		parts = append(parts, "--login-origin", shq(strings.Join(logins, ",")))
	}
	if c.Install.ApproversPath != "" {
		parts = append(parts, "--approvers", shq(c.Install.ApproversPath))
	}
	if c.Install.StateDir != "" {
		parts = append(parts, "--state-dir", shq(c.Install.StateDir))
	}
	return strings.Join(parts, " ")
}

// shq quotes a shell word only when needed.
func shq(s string) string {
	if s != "" && strings.IndexFunc(s, func(r rune) bool {
		return !(r >= 'a' && r <= 'z' || r >= 'A' && r <= 'Z' || r >= '0' && r <= '9' || strings.ContainsRune("_./:@+=,-", r))
	}) < 0 {
		return s
	}
	return "'" + strings.ReplaceAll(s, "'", `'\''`) + "'"
}

// dq quotes a value in double quotes (the name of the approver).
func dq(s string) string {
	return `"` + strings.NewReplacer(`\`, `\\`, `"`, `\"`, "$", `\$`, "`", "\\`").Replace(s) + `"`
}

// RPID is the host of the origin.
func (c Config) RPID() string {
	u, err := url.Parse(c.Origin)
	if err != nil {
		return ""
	}
	return u.Hostname()
}

// Validate checks the origin: https, a host name (not an IP address), no path.
func (c Config) Validate() error {
	u, err := url.Parse(c.Origin)
	if err != nil || u.Scheme != "https" || u.Hostname() == "" || (u.Path != "" && u.Path != "/") || u.User != nil || u.RawQuery != "" || u.Fragment != "" {
		return errors.New("approval origin must be an https:// origin without path")
	}
	if strings.IndexFunc(u.Hostname(), func(r rune) bool { return r >= 'a' && r <= 'z' }) < 0 {
		return errors.New("approval origin needs a host name (an IP address is no WebAuthn rpId)")
	}
	return nil
}

type credential struct {
	ID   string `json:"id"`
	Name string `json:"name"`
}

// Handler returns the page. Only GET (and HEAD) are answered.
func Handler(c Config) http.Handler {
	sub, _ := fs.Sub(assets, "web")
	mux := http.NewServeMux()
	now := c.Now
	if now == nil {
		now = time.Now
	}
	limiter := &failLimiter{perKey: map[string][]time.Time{}}
	// GET /approve/info answers nothing: what the page needs comes only with a valid ticket (POST).
	mux.HandleFunc("GET /approve/info", func(w http.ResponseWriter, _ *http.Request) { deny(w, http.StatusForbidden, ErrTicketRequired) })
	mux.HandleFunc("POST /approve/info", func(w http.ResponseWriter, r *http.Request) {
		client := clientKey(r)
		blocked := limiter.blocked(client, now())
		var body struct {
			Ticket   string `json:"ticket"`
			Register bool   `json:"register"`
			Op       string `json:"op"`
			Target   string `json:"target"`
			Nonce    string `json:"nonce"`
			NotAfter string `json:"notAfter"`
		}
		derr := json.NewDecoder(io.LimitReader(r.Body, 16<<10)).Decode(&body)
		// The limit is for failures only. The client address comes from a header the caller chooses (behind the tunnel) and the
		// overall limit is shared by the whole internet: without this, 100 junk requests a minute would lock the administrator out
		// of every approval, the break-glass shell included (checkpoint 2, ST-06). A ticket whose signature verifies is always served;
		// a signature cannot be guessed, so the limit protects nothing against it.
		if blocked && (derr != nil || !c.signed(body.Ticket, now())) {
			w.Header().Set("Retry-After", "60")
			deny(w, http.StatusTooManyRequests, errors.New("rate_limited"))
			return
		}
		if derr != nil || body.Ticket == "" {
			limiter.fail(client, now())
			deny(w, http.StatusForbidden, ErrTicketRequired)
			return
		}
		claims, err := c.redeem(body.Ticket, body.Register, body.Op, body.Target, body.Nonce, body.NotAfter, now(), true)
		if err != nil {
			limiter.fail(client, now())
			status := http.StatusForbidden
			if !errors.Is(err, ErrTicketInvalid) && !errors.Is(err, ErrTicketExpired) && !errors.Is(err, ErrTicketUsed) && !errors.Is(err, ErrTicketMismatch) {
				status = http.StatusServiceUnavailable // the replay store failed: nothing is accepted
				err = errors.New("ticket_unavailable")
			}
			deny(w, status, err)
			return
		}
		list, err := c.Approvers()
		if err != nil {
			http.Error(w, "approvers unreadable", http.StatusInternalServerError)
			return
		}
		out := struct {
			NodeID       string       `json:"nodeId"`
			RPID         string       `json:"rpId"`
			Origin       string       `json:"origin"`
			LoginOrigins []string     `json:"loginOrigins"`
			Credentials  []credential `json:"credentials"`
			Purpose      string       `json:"purpose"`
			User         string       `json:"user"`
			Command      string       `json:"command,omitempty"`
		}{NodeID: c.NodeID(), RPID: c.RPID(), Origin: strings.TrimRight(c.Origin, "/"), LoginOrigins: []string{}, Credentials: []credential{}, Purpose: claims.Purpose, User: claims.Email}
		for _, l := range c.LoginOrigins {
			if l = strings.TrimRight(strings.TrimSpace(l), "/"); strings.HasPrefix(l, "https://") || strings.HasPrefix(l, "http://") {
				out.LoginOrigins = append(out.LoginOrigins, l)
			}
		}
		for _, a := range list {
			if strings.EqualFold(strings.TrimRight(a.Origin, "/"), out.Origin) {
				out.Credentials = append(out.Credentials, credential{ID: a.CredentialID, Name: a.Name})
			}
		}
		if claims.Purpose == PurposeRegister {
			out.Command = c.RegisterCommand(claims.Email)
		}
		w.Header().Set("Content-Type", "application/json")
		_ = json.NewEncoder(w).Encode(out)
	})
	mux.HandleFunc("GET /approve", func(w http.ResponseWriter, r *http.Request) {
		http.ServeFileFS(w, r, sub, "index.html")
	})
	mux.HandleFunc("GET /approve/app.js", func(w http.ResponseWriter, r *http.Request) {
		http.ServeFileFS(w, r, sub, "app.js")
	})
	mux.HandleFunc("GET /approve/app.css", func(w http.ResponseWriter, r *http.Request) {
		http.ServeFileFS(w, r, sub, "app.css")
	})
	mux.HandleFunc("GET /{$}", func(w http.ResponseWriter, r *http.Request) {
		http.Redirect(w, r, "/approve", http.StatusFound)
	})
	return secure(mux)
}

// redeem verifies the ticket against the request and, when consume is set, burns it. Any problem with the key list or the replay store is an
// error that is not a ticket error: the caller refuses (fail closed).
func (c Config) redeem(ticket string, register bool, op, target, nonce, notAfter string, now time.Time, consume bool) (Claims, error) {
	if c.Keys == nil || c.Replay == nil {
		return Claims{}, errors.New("tickets not configured")
	}
	keys, err := c.Keys()
	if err != nil {
		return Claims{}, err
	}
	claims, err := VerifyTicket(ticket, keys, strings.TrimRight(c.Origin, "/"), now)
	if err != nil {
		return Claims{}, err
	}
	if !claims.Matches(register, op, target, nonce, notAfter) {
		return Claims{}, ErrTicketMismatch
	}
	if consume {
		if err := c.Replay.Use(claims.JTI, time.Unix(claims.Expires, 0)); err != nil {
			return Claims{}, err
		}
	}
	return claims, nil
}

// deny answers a refused ticket: no information beyond a reason code, never the data of the page.
// signed reports whether the ticket carries a valid signature of the control plane for this page and is not expired (nothing is consumed).
func (c Config) signed(ticket string, now time.Time) bool {
	if c.Keys == nil || ticket == "" {
		return false
	}
	keys, err := c.Keys()
	if err != nil {
		return false
	}
	_, err = VerifyTicket(ticket, keys, strings.TrimRight(c.Origin, "/"), now)
	return err == nil
}

func deny(w http.ResponseWriter, status int, err error) {
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(status)
	_ = json.NewEncoder(w).Encode(map[string]string{"error": err.Error()})
}

// clientKey identifies the caller for the failure limiter: behind the tunnel the connecting address is the connector, so the forwarded address counts.
func clientKey(r *http.Request) string {
	if v := strings.TrimSpace(strings.Split(r.Header.Get("CF-Connecting-IP"), ",")[0]); v != "" {
		return v
	}
	if v := strings.TrimSpace(strings.Split(r.Header.Get("X-Forwarded-For"), ",")[0]); v != "" {
		return v
	}
	host, _, err := net.SplitHostPort(r.RemoteAddr)
	if err != nil {
		return r.RemoteAddr
	}
	return host
}

// secure sets the headers that keep the page what it is: no framing, no
// foreign scripts or connections, no caching, no referrer.
func secure(next http.Handler) http.Handler {
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		h := w.Header()
		h.Set("Content-Security-Policy", "default-src 'none'; script-src 'self'; style-src 'self'; connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'")
		h.Set("X-Frame-Options", "DENY")
		h.Set("X-Content-Type-Options", "nosniff")
		h.Set("Referrer-Policy", "no-referrer")
		h.Set("Cache-Control", "no-store")
		// no COOP "same-origin": the page is opened by the panel (another origin) and must keep window.opener to hand the
		// approval back. The page posts only to the login origin nexusd knows and never reads the opener.
		h.Set("Cross-Origin-Opener-Policy", "unsafe-none")
		h.Set("Strict-Transport-Security", "max-age=31536000")
		if r.Method != http.MethodGet && r.Method != http.MethodHead && !(r.Method == http.MethodPost && r.URL.Path == "/approve/info") {
			http.Error(w, "method not allowed", http.StatusMethodNotAllowed)
			return
		}
		next.ServeHTTP(w, r)
	})
}
