package incus

import (
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/url"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// pdnsClient is the small client for the PowerDNS authoritative HTTP API
// (/api/v1/servers/localhost). It never runs a shell, sends the API key only
// in the X-API-Key header and never puts a request body or the key into an
// error.
type pdnsClient struct {
	base string // http://<cell address>:8081
	key  string
	http *http.Client
}

const (
	pdnsTimeout   = 10 * time.Second
	pdnsMaxAnswer = 16 << 20
	pdnsServer    = "/api/v1/servers/localhost"
)

func newPdnsClient(base, key string) *pdnsClient {
	return &pdnsClient{base: strings.TrimRight(base, "/"), key: key, http: &http.Client{
		Timeout: pdnsTimeout,
		Transport: &http.Transport{
			Proxy:               nil,
			DialContext:         (&net.Dialer{Timeout: 5 * time.Second}).DialContext,
			MaxIdleConnsPerHost: 2,
			IdleConnTimeout:     30 * time.Second,
		},
		CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
	}}
}

// pdnsError is a non-2xx answer of PowerDNS.
type pdnsError struct {
	Status int
	Msg    string // PowerDNS "error" text (it names RRsets, never secrets), scrubbed and cut
}

func (e *pdnsError) Error() string { return fmt.Sprintf("powerdns answered %d: %s", e.Status, e.Msg) }

// do sends one request. body (if not nil) is JSON-encoded; a 2xx answer is decoded into out (if not nil).
func (c *pdnsClient) do(ctx context.Context, method, path string, body, out any) error {
	var rd io.Reader
	if body != nil {
		raw, err := json.Marshal(body)
		if err != nil {
			return err
		}
		rd = bytes.NewReader(raw)
	}
	req, err := http.NewRequestWithContext(ctx, method, c.base+pdnsServer+path, rd)
	if err != nil {
		return err
	}
	req.Header.Set("X-API-Key", c.key)
	req.Header.Set("Accept", "application/json")
	if body != nil {
		req.Header.Set("Content-Type", "application/json")
	}
	resp, err := c.http.Do(req)
	if err != nil {
		// the transport error names the URL (no key, no body); keep only the kind of failure
		return ops.Errorf(ops.CodeBackend, "the DNS cell does not answer (is p-dns running? platform.cell.ensure {role: dns})")
	}
	defer resp.Body.Close()
	data, err := io.ReadAll(io.LimitReader(resp.Body, pdnsMaxAnswer))
	if err != nil {
		return ops.Errorf(ops.CodeBackend, "the DNS cell answer was cut off")
	}
	if resp.StatusCode < 200 || resp.StatusCode > 299 {
		var e struct {
			Error string `json:"error"`
		}
		_ = json.Unmarshal(data, &e)
		msg := ops.Scrub(e.Error)
		if len(msg) > 300 {
			msg = msg[:300]
		}
		return &pdnsError{Status: resp.StatusCode, Msg: msg}
	}
	if out != nil && len(bytes.TrimSpace(data)) > 0 {
		if err := json.Unmarshal(data, out); err != nil {
			return ops.Errorf(ops.CodeBackend, "the DNS cell answered with something that is not JSON")
		}
	}
	return nil
}

// ---- API shapes (PowerDNS Authoritative API v1) ----

type pdnsRecord struct {
	Content  string `json:"content"`
	Disabled bool   `json:"disabled"`
}

type pdnsRRset struct {
	Name       string       `json:"name"`
	Type       string       `json:"type"`
	TTL        int          `json:"ttl,omitempty"`
	ChangeType string       `json:"changetype,omitempty"`
	Records    []pdnsRecord `json:"records,omitempty"`
}

type pdnsZone struct {
	ID           string      `json:"id"`
	Name         string      `json:"name"`
	Kind         string      `json:"kind"`
	Serial       int64       `json:"serial"`
	EditedSerial int64       `json:"edited_serial"`
	Notified     int64       `json:"notified_serial"`
	DNSSEC       bool        `json:"dnssec"`
	Masters      []string    `json:"masters"`
	RRsets       []pdnsRRset `json:"rrsets"`
}

func (z pdnsZone) serial() int64 {
	if z.EditedSerial > 0 {
		return z.EditedSerial
	}
	return z.Serial
}

type pdnsCryptokey struct {
	ID      int      `json:"id"`
	KeyType string   `json:"keytype"`
	Active  bool     `json:"active"`
	DS      []string `json:"ds"`
}

func zonePath(zone string) string { return "/zones/" + url.PathEscape(zone+".") }

func (c *pdnsClient) getZone(ctx context.Context, zone string, rrsets bool) (*pdnsZone, error) {
	var z pdnsZone
	p := zonePath(zone)
	if !rrsets {
		p += "?rrsets=false"
	}
	if err := c.do(ctx, http.MethodGet, p, nil, &z); err != nil {
		if pe, ok := err.(*pdnsError); ok && pe.Status == 404 {
			return nil, nil
		}
		return nil, err
	}
	return &z, nil
}

func (c *pdnsClient) listZones(ctx context.Context) ([]pdnsZone, error) {
	var zs []pdnsZone
	return zs, c.do(ctx, http.MethodGet, "/zones?dnssec=true", nil, &zs)
}

// setMetadata replaces one metadata kind of a zone; an empty list removes it.
func (c *pdnsClient) setMetadata(ctx context.Context, zone, kind string, values []string) error {
	p := zonePath(zone) + "/metadata/" + url.PathEscape(kind)
	if len(values) == 0 {
		err := c.do(ctx, http.MethodDelete, p, nil, nil)
		if pe, ok := err.(*pdnsError); ok && pe.Status == 404 {
			return nil
		}
		return err
	}
	return c.do(ctx, http.MethodPut, p, map[string]any{"kind": kind, "metadata": values}, nil)
}

func (c *pdnsClient) cryptokeys(ctx context.Context, zone string) ([]pdnsCryptokey, error) {
	var ks []pdnsCryptokey
	return ks, c.do(ctx, http.MethodGet, zonePath(zone)+"/cryptokeys", nil, &ks)
}
