package incus

import (
	"context"
	"encoding/json"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Review 2026-12 (checkpoint B/C), findings BC-01 and BC-02: routes follow the instance; a freed address is not reused at once.

func routeDials(c *caddyMock) []string {
	var out []string
	for _, r := range c.Routes() {
		var v struct {
			ID     string `json:"@id"`
			Handle []struct {
				Upstreams []struct {
					Dial string `json:"dial"`
				} `json:"upstreams"`
			} `json:"handle"`
		}
		if json.Unmarshal(r, &v) != nil || !strings.HasPrefix(v.ID, "nexus-route.") {
			continue
		}
		for _, h := range v.Handle {
			for _, u := range h.Upstreams {
				out = append(out, u.Dial)
			}
		}
	}
	return out
}

func edgeWithMock(t *testing.T) (*mockIncus, *Backend, *caddyMock) {
	t.Helper()
	m, b := newMock(t)
	cm := startCaddyMock(t, b, nil)
	ready := false
	m.exec = func(argv []string) (int, string) {
		if argv[0] == "/usr/bin/test" && argv[len(argv)-1] == edgeReadyMk && !ready {
			return 1, ""
		}
		return 0, ""
	}
	if _, err := b.PlatformCellEnsure(context.Background(), edgeArgs); err != nil {
		t.Fatal(err)
	}
	ready = true
	ociSetup(m, b)
	m.exec = func([]string) (int, string) { return 0, "" }
	return m, b, cm
}

func allRoutes(c *caddyMock) string {
	var s []string
	for _, r := range c.Routes() {
		s = append(s, string(r))
	}
	return strings.Join(s, "\n")
}

// BC-01: an update moves the routes (address, port, transport) to the new instance BEFORE the old instance is deleted, and the
// old address is not handed to the next cell or service.
func TestUpdateMovesRoutesBeforeTheOldAddressIsFreed(t *testing.T) {
	m, b, cm := edgeWithMock(t)
	ctx := context.Background()
	createCell(t, b, cellA)
	a := imgDeploy()
	deployOK(t, b, a)
	oldName, oldCfg := onlyService(t, m)
	oldIP := oldCfg[keyIP]
	if _, err := b.RouteSet(ctx, ops.RouteSetArgs{Host: "a.example.com", Cell: cellA, Service: svcImg, Port: 8080}); err != nil {
		t.Fatal(err)
	}
	if d := routeDials(cm); len(d) != 1 || d[0] != oldIP+":8080" {
		t.Fatalf("route before the update: %v", d)
	}
	var atDelete []string
	m.onDelete = func(name string) {
		if name == oldName {
			atDelete = routeDials(cm)
		}
	}
	a.Image.Digest = "sha256:" + strings.Repeat("d", 64)
	a.Upstream = &ops.ImageUpstream{Scheme: "https"} // the transport changes with the update as well
	deployOK(t, b, a)
	newName, newCfg := onlyService(t, m)
	if newName == oldName || newCfg[keyIP] == oldIP {
		t.Fatalf("expected a new instance with a new address: %s %s", newName, newCfg[keyIP])
	}
	if len(atDelete) != 1 || atDelete[0] != newCfg[keyIP]+":8080" {
		t.Errorf("when the old instance was deleted the route must already point at the new one: %v", atDelete)
	}
	if d := routeDials(cm); len(d) != 1 || d[0] != newCfg[keyIP]+":8080" || !strings.Contains(allRoutes(cm), `"protocol":"http"`) {
		t.Errorf("route after the update: %v\n%s", d, allRoutes(cm))
	}
	// the old address goes to nobody for the cool-down: not to a new cell, not to a new service
	createCell(t, b, cellB)
	if ip := m.instances[cellB]["config"].(map[string]string)[keyIP]; ip == oldIP {
		t.Errorf("the address of the replaced instance went to another cell: %s", ip)
	}
	for _, d := range routeDials(cm) {
		if strings.HasPrefix(d, oldIP+":") {
			t.Errorf("a route still points at the released address: %s", d)
		}
	}
}

// BC-01: if the routes cannot be moved the old instance (and its address) stays and the new one is removed.
func TestUpdateKeepsTheOldInstanceWhenTheRoutesCannotMove(t *testing.T) {
	m, b, cm := edgeWithMock(t)
	ctx := context.Background()
	createCell(t, b, cellA)
	a := imgDeploy()
	deployOK(t, b, a)
	oldName, oldCfg := onlyService(t, m)
	if _, err := b.RouteSet(ctx, ops.RouteSetArgs{Host: "a.example.com", Cell: cellA, Service: svcImg, Port: 8080}); err != nil {
		t.Fatal(err)
	}
	cm.mu.Lock()
	cm.failPath = "/id/nexus-route." + cellA + "." + svcImg + ".a.example.com"
	cm.mu.Unlock()
	a.Image.Digest = "sha256:" + strings.Repeat("d", 64)
	if _, err := b.WorkloadDeploy(ctx, a); err == nil {
		t.Fatal("the update must fail when the route cannot follow")
	}
	name, cfg := onlyService(t, m)
	if name != oldName || cfg[keyIP] != oldCfg[keyIP] || m.instances[oldName]["status"] != "Running" {
		t.Errorf("the old instance must stay and run: %s %v", name, m.instances[oldName]["status"])
	}
	if d := routeDials(cm); len(d) != 1 || d[0] != oldCfg[keyIP]+":8080" {
		t.Errorf("the route must still point at the old instance: %v", d)
	}
}

// BC-02: deleting a service while the edge exists but does not run is refused (its autosaved routes would come back with it).
func TestDeleteOfAServiceFailsClosedWithAStoppedEdge(t *testing.T) {
	m, b, cm := edgeWithMock(t)
	ctx := context.Background()
	createCell(t, b, cellA)
	deployOK(t, b, imgDeploy())
	name, _ := onlyService(t, m)
	if _, err := b.RouteSet(ctx, ops.RouteSetArgs{Host: "a.example.com", Cell: cellA, Service: svcImg, Port: 8080}); err != nil {
		t.Fatal(err)
	}
	m.instances[edgeName]["status"] = "Stopped"
	if _, err := b.WorkloadDelete(ctx, ops.WorkloadDeleteArgs{Cell: cellA, Service: svcImg}); err == nil {
		t.Fatal("delete with a stopped edge must be refused")
	}
	if _, ok := m.instances[name]; !ok {
		t.Error("the service instance must stay")
	}
	// an update is refused as well, before anything is touched
	a := imgDeploy()
	a.Image.Digest = "sha256:" + strings.Repeat("d", 64)
	posts := len(m.posts)
	if _, err := b.WorkloadDeploy(ctx, a); err == nil || len(m.posts) != posts {
		t.Errorf("update with a stopped edge: %v (posts %d -> %d)", err, posts, len(m.posts))
	}
	// the edge runs again: the delete works and removes the route first
	m.instances[edgeName]["status"] = "Running"
	if _, err := b.WorkloadDelete(ctx, ops.WorkloadDeleteArgs{Cell: cellA, Service: svcImg}); err != nil {
		t.Fatal(err)
	}
	if d := routeDials(cm); len(d) != 0 {
		t.Errorf("routes left: %v", d)
	}
	// a Caddy that does not answer is an error as well, never "no routes"
	deployOK(t, b, imgDeploy())
	cm.mu.Lock()
	cm.down = true
	cm.mu.Unlock()
	if _, err := b.WorkloadDelete(ctx, ops.WorkloadDeleteArgs{Cell: cellA, Service: svcImg}); err == nil {
		t.Error("delete with an edge that does not answer must be refused")
	}
}

// BC-02: after the edge (re)starts, ReconcileEdge points every route of a container service at the address of its instance, also a
// route that the autosaved configuration of Caddy brought back with a stale address; a service without a verifiable instance
// loses its routes.
func TestReconcileEdgeMovesStaleServiceRoutes(t *testing.T) {
	m, b, cm := edgeWithMock(t)
	ctx := context.Background()
	createCell(t, b, cellA)
	deployOK(t, b, imgDeploy())
	name, cfg := onlyService(t, m)
	if _, err := b.RouteSet(ctx, ops.RouteSetArgs{Host: "a.example.com", Cell: cellA, Service: svcImg, Port: 8080}); err != nil {
		t.Fatal(err)
	}
	// the route comes back from the autosave with the address of a stranger
	cm.mu.Lock()
	for i, r := range cm.routes {
		if strings.Contains(string(r), "nexus-route.") {
			cm.routes[i] = json.RawMessage(strings.ReplaceAll(string(r), cfg[keyIP]+":8080", "10.77.0.200:8080"))
		}
	}
	cm.mu.Unlock()
	if d := routeDials(cm); len(d) != 1 || d[0] != "10.77.0.200:8080" {
		t.Fatalf("setup: %v", d)
	}
	if err := b.ReconcileEdge(ctx); err != nil {
		t.Fatal(err)
	}
	if d := routeDials(cm); len(d) != 1 || d[0] != cfg[keyIP]+":8080" {
		t.Errorf("the route must follow the instance again: %v", d)
	}
	// the instance named by the record is gone: its routes go
	delete(m.instances, name)
	if err := b.ReconcileEdge(ctx); err != nil {
		t.Fatal(err)
	}
	if d := routeDials(cm); len(d) != 0 {
		t.Errorf("routes of a service without an instance must be removed: %v", d)
	}
}
