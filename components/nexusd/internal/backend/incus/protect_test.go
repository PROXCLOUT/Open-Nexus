package incus

import (
	"context"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// B-03 on the Incus backend: the protected snapshot carries its expiry in the
// instance config, snapshot.list shows it, the sweep removes it after the
// grace period and nothing else.
func TestProtectedSnapshotsOnIncus(t *testing.T) {
	m, b := newMock(t)
	ctx := context.Background()
	createCell(t, b, cellA)
	user, err := b.SnapshotCreate(ctx, ops.SnapshotCreateArgs{Cell: cellA, Label: "mine"})
	if err != nil || user.Protected || user.ExpiresAt != nil {
		t.Fatalf("user snapshot: %+v %v", user, err)
	}
	prot, err := b.SnapshotProtect(ctx, ops.ProtectArgs{Cell: cellA, Reason: "files.delete"})
	if err != nil {
		t.Fatal(err)
	}
	if !prot.Protected || prot.ExpiresAt == nil || prot.Label != "auto:files.delete" {
		t.Fatalf("%+v", prot)
	}
	exp, err := time.Parse(time.RFC3339, *prot.ExpiresAt)
	if err != nil || time.Until(exp) < ops.ProtectedGrace-time.Minute || time.Until(exp) > ops.ProtectedGrace+time.Minute {
		t.Fatalf("expiry %v (%v)", *prot.ExpiresAt, err)
	}
	if got := m.instances[cellA]["config"].(map[string]string)[keyProtPre+prot.ID]; got != *prot.ExpiresAt {
		t.Fatalf("expiry not stored in the instance config: %q", got)
	}
	list, _ := b.SnapshotList(ctx, ops.SnapshotListArgs{Cell: cellA})
	byID := map[string]ops.Snapshot{}
	for _, s := range list.Snapshots {
		byID[s.ID] = s
	}
	if !byID[prot.ID].Protected || byID[user.ID].Protected {
		t.Fatalf("list: %+v", list)
	}

	// before the expiry nothing happens, an unreadable expiry never deletes
	if gone, err := b.SnapshotExpire(ctx, time.Now()); err != nil || len(gone) != 0 {
		t.Fatalf("%v %v", gone, err)
	}
	bad, _ := b.SnapshotProtect(ctx, ops.ProtectArgs{Cell: cellA, Reason: "files.write"})
	m.instances[cellA]["config"].(map[string]string)[keyProtPre+bad.ID] = "garbage"
	if gone, _ := b.SnapshotExpire(ctx, time.Now().Add(365*24*time.Hour)); len(gone) != 1 || gone[0].ID != prot.ID {
		t.Fatalf("only the readable, expired one goes: %+v", gone)
	}
	list, _ = b.SnapshotList(ctx, ops.SnapshotListArgs{Cell: cellA})
	ids := map[string]bool{}
	for _, s := range list.Snapshots {
		ids[s.ID] = true
	}
	if ids[prot.ID] || !ids[user.ID] || !ids[bad.ID] {
		t.Fatalf("after the sweep: %v", ids)
	}
	// snapshot.restore leaves a protected pre-restore snapshot
	res, err := b.SnapshotRestore(ctx, ops.SnapshotRef{Cell: cellA, ID: user.ID})
	if err != nil {
		t.Fatal(err)
	}
	if got := m.instances[cellA]["config"].(map[string]string)[keyProtPre+res.PreRestoreSnapshotID]; got == "" {
		t.Fatalf("pre-restore snapshot is not protected")
	}
}

// snapshot.diff on Incus: real host answered 500 "not implemented", which broke every restore plan (Host-E2E 2026-11-25).
func TestSnapshotDiffOnIncus(t *testing.T) {
	m, b := newMock(t)
	ctx := context.Background()
	createCell(t, b, cellA)
	snap, err := b.SnapshotCreate(ctx, ops.SnapshotCreateArgs{Cell: cellA, Label: "x"})
	if err != nil {
		t.Fatal(err)
	}
	m.exec = func(argv []string) (int, string) {
		if argv[0] == "/usr/bin/find" {
			return 0, ".\n.\n.\n"
		}
		return 0, ""
	}
	d, err := b.SnapshotDiff(ctx, ops.SnapshotRef{Cell: cellA, ID: snap.ID})
	if err != nil || d.ChangedFiles != 3 || d.Since != snap.CreatedAt || d.Databases == nil {
		t.Fatalf("%+v %v", d, err)
	}
	if _, err := b.SnapshotDiff(ctx, ops.SnapshotRef{Cell: cellA, ID: "snap-nope"}); err == nil {
		t.Fatal("unknown snapshot must fail")
	}
}
