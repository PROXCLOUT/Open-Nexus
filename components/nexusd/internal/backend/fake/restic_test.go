package fake

import (
	"strings"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

var rPass = strings.Repeat("k", 40)

func sp(s string) *string { return &s }
func bp(v bool) *bool     { return &v }

func ftpTarget() ops.BackupTarget {
	return ops.BackupTarget{Type: "ftp", Config: ops.BackupTargetConfig{Host: sp("ftp.example.com"), Username: sp("u"), Path: sp("/n")}}
}

func rbackup(t *testing.T, b *Backend, tg ops.BackupTarget, cell string) ops.ResticBackupResult {
	t.Helper()
	snap, err := b.SnapshotCreate(ctx, ops.SnapshotCreateArgs{Cell: cell, Label: "x"})
	if err != nil {
		t.Fatal(err)
	}
	r, err := b.ResticBackup(ctx, ops.ResticBackupArgs{Target: tg, Passphrase: rPass, Cell: cell, SnapshotID: &snap.ID, Databases: bp(true)})
	if err != nil {
		t.Fatal(err)
	}
	return r
}

func TestResticInitBackupSnapshotsStatus(t *testing.T) {
	b := newBackend(t)
	tg := ftpTarget()
	if _, err := b.ResticBackup(ctx, ops.ResticBackupArgs{Target: tg, Passphrase: rPass, Cell: "platform"}); code(err) != ops.CodeBackupRepoNotFound {
		t.Fatalf("no repo yet: %v", err)
	}
	if r, err := b.ResticInit(ctx, ops.ResticInitArgs{Target: tg, Passphrase: rPass}); err != nil || !r.Created || r.RepositoryID == "" {
		t.Fatalf("%+v %v", r, err)
	}
	if _, err := b.ResticInit(ctx, ops.ResticInitArgs{Target: tg, Passphrase: rPass}); code(err) != ops.CodeBackupRepoExists {
		t.Fatal(err)
	}
	if _, err := b.ResticStatus(ctx, ops.ResticStatusArgs{Target: tg, Passphrase: strings.Repeat("x", 40)}); code(err) != ops.CodeBackupWrongPassphrase {
		t.Fatalf("wrong passphrase: %v", err)
	}
	first := rbackup(t, b, tg, cellA)
	second := rbackup(t, b, tg, cellA)
	if first.FilesNew == 0 || second.BytesAdded >= first.BytesAdded || second.FilesChanged == 0 {
		t.Fatalf("incremental run must add less: %+v %+v", first, second)
	}
	st, _ := b.ResticStatus(ctx, ops.ResticStatusArgs{Target: tg, Passphrase: rPass})
	if st.SnapshotCount != 2 || st.StoredBytes != first.BytesAdded+second.BytesAdded || st.LastBackupAt == nil {
		t.Fatalf("%+v", st)
	}
	l, _ := b.ResticSnapshots(ctx, ops.ResticSnapshotsArgs{Target: tg, Passphrase: rPass, Cell: cellA})
	if len(l.Snapshots) != 2 || l.Snapshots[0].ResticSnapshotID != first.ResticSnapshotID {
		t.Fatalf("%+v", l)
	}
	if _, err := b.ResticBackup(ctx, ops.ResticBackupArgs{Target: tg, Passphrase: rPass, Cell: "platform"}); err != nil {
		t.Fatalf("platform scope: %v", err)
	}
	if r, err := b.ResticCheck(ctx, ops.ResticCheckArgs{Target: tg, Passphrase: rPass, ReadData: "none"}); err != nil || !r.OK {
		t.Fatalf("%+v %v", r, err)
	}
	b.Corrupt[tg.Identity()] = true
	if r, _ := b.ResticCheck(ctx, ops.ResticCheckArgs{Target: tg, Passphrase: rPass, ReadData: "all"}); r.OK || r.Errors == 0 {
		t.Fatal("corrupt repository must fail the check")
	}
}

func TestResticLsAndRestore(t *testing.T) {
	b := newBackend(t)
	tg := ftpTarget()
	b.ResticInit(ctx, ops.ResticInitArgs{Target: tg, Passphrase: rPass})
	id := rbackup(t, b, tg, cellA).ResticSnapshotID
	root, err := b.ResticLs(ctx, ops.ResticLsArgs{Target: tg, Passphrase: rPass, ResticSnapshotID: id, Path: "/", Limit: 100})
	if err != nil || len(root.Entries) != 4 { // app, config, data, db
		t.Fatalf("%+v %v", root, err)
	}
	sub, err := b.ResticLs(ctx, ops.ResticLsArgs{Target: tg, Passphrase: rPass, ResticSnapshotID: id, Path: "/app/sub-a", Limit: 3})
	if err != nil || len(sub.Entries) != 3 || !sub.Truncated {
		t.Fatalf("%+v %v", sub, err)
	}
	for _, p := range []string{"/nope", "/app/other", "/app/file-1.dat"} {
		if _, err := b.ResticLs(ctx, ops.ResticLsArgs{Target: tg, Passphrase: rPass, ResticSnapshotID: id, Path: p, Limit: 10}); code(err) != ops.CodeBackupPathNotFound {
			t.Errorf("%s: %v", p, err)
		}
	}
	to := ops.ResticRestoreTo{Cell: cellA, Mode: "files", Paths: []string{"/app/file-1.dat"}}
	r, err := b.ResticRestore(ctx, ops.ResticRestoreArgs{Target: tg, Passphrase: rPass, ResticSnapshotID: id, To: to})
	if err != nil || r.FilesRestored == 0 || r.PreRestoreSnapshotID == nil {
		t.Fatalf("%+v %v", r, err)
	}
	to.Paths = []string{"/missing/file-1.dat"}
	if _, err := b.ResticRestore(ctx, ops.ResticRestoreArgs{Target: tg, Passphrase: rPass, ResticSnapshotID: id, To: to}); code(err) != ops.CodeBackupPathNotFound {
		t.Fatal(err)
	}
	if r, err := b.ResticRestore(ctx, ops.ResticRestoreArgs{Target: tg, Passphrase: rPass, ResticSnapshotID: id, To: ops.ResticRestoreTo{Cell: cellA, Mode: "databases"}}); err != nil || r.FilesRestored != 1 {
		t.Fatalf("%+v %v", r, err)
	}
	newCell := "c-01h00000000000000000000009"
	if _, err := b.ResticRestore(ctx, ops.ResticRestoreArgs{Target: tg, Passphrase: rPass, ResticSnapshotID: id, To: ops.ResticRestoreTo{Cell: newCell, Mode: "new_cell"}}); err != nil {
		t.Fatal(err)
	}
	if _, ok := b.st.Cells[newCell]; !ok {
		t.Fatal("new_cell must create the cell")
	}
}

func TestResticVerify(t *testing.T) {
	b := newBackend(t)
	tg := ftpTarget()
	b.ResticInit(ctx, ops.ResticInitArgs{Target: tg, Passphrase: rPass})
	id := rbackup(t, b, tg, cellA).ResticSnapshotID
	v, err := b.ResticVerify(ctx, ops.ResticVerifyArgs{Target: tg, Passphrase: rPass, ResticSnapshotID: id, Cell: cellA})
	if err != nil || !v.OK || len(v.Checks) != 4 {
		t.Fatalf("%+v %v", v, err)
	}
	b.FailVerify[id] = true
	if v, _ := b.ResticVerify(ctx, ops.ResticVerifyArgs{Target: tg, Passphrase: rPass, ResticSnapshotID: id, Cell: cellA}); v.OK {
		t.Fatal("database.answers must fail")
	}
}

func TestResticForgetRetention(t *testing.T) {
	b := newBackend(t)
	tg := ftpTarget()
	b.ResticInit(ctx, ops.ResticInitArgs{Target: tg, Passphrase: rPass})
	start := time.Date(2026, 1, 1, 12, 0, 0, 0, time.UTC)
	for i := 0; i < 10; i++ { // one snapshot per day
		now := start.AddDate(0, 0, i)
		b.SetNow(func() time.Time { return now })
		rbackup(t, b, tg, cellA)
	}
	pol := ops.ResticPolicy{Daily: 3}
	dry, err := b.ResticForget(ctx, ops.ResticForgetArgs{Target: tg, Passphrase: rPass, Policy: pol, DryRun: true})
	if err != nil || dry.KeptSnapshots != 3 || dry.RemovedSnapshots != 7 {
		t.Fatalf("%+v %v", dry, err)
	}
	if st, _ := b.ResticStatus(ctx, ops.ResticStatusArgs{Target: tg, Passphrase: rPass}); st.SnapshotCount != 10 {
		t.Fatal("a dry run must not change anything")
	}
	if _, err := b.ResticForget(ctx, ops.ResticForgetArgs{Target: tg, Passphrase: rPass, Policy: pol, Prune: true}); err != nil {
		t.Fatal(err)
	}
	if st, _ := b.ResticStatus(ctx, ops.ResticStatusArgs{Target: tg, Passphrase: rPass}); st.SnapshotCount != 3 {
		t.Fatalf("%+v", st)
	}
	w, _ := b.ResticForget(ctx, ops.ResticForgetArgs{Target: tg, Passphrase: rPass, Policy: ops.ResticPolicy{Monthly: 1}, DryRun: true})
	if w.KeptSnapshots != 1 {
		t.Fatalf("%+v", w)
	}
}

func TestBackupTargetTest(t *testing.T) {
	b := newBackend(t)
	test := func(tg ops.BackupTarget) ops.BackupTargetTestResult {
		r, err := b.BackupTargetTest(ctx, ops.BackupTargetTestArgs{Target: tg, Probe: true})
		if err != nil {
			t.Fatal(err)
		}
		return r
	}
	f := test(ftpTarget())
	if f.DeleteDenied == nil || *f.DeleteDenied || f.AppendOnlyEnforceable || !f.Write || !f.Read || f.LatencyMs == 0 {
		t.Fatalf("ftp cannot enforce append-only: %+v", f)
	}
	rest := func(appendOnly bool) ops.BackupTarget {
		return ops.BackupTarget{Type: "rest", Config: ops.BackupTargetConfig{Endpoint: sp("https://r.example.com"), AppendOnly: bp(appendOnly)}}
	}
	if r := test(rest(true)); !*r.DeleteDenied || !r.AppendOnlyEnforceable {
		t.Fatalf("%+v", r)
	}
	if r := test(rest(false)); *r.DeleteDenied {
		t.Fatalf("%+v", r)
	}
	s3 := ops.BackupTarget{Type: "s3", Config: ops.BackupTargetConfig{Provider: sp("wasabi"), Bucket: sp("bk-1")}}
	if r := test(s3); !*r.DeleteDenied || r.ObjectLock != "governance" {
		t.Fatalf("%+v", r)
	}
	b.FailTargets[ftpTarget().Identity()] = ops.CodeBackupTargetDown
	if _, err := b.BackupTargetTest(ctx, ops.BackupTargetTestArgs{Target: ftpTarget(), Probe: true}); code(err) != ops.CodeBackupTargetDown {
		t.Fatal(err)
	}
	if _, err := b.ResticInit(ctx, ops.ResticInitArgs{Target: ftpTarget(), Passphrase: rPass}); err == nil || strings.Contains(err.Error(), rPass) {
		t.Fatalf("failure must not leak the passphrase: %v", err)
	}
}
