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
// The page has no other endpoint than GET: it cannot execute anything, it
// holds no secret and receives nothing (the data of the link live in the URL
// fragment, which a browser never sends). A second page mode registers a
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
	"io/fs"
	"net/http"
	"net/url"
	"strings"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/approval"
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
	mux.HandleFunc("GET /approve/info", func(w http.ResponseWriter, _ *http.Request) {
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
		}{NodeID: c.NodeID(), RPID: c.RPID(), Origin: strings.TrimRight(c.Origin, "/"), LoginOrigins: []string{}, Credentials: []credential{}}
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
		if r.Method != http.MethodGet && r.Method != http.MethodHead {
			http.Error(w, "method not allowed", http.StatusMethodNotAllowed)
			return
		}
		next.ServeHTTP(w, r)
	})
}
