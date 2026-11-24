package fake

import (
	"context"
	"crypto/sha256"
	"encoding/base64"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

type sshUserRec struct {
	args    ops.SSHUserSetArgs
	fprints []string
}

// SSHGatewaySet stores the gateway settings and returns stable host key fingerprints.
func (b *Backend) SSHGatewaySet(_ context.Context, a ops.SSHGatewaySetArgs) (ops.SSHGatewaySetResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if b.sshHostKeys == nil {
		b.sshHostKeys = stableSSHHostKeys()
	}
	b.sshGateway = &a
	return ops.SSHGatewaySetResult{
		Port:                a.Port,
		HostKeyFingerprints: append([]string(nil), b.sshHostKeys...),
		AppliedAt:           ops.GatewayAppliedAt(b.now()),
	}, nil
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
	var fps []string
	for _, line := range a.PublicKeys {
		fp, err := ops.SSHKeyFingerprint(line)
		if err != nil {
			return ops.SSHUserSetResult{}, err
		}
		fps = append(fps, fp)
	}
	b.sshUsers[key] = sshUserRec{args: a, fprints: fps}
	st := "disabled"
	if a.Enabled {
		st = "active"
	}
	return ops.SSHUserSetResult{Login: a.Login, Fingerprints: fps, State: st}, nil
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

func stableSSHHostKeys() []string {
	sum := sha256.Sum256([]byte("opennexus-fake-ssh-hostkey-v1"))
	return []string{"SHA256:" + strings.TrimRight(base64.StdEncoding.EncodeToString(sum[:]), "=")}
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

// EnsureSSHGateway is a convenience for tests.
func (b *Backend) EnsureSSHGateway(port int) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if b.sshHostKeys == nil {
		b.sshHostKeys = stableSSHHostKeys()
	}
	b.sshGateway = &ops.SSHGatewaySetArgs{
		Enabled: true, Port: port, AllowedKeyTypes: []string{"ed25519", "ecdsa", "rsa"}, RsaMinBits: 3072,
	}
	_ = time.Now()
}