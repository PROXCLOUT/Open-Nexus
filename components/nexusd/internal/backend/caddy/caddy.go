// Package caddy manages routes through the Caddy admin API.
//
// UNTESTED SKELETON: written against the documented admin API, never run
// against a real Caddy. It assumes a Caddy config with an HTTP server named
// "nexus" and cells reachable as <cell>.incus.
package caddy

import (
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"strconv"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

const (
	routesPath = "/config/apps/http/servers/nexus/routes"
	idPrefix   = "nexus-route-"
)

// Client talks to the Caddy admin API.
type Client struct {
	base string
	http *http.Client
}

// New returns a client for the admin API at base, e.g. http://127.0.0.1:2019.
func New(base string) *Client {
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
		Upstreams []struct {
			Dial string `json:"dial"`
		} `json:"upstreams"`
	} `json:"handle"`
}

// Set replaces the route for a.Host. TLS stays "pending": certificate status
// is not queried yet.
func (c *Client) Set(ctx context.Context, a ops.RouteSetArgs) (ops.Route, error) {
	id := idPrefix + a.Host
	route := map[string]any{
		"@id":   id,
		"match": []any{map[string]any{"host": []string{a.Host}}},
		"handle": []any{map[string]any{
			"handler":   "reverse_proxy",
			"upstreams": []any{map[string]any{"dial": fmt.Sprintf("%s.incus:%d", a.Cell, a.Port)}},
		}},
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
	return ops.Route{Host: a.Host, Cell: a.Cell, Port: a.Port, TLS: "pending"}, nil
}

// Delete removes the route for host.
func (c *Client) Delete(ctx context.Context, host string) error {
	routes, err := c.List(ctx)
	if err != nil {
		return err
	}
	found := false
	for _, r := range routes {
		found = found || r.Host == host
	}
	if !found {
		return ops.Errorf(ops.CodeRouteNotFound, "route '%s' not found", host)
	}
	_, err = c.do(ctx, http.MethodDelete, "/id/"+idPrefix+host, nil, nil)
	return err
}

// List returns the routes managed by nexusd (identified by @id prefix).
func (c *Client) List(ctx context.Context) ([]ops.Route, error) {
	var raw []caddyRoute
	if _, err := c.do(ctx, http.MethodGet, routesPath, nil, &raw); err != nil {
		return nil, err
	}
	out := []ops.Route{}
	for _, r := range raw {
		if !strings.HasPrefix(r.ID, idPrefix) || len(r.Match) == 0 || len(r.Match[0].Host) == 0 ||
			len(r.Handle) == 0 || len(r.Handle[0].Upstreams) == 0 {
			continue
		}
		dial := r.Handle[0].Upstreams[0].Dial // "<cell>.incus:<port>"
		name, port, ok := strings.Cut(dial, ":")
		p, _ := strconv.Atoi(port)
		if !ok {
			continue
		}
		out = append(out, ops.Route{
			Host: r.Match[0].Host[0], Cell: strings.TrimSuffix(name, ".incus"), Port: p, TLS: "pending",
		})
	}
	return out, nil
}
