package incus

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/hostexec"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/installer"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

func init() { installer.RootUID = uint32(os.Getuid()) } // the test files are ours

const (
	testPub  = "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIIID2cdxo75u6HLLYKfZVbhWsAGe1tqH2nRhvYUr6F+N"
	testConf = "# test\nDOMAIN=example.com\nINGRESS=direct\nPANEL_PORT=4200\nAPPROVAL_LISTEN=127.0.0.1:18730\nAPPROVAL_ORIGIN=https://freigabe.example.com\nALLOW_HOST_SHELL=0\nRELEASE_BASE=https://github.com/PROXCLOUT/Open-Nexus/releases/download\n"
)

// instRunner is a recording hostexec fake with scripted answers; every call passes the real allowlist first.
type instRunner struct {
	mu         sync.Mutex
	calls      []string
	stdin      map[string][]byte
	verifyErr  error
	runErr     error
	unitActive bool
}

func (r *instRunner) Run(_ context.Context, bin string, args []string, stdin []byte) ([]byte, error) {
	if err := hostexec.Check(bin, args); err != nil {
		return nil, err
	}
	r.mu.Lock()
	defer r.mu.Unlock()
	r.calls = append(r.calls, bin+" "+strings.Join(args, " "))
	if r.stdin == nil {
		r.stdin = map[string][]byte{}
	}
	r.stdin[bin] = stdin
	switch {
	case bin == hostexec.SSHKeygen:
		return nil, r.verifyErr
	case bin == hostexec.SystemdRun:
		return nil, r.runErr
	case bin == hostexec.Systemctl && !r.unitActive:
		return nil, errors.New("inactive")
	}
	return nil, nil
}

func (r *instRunner) has(prefix string) int {
	n := 0
	for _, c := range r.calls {
		if strings.HasPrefix(c, prefix) {
			n++
		}
	}
	return n
}

type instEnv struct {
	b      *Backend
	r      *instRunner
	root   string
	script []byte
	sums   string // "" = genuine sums of the requested version
	last   string // the sums served last
	files  map[string][]byte
	urls   []string
}

// newInstEnv builds an installer-mode host at version 1.2.0 (current link -> releases/1.2.0) with a fake downloader.
func newInstEnv(t *testing.T) *instEnv {
	t.Helper()
	_, b := newMock(t)
	dir := t.TempDir()
	e := &instEnv{b: b, r: &instRunner{}, root: filepath.Join(dir, "update")}
	old, oldS := hostexec.UpdateRoot, hostexec.StatusRoot
	hostexec.UpdateRoot, hostexec.StatusRoot = e.root, filepath.Join(dir, "status")
	t.Cleanup(func() { hostexec.UpdateRoot, hostexec.StatusRoot = old, oldS })
	write := func(name, body string) string {
		p := filepath.Join(dir, name)
		if err := os.WriteFile(p, []byte(body), 0o600); err != nil {
			t.Fatal(err)
		}
		return p
	}
	b.InstallConf = write("install.conf", testConf)
	b.ReleasePubKey = write("release.pub", testPub+"\n")
	if err := os.MkdirAll(filepath.Join(dir, "releases", "1.2.0"), 0o755); err != nil {
		t.Fatal(err)
	}
	b.InstallCurrent = filepath.Join(dir, "current")
	if err := os.Symlink(filepath.Join(dir, "releases", "1.2.0"), b.InstallCurrent); err != nil {
		t.Fatal(err)
	}
	b.OSRelease = filepath.Join(dir, "missing-os-release")
	b.Exec = e.r
	e.script = []byte("#!/usr/bin/env bash\necho new installer\n")
	b.Fetch = func(_ context.Context, url string, limit int64) ([]byte, error) {
		e.urls = append(e.urls, url)
		name := url[strings.LastIndex(url, "/")+1:]
		switch name {
		case "SHA256SUMS":
			if e.sums == "" { // default: the genuine sums of the requested version
				v := strings.TrimPrefix(url[:strings.LastIndex(url, "/")][strings.LastIndex(url[:strings.LastIndex(url, "/")], "/")+1:], "v")
				e.setSumsFor(v, sha256.Sum256(e.script))
				defer func() { e.last, e.sums = e.sums, "" }()
			}
			return []byte(e.sums), nil
		case "SHA256SUMS.sig":
			return []byte("SIG"), nil
		case "install.sh":
			return e.script, nil
		}
		return nil, errors.New("404")
	}
	return e
}

