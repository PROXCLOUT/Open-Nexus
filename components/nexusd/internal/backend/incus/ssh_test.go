package incus

import (
	"context"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

const testSSHKey = "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkDzLZ0RJ3mj06D9iP6WkrHv5l0BAwEYQg8noAa"

func sshGatewayArgs() ops.SSHGatewaySetArgs {
	return ops.SSHGatewaySetArgs{
		Enabled: true, Port: 2222, AllowedKeyTypes: []string{"ed25519", "ecdsa", "rsa"}, RsaMinBits: 3072,
		Ftps: ops.SSHFtps{Enabled: false},
	}
}

func TestPlatformSSHProvisioning(t *testing.T) {
	m, b, ctx := sshMockBackend(t)
	if _, err := b.PlatformCellEnsure(ctx, ops.PlatformCellEnsureArgs{Role: "ssh", Version: "1", Image: dg}); err != nil {
		t.Fatal(err)
	}
	in, err := b.instance(ctx, sshCellName)
	if err != nil || in.Config[keyIP] != b.platformIP("ssh") {
		t.Fatalf("ssh ip: %+v err=%v", in.Config, err)
	}
	if !strings.Contains(strings.Join(flatten(m.execs), " "), "openssh-server") {
		t.Errorf("expected openssh install, execs=%v", m.execs)
	}
}

func flatten(x [][]string) []string {
	var o []string
	for _, a := range x {
		o = append(o, a...)
	}
	return o
}

func TestSSHGatewayAndUser(t *testing.T) {
	_, b, ctx := sshMockBackend(t)
	cell := createRunningCell(t, b, ctx)
	if _, err := b.PlatformCellEnsure(ctx, ops.PlatformCellEnsureArgs{Role: "ssh", Version: "1", Image: dg}); err != nil {
		t.Fatal(err)
	}
	gw, err := b.SSHGatewaySet(ctx, sshGatewayArgs())
	if err != nil || len(gw.HostKeyFingerprints) == 0 || gw.Port != 2222 {
		t.Fatalf("gateway: %+v %v", gw, err)
	}
	set, err := b.SSHUserSet(ctx, ops.SSHUserSetArgs{
		Cell: cell, Login: "deploy@myshop", Username: "deploy", PublicKeys: []string{testSSHKey},
		Shell: false, Enabled: true,
	})
	if err != nil || set.State != "active" || len(set.Fingerprints) != 1 {
		t.Fatalf("user set: %+v %v", set, err)
	}
	if _, err := b.SSHUserDelete(ctx, ops.SSHUserDeleteArgs{Cell: cell, Login: "deploy@myshop"}); err != nil {
		t.Fatal(err)
	}
}

func TestSSHUserLoginConflict(t *testing.T) {
	_, b, ctx := sshMockBackend(t)
	createCell(t, b, cellA)
	createCell(t, b, cellB)
	c1, c2 := cellA, cellB
	_, _ = b.CellStart(ctx, ops.CellRef{Name: cellA})
	_, _ = b.CellStart(ctx, ops.CellRef{Name: cellB})
	if _, err := b.PlatformCellEnsure(ctx, ops.PlatformCellEnsureArgs{Role: "ssh", Version: "1", Image: dg}); err != nil {
		t.Fatal(err)
	}
	if _, err := b.SSHGatewaySet(ctx, sshGatewayArgs()); err != nil {
		t.Fatal(err)
	}
	login := "user@slug"
	if _, err := b.SSHUserSet(ctx, ops.SSHUserSetArgs{
		Cell: c1, Login: login, Username: "user", PublicKeys: []string{testSSHKey}, Enabled: true,
	}); err != nil {
		t.Fatal(err)
	}
	if _, err := b.SSHUserSet(ctx, ops.SSHUserSetArgs{
		Cell: c2, Login: login, Username: "user", PublicKeys: []string{testSSHKey}, Enabled: true,
	}); err == nil {
		t.Fatal("expected login conflict")
	} else if oe, ok := err.(*ops.Error); !ok || oe.Code != ops.CodeSshLoginExists {
		t.Fatalf("got %v", err)
	}
}

func sshMockBackend(t *testing.T) (*mockIncus, *Backend, context.Context) {
	t.Helper()
	m, b := newMock(t)
	ctx := context.Background()
	m.exec = func(argv []string) (int, string) {
		if len(argv) > 0 && argv[0] == "/usr/bin/test" {
			return 1, ""
		}
		return 0, ""
	}
	return m, b, ctx
}