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

// updateRun is `nexusd update-run <version>`: the body of the transient unit opennexus-update-<version> that
// system.update.apply starts in installer mode. It runs outside nexusd's sandbox, so it makes the trust decision itself
// and trusts nothing nexusd (or anything else that can write nexusd's state directory) left behind, status.json
// included: it reads SHA256SUMS, SHA256SUMS.sig and install.sh from <UpdateRoot>/<version>/ once into memory, verifies
// them against the root-owned release key (signature, version binding, install.sh hash), writes exactly the verified
// bytes into its own 0700 RuntimeDirectory (hostexec.RunRoot, not writable by nexusd) and executes that copy. The
// outcome goes to status.json (information only) and the journal. One run at a time (flock).
func updateRun(args []string) error {
	if len(args) != 1 || !installer.ReVersion.MatchString(args[0]) {
		return fmt.Errorf("usage: nexusd update-run <x.y.z>")
	}
	return updateRunWith(context.Background(), hostexec.Exec{}, installer.ConfPath, installer.PubKeyPath, installer.LockPath, args[0])
}

func updateRunWith(ctx context.Context, run hostexec.Runner, confPath, pubPath, lockPath, v string) error {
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
	root := hostexec.UpdateRoot
	st, ok := installer.ReadStatus(root) // bookkeeping only (previous version, times), not a trust decision
	if !ok || st.Version != v || st.State != installer.StateRunning {
		return fmt.Errorf("no recorded run for %s: refusing to start", v)
	}
	fail := func(detail string, err error) error {
		st.FinishedAt = installer.Stamp(installer.Now())
		code := 1
		st.State, st.Detail, st.ExitCode = installer.StateFailed, detail, &code
		_ = installer.WriteStatus(root, st)
		return err
	}
	unlock, err := installer.Lock(lockPath)
	if err != nil {
		return fail("another update is running", err)
	}
	defer unlock()

	dir := filepath.Join(root, v)
	read := func(name string, limit int64) ([]byte, error) {
		data, err := os.ReadFile(filepath.Join(dir, name))
		if err == nil && int64(len(data)) > limit {
			err = fmt.Errorf("%s too large", name)
		}
		return data, err
	}
	sums, err1 := read("SHA256SUMS", 1<<20)
	sig, err2 := read("SHA256SUMS.sig", 16<<10)
	script, err3 := read("install.sh", 2<<20)
	if err := errors.Join(err1, err2, err3); err != nil {
		return fail("staged release files missing", err)
	}
	if err := prepareRunRoot(hostexec.RunRoot); err != nil {
		return fail("run directory not trusted", err)
	}
	if err := hostexec.VerifyRelease(ctx, run, hostexec.RunRoot, pub, v, sums, sig, script); err != nil {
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
		st.State, st.Detail = installer.StateFailed, "install.sh failed, see the journal of "+installer.Unit(v)
	} else {
		st.State = installer.StateSucceeded
	}
	st.ExitCode = &code
	if err := installer.WriteStatus(root, st); err != nil {
		return err
	}
	return runErr
}

// prepareRunRoot makes sure the run directory is a real directory, owned by root and 0700 (systemd creates it via
// RuntimeDirectory=; a stale or foreign one is refused).
func prepareRunRoot(dir string) error {
	if err := os.MkdirAll(dir, 0o700); err != nil {
		return err
	}
	fi, err := os.Lstat(dir)
	if err != nil {
		return err
	}
	if !fi.IsDir() || fi.Mode().Perm() != 0o700 {
		return fmt.Errorf("%s must be a real directory with mode 0700", dir)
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
