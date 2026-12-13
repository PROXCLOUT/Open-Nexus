package fake

import (
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/stackapprove"
)

const (
	fsStack  = "st-01jabcdefghjkmnpqrstvwxyz0"
	fsRepo   = "ssh://git@github.com/acme/shop.git"
	fsCommit = "0123456789abcdef0123456789abcdef01234567"
)

func fakeStackArgs() ops.DeployArgs {
	lim := ops.Limits{CPU: 1, MemoryMB: 256, DiskGB: 2}
	return ops.DeployArgs{Cell: cellA, Service: svcWeb, Kind: "app", Runtime: "compose",
		Source: &ops.Source{Git: fsRepo, Ref: fsCommit},
		Env:    ops.Env{Nested: map[string]map[string]string{"app": {"A": "b"}}},
		Stack: &ops.StackDeploy{ID: fsStack, Ref: "refs/heads/main", Commit: fsCommit, ComposeSHA256: strings.Repeat("a", 64),
			Services: map[string]ops.StackServiceSpec{"app": {Limits: lim, RoutePort: 8080}, "db": {Limits: lim}}}}
}

func TestFakeStackKeysAndApprovals(t *testing.T) {
	b := newBackend(t)
	dir := t.TempDir()
	_ = os.Chmod(dir, 0o755)
	b.StackKeys = stackapprove.KeyStore{Dir: filepath.Join(dir, "keys"), UID: os.Geteuid()}
	k, err := b.StackKeyCreate(ctx, ops.StackKeyArgs{StackID: fsStack})
	if err != nil || !strings.HasPrefix(k.Fingerprint, "SHA256:") {
		t.Fatalf("%+v %v", k, err)
	}
	if r, err := b.StackKeyRotate(ctx, ops.StackKeyArgs{StackID: fsStack}); err != nil || !r.Pending {
		t.Fatalf("rotate: %+v %v", r, err)
	}
	if _, err := b.StackKeyDelete(ctx, ops.StackKeyArgs{StackID: fsStack}); err != nil {
		t.Fatal(err)
	}
	if _, err := b.StackKeyDelete(ctx, ops.StackKeyArgs{StackID: fsStack}); err != nil {
		t.Fatalf("delete is idempotent: %v", err)
	}
	if res, err := b.StackApprovals(ctx, ops.NoArgs{}); err != nil || res.State != stackapprove.StateMissing {
		t.Fatalf("without a list: %+v %v", res, err)
	}
}

func TestFakeStackDeployAndAddressing(t *testing.T) {
	b := newBackend(t)
	res, err := b.WorkloadDeploy(ctx, fakeStackArgs())
	if err != nil || res.Outcome != "switched" || len(res.Services) != 2 {
		t.Fatalf("%+v %v", res, err)
	}
	st, err := b.WorkloadStatus(ctx, ops.ServiceRef{Cell: cellA, Service: svcWeb})
	if err != nil || len(st.Services) != 2 {
		t.Fatalf("status %+v %v", st, err)
	}
	if _, err := b.WorkloadStatus(ctx, ops.ServiceRef{Cell: cellA, Service: svcWeb, ComposeService: "nope"}); err == nil || err.(*ops.Error).Code != ops.CodeServiceNotFound {
		t.Errorf("unknown compose service: %v", err)
	}
	if _, err := b.WorkloadLogs(ctx, ops.LogsArgs{Cell: cellA, Service: svcWeb, Lines: 10}); err == nil || err.(*ops.Error).Code != ops.CodeArgsInvalid {
		t.Errorf("logs of a whole stack: %v", err)
	}
	if l, err := b.WorkloadLogs(ctx, ops.LogsArgs{Cell: cellA, Service: svcWeb, ComposeService: "db", Lines: 10}); err != nil || len(l.Lines) == 0 {
		t.Errorf("logs of db: %+v %v", l, err)
	}
	if st, err = b.WorkloadStop(ctx, ops.ServiceRef{Cell: cellA, Service: svcWeb, ComposeService: "db"}); err != nil || st.State != "stopped" {
		t.Fatalf("stop one: %+v %v", st, err)
	}
	if all, _ := b.WorkloadStatus(ctx, ops.ServiceRef{Cell: cellA, Service: svcWeb}); all.State == "running" {
		t.Errorf("a stack with a stopped service is not running: %+v", all)
	}
	if _, err := b.WorkloadRestart(ctx, ops.RestartArgs{Cell: cellA, Service: svcWeb, Env: &ops.Env{Flat: map[string]string{"A": "b"}}}); err == nil {
		t.Error("flat env on a stack must be refused")
	}
	// a stack never turns into a plain service or the other way round
	if _, err := b.WorkloadDeploy(ctx, imageApp(svcWeb)); err == nil || err.(*ops.Error).Code != ops.CodeArgsInvalid {
		t.Errorf("image over stack: %v", err)
	}
	if _, err := b.WorkloadDelete(ctx, ops.WorkloadDeleteArgs{Cell: cellA, Service: svcWeb, ComposeService: "db"}); err != nil {
		t.Fatal(err)
	}
	if st, _ := b.WorkloadStatus(ctx, ops.ServiceRef{Cell: cellA, Service: svcWeb}); len(st.Services) != 1 {
		t.Errorf("after deleting one: %+v", st)
	}
	if _, err := b.WorkloadDelete(ctx, ops.WorkloadDeleteArgs{Cell: cellA, Service: svcWeb}); err != nil {
		t.Fatal(err)
	}
	if _, err := b.WorkloadStatus(ctx, ops.ServiceRef{Cell: cellA, Service: svcWeb}); err == nil {
		t.Error("the stack must be gone")
	}
}

func TestFakeComposeServiceOnAPlainServiceIsRefused(t *testing.T) {
	b := newBackend(t)
	if _, err := b.WorkloadDeploy(ctx, imageApp(svcWeb)); err != nil {
		t.Fatal(err)
	}
	if _, err := b.WorkloadStatus(ctx, ops.ServiceRef{Cell: cellA, Service: svcWeb, ComposeService: "db"}); err == nil || err.(*ops.Error).Code != ops.CodeArgsInvalid {
		t.Errorf("%v", err)
	}
}

func TestFakeStackDeployChecksTheList(t *testing.T) {
	b := newBackend(t)
	dir := t.TempDir()
	_ = os.Chmod(dir, 0o755)
	list := filepath.Join(dir, "approved-stacks")
	_ = os.WriteFile(list, []byte(""), 0o644)
	_ = os.Chmod(list, 0o644)
	b.StackApproved = stackapprove.FromFile(list, stackapprove.Policy{UID: os.Geteuid()})
	if _, err := b.WorkloadDeploy(ctx, fakeStackArgs()); err == nil || err.(*ops.Error).Code != ops.CodeStackNotApproved {
		t.Fatalf("an unlisted stack: %v", err)
	}
}
