package incus

import (
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// The control plane may reach what nexusd --panel-egress names (an SMTP relay) and nothing more than the other cells.
func TestPlatformPanelEgress(t *testing.T) {
	_, b, ctx := sshMockBackend(t)
	b.Listen = []string{"unix:/run/nexusd/nexusd.sock"}
	b.PanelKeysDir = t.TempDir()
	b.PanelEgress = []string{"api.example.com:587"}
	if _, err := b.PlatformCellEnsure(ctx, panelArgs); err != nil {
		t.Fatal(err)
	}
	createCell(t, b, cellA)
	if err := b.RebuildFirewall(ctx); err != nil {
		t.Fatal(err)
	}
	f := nftFake(b)
	rs := string(f.Stdin[len(f.Stdin)-1])
	if !strings.Contains(rs, `ip saddr 10.77.0.7 ip daddr { 203.0.113.7/32 } tcp dport { 587 } accept`) {
		t.Errorf("the panel needs its SMTP relay:\n%s", rs)
	}
	if strings.Contains(rs, `ip saddr 10.77.0.10 ip daddr { 203.0.113.7/32 }`) {
		t.Error("the relay is for the panel only, not for project cells")
	}
}

// The hostname of the panel is routed through the edge to p-panel (port 80), not to a service of a project cell.
func TestRouteSetForThePanel(t *testing.T) {
	m, b, ctx := sshMockBackend(t)
	b.Listen = []string{"unix:/run/nexusd/nexusd.sock"}
	b.PanelKeysDir = t.TempDir()
	m.exec = func(argv []string) (int, string) { return 0, "" }
	var calls []string
	startCaddy(t, b, &calls)
	args := ops.RouteSetArgs{Host: "panel.example.com", Cell: "p-panel", Service: "panel", Port: 80}
	if err := args.Validate(); err != nil {
		t.Fatal(err)
	}
	if _, err := b.PlatformCellEnsure(ctx, edgeArgs); err != nil {
		t.Fatal(err)
	}
	if _, err := b.RouteSet(ctx, args); err == nil {
		t.Fatal("without the panel cell there is nothing to route to")
	}
	if _, err := b.PlatformCellEnsure(ctx, panelArgs); err != nil {
		t.Fatal(err)
	}
	calls = nil
	if _, err := b.RouteSet(ctx, args); err != nil {
		t.Fatal(err)
	}
	if joined := strings.Join(calls, "\n"); !strings.Contains(joined, `"dial":"10.77.0.7:80"`) {
		t.Errorf("caddy calls:\n%s", joined)
	}
	bad := args
	bad.Service = "s-nothex"
	if bad.Validate() == nil {
		t.Error("only the panel service of the panel cell is special")
	}
	bad = args
	bad.Page = "maintenance"
	if bad.Validate() == nil {
		t.Error("the panel route has no page")
	}
}
