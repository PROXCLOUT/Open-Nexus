package incus

import (
	"context"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/imageapproval"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// BC-04: the node's own list of approved images. These tests play the operator on the host (they write the list file); nothing in
// the backend can.

func otherDigest() string { return "sha256:" + strings.Repeat("e", 64) }

// An image that is not on the list is refused on deploy before anything is resolved, pulled or created.
func TestUnapprovedDigestIsRefusedOnDeploy(t *testing.T) {
	m, b, fi := ociEnv(t)
	setApproved(t, b, "nginx@"+otherDigest())
	_, err := b.WorkloadDeploy(context.Background(), imgDeploy())
	if code(err) != ops.CodeImageNotApproved {
		t.Fatalf("want image.not_approved, got %v", err)
	}
	if oe := err.(*ops.Error); oe.Params["image"] != "docker.io/library/nginx@"+imgDigest || oe.Status() != 403 {
		t.Errorf("params/status: %+v %d", oe.Params, oe.Status())
	}
	if fi.n != 0 || len(serviceInstances(m)) != 0 {
		t.Errorf("nothing may be resolved, pulled or created (resolved %d, instances %d)", fi.n, len(serviceInstances(m)))
	}
}

// The key is name AND digest: the same digest under another name, and the same name with another digest, are not approved.
func TestApprovalIsKeyedByNameAndDigest(t *testing.T) {
	_, b, _ := ociEnv(t)
	ctx := context.Background()
	a := imgDeploy()
	a.Image = &ops.Image{Name: "ghcr.io/evil/nginx", Digest: imgDigest} // approved digest, other name
	if _, err := b.WorkloadDeploy(ctx, a); code(err) != ops.CodeImageNotApproved {
		t.Errorf("same digest under another name: %v", err)
	}
	a.Image = &ops.Image{Name: "nginx", Tag: "1", Digest: otherDigest()} // approved name, other digest ("tag moved")
	if _, err := b.WorkloadDeploy(ctx, a); code(err) != ops.CodeImageNotApproved {
		t.Errorf("same name with another digest: %v", err)
	}
	a.Image = &ops.Image{Name: "docker.io/library/nginx", Tag: "latest", Digest: imgDigest} // spelling and tag do not matter
	deployOK(t, b, a)
}

// An update to a digest that is not approved is refused and the running instance stays.
func TestUnapprovedUpdateKeepsTheOldInstance(t *testing.T) {
	m, b, _ := ociEnv(t)
	deployOK(t, b, imgDeploy())
	old, _ := onlyService(t, m)
	a := imgDeploy()
	a.Image = &ops.Image{Name: "nginx", Tag: "2", Digest: otherDigest()}
	if _, err := b.WorkloadDeploy(context.Background(), a); code(err) != ops.CodeImageNotApproved {
		t.Fatalf("update: %v", err)
	}
	if len(serviceInstances(m)) != 1 || m.instances[old]["status"] != "Running" {
		t.Errorf("the old instance must keep running, alone")
	}
}

// Start and restart check the list again: an approval that was revoked is not honoured by the record of the control plane.
func TestRevokedImageDoesNotStartOrRestart(t *testing.T) {
	m, b, _ := ociEnv(t)
	ctx := context.Background()
	deployOK(t, b, imgDeploy())
	ref := ops.ServiceRef{Cell: cellA, Service: svcImg}
	if _, err := b.WorkloadStop(ctx, ref); err != nil {
		t.Fatal(err)
	}
	setApproved(t, b) // the operator revoked everything
	if _, err := b.WorkloadStart(ctx, ref); code(err) != ops.CodeImageNotApproved {
		t.Errorf("start: %v", err)
	}
	if _, err := b.WorkloadRestart(ctx, ops.RestartArgs{Cell: cellA, Service: svcImg}); code(err) != ops.CodeImageNotApproved {
		t.Errorf("restart: %v", err)
	}
	name, _ := onlyService(t, m)
	if m.instances[name]["status"] == "Running" {
		t.Error("must stay stopped")
	}
}

// A list that nexusd cannot trust approves nothing (fail closed): wrong owner, group/other-writable file or directory, a symlink,
// no file at all, a directory instead of a file.
func TestUntrustedListApprovesNothing(t *testing.T) {
	_, b, _ := ociEnv(t)
	ctx := context.Background()
	p := filepath.Join(b.NodeDir, "approved-images")
	refused := func(what string) {
		t.Helper()
		if _, err := b.WorkloadDeploy(ctx, imgDeploy()); code(err) != ops.CodeImageNotApproved {
			t.Errorf("%s: want image.not_approved, got %v", what, err)
		}
		if res, _ := b.ImageApprovals(ctx, ops.NoArgs{}); len(res.Entries) != 0 {
			t.Errorf("%s: an untrusted list shows no entries", what)
		}
	}
	// wrong owner: the policy wants another uid than the owner of the file
	b.Approved = imageapproval.FromFile(p, imageapproval.Policy{UID: os.Geteuid() + 1})
	refused("wrong owner")
	b.Approved = imageapproval.FromFile(p, imageapproval.Policy{UID: os.Geteuid()})
	// mode: group- or world-writable
	for _, mode := range []os.FileMode{0o664, 0o646, 0o666} {
		if err := os.Chmod(p, mode); err != nil {
			t.Fatal(err)
		}
		refused("mode " + mode.String())
	}
	if err := os.Chmod(p, 0o644); err != nil {
		t.Fatal(err)
	}
	// a symlink in place of the file
	real := filepath.Join(b.NodeDir, "real-list")
	if err := os.Rename(p, real); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(real, p); err != nil {
		t.Fatal(err)
	}
	refused("symlink")
	os.Remove(p)
	refused("missing file")
	// the directory is writable by others
	if err := os.Rename(real, p); err != nil {
		t.Fatal(err)
	}
	if err := os.Chmod(b.NodeDir, 0o777); err != nil {
		t.Fatal(err)
	}
	refused("directory writable by others")
	if err := os.Chmod(b.NodeDir, 0o755); err != nil {
		t.Fatal(err)
	}
	if _, err := b.WorkloadDeploy(ctx, imgDeploy()); err != nil {
		t.Errorf("the same list with the right owner and mode works: %v", err)
	}
}

// ReconcileServices at start-up and ReconcileApprovals stop a running instance whose image is not approved: autostart off, not deleted.
func TestReconcileStopsUnapprovedRunningInstance(t *testing.T) {
	m, b, _ := ociEnv(t)
	ctx := context.Background()
	deployOK(t, b, imgDeploy())
	name, cfg := onlyService(t, m)
	if stopped, err := b.ReconcileApprovals(ctx); err != nil || len(stopped) != 0 {
		t.Fatalf("approved: nothing to stop: %v %v", stopped, err)
	}
	setApproved(t, b) // revoked while the service runs
	stopped, err := b.ReconcileApprovals(ctx)
	if err != nil || len(stopped) != 1 || stopped[0] != name {
		t.Fatalf("ReconcileApprovals: %v %v", stopped, err)
	}
	if _, ok := m.instances[name]; !ok {
		t.Fatal("never deleted")
	}
	if m.instances[name]["status"] == "Running" || cfg["boot.autostart"] != "false" {
		t.Errorf("stopped and kept from autostart: %v %s", m.instances[name]["status"], cfg["boot.autostart"])
	}
	// the same at the start of nexusd
	setApproved(t, b, "nginx@"+imgDigest)
	if _, err := b.WorkloadStart(ctx, ops.ServiceRef{Cell: cellA, Service: svcImg}); err != nil {
		t.Fatal(err)
	}
	cfg["boot.autostart"] = "true"
	setApproved(t, b)
	rep, err := b.ReconcileServices(ctx)
	if err != nil || len(rep.Unapproved) != 1 || rep.Unapproved[0] != name || len(rep.Orphans)+len(rep.Drifted) != 0 {
		t.Fatalf("ReconcileServices: %+v %v", rep, err)
	}
	if m.instances[name]["status"] == "Running" || cfg["boot.autostart"] != "false" {
		t.Errorf("stopped at start-up: %v %s", m.instances[name]["status"], cfg["boot.autostart"])
	}
}

// image.approvals.list shows the list read-only; there is no write method on the backend.
func TestApprovalsListIsReadOnly(t *testing.T) {
	_, b, _ := ociEnv(t)
	res, err := b.ImageApprovals(context.Background(), ops.NoArgs{})
	if err != nil || res.State != imageapproval.StateOK || len(res.Entries) != 2 || res.Entries[0].Image != "docker.io/library/nginx@"+imgDigest {
		t.Fatalf("result: %+v %v", res, err)
	}
	if !ops.ReadOnly("image.approvals.list") {
		t.Error("image.approvals.list changes nothing")
	}
}
