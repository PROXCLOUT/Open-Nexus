package api

import (
	"context"
	"encoding/json"
	"errors"
	"strings"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/backend"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

type snapInfo struct {
	ID        string
	Label     string
	Protected bool
	ExpiresAt *string
}

func (e *env) snaps() []snapInfo {
	e.t.Helper()
	var l struct{ Snapshots []snapInfo }
	json.Unmarshal(e.must("snapshot.list", `{"cell":"@cellA"}`).Result, &l)
	return l.Snapshots
}

func (e *env) protectedWith(label string) []snapInfo {
	var out []snapInfo
	for _, s := range e.snaps() {
		if s.Protected && s.Label == label {
			out = append(out, s)
		}
	}
	return out
}

// T-03 (B-03, ADR-0017 no. 2): before every destruction of data nexusd takes
// a protected snapshot itself; the event names it.
func TestProtectedSnapshotBeforeDestruction(t *testing.T) {
	e := newEnv(t)
	e.must("cell.create", mkCell)
	e.must("workload.deploy", deployWeb)
	e.must("database.create", `{"cell":"@cellA","service":"@db","engine":"mariadb","version":"11.4","database":"shop"}`)

	// database.delete
	r := e.must("database.delete", `{"cell":"@cellA","service":"@db"}`)
	if r.Event.Metadata["protected_snapshot"] == nil {
		t.Fatalf("event lacks the protected snapshot: %+v", r.Event.Metadata)
	}
	if got := e.protectedWith("auto:database.delete"); len(got) != 1 || got[0].ID != r.Event.Metadata["protected_snapshot"] {
		t.Fatalf("database.delete: %+v", got)
	}
	// workload.delete: only with purgeData
	e.must("workload.delete", `{"cell":"@cellA","service":"@web","purgeData":false}`)
	if got := e.protectedWith("auto:workload.delete"); len(got) != 0 {
		t.Fatalf("without purgeData nothing is destroyed: %+v", got)
	}
	e.must("workload.deploy", deployWeb)
	e.must("workload.delete", `{"cell":"@cellA","service":"@web","purgeData":true}`)
	if got := e.protectedWith("auto:workload.delete"); len(got) != 1 {
		t.Fatalf("workload.delete purgeData: %+v", got)
	}
	// snapshot.restore: the pre-restore snapshot is protected too
	id := e.must("snapshot.create", `{"cell":"@cellA","label":"mine","quiesce":false}`)
	var s struct{ ID string }
	json.Unmarshal(id.Result, &s)
	rr := e.must("snapshot.restore", `{"cell":"@cellA","id":"`+s.ID+`"}`)
	var res struct{ PreRestoreSnapshotID string }
	json.Unmarshal(rr.Result, &res)
	pre := ""
	for _, sn := range e.snaps() {
		if sn.ID == res.PreRestoreSnapshotID && sn.Protected && sn.ExpiresAt != nil {
			pre = sn.ID
		}
	}
	if pre == "" {
		t.Fatalf("pre-restore snapshot must be protected: %+v", e.snaps())
	}
	// a user snapshot is not protected, and has no expiry
	for _, sn := range e.snaps() {
		if sn.Label == "mine" && (sn.Protected || sn.ExpiresAt != nil) {
			t.Fatalf("user snapshots stay ordinary: %+v", sn)
		}
	}
}

// The file ops reach the snapshot step before the backend (the fake has no
// file manager and answers backend.error afterwards: the snapshot is what counts here).
func TestProtectedSnapshotBeforeFileOps(t *testing.T) {
	e := newEnv(t)
	e.must("cell.create", mkCell)
	cases := []struct {
		op, args, label string
		protected       bool
	}{
		{"files.delete", `{"cell":"@cellA","service":null,"paths":["/a"],"recursive":true}`, "auto:files.delete", true},
		{"files.write", `{"cell":"@cellA","service":null,"path":"/a","content":"x","expectedMtime":null,"mode":"0644","overwrite":true}`, "auto:files.write", true},
		{"files.write", `{"cell":"@cellA","service":null,"path":"/b","content":"x","expectedMtime":null,"mode":"0644","overwrite":false}`, "auto:files.write", false},
		{"files.move", `{"cell":"@cellA","service":null,"from":["/a"],"to":"/b","overwrite":true}`, "auto:files.move", true},
		{"files.move", `{"cell":"@cellA","service":null,"from":["/a"],"to":"/c","overwrite":false}`, "auto:files.move", false},
	}
	for _, c := range cases {
		before := len(e.protectedWith(c.label))
		r := e.call(c.op, c.args)
		if r.Status == 400 {
			t.Fatalf("%s: arguments rejected, fix the test: %+v", c.op, r)
		}
		after := len(e.protectedWith(c.label))
		if c.protected && after != before+1 {
			t.Errorf("%s %s: want a protected snapshot (%d -> %d)", c.op, c.args, before, after)
		}
		if !c.protected && after != before {
			t.Errorf("%s %s: no snapshot expected (%d -> %d)", c.op, c.args, before, after)
		}
	}
}

// failProtect is a backend whose protected snapshots fail: nothing may be destroyed.
type failProtect struct {
	backend.Backend
	deleted int
}

func (f *failProtect) SnapshotProtect(context.Context, ops.ProtectArgs) (ops.Snapshot, error) {
	return ops.Snapshot{}, errors.New("disk full: " + strings.Repeat("x", 3))
}

func (f *failProtect) DatabaseDelete(ctx context.Context, a ops.ServiceRef) (ops.Empty, error) {
	f.deleted++
	return f.Backend.DatabaseDelete(ctx, a)
}

func TestNoDestructionWithoutTheSnapshot(t *testing.T) {
	e := newEnv(t)
	e.must("cell.create", mkCell)
	e.must("database.create", `{"cell":"@cellA","service":"@db","engine":"mariadb","version":"11.4","database":"shop"}`)
	f := &failProtect{Backend: e.b}
	e.h.b = f
	e.h.run["database.delete"] = bind(f.DatabaseDelete)
	r := e.call("database.delete", `{"cell":"@cellA","service":"@db"}`)
	if r.OK || r.Error.Code != "backend.error" || f.deleted != 0 {
		t.Fatalf("the op must not run without its snapshot: %+v deleted=%d", r, f.deleted)
	}
	e.h.b = e.b
	if r := e.call("workload.status", `{"cell":"@cellA","service":"@db"}`); !r.OK {
		t.Fatalf("the database must still exist: %+v", r)
	}
}

// T-03, second part: protected snapshots go away only with a second
// signature or after their grace period, by nexusd itself and recorded.
func TestProtectedSnapshotLifetime(t *testing.T) {
	a := newApprovalEnv(t, false)
	a.must("database.create", `{"cell":"@cellA","service":"@db","engine":"mariadb","version":"11.4","database":"shop"}`)
	r := a.must("database.delete", `{"cell":"@cellA","service":"@db"}`)
	protID := r.Event.Metadata["protected_snapshot"].(string)
	until := r.Event.Metadata["protected_until"].(string)
	if want := a.now.Add(ops.ProtectedGrace).UTC().Format(time.RFC3339); until != want {
		t.Fatalf("expiry %s, want %s", until, want)
	}
	args := `{"cell":"@cellA","id":"` + protID + `"}`
	target := names.Replace("@cellA/" + protID)

	// without a second signature a protected snapshot cannot be deleted
	if r := a.call("snapshot.delete", args); r.Status != 403 || r.Error.Code != "approval.required" {
		t.Fatalf("protected snapshots need the second signature: %+v", r)
	}
	// the janitor leaves it alone before the expiry
	if n := a.h.SweepProtectedSnapshots(context.Background()); n != 0 {
		t.Fatalf("swept %d snapshots before their time", n)
	}
	a.now = a.now.Add(ops.ProtectedGrace - time.Hour)
	if n := a.h.SweepProtectedSnapshots(context.Background()); n != 0 {
		t.Fatalf("swept %d snapshots an hour early", n)
	}
	var userSnap struct{ ID string }
	json.Unmarshal(a.must("snapshot.create", `{"cell":"@cellA","label":"keep","quiesce":false}`).Result, &userSnap)
	// after the grace period nexusd removes exactly the protected one and records it
	a.now = a.now.Add(2 * time.Hour)
	if n := a.h.SweepProtectedSnapshots(context.Background()); n != 1 {
		t.Fatalf("swept %d, want 1", n)
	}
	for _, s := range a.snaps() {
		if s.ID == protID {
			t.Fatalf("the expired snapshot is still there")
		}
	}
	if got := a.snaps(); len(got) != 1 || got[0].ID != userSnap.ID {
		t.Fatalf("user snapshots are never swept: %+v", got)
	}
	logged := false
	raw, _, _, err := a.h.events.Read(0, 1000)
	if err != nil {
		t.Fatal(err)
	}
	for _, line := range raw {
		if strings.Contains(string(line), `"nexusd.snapshot.expired"`) && strings.Contains(string(line), protID) {
			logged = true
		}
	}
	if !logged {
		t.Fatal("the sweep must be recorded in the event log")
	}

	// and with a second signature a protected snapshot goes at any time
	r2 := a.must("workload.deploy", deployWeb)
	_ = r2
	a.must("workload.delete", `{"cell":"@cellA","service":"@web","purgeData":true}`)
	l := a.protectedWith("auto:workload.delete")
	if len(l) != 1 {
		t.Fatalf("%+v", l)
	}
	del := a.callA("snapshot.delete", `{"cell":"@cellA","id":"`+l[0].ID+`"}`, a.valid("snapshot.delete", names.Replace("@cellA/"+l[0].ID)))
	if !del.OK {
		t.Fatalf("a protected snapshot can be deleted with a second signature: %+v", del)
	}
	_ = target
}
