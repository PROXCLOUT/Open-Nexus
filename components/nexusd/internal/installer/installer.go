// Package installer is the data side of system.update.apply on a Debian host that scripts/install.sh installed
// ("installer mode"): the root-owned install record scripts/host-setup.sh writes, the version rules, the one argument
// vector the verified install.sh is run with, and the status file of the last run. It starts nothing and downloads
// nothing; backend/incus drives it and hostexec runs it (the only exec path).
package installer

import (
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"regexp"
	"runtime"
	"strconv"
	"strings"
	"syscall"
	"time"
)

// Fixed locations (scripts/host-setup.sh writes ConfPath and PubKeyPath; scripts/install.sh owns InstallRoot).
const (
	ConfPath    = "/etc/opennexus/install.conf"
	PubKeyPath  = "/etc/opennexus/release.pub"
	CurrentLink = "/opt/opennexus-os/current"
	// UpdateRoot is the work directory (inside nexusd's writable state directory): <UpdateRoot>/<version>/ holds the
	// verified install.sh, <UpdateRoot>/status.json the last run.
	UpdateRoot = "/var/lib/opennexus/nexusd/update"
	// NexusdBin is the binary the transient unit starts (`nexusd update-run <version>`), see scripts/host-setup.sh.
	NexusdBin = "/usr/local/libexec/opennexus/nexusd"
	// RunRoot is the RuntimeDirectory (0700 root) of the transient unit: the only place the verified install.sh is
	// executed from; nexusd's sandbox cannot write there. LockPath serialises update runs (flock, root-only /run).
	RunRoot  = "/run/opennexus-update"
	LockPath = "/run/opennexus-update.lock"

	// Signer and Namespace are the ssh-keygen -Y verify parameters of scripts/install.sh.
	Signer    = "release@opennexus"
	Namespace = "opennexus-release"
	// UnitName is the one fixed transient unit (opennexus-update.service): systemd refuses a second systemd-run with
	// the same name while one is active, which is the mutual exclusion; it also keeps RuntimeDirectory/StateDirectory
	// from being removed under a running unit by a second one stopping.
	UnitName = "opennexus-update"
	// StatusRoot is the StateDirectory (root:root 0755) of the unit: update-run writes its result (status.json) only
	// there. nexusd can read but not write it (outside its ReadWritePaths /var/lib/opennexus, /run/nexusd, cloudflared).
	StatusRoot = "/var/lib/opennexus-update"
)

// Exported patterns: hostexec validates the same shapes again (every layer holds alone).
var (
	ReVersion      = regexp.MustCompile(`^(0|[1-9][0-9]{0,3})\.(0|[1-9][0-9]{0,3})\.(0|[1-9][0-9]{0,3})$`)
	ReDomain       = regexp.MustCompile(`^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$`)
	ReListen       = regexp.MustCompile(`^[A-Za-z0-9.:\[\]-]{1,100}:[0-9]{1,5}$`)
	ReOrigin       = regexp.MustCompile(`^https://[a-z0-9.-]*[a-z][a-z0-9.-]*(:[0-9]{1,5})?$`)
	ReReleaseBase  = regexp.MustCompile(`^https://github\.com/[A-Za-z0-9._-]{1,100}/[A-Za-z0-9._-]{1,100}/releases/download$`)
	rePanelPort    = regexp.MustCompile(`^[0-9]{4,5}$`)
	reLongestLine  = 512
	errBadConf     = errors.New("install record invalid")
	errUnknownConf = errors.New("install record: unknown key")
)

// Conf is the install record: what scripts/install.sh was run with, minus everything secret (no tunnel token path, no
// e-mail: both are only used on the first install, an update keeps the existing settings).
type Conf struct {
	Domain         string
	Ingress        string // tunnel | direct
	PanelPort      string // direct only
	ApprovalListen string
	ApprovalOrigin string
	AllowHostShell bool
	ReleaseBase    string // https://github.com/<org>/<repo>/releases/download
}

// ParseConf parses and validates KEY=VALUE lines (# comments and empty lines allowed). It never evaluates anything.
func ParseConf(data []byte) (Conf, error) {
	var c Conf
	seen := map[string]bool{}
	for _, line := range strings.Split(string(data), "\n") {
		line = strings.TrimSpace(line)
		if line == "" || strings.HasPrefix(line, "#") {
			continue
		}
		if len(line) > reLongestLine {
			return Conf{}, errBadConf
		}
		k, v, ok := strings.Cut(line, "=")
		if !ok || seen[k] {
			return Conf{}, errBadConf
		}
		seen[k] = true
		switch k {
		case "DOMAIN":
			c.Domain = v
		case "INGRESS":
			c.Ingress = v
		case "PANEL_PORT":
			c.PanelPort = v
		case "APPROVAL_LISTEN":
			c.ApprovalListen = v
		case "APPROVAL_ORIGIN":
			c.ApprovalOrigin = v
		case "ALLOW_HOST_SHELL":
			switch v {
			case "0":
			case "1":
				c.AllowHostShell = true
			default:
				return Conf{}, errBadConf
			}
		case "RELEASE_BASE":
			c.ReleaseBase = v
		default:
			return Conf{}, fmt.Errorf("%w: %.20q", errUnknownConf, k)
		}
	}
	return c, c.Validate()
}

