package fake

import (
	"context"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

const fakeTestSSHKey = "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkDzLZ0RJ3mj06D9iP6WkrHv5l0BAwEYQg8noAa"

func TestSSHGatewayHostKeyStable(t *testing.T) {
	b, err := New(t.TempDir())
	if err != nil {
		t.Fatal(err)
	}
	ctx := context.Background()
	gw1, err := b.SSHGatewaySet(ctx, ops.SSHGatewaySetArgs{
		Enabled: true, Port: 2222, AllowedKeyTypes: []string{"ed25519"}, RsaMinBits: 3072,
	})
	if err != nil || len(gw1.HostKeyFingerprints) != 1 {
		t.Fatalf("gw1: %+v %v", gw1, err)
	}
	gw2, err := b.SSHGatewaySet(ctx, ops.SSHGatewaySetArgs{Enabled: true, Port: 2223, AllowedKeyTypes: []string{"ed25519"}, RsaMinBits: 3072})
	if err != nil {
		t.Fatal(err)
	}
	if gw2.HostKeyFingerprints[0] != gw1.HostKeyFingerprints[0] {
		t.Fatalf("host key must be stable: %v vs %v", gw1.HostKeyFingerprints, gw2.HostKeyFingerprints)
	}
}

func TestSSHUserAuthorizedKeysAndMatch(t *testing.T) {
	b, err := New(t.TempDir())
	if err != nil {
		t.Fatal(err)
	}
	ctx := context.Background()
	cell := cellA
	if _, err := b.CellCreate(ctx, ops.CellCreateArgs{Name: cell, Isolation: "standard", Limits: ops.Limits{CPU: 1, MemoryMB: 256, DiskGB: 1}}); err != nil {
		t.Fatal(err)
	}
	b.EnsureSSHGateway(2222)
	svc := svcWeb
	b.WorkloadDeploy(ctx, ops.DeployArgs{Cell: cell, Service: svc, Kind: "website", Runtime: "static"})
	login := "deploy@myshop"
	_, err = b.SSHUserSet(ctx, ops.SSHUserSetArgs{
		Cell: cell, Service: &svc, Login: login, Username: "deploy",
		PublicKeys: []string{fakeTestSSHKey}, Shell: false, Enabled: true,
	})
	if err != nil {
		t.Fatal(err)
	}
	rec := b.SSHUsers()[cell+"/"+login]
	if !strings.Contains(rec.authorized, fakeTestSSHKey) {
		t.Fatalf("authorized_keys: %q", rec.authorized)
	}
	if !strings.Contains(rec.match, `Match User "deploy_at_myshop"`) {
		t.Fatalf("match user: %q", rec.match)
	}
	wantChroot := ops.SSHGatewayChrootPath(fakeSSHChroots, cell, "/srv/project/www")
	if !strings.Contains(rec.match, `ChrootDirectory "`+wantChroot+`"`) {
		t.Fatalf("chroot: %q", rec.match)
	}
	if !strings.Contains(rec.match, "ForceCommand internal-sftp") {
		t.Fatalf("sftp: %q", rec.match)
	}
}

func TestSSHUserShellMatch(t *testing.T) {
	b, _ := New(t.TempDir())
	ctx := context.Background()
	cell := cellA
	_, _ = b.CellCreate(ctx, ops.CellCreateArgs{Name: cell, Isolation: "standard", Limits: ops.Limits{CPU: 1, MemoryMB: 256, DiskGB: 1}})
	b.EnsureSSHGateway(2222)
	_, err := b.SSHUserSet(ctx, ops.SSHUserSetArgs{
		Cell: cell, Login: "user@slug", Username: "user", PublicKeys: []string{fakeTestSSHKey},
		Shell: true, Enabled: true,
	})
	if err != nil {
		t.Fatal(err)
	}
	rec := b.SSHUsers()[cell+"/user@slug"]
	if !strings.Contains(rec.match, "/usr/lib/opennexus/cell-shell") {
		t.Fatalf("shell forcecommand: %q", rec.match)
	}
	if strings.Contains(rec.match, "internal-sftp") {
		t.Fatal("shell user must not force internal-sftp")
	}
}
