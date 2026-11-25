package incus

import (
	"context"
	"path"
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

func startCell(t *testing.T, b *Backend, ctx context.Context, name string) {
	t.Helper()
	if _, err := b.CellStart(ctx, ops.CellRef{Name: name}); err != nil {
		t.Fatal(err)
	}
}

func TestSSHGatewayHostKeyFingerprint(t *testing.T) {
	m, b, ctx := sshMockBackend(t)
	if _, err := b.PlatformCellEnsure(ctx, ops.PlatformCellEnsureArgs{Role: "ssh", Version: "1", Image: dg}); err != nil {
		t.Fatal(err)
	}
	gw1, err := b.SSHGatewaySet(ctx, sshGatewayArgs())
	if err != nil {
		t.Fatal(err)
	}
	pub := strings.TrimSpace(string(m.files[sshMockFileKey(sshCellName, sshHostPub)]))
	fp, err := ops.SSHKeyFingerprint(pub)
	if err != nil || fp != gw1.HostKeyFingerprints[0] {
		t.Fatalf("fingerprint mismatch: gw=%v pub=%q fp=%q", gw1.HostKeyFingerprints, pub, fp)
	}
	if len(m.files[sshMockFileKey(sshCellName, sshHostPriv)]) < 100 {
		t.Fatal("expected real host private key bytes")
	}
	gw2, err := b.SSHGatewaySet(ctx, sshGatewayArgs())
	if err != nil || gw2.HostKeyFingerprints[0] != gw1.HostKeyFingerprints[0] {
		t.Fatalf("host keys must persist: %v %v", gw1, gw2)
	}
}

func TestSSHGatewayAndUser(t *testing.T) {
	m, b, ctx := sshMockBackend(t)
	createCell(t, b, cellA)
	startCell(t, b, ctx, cellA)
	if _, err := b.PlatformCellEnsure(ctx, ops.PlatformCellEnsureArgs{Role: "ssh", Version: "1", Image: dg}); err != nil {
		t.Fatal(err)
	}
	gw, err := b.SSHGatewaySet(ctx, sshGatewayArgs())
	if err != nil || len(gw.HostKeyFingerprints) == 0 || gw.Port != 2222 {
		t.Fatalf("gateway: %+v %v", gw, err)
	}
	set, err := b.SSHUserSet(ctx, ops.SSHUserSetArgs{
		Cell: cellA, Login: "deploy@myshop", Username: "deploy", PublicKeys: []string{testSSHKey},
		Shell: false, Enabled: true,
	})
	if err != nil || set.State != "active" || len(set.Fingerprints) != 1 {
		t.Fatalf("user set: %+v %v", set, err)
	}
	ak := string(m.files[sshMockFileKey(sshCellName, ops.SSHUserAuthDir(sshLib, "deploy@myshop")+"/authorized_keys")])
	if !strings.Contains(ak, testSSHKey) {
		t.Fatalf("authorized_keys: %q", ak)
	}
	match := string(m.files[sshMockFileKey(sshCellName, sshUserMatchFile("deploy@myshop"))])
	if !strings.Contains(match, `Match User "deploy_at_myshop"`) || !strings.Contains(match, "internal-sftp") {
		t.Fatalf("sshd match: %q", match)
	}
	wantChroot := ops.SSHGatewayChrootPath(sshChroots, cellA, "/srv/project")
	if !strings.Contains(match, wantChroot) {
		t.Fatalf("chroot path: %q", match)
	}
	if _, err := b.SSHUserDelete(ctx, ops.SSHUserDeleteArgs{Cell: cellA, Login: "deploy@myshop"}); err != nil {
		t.Fatal(err)
	}
}

func TestSSHUserChrootWithService(t *testing.T) {
	m, b, ctx := sshMockBackend(t)
	createCell(t, b, cellA)
	startCell(t, b, ctx, cellA)
	m.instances[cellA]["config"].(map[string]string)[svcKey(svcA)] = `{"kind":"website","port":80}`
	if _, err := b.PlatformCellEnsure(ctx, ops.PlatformCellEnsureArgs{Role: "ssh", Version: "1", Image: dg}); err != nil {
		t.Fatal(err)
	}
	_, _ = b.SSHGatewaySet(ctx, sshGatewayArgs())
	svc := svcA
	_, err := b.SSHUserSet(ctx, ops.SSHUserSetArgs{
		Cell: cellA, Service: &svc, Login: "deploy@myshop", Username: "deploy",
		PublicKeys: []string{testSSHKey}, Shell: false, Enabled: true,
	})
	if err != nil {
		t.Fatal(err)
	}
	match := string(m.files[sshMockFileKey(sshCellName, sshUserMatchFile("deploy@myshop"))])
	want := ops.SSHGatewayChrootPath(sshChroots, cellA, "/srv/project/www")
	if !strings.Contains(match, want) {
		t.Fatalf("service chroot: got %q want %q", match, want)
	}
}

func TestSSHUserLoginConflict(t *testing.T) {
	_, b, ctx := sshMockBackend(t)
	createCell(t, b, cellA)
	createCell(t, b, cellB)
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
		Cell: cellA, Login: login, Username: "user", PublicKeys: []string{testSSHKey}, Enabled: true,
	}); err != nil {
		t.Fatal(err)
	}
	if _, err := b.SSHUserSet(ctx, ops.SSHUserSetArgs{
		Cell: cellB, Login: login, Username: "user", PublicKeys: []string{testSSHKey}, Enabled: true,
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

// Real Incus: the per-login auth directory does not exist, the file push answers 404 (Host-E2E 2026-11-25).
func TestSSHUserSetCreatesAuthDir(t *testing.T) {
	m, b, ctx := sshMockBackend(t)
	createCell(t, b, cellA)
	startCell(t, b, ctx, cellA)
	if _, err := b.PlatformCellEnsure(ctx, ops.PlatformCellEnsureArgs{Role: "ssh", Version: "1", Image: dg}); err != nil {
		t.Fatal(err)
	}
	if _, err := b.SSHGatewaySet(ctx, sshGatewayArgs()); err != nil {
		t.Fatal(err)
	}
	login := "deploy@myshop"
	m.strictDirs = map[string]bool{
		sshCellName + "\x00" + path.Dir(sshUserStateFile(login)): true,
		sshCellName + "\x00" + path.Dir(sshUserMatchFile(login)): true,
	}
	if _, err := b.SSHUserSet(ctx, ops.SSHUserSetArgs{Cell: cellA, Login: login, Username: "deploy", PublicKeys: []string{testSSHKey}, Enabled: true}); err != nil {
		t.Fatal(err)
	}
}
