package fake

import (
	"context"
	"net/http/httptest"
	"strings"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

var ctx = context.Background()

func newBackend(t *testing.T) *Backend {
	t.Helper()
	b, err := New(t.TempDir())
	if err != nil {
		t.Fatal(err)
	}
	if _, err := b.CellCreate(ctx, ops.CellCreateArgs{Name: cellA, Isolation: "standard", Limits: ops.Limits{CPU: 1, MemoryMB: 512, DiskGB: 5}}); err != nil {
		t.Fatal(err)
	}
	return b
}

func site(service string) ops.DeployArgs {
	return ops.DeployArgs{Cell: cellA, Service: service, Kind: "website", Runtime: "static"}
}

func ref(service string) ops.ServiceRef { return ops.ServiceRef{Cell: cellA, Service: service} }

func restart(service string) ops.RestartArgs { return ops.RestartArgs{Cell: cellA, Service: service} }

func TestServicesAreIndependent(t *testing.T) {
	b := newBackend(t)
	for _, s := range []string{svcWeb, svcAPI} {
		if _, err := b.WorkloadDeploy(ctx, site(s)); err != nil {
			t.Fatal(err)
		}
	}
	if _, err := b.WorkloadStop(ctx, ref(svcWeb)); err != nil {
		t.Fatal(err)
	}
	web, _ := b.WorkloadStatus(ctx, ref(svcWeb))
	api, _ := b.WorkloadStatus(ctx, ref(svcAPI))
	if web.State != "stopped" || api.State == "stopped" {
		t.Fatalf("web=%+v api=%+v", web, api)
	}
	wl, _ := b.WorkloadLogs(ctx, ops.LogsArgs{Cell: cellA, Service: svcWeb, Lines: 100})
	al, _ := b.WorkloadLogs(ctx, ops.LogsArgs{Cell: cellA, Service: svcAPI, Lines: 100})
	if len(wl.Lines) != len(al.Lines)+1 { // only web saw the stop event
		t.Fatalf("web %d lines, api %d lines", len(wl.Lines), len(al.Lines))
	}
	if _, err := b.WorkloadStatus(ctx, ref(svcNope)); code(err) != ops.CodeServiceNotFound {
		t.Fatalf("want service.not_found, got %v", err)
	}
}

func TestLogsStableAndAppendOnly(t *testing.T) {
	b := newBackend(t)
	b.WorkloadDeploy(ctx, site(svcWeb))
	q := ops.LogsArgs{Cell: cellA, Service: svcWeb, Lines: 50}
	a, _ := b.WorkloadLogs(ctx, q)
	time.Sleep(10 * time.Millisecond)
	c, _ := b.WorkloadLogs(ctx, q)
	if len(a.Lines) == 0 || len(a.Lines) != len(c.Lines) {
		t.Fatalf("%d vs %d lines", len(a.Lines), len(c.Lines))
	}
	for i := range a.Lines {
		if a.Lines[i] != c.Lines[i] {
			t.Fatalf("line %d changed: %+v vs %+v", i, a.Lines[i], c.Lines[i])
		}
		if _, err := time.Parse(time.RFC3339Nano, a.Lines[i].Time); err != nil {
			t.Fatal(err)
		}
	}
	b.WorkloadRestart(ctx, restart(svcWeb))
	d, _ := b.WorkloadLogs(ctx, q)
	if len(d.Lines) != len(a.Lines)+1 || d.Lines[0] != a.Lines[0] {
		t.Fatalf("restart must append exactly one line: %+v", d.Lines)
	}
	// ring buffer is bounded
	for i := 0; i < maxLogLines+10; i++ {
		b.WorkloadRestart(ctx, restart(svcWeb))
	}
	big, _ := b.WorkloadLogs(ctx, ops.LogsArgs{Cell: cellA, Service: svcWeb, Lines: 1000})
	if len(big.Lines) != maxLogLines {
		t.Fatalf("%d lines", len(big.Lines))
	}
}

func TestStatusHealthAndFailSwitch(t *testing.T) {
	b := newBackend(t)
	clock := time.Now()
	b.now = func() time.Time { return clock }
	b.failSvc = cellA + "/" + svcBad
	b.WorkloadDeploy(ctx, site(svcGood))
	b.WorkloadDeploy(ctx, site(svcBad))
	if s, _ := b.WorkloadStatus(ctx, ref(svcGood)); s.State != "starting" || s.Health != "unknown" {
		t.Fatalf("%+v", s)
	}
	clock = clock.Add(startupDelay + time.Second)
	good, _ := b.WorkloadStatus(ctx, ref(svcGood))
	bad, _ := b.WorkloadStatus(ctx, ref(svcBad))
	if good.State != "running" || good.Health != "healthy" || bad.State != "failed" || bad.Health != "unhealthy" {
		t.Fatalf("good=%+v bad=%+v", good, bad)
	}
}

func TestDeployBusyAndKindConflicts(t *testing.T) {
	b := newBackend(t)
	b.WorkloadDeploy(ctx, site(svcWeb))
	b.st.Services[cellA][svcWeb].Deploying = true
	if _, err := b.WorkloadDeploy(ctx, site(svcWeb)); code(err) != ops.CodeWorkloadBusy {
		t.Fatalf("want workload.busy, got %v", err)
	}
	if _, err := b.WorkloadRestart(ctx, restart(svcWeb)); code(err) != ops.CodeWorkloadBusy {
		t.Fatalf("want workload.busy, got %v", err)
	}
	b.st.Services[cellA][svcWeb].Deploying = false
	b.DatabaseCreate(ctx, ops.DatabaseCreateArgs{Cell: cellA, Service: svcDB, Engine: "mariadb", Version: "11", Database: "shop"})
	if _, err := b.WorkloadDeploy(ctx, site(svcDB)); code(err) != ops.CodeArgsInvalid {
		t.Fatalf("deploy over database: %v", err)
	}
	if _, err := b.WorkloadDelete(ctx, ops.WorkloadDeleteArgs{Cell: cellA, Service: svcDB}); code(err) != ops.CodeArgsInvalid {
		t.Fatalf("workload.delete of database: %v", err)
	}
}

func TestRoutePerServiceAndDelete(t *testing.T) {
	b := newBackend(t)
	b.WorkloadDeploy(ctx, site(svcWeb))
	b.WorkloadDeploy(ctx, site(svcAPI))
	b.RouteSet(ctx, ops.RouteSetArgs{Host: "a.example.com", Cell: cellA, Service: svcWeb, Port: 80})
	r, err := b.RouteSet(ctx, ops.RouteSetArgs{Host: "b.example.com", Cell: cellA, Service: svcAPI, Port: 8080})
	if err != nil || r.Service != svcAPI {
		t.Fatalf("%+v %v", r, err)
	}
	if _, err := b.WorkloadDelete(ctx, ops.WorkloadDeleteArgs{Cell: cellA, Service: svcWeb}); err != nil {
		t.Fatal(err)
	}
	l, _ := b.RouteList(ctx, ops.NoArgs{})
	if len(l.Routes) != 1 || l.Routes[0].Host != "b.example.com" || l.Routes[0].Service != svcAPI {
		t.Fatalf("%+v", l.Routes)
	}
}

func TestDatabaseOps(t *testing.T) {
	b := newBackend(t)
	a := ops.DatabaseCreateArgs{Cell: cellA, Service: svcDB, Engine: "postgres", Version: "16", Database: "shop"}
	res, err := b.DatabaseCreate(ctx, a)
	if err != nil || res.Host != svcDB || res.Port != 5432 || res.Password == "" || res.Username == "" {
		t.Fatalf("%+v %v", res, err)
	}
	if _, err := b.DatabaseCreate(ctx, a); code(err) != ops.CodeDatabaseExists {
		t.Fatalf("want database.exists, got %v", err)
	}
	rot, err := b.DatabaseRotatePassword(ctx, ref(svcDB))
	if err != nil || rot.Password == "" || rot.Password == res.Password || rot.RotatedAt == "" {
		t.Fatalf("%+v %v", rot, err)
	}
	// passwords are neither in the state file, nor in logs
	logs, _ := b.WorkloadLogs(ctx, ops.LogsArgs{Cell: cellA, Service: svcDB, Lines: 100})
	for _, l := range logs.Lines {
		if strings.Contains(l.Text, rot.Password) || strings.Contains(l.Text, res.Password) {
			t.Fatalf("password in log: %s", l.Text)
		}
	}
	for _, pw := range []string{res.Password, rot.Password} {
		if strings.Contains(string(mustJSON(b.st)), pw) {
			t.Fatal("password stored in clear text")
		}
	}
	if st, err := b.WorkloadStatus(ctx, ref(svcDB)); err != nil || st.Kind != "database" {
		t.Fatalf("%+v %v", st, err)
	}
	if _, err := b.DatabaseDelete(ctx, ref(svcDB)); err != nil {
		t.Fatal(err)
	}
	for _, f := range []func() error{
		func() error { _, e := b.DatabaseDelete(ctx, ref(svcDB)); return e },
		func() error { _, e := b.DatabaseRotatePassword(ctx, ref(svcDB)); return e },
	} {
		if code(f()) != ops.CodeDatabaseNotFound {
			t.Fatal("want database.not_found")
		}
	}
}

// serve exposes b's export endpoint like the api package does.
func serve(b *Backend) *httptest.Server {
	return httptest.NewServer(exportHandler(b))
}

func TestExportImportRoundTrip(t *testing.T) {
	src := newBackend(t)
	dst, _ := New(t.TempDir())
	src.WorkloadDeploy(ctx, ops.DeployArgs{Cell: cellA, Service: svcWeb, Kind: "website", Runtime: "static", Env: ops.Env{Flat: map[string]string{"K": "v"}}})
	src.DatabaseCreate(ctx, ops.DatabaseCreateArgs{Cell: cellA, Service: svcDB, Engine: "mariadb", Version: "11", Database: "shop"})
	snap, err := src.SnapshotCreate(ctx, ops.SnapshotCreateArgs{Cell: cellA, Label: "move"})
	if err != nil {
		t.Fatal(err)
	}
	src.WorkloadStop(ctx, ref(svcWeb)) // after the snapshot: must not leak into the export
	if _, err := src.CellExport(ctx, ops.ExportArgs{Name: cellA, SnapshotID: "snap-none"}); code(err) != ops.CodeSnapshotNotFound {
		t.Fatalf("got %v", err)
	}
	exp, err := src.CellExport(ctx, ops.ExportArgs{Name: cellA, SnapshotID: snap.ID})
	if err != nil || exp.SizeBytes == 0 || len(exp.SHA256) != 64 || exp.TransferToken == "" {
		t.Fatalf("%+v %v", exp, err)
	}
	ts := serve(src)
	defer ts.Close()
	from := ops.ImportFrom{Address: ts.URL, ExportID: exp.ExportID, TransferToken: exp.TransferToken, SHA256: exp.SHA256}
	imp := ops.ImportArgs{Name: cellA, Isolation: "hardened", Limits: ops.Limits{CPU: 2, MemoryMB: 1024, DiskGB: 10}, From: from}

	bad := imp
	bad.From.SHA256 = strings.Repeat("0", 64)
	if _, err := dst.CellImport(ctx, bad); code(err) != ops.CodeArgsInvalid {
		t.Fatalf("sha mismatch: %v", err)
	}
	// the failed attempt above consumed the export (single-use token): fresh export
	exp, _ = src.CellExport(ctx, ops.ExportArgs{Name: cellA, SnapshotID: snap.ID})
	imp.From = ops.ImportFrom{Address: ts.URL, ExportID: exp.ExportID, TransferToken: exp.TransferToken, SHA256: exp.SHA256}
	c, err := dst.CellImport(ctx, imp)
	if err != nil || c.Name != cellA || c.Isolation != "hardened" || c.State != "running" {
		t.Fatalf("%+v %v", c, err)
	}
	web, err := dst.WorkloadStatus(ctx, ref(svcWeb))
	if err != nil || web.Kind != "website" || web.Revision == "" {
		t.Fatalf("%+v %v", web, err)
	}
	if web.State == "stopped" {
		t.Fatal("post-snapshot stop leaked into the export")
	}
	if db, err := dst.WorkloadStatus(ctx, ref(svcDB)); err != nil || db.Kind != "database" {
		t.Fatalf("%+v %v", db, err)
	}
	if _, err := dst.CellImport(ctx, imp); code(err) != ops.CodeCellExists {
		t.Fatalf("want cell.exists, got %v", err)
	}
}

func TestExportTokenRules(t *testing.T) {
	b := newBackend(t)
	clock := time.Now()
	b.now = func() time.Time { return clock }
	snap, _ := b.SnapshotCreate(ctx, ops.SnapshotCreateArgs{Cell: cellA, Label: "x"})
	exp, _ := b.CellExport(ctx, ops.ExportArgs{Name: cellA, SnapshotID: snap.ID})
	if _, err := b.OpenExport(exp.ExportID, "wrong"); code(err) != ops.CodeInvalidTransfer {
		t.Fatalf("got %v", err)
	}
	if _, err := b.OpenExport(exp.ExportID, exp.TransferToken); err != nil {
		t.Fatal(err)
	}
	if _, err := b.OpenExport(exp.ExportID, exp.TransferToken); code(err) != ops.CodeExportNotFound {
		t.Fatalf("token reuse: %v", err)
	}
	exp, _ = b.CellExport(ctx, ops.ExportArgs{Name: cellA, SnapshotID: snap.ID})
	clock = clock.Add(61 * time.Minute)
	if _, err := b.OpenExport(exp.ExportID, exp.TransferToken); code(err) != ops.CodeExportNotFound {
		t.Fatalf("expired: %v", err)
	}
}

func TestNodeInfo(t *testing.T) {
	b := newBackend(t)
	info, err := b.NodeInfo(ctx, ops.NoArgs{})
	if err != nil || !strings.Contains(info.PublicKey, "PUBLIC KEY") || info.WireguardPublicKey == "" ||
		info.Mode != "standalone" || info.Joined || info.Backend != "fake" {
		t.Fatalf("%+v %v", info, err)
	}
	again, _ := b.NodeInfo(ctx, ops.NoArgs{})
	if again.PublicKey != info.PublicKey {
		t.Fatal("identity must be stable")
	}
}
