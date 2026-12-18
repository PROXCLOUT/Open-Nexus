package incus

import (
	"context"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// An edge provisioned by an older nexusd runs Debian's /usr/bin/caddy (unit from the package plus the old drop-in):
// the next ensure brings the signed build, switches to the edge unit and keeps environment file and storage.
// UNTESTED on a real host: checked against the Incus mock.
func upgradeFixture(t *testing.T, binHash func() string) (*mockIncus, *Backend) {
	t.Helper()
	m, b := newMock(t)
	startCaddy(t, b, nil)
	m.exec = func(argv []string) (int, string) {
		switch {
		case argv[0] == "/usr/bin/sha256sum":
			if h := binHash(); h != "" {
				return 0, h + "  " + edgeCaddyBin + "\n"
			}
			return 1, "" // /usr/local/bin/caddy does not exist (Debian caddy)
		case argv[0] == "/usr/bin/test" && argv[len(argv)-1] == "/var/lib/caddy/caddy", argv[0] == "/usr/bin/test" && argv[len(argv)-1] == "/var/lib/caddy-config/caddy":
			return 1, "" // new storage does not exist yet
		}
		return 0, ""
	}
	m.files["p-edge\x00"+edgeDropIn] = []byte("[Service]\nExecStart=\nExecStart=/usr/bin/caddy run --resume --config /etc/caddy/nexus.json\n")
	m.files["p-edge\x00"+edgeEnvFile] = []byte("NEXUS_CLOUDFLARE_API_TOKEN=\"secret\"\n")
	return m, b
}

func TestReadyEdgeWithDebianCaddyGetsTheSignedBuild(t *testing.T) {
	m, b := upgradeFixture(t, func() string { return "" })
	if _, err := b.PlatformCellEnsure(context.Background(), edgeArgs); err != nil {
		t.Fatal(err)
	}
	ex := make([]string, 0)
	for _, a := range m.execs {
		ex = append(ex, strings.Join(a, " "))
	}
	all := strings.Join(ex, "\n")
	for _, want := range []string{
		"/usr/bin/mv -f -- " + edgeCaddyBin + ".new " + edgeCaddyBin,
		"/usr/bin/cp -a -- /var/lib/caddy/.local/share/caddy /var/lib/caddy/caddy",
		"/usr/bin/cp -a -- /var/lib/caddy/.config/caddy /var/lib/caddy-config/caddy",
		"/usr/bin/rm -f -- " + edgeDropIn,
		"/usr/bin/systemctl daemon-reload", "/usr/bin/systemctl enable caddy", "/usr/bin/systemctl restart caddy",
	} {
		if !strings.Contains(all, want) {
			t.Errorf("missing %q in:\n%s", want, all)
		}
	}
	if strings.Index(all, "mv -f") > strings.Index(all, "systemctl restart caddy") || strings.Index(all, "cp -a") > strings.Index(all, "systemctl restart caddy") {
		t.Error("binary and storage must be in place before the restart")
	}
	if len(m.files["p-edge\x00"+edgeCaddyBin+".new"]) == 0 || string(m.files["p-edge\x00"+edgeUnit]) != edgeUnitBody {
		t.Error("signed binary (temp path) and edge unit must be written")
	}
	if got := string(m.files["p-edge\x00"+edgeEnvFile]); got != "NEXUS_CLOUDFLARE_API_TOKEN=\"secret\"\n" {
		t.Errorf("the environment file must survive: %q", got)
	}
	if strings.Contains(all, "secret") {
		t.Error("no secret in argv")
	}
}

func TestEdgeWithMatchingCaddyHashIsNotRestarted(t *testing.T) {
	var b0 *Backend
	m, b := upgradeFixture(t, func() string { return b0.CaddyEntry.SHA256 })
	b0 = b
	n := len(m.execs)
	if _, err := b.PlatformCellEnsure(context.Background(), edgeArgs); err != nil {
		t.Fatal(err)
	}
	all := strings.Join(flatten(m.execs[n:]), " ")
	if strings.Contains(all, "restart caddy") || strings.Contains(all, "mv -f") {
		t.Errorf("matching hash must not touch Caddy: %s", all)
	}
	if _, ok := m.files["p-edge\x00"+edgeCaddyBin+".new"]; ok {
		t.Error("nothing may be pushed")
	}
}

func TestUnverifiableEdgeCaddyIsRefusedAndOldCaddyKeepsRunning(t *testing.T) {
	m, b := upgradeFixture(t, func() string { return "" })
	b.CaddyEntry.SHA256 = strings.Repeat("a", 64)
	_, err := b.PlatformCellEnsure(context.Background(), edgeArgs)
	if oe, ok := err.(*ops.Error); !ok || oe.Code != ops.CodeImageUnverified {
		t.Fatalf("want image_unverified, got %v", err)
	}
	all := strings.Join(flatten(m.execs), " ")
	if strings.Contains(all, "restart caddy") || strings.Contains(all, "rm -f -- "+edgeDropIn) {
		t.Errorf("a refused binary must leave the edge alone: %s", all)
	}
	if _, ok := m.files["p-edge\x00"+edgeUnit]; ok {
		t.Error("no unit may be written")
	}
}

func TestFailedEdgeCaddyUpgradeRestoresTheOldSetup(t *testing.T) {
	m, b := upgradeFixture(t, func() string { return "" })
	inner := m.exec
	failing := true
	m.exec = func(argv []string) (int, string) {
		if failing && len(argv) == 3 && argv[1] == "restart" && argv[2] == "caddy" {
			failing = false // the restore restart works
			return 1, ""
		}
		return inner(argv)
	}
	_, err := b.PlatformCellEnsure(context.Background(), edgeArgs)
	if err == nil || !strings.Contains(err.Error(), "previous Caddy restored") {
		t.Fatalf("want a restore error, got %v", err)
	}
	if string(m.files["p-edge\x00"+edgeDropIn]) == "" {
		t.Error("old drop-in must be back")
	}
	var lines []string
	for _, a := range m.execs {
		lines = append(lines, strings.Join(a, " "))
	}
	all := strings.Join(lines, "\n")
	last := all[strings.LastIndex(all, "rm -f -- "+edgeUnit):]
	if !strings.Contains(all, "rm -f -- "+edgeUnit) || !strings.Contains(last, "systemctl restart caddy") {
		t.Errorf("restore must drop the edge unit (Debian's applies again) and restart Caddy: %s", all)
	}
	if !strings.Contains(all, "rm -f -- "+edgeCaddyBin) {
		t.Errorf("restore must drop the new binary: %s", all)
	}
}

// The update restarts nexusd but does not ensure the existing edge again: the start reconcile brings the signed build.
func TestReconcileEdgeAtStartUpgradesDebianCaddy(t *testing.T) {
	var b0 *Backend
	debian := false
	m, b := upgradeFixture(t, func() string {
		if debian {
			return ""
		}
		return b0.CaddyEntry.SHA256
	})
	b0 = b
	if _, err := b.PlatformCellEnsure(context.Background(), edgeArgs); err != nil { // the edge exists (signed hash: no upgrade yet)
		t.Fatal(err)
	}
	debian = true
	n := len(m.execs)
	if err := b.ReconcileEdge(context.Background()); err != nil {
		t.Fatal(err)
	}
	all := joinExecs(m.execs[n:])
	if !strings.Contains(all, "/usr/bin/mv -f -- "+edgeCaddyBin+".new "+edgeCaddyBin) || !strings.Contains(all, "/usr/bin/systemctl restart caddy") {
		t.Errorf("the start reconcile must upgrade the edge Caddy:\n%s", all)
	}
}

// The module check of edge.acme.dns01.set must come after the upgrade (else it refuses what the upgrade provides).
func TestDNS01SetUpgradesBeforeTheModuleCheck(t *testing.T) {
	var b0 *Backend
	debian := false
	m, b := upgradeFixture(t, func() string {
		if debian {
			return ""
		}
		return b0.CaddyEntry.SHA256
	})
	b0 = b
	if _, err := b.PlatformCellEnsure(context.Background(), edgeArgs); err != nil { // the edge exists (signed hash: no upgrade yet)
		t.Fatal(err)
	}
	debian = true
	if _, err := b.EdgeAcmeSet(context.Background(), ops.EdgeAcmeSetArgs{Email: "ops@example.com", RenewBeforeDays: 30}); err != nil {
		t.Fatal(err)
	}
	n := len(m.execs) // the mock still reports Debian's Caddy: dns01.set itself must upgrade
	cf := "cloudflare"
	_, _ = b.EdgeAcmeDNS01Set(context.Background(), ops.EdgeAcmeDNS01SetArgs{Provider: &cf, APIToken: "abcdefghijklmnopqrstuvwxyz0123456789ABCD"})
	all := joinExecs(m.execs[n:])
	if !strings.Contains(all, "/usr/bin/mv -f -- "+edgeCaddyBin+".new "+edgeCaddyBin) {
		t.Errorf("the upgrade must run before the module check:\n%s", all)
	}
	if strings.Contains(all, "abcdefghijklmnopqrstuvwxyz0123456789ABCD") {
		t.Error("no token in argv")
	}
}

func joinExecs(x [][]string) string {
	lines := make([]string, 0, len(x))
	for _, a := range x {
		lines = append(lines, strings.Join(a, " "))
	}
	return strings.Join(lines, "\n")
}
