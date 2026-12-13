// Package stackfetch holds the pure parts of fetching a stack revision from git (ADR-0030 2.2/2.3): the pinned host key of
// github.com, the fixed script that runs in the throw-away fetch instance, the parser of its result file and the readers of the
// archive it produces. nexusd never runs git or ssh itself (module rule N4: no os/exec anywhere); everything in this package is
// text and bytes. The Incus side that creates the instance and moves the files is in internal/backend/incus/stackjob.go.
package stackfetch

import (
	"crypto/sha256"
	"encoding/base64"
	"errors"
	"strings"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Host is the only git host (ADR-0030 2.2; other hosts need their own pin line and a nexusd update).
const Host = "github.com"

// hostKeyBlob is the public Ed25519 host key of github.com as it is written in known_hosts. The fingerprint of GitHub's
// documentation (HostFingerprint) was confirmed against the real host on 2026-12-13 (docs/security/messungen/2026-12-13-compose-spike-lauf3.txt, E).
const hostKeyBlob = "AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl"

// HostFingerprint is the OpenSSH SHA256 fingerprint of the pinned key.
const HostFingerprint = "SHA256:+DiY3wvvV6TuJJhbpZisF/zLDA0zPMSvHdkr4UvCOqU"

// KnownHosts is the content of the known_hosts file in the fetch instance: exactly the one pinned line. No other type, no other host.
func KnownHosts() string { return Host + " ssh-ed25519 " + hostKeyBlob + "\n" }

// CheckPin verifies that the embedded key matches the fingerprint constant (a typo in either would make every fetch fail or,
// worse, pin a different key than the one the operator confirmed).
func CheckPin() error {
	raw, err := base64.StdEncoding.DecodeString(hostKeyBlob)
	if err != nil {
		return err
	}
	sum := sha256.Sum256(raw)
	if got := "SHA256:" + base64.RawStdEncoding.EncodeToString(sum[:]); got != HostFingerprint {
		return errors.New("the pinned github.com host key does not match its fingerprint: " + got)
	}
	return nil
}

// KexList is the key exchange list of the fetch (ADR-0030 2.2): hybrid post-quantum first, curve25519 as the only classical
// fallback because GitHub may still need it. Measured: github.com offers mlkem768x25519-sha256 and sntrup761x25519-sha512.
const KexList = ops.SSHHybridKex + ",curve25519-sha256"

// Limits of a fetch (ADR-0030 4.3).
const (
	DefaultMaxBytes = int64(200) << 20
	MaxBytes        = int64(1) << 30
)

// Canonical form of an approved repository: ssh://git@github.com/<owner>/<repo>.git
const repoPrefix = "ssh://git@" + Host + "/"

// RepoPath returns "<owner>/<repo>.git" of a canonical repository URL, or an error. The result is the only repository text that
// reaches the fetch script, and it is restricted to a safe alphabet.
func RepoPath(repo string) (string, error) {
	p, ok := strings.CutPrefix(repo, repoPrefix)
	if !ok {
		return "", errors.New("the repository is not ssh://git@github.com/<owner>/<repo>.git")
	}
	owner, name, ok := strings.Cut(p, "/")
	if !ok || !strings.HasSuffix(name, ".git") || len(p) > 200 {
		return "", errors.New("the repository is not ssh://git@github.com/<owner>/<repo>.git")
	}
	for _, part := range []string{owner, strings.TrimSuffix(name, ".git")} {
		if part == "" || part == "." || part == ".." || strings.Trim(part, "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789._-") != "" {
			return "", errors.New("the repository name has characters that are not allowed")
		}
	}
	return p, nil
}
