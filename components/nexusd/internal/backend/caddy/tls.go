package caddy

import (
	"context"
	"encoding/json"
	"fmt"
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
	// PanelHosts are the hostnames of the control plane (route to p-panel). In direct mode they are served ONLY on the
	// separate TLS listener :PanelPort, never on :443 and never in clear text on :80 (except the ACME HTTP-01 path).
	PanelHosts []string
	HTTP3      bool // serve HTTP/3 (QUIC) on the public listeners; off by default (HP review E-8)
}

// PanelPort is the cell-side port of the control plane listener in direct mode; node.ports.set (role edge) forwards a
// host port to it (installer: --panel-port, default 4200).
const PanelPort = 4200

func (c TLSConfig) panelListen() bool {
	return c.PublicListen && len(c.PanelHosts) > 0 && len(c.Names) > 0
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
	if len(c.PanelHosts) > 0 { // the panel is not served on :443 (it has its own port)
		routes = append(routes, map[string]any{
			"match":    []any{map[string]any{"host": c.PanelHosts}},
			"handle":   []any{map[string]any{"handler": "static_response", "status_code": 404, "close": true}},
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
	// first route, not terminal: the Server header never leaves the edge (deferred: deleted when the response is written)
	routes = append([]any{noServerHeader()}, routes...)
	return map[string]any{
		"listen":                  []string{":443"},
		"automatic_https":         map[string]any{"disable": true},
		"protocols":               c.protocols(),
		"tls_connection_policies": []any{tlsPolicy()},
		"routes":                  routes,
	}
}

func noServerHeader() map[string]any {
	return map[string]any{"handle": []any{map[string]any{"handler": "headers", "response": map[string]any{"deferred": true, "delete": []string{"Server"}}}}}
}

// tlsPolicy is the explicit TLS policy of every public listener (HP-01): TLS 1.3 only, hybrid post-quantum group first, X25519
// as fallback for browsers without it. There is deliberately no per-domain TLS 1.2 opt-in: it does not exist in the API.
func tlsPolicy() map[string]any {
	return map[string]any{"protocol_min": "tls1.3", "curves": []string{"x25519mlkem768", "x25519"}}
}

// protocols lists the HTTP versions of the public listeners: HTTP/3 (QUIC, UDP) only on explicit request.
func (c TLSConfig) protocols() []string {
	if c.HTTP3 {
		return []string{"h1", "h2", "h3"}
	}
	return []string{"h1", "h2"}
}

// hstsHeader is sent on the panel listener (the host name is the operator's own; includeSubDomains covers panel.<domain>'s subtree only).
const hstsHeader = "max-age=63072000; includeSubDomains"

// panelServer is the TLS listener of the control plane: same hop as tlsServer, but only for the panel hostnames.
func (c TLSConfig) panelServer() map[string]any {
	srv := c.tlsServer()
	routes := []any{}
	if len(c.CellNets) > 0 {
		routes = append(routes, map[string]any{
			"@id":      "nexus-panel-tls-deny-cells",
			"match":    []any{map[string]any{"remote_ip": map[string]any{"ranges": c.CellNets}}},
			"handle":   []any{map[string]any{"handler": "static_response", "status_code": 403, "close": true}},
			"terminal": true,
		})
	}
	routes = append(routes,
		map[string]any{
			"match":    []any{map[string]any{"not": []any{map[string]any{"host": c.PanelHosts}}}},
			"handle":   []any{map[string]any{"handler": "static_response", "status_code": 404, "close": true}},
			"terminal": true,
		},
		map[string]any{"handle": []any{map[string]any{
			"handler":   "reverse_proxy",
			"upstreams": []any{map[string]any{"dial": "127.0.0.1:80"}},
			"headers":   map[string]any{"request": map[string]any{"set": map[string]any{"X-Forwarded-Proto": []string{"https"}}}},
		}}},
	)
	hsts := map[string]any{"handle": []any{map[string]any{"handler": "headers", "response": map[string]any{"set": map[string]any{"Strict-Transport-Security": []string{hstsHeader}}}}}}
	routes = append([]any{noServerHeader(), hsts}, routes...)
	srv["listen"] = []string{fmt.Sprintf(":%d", PanelPort)}
	srv["routes"] = routes
	return srv
}

const (
	panelServerURL = "/config/apps/http/servers/nexus-panel-tls"
	panelGuardID   = "nexus-panel-plain-guard"
)

// panelGuard refuses the panel hostnames on the plain server `nexus` for everything that does not come through one of the
// TLS hops (loopback): a panel login in clear text on :80 must not exist. The ACME HTTP-01 path stays open.
func (c TLSConfig) panelGuard() map[string]any {
	return map[string]any{
		"@id": panelGuardID,
		"match": []any{map[string]any{
			"host": c.PanelHosts,
			"not": []any{
				map[string]any{"remote_ip": map[string]any{"ranges": []string{"127.0.0.1/32"}}},
				map[string]any{"path": []string{"/.well-known/acme-challenge/*"}},
			},
		}},
		"handle":   []any{map[string]any{"handler": "static_response", "status_code": 404, "close": true}},
		"terminal": true,
	}
}

// ensurePanelGuard inserts (behind the cell network block) or removes the guard.
func (c *Client) ensurePanelGuard(ctx context.Context, cfg TLSConfig) error {
	id := "/id/" + panelGuardID
	if !cfg.panelListen() {
		if status, err := c.do(ctx, http.MethodDelete, id, nil, nil); err != nil && status != http.StatusNotFound && status != http.StatusBadRequest {
			return err
		}
		return nil
	}
	status, err := c.do(ctx, http.MethodPatch, id, cfg.panelGuard(), nil)
	if status != http.StatusNotFound {
		return err
	}
	var routes []json.RawMessage
	if _, err := c.do(ctx, http.MethodGet, routesPath, nil, &routes); err != nil {
		return err
	}
	if len(routes) == 0 {
		_, err = c.do(ctx, http.MethodPost, routesPath, cfg.panelGuard(), nil)
		return err
	}
	_, err = c.do(ctx, http.MethodPut, routesPath+"/1", cfg.panelGuard(), nil) // index 0 is the cell network block
	if err != nil && len(routes) == 1 {
		_, err = c.do(ctx, http.MethodPost, routesPath, cfg.panelGuard(), nil)
	}
	return err
}

// trustedHopPath is the trusted_proxies setting of the plain server `nexus`. The TLS listeners hand every request to it over
// loopback; without trusting that hop Caddy replaces X-Forwarded-Proto/-For with "http" and 127.0.0.1, and an app behind the
// edge (TRUST_PROXY=1) sees neither HTTPS nor the client address. Only 127.0.0.1 is trusted: public traffic on :80 arrives by
// DNAT with its real source and cannot forge the headers. remote_ip matchers (cell block, panel guard) still see the peer.
const trustedHopPath = "/config/apps/http/servers/nexus/trusted_proxies"

func trustedHop() map[string]any {
	return map[string]any{"source": "static", "ranges": []string{"127.0.0.1/32"}}
}

// SetTLS writes the tls app and the HTTPS listener. An empty wish (no names) removes both.
func (c *Client) SetTLS(ctx context.Context, cfg TLSConfig) error {
	if _, err := c.do(ctx, http.MethodPost, trustedHopPath, trustedHop(), nil); err != nil {
		return err
	}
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
		if status, err := c.do(ctx, http.MethodDelete, panelServerURL, nil, nil); err != nil && status != http.StatusNotFound && status != http.StatusBadRequest {
			return err
		}
		return c.ensurePanelGuard(ctx, cfg)
	}
	if _, err := c.do(ctx, http.MethodPost, tlsServerURL, cfg.tlsServer(), nil); err != nil {
		return err
	}
	if !cfg.panelListen() {
		if status, err := c.do(ctx, http.MethodDelete, panelServerURL, nil, nil); err != nil && status != http.StatusNotFound && status != http.StatusBadRequest {
			return err
		}
	} else if _, err := c.do(ctx, http.MethodPost, panelServerURL, cfg.panelServer(), nil); err != nil {
		return err
	}
	return c.ensurePanelGuard(ctx, cfg)
}

// GetTLS returns the tls app as Caddy holds it (for tests and status checks).
func (c *Client) GetTLS(ctx context.Context) (json.RawMessage, error) {
	var raw json.RawMessage
	_, err := c.do(ctx, http.MethodGet, tlsAppPath, nil, &raw)
	return raw, err
}
