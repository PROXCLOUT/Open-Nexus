package incus

import (
	"context"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Direct mode: the panel hostname is served ONLY on its own TLS listener (:4200), refused on :443 and in clear text on :80.
func TestPanelHostGetsItsOwnListenerInDirectMode(t *testing.T) {
	e := newEdge(t)
	ctx := context.Background()
	e.b.Listen = []string{"unix:/run/nexusd/nexusd.sock"}
	e.b.PanelKeysDir = t.TempDir()
	if _, err := e.b.PlatformCellEnsure(ctx, panelArgs); err != nil {
		t.Fatal(err)
	}
	e.acme(t, false)
	if _, err := e.b.RouteSet(ctx, ops.RouteSetArgs{Host: "panel.example.com", Cell: "p-panel", Service: "panel", Port: 80}); err != nil {
		t.Fatal(err)
	}
	panel := e.cm.Config("/config/apps/http/servers/nexus-panel-tls")
	if !strings.Contains(panel, `":4200"`) || !strings.Contains(panel, `"not":[{"host":["panel.example.com"]}]`) {
		t.Errorf("panel listener:\n%s", panel)
	}
	if !strings.Contains(e.cm.Config("/config/apps/tls"), `"panel.example.com"`) {
		t.Error("the panel host needs its certificate (HTTP-01 on port 80)")
	}
	if tls := e.cm.Config("/config/apps/http/servers/nexus-tls"); !strings.Contains(tls, `"host":["panel.example.com"]`) || !strings.Contains(tls, `"status_code":404`) {
		t.Errorf(":443 must refuse the panel host:\n%s", tls)
	}
	var guard string
	for _, r := range e.cm.Routes() {
		if strings.Contains(string(r), "nexus-panel-plain-guard") {
			guard = string(r)
		}
	}
	if !strings.Contains(guard, "127.0.0.1/32") || !strings.Contains(guard, "/.well-known/acme-challenge/*") {
		t.Errorf("the plain server must refuse the panel host except via loopback and the ACME path: %s", guard)
	}
	// the guard sits behind the cell network block and in front of the customer routes
	if rs := e.cm.Routes(); len(rs) < 3 || !strings.Contains(string(rs[1]), "nexus-panel-plain-guard") {
		t.Errorf("route order: %d routes", len(e.cm.Routes()))
	}
	// deleting the panel route removes listener and guard
	if _, err := e.b.RouteDelete(ctx, ops.RouteDeleteArgs{Host: "panel.example.com"}); err != nil {
		t.Fatal(err)
	}
	if e.cm.Config("/config/apps/http/servers/nexus-panel-tls") != "" {
		t.Error("panel listener must go with the route")
	}
	for _, r := range e.cm.Routes() {
		if strings.Contains(string(r), "nexus-panel-plain-guard") {
			t.Error("guard must go with the route")
		}
	}
}

// node.ports.set: a host port of choice leads to the panel listener of the edge; nothing else on 4200.
func TestPortsForwardPanelListener(t *testing.T) {
	for _, hp := range []int{4200, 8443} {
		if err := (ops.NodePortsSetArgs{Forwards: []ops.PortForward{{Role: "edge", Proto: "tcp", HostPort: hp, CellPort: 4200}}}).Validate(); err != nil {
			t.Errorf("host port %d: %v", hp, err)
		}
	}
	for _, f := range []ops.PortForward{{Role: "edge", Proto: "tcp", HostPort: 443, CellPort: 4200}, {Role: "mail", Proto: "tcp", HostPort: 4200, CellPort: 4200}, {Role: "edge", Proto: "udp", HostPort: 4200, CellPort: 4200}} {
		if (ops.NodePortsSetArgs{Forwards: []ops.PortForward{f}}).Validate() == nil {
			t.Errorf("must be refused: %+v", f)
		}
	}
}
