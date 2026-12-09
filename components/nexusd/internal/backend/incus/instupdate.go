package incus

import (
	"context"
	"errors"
	"fmt"
	"io"
	"net/http"
	"os"
	"path/filepath"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/hostexec"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/installer"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pubkey"
)

// system.update.apply in installer mode: a Debian host that scripts/install.sh set up (contract "Systemupdate im
// Installer-Modus"). NOT TESTED ON A REAL HOST (hostexec fake and a fake downloader only).
//
// Trust chain, nothing taken from the request but the version: the release key is the root-owned copy
// /etc/opennexus/release.pub that host-setup.sh wrote at install time, never anything from the download; the download
// base is the one recorded in /etc/opennexus/install.conf (GitHub releases of the project) plus "/v<version>". nexusd
// fetches SHA256SUMS, SHA256SUMS.sig and install.sh, checks the signature with ssh-keygen -Y verify (same namespace
// and signer as install.sh) and install.sh against its line in SHA256SUMS. Only then the verified script runs, with
// the recorded options plus --version, in a transient systemd unit (`nexusd update-run`, which records the exit code
// in status.json): the unit is not a child of nexusd and survives nexusd restarting itself. nexusd's state directory
// is writable by the sandboxed nexusd and therefore NOT trusted: update-run, outside the sandbox, verifies the staged
// SHA256SUMS/.sig/install.sh again itself (same key, version binding to opennexus-host-<v>-linux-<arch>.tar.gz) and
// executes a copy of the verified bytes from its own 0700 RuntimeDirectory. install.sh downloads and verifies the
// whole release again with its embedded key.
//
// The call returns as soon as the run has started: the update restarts nexusd and the panel. Completion is observed
// with host.info (version, update.state).

const (
	updateStartGrace = 90 * time.Second // between writing "running" and the unit being active
	maxSumsBytes     = 1 << 20
	maxSigBytes      = 16 << 10
	maxScriptBytes   = 2 << 20
)

// instHost is a host installed by scripts/install.sh.
type instHost struct {
	conf    installer.Conf
	pubKey  string
	pqKey   *pubkey.Key // HP-08: ML-DSA-65 release key (release-mldsa.pub); nil = classical host
	current string
}

func (b *Backend) instPath(set, def string) string {
	if set != "" {
		return set
	}
	return def
}

// installerHost detects installer mode: a valid root-owned install record, the release key and a current release.
// The OpenNexus OS image is checked first by the caller; a development host has none of these files.
func (b *Backend) installerHost() (instHost, bool) {
	raw, err := installer.ReadTrusted(b.instPath(b.InstallConf, installer.ConfPath), 4096)
	if err != nil {
		return instHost{}, false
	}
	conf, err := installer.ParseConf(raw)
	if err != nil {
		return instHost{}, false
	}
	pub, err := installer.ReadTrusted(b.instPath(b.ReleasePubKey, installer.PubKeyPath), 1024)
	if err != nil {
		return instHost{}, false
	}
	key, ok := installer.ParsePubKey(pub)
	if !ok {
		return instHost{}, false
	}
	pq, err := installer.ReadPQKey(installer.PQPubKeyPathFor(b.instPath(b.ReleasePubKey, installer.PubKeyPath)))
	if err != nil { // present but not trustworthy: no update at all rather than a classical-only one
		return instHost{}, false
	}
	cur, ok := installer.InstalledVersion(b.instPath(b.InstallCurrent, installer.CurrentLink))
	if !ok {
		return instHost{}, false
	}
	return instHost{conf: conf, pubKey: key, pqKey: pq, current: cur}, true
}

// updateRunning: the recorded run is still going (its unit is active, or it was written just now and the unit is not up yet).
func (b *Backend) updateRunning(ctx context.Context, st installer.Status) bool {
	if st.State != installer.StateRunning {
		return false
	}
	if _, err := b.Exec.Run(ctx, hostexec.Systemctl, []string{"is-active", installer.Unit()}, nil); err == nil {
		return true
	}
	t, err := time.Parse(time.RFC3339, st.StartedAt)
	return err == nil && installer.Now().Sub(t) < updateStartGrace
}