func (e *instEnv) setSums(h [32]byte) { e.setSumsFor("1.3.0", h) }

// setSumsFor builds the signed sums of a release of the given version.
func (e *instEnv) setSumsFor(v string, h [32]byte) {
	e.sums = hex.EncodeToString(h[:]) + "  install.sh\n" + strings.Repeat("a", 64) + "  install.sh.sha256\n" +
		strings.Repeat("c", 64) + "  " + installer.HostAsset(v) + "\n"
}

func instCode(t *testing.T, err error) string {
	t.Helper()
	var oe *ops.Error
	if !errors.As(err, &oe) {
		t.Fatalf("not an ops error: %v", err)
	}
	return oe.Code
}

func TestInstallerUpdateStartsVerifiedScriptDetached(t *testing.T) {
	e := newInstEnv(t)
	res, err := e.b.SystemUpdateApply(context.Background(), ops.UpdateArgs{Version: "1.3.0"})
	if err != nil || res.Previous != "1.2.0" || res.Staged != "1.3.0" || res.RebootRequired {
		t.Fatalf("%+v %v", res, err)
	}
	dir := filepath.Join(e.root, "1.3.0")
	want := []string{
		hostexec.SSHKeygen + " -Y verify -f " + dir + "/allowed_signers -I release@opennexus -n opennexus-release -s " + dir + "/SHA256SUMS.sig",
		"/usr/bin/systemd-run --unit=opennexus-update --collect --property=RuntimeDirectory=opennexus-update --property=RuntimeDirectoryMode=0700 --property=StateDirectory=opennexus-update --property=StateDirectoryMode=0755 --property=RuntimeMaxSec=2700 --description=OpenNexus update 1.3.0 /usr/local/libexec/opennexus/nexusd update-run 1.3.0",
	}
	if strings.Join(e.r.calls, "\n") != strings.Join(want, "\n") {
		t.Errorf("calls:\n%s\nwant:\n%s", strings.Join(e.r.calls, "\n"), strings.Join(want, "\n"))
	}
	if string(e.r.stdin[hostexec.SSHKeygen]) != e.last {
		t.Error("the downloaded SHA256SUMS is what is verified")
	}
	// the key is the on-host one, never from the download
	signers, _ := os.ReadFile(dir + "/allowed_signers")
	if string(signers) != "release@opennexus namespaces=\"opennexus-release\" "+testPub+"\n" {
		t.Errorf("allowed_signers: %q", signers)
	}
	// fixed download directory from the install record + version
	for _, u := range e.urls {
		if !strings.HasPrefix(u, "https://github.com/PROXCLOUT/Open-Nexus/releases/download/v1.3.0/") {
			t.Errorf("url %s", u)
		}
	}
	// staged for update-run, never executable, with the signed files it needs to verify again
	if fi, err := os.Stat(dir + "/install.sh"); err != nil || fi.Mode().Perm() != 0o600 {
		t.Errorf("staged script 0600: %v %v", fi, err)
	}
	for name, want := range map[string]string{"SHA256SUMS": e.last, "SHA256SUMS.sig": "SIG"} {
		if got, _ := os.ReadFile(dir + "/" + name); string(got) != want {
			t.Errorf("%s not persisted for update-run", name)
		}
	}
	st, ok := installer.ReadStatus(e.root)
	if !ok || st.State != installer.StateRunning || st.Version != "1.3.0" || st.Previous != "1.2.0" {
		t.Errorf("status %+v", st)
	}
}

