package incus

import (
	"context"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/hostexec"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

func code(err error) string {
	if oe, ok := err.(*ops.Error); ok {
		return oe.Code
	}
	if err != nil {
		return err.Error()
	}
	return ""
}

// T-20 (B-22): quarantine cuts the network, freezes, snapshots with evidence,
// blocks start/stop/delete/workload access and is idempotent; release restores.
func TestQuarantineAndRelease(t *testing.T) {
	m, b := newMock(t)
	ctx := context.Background()
	createCell(t, b, cellA)
	createCell(t, b, cellB)
	f := b.Exec.(*hostexec.Fake)
	f.Calls, f.Stdin = nil, nil

	q, err := b.CellQuarantine(ctx, ops.CellQuarantineArgs{Name: cellA})
	if err != nil || q.SnapshotID == "" || q.QuarantinedAt == "" || q.MemoryDumpRef != nil {
		t.Fatalf("%+v %v", q, err)
	}
	if st := m.instances[cellA]["status"]; st != "Frozen" {
		t.Errorf("cell must be frozen, is %v", st)
	}
	cfg := m.instances[cellA]["config"].(map[string]string)
	if cfg["boot.autostart"] != "false" || cfg[keyProtPre+q.SnapshotID] != evidenceNeverExpires {
		t.Errorf("autostart/evidence: %v", cfg)
	}
	// the cut: the table dropped cell A in both directions, cell B is untouched
	rules := string(f.Stdin[len(f.Stdin)-1])
	if !strings.Contains(rules, `iifname "nexusbr0" ip saddr 10.77.0.10 drop`) || !strings.Contains(rules, `oifname "nexusbr0" ip daddr 10.77.0.10 drop`) {
		t.Errorf("no cut in the ruleset:\n%s", rules)
	}
	if strings.Contains(rules, "daddr 10.77.0.11 drop") {
		t.Error("the other cell must not be cut")
	}
	if i, j := strings.Index(rules, "ip daddr 10.77.0.10 drop"), strings.Index(rules, "ct state established"); i < 0 || j < 0 || i > j {
		t.Error("the cut must come before the established accept")
	}
	// state and blocked operations
	l, _ := b.CellList(ctx, ops.NoArgs{})
	for _, c := range l.Cells {
		if c.Name == cellA && c.State != "quarantined" {
			t.Errorf("state %s", c.State)
		}
	}
	for name, err := range map[string]error{
		"start":  func() error { _, e := b.CellStart(ctx, ops.CellRef{Name: cellA}); return e }(),
		"stop":   func() error { _, e := b.CellStop(ctx, ops.CellRef{Name: cellA}); return e }(),
		"delete": func() error { _, e := b.CellDelete(ctx, ops.CellRef{Name: cellA}); return e }(),
		"files": func() error {
			_, e := b.FilesList(ctx, ops.FilesListArgs{FilesBase: ops.FilesBase{Cell: cellA}, Path: "/", Limit: 1})
			return e
		}(),
	} {
		if code(err) != ops.CodeCellQuarantined {
			t.Errorf("%s: %v", name, err)
		}
	}
	// idempotent: same snapshot, no second one
	snaps := len(m.snaps[cellA])
	again, err := b.CellQuarantine(ctx, ops.CellQuarantineArgs{Name: cellA})
	if err != nil || again.SnapshotID != q.SnapshotID || len(m.snaps[cellA]) != snaps {
		t.Errorf("not idempotent: %+v %v (%d -> %d snapshots)", again, err, snaps, len(m.snaps[cellA]))
	}
	// memory evidence is refused before anything changes
	if _, err := b.CellQuarantine(ctx, ops.CellQuarantineArgs{Name: cellB, Evidence: ops.Evidence{Memory: true}}); err == nil {
		t.Error("memory evidence is not supported and must be refused")
	}
	if m.instances[cellB]["status"] != "Running" {
		t.Error("a refused quarantine must not freeze the cell")
	}
	// release with a replacement is not done; without it the cell is back
	if _, err := b.CellRelease(ctx, ops.CellReleaseArgs{Name: cellA, Replacement: cellB}); err == nil {
		t.Error("replacement is not implemented")
	}
	if _, err := b.CellRelease(ctx, ops.CellReleaseArgs{Name: cellB}); code(err) != ops.CodeCellNotQuarantined {
		t.Errorf("release of a free cell: %v", err)
	}
	r, err := b.CellRelease(ctx, ops.CellReleaseArgs{Name: cellA})
	if err != nil || r.Cell.State != "running" {
		t.Fatalf("%+v %v", r, err)
	}
	rules = string(f.Stdin[len(f.Stdin)-1])
	if strings.Contains(rules, `oifname "nexusbr0" ip daddr 10.77.0.10 drop`) {
		t.Errorf("the cut must be lifted:\n%s", rules)
	}
	if cfg[keyProtPre+q.SnapshotID] != evidenceNeverExpires {
		t.Error("the evidence snapshot stays")
	}
}

// A cell quarantined while stopped stays stopped after release.
func TestQuarantineOfStoppedCell(t *testing.T) {
	m, b := newMock(t)
	ctx := context.Background()
	createCell(t, b, cellA)
	b.CellStop(ctx, ops.CellRef{Name: cellA})
	if _, err := b.CellQuarantine(ctx, ops.CellQuarantineArgs{Name: cellA}); err != nil {
		t.Fatal(err)
	}
	if m.instances[cellA]["status"] != "Stopped" {
		t.Errorf("a stopped cell is not frozen: %v", m.instances[cellA]["status"])
	}
	if r, err := b.CellRelease(ctx, ops.CellReleaseArgs{Name: cellA}); err != nil || r.Cell.State != "stopped" {
		t.Errorf("%+v %v", r, err)
	}
}

const goodTable = `table inet opennexus {
	chain forward {
		iifname "nexusbr0" ip saddr 10.77.0.10 drop
		iifname "nexusbr0" drop
	}
}`

const goodHost = `table inet opennexus_host {
	chain input {
		type filter hook input priority filter - 10; policy drop;
	}
}`

func baselineBackend(t *testing.T) (*mockIncus, *Backend, *hostexec.Fake) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	f := b.Exec.(*hostexec.Fake)
	f.Out = map[string]string{
		"/usr/sbin/nft list table inet opennexus": goodTable,
		"/usr/sbin/nft list ruleset":              goodHost,
	}
	dir := t.TempDir()
	b.ProcNetDir = dir
	os.WriteFile(filepath.Join(dir, "tcp"), []byte("  sl  local_address rem_address   st\n   0: 00000000:0016 00000000:0000 0A\n   1: 0100007F:1E0E 00000000:0000 0A\n"), 0o600)
	b.DevSudoersPath = filepath.Join(dir, "absent")
	var conf strings.Builder
	for _, m := range blockedModulesAlways {
		conf.WriteString("install " + m + " /bin/false\n")
	}
	b.ModprobeBlockPath = filepath.Join(dir, "blocklist.conf")
	os.WriteFile(b.ModprobeBlockPath, []byte(conf.String()), 0o600)
	b.ImageFingerprint = "fp-debian13-0123456789abcdef"
	b.Listen = []string{"unix:/run/nexusd/nexusd.sock", "127.0.0.1:7710"}
	return m, b, f
}