// lastRun merges the two records: the request record nexusd wrote ("running", untrusted but only display) and the
// result update-run wrote into its root-only StatusRoot. A result counts when it is for the same version and finished
// after the request started (a stale result of an earlier run of the same version does not).
func lastRun() (installer.Status, bool) {
	req, okReq := installer.ReadStatus(hostexec.UpdateRoot)
	res, okRes := installer.ReadStatus(hostexec.StatusRoot)
	if okReq && okRes && res.Version == req.Version {
		rs, e1 := time.Parse(time.RFC3339, req.StartedAt)
		rf, e2 := time.Parse(time.RFC3339, res.StartedAt)
		if e1 == nil && e2 == nil && !rf.Before(rs) {
			if res.Previous == "" {
				res.Previous = req.Previous
			}
			return res, true
		}
		return req, true
	}
	if okReq {
		return req, true
	}
	return res, okRes
}

// instUpdateStatus is the last run for host.info; a "running" record whose unit is gone (reboot, kill) reads as failed.
func (b *Backend) instUpdateStatus(ctx context.Context) *ops.UpdateStatus {
	st, ok := lastRun()
	if !ok {
		return nil
	}
	if st.State == installer.StateRunning && !b.updateRunning(ctx, st) {
		st.State = installer.StateFailed
	}
	return &ops.UpdateStatus{State: st.State, Version: st.Version, StartedAt: st.StartedAt, FinishedAt: st.FinishedAt}
}

func (b *Backend) fetcher() func(context.Context, string, int64) ([]byte, error) {
	if b.Fetch != nil {
		return b.Fetch
	}
	return httpsFetch
}

// httpsFetch is a plain GET of an https URL with a size limit; redirects (GitHub release assets) stay on https.
func httpsFetch(ctx context.Context, url string, limit int64) ([]byte, error) {
	c := &http.Client{Timeout: 2 * time.Minute, CheckRedirect: func(r *http.Request, via []*http.Request) error {
		if len(via) > 5 || r.URL.Scheme != "https" {
			return http.ErrUseLastResponse
		}
		return nil
	}}
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, url, nil)
	if err != nil {
		return nil, err
	}
	resp, err := c.Do(req)
	if err != nil {
		return nil, err
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		return nil, fmt.Errorf("http %d", resp.StatusCode)
	}
	data, err := io.ReadAll(io.LimitReader(resp.Body, limit+1))
	if err != nil {
		return nil, err
	}
	if int64(len(data)) > limit {
		return nil, fmt.Errorf("larger than %d bytes", limit)
	}
	return data, nil
}

// installerUpdate runs the update (see above).
func (b *Backend) installerUpdate(ctx context.Context, h instHost, a ops.UpdateArgs) (ops.UpdateResult, error) {
	v := a.Version
	if !installer.ReVersion.MatchString(v) {
		return ops.UpdateResult{}, ops.Errorf(ops.CodeArgsInvalid, "version must look like 1.2.3 (no pre-release)")
	}
	switch c := installer.Compare(v, h.current); {
	case c == 0:
		return ops.UpdateResult{Previous: h.current, Staged: h.current, RebootRequired: false}, nil
	case c < 0:
		return ops.UpdateResult{}, ops.Errorf(ops.CodeUpdateDowngrade, "version %s is older than the installed %s", v, h.current)
	}
	b.instMu.Lock()
	defer b.instMu.Unlock()
	root := hostexec.UpdateRoot
	if st, ok := lastRun(); ok && b.updateRunning(ctx, st) {
		if st.Version != v {
			return ops.UpdateResult{}, ops.Errorf(ops.CodeUpdateInProgress, "version %s is being installed", st.Version)
		}
		prev := st.Previous
		if prev == "" {
			prev = h.current
		}
		return ops.UpdateResult{Previous: prev, Staged: v, RebootRequired: false}, nil // attach: already started
	}

	if err := b.stageVerified(ctx, h, v); err != nil {
		return ops.UpdateResult{}, err
	}
	prevRecord, hadPrev := installer.ReadStatus(root)
	st := installer.Status{State: installer.StateRunning, Version: v, Previous: h.current, StartedAt: installer.Stamp(installer.Now())}
	if err := installer.WriteStatus(root, st); err != nil {
		return ops.UpdateResult{}, ops.Errorf(ops.CodeBackend, "cannot record the update: %v", err)
	}
	unitArgs := []string{"--unit=" + installer.UnitName, "--collect",
		"--property=RuntimeDirectory=opennexus-update", "--property=RuntimeDirectoryMode=0700",
		"--property=StateDirectory=opennexus-update", "--property=StateDirectoryMode=0755", "--property=RuntimeMaxSec=2700",
		"--description=OpenNexus update " + v, installer.NexusdBin, "update-run", v}
	if _, err := b.Exec.Run(ctx, hostexec.SystemdRun, unitArgs, nil); err != nil {
		if _, aerr := b.Exec.Run(ctx, hostexec.Systemctl, []string{"is-active", installer.Unit()}, nil); aerr == nil {
			// the fixed unit name is taken: some run is active (systemd's mutual exclusion)
			if hadPrev {
				_ = installer.WriteStatus(root, prevRecord)
			}
			return ops.UpdateResult{}, ops.Errorf(ops.CodeUpdateInProgress, "an update is already running")
		}
		st.State, st.FinishedAt, st.Detail = installer.StateFailed, installer.Stamp(installer.Now()), "unit did not start"
		_ = installer.WriteStatus(root, st)
		return ops.UpdateResult{}, ops.Errorf(ops.CodeBackend, "update unit did not start: %s", tail([]byte(err.Error()), 300))
	}
	return ops.UpdateResult{Previous: h.current, Staged: v, RebootRequired: false}, nil
}