func TestInstallerUpdateRefusesBadSignature(t *testing.T) {
	e := newInstEnv(t)
	e.r.verifyErr = errors.New("ssh-keygen: exit status 255: Could not verify signature")
	_, err := e.b.SystemUpdateApply(context.Background(), ops.UpdateArgs{Version: "1.3.0"})
	if c := instCode(t, err); c != ops.CodeUpdateVerifyFailed {
		t.Fatal(c)
	}
	if e.r.has(hostexec.SystemdRun) != 0 {
		t.Error("nothing runs after a bad signature")
	}
	if _, err := os.Stat(e.root + "/1.3.0/install.sh"); err == nil {
		t.Error("the unverified script must not be left executable")
	}
	if _, ok := installer.ReadStatus(e.root); ok {
		t.Error("no run recorded")
	}
}

func TestInstallerUpdateRefusesHashMismatch(t *testing.T) {
	e := newInstEnv(t)
	e.setSums(sha256.Sum256(e.script))
	e.script = []byte("#!/usr/bin/env bash\necho tampered\n") // signed sums name another script
	_, err := e.b.SystemUpdateApply(context.Background(), ops.UpdateArgs{Version: "1.3.0"})
	if c := instCode(t, err); c != ops.CodeUpdateVerifyFailed {
		t.Fatal(c)
	}
	if e.r.has(hostexec.SystemdRun) != 0 {
		t.Error("nothing runs")
	}
	if _, err := os.Stat(e.root + "/1.3.0/install.sh"); err == nil {
		t.Error("tampered script was kept")
	}
	// install.sh missing from the signed sums
	e.sums = strings.Repeat("a", 64) + "  other\n" + strings.Repeat("c", 64) + "  " + installer.HostAsset("1.3.0") + "\n"
	if _, err := e.b.SystemUpdateApply(context.Background(), ops.UpdateArgs{Version: "1.3.0"}); instCode(t, err) != ops.CodeUpdateVerifyFailed {
		t.Error("install.sh must be listed in SHA256SUMS")
	}
	// listed twice with different hashes
	e.setSums(sha256.Sum256(e.script))
	e.sums += strings.Repeat("b", 64) + "  install.sh\n"
	if _, err := e.b.SystemUpdateApply(context.Background(), ops.UpdateArgs{Version: "1.3.0"}); instCode(t, err) != ops.CodeUpdateVerifyFailed {
		t.Error("ambiguous sums")
	}
}

func TestInstallerUpdateVersionRules(t *testing.T) {
	e := newInstEnv(t)
	for _, v := range []string{"1.3", "1.3.0-rc1", "latest", "1.3.0; id", "../1.3.0", "01.3.0", "1.3.0 "} {
		if _, err := e.b.SystemUpdateApply(context.Background(), ops.UpdateArgs{Version: v}); instCode(t, err) != ops.CodeArgsInvalid {
			t.Errorf("%q accepted", v)
		}
	}
	if _, err := e.b.SystemUpdateApply(context.Background(), ops.UpdateArgs{Version: "1.1.9"}); instCode(t, err) != ops.CodeUpdateDowngrade {
		t.Error("downgrade")
	}
	if _, err := e.b.SystemUpdateApply(context.Background(), ops.UpdateArgs{Version: "0.9.99"}); instCode(t, err) != ops.CodeUpdateDowngrade {
		t.Error("downgrade (major)")
	}
	res, err := e.b.SystemUpdateApply(context.Background(), ops.UpdateArgs{Version: "1.2.0"})
	if err != nil || res.Previous != "1.2.0" || res.Staged != "1.2.0" || res.RebootRequired {
		t.Errorf("same version is a no-op: %+v %v", res, err)
	}
	if len(e.r.calls) != 0 || len(e.urls) != 0 {
		t.Errorf("no download, no process: %v %v", e.r.calls, e.urls)
	}
	// 1.10.0 > 1.9.0: numeric, not lexical
	e.b.InstallCurrent = func() string {
		p := filepath.Join(filepath.Dir(e.b.InstallCurrent), "cur2")
		_ = os.MkdirAll(filepath.Join(filepath.Dir(p), "releases", "1.9.0"), 0o755)
		_ = os.Symlink(filepath.Join(filepath.Dir(p), "releases", "1.9.0"), p)
		return p
	}()
	if res, err := e.b.SystemUpdateApply(context.Background(), ops.UpdateArgs{Version: "1.10.0"}); err != nil || res.Staged != "1.10.0" {
		t.Errorf("1.10.0 is newer than 1.9.0: %+v %v", res, err)
	}
}

