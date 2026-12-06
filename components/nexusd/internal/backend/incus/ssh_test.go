package incus

import (
	"context"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

const testSSHKey = "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkDzLZ0RJ3mj06D9iP6WkrHv5l0BAwEYQg8noAa"

const sshForwardPath = "/usr/lib/opennexus/ssh-forward"

const testSSHHash = "$6$saltsalt$abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789./abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUV"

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
	all := strings.Join(flatten(m.execs), " ")
	for _, want := range []string{"openssh-server", "openssh-client", "libnss-extrausers"} {
		if !strings.Contains(all, want) {
			t.Errorf("p-ssh must install %s, execs=%v", want, m.execs)
		}
	}
	if !strings.Contains(string(m.files[sshMockFileKey(sshCellName, sshNsswitch)]), "passwd: files extrausers") {
		t.Error("nsswitch of p-ssh must read the extrausers database")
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

func mustCellIP(t *testing.T, b *Backend, ctx context.Context, cell string) string {
	t.Helper()
	in, err := b.instance(ctx, cell)
	if err != nil || in.Config[keyIP] == "" {
		t.Fatalf("cell ip: %v", err)
	}
	return in.Config[keyIP]
}

func countExec(m *mockIncus, sub string) int {
	n := 0
	for _, l := range m.execLog() {
		if strings.Contains(l, sub) {
			n++
		}
	}
	return n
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
	hash := testSSHHash
	if err := (ops.SSHUserSetArgs{Cell: cellA, Login: "deploy@myshop", Username: "deploy", PublicKeys: []string{testSSHKey}, PasswordHash: &hash, Enabled: true}).Validate(); err == nil || !strings.Contains(err.Error(), "password login is not offered") {
		t.Fatalf("a password hash must be refused: %v", err)
	}
	set, err := b.SSHUserSet(ctx, ops.SSHUserSetArgs{
		Cell: cellA, Login: "deploy@myshop", Username: "deploy", PublicKeys: []string{testSSHKey},
		Shell: false, Enabled: true,
	})
	if err != nil || set.State != "active" || len(set.Fingerprints) != 1 {
		t.Fatalf("user set: %+v %v", set, err)
	}
	// the account exists for sshd (passwd + shadow with the customer's hash) and carries the key
	if got := string(m.files[sshMockFileKey(sshCellName, sshExtraDir+"/passwd")]); !strings.HasPrefix(got, "deploy@myshop:x:20001:20000:") {
		t.Fatalf("passwd: %q", got)
	}
	if got := string(m.files[sshMockFileKey(sshCellName, sshExtraDir+"/shadow")]); !strings.HasPrefix(got, "deploy@myshop:*:") {
		t.Fatalf("shadow: %q", got)
	}
	ak := string(m.files[sshMockFileKey(sshCellName, sshUsersDir+"/deploy@myshop/authorized_keys")])
	if !strings.Contains(ak, testSSHKey) {
		t.Fatalf("authorized_keys: %q", ak)
	}
	cfg := string(m.files[sshMockFileKey(sshCellName, sshdConfig+".new")])
	cellIP := mustCellIP(t, b, ctx, cellA)
	for _, want := range []string{
		"Port 2222", "AllowGroups nexuslogin", "Match User deploy@myshop",
		"ForceCommand " + ops.SSHForwardScript + " sftp " + cellIP + " /srv/project",
		"AuthorizedKeysFile " + sshLib + "/users/%u/authorized_keys", "AllowTcpForwarding no",
		"PasswordAuthentication no", "AuthenticationMethods publickey", "KexAlgorithms mlkem768x25519-sha256,", "RequiredRSASize 3072",
	} {
		if !strings.Contains(cfg, want) {
			t.Errorf("sshd_config of p-ssh lacks %q:\n%s", want, cfg)
		}
	}
	if strings.Contains(cfg, "ChrootDirectory") || strings.Contains(cfg, "PasswordAuthentication yes") {
		t.Errorf("no password auth and no chroot:\n%s", cfg)
	}
	// checked before it replaced the running one, then reloaded with the fixed argv
	for _, want := range []string{"p-ssh /usr/sbin/sshd -t -f " + sshdConfig + ".new", "p-ssh /usr/bin/mv -f -T " + sshdConfig + ".new " + sshdConfig, "p-ssh /usr/bin/systemctl reload ssh"} {
		if !m.saw(want) {
			t.Errorf("missing exec %q in %v", want, m.execLog())
		}
	}
	// the gateway forwards with its own key, the script is installed
	if len(m.files[sshMockFileKey(sshCellName, sshGwKey)]) < 100 || !strings.HasPrefix(string(m.files[sshMockFileKey(sshCellName, sshForwardPath)]), "#!/usr/bin/dash") {
		t.Fatal("gateway key or forwarding script missing in p-ssh")
	}
	if m.fileHdr[sshMockFileKey(sshCellName, sshGwKey)].Get("X-Incus-gid") != "20000" || m.fileHdr[sshMockFileKey(sshCellName, sshGwKey)].Get("X-Incus-mode") != "0640" {
		t.Fatal("the gateway key must be readable for the login accounts only (root:20000, 0640)")
	}
	kh := string(m.files[sshMockFileKey(sshCellName, sshKnownHosts)])
	if !strings.HasPrefix(kh, cellIP+" ssh-ed25519 ") {
		t.Fatalf("known_hosts: %q", kh)
	}
	if _, err := b.SSHUserDelete(ctx, ops.SSHUserDeleteArgs{Cell: cellA, Login: "deploy@myshop"}); err != nil {
		t.Fatal(err)
	}
	if got := string(m.files[sshMockFileKey(sshCellName, sshExtraDir+"/passwd")]); got != "" {
		t.Fatalf("deleted login still in passwd: %q", got)
	}
	if cfg := string(m.files[sshMockFileKey(sshCellName, sshdConfig+".new")]); !strings.Contains(cfg, "DenyUsers *") || strings.Contains(cfg, "Match User") {
		t.Fatalf("no login left: %s", cfg)
	}
	if !m.saw("p-ssh /usr/bin/pkill -KILL -u 20001") {
		t.Fatalf("sessions of the deleted login must end: %v", m.execLog())
	}
	if !m.saw(cellA + " /usr/bin/systemctl disable --now ssh.service") {
		t.Fatal("the cell sshd of a cell without logins must stop")
	}
}

// The internal sshd of the cell: only the cell address, only `project`, only the gateway key from the p-ssh address.
func TestSSHCellSshdIsProvisionedOnce(t *testing.T) {
	m, b, ctx := sshMockBackend(t)
	createCell(t, b, cellA)
	startCell(t, b, ctx, cellA)
	if _, err := b.PlatformCellEnsure(ctx, ops.PlatformCellEnsureArgs{Role: "ssh", Version: "1", Image: dg}); err != nil {
		t.Fatal(err)
	}
	if _, err := b.SSHGatewaySet(ctx, sshGatewayArgs()); err != nil {
		t.Fatal(err)
	}
	set := func() {
		t.Helper()
		if _, err := b.SSHUserSet(ctx, ops.SSHUserSetArgs{Cell: cellA, Login: "deploy@myshop", Username: "deploy", PublicKeys: []string{testSSHKey}, Shell: true, Enabled: true}); err != nil {
			t.Fatal(err)
		}
	}
	set()
	cellIP := mustCellIP(t, b, ctx, cellA)
	cfg := string(m.files[sshMockFileKey(cellA, cellSSHConfig+".new")])
	for _, want := range []string{"ListenAddress " + cellIP, "AllowUsers project", "PasswordAuthentication no", "AuthenticationMethods publickey", "AuthorizedKeysFile " + cellSSHKeys} {
		if !strings.Contains(cfg, want) {
			t.Errorf("cell sshd_config lacks %q:\n%s", want, cfg)
		}
	}
	gwPub := strings.TrimSpace(string(m.files[sshMockFileKey(sshCellName, sshGwPub)]))
	ak := string(m.files[sshMockFileKey(cellA, cellSSHKeys)])
	if want := `restrict,pty,from="` + b.platformIP("ssh") + `" ` + gwPub + "\n"; ak != want {
		t.Fatalf("cell authorized_keys:\n got %q\nwant %q", ak, want)
	}
	if !strings.Contains(strings.Join(flatten(m.execs), " "), "openssh-server") || !m.saw(cellA+" /usr/bin/systemctl restart ssh.service") {
		t.Fatalf("cell sshd not installed/started: %v", m.execLog())
	}
	// a second login of the same cell must not restart the sshd (that would end the other sessions)
	m.files[sshMockFileKey(cellA, cellSSHConfig)] = []byte(cfg) // mv is a no-op in the mock
	m.exec = func(argv []string) (int, string) {                // the package marker exists now, the unit is active
		if argv[0] == "/usr/bin/test" && argv[len(argv)-1] != cellSSHReadyMk {
			return 1, ""
		}
		return 0, ""
	}
	before := countExec(m, cellA+" /usr/bin/systemctl restart ssh.service")
	set()
	if after := countExec(m, cellA+" /usr/bin/systemctl restart ssh.service"); after != before {
		t.Fatalf("unchanged cell sshd was restarted again (%d -> %d)", before, after)
	}
}

func TestSSHUserServiceRootAndSftpOnly(t *testing.T) {
	m, b, ctx := sshMockBackend(t)
	createCell(t, b, cellA)
	startCell(t, b, ctx, cellA)
	m.instances[cellA]["config"].(map[string]string)[svcKey(svcA)] = `{"kind":"website","port":80}`
	if _, err := b.PlatformCellEnsure(ctx, ops.PlatformCellEnsureArgs{Role: "ssh", Version: "1", Image: dg}); err != nil {
		t.Fatal(err)
	}
	_, _ = b.SSHGatewaySet(ctx, sshGatewayArgs())
	svc := svcA
	if _, err := b.SSHUserSet(ctx, ops.SSHUserSetArgs{
		Cell: cellA, Service: &svc, Login: "deploy@myshop", Username: "deploy",
		PublicKeys: []string{testSSHKey}, Shell: false, Enabled: true,
	}); err != nil {
		t.Fatal(err)
	}
	cfg := string(m.files[sshMockFileKey(sshCellName, sshdConfig+".new")])
	if !strings.Contains(cfg, " sftp "+mustCellIP(t, b, ctx, cellA)+" /srv/project/www\n") {
		t.Fatalf("service root: %s", cfg)
	}
	if !strings.Contains(cfg, "Match User deploy@myshop\n  ForceCommand") || strings.Contains(cfg, "PasswordAuthentication yes") {
		t.Fatalf("no password login: %s", cfg)
	}
}

// A disabled login does not exist for sshd; its sessions end.
func TestSSHDisabledLoginIsGone(t *testing.T) {
	m, b, ctx := sshMockBackend(t)
	createCell(t, b, cellA)
	startCell(t, b, ctx, cellA)
	_, _ = b.PlatformCellEnsure(ctx, ops.PlatformCellEnsureArgs{Role: "ssh", Version: "1", Image: dg})
	_, _ = b.SSHGatewaySet(ctx, sshGatewayArgs())
	args := ops.SSHUserSetArgs{Cell: cellA, Login: "deploy@myshop", Username: "deploy", PublicKeys: []string{testSSHKey}, Enabled: true}
	if _, err := b.SSHUserSet(ctx, args); err != nil {
		t.Fatal(err)
	}
	args.Enabled = false
	res, err := b.SSHUserSet(ctx, args)
	if err != nil || res.State != "disabled" {
		t.Fatalf("%+v %v", res, err)
	}
	if got := string(m.files[sshMockFileKey(sshCellName, sshExtraDir+"/passwd")]); got != "" {
		t.Fatalf("disabled login in passwd: %q", got)
	}
	if !m.saw("p-ssh /usr/bin/pkill -KILL -u 20001") {
		t.Fatal("sessions of a disabled login must end")
	}
}

// Host-E2E 2026-11-25: the gateway wrote into directories that did not exist (real Incus: 404) and never reloaded sshd.
// The strict mock refuses a file push into a directory nobody created.
func TestSSHApplyCreatesEveryDirectory(t *testing.T) {
	m, b, ctx := sshMockBackend(t)
	createCell(t, b, cellA)
	startCell(t, b, ctx, cellA)
	if _, err := b.PlatformCellEnsure(ctx, ops.PlatformCellEnsureArgs{Role: "ssh", Version: "1", Image: dg}); err != nil {
		t.Fatal(err)
	}
	m.strictDirs = map[string]bool{sshCellName + "\x00/etc": true} // /etc is part of the image
	if _, err := b.SSHGatewaySet(ctx, sshGatewayArgs()); err != nil {
		t.Fatal(err)
	}
	if _, err := b.SSHUserSet(ctx, ops.SSHUserSetArgs{Cell: cellA, Login: "deploy@myshop", Username: "deploy", PublicKeys: []string{testSSHKey}, Enabled: true}); err != nil {
		t.Fatal(err)
	}
	if !m.saw("p-ssh /usr/bin/systemctl reload ssh") {
		t.Fatal("sshd must be reloaded after the login was written")
	}
}

// An invalid generated sshd configuration must never replace the running one.
func TestSSHInvalidConfigDoesNotReplaceRunning(t *testing.T) {
	m, b, ctx := sshMockBackend(t)
	_, _ = b.PlatformCellEnsure(ctx, ops.PlatformCellEnsureArgs{Role: "ssh", Version: "1", Image: dg})
	m.exec = func(argv []string) (int, string) {
		if argv[0] == "/usr/sbin/sshd" {
			return 255, ""
		}
		if argv[0] == "/usr/bin/test" {
			return 1, ""
		}
		return 0, ""
	}
	if _, err := b.SSHGatewaySet(ctx, sshGatewayArgs()); err == nil {
		t.Fatal("expected an error")
	}
	if m.saw("/usr/bin/mv -f -T") || m.saw("systemctl reload ssh") {
		t.Fatal("a configuration that failed sshd -t was activated")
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
	// the sshd package of a cell creates its host key
	for _, c := range []string{cellA, cellB} {
		m.files[sshMockFileKey(c, cellSSHHostPub)] = []byte(testSSHKey + " root@cell\n")
	}
	return m, b, ctx
}

// sshMockFileKey is the mock incus files map key (tests).
func sshMockFileKey(cell, abs string) string { return cell + "\x00" + abs }
