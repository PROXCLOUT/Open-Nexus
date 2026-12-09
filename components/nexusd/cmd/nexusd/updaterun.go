package main

import (
	"context"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"syscall"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/hostexec"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/installer"
)

// updateRun is `nexusd update-run <version>`: the body of the fixed transient unit opennexus-update.service that
// system.update.apply starts in installer mode. It runs outside nexusd's sandbox, so it makes the trust decision itself
// and trusts nothing nexusd (or anything else that can write nexusd's state directory) left behind: it reads SHA256SUMS, SHA256SUMS.sig and install.sh from <UpdateRoot>/<version>/ once into memory, verifies
// them against the root-owned release key (signature, version binding, install.sh hash), writes exactly the verified
// bytes into its own 0700 RuntimeDirectory (hostexec.RunRoot, not writable by nexusd) and executes that copy. Reads of nexusd-writable files are O_NOFOLLOW|O_NONBLOCK, regular-file-only and size-capped; the
// outcome goes to status.json in the root-only StatusRoot (nexusd reads, cannot write; information only) and the
// journal. No downgrade (same rule as nexusd). One run at a time (flock + the fixed unit name).
func updateRun(args []string) error {
	if len(args) != 1 || !installer.ReVersion.MatchString(args[0]) {
		return fmt.Errorf("usage: nexusd update-run <x.y.z>")
	}
	return updateRunWith(context.Background(), hostexec.Exec{}, installer.ConfPath, installer.PubKeyPath, installer.CurrentLink, installer.LockPath, args[0])
}

func updateRunWith(ctx context.Context, run hostexec.Runner, confPath, pubPath, currentLink, lockPath, v string) error {
	raw, err := installer.ReadTrusted(confPath, 4096)
	if err != nil {
		return err
	}
	conf, err := installer.ParseConf(raw)
	if err != nil {
		return err
	}
	pubRaw, err := installer.ReadTrusted(pubPath, 1024)
	if err != nil {
		return err
	}
	pub, ok := installer.ParsePubKey(pubRaw)
	if !ok {
		return fmt.Errorf("release key invalid")
	}
	pq, err := installer.ReadPQKey(installer.PQPubKeyPathFor(pubPath)) // HP-08: with it, SHA256SUMS needs both signatures
	if err != nil {
		return fmt.Errorf("ML-DSA-65 release key invalid: %w", err)
	}
	cur, ok := installer.InstalledVersion(currentLink)
	if !ok {
		return fmt.Errorf("installed version unknown")
	}
	if installer.Compare(v, cur) <= 0 {
		return fmt.Errorf("version %s is not newer than the installed %s: refusing to start", v, cur)
	}
	unlock, err := installer.Lock(lockPath) // before any status write: a second run must not overwrite the first's record
	if err != nil {
		return err
	}
	defer unlock()
	if err := prepareRunRoot(hostexec.StatusRoot, 0o755); err != nil {
		return fmt.Errorf("status directory not trusted: %w", err)
	}
	st := installer.Status{State: installer.StateRunning, Version: v, Previous: cur, StartedAt: installer.Stamp(installer.Now())}
	_ = installer.WriteStatus(hostexec.StatusRoot, st)
	fail := func(detail string, err error) error {
		st.FinishedAt = installer.Stamp(installer.Now())
		code := 1
		st.State, st.Detail, st.ExitCode = installer.StateFailed, detail, &code
		_ = installer.WriteStatus(hostexec.StatusRoot, st)
		return err
	}

	dir := filepath.Join(hostexec.UpdateRoot, v)
	read := func(name string, limit int64) ([]byte, error) {
		return installer.ReadSafe(filepath.Join(dir, name), limit)
	}
	sums, err1 := read("SHA256SUMS", 1<<20)
	sig, err2 := read("SHA256SUMS.sig", 16<<10)
	script, err3 := read("install.sh", 2<<20)
	if err := errors.Join(err1, err2, err3); err != nil {
		return fail("staged release files missing", err)
	}
	var pqSig []byte
	if pq != nil {
		if pqSig, err = read(installer.PQSigName, 16<<10); err != nil {
			return fail("staged release files missing", err)
		}
	}
	if err := prepareRunRoot(hostexec.RunRoot, 0o700); err != nil {
		return fail("run directory not trusted", err)
	}
	if err := hostexec.VerifyRelease(ctx, run, hostexec.RunRoot, pub, v, sums, sig, script); err != nil {
		return fail("verification failed, nothing was run", err)
	}
	if err := hostexec.VerifyReleasePQ(pq, sums, pqSig); err != nil {
		return fail("verification failed, nothing was run", err)
	}
	bin := filepath.Join(hostexec.RunRoot, "install.sh")
	if err := os.WriteFile(bin, script, 0o700); err != nil { // the exact bytes that were hashed
		return fail("run directory not writable", err)
	}
	_, runErr := run.Run(ctx, bin, conf.Args(v), nil)
	st.FinishedAt = installer.Stamp(installer.Now())
	code := 0
	if runErr != nil {
		code = 1
		st.State, st.Detail = installer.StateFailed, "install.sh failed, see the journal of "+installer.Unit()
	} else {
		st.State = installer.StateSucceeded
	}
	st.ExitCode = &code
	if err := installer.WriteStatus(hostexec.StatusRoot, st); err != nil {
		return err
	}
	return runErr
}

// prepareRunRoot makes sure the directory is a real directory, owned by root and exactly mode (0700 run, 0755 status) (systemd creates it via
// RuntimeDirectory=; a stale or foreign one is refused).
func prepareRunRoot(dir string, mode os.FileMode) error {
	if err := os.MkdirAll(dir, mode); err != nil {
		return err
	}
	fi, err := os.Lstat(dir)
	if err != nil {
		return err
	}
	if !fi.IsDir() || fi.Mode().Perm() != mode {
		return fmt.Errorf("%s must be a real directory with mode %04o", dir, mode)
	}
	if !ownedByRoot(fi) {
		return fmt.Errorf("%s must be owned by root", dir)
	}
	return nil
}

func ownedByRoot(fi os.FileInfo) bool {
	st, ok := fi.Sys().(*syscall.Stat_t)
	return ok && st.Uid == installer.RootUID
}
