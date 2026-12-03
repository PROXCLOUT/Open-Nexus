package main

import (
	"context"
	"fmt"
	"os"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/hostexec"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/installer"
)

// updateRun is `nexusd update-run <version>`: the body of the transient unit opennexus-update-<version> that
// system.update.apply starts in installer mode. It runs the install.sh nexusd verified (<UpdateRoot>/<version>/) with
// the recorded options, streams its output to the journal and records the outcome in status.json. It runs outside
// nexusd's sandbox and survives nexusd being restarted by the very update it runs.
func updateRun(args []string) error {
	if len(args) != 1 || !installer.ReVersion.MatchString(args[0]) {
		return fmt.Errorf("usage: nexusd update-run <x.y.z>")
	}
	v := args[0]
	raw, err := os.ReadFile(installer.ConfPath)
	if err != nil {
		return err
	}
	conf, err := installer.ParseConf(raw)
	if err != nil {
		return err
	}
	root := hostexec.UpdateRoot
	st, ok := installer.ReadStatus(root)
	if !ok || st.Version != v || st.State != installer.StateRunning {
		return fmt.Errorf("no recorded run for %s: refusing to start", v)
	}
	_, runErr := hostexec.Exec{}.Run(context.Background(), installer.ScriptPath(root, v), conf.Args(v), nil)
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