func checks(t *testing.T, b *Backend) map[string]ops.BaselineCheck {
	r, err := b.NodeBaseline(context.Background(), ops.NoArgs{})
	if err != nil {
		t.Fatal(err)
	}
	out := map[string]ops.BaselineCheck{}
	for _, c := range r.Checks {
		out[c.ID] = c
	}
	return out
}

// T-20 (B-22), T-25 (B-25), T-12 (B-12): the baseline passes on a sound host and names each deviation.
func TestNodeBaseline(t *testing.T) {
	_, b, f := baselineBackend(t)
	for id, c := range checks(t, b) {
		if !c.OK {
			t.Errorf("%s should pass: %s", id, c.Detail)
		}
	}
	if len(checks(t, b)) != 6 {
		t.Errorf("expected six checks, got %v", checks(t, b))
	}

	// a cell without a default drop
	f.Out["/usr/sbin/nft list table inet opennexus"] = strings.Replace(goodTable, "ip saddr 10.77.0.10 drop", "ip saddr 10.77.0.99 drop", 1)
	if c := checks(t, b)[checkEgress]; c.OK || !strings.Contains(c.Detail, cellA) {
		t.Errorf("egress: %+v", c)
	}
	f.Out["/usr/sbin/nft list table inet opennexus"] = strings.Replace(goodTable, `iifname "nexusbr0" drop`, "", 1)
	if c := checks(t, b)[checkEgress]; c.OK {
		t.Errorf("a missing final drop must fail: %+v", c)
	}
	f.Out["/usr/sbin/nft list table inet opennexus"] = goodTable

	// host firewall not loaded; public TCP listener
	f.Out["/usr/sbin/nft list ruleset"] = ""
	if c := checks(t, b)[checkManagement]; c.OK {
		t.Errorf("no host table: %+v", c)
	}
	f.Out["/usr/sbin/nft list ruleset"] = goodHost
	b.Listen = append(b.Listen, "0.0.0.0:7710")
	if c := checks(t, b)[checkManagement]; c.OK {
		t.Errorf("a public listener must fail: %+v", c)
	}
	b.Listen = b.Listen[:2]

	// an unexpected port on 0.0.0.0; a declared one passes
	os.WriteFile(filepath.Join(b.ProcNetDir, "tcp"), []byte("hdr\n 0: 00000000:1538 00000000:0000 0A\n"), 0o600) // 5432
	if c := checks(t, b)[checkPorts]; c.OK || !strings.Contains(c.Detail, "5432") {
		t.Errorf("ports: %+v", c)
	}
	b.ExpectedPorts = []int{5432}
	if c := checks(t, b)[checkPorts]; !c.OK {
		t.Errorf("a declared port passes: %+v", c)
	}

	// image without an expected fingerprint; dev redeploy active
	b.ImageFingerprint = ""
	if c := checks(t, b)[checkImage]; c.OK {
		t.Errorf("TOFU is not verified: %+v", c)
	}
	os.WriteFile(b.DevSudoersPath, []byte("x"), 0o600)
	if c := checks(t, b)[checkDev]; c.OK {
		t.Errorf("dev redeploy must fail: %+v", c)
	}

	// BC-30: the module block must be in place; a missing file or a missing line fails and names the module
	data, _ := os.ReadFile(b.ModprobeBlockPath)
	os.WriteFile(b.ModprobeBlockPath, []byte(strings.Replace(string(data), "install af_alg /bin/false", "# install af_alg /bin/false", 1)), 0o600)
	if c := checks(t, b)[checkModules]; c.OK || !strings.Contains(c.Detail, "af_alg") {
		t.Errorf("a missing line must fail: %+v", c)
	}
	os.WriteFile(b.ModprobeBlockPath, []byte(strings.Replace(string(data), "install sctp /bin/false", "blacklist sctp", 1)), 0o600) // blacklist alone does not count
	if c := checks(t, b)[checkModules]; c.OK || !strings.Contains(c.Detail, "sctp") {
		t.Errorf("blacklist alone must fail: %+v", c)
	}
	os.Remove(b.ModprobeBlockPath)
	if c := checks(t, b)[checkModules]; c.OK {
		t.Errorf("no file must fail: %+v", c)
	}
}
