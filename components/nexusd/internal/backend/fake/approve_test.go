package fake

import (
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/imageapproval"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// BC-04 in the simulation: the dev stack behaves like a node with a list of its own.
func TestFakeImageNeedsALocalApproval(t *testing.T) {
	b := newBackend(t)
	dir := t.TempDir()
	os.Chmod(dir, 0o755)
	p := filepath.Join(dir, "approved-images")
	b.Approved = imageapproval.FromFile(p, imageapproval.Policy{UID: os.Geteuid()})
	dg := "sha256:" + strings.Repeat("a", 64)

	if res, err := b.ImageApprovals(ctx, ops.NoArgs{}); err != nil || res.State != imageapproval.StateMissing || len(res.Entries) != 0 {
		t.Fatalf("no list yet: %+v %v", res, err)
	}
	if _, err := b.WorkloadDeploy(ctx, imageApp(svcWeb)); err == nil || err.(*ops.Error).Code != ops.CodeImageNotApproved {
		t.Fatalf("unapproved deploy: %v", err)
	}
	if err := os.WriteFile(p, []byte("nginx@"+dg+" # test\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	if res, _ := b.ImageApprovals(ctx, ops.NoArgs{}); res.State != imageapproval.StateOK || len(res.Entries) != 1 || res.Entries[0].Image != "docker.io/library/nginx@"+dg {
		t.Fatalf("list: %+v", res)
	}
	if _, err := b.WorkloadDeploy(ctx, imageApp(svcWeb)); err != nil {
		t.Fatal(err)
	}
	// revoked: the service does not start again
	ref := ops.ServiceRef{Cell: cellA, Service: svcWeb}
	if _, err := b.WorkloadStop(ctx, ref); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(p, []byte("\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	if _, err := b.WorkloadStart(ctx, ref); err == nil || err.(*ops.Error).Code != ops.CodeImageNotApproved {
		t.Errorf("start after revoke: %v", err)
	}
	// another digest of an approved name is refused (the tag moved)
	if err := os.WriteFile(p, []byte("nginx@"+dg+"\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	a := imageApp(svcWeb)
	a.Image.Digest = "sha256:" + strings.Repeat("b", 64)
	if _, err := b.WorkloadDeploy(ctx, a); err == nil || err.(*ops.Error).Code != ops.CodeImageNotApproved {
		t.Errorf("other digest: %v", err)
	}
}
