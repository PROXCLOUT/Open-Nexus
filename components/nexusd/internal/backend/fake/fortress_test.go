package fake

import (
	"sync"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

func limitsOf() ops.Limits { return ops.Limits{CPU: 1, MemoryMB: 512, DiskGB: 5} }

func TestSoftDeleteGraceAndPurge(t *testing.T) {
	b := newBackend(t)
	clock := time.Now()
	b.now = func() time.Time { return clock }
	b.WorkloadDeploy(ctx, site(svcWeb))
	b.RouteSet(ctx, ops.RouteSetArgs{Host: "a.example.com", Cell: cellA, Service: svcWeb, Port: 80})
	if err := b.SetPurgeGrace(time.Hour); err == nil {
		t.Fatal("a grace period below 24 hours must be refused")
	}
	res, err := b.CellDelete(ctx, ops.CellRef{Name: cellA})
	if err != nil || res.State != "pending_deletion" {
		t.Fatalf("%+v %v", res, err)
	}
	if pa, _ := time.Parse(time.RFC3339, res.PurgeAfter); pa.Sub(clock) < 7*24*time.Hour-time.Second {
		t.Fatalf("default grace is 7 days: %s", res.PurgeAfter)
	}
	// idempotent: same purgeAfter
	if again, _ := b.CellDelete(ctx, ops.CellRef{Name: cellA}); again.PurgeAfter != res.PurgeAfter {
		t.Fatal("cell.delete must be idempotent")
	}
	// routes are off, the data stays, mutations are refused
	if l, _ := b.RouteList(ctx, ops.NoArgs{}); len(l.Routes) != 0 {
		t.Fatalf("%+v", l)
	}
	if _, err := b.WorkloadStatus(ctx, ref(svcWeb)); err != nil {
		t.Fatalf("data must stay: %v", err)
	}
	for name, f := range map[string]func() error{
		"start":  func() error { _, e := b.CellStart(ctx, ops.CellRef{Name: cellA}); return e },
		"deploy": func() error { _, e := b.WorkloadDeploy(ctx, site(svcAPI)); return e },
		"route": func() error {
			_, e := b.RouteSet(ctx, ops.RouteSetArgs{Host: "b.example.com", Cell: cellA, Service: svcWeb, Port: 80})
			return e
		},
		"snap": func() error { _, e := b.SnapshotCreate(ctx, ops.SnapshotCreateArgs{Cell: cellA, Label: "x"}); return e },
		"quar": func() error { _, e := b.CellQuarantine(ctx, ops.CellQuarantineArgs{Name: cellA}); return e },
	} {
		if code(f()) != ops.CodeCellPendingDeletion {
			t.Errorf("%s: want cell.pending_deletion", name)
		}
	}
	if _, err := b.CellPurge(ctx, ops.CellRef{Name: cellA}); code(err) != ops.CodeGracePeriodActive {
		t.Fatalf("want cell.grace_period_active, got %v", err)
	}
	// undelete restores state and routes
	c, err := b.CellUndelete(ctx, ops.CellRef{Name: cellA})
	if err != nil || c.State != "running" || c.PurgeAfter != nil {
		t.Fatalf("%+v %v", c, err)
	}
	if l, _ := b.RouteList(ctx, ops.NoArgs{}); len(l.Routes) != 1 {
		t.Fatalf("routes must come back: %+v", l)
	}
	if _, err := b.CellUndelete(ctx, ops.CellRef{Name: cellA}); code(err) != ops.CodeCellNotPending {
		t.Fatalf("got %v", err)
	}
	if _, err := b.CellPurge(ctx, ops.CellRef{Name: cellA}); code(err) != ops.CodeCellNotPending {
		t.Fatalf("got %v", err)
	}
	// delete, wait, purge: everything is gone, including snapshots
	if err := b.SetPurgeGrace(24 * time.Hour); err != nil {
		t.Fatal(err)
	}
	b.SnapshotCreate(ctx, ops.SnapshotCreateArgs{Cell: cellA, Label: "keep"})
	b.CellDelete(ctx, ops.CellRef{Name: cellA})
	clock = clock.Add(25 * time.Hour)
	if _, err := b.CellPurge(ctx, ops.CellRef{Name: cellA}); err != nil {
		t.Fatal(err)
	}
	if l, _ := b.CellList(ctx, ops.NoArgs{}); len(l.Cells) != 0 {
		t.Fatalf("%+v", l)
	}
	if len(b.st.SnapData) != 0 || len(b.st.Snapshots) != 0 || len(b.st.Services) != 0 {
		t.Fatalf("purge left data behind: %+v", b.st)
	}
}

func TestQuarantineEvidenceAndRelease(t *testing.T) {
	b := newBackend(t)
	b.WorkloadDeploy(ctx, site(svcWeb))
	b.RouteSet(ctx, ops.RouteSetArgs{Host: "a.example.com", Cell: cellA, Service: svcWeb, Port: 80})
	q, err := b.CellQuarantine(ctx, ops.CellQuarantineArgs{Name: cellA, Evidence: ops.Evidence{Memory: true}})
	if err != nil || q.SnapshotID == "" || q.MemoryDumpRef == nil || q.QuarantinedAt == "" {
		t.Fatalf("%+v %v", q, err)
	}
	again, _ := b.CellQuarantine(ctx, ops.CellQuarantineArgs{Name: cellA})
	if again.SnapshotID != q.SnapshotID || again.MemoryDumpRef == nil {
		t.Fatalf("idempotent quarantine must return the stored evidence: %+v", again)
	}
	if st, _ := b.WorkloadStatus(ctx, ref(svcWeb)); st.State != "stopped" {
		t.Fatalf("workloads are frozen: %+v", st)
	}
	for name, f := range map[string]func() error{
		"start":   func() error { _, e := b.CellStart(ctx, ops.CellRef{Name: cellA}); return e },
		"stop":    func() error { _, e := b.CellStop(ctx, ops.CellRef{Name: cellA}); return e },
		"restart": func() error { _, e := b.WorkloadRestart(ctx, restart(svcWeb)); return e },
		"delete":  func() error { _, e := b.CellDelete(ctx, ops.CellRef{Name: cellA}); return e },
		"restore": func() error { _, e := b.SnapshotRestore(ctx, ops.SnapshotRef{Cell: cellA, ID: q.SnapshotID}); return e },
		"build":   func() error { _, e := b.BuildRun(ctx, buildArgs("main")); return e },
	} {
		if code(f()) != ops.CodeCellQuarantined {
			t.Errorf("%s: want cell.quarantined", name)
		}
	}
	// the evidence snapshot cannot be deleted
	if _, err := b.SnapshotDelete(ctx, ops.SnapshotRef{Cell: cellA, ID: q.SnapshotID}); code(err) == "" {
		t.Fatal("evidence must be protected")
	}
	// release without replacement: false alarm
	r, err := b.CellRelease(ctx, ops.CellReleaseArgs{Name: cellA})
	if err != nil || r.Cell.State != "running" || r.Retired != nil {
		t.Fatalf("%+v %v", r, err)
	}
	if _, err := b.CellRelease(ctx, ops.CellReleaseArgs{Name: cellA}); code(err) != ops.CodeCellNotQuarantined {
		t.Fatalf("got %v", err)
	}
}

func TestReleaseWithReplacementIsAtomic(t *testing.T) {
	b := newBackend(t)
	b.CellCreate(ctx, ops.CellCreateArgs{Name: cellB, Isolation: "standard", Limits: limitsOf()})
	b.WorkloadDeploy(ctx, site(svcWeb))
	b.WorkloadDeploy(ctx, site(svcAPI))
	b.RouteSet(ctx, ops.RouteSetArgs{Host: "a.example.com", Cell: cellA, Service: svcWeb, Port: 80})
	b.RouteSet(ctx, ops.RouteSetArgs{Host: "b.example.com", Cell: cellA, Service: svcAPI, Port: 80})
	b.CellQuarantine(ctx, ops.CellQuarantineArgs{Name: cellA})
	// replacement lacks service svcAPI: nothing moves
	b.WorkloadDeploy(ctx, ops.DeployArgs{Cell: cellB, Service: svcWeb, Kind: "website", Runtime: "static"})
	if _, err := b.CellRelease(ctx, ops.CellReleaseArgs{Name: cellA, Replacement: cellB}); code(err) != ops.CodeServiceNotFound {
		t.Fatalf("got %v", err)
	}
	for _, r := range mustRoutes(b) {
		if r.Cell != cellA {
			t.Fatalf("partial move: %+v", r)
		}
	}
	b.WorkloadDeploy(ctx, ops.DeployArgs{Cell: cellB, Service: svcAPI, Kind: "website", Runtime: "static"})
	rel, err := b.CellRelease(ctx, ops.CellReleaseArgs{Name: cellA, Replacement: cellB})
	if err != nil || rel.Retired == nil || *rel.Retired != cellA || rel.Cell.Name != cellB {
		t.Fatalf("%+v %v", rel, err)
	}
	for _, r := range mustRoutes(b) {
		if r.Cell != cellB {
			t.Fatalf("routes must move: %+v", r)
		}
	}
	if l, _ := b.CellList(ctx, ops.NoArgs{}); l.Cells[0].State != "quarantined" {
		t.Fatalf("old cell stays quarantined: %+v", l.Cells)
	}
}

func mustRoutes(b *Backend) []ops.Route { l, _ := b.RouteList(ctx, ops.NoArgs{}); return l.Routes }

func TestCloneDropsSecretsAndHonoursCopyData(t *testing.T) {
	b := newBackend(t)
	b.WorkloadDeploy(ctx, ops.DeployArgs{Cell: cellA, Service: svcWeb, Kind: "website", Runtime: "static", Env: ops.Env{Flat: map[string]string{"SECRET": "s3"}}})
	b.DatabaseCreate(ctx, ops.DatabaseCreateArgs{Cell: cellA, Service: svcDB, Engine: "mariadb", Version: "11", Database: "shop"})
	snap, _ := b.SnapshotCreate(ctx, ops.SnapshotCreateArgs{Cell: cellA, Label: "clean"})
	from := ops.CellCloneArgs{Name: cellB, Label: "Staging", CopyData: true}
	from.From.Cell, from.From.SnapshotID = cellA, snap.ID
	c, err := b.CellClone(ctx, from)
	if err != nil || c.Name != cellB || c.Label != "Staging" || c.State != "running" || c.Limits != limitsOf() {
		t.Fatalf("%+v %v", c, err)
	}
	if got := b.st.Services[cellB][svcWeb]; got == nil || got.Env != nil {
		t.Fatalf("env (secrets) must not be cloned: %+v", got)
	}
	if b.st.Services[cellB][svcDB] == nil {
		t.Fatal("copyData keeps databases")
	}
	if _, err := b.CellClone(ctx, from); code(err) != ops.CodeCellExists {
		t.Fatalf("got %v", err)
	}
	from.Name, from.CopyData = cellC, false
	from.Limits = &ops.Limits{CPU: 4, MemoryMB: 4096, DiskGB: 20}
	c, err = b.CellClone(ctx, from)
	if err != nil || c.Limits.CPU != 4 || b.st.Services[cellC][svcDB] != nil {
		t.Fatalf("%+v %v", c, err)
	}
	from.From.SnapshotID = "snap-none"
	from.Name = "c-01h00000000000000000000009"
	if _, err := b.CellClone(ctx, from); code(err) != ops.CodeSnapshotNotFound {
		t.Fatalf("got %v", err)
	}
	// a clone out of a quarantined cell (recovery path) works
	b.CellQuarantine(ctx, ops.CellQuarantineArgs{Name: cellA})
	from.From.SnapshotID, from.Name = snap.ID, "c-01h0000000000000000000000a"
	if _, err := b.CellClone(ctx, from); err != nil {
		t.Fatalf("clone from quarantine: %v", err)
	}
}

func TestCompareAndSnapshotDiff(t *testing.T) {
	b := newBackend(t)
	b.CellCreate(ctx, ops.CellCreateArgs{Name: cellB, Isolation: "standard", Limits: limitsOf()})
	b.WorkloadDeploy(ctx, site(svcWeb))
	b.DatabaseCreate(ctx, ops.DatabaseCreateArgs{Cell: cellA, Service: svcDB, Engine: "mariadb", Version: "11", Database: "shop"})
	snap, _ := b.SnapshotCreate(ctx, ops.SnapshotCreateArgs{Cell: cellA, Label: "before"})
	// after the snapshot: web redeployed (changed), api new, db unchanged
	b.WorkloadDeploy(ctx, site(svcWeb))
	b.WorkloadDeploy(ctx, site(svcAPI))
	d, err := b.SnapshotDiff(ctx, ops.SnapshotRef{Cell: cellA, ID: snap.ID})
	if err != nil || d.ChangedFiles != 1 || d.NewFiles != 1 || d.RemovedFiles != 0 || d.Since != snap.CreatedAt ||
		len(d.Databases) != 1 || d.Databases[0].Service != svcDB || d.Databases[0].NewRows != nil {
		t.Fatalf("%+v %v", d, err)
	}
	b.WorkloadDelete(ctx, ops.WorkloadDeleteArgs{Cell: cellA, Service: svcWeb})
	if d, _ := b.SnapshotDiff(ctx, ops.SnapshotRef{Cell: cellA, ID: snap.ID}); d.RemovedFiles != 1 {
		t.Fatalf("%+v", d)
	}
	if _, err := b.SnapshotDiff(ctx, ops.SnapshotRef{Cell: cellA, ID: "snap-none"}); code(err) != ops.CodeSnapshotNotFound {
		t.Fatalf("got %v", err)
	}

	b.WorkloadDeploy(ctx, ops.DeployArgs{Cell: cellB, Service: svcAPI, Kind: "website", Runtime: "static"})
	b.WorkloadDeploy(ctx, ops.DeployArgs{Cell: cellB, Service: svcNope, Kind: "website", Runtime: "static", Env: ops.Env{Flat: map[string]string{"A": "secretvalue"}}})
	cmp, err := b.CellCompare(ctx, ops.CellCompareArgs{Name: cellA, Other: cellB})
	if err != nil {
		t.Fatal(err)
	}
	if cmp.Added != 1 || cmp.Removed != 1 || cmp.Modified == 0 || cmp.Truncated {
		t.Fatalf("%+v", cmp)
	}
	for _, p := range cmp.Paths {
		if p.Path == "" || p.Change == "" {
			t.Fatalf("%+v", p)
		}
		if p.Path == "services/"+svcNope && p.Change != "added" {
			t.Fatalf("%+v", p)
		}
	}
	if _, err := b.CellCompare(ctx, ops.CellCompareArgs{Name: cellA, Other: cellC}); code(err) != ops.CodeCellNotFound {
		t.Fatalf("got %v", err)
	}
}

func TestCompareTruncatesAt1000(t *testing.T) {
	b := newBackend(t)
	b.CellCreate(ctx, ops.CellCreateArgs{Name: cellB, Isolation: "standard", Limits: limitsOf()})
	b.st.Services[cellB] = map[string]*service{}
	for i := 0; i < 1100; i++ {
		b.st.Services[cellB][svcName(i)] = &service{Kind: "website", Desired: "running"}
	}
	r, _ := b.CellCompare(ctx, ops.CellCompareArgs{Name: cellA, Other: cellB})
	if r.Added != 1100 || len(r.Paths) != ops.MaxComparePaths || !r.Truncated {
		t.Fatalf("%d %d %v", r.Added, len(r.Paths), r.Truncated)
	}
}

func svcName(i int) string {
	const digits = "0123456789"
	n := []byte("s-01h00000000000000000000000")
	for p := len(n) - 1; i > 0 && p > 5; p-- {
		n[p] = digits[i%10]
		i /= 10
	}
	return string(n)
}

func TestSnapshotQuiesceAndRestoreSafety(t *testing.T) {
	b := newBackend(t)
	b.DatabaseCreate(ctx, ops.DatabaseCreateArgs{Cell: cellA, Service: svcDB, Engine: "postgres", Version: "16", Database: "shop"})
	s, _ := b.SnapshotCreate(ctx, ops.SnapshotCreateArgs{Cell: cellA, Label: "a", Quiesce: true})
	if s.Consistency != "application" {
		t.Fatalf("%+v", s)
	}
	if s, _ = b.SnapshotCreate(ctx, ops.SnapshotCreateArgs{Cell: cellA, Label: "b"}); s.Consistency != "crash" {
		t.Fatalf("%+v", s)
	}
	b.QuiesceFails = true // hook missing or failing: crash consistent, but still a snapshot
	if s, err := b.SnapshotCreate(ctx, ops.SnapshotCreateArgs{Cell: cellA, Label: "c", Quiesce: true}); err != nil || s.Consistency != "crash" {
		t.Fatalf("%+v %v", s, err)
	}
	// restore always snapshots the current state first
	before, _ := b.SnapshotList(ctx, ops.SnapshotListArgs{Cell: cellA})
	b.WorkloadDeploy(ctx, site(svcWeb))
	res, err := b.SnapshotRestore(ctx, ops.SnapshotRef{Cell: cellA, ID: s.ID})
	if err != nil || res.PreRestoreSnapshotID == "" {
		t.Fatalf("%+v %v", res, err)
	}
	after, _ := b.SnapshotList(ctx, ops.SnapshotListArgs{Cell: cellA})
	if len(after.Snapshots) != len(before.Snapshots)+1 {
		t.Fatal("pre-restore snapshot missing")
	}
	if _, err := b.WorkloadStatus(ctx, ref(svcWeb)); code(err) != ops.CodeServiceNotFound {
		t.Fatal("restore did not remove the later service")
	}
	// and the pre-restore snapshot brings it back
	if _, err := b.SnapshotRestore(ctx, ops.SnapshotRef{Cell: cellA, ID: res.PreRestoreSnapshotID}); err != nil {
		t.Fatal(err)
	}
	if _, err := b.WorkloadStatus(ctx, ref(svcWeb)); err != nil {
		t.Fatalf("undo of the restore: %v", err)
	}
}

func TestUpdateLimitsAndEgress(t *testing.T) {
	b := newBackend(t)
	r, err := b.CellUpdateLimits(ctx, ops.CellUpdateLimitsArgs{Name: cellA, Limits: ops.Limits{CPU: 4, MemoryMB: 2048, DiskGB: 10}})
	if err != nil || r.Restarted || r.Limits.CPU != 4 || r.Name != cellA {
		t.Fatalf("%+v %v", r, err)
	}
	if r, _ = b.CellUpdateLimits(ctx, ops.CellUpdateLimitsArgs{Name: cellA, Limits: limitsOf()}); !r.Restarted {
		t.Fatalf("shrinking memory needs a short restart: %+v", r)
	}
	e, err := b.CellEgressSet(ctx, ops.CellEgressSetArgs{Name: cellA, Mode: "strict", Allow: []string{"a.example.com:443"}})
	if err != nil || e.Mode != "strict" || e.AppliedAt == "" {
		t.Fatalf("%+v %v", e, err)
	}
	if l, _ := b.CellList(ctx, ops.NoArgs{}); l.Cells[0].Egress.Mode != "strict" || len(l.Cells[0].Egress.Allow) != 1 {
		t.Fatalf("%+v", l.Cells[0])
	}
	if c, _ := b.CellCreate(ctx, ops.CellCreateArgs{Name: cellB, Isolation: "standard", Limits: limitsOf()}); c.Egress.Mode != "default" || c.Egress.Allow == nil {
		t.Fatalf("default egress: %+v", c.Egress)
	}
}

func TestDeployVerificationAndRollback(t *testing.T) {
	b := newBackend(t)
	web := ops.DeployArgs{Cell: cellA, Service: svcWeb, Kind: "website", Runtime: "static", HealthCheck: &ops.HealthCheck{Path: "/", ObserveSeconds: 30}}
	ok, err := b.WorkloadDeploy(ctx, web)
	if err != nil || ok.Outcome != "switched" || !ok.Verified || ok.ObservedFor != 30 || ok.Restarts != 0 {
		t.Fatalf("%+v %v", ok, err)
	}
	if def, _ := b.WorkloadDeploy(ctx, site(svcAPI)); def.ObservedFor != 60 {
		t.Fatalf("default observation is 60 s: %+v", def)
	}
	b.FailHealth[cellA+"/"+svcWeb] = true
	bad, err := b.WorkloadDeploy(ctx, web)
	if err != nil || bad.Outcome != "rolled_back" || bad.Verified || bad.Restarts == 0 {
		t.Fatalf("%+v %v", bad, err)
	}
	st, _ := b.WorkloadStatus(ctx, ref(svcWeb))
	if st.Revision != ok.Revision {
		t.Fatalf("the old revision keeps running: have %s, want %s", st.Revision, ok.Revision)
	}
	// first deploy that fails: nothing to fall back to, service is unhealthy
	b.FailHealth[cellA+"/"+svcBad] = true
	if r, _ := b.WorkloadDeploy(ctx, site(svcBad)); r.Outcome != "rolled_back" || r.Verified {
		t.Fatalf("%+v", r)
	}
	b.now = func() time.Time { return time.Now().Add(time.Minute) }
	if st, _ := b.WorkloadStatus(ctx, ref(svcBad)); st.State != "failed" || st.Health != "unhealthy" {
		t.Fatalf("%+v", st)
	}
}

func TestRestartWithEnvReplacesWholeEnvironment(t *testing.T) {
	b := newBackend(t)
	b.WorkloadDeploy(ctx, ops.DeployArgs{Cell: cellA, Service: svcWeb, Kind: "website", Runtime: "static", Env: ops.Env{Flat: map[string]string{"A": "1", "B": "2"}}})
	rev, _ := b.WorkloadStatus(ctx, ref(svcWeb))
	if _, err := b.WorkloadRestart(ctx, restart(svcWeb)); err != nil || len(b.st.Services[cellA][svcWeb].Env.Flat) != 2 {
		t.Fatalf("restart without env keeps it: %v", err)
	}
	st, err := b.WorkloadRestart(ctx, ops.RestartArgs{Cell: cellA, Service: svcWeb, Env: &ops.Env{Flat: map[string]string{"C": "3"}}})
	if err != nil || st.Revision != rev.Revision {
		t.Fatalf("no new revision: %+v %v", st, err)
	}
	if e := b.st.Services[cellA][svcWeb].Env.Flat; len(e) != 1 || e["C"] != "3" {
		t.Fatalf("env must be replaced entirely: %v", e)
	}
	logs, _ := b.WorkloadLogs(ctx, ops.LogsArgs{Cell: cellA, Service: svcWeb, Lines: 100})
	for _, l := range logs.Lines {
		if l.Text == "3" || l.Text == "C=3" {
			t.Fatalf("env value in logs: %+v", l)
		}
	}
	// nested env only for compose apps; databases take none
	nested := &ops.Env{Nested: map[string]map[string]string{"web": {"A": "1"}}}
	if _, err := b.WorkloadRestart(ctx, ops.RestartArgs{Cell: cellA, Service: svcWeb, Env: nested}); code(err) != ops.CodeArgsInvalid {
		t.Fatalf("got %v", err)
	}
	b.DatabaseCreate(ctx, ops.DatabaseCreateArgs{Cell: cellA, Service: svcDB, Engine: "mariadb", Version: "11", Database: "shop"})
	if _, err := b.WorkloadRestart(ctx, ops.RestartArgs{Cell: cellA, Service: svcDB, Env: &ops.Env{Flat: map[string]string{}}}); code(err) != ops.CodeArgsInvalid {
		t.Fatalf("got %v", err)
	}
	b.WorkloadDeploy(ctx, ops.DeployArgs{Cell: cellA, Service: svcAPI, Kind: "app", Runtime: "compose",
		Source: &ops.Source{Git: "https://h.example/x.git", Ref: "main"}, Port: ptr(80), Env: ops.Env{Nested: map[string]map[string]string{"web": {"A": "1"}}}})
	if _, err := b.WorkloadRestart(ctx, ops.RestartArgs{Cell: cellA, Service: svcAPI, Env: nested}); err != nil {
		t.Fatalf("compose app: %v", err)
	}
}

func ptr(n int) *int { return &n }

func TestDeployPolicyViolation(t *testing.T) {
	b := newBackend(t)
	b.ComposeSpec = func(ops.DeployArgs) (string, bool) {
		return "services:\n  a:\n    privileged: true\n    ports: [\"5432:5432\"]\n", true
	}
	a := ops.DeployArgs{Cell: cellA, Service: svcWeb, Kind: "app", Runtime: "compose", Source: &ops.Source{Git: "https://h.example/x.git", Ref: "main"}, Port: ptr(80)}
	_, err := b.WorkloadDeploy(ctx, a)
	oe, _ := err.(*ops.Error)
	if oe == nil || oe.Code != ops.CodePolicyViolation || len(oe.Params["rules"].([]string)) != 2 {
		t.Fatalf("%v", err)
	}
	if _, e := b.WorkloadStatus(ctx, ref(svcWeb)); code(e) != ops.CodeServiceNotFound {
		t.Fatal("nothing may be deployed")
	}
	a.PolicyExceptions = []string{ops.RuleNoPrivileged, ops.RuleNoPublicDB}
	if _, err := b.WorkloadDeploy(ctx, a); err != nil {
		t.Fatalf("exceptions from the control plane: %v", err)
	}
}

func buildArgs(ref string) ops.BuildRunArgs {
	return ops.BuildRunArgs{BuildID: "b-01h00000000000000000000001", Cell: cellA, Source: ops.Source{Git: "https://h.example/x.git", Ref: ref},
		Limits: ops.BuildLimits{CPU: 2, MemoryMB: 1024, DiskGB: 5, TimeoutSeconds: 300}}
}

func TestBuildOutcomesDoNotAffectOtherCells(t *testing.T) {
	b := newBackend(t)
	b.WorkloadDeploy(ctx, site(svcWeb))
	for ref, outcome := range map[string]string{"main": "succeeded", "fake-oom": "oom", "fake-timeout": "timeout", "fake-fail": "failed"} {
		r, err := b.BuildRun(ctx, buildArgs(ref))
		if err != nil || r.Outcome != outcome || (outcome == "succeeded") != (r.ImageDigest != nil && r.SBOMRef != nil) {
			t.Fatalf("%s: %+v %v", ref, r, err)
		}
	}
	b.now = func() time.Time { return time.Now().Add(time.Minute) }
	if st, _ := b.WorkloadStatus(ctx, ref(svcWeb)); st.State != "running" {
		t.Fatalf("the website must keep running: %+v", st)
	}
	if _, err := b.BuildRun(ctx, ops.BuildRunArgs{Cell: cellB, BuildID: "b-x", Source: buildArgs("m").Source}); code(err) != ops.CodeCellNotFound {
		t.Fatalf("got %v", err)
	}
}

func TestBuildQueueRunsOneAtATimeAndOverflows(t *testing.T) {
	b := newBackend(t)
	b.BuildQueueMax = 2
	release := make(chan struct{})
	var mu sync.Mutex
	running, maxRunning := 0, 0
	started := make(chan struct{}, 8)
	b.BuildSim = func(ops.BuildRunArgs) (string, int, func()) {
		return "succeeded", 1, func() {
			mu.Lock()
			running++
			if running > maxRunning {
				maxRunning = running
			}
			mu.Unlock()
			started <- struct{}{}
			<-release
			mu.Lock()
			running--
			mu.Unlock()
		}
	}
	var wg sync.WaitGroup
	results := make(chan error, 8)
	run := func() {
		defer wg.Done()
		_, err := b.BuildRun(ctx, buildArgs("main"))
		results <- err
	}
	wg.Add(1)
	go run()
	<-started // one build is running
	wg.Add(2)
	go run()
	go run()
	for { // wait until both are queued
		b.qmu.Lock()
		w := b.waiting
		b.qmu.Unlock()
		if w == 2 {
			break
		}
		time.Sleep(time.Millisecond)
	}
	if _, err := b.BuildRun(ctx, buildArgs("main")); code(err) != ops.CodeBuildQueueFull {
		t.Fatalf("want build.queue_full, got %v", err)
	}
	close(release)
	wg.Wait()
	close(results)
	for err := range results {
		if err != nil {
			t.Fatal(err)
		}
	}
	if maxRunning != 1 {
		t.Fatalf("%d builds ran at the same time", maxRunning)
	}
}

func TestNodeIsolateAndRelease(t *testing.T) {
	b := newBackend(t)
	b.CellCreate(ctx, ops.CellCreateArgs{Name: cellB, Isolation: "standard", Limits: limitsOf()})
	b.CellCreate(ctx, ops.CellCreateArgs{Name: cellC, Isolation: "standard", Limits: limitsOf()})
	b.CellStop(ctx, ops.CellRef{Name: cellC})
	b.CellQuarantine(ctx, ops.CellQuarantineArgs{Name: cellB}) // individually quarantined before
	iso, err := b.NodeIsolate(ctx, ops.NodeIsolateArgs{Evidence: ops.Evidence{Memory: true}})
	if err != nil || len(iso.Cells) != 3 {
		t.Fatalf("%+v %v", iso, err)
	}
	for _, c := range iso.Cells {
		if c.SnapshotID == "" {
			t.Fatalf("%+v", c)
		}
	}
	if _, err := b.CellCreate(ctx, ops.CellCreateArgs{Name: "c-01h00000000000000000000009", Isolation: "standard", Limits: limitsOf()}); code(err) != ops.CodeNodeIsolated {
		t.Fatalf("got %v", err)
	}
	if _, err := b.CellRelease(ctx, ops.CellReleaseArgs{Name: cellA}); code(err) != ops.CodeNodeIsolated {
		t.Fatalf("cells stay locked while the node is isolated: %v", err)
	}
	if _, err := b.NodeRelease(ctx, ops.NoArgs{}); code(err) != ops.CodeNodeBaselineFailed {
		t.Fatalf("release before baseline: %v", err)
	}
	// a baseline from before the isolation does not count; run a fresh one
	time.Sleep(2 * time.Millisecond)
	if r, _ := b.NodeBaseline(ctx, ops.NoArgs{}); !r.OK || len(r.Checks) != 7 {
		t.Fatalf("%+v", r)
	}
	if _, err := b.NodeRelease(ctx, ops.NoArgs{}); err != nil {
		t.Fatal(err)
	}
	l, _ := b.CellList(ctx, ops.NoArgs{})
	states := map[string]string{}
	for _, c := range l.Cells {
		states[c.Name] = c.State
	}
	if states[cellA] != "running" || states[cellC] != "stopped" || states[cellB] != "quarantined" {
		t.Fatalf("previous states return, individual quarantines stay: %v", states)
	}
}
