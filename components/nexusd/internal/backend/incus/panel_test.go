package incus

import (
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

var panelArgs = ops.PlatformCellEnsureArgs{Role: "panel", Version: "1.0.0", Image: dg}

// ADR-0022: p-panel gets the nexusd socket, the relay and the keys directory as devices, a fixed address, resource defaults,
// the Debian packages and the unprivileged user with the uid the keys on the host belong to; a second call changes nothing.
func TestPlatformPanelProvisioning(t *testing.T) {
	m, b, ctx := sshMockBackend(t)
	b.Listen = []string{"unix:/run/nexusd/nexusd.sock", "127.0.0.1:7710"}
	b.PanelKeysDir = t.TempDir()
	ready := false
	m.exec = func(argv []string) (int, string) {
		if argv[0] == "/usr/bin/test" && !ready {
			return 1, ""
		}
		return 0, ""
	}
	res, err := b.PlatformCellEnsure(ctx, panelArgs)
	if err != nil {
		t.Fatal(err)
	}
	if res.Cell != "p-panel" || res.Role != "panel" || !res.Changed {
		t.Fatalf("%+v", res)
	}
	body := m.posts[0]
	devs := body["devices"].(map[string]any)
	nic := devs["eth0"].(map[string]any)
	if nic["ipv4.address"] != "10.77.0.7" || nic["security.port_isolation"] != nil {
		t.Errorf("fixed address and no port isolation: %v", nic)
	}
	sock := devs["nexusd"].(map[string]any)
	if sock["type"] != "proxy" || sock["bind"] != "instance" || sock["listen"] != "unix:/run/nexusd/nexusd.sock" || sock["connect"] != "unix:/run/nexusd/nexusd.sock" || sock["uid"] != "2000" || sock["mode"] != "0660" {
		t.Errorf("nexusd socket proxy: %v", sock)
	}
	if rel := devs["relay"].(map[string]any); rel["listen"] != "tcp:127.0.0.1:7720" || rel["connect"] != "tcp:127.0.0.1:7720" || rel["bind"] != "instance" {
		t.Errorf("relay proxy: %v", rel)
	}
	keys := devs["cpkeys"].(map[string]any)
	if keys["type"] != "disk" || keys["source"] != b.PanelKeysDir || keys["path"] != "/etc/opennexus-cp" || keys["readonly"] != "true" || keys["shift"] != "true" {
		t.Errorf("keys directory must be mounted read only: %v", keys)
	}
	if root := devs["root"].(map[string]any); root["size"] != "20GiB" {
		t.Errorf("resource defaults: %v", root)
	}
	if cfg := body["config"].(map[string]any); cfg["limits.cpu"] != "2" || cfg["limits.memory"] != "2048MiB" || cfg[keyRole] != "panel" || cfg[keyIsol] != nil {
		t.Errorf("limits and role: %v", cfg)
	}
	log := strings.Join(flatten(m.execs), " ")
	for _, want := range []string{"php8.4-fpm", "php8.4-pgsql", "postgresql", "caddy", "--uid 2000", "nexus-cp"} {
		if !strings.Contains(log, want) {
			t.Errorf("missing %q in %v", want, m.execLog())
		}
	}
	if l, _ := b.CellList(ctx, ops.NoArgs{}); len(l.Cells) != 0 {
		t.Errorf("cell.list must not show the platform cell: %+v", l)
	}
	ready = true
	n := len(m.execs)
	res, err = b.PlatformCellEnsure(ctx, panelArgs)
	if err != nil || res.Changed || len(m.execs) != n+1 { // exactly the marker test
		t.Fatalf("not idempotent: %+v %v (%d new execs)", res, err, len(m.execs)-n)
	}
	st, err := b.PlatformCellStatus(ctx, ops.PlatformCellStatusArgs{Role: "panel"})
	if err != nil || len(st.Cells) != 1 || st.Cells[0].Cell != "p-panel" || st.Cells[0].State != "running" {
		t.Fatalf("status: %+v %v", st, err)
	}
}

// Without a unix socket of nexusd or without the keys directory nothing is created and the error says what is missing.
func TestPlatformPanelNeedsSocketAndKeys(t *testing.T) {
	m, b, ctx := sshMockBackend(t)
	b.PanelKeysDir = t.TempDir()
	b.Listen = []string{"127.0.0.1:7710"}
	if _, err := b.PlatformCellEnsure(ctx, panelArgs); err == nil || !strings.Contains(err.Error(), "unix socket") {
		t.Fatalf("want an error about the socket: %v", err)
	}
	b.Listen = []string{"unix:/run/nexusd/nexusd.sock"}
	b.PanelKeysDir = b.PanelKeysDir + "/missing"
	if _, err := b.PlatformCellEnsure(ctx, panelArgs); err == nil || !strings.Contains(err.Error(), "keygen") {
		t.Fatalf("want an error about the keys directory: %v", err)
	}
	if len(m.posts) != 0 {
		t.Errorf("no cell may be created: %v", m.posts)
	}
}
