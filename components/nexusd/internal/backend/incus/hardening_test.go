package incus

import (
	"context"
	"strings"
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

// ADR-0028 1.1 / Konsequenzen: every key and device the generator emits is in this independent list (a new key needs a decision here).
func TestServiceInstanceConfigIsAllowlisted(t *testing.T) {
	m, b, _ := ociEnv(t)
	a := imgDeploy()
	a.Volumes = []ops.ImageVolume{{Name: "data", Path: "/data", SizeGB: 1}}
	a.Egress = []string{"api.example.com:443"}
	a.Env = ops.Env{Flat: map[string]string{"A": "1", "DB_URL": "x"}}
	deployOK(t, b, a)
	// a restart and a stop add runtime keys; look at the config after all of them
	if _, err := b.WorkloadRestart(context.Background(), ops.RestartArgs{Cell: cellA, Service: svcImg}); err != nil {
		t.Fatal(err)
	}
	name, cfg := onlyService(t, m)
	allowed := map[string]bool{}
	for _, k := range strings.Fields(`boot.autostart limits.cpu limits.memory limits.memory.enforce limits.memory.swap limits.processes limits.disk.priority
		raw.lxc linux.sysctl.user.max_user_namespaces security.guestapi security.idmap.isolated security.nesting security.privileged
		security.syscalls.deny security.syscalls.deny_compat security.syscalls.deny_default
		user.opennexus.parent user.opennexus.service user.opennexus.kind user.opennexus.image user.opennexus.digest user.opennexus.ip user.opennexus.egress
		user.opennexus.starts user.opennexus.prev user.opennexus.want environment.A environment.DB_URL`) {
		allowed[k] = true
	}
	for k := range cfg {
		if strings.HasPrefix(k, "oci.") { // derived by Incus from the image (the mock mimics it)
			continue
		}
		if !allowed[k] {
			t.Errorf("config key %q is not on the allowlist", k)
		}
		for _, bad := range []string{"raw.apparmor", "raw.idmap", "raw.seccomp", "linux.kernel_modules", "nvidia.", "security.syscalls.intercept", "security.devlxd", "boot.host_shutdown"} {
			if strings.HasPrefix(k, bad) {
				t.Errorf("forbidden key family %q present: %q", bad, k)
			}
		}
	}
	devs := m.instances[name]["expanded_devices"].(map[string]any)
	types := map[string]bool{}
	for dn, d := range devs {
		dm := d.(map[string]string)
		types[dm["type"]] = true
		if dm["type"] != "disk" && dm["type"] != "nic" {
			t.Errorf("device %s has the forbidden type %s", dn, dm["type"])
		}
		if dm["type"] == "disk" && dm["source"] != "" && !opaqueVolume.MatchString(dm["source"]) {
			t.Errorf("disk %s has a host source %q", dn, dm["source"])
		}
		if dm["type"] == "nic" && (dm["nictype"] != "" || dm["parent"] != "" || dm["network"] != "nexusbr0") {
			t.Errorf("nic %s: %v", dn, dm)
		}
	}
	if !types["disk"] || !types["nic"] {
		t.Errorf("types %v", types)
	}
}