// Validate checks every value; the same rules scripts/install.sh applies to its options.
func (c Conf) Validate() error {
	switch {
	case !ReDomain.MatchString(c.Domain) || len(c.Domain) > 253:
		return fmt.Errorf("%w: DOMAIN", errBadConf)
	case c.Ingress != "tunnel" && c.Ingress != "direct":
		return fmt.Errorf("%w: INGRESS", errBadConf)
	case c.Ingress == "direct" && !validPort(c.PanelPort):
		return fmt.Errorf("%w: PANEL_PORT", errBadConf)
	case c.Ingress == "tunnel" && c.PanelPort != "":
		return fmt.Errorf("%w: PANEL_PORT needs direct", errBadConf)
	case (c.ApprovalListen == "") != (c.ApprovalOrigin == ""):
		return fmt.Errorf("%w: APPROVAL_*", errBadConf)
	case c.ApprovalListen != "" && (!ReListen.MatchString(c.ApprovalListen) || !ReOrigin.MatchString(c.ApprovalOrigin)):
		return fmt.Errorf("%w: APPROVAL_*", errBadConf)
	case c.AllowHostShell && c.ApprovalListen == "":
		return fmt.Errorf("%w: ALLOW_HOST_SHELL needs the approval page", errBadConf)
	case !ReReleaseBase.MatchString(c.ReleaseBase) || strings.Contains(c.ReleaseBase, ".."):
		return fmt.Errorf("%w: RELEASE_BASE", errBadConf)
	}
	return nil
}

func validPort(p string) bool {
	if !rePanelPort.MatchString(p) {
		return false
	}
	n, _ := strconv.Atoi(p)
	return n >= 1024 && n <= 65535
}

// Args is the one argument vector install.sh is run with: the recorded options plus the pinned version. No shell, no
// request value other than the validated version.
func (c Conf) Args(version string) []string {
	a := []string{"--domain", c.Domain, "--ingress", c.Ingress}
	if c.Ingress == "direct" {
		a = append(a, "--panel-port", c.PanelPort)
	}
	if c.ApprovalListen != "" {
		a = append(a, "--approval-listen", c.ApprovalListen, "--approval-origin", c.ApprovalOrigin)
	}
	if c.AllowHostShell {
		a = append(a, "--allow-host-shell")
	}
	return append(a, "--version", version, "--yes", "--lang", "en")
}

// ReleaseURL is the download directory of one version: <base>/v<version>.
func (c Conf) ReleaseURL(version string) string { return c.ReleaseBase + "/v" + version }

// Compare compares two n.n.n versions (-1, 0, 1). Both must have passed ReVersion.
func Compare(a, b string) int {
	pa, pb := strings.Split(a, "."), strings.Split(b, ".")
	for i := 0; i < 3; i++ {
		x, _ := strconv.Atoi(pa[i])
		y, _ := strconv.Atoi(pb[i])
		if x != y {
			if x < y {
				return -1
			}
			return 1
		}
	}
	return 0
}

// InstalledVersion resolves the current link of the install root to its release directory name.
func InstalledVersion(currentLink string) (string, bool) {
	dest, err := os.Readlink(currentLink)
	if err != nil {
		return "", false
	}
	v := filepath.Base(dest)
	return v, ReVersion.MatchString(v)
}

// ScriptPath is the verified install.sh of one version inside root (UpdateRoot).
func ScriptPath(root, version string) string { return filepath.Join(root, version, "install.sh") }

// Unit is the name of the fixed transient unit.
func Unit() string { return UnitName + ".service" }

// Status is the last run, as written to status.json.
type Status struct {
	State      string `json:"state"` // running | succeeded | failed
	Version    string `json:"version"`
	Previous   string `json:"previous,omitempty"`
	StartedAt  string `json:"startedAt"`
	FinishedAt string `json:"finishedAt,omitempty"`
	ExitCode   *int   `json:"exitCode,omitempty"`
	Detail     string `json:"detail,omitempty"` // short, fixed words only (never command output: that is in the journal of the unit)
}

// Status states.
const (
	StateRunning   = "running"
	StateSucceeded = "succeeded"
	StateFailed    = "failed"
)

func statusPath(root string) string { return filepath.Join(root, "status.json") }

// ReadStatus returns the last status, ok=false when there is none or it is unreadable.
func ReadStatus(root string) (Status, bool) {
	data, err := ReadSafe(statusPath(root), 4096)
	if err != nil {
		return Status{}, false
	}
	var s Status
	if json.Unmarshal(data, &s) != nil || !ReVersion.MatchString(s.Version) {
		return Status{}, false
	}
	switch s.State {
	case StateRunning, StateSucceeded, StateFailed:
		return s, true
	}
	return Status{}, false
}