// stageVerified downloads the release files of one version into <UpdateRoot>/<v>/ and verifies them: signature of
// SHA256SUMS against the on-host key, then install.sh against SHA256SUMS. On success SHA256SUMS, SHA256SUMS.sig and install.sh (0600) stay there for update-run.
func (b *Backend) stageVerified(ctx context.Context, h instHost, v string) error {
	dir := filepath.Join(hostexec.UpdateRoot, v)
	if err := os.RemoveAll(dir); err != nil {
		return ops.Errorf(ops.CodeBackend, "work directory: %v", err)
	}
	if err := os.MkdirAll(dir, 0o700); err != nil {
		return ops.Errorf(ops.CodeBackend, "work directory: %v", err)
	}
	base := h.conf.ReleaseURL(v)
	fetch := b.fetcher()
	get := func(name string, limit int64) ([]byte, error) {
		data, err := fetch(ctx, base+"/"+name, limit)
		if err != nil {
			return nil, ops.Errorf(ops.CodeUpdateDownload, "download of %s failed: %s", name, tail([]byte(err.Error()), 200))
		}
		return data, nil
	}
	sums, err := get("SHA256SUMS", maxSumsBytes)
	if err != nil {
		return err
	}
	sig, err := get("SHA256SUMS.sig", maxSigBytes)
	if err != nil {
		return err
	}
	script, err := get("install.sh", maxScriptBytes)
	if err != nil {
		return err
	}
	var pqSig []byte
	if h.pqKey != nil {
		if pqSig, err = get(installer.PQSigName, maxSigBytes); err != nil {
			return err
		}
	}
	if err := hostexec.VerifyRelease(ctx, b.Exec, dir, h.pubKey, v, sums, sig, script); err != nil {
		if errors.Is(err, hostexec.ErrVerify) {
			return ops.Errorf(ops.CodeUpdateVerifyFailed, "%s: nothing was run", strings.TrimPrefix(err.Error(), hostexec.ErrVerify.Error()+": "))
		}
		return ops.Errorf(ops.CodeBackend, "work directory: %v", err)
	}
	if err := hostexec.VerifyReleasePQ(h.pqKey, sums, pqSig); err != nil {
		return ops.Errorf(ops.CodeUpdateVerifyFailed, "%s: nothing was run", strings.TrimPrefix(err.Error(), hostexec.ErrVerify.Error()+": "))
	}
	// Persisted for `nexusd update-run`, which re-verifies everything itself: this directory is writable by nexusd, so
	// nothing here is trusted and nothing here is executable.
	staged := map[string][]byte{"SHA256SUMS": sums, "install.sh": script}
	if pqSig != nil {
		staged[installer.PQSigName] = pqSig
	}
	for name, body := range staged {
		if err := os.WriteFile(filepath.Join(dir, name), body, 0o600); err != nil {
			return ops.Errorf(ops.CodeBackend, "work directory: %v", err)
		}
	}
	return nil
}
