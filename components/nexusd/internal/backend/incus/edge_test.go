package incus

import (
	"context"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// T-10 (B-10), edge part: the edge refuses requests from the cell network
// before any customer route can match; set at provisioning and at every route.set.
func TestEdgeRefusesTheCellNetwork(t *testing.T) {
	m, b := newMock(t)
	ctx := context.Background()
	var calls []string
	startCaddy(t, b, &calls)
	m.exec = func(argv []string) (int, string) { return 0, "" }
	createCell(t, b, cellA)
	m.instances[cellA]["config"].(map[string]string)[svcKey(svcA)] = `{"kind":"website","port":80,"units":["caddy.service"]}`
	if _, err := b.PlatformCellEnsure(ctx, edgeArgs); err != nil {
		t.Fatal(err)
	}
	joined := strings.Join(calls, "\n")
	for _, want := range []string{`PUT /config/apps/http/servers/nexus/routes/0`, `"@id":"nexus-deny-cells"`, `"remote_ip":{"ranges":["10.77.0.0/24"]}`, `"status_code":403`, `"terminal":true`} {
		if !strings.Contains(joined, want) {
			t.Errorf("edge setup lacks %q:\n%s", want, joined)
		}
	}
	calls = nil
	if _, err := b.RouteSet(ctx, ops.RouteSetArgs{Host: "a.example.com", Cell: cellA, Service: svcA, Port: 80}); err != nil {
		t.Fatal(err)
	}
	joined = strings.Join(calls, "\n")
	if di, ri := strings.Index(joined, "nexus-deny-cells"), strings.Index(joined, "nexus-route."); di < 0 || ri < 0 || di > ri {
		t.Errorf("the deny route must be ensured before a customer route is written:\n%s", joined)
	}
}
