package caddy

import (
	"encoding/json"
	"strings"
	"testing"
)

func TestPublicListenersTLSPolicy(t *testing.T) {
	c := TLSConfig{PanelHosts: []string{"panel.example.com"}, CellNets: []string{"10.77.0.0/24"}}
	for name, srv := range map[string]map[string]any{"443": c.tlsServer(), "panel": c.panelServer()} {
		b, _ := json.Marshal(srv)
		j := string(b)
		for _, want := range []string{`"protocol_min":"tls1.3"`, `"curves":["x25519mlkem768","x25519"]`, `"protocols":["h1","h2"]`, `"delete":["Server"]`} {
			if !strings.Contains(j, want) {
				t.Errorf("%s: missing %s in %s", name, want, j)
			}
		}
		if strings.Contains(j, "h3") || strings.Contains(j, "tls1.2") {
			t.Errorf("%s: h3/tls1.2 must be off by default", name)
		}
		if got := strings.Contains(j, "Strict-Transport-Security"); got != (name == "panel") {
			t.Errorf("%s: HSTS present=%v", name, got)
		}
	}
	c.HTTP3 = true
	if b, _ := json.Marshal(c.tlsServer()); !strings.Contains(string(b), `"h3"`) {
		t.Error("HTTP3 opt-in has no effect")
	}
}
