package hostexec

import (
	"context"
	"crypto/sha256"
	"crypto/subtle"
	"encoding/hex"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"regexp"
	"strings"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/installer"
)

// ErrVerify marks a release that does not verify: nothing may run.
var ErrVerify = errors.New("release verification failed")

var reSumsLn = regexp.MustCompile(`^([0-9a-f]{64}) [ *](.+)$`)

// VerifyRelease is the one trust decision of installer mode, made twice (nexusd when staging, `nexusd update-run`
// outside the sandbox before it executes anything): the signature of sums against the on-host key (ssh-keygen -Y
// verify, files written into the trusted directory dir), the signed sums list this version's host archive (so an older
// genuine triple cannot be served under a newer version) and install.sh matches its line in the sums.
func VerifyRelease(ctx context.Context, r Runner, dir, pubKey, version string, sums, sig, script []byte) error {
	signers := fmt.Sprintf("%s namespaces=%q %s\n", installer.Signer, installer.Namespace, pubKey)
	for name, body := range map[string][]byte{"allowed_signers": []byte(signers), "SHA256SUMS.sig": sig} {
		if err := os.WriteFile(filepath.Join(dir, name), body, 0o600); err != nil {
			return err
		}
	}
	args := []string{"-Y", "verify", "-f", filepath.Join(dir, "allowed_signers"), "-I", installer.Signer, "-n", installer.Namespace, "-s", filepath.Join(dir, "SHA256SUMS.sig")}
	if _, err := r.Run(ctx, SSHKeygen, args, sums); err != nil {
		return fmt.Errorf("%w: the signature of SHA256SUMS is not valid for the release key of this host", ErrVerify)
	}
	want, asset := "", false
	for _, l := range strings.Split(string(sums), "\n") {
		m := reSumsLn.FindStringSubmatch(strings.TrimRight(l, "\r"))
		if m == nil {
			continue
		}
		switch m[2] {
		case "install.sh":
			if want != "" && want != m[1] {
				return fmt.Errorf("%w: SHA256SUMS lists install.sh twice", ErrVerify)
			}
			want = m[1]
		case installer.HostAsset(version):
			asset = true
		}
	}
	if !asset {
		return fmt.Errorf("%w: the signed SHA256SUMS is not the one of version %s", ErrVerify, version)
	}
	got := sha256.Sum256(script)
	wantRaw, _ := hex.DecodeString(want)
	if len(wantRaw) != sha256.Size || subtle.ConstantTimeCompare(wantRaw, got[:]) != 1 {
		return fmt.Errorf("%w: install.sh does not match the signed SHA256SUMS", ErrVerify)
	}
	return nil
}
