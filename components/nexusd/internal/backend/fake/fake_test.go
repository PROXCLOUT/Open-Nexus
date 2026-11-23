package fake

import (
	"context"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

func code(err error) string {
	if e, ok := err.(*ops.Error); ok {
		return e.Code
	}
	return ""
}

func TestLifecycle(t *testing.T) {
	ctx := context.Background()
	dir := t.TempDir()
	b, err := New(dir)
	if err != nil {
		t.Fatal(err)
	}
	if _, err := b.CellCreate(ctx, ops.CellCreateArgs{Name: "p-shop", Isolation: "standard", Limits: ops.Limits{CPU: 1, MemoryMB: 512, DiskGB: 5}}); err != nil {
		t.Fatal(err)
	}
	if _, err := b.CellCreate(ctx, ops.CellCreateArgs{Name: "p-shop"}); code(err) != ops.CodeCellExists {
		t.Fatalf("want cell.exists, got %v", err)
	}
	if _, err := b.RouteSet(ctx, ops.RouteSetArgs{Host: "a.example.com", Cell: "nope", Service: "web", Port: 80}); code(err) != ops.CodeCellNotFound {
		t.Fatalf("want cell.not_found, got %v", err)
	}
	if _, err := b.RouteSet(ctx, ops.RouteSetArgs{Host: "a.example.com", Cell: "p-shop", Service: "web", Port: 80}); code(err) != ops.CodeServiceNotFound {
		t.Fatalf("want service.not_found, got %v", err)
	}
	if _, err := b.WorkloadDeploy(ctx, ops.DeployArgs{Cell: "p-shop", Service: "web", Kind: "website", Runtime: "static"}); err != nil {
		t.Fatal(err)
	}
	r, err := b.RouteSet(ctx, ops.RouteSetArgs{Host: "a.example.com", Cell: "p-shop", Service: "web", Port: 80})
	if err != nil || r.TLS != "active" {
		t.Fatalf("%+v %v", r, err)
	}
	s, err := b.SnapshotCreate(ctx, ops.SnapshotCreateArgs{Cell: "p-shop", Label: "v1"})
	if err != nil || s.ID == "" || s.SizeBytes <= 0 {
		t.Fatalf("%+v %v", s, err)
	}
	if _, err := b.SnapshotRestore(ctx, ops.SnapshotRef{Cell: "p-shop", ID: s.ID}); err != nil {
		t.Fatal(err)
	}
	if _, err := b.SnapshotRestore(ctx, ops.SnapshotRef{Cell: "p-shop", ID: "snap-none"}); code(err) != ops.CodeSnapshotNotFound {
		t.Fatalf("want snapshot.not_found, got %v", err)
	}

	// state survives a restart
	b, err = New(dir)
	if err != nil {
		t.Fatal(err)
	}
	if l, _ := b.SnapshotList(ctx, ops.SnapshotListArgs{Cell: "p-shop"}); len(l.Snapshots) != 1 {
		t.Fatalf("snapshots lost: %+v", l)
	}
	if _, err := b.CellDelete(ctx, ops.CellRef{Name: "p-shop"}); err != nil {
		t.Fatal(err)
	}
	if l, _ := b.RouteList(ctx, ops.NoArgs{}); len(l.Routes) != 0 {
		t.Fatalf("routes of deleted cell remain: %+v", l)
	}
}

func TestUpdateApplyChangesVersion(t *testing.T) {
	ctx := context.Background()
	b, _ := New(t.TempDir())
	res, err := b.SystemUpdateApply(ctx, ops.UpdateArgs{Version: "0.2.0"})
	if err != nil || res.Previous != "0.1.0" || res.Staged != "0.2.0" || !res.RebootRequired {
		t.Fatalf("%+v %v", res, err)
	}
	info, _ := b.HostInfo(ctx, ops.NoArgs{})
	if info.Version != "0.2.0" {
		t.Fatalf("version %s", info.Version)
	}
}
