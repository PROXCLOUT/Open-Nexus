package caddy

import (
	"context"
	"encoding/json"
	"net/http"
	"sort"
)

// TLS and ACME of the edge Caddy. nexusd keeps the wish (the certificate names, the ACME account, the DNS-01 provider) and
// writes the whole `apps/tls` object each time (idempotent; Caddy swaps the configuration atomically and keeps the old one
// if the new one does not load). Secrets never appear in this JSON: the Cloudflare token and the account key are Caddy
// placeholders ({env.NAME}) that the service reads from an environment file (0600) in the cell.
//
// Written against the documented admin API and the module sources (caddytls, caddy-dns/cloudflare); covered by tests
// against a mock, not yet run against a real Caddy.

// Environment variables of the edge Caddy that carry the secrets (see EnvFile in the incus backend).
const (
	EnvCloudflareToken = "NEXUS_CLOUDFLARE_API_TOKEN"
	EnvACMEAccountKey  = "NEXUS_ACME_ACCOUNT_KEY"
)

// ACME directory URLs of Let's Encrypt.
const (
	CAProduction = "https://acme-v02.api.letsencrypt.org/directory"
	CAStaging    = "https://acme-staging-v02.api.letsencrypt.org/directory"
)

// TLSName is one certificate Caddy obtains and renews.
type TLSName struct {
	Host      string // a host name or `*.<domain>`
	Challenge string // http-01 | dns-01
	CA        string // directory URL (CAProduction | CAStaging)
}

// TLSConfig is the wish for the tls app.
type TLSConfig struct {
	Email        string
	RenewRatio   float64 // fraction of the lifetime that remains when renewal starts (0: Caddy's default)
	DNSProvider  string  // "cloudflare" or "" (no DNS-01)
	AccountKey   bool    // the account key is passed in EnvACMEAccountKey
	Names        []TLSName
	CellNets     []string // source networks the TLS listener refuses (the cells)
	PublicListen bool     // open :443 (direct mode)
}

func (c TLSConfig) issuer(challenge, ca string) map[string]any {
	iss := map[string]any{"module": "acme", "ca": ca, "email": c.Email}
	if c.AccountKey {
		iss["account_key"] = "{env." + EnvACMEAccountKey + "}"
	}
	switch challenge {
	case "dns-01":
		iss["challenges"] = map[string]any{
			"dns": map[string]any{"provider": map[string]any{"name": c.DNSProvider, "api_token": "{env." + EnvCloudflareToken + "}"}},
		}
	default:
		// HTTP-01 only: TLS-ALPN would need port 443 on the public address, which the wish did not promise
		iss["challenges"] = map[string]any{"tls-alpn": map[string]any{"disabled": true}}
	}
	return iss
}

// tlsApp builds the `apps/tls` object: one automation policy per challenge, and the list of names to manage.
func (c TLSConfig) tlsApp() map[string]any {
	type key struct{ challenge, ca string }
	by := map[key][]string{}
	var all []string
	for _, n := range c.Names {
		k := key{n.Challenge, n.CA}
		by[k] = append(by[k], n.Host)
		all = append(all, n.Host)
	}
	sort.Strings(all)
	var keys []key
	for k := range by {
		keys = append(keys, k)
	}
	sort.Slice(keys, func(i, j int) bool {
		if keys[i].challenge != keys[j].challenge {
			return keys[i].challenge > keys[j].challenge // dns-01 first
		}
		return keys[i].ca < keys[j].ca
	})
	var policies []any
	for _, k := range keys {
		subjects := by[k]
		sort.Strings(subjects)
		p := map[string]any{"subjects": subjects, "issuers": []any{c.issuer(k.challenge, k.ca)}}
		if c.RenewRatio > 0 {
			p["renewal_window_ratio"] = c.RenewRatio
		}
		policies = append(policies, p)
	}
	app := map[string]any{}
	if len(policies) > 0 {
		app["automation"] = map[string]any{"policies": policies}
		app["certificates"] = map[string]any{"automate": all}
	}
	return app
}

const (
	tlsAppPath   = "/config/apps/tls"
	tlsServerID  = "nexus-tls"
	tlsServerURL = "/config/apps/http/servers/nexus-tls"
)

// tlsServer is the public HTTPS listener: it only terminates TLS and hands the request to the plain server `nexus` on
// loopback, so routes, WAF and the cell network block exist once. The cells are refused here as well (the hop would
// otherwise show them as 127.0.0.1).
func (c TLSConfig) tlsServer() map[string]any {
	routes := []any{}
	if len(c.CellNets) > 0 {
		routes = append(routes, map[string]any{
			"@id":      "nexus-tls-deny-cells",
			"match":    []any{map[string]any{"remote_ip": map[string]any{"ranges": c.CellNets}}},
			"handle":   []any{map[string]any{"handler": "static_response", "status_code": 403, "close": true}},
			"terminal": true,
		})
	}
	routes = append(routes, map[string]any{
		"handle": []any{map[string]any{
			"handler":   "reverse_proxy",
			"upstreams": []any{map[string]any{"dial": "127.0.0.1:80"}},
			"headers":   map[string]any{"request": map[string]any{"set": map[string]any{"X-Forwarded-Proto": []string{"https"}}}},
		}},
	})
	return map[string]any{
		"listen":                  []string{":443"},
		"automatic_https":         map[string]any{"disable": true},
		"tls_connection_policies": []any{map[string]any{}},
		"routes":                  routes,
	}
}

// SetTLS writes the tls app and the HTTPS listener. An empty wish (no names) removes both.
func (c *Client) SetTLS(ctx context.Context, cfg TLSConfig) error {
	app := cfg.tlsApp()
	if len(cfg.Names) == 0 {
		if status, err := c.do(ctx, http.MethodDelete, tlsAppPath, nil, nil); err != nil && status != http.StatusNotFound && status != http.StatusBadRequest {
			return err
		}
	} else if _, err := c.do(ctx, http.MethodPost, tlsAppPath, app, nil); err != nil {
		return err
	}
	if !cfg.PublicListen || len(cfg.Names) == 0 {
		if status, err := c.do(ctx, http.MethodDelete, tlsServerURL, nil, nil); err != nil && status != http.StatusNotFound && status != http.StatusBadRequest {
			return err
		}
		return nil
	}
	_, err := c.do(ctx, http.MethodPost, tlsServerURL, cfg.tlsServer(), nil)
	return err
}

// GetTLS returns the tls app as Caddy holds it (for tests and status checks).
func (c *Client) GetTLS(ctx context.Context) (json.RawMessage, error) {
	var raw json.RawMessage
	_, err := c.do(ctx, http.MethodGet, tlsAppPath, nil, &raw)
	return raw, err
}