func TestInstallerUpdateInProgressAndAttach(t *testing.T) {
	e := newInstEnv(t)
	if _, err := e.b.SystemUpdateApply(context.Background(), ops.UpdateArgs{Version: "1.3.0"}); err != nil {
		t.Fatal(err)
	}
	e.r.unitActive = true
	// another version meanwhile: 409
	if _, err := e.b.SystemUpdateApply(context.Background(), ops.UpdateArgs{Version: "1.4.0"}); instCode(t, err) != ops.CodeUpdateInProgress {
		t.Error("other version")
	}
	// the same version attaches: no second unit, same answer
	res, err := e.b.SystemUpdateApply(context.Background(), ops.UpdateArgs{Version: "1.3.0"})
	if err != nil || res.Staged != "1.3.0" || res.Previous != "1.2.0" || res.RebootRequired {
		t.Fatalf("%+v %v", res, err)
	}
	if e.r.has(hostexec.SystemdRun) != 1 {
		t.Errorf("one unit for all calls: %v", e.r.calls)
	}
	// the unit is gone and the grace passed (host rebooted mid-run): the run reads as failed and a new one may start
	e.r.unitActive = false
	installer.Now = func() time.Time { return time.Now().Add(time.Hour) }
	t.Cleanup(func() { installer.Now = func() time.Time { return time.Now().UTC() } })
	info, _ := e.b.HostInfo(context.Background(), ops.NoArgs{})
	if info.Update == nil || info.Update.State != "failed" {
		t.Errorf("interrupted run: %+v", info.Update)
	}
	if _, err := e.b.SystemUpdateApply(context.Background(), ops.UpdateArgs{Version: "1.4.0"}); err != nil {
		t.Errorf("a dead run does not block: %v", err)
	}
}

func TestInstallerUpdateUnitFailsToStart(t *testing.T) {
	e := newInstEnv(t)
	e.r.runErr = errors.New("systemd-run: exit status 1: Failed to start transient service")
	if _, err := e.b.SystemUpdateApply(context.Background(), ops.UpdateArgs{Version: "1.3.0"}); instCode(t, err) != ops.CodeBackend {
		t.Fatal("backend error expected")
	}
	if st, _ := installer.ReadStatus(e.root); st.State != installer.StateFailed {
		t.Errorf("%+v", st)
	}
}

func TestInstallerUpdateDownloadFailure(t *testing.T) {
	e := newInstEnv(t)
	e.b.Fetch = func(context.Context, string, int64) ([]byte, error) { return nil, errors.New("http 404") }
	if _, err := e.b.SystemUpdateApply(context.Background(), ops.UpdateArgs{Version: "1.3.0"}); instCode(t, err) != ops.CodeUpdateDownload {
		t.Fatal("download_failed expected")
	}
	if len(e.r.calls) != 0 {
		t.Errorf("%v", e.r.calls)
	}
}

