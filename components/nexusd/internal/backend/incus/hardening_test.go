package incus

import (
	"context"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// T-02 (B-02): every cell NIC carries the MAC/IPv4/IPv6 filters (project
// cells and platform cells alike).
func TestNICFiltersOnEveryCell(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	nic := m.posts[0]["devices"].(map[string]any)["eth0"].(map[string]any)
	for _, k := range []string{"security.mac_filtering", "security.ipv4_filtering", "security.ipv6_filtering"} {
		if nic[k] != "true" {
			t.Errorf("%s = %v, want true (nic: %v)", k, nic[k], nic)
		}
	}
	if nic["ipv4.address"] != "10.77.0.10" || nic["security.port_isolation"] != "true" {
		t.Errorf("static address and port isolation must stay: %v", nic)
	}
	startCaddy(t, b, nil)
	if _, err := b.PlatformCellEnsure(context.Background(), edgeArgs); err != nil {
		t.Fatal(err)
	}
	var edge map[string]any
	for _, p := range m.posts {
		if p["name"] == "p-edge" {
			edge = p["devices"].(map[string]any)["eth0"].(map[string]any)
		}
	}
	if edge == nil || edge["security.mac_filtering"] != "true" || edge["security.ipv4_filtering"] != "true" || edge["security.ipv6_filtering"] != "true" {
		t.Errorf("edge nic: %v", edge)
	}
}

// A cell created before the filters existed gets them on its next start.
func TestNICFiltersAddedToOldCellOnStart(t *testing.T) {
	m, b := newMock(t)
	ctx := context.Background()
	createCell(t, b, cellA)
	dev := m.instances[cellA]["expanded_devices"].(map[string]any)["eth0"].(map[string]string)
	for k := range nicFilters { // simulate a cell from before B-02
		delete(dev, k)
	}
	if _, err := b.CellStop(ctx, ops.CellRef{Name: cellA}); err != nil {
		t.Fatal(err)
	}
	if _, err := b.CellStart(ctx, ops.CellRef{Name: cellA}); err != nil {
		t.Fatal(err)
	}
	dev = m.instances[cellA]["expanded_devices"].(map[string]any)["eth0"].(map[string]string)
	for k, v := range nicFilters {
		if dev[k] != v {
			t.Errorf("%s = %q after start", k, dev[k])
		}
	}
	if dev["ipv4.address"] != "10.77.0.10" || dev["network"] != "nexusbr0" {
		t.Errorf("the rest of the device must be kept: %v", dev)
	}
}

func autostart(m *mockIncus, name string) string {
	return m.instances[name]["config"].(map[string]string)["boot.autostart"]
}

// T-07 (B-07): a stopped or deleted cell does not come back after a reboot;
// start and undelete restore the state.
func TestStoppedAndDeletedCellsDoNotAutostart(t *testing.T) {
	m, b := newMock(t)
	ctx := context.Background()
	createCell(t, b, cellA)
	createCell(t, b, cellB)
	if autostart(m, cellA) != "true" || autostart(m, cellB) != "true" {
		t.Fatalf("running cells autostart: %s %s", autostart(m, cellA), autostart(m, cellB))
	}
	if _, err := b.CellStop(ctx, ops.CellRef{Name: cellA}); err != nil {
		t.Fatal(err)
	}
	if autostart(m, cellA) != "false" {
		t.Fatalf("cell.stop must set boot.autostart=false, got %q", autostart(m, cellA))
	}
	if autostart(m, cellB) != "true" {
		t.Fatalf("other cells are untouched")
	}
	if _, err := b.CellStart(ctx, ops.CellRef{Name: cellA}); err != nil {
		t.Fatal(err)
	}
	if autostart(m, cellA) != "true" {
		t.Fatalf("cell.start restores autostart, got %q", autostart(m, cellA))
	}

	// delete: stopped, marked, never autostart
	if _, err := b.CellDelete(ctx, ops.CellRef{Name: cellB}); err != nil {
		t.Fatal(err)
	}
	if autostart(m, cellB) != "false" || m.instances[cellB]["status"] != "Stopped" {
		t.Fatalf("a deleted cell stays down: autostart=%q status=%v", autostart(m, cellB), m.instances[cellB]["status"])
	}
	// delete of an already stopped cell sets it as well
	if _, err := b.CellStop(ctx, ops.CellRef{Name: cellA}); err != nil {
		t.Fatal(err)
	}
	m.instances[cellA]["config"].(map[string]string)["boot.autostart"] = "true" // e.g. set by hand
	if _, err := b.CellDelete(ctx, ops.CellRef{Name: cellA}); err != nil {
		t.Fatal(err)
	}
	if autostart(m, cellA) != "false" {
		t.Fatalf("cell.delete must set boot.autostart=false even for a stopped cell")
	}
	// a pending deletion cannot be started, and undelete leaves a stopped cell stopped
	if _, err := b.CellStart(ctx, ops.CellRef{Name: cellB}); err == nil {
		t.Fatal("start of a pending-deletion cell must fail")
	}
	if _, err := b.CellUndelete(ctx, ops.CellRef{Name: cellB}); err != nil {
		t.Fatal(err)
	}
	if autostart(m, cellB) != "false" {
		t.Fatalf("undelete of a stopped cell: autostart stays false until cell.start, got %q", autostart(m, cellB))
	}
	if _, err := b.CellStart(ctx, ops.CellRef{Name: cellB}); err != nil {
		t.Fatal(err)
	}
	if autostart(m, cellB) != "true" {
		t.Fatalf("start after undelete restores autostart")
	}
}