// WriteStatus replaces status.json (0644, information only). root must be a directory only the caller (and root)
// can write: a stale tmp name is removed and the tmp file is created with O_EXCL|O_NOFOLLOW, so a planted symlink is
// never followed. update-run uses StatusRoot (root-only); nexusd uses its own directory for the request record.
func WriteStatus(root string, s Status) error {
	if err := os.MkdirAll(root, 0o755); err != nil {
		return err
	}
	data, err := json.Marshal(s)
	if err != nil {
		return err
	}
	tmp := statusPath(root) + ".tmp"
	if err := os.Remove(tmp); err != nil && !errors.Is(err, os.ErrNotExist) {
		return err
	}
	f, err := os.OpenFile(tmp, os.O_WRONLY|os.O_CREATE|os.O_EXCL|syscall.O_NOFOLLOW, 0o644)
	if err != nil {
		return err
	}
	_, werr := f.Write(data)
	if cerr := f.Close(); werr == nil {
		werr = cerr
	}
	if werr != nil {
		_ = os.Remove(tmp)
		return werr
	}
	return os.Rename(tmp, statusPath(root))
}

// ReadSafe reads a file that a less trusted party may have written: O_NOFOLLOW|O_NONBLOCK open (no symlink, a FIFO
// does not hang), a regular file (fstat), at most limit bytes (LimitReader, so /dev/zero-like sizes never load).
func ReadSafe(path string, limit int64) ([]byte, error) {
	f, err := os.OpenFile(path, os.O_RDONLY|syscall.O_NOFOLLOW|syscall.O_NONBLOCK, 0)
	if err != nil {
		return nil, err
	}
	defer f.Close()
	fi, err := f.Stat()
	if err != nil {
		return nil, err
	}
	if !fi.Mode().IsRegular() {
		return nil, fmt.Errorf("%s: not a regular file", path)
	}
	data, err := io.ReadAll(io.LimitReader(f, limit+1))
	if err != nil {
		return nil, err
	}
	if int64(len(data)) > limit {
		return nil, fmt.Errorf("%s: too large", path)
	}
	return data, nil
}

// Now is the clock (tests replace it).
var Now = func() time.Time { return time.Now().UTC() }

// Stamp formats a time as RFC 3339 UTC.
func Stamp(t time.Time) string { return t.UTC().Format(time.RFC3339) }

// RootUID is the owner trusted files must have (a variable only so tests can use their own uid).
var RootUID uint32

var rePubKey = regexp.MustCompile(`^ssh-ed25519 AAAAC3NzaC1lZDI1NTE5[A-Za-z0-9+/]{48}$`)

// ParsePubKey validates the content of release.pub (one ssh-ed25519 line) and returns the key.
func ParsePubKey(raw []byte) (string, bool) {
	key := strings.TrimSpace(string(raw))
	if len(raw) > 1024 || !rePubKey.MatchString(key) {
		return "", false
	}
	return key, true
}

// ReadTrusted reads a trust anchor (install.conf, release.pub): a regular file (no symlink) owned by RootUID that
// neither group nor others can write. Anything else is an error.
func ReadTrusted(path string, limit int64) ([]byte, error) {
	f, err := os.OpenFile(path, os.O_RDONLY|syscall.O_NOFOLLOW|syscall.O_NONBLOCK, 0)
	if err != nil {
		return nil, err
	}
	defer f.Close()
	fi, err := f.Stat()
	if err != nil {
		return nil, err
	}
	st, ok := fi.Sys().(*syscall.Stat_t)
	if !ok || !fi.Mode().IsRegular() || st.Uid != RootUID || fi.Mode().Perm()&0o022 != 0 {
		return nil, fmt.Errorf("%s: not a regular file owned by root without group/other write", path)
	}
	data, err := io.ReadAll(io.LimitReader(f, limit+1))
	if err != nil {
		return nil, err
	}
	if int64(len(data)) > limit {
		return nil, fmt.Errorf("%s: too large", path)
	}
	return data, nil
}

// HostAsset is the release archive name of this architecture (scripts/build-release.sh): the signed SHA256SUMS of a
// release must list it, which binds the signature to the version.
func HostAsset(version string) string {
	return "opennexus-host-" + version + "-linux-" + runtime.GOARCH + ".tar.gz"
}

// Lock takes the exclusive, non-blocking update lock (flock on a root-only file); release by calling the result.
// The kernel drops it when the holder dies, so a crashed run never blocks the next.
func Lock(path string) (func(), error) {
	f, err := os.OpenFile(path, os.O_RDWR|os.O_CREATE|syscall.O_NOFOLLOW, 0o600)
	if err != nil {
		return nil, err
	}
	if err := syscall.Flock(int(f.Fd()), syscall.LOCK_EX|syscall.LOCK_NB); err != nil {
		f.Close()
		return nil, fmt.Errorf("another update is running")
	}
	return func() { f.Close() }, nil
}
