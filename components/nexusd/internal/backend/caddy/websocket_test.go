package caddy

import (
	"context"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// WebSockets (Socket.IO of an uploaded game) pass the edge because Caddy's reverse_proxy handles `Connection: Upgrade` itself, on
// plain HTTP/1.1 to the upstream. This test keeps it that way: the proxy handler of an app route must stay free of everything that
// breaks an upgrade (an upstream transport that speaks h2c, buffering, flush or read/write timeouts, a response handler for the
// 101), and no handler in front of it may match or refuse the Upgrade header. Written against the Caddy documentation; the
// behaviour itself needs one test on a real host (see docs).
func proxyOf(t *testing.T, handlers []any) map[string]any {
	t.Helper()
	var proxy map[string]any
	for _, h := range handlers {
		if m, ok := h.(map[string]any); ok && m["handler"] == "reverse_proxy" {
			proxy = m
		}
	}
	if proxy == nil {
		t.Fatal("no reverse_proxy handler")
	}
	return proxy
}

func TestAppRouteKeepsWebSocketUpgradesWorking(t *testing.T) {
	full := &ops.RouteOptions{
		Redirect: &ops.RouteRedirect{WWW: "to_apex", HTTPS: true}, ErrorPages: map[string]string{"404": "/404.html", "500": "/500.html"},
		IPDeny: []string{"203.0.113.9"}, Headers: map[string]string{"X-Frame-Options": "SAMEORIGIN"}, StaticCacheSeconds: 3600, MaxBodyMB: 64,
	}
	for name, o := range map[string]*ops.RouteOptions{"no options": nil, "all options": full} {
		t.Run(name, func(t *testing.T) {
			handlers := append(optionHandlers("www.game.example.com", o), proxyHandler("10.77.0.5:3000", o, Transport{}))
			proxy := proxyOf(t, handlers)
			if _, ok := proxy["transport"]; ok {
				t.Error("a plain upstream gets no transport block: Caddy talks HTTP/1.1, which is what the upgrade needs (no h2c, no versions)")
			}
			for _, k := range []string{"flush_interval", "request_buffers", "response_buffers", "buffer_requests", "buffer_responses", "stream_timeout", "stream_close_delay", "load_balancing", "health_checks"} {
				if _, ok := proxy[k]; ok {
					t.Errorf("reverse_proxy must not set %s", k)
				}
			}
			// the only response handlers are the error pages of the route; they match status codes, never 101
			if raw, err := json.Marshal(proxy["handle_response"]); err == nil && strings.Contains(string(raw), "101") {
				t.Errorf("a response handler must never match 101 Switching Protocols: %s", raw)
			}
			// nothing in front of the proxy looks at Upgrade or Connection, and a request body limit does not touch the upgraded stream
			all, _ := json.Marshal(handlers)
			for _, bad := range []string{"Upgrade", "upgrade", `"Connection"`, "read_timeout", "write_timeout", "idle_timeout"} {
				if strings.Contains(string(all), bad) {
					t.Errorf("the route mentions %q: %s", bad, all)
				}
			}
		})
	}
}

func TestPublicListenerPassesUpgradesToThePlainEdgeServer(t *testing.T) {
	c := TLSConfig{PanelHosts: []string{"panel.example.com"}, CellNets: []string{"10.77.0.0/24"}}
	b, _ := json.Marshal(c.tlsServer())
	j := string(b)
	if !strings.Contains(j, `"dial":"127.0.0.1:80"`) || !strings.Contains(j, `"X-Forwarded-Proto":["https"]`) {
		t.Errorf("the TLS hop must forward to the plain server and say https: %s", j)
	}
	// server-level timeouts would end a quiet WebSocket (Caddy hijacks the connection after the upgrade, but keep the config free of them)
	for _, bad := range []string{"read_timeout", "write_timeout", "idle_timeout", "read_header_timeout", `"h3"`} {
		if strings.Contains(j, bad) {
			t.Errorf("unexpected %s in the TLS server: %s", bad, j)
		}
	}
	if !strings.Contains(j, `"protocols":["h1","h2"]`) {
		t.Errorf("h1 must stay on for Socket.IO's WebSocket upgrade: %s", j)
	}
}

// TestSetTLSTrustsTheLoopbackHop: the TLS listeners forward to the plain server over 127.0.0.1. Without trusted_proxies on that
// server Caddy rewrites X-Forwarded-Proto to "http" and X-Forwarded-For to 127.0.0.1, so an app with TRUST_PROXY=1 would see
// neither HTTPS nor the player's address. Only loopback is trusted.
func TestSetTLSTrustsTheLoopbackHop(t *testing.T) {
	var got map[string]any
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path == trustedHopPath && r.Method == http.MethodPost {
			_ = json.NewDecoder(r.Body).Decode(&got)
		}
		if r.Method == http.MethodGet {
			_, _ = w.Write([]byte("[]"))
			return
		}
		w.WriteHeader(http.StatusOK)
	}))
	defer srv.Close()
	_ = New(srv.URL).SetTLS(context.Background(), TLSConfig{})
	if got == nil {
		t.Fatal("SetTLS did not set trusted_proxies on the plain server")
	}
	raw, _ := json.Marshal(got)
	if string(raw) != `{"ranges":["127.0.0.1/32"],"source":"static"}` {
		t.Fatalf("trusted_proxies must be exactly loopback: %s", raw)
	}
}
