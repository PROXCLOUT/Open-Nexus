package incus

import (
	"context"
	_ "embed"
	"encoding/json"
	"fmt"
	"net/url"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// SSH gateway = reverse proxy (ADR-0023). p-ssh authenticates the customer per login (key or password hash from
// the state nexusd pushes) and forwards the session to the sshd INSIDE the target project cell (sshcell.go), so
// shell, SFTP and SCP run in the customer's own cell. p-ssh has no access to customer files.

const (
	sshCellName   = "p-ssh"
	sshReadyMk    = "/var/lib/opennexus/ssh-ready-v2"
	sshLib        = "/var/lib/opennexus/ssh"
	sshHostKeys   = sshLib + "/hostkeys"
	sshUsersDir   = sshLib + "/users"
	sshStateFile  = sshLib + "/state.json"
	sshGatewayCfg = sshLib + "/gateway.json"
	sshKnownHosts = sshLib + "/known_hosts"
	sshGwKey      = sshLib + "/gateway_key"
	sshGwPub      = sshLib + "/gateway_key.pub"
	sshdConfig    = "/etc/ssh/sshd_config"
	sshHostPriv   = sshHostKeys + "/ssh_host_ed25519_key"
	sshHostPub    = sshHostKeys + "/ssh_host_ed25519_key.pub"
	sshExtraDir   = "/var/lib/extrausers"
	sshScriptDir  = "/usr/lib/opennexus"
	sshNsswitch   = "/etc/nsswitch.conf"
)

//go:embed sshforward.sh
var sshForwardScript []byte

// nsswitch of p-ssh: the logins live in the extrausers database (libnss-extrausers), nothing else is needed.
const sshNsswitchBody = "passwd: files extrausers\ngroup: files extrausers\nshadow: files extrausers\ngshadow: files extrausers\n" +
	"hosts: files dns\nnetworks: files\nprotocols: db files\nservices: db files\nethers: db files\nrpc: db files\n"

type sshGatewayState struct {
	ops.SSHGatewaySetArgs
	HostKeyFingerprints []string `json:"hostKeyFingerprints"`
}

// sshState is everything p-ssh knows about logins (one file, written back as a whole).
type sshState struct {
	Accounts []ops.SSHGatewayAccount `json:"accounts"` // all logins, also disabled ones (the uid stays)
	Cells    map[string]sshCellInfo  `json:"cells"`    // cell -> address and host key of its internal sshd
}

type sshCellInfo struct {
	IP      string `json:"ip"`
	HostKey string `json:"hostKey"` // "<type> <base64>" of the cell's sshd
}

func (b *Backend) sshReady(ctx context.Context) error {
	in, err := b.instance(ctx, sshCellName)
	if err != nil || in.Status != "Running" {
		return ops.Errorf(ops.CodeBackend, "the ssh gateway cell is not running: run platform.cell.ensure {role: ssh} first")
	}
	return nil
}

func (b *Backend) sshLoadState(ctx context.Context) (sshState, error) {
	st := sshState{Cells: map[string]sshCellInfo{}}
	raw, err := b.readFile(ctx, sshCellName, sshStateFile)
	if err != nil || len(raw) == 0 {
		return st, nil // first use
	}
	if err := json.Unmarshal(raw, &st); err != nil {
		return st, ops.Errorf(ops.CodeBackend, "ssh gateway state is unreadable: %v", err)
	}
	if st.Cells == nil {
		st.Cells = map[string]sshCellInfo{}
	}
	return st, nil
}

func (b *Backend) sshLoadGateway(ctx context.Context) (sshGatewayState, bool) {
	var gw sshGatewayState
	raw, err := b.readFile(ctx, sshCellName, sshGatewayCfg)
	if err != nil || len(raw) == 0 || json.Unmarshal(raw, &gw) != nil {
		return gw, false
	}
	return gw, true
}

// SSHGatewaySet writes the gateway configuration into p-ssh, applies it (sshd -t, reload) and returns the host key fingerprints.
func (b *Backend) SSHGatewaySet(ctx context.Context, a ops.SSHGatewaySetArgs) (ops.SSHGatewaySetResult, error) {
	if err := b.sshReady(ctx); err != nil {
		return ops.SSHGatewaySetResult{}, err
	}
	b.sshMu.Lock()
	defer b.sshMu.Unlock()
	if _, err := b.run(ctx, sshCellName, []string{"/usr/bin/mkdir", "-p", sshLib, sshHostKeys, sshUsersDir}, execOpts{}); err != nil {
		return ops.SSHGatewaySetResult{}, err
	}
	keys, err := b.ensureSSHHostKeys(ctx)
	if err != nil {
		return ops.SSHGatewaySetResult{}, err
	}
	if _, err := b.ensureGatewayKey(ctx); err != nil {
		return ops.SSHGatewaySetResult{}, err
	}
	raw, _ := json.Marshal(sshGatewayState{SSHGatewaySetArgs: a, HostKeyFingerprints: keys})
	if err := b.putFile(ctx, sshCellName, sshGatewayCfg, raw, "0644", 0, 0); err != nil {
		return ops.SSHGatewaySetResult{}, err
	}
	st, err := b.sshLoadState(ctx)
	if err != nil {
		return ops.SSHGatewaySetResult{}, err
	}
	if err := b.sshApply(ctx, st); err != nil {
		return ops.SSHGatewaySetResult{}, err
	}
	if a.Ftps.Enabled {
		port := a.Ftps.Port
		if port == 0 {
			port = 990
		}
		note := fmt.Sprintf("# FTPS legacy port %d (TLS only, no cleartext FTP)\n", port)
		if err := b.putFile(ctx, sshCellName, sshLib+"/ftps.note", []byte(note), "0644", 0, 0); err != nil {
			return ops.SSHGatewaySetResult{}, err
		}
	}
	return ops.SSHGatewaySetResult{Port: a.Port, HostKeyFingerprints: keys, AppliedAt: ops.GatewayAppliedAt(time.Now())}, nil
}

func (b *Backend) ensureSSHHostKeys(ctx context.Context) ([]string, error) {
	pub, err := b.ensureKeypair(ctx, sshHostPriv, sshHostPub, "0600", 0)
	if err != nil {
		return nil, err
	}
	fp, err := ops.SSHKeyFingerprint(pub)
	if err != nil {
		return nil, err
	}
	return []string{fp}, nil
}

// ensureGatewayKey creates the one keypair of the node that p-ssh uses towards the cell sshds (once; the private
// half stays in p-ssh, group-readable for the login accounts, which can run nothing but the forwarding script).
func (b *Backend) ensureGatewayKey(ctx context.Context) (string, error) {
	return b.ensureKeypair(ctx, sshGwKey, sshGwPub, "0640", ops.SSHGatewayUIDBase)
}

func (b *Backend) ensureKeypair(ctx context.Context, privPath, pubPath, privMode string, gid int) (string, error) {
	var existing string
	if pub, err := b.readFile(ctx, sshCellName, pubPath); err == nil && len(pub) > 0 {
		existing = string(pub)
	}
	privPEM, pubLine, _, err := ops.EnsureEd25519HostKey(existing)
	if err != nil {
		return "", err
	}
	if privPEM != nil {
		if err := b.putFile(ctx, sshCellName, privPath, privPEM, privMode, 0, gid); err != nil {
			return "", err
		}
		if err := b.putFile(ctx, sshCellName, pubPath, []byte(pubLine+"\n"), "0644", 0, 0); err != nil {
			return "", err
		}
	}
	return pubLine, nil
}

// SSHUserSet maps a login to a project cell: the account in p-ssh, the key/password, and (first login of the cell)
// the internal sshd in the cell.
func (b *Backend) SSHUserSet(ctx context.Context, a ops.SSHUserSetArgs) (ops.SSHUserSetResult, error) {
	in, err := b.activeCell(ctx, a.Cell)
	if err != nil {
		return ops.SSHUserSetResult{}, err
	}
	if err := b.sshReady(ctx); err != nil {
		return ops.SSHUserSetResult{}, err
	}
	b.sshMu.Lock()
	defer b.sshMu.Unlock()
	gw, haveGw := b.sshLoadGateway(ctx)
	if haveGw {
		for _, line := range a.PublicKeys {
			if err := ops.ValidatedSSHKey(line, gw.AllowedKeyTypes, gw.RsaMinBits); err != nil {
				return ops.SSHUserSetResult{}, err
			}
		}
	}
	st, err := b.sshLoadState(ctx)
	if err != nil {
		return ops.SSHUserSetResult{}, err
	}
	for _, acc := range st.Accounts {
		if acc.Login == a.Login && acc.Cell != a.Cell {
			return ops.SSHUserSetResult{}, ops.Errorf(ops.CodeSshLoginExists, "login already mapped to another cell")
		}
	}
	var fps []string
	for _, line := range a.PublicKeys {
		fp, err := ops.SSHKeyFingerprint(line)
		if err != nil {
			return ops.SSHUserSetResult{}, err
		}
		fps = append(fps, fp)
	}
	if _, err := b.run(ctx, sshCellName, []string{"/usr/bin/mkdir", "-p", sshLib, sshUsersDir}, execOpts{}); err != nil {
		return ops.SSHUserSetResult{}, err
	}
	kind := ""
	if a.Service != nil {
		if m, ok := b.meta(in, *a.Service); ok {
			if m.Image != nil || m.Stack != nil {
				return ops.SSHUserSetResult{}, ops.Errorf(ops.CodeOpInvalid, "service '%s' is a container service: no ssh access", *a.Service)
			}
			kind = m.Kind
		}
	}
	cellIP := in.Config[keyIP]
	if a.Enabled {
		gwPub, err := b.ensureGatewayKey(ctx)
		if err != nil {
			return ops.SSHUserSetResult{}, err
		}
		hostKey, err := b.ensureCellSSHD(ctx, a.Cell, cellIP, gwPub)
		if err != nil {
			return ops.SSHUserSetResult{}, err
		}
		st.Cells[a.Cell] = sshCellInfo{IP: cellIP, HostKey: hostKey}
	}
	acc := ops.SSHGatewayAccount{
		SSHUserSetArgs: a, Local: ops.SSHLoginLocalUser(a.Login), CellIP: cellIP,
		Root: ops.ProjectFilesRoot(a.Service, kind), Fingerprints: fps,
	}
	acc.UID = sshNextUID(st.Accounts, a.Login)
	replaced := false
	for i := range st.Accounts {
		if st.Accounts[i].Login == a.Login {
			st.Accounts[i], replaced = acc, true
		}
	}
	if !replaced {
		st.Accounts = append(st.Accounts, acc)
	}
	if err := b.sshSave(ctx, st); err != nil {
		return ops.SSHUserSetResult{}, err
	}
	if err := b.sshApply(ctx, st); err != nil {
		return ops.SSHUserSetResult{}, err
	}
	state := "disabled"
	if a.Enabled {
		state = "active"
	} else {
		b.sshKillSessions(ctx, acc.UID)
		b.sshCellIdle(ctx, st, a.Cell)
	}
	return ops.SSHUserSetResult{Login: a.Login, Fingerprints: fps, State: state}, nil
}

// sshNextUID keeps the uid of a known login and gives a new one the lowest free number at or above the base.
func sshNextUID(accts []ops.SSHGatewayAccount, login string) int {
	used := map[int]bool{}
	for _, a := range accts {
		if a.Login == login {
			return a.UID
		}
		used[a.UID] = true
	}
	uid := ops.SSHGatewayUIDBase + 1
	for used[uid] {
		uid++
	}
	return uid
}

// SSHUserDelete removes a login from the gateway and ends its sessions.
func (b *Backend) SSHUserDelete(ctx context.Context, a ops.SSHUserDeleteArgs) (ops.Empty, error) {
	if _, err := b.activeCell(ctx, a.Cell); err != nil {
		return ops.Empty{}, err
	}
	if err := b.sshReady(ctx); err != nil {
		return ops.Empty{}, err
	}
	b.sshMu.Lock()
	defer b.sshMu.Unlock()
	st, err := b.sshLoadState(ctx)
	if err != nil {
		return ops.Empty{}, err
	}
	var keep []ops.SSHGatewayAccount
	var gone *ops.SSHGatewayAccount
	for i := range st.Accounts {
		if st.Accounts[i].Login == a.Login {
			gone = &st.Accounts[i]
			continue
		}
		keep = append(keep, st.Accounts[i])
	}
	if gone == nil {
		return ops.Empty{}, nil
	}
	st.Accounts = keep
	uid, local := gone.UID, gone.Local
	if err := b.sshSave(ctx, st); err != nil {
		return ops.Empty{}, err
	}
	_ = b.deleteFile(ctx, sshCellName, sshUsersDir+"/"+local+"/authorized_keys")
	if err := b.sshApply(ctx, st); err != nil {
		return ops.Empty{}, err
	}
	b.sshKillSessions(ctx, uid)
	b.sshCellIdle(ctx, st, a.Cell)
	return ops.Empty{}, nil
}

// sshKillSessions ends the processes of a login in p-ssh (numeric uid: the account is already gone from the database).
func (b *Backend) sshKillSessions(ctx context.Context, uid int) {
	_, _ = b.exec(ctx, sshCellName, []string{"/usr/bin/pkill", "-KILL", "-u", strconv.Itoa(uid)}, execOpts{})
}

func (b *Backend) sshSave(ctx context.Context, st sshState) error {
	raw, _ := json.Marshal(st)
	return b.putFile(ctx, sshCellName, sshStateFile, raw, "0600", 0, 0)
}

// sshApply renders everything p-ssh needs from the typed state and makes sshd take it over: extrausers database,
// authorized_keys per login, known_hosts of the cell sshds, forwarding script, sshd_config (checked with sshd -t before
// it replaces the running one), reload. Without a gateway configuration yet it does nothing (ssh.gateway.set applies).
func (b *Backend) sshApply(ctx context.Context, st sshState) error {
	gw, ok := b.sshLoadGateway(ctx)
	if !ok {
		return nil
	}
	var active []ops.SSHGatewayAccount
	for _, a := range st.Accounts {
		if a.Enabled {
			active = append(active, a)
		}
	}
	sort.Slice(active, func(i, j int) bool { return active[i].UID < active[j].UID })
	dirs := []string{sshLib, sshUsersDir, sshExtraDir, sshScriptDir, "/etc/ssh"}
	for _, a := range active {
		dirs = append(dirs, sshUsersDir+"/"+a.Local)
	}
	if _, err := b.run(ctx, sshCellName, append([]string{"/usr/bin/mkdir", "-p"}, dirs...), execOpts{}); err != nil {
		return err
	}
	var hosts strings.Builder
	cells := make([]string, 0, len(st.Cells))
	for c := range st.Cells {
		cells = append(cells, c)
	}
	sort.Strings(cells)
	for _, c := range cells {
		if f := strings.Fields(st.Cells[c].HostKey); len(f) >= 2 && st.Cells[c].IP != "" {
			fmt.Fprintf(&hosts, "%s %s %s\n", st.Cells[c].IP, f[0], f[1])
		}
	}
	files := []struct {
		path, mode string
		data       []byte
	}{
		{sshExtraDir + "/passwd", "0644", []byte(ops.SSHAccountPasswd(active))},
		{sshExtraDir + "/group", "0644", []byte(ops.SSHAccountGroup())},
		// also here, not only at provisioning: a p-ssh provisioned before the group lookup was added keeps its old nsswitch.conf,
		// and sshd's `AllowGroups nexuslogin` then never finds the group (Host-E2E 2026-11-25: every login refused)
		{sshNsswitch, "0644", []byte(sshNsswitchBody)},
		{sshExtraDir + "/shadow", "0600", []byte(ops.SSHAccountShadow(active))},
		{sshKnownHosts, "0644", []byte(hosts.String())},
		{sshScriptDir + "/ssh-forward", "0755", sshForwardScript},
	}
	for _, f := range files {
		if err := b.putFile(ctx, sshCellName, f.path, f.data, f.mode, 0, 0); err != nil {
			return err
		}
	}
	for _, a := range active {
		if len(a.PublicKeys) == 0 {
			_ = b.deleteFile(ctx, sshCellName, sshUsersDir+"/"+a.Local+"/authorized_keys")
			continue
		}
		if err := b.putFile(ctx, sshCellName, sshUsersDir+"/"+a.Local+"/authorized_keys", []byte(ops.FormatAuthorizedKeys(a.PublicKeys)), "0644", 0, 0); err != nil {
			return err
		}
	}
	if !gw.Enabled {
		_, _ = b.exec(ctx, sshCellName, []string{"/usr/bin/systemctl", "stop", "ssh"}, execOpts{})
		return nil
	}
	cfg := ops.SSHGatewayDConfig(gw.SSHGatewaySetArgs, sshLib, sshHostPriv, active)
	if err := b.putFile(ctx, sshCellName, sshdConfig+".new", []byte(cfg), "0644", 0, 0); err != nil {
		return err
	}
	if _, err := b.run(ctx, sshCellName, []string{"/usr/sbin/sshd", "-t", "-f", sshdConfig + ".new"}, execOpts{}); err != nil {
		return ops.Errorf(ops.CodeBackend, "the generated sshd configuration of the gateway is invalid: %v", err)
	}
	if _, err := b.run(ctx, sshCellName, []string{"/usr/bin/mv", "-f", "-T", sshdConfig + ".new", sshdConfig}, execOpts{}); err != nil {
		return err
	}
	if _, err := b.run(ctx, sshCellName, []string{"/usr/bin/systemctl", "reload", "ssh"}, execOpts{}); err != nil {
		// not running (first start, or stopped while the gateway was off): start it
		if _, err2 := b.run(ctx, sshCellName, []string{"/usr/bin/systemctl", "restart", "ssh"}, execOpts{}); err2 != nil {
			return err2
		}
	}
	return nil
}

func (b *Backend) deleteFile(ctx context.Context, cell, abs string) error {
	_, err := b.run(ctx, cell, []string{"/usr/bin/rm", "-f", abs}, execOpts{})
	return err
}

func (b *Backend) activeCell(ctx context.Context, name string) (instance, error) {
	in, err := b.instance(ctx, name)
	if err != nil {
		return in, err
	}
	if in.Config[keyRole] != "" {
		return in, ops.Errorf(ops.CodeCellNotFound, "cell %s is a platform cell", name)
	}
	if in.Status != "Running" {
		return in, ops.Errorf(ops.CodeBackend, "cell %s is not running", name)
	}
	return in, nil
}

func (b *Backend) readFile(ctx context.Context, cell, abs string) ([]byte, error) {
	p := "/1.0/instances/" + url.PathEscape(cell) + "/files?path=" + url.QueryEscape(abs)
	return b.getRaw(ctx, p, 1<<20)
}

// provisionSSH installs OpenSSH in p-ssh once (apt inside the cell): server, client (the forwarding script), the
// extrausers database for the logins.
func (b *Backend) provisionSSH(ctx context.Context) error {
	if r, err := b.exec(ctx, sshCellName, []string{"/usr/bin/test", "-f", sshReadyMk}, execOpts{}); err == nil && r.Code == 0 {
		return nil
	}
	if err := b.waitNetwork(ctx, sshCellName); err != nil {
		return err
	}
	env := execOpts{Env: map[string]string{"DEBIAN_FRONTEND": "noninteractive"}}
	for _, argv := range [][]string{
		{"/usr/bin/apt-get", "-o", "DPkg::Lock::Timeout=300", "update", "-q"},
		{"/usr/bin/apt-get", "-o", "DPkg::Lock::Timeout=300", "install", "-y", "-q", "--no-install-recommends", "openssh-server", "openssh-sftp-server", "openssh-client", "libnss-extrausers", "procps"},
		{"/usr/bin/mkdir", "-p", sshHostKeys, sshUsersDir, sshExtraDir, sshScriptDir},
	} {
		if _, err := b.run(ctx, sshCellName, argv, env); err != nil {
			return err
		}
	}
	if err := b.putFile(ctx, sshCellName, sshNsswitch, []byte(sshNsswitchBody), "0644", 0, 0); err != nil {
		return err
	}
	if err := b.putFile(ctx, sshCellName, sshScriptDir+"/ssh-forward", sshForwardScript, "0755", 0, 0); err != nil {
		return err
	}
	// Debian may start sshd through ssh.socket, which would ignore the Port of our configuration
	_, _ = b.exec(ctx, sshCellName, []string{"/usr/bin/systemctl", "disable", "--now", "ssh.socket"}, execOpts{})
	if _, err := b.run(ctx, sshCellName, []string{"/usr/bin/systemctl", "enable", "ssh"}, execOpts{}); err != nil {
		return err
	}
	_, err := b.run(ctx, sshCellName, []string{"/usr/bin/touch", sshReadyMk}, execOpts{})
	return err
}
