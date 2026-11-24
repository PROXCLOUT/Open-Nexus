package fake

import (
	"context"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

const fakeSSHLlib = "/var/lib/opennexus/ssh"
const fakeSSHChroots = fakeSSHLlib + "/chroots"

type sshUserRec struct {
	args         ops.SSHUserSetArgs
	fprints      []string
	authorized   string
	match        string
	passwordHash string
}

// SSHGatewaySet stores the gateway settings and returns stable host key fingerprints.
func (b *Backend) SSHGatewaySet(_ context.Context, a ops.SSHGatewaySetArgs) (ops.SSHGatewaySetResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if err := b.ensureSSHHostKeysLocked(); err != nil {
		return ops.SSHGatewaySetResult{}, err
	}
	b.sshGateway = &a
	return ops.SSHGatewaySetResult{
		Port:                a.Port,
		HostKeyFingerprints: append([]string(nil), b.sshHostKeys...),
		AppliedAt:           ops.GatewayAppliedAt(b.now()),
	}, nil
}

func (b *Backend) ensureSSHHostKeysLocked() error {
	if len(b.sshHostKeys) > 0 {
		return nil
	}
	_, pubLine, fp, err := ops.EnsureEd25519HostKey("")
	if err != nil {
		return err
	}
	b.sshHostKeys = []string{fp}
	_ = pubLine
	return nil
}

// SSHUserSet records a login mapped to a cell.
func (b *Backend) SSHUserSet(_ context.Context, a ops.SSHUserSetArgs) (ops.SSHUserSetResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if _, err := b.active(a.Cell); err != nil {
		return ops.SSHUserSetResult{}, err
	}
	if b.sshUsers == nil {
		b.sshUsers = map[string]sshUserRec{}
	}
	key := a.Cell + "/" + a.Login
	if gw := b.sshGateway; gw != nil {
		for _, line := range a.PublicKeys {
			if err := ops.ValidatedSSHKey(line, gw.AllowedKeyTypes, gw.RsaMinBits); err != nil {
				return ops.SSHUserSetResult{}, err
			}
		}
	}
	if other := b.loginOnOtherCellLocked(a.Login, a.Cell); other {
		return ops.SSHUserSetResult{}, ops.Errorf(ops.CodeSshLoginExists, "login already mapped to another cell")
	}
	var fps []string
	for _, line := range a.PublicKeys {
		fp, err := ops.SSHKeyFingerprint(line)
		if err != nil {
			return ops.SSHUserSetResult{}, err
		}
		fps = append(fps, fp)
	}
	kind := b.sshServiceKind(a.Cell, a.Service)
	filesRoot := ops.ProjectFilesRoot(a.Service, kind)
	chroot := ops.SSHGatewayChrootPath(fakeSSHChroots, a.Cell, filesRoot)
	match := ops.SSHGatewayUserMatch(a, fakeSSHLlib, chroot)
	ph := ""
	if a.PasswordHash != nil {
		ph = *a.PasswordHash
	}
	b.sshUsers[key] = sshUserRec{
		args: a, fprints: fps,
		authorized: ops.FormatAuthorizedKeys(a.PublicKeys),
		match:      match, passwordHash: ph,
	}
	st := "disabled"
	if a.Enabled {
		st = "active"
	}
	return ops.SSHUserSetResult{Login: a.Login, Fingerprints: fps, State: st}, nil
}

func (b *Backend) loginOnOtherCellLocked(login, cell string) bool {
	for _, v := range b.sshUsers {
		if v.args.Login == login && v.args.Cell != cell {
			return true
		}
	}
	return false
}

func (b *Backend) sshServiceKind(cell string, service *string) string {
	if service == nil {
		return ""
	}
	if b.st.Services == nil {
		return ""
	}
	if svc, ok := b.st.Services[cell][*service]; ok && svc != nil {
		return svc.Kind
	}
	return ""
}

// SSHUserDelete removes a login from the gateway map.
func (b *Backend) SSHUserDelete(_ context.Context, a ops.SSHUserDeleteArgs) (ops.Empty, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if _, err := b.active(a.Cell); err != nil {
		return ops.Empty{}, err
	}
	delete(b.sshUsers, a.Cell+"/"+a.Login)
	return ops.Empty{}, nil
}

// SSHUsers returns configured logins (tests).
func (b *Backend) SSHUsers() map[string]sshUserRec {
	b.mu.Lock()
	defer b.mu.Unlock()
	out := map[string]sshUserRec{}
	for k, v := range b.sshUsers {
		out[k] = v
	}
	return out
}

// SSHGateway returns the last gateway.set args (tests).
func (b *Backend) SSHGateway() *ops.SSHGatewaySetArgs {
	b.mu.Lock()
	defer b.mu.Unlock()
	if b.sshGateway == nil {
		return nil
	}
	g := *b.sshGateway
	return &g
}

// SSHHostKeyFingerprints returns stable gateway host key fingerprints (tests).
func (b *Backend) SSHHostKeyFingerprints() []string {
	b.mu.Lock()
	defer b.mu.Unlock()
	return append([]string(nil), b.sshHostKeys...)
}

// EnsureSSHGateway is a convenience for tests.
func (b *Backend) EnsureSSHGateway(port int) {
	b.mu.Lock()
	defer b.mu.Unlock()
	_ = b.ensureSSHHostKeysLocked()
	b.sshGateway = &ops.SSHGatewaySetArgs{
		Enabled: true, Port: port, AllowedKeyTypes: []string{"ed25519", "ecdsa", "rsa"}, RsaMinBits: 3072,
	}
	_ = time.Now()
}