func TestInstallerHostDetection(t *testing.T) {
	e := newInstEnv(t)
	apply := func() string {
		_, err := e.b.SystemUpdateApply(context.Background(), ops.UpdateArgs{Version: "1.2.0"})
		if err == nil {
			return "ok"
		}
		return instCode(t, err)
	}
	if apply() != "ok" {
		t.Fatal("installer host")
	}
	// OpenNexus OS image wins over installer files and uses sysupdate (not systemd-run)
	osr := filepath.Join(t.TempDir(), "os-release")
	_ = os.WriteFile(osr, []byte(imageRelease), 0o644)
	e.b.OSRelease = osr
	if info, _ := e.b.HostInfo(context.Background(), ops.NoArgs{}); info.Version != "1.2.0" || info.Update != nil {
		t.Errorf("image host info: %+v", info)
	}
	if _, err := e.b.SystemUpdateApply(context.Background(), ops.UpdateArgs{Version: "1.3.0"}); err != nil || e.r.has(hostexec.Sysupdate) != 1 || e.r.has(hostexec.SystemdRun) != 0 {
		t.Errorf("image mode: %v %v", err, e.r.calls)
	}
	e.b.OSRelease = filepath.Join(t.TempDir(), "none")
	// every missing or broken marker means development host
	for name, mutate := range map[string]func(){
		"no record":   func() { e.b.InstallConf = filepath.Join(t.TempDir(), "none") },
		"bad record":  func() { _ = os.WriteFile(e.b.InstallConf, []byte("DOMAIN=x;id\n"), 0o600) },
		"unknown key": func() { _ = os.WriteFile(e.b.InstallConf, []byte(testConf+"EXTRA=1\n"), 0o600) },
		"foreign base": func() {
			_ = os.WriteFile(e.b.InstallConf, []byte(strings.Replace(testConf, "github.com", "evil.example", 1)), 0o600)
		},
		"no key":      func() { _ = os.Remove(e.b.ReleasePubKey) },
		"garbage key": func() { _ = os.WriteFile(e.b.ReleasePubKey, []byte("not a key\n"), 0o600) },
		"no current":  func() { _ = os.Remove(e.b.InstallCurrent) },
		"odd current": func() { _ = os.Remove(e.b.InstallCurrent); _ = os.Symlink("/opt/x/releases/dev", e.b.InstallCurrent) },
	} {
		e2 := newInstEnv(t)
		e = e2
		mutate()
		if got := apply(); got != ops.CodeUpdateUnsupportedHost {
			t.Errorf("%s: %s", name, got)
		}
		if len(e.r.calls) != 0 || len(e.urls) != 0 {
			t.Errorf("%s: something ran: %v", name, e.r.calls)
		}
	}
}

func TestInstallerHostInfoVersionAndStatus(t *testing.T) {
	e := newInstEnv(t)
	info, _ := e.b.HostInfo(context.Background(), ops.NoArgs{})
	if info.Version != "1.2.0" || info.Update != nil {
		t.Fatalf("%+v", info)
	}
	// the wrapper recorded a finished run and the link moved
	ex := 0
	_ = installer.WriteStatus(hostexec.StatusRoot, installer.Status{State: "succeeded", Version: "1.3.0", StartedAt: "2026-12-03T10:00:00Z", FinishedAt: "2026-12-03T10:05:00Z", ExitCode: &ex})
	if err := os.Remove(e.b.InstallCurrent); err != nil {
		t.Fatal(err)
	}
	_ = os.Symlink(filepath.Join(filepath.Dir(e.b.InstallCurrent), "releases", "1.3.0"), e.b.InstallCurrent)
	info, _ = e.b.HostInfo(context.Background(), ops.NoArgs{})
	if info.Version != "1.3.0" || info.Update == nil || info.Update.State != "succeeded" || info.Update.FinishedAt == "" {
		t.Errorf("%+v %+v", info, info.Update)
	}
}

