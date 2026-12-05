// Package caddy manages routes through the Caddy admin API.
//
// It assumes the Caddy config written by the incus backend for the platform
// edge cell: an HTTP server named "nexus". Upstreams are "<cell address>:<port>"
// (computed by the caller). The admin API of the edge cell is reached through
// a unix socket on the host ("unix:/path") and is not reachable from any
// cell. Written against the documented admin API; covered by tests against
// a mock, not yet run against a real Caddy.
package caddy

import (
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"io"
	"net"
	"net/http"
	"strconv"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/defaultpages"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

const (
	routesPath = "/config/apps/http/servers/nexus/routes"
	idPrefix   = "nexus-route."
)

// Client talks to the Caddy admin API.
type Client struct {
	base string
	http *http.Client
}

// New returns a client for the admin API at base, e.g. http://127.0.0.1:2019.
func New(base string) *Client {
	if sock, ok := strings.CutPrefix(base, "unix:"); ok {
		return &Client{base: "http://localhost:2019", http: &http.Client{Timeout: 10 * time.Second, Transport: &http.Transport{
			DialContext: func(ctx context.Context, _, _ string) (net.Conn, error) {
				return (&net.Dialer{}).DialContext(ctx, "unix", sock)
			},
		}}}
	}
	return &Client{base: strings.TrimRight(base, "/"), http: &http.Client{Timeout: 10 * time.Second}}
}

func (c *Client) do(ctx context.Context, method, path string, in, out any) (int, error) {
	var body io.Reader
	if in != nil {
		b, err := json.Marshal(in)
		if err != nil {
			return 0, err
		}
		body = bytes.NewReader(b)
	}
	req, err := http.NewRequestWithContext(ctx, method, c.base+path, body)
	if err != nil {
		return 0, err
	}
	req.Header.Set("Content-Type", "application/json")
	req.Host = "localhost:2019" // the admin API only accepts its own origin
	resp, err := c.http.Do(req)
	if err != nil {
		return 0, err
	}
	defer resp.Body.Close()
	data, _ := io.ReadAll(io.LimitReader(resp.Body, 1<<20))
	if resp.StatusCode >= 300 {
		return resp.StatusCode, fmt.Errorf("caddy %s %s: %s: %s", method, path, resp.Status, bytes.TrimSpace(data))
	}
	if out != nil {
		return resp.StatusCode, json.Unmarshal(data, out)
	}
	return resp.StatusCode, nil
}

type caddyRoute struct {
	ID    string `json:"@id"`
	Match []struct {
		Host []string `json:"host"`
	} `json:"match"`
	Handle []struct {
		Handler   string `json:"handler"`
		URI       string `json:"uri"`
		Upstreams []struct {
			Dial string `json:"dial"`
		} `json:"upstreams"`
	} `json:"handle"`
}

// Load replaces Caddy's whole running configuration (POST /load). Used when provisioning the edge: Debian's package
// starts Caddy with its Caddyfile once and autosaves that config, which `--resume` would otherwise keep preferring.
func (c *Client) Load(ctx context.Context, config []byte) error {
	_, err := c.do(ctx, http.MethodPost, "/load", json.RawMessage(config), nil)
	return err
}

// Set replaces the route for a.Host; tls is reported as given (the caller
// knows whether TLS terminates at a tunnel edge).
func (c *Client) Set(ctx context.Context, a ops.RouteSetArgs, upstream, tls string) (ops.Route, error) {
	return c.SetTransport(ctx, a, upstream, tls, Transport{})
}

// Transport is how the edge talks to the upstream: plain http (zero value), https, or https without certificate check
// (tlsInsecureInternal of a container service; the connection never leaves the cell bridge).
type Transport struct{ HTTPS, Insecure bool }

// SetTransport is Set with an explicit upstream transport.
func (c *Client) SetTransport(ctx context.Context, a ops.RouteSetArgs, upstream, tls string, t Transport) (ops.Route, error) {
	id := routeID(a.Cell, a.Service, a.Host)
	// A moved route (other cell/service for the same host) must replace the old one.
	if old, err := c.List(ctx, "pending"); err == nil {
		for _, r := range old {
			if r.Host == a.Host && routeID(r.Cell, r.Service, r.Host) != id {
				c.do(ctx, http.MethodDelete, "/id/"+routeID(r.Cell, r.Service, r.Host), nil, nil)
			}
		}
	}
	route := map[string]any{
		"@id":    id,
		"match":  []any{map[string]any{"host": []string{a.Host}}},
		"handle": append(optionHandlers(a.Host, a.Options), proxyHandler(upstream, a.Options, t)),
	}
	if a.Page != "" {
		// the edge answers with the default page (finished HTML in the edge cell) instead of forwarding
		page, ok := PageRoute(id, a.Host, defaultpages.PagesDir, a.Page)
		if !ok {
			return ops.Route{}, ops.Errorf(ops.CodeArgsInvalid, "unknown page %q", a.Page)
		}
		route = page
	}
	// Upsert without a window in which the live route is gone: PATCH replaces
	// an existing @id in place, POST appends a new route.
	status, err := c.do(ctx, http.MethodPatch, "/id/"+id, route, nil)
	if status == http.StatusNotFound {
		_, err = c.do(ctx, http.MethodPost, routesPath, route, nil)
	}
	if err != nil {
		return ops.Route{}, err
	}
	return ops.Route{Host: a.Host, Cell: a.Cell, Service: a.Service, Port: a.Port, TLS: tls, Page: a.Page, Options: !a.Options.Empty()}, nil
}

// DenyID is the @id of the route that refuses requests from the cell network.
const DenyID = "nexus-deny-cells"

// EnsureDenyFrom makes the first route of the edge refuse (403, connection
// closed) every request whose source address is in ranges: cells must not
// reach the services of other customers through the edge and around the
// protection at the Cloudflare border (B-10). Customer traffic arrives
// through the tunnel's proxy device, from the loopback of the edge cell. The
// route is replaced if present and inserted at index 0 otherwise, so the
// order of the customer routes behind it does not matter.
func (c *Client) EnsureDenyFrom(ctx context.Context, ranges []string) error {
	route := map[string]any{
		"@id":      DenyID,
		"match":    []any{map[string]any{"remote_ip": map[string]any{"ranges": ranges}}},
		"handle":   []any{map[string]any{"handler": "static_response", "status_code": 403, "close": true}},
		"terminal": true,
	}
	status, err := c.do(ctx, http.MethodPatch, "/id/"+DenyID, route, nil)
	if status != http.StatusNotFound {
		return err
	}
	// insert at index 0; Caddy refuses an index into an empty array ("array index out of bounds: 0", found on the first
	// real host with Caddy 2.6), so an empty route list gets the route appended instead
	var routes []json.RawMessage
	if _, err := c.do(ctx, http.MethodGet, routesPath, nil, &routes); err != nil {
		return err
	}
	if len(routes) == 0 {
		_, err = c.do(ctx, http.MethodPost, routesPath, route, nil)
		return err
	}
	_, err = c.do(ctx, http.MethodPut, routesPath+"/0", route, nil)
	return err
}

// routeID encodes cell, service and host: "nexus-route.<cell>.<service>.<host>".
// Cell and service names contain no dots, so the id stays unambiguous.
func routeID(cell, service, host string) string { return idPrefix + cell + "." + service + "." + host }

// Delete removes the route for host.
func (c *Client) Delete(ctx context.Context, host string) error {
	routes, err := c.List(ctx, "pending")
	if err != nil {
		return err
	}
	for _, r := range routes {
		if r.Host == host {
			_, err = c.do(ctx, http.MethodDelete, "/id/"+routeID(r.Cell, r.Service, r.Host), nil, nil)
			return err
		}
	}
	return ops.Errorf(ops.CodeRouteNotFound, "route '%s' not found", host)
}

// List returns the routes managed by nexusd (identified by @id prefix).
func (c *Client) List(ctx context.Context, tls string) ([]ops.Route, error) {
	var raw []caddyRoute
	if _, err := c.do(ctx, http.MethodGet, routesPath, nil, &raw); err != nil {
		return nil, err
	}
	out := []ops.Route{}
	for _, r := range raw {
		if !strings.HasPrefix(r.ID, idPrefix) || len(r.Match) == 0 || len(r.Match[0].Host) == 0 || len(r.Handle) == 0 {
			continue
		}
		proxy := -1
		for i, h := range r.Handle {
			if h.Handler == "reverse_proxy" && len(h.Upstreams) > 0 {
				proxy = i
			}
		}
		if proxy < 0 {
			// a page route (route.set `page`): the rewrite handler names the page, the port is not kept
			parts := strings.SplitN(strings.TrimPrefix(r.ID, idPrefix), ".", 3)
			for _, h := range r.Handle {
				if page, ok := strings.CutSuffix(strings.TrimPrefix(h.URI, "/"), ".{nx_lang}.html"); ok && h.Handler == "rewrite" && len(parts) == 3 {
					out = append(out, ops.Route{Host: r.Match[0].Host[0], Cell: parts[0], Service: parts[1], TLS: tls, Page: page})
				}
			}
			continue
		}
		// cell and service come from the id; the dial address is "<cell>-<service>.incus:<port>"
		parts := strings.SplitN(strings.TrimPrefix(r.ID, idPrefix), ".", 3)
		_, port, ok := strings.Cut(r.Handle[proxy].Upstreams[0].Dial, ":")
		p, _ := strconv.Atoi(port)
		if !ok || len(parts) != 3 {
			continue
		}
		out = append(out, ops.Route{Host: r.Match[0].Host[0], Cell: parts[0], Service: parts[1], Port: p, TLS: tls, Options: proxy > 0})
	}
	return out, nil
}