// M2: the genuine, signed SHA256SUMS of another version served under v1.3.0 is refused at staging.
func TestInstallerUpdateRefusesOtherVersionsSums(t *testing.T) {
	e := newInstEnv(t)
	e.setSumsFor("1.2.5", sha256.Sum256(e.script)) // valid signature and install.sh hash, wrong release
	_, err := e.b.SystemUpdateApply(context.Background(), ops.UpdateArgs{Version: "1.3.0"})
	if c := instCode(t, err); c != ops.CodeUpdateVerifyFailed {
		t.Fatal(c)
	}
	if e.r.has(hostexec.SystemdRun) != 0 {
		t.Error("nothing runs")
	}
	if _, ok := installer.ReadStatus(e.root); ok {
		t.Error("no run recorded")
	}
}

// L3: install.conf and release.pub must be regular, root-owned and not group/other writable (and no symlinks).
func TestInstallerHostDetectionTrustedFiles(t *testing.T) {
	for name, mutate := range map[string]func(e *instEnv){
		"conf group-writable": func(e *instEnv) { _ = os.Chmod(e.b.InstallConf, 0o664) },
		"conf other-writable": func(e *instEnv) { _ = os.Chmod(e.b.InstallConf, 0o602) },
		"key group-writable":  func(e *instEnv) { _ = os.Chmod(e.b.ReleasePubKey, 0o660) },
		"conf symlink": func(e *instEnv) {
			real := e.b.InstallConf + ".real"
			_ = os.Rename(e.b.InstallConf, real)
			_ = os.Symlink(real, e.b.InstallConf)
		},
		"conf not owned by root": func(e *instEnv) { installer.RootUID = uint32(os.Getuid()) + 1 },
	} {
		e := newInstEnv(t)
		mutate(e)
		_, err := e.b.SystemUpdateApply(context.Background(), ops.UpdateArgs{Version: "1.2.0"})
		installer.RootUID = uint32(os.Getuid())
		if instCode(t, err) != ops.CodeUpdateUnsupportedHost {
			t.Errorf("%s: must not be installer mode (%v)", name, err)
		}
		if len(e.r.calls) != 0 {
			t.Errorf("%s: something ran", name)
		}
	}
}

// N2: the fixed unit name is taken (another run active, our record lost): systemd-run fails and it maps to in_progress.
func TestInstallerUpdateFixedUnitBusyIsInProgress(t *testing.T) {
	e := newInstEnv(t)
	e.r.runErr = errors.New("Unit opennexus-update.service already exists")
	e.r.unitActive = true
	// is-active answers true for the busy unit only after the record check: drop the attach shortcut by an old record
	if _, err := e.b.SystemUpdateApply(context.Background(), ops.UpdateArgs{Version: "1.3.0"}); instCode(t, err) != ops.CodeUpdateInProgress {
		t.Fatalf("want in_progress, got %v", err)
	}
}

// N1: a result in StatusRoot (written by update-run) wins over the running request record; a stale one does not.
func TestInstallerUpdateStatusFromStatusRoot(t *testing.T) {
	e := newInstEnv(t)
	if _, err := e.b.SystemUpdateApply(context.Background(), ops.UpdateArgs{Version: "1.3.0"}); err != nil {
		t.Fatal(err)
	}
	req, _ := installer.ReadStatus(hostexec.UpdateRoot)
	ex := 0
	stale := installer.Status{State: "succeeded", Version: "1.3.0", StartedAt: "2000-01-01T00:00:00Z", FinishedAt: "2000-01-01T00:05:00Z", ExitCode: &ex}
	_ = installer.WriteStatus(hostexec.StatusRoot, stale)
	if info, _ := e.b.HostInfo(context.Background(), ops.NoArgs{}); info.Update == nil || info.Update.State == "succeeded" {
		t.Errorf("stale result must not count: %+v", info.Update)
	}
	fresh := installer.Status{State: "succeeded", Version: "1.3.0", StartedAt: req.StartedAt, FinishedAt: req.StartedAt, ExitCode: &ex}
	_ = installer.WriteStatus(hostexec.StatusRoot, fresh)
	if info, _ := e.b.HostInfo(context.Background(), ops.NoArgs{}); info.Update == nil || info.Update.State != "succeeded" {
		t.Errorf("fresh result: %+v", info.Update)
	}
}
