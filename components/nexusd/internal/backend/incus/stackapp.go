package incus

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/nodeapp"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Store templates with a stack app (ADR-0015, ADR-0018 addendum). NOT TESTED ON A REAL HOST: only against the Incus mock.
//
// Two pieces:
//
//   - prepareCell: before a template script runs, nexusd installs the Node.js release and the Debian packages the template asked
//     for, as root of the cell in the provisioning phase (same phase and same apt call as ensureBase and the runtime packages).
//     The package names are checked against a fixed allowlist in ops (SystemPackageAllowlist); a template script cannot install
//     anything itself because it runs as the unprivileged project user.
//   - deployStackNode: the app service of the stack. The code was built in the cell by the template's install script, so nothing is
//     fetched or unpacked; nexusd only writes the unit for the (validated) start command and verifies the health check.

// prepareCell installs what StorePrepare names. Idempotent: one marker per package set and one per Node release.
func (b *Backend) prepareCell(ctx context.Context, cell string, p *ops.StorePrepare) error {
	if p.Empty() {
		return nil
	}
	if err := b.ensureBase(ctx, cell); err != nil {
		return err
	}
	if p.Node != "" {
		if err := b.installNodeTools(ctx, cell, p.Node); err != nil {
			return err
		}
	}
	if len(p.SystemPackages) > 0 {
		names := p.Sorted()
		sum := sha256.Sum256([]byte(strings.Join(names, " ")))
		marker := "/var/lib/opennexus/rt-syspkgs-" + hex.EncodeToString(sum[:8])
		if err := b.apt(ctx, cell, marker, names...); err != nil {
			return err
		}
	}
	return nil
}

// deployStackNode is deployNodeRuntime for a.Source.Stack: the release is the project directory itself.
func (b *Backend) deployStackNode(ctx context.Context, in instance, a ops.DeployArgs, hc ops.HealthCheck) (ops.DeployResult, error) {
	cell, svc, port := a.Cell, a.Service, *a.Port
	n := a.Node
	if n == nil {
		return ops.DeployResult{}, ops.Errorf(ops.CodeOpInvalid, "runtime node requires node")
	}
	if _, ok := a.Env.Flat["PORT"]; ok {
		return ops.DeployResult{}, ops.Errorf(ops.CodeArgsInvalid, "env must not set PORT: the platform sets it")
	}
	if err := b.ensureBase(ctx, cell); err != nil {
		return ops.DeployResult{}, err
	}
	binDir, err := b.nodeBinDir(ctx, cell, n.Version)
	if err != nil {
		return ops.DeployResult{}, err
	}
	envBody, err := envFile(a.Env)
	if err != nil {
		return ops.DeployResult{}, err
	}
	script := n.StartCommand[0]
	if script == "sh" {
		script = n.StartCommand[1]
	} else if s := nodeapp.StartScript(n.StartCommand); s != "" {
		script = nodeapp.StackRoot + "/" + s
	}
	if !b.test(ctx, cell, "-f", script) {
		return ops.DeployResult{}, ops.Errorf(ops.CodeArgsInvalid, "the start file %s does not exist in the cell (the install script of the template must create it)", script)
	}
	if err := b.putFile(ctx, cell, envDir+"/"+svc+".env", []byte(envBody), "0600", 0, 0); err != nil {
		return ops.DeployResult{}, err
	}
	nodeEnv := n.NodeEnv
	if nodeEnv == "" {
		nodeEnv = "production"
	}
	unit := unitName(svc)
	sc := func(args ...string) error {
		_, err := b.run(ctx, cell, append([]string{"/usr/bin/systemctl"}, args...), execOpts{})
		return err
	}
	rev := newRevision()
	_, hadBefore := b.meta(in, svc)
	if err := b.putFile(ctx, cell, "/etc/systemd/system/"+unit, []byte(nodeUnitFile(svc, nodeapp.StackRoot, port, nodeEnv, binDir, n.StartCommand)), "0644", 0, 0); err != nil {
		return ops.DeployResult{}, err
	}
	for _, step := range [][]string{{"daemon-reload"}, {"enable", unit}, {"restart", unit}} {
		if err := sc(step...); err != nil {
			return ops.DeployResult{}, err
		}
	}
	ok, observed := b.verify(ctx, in.Config[keyIP], port, hc, b.wait, hc.ObserveSeconds)
	if !ok {
		if !hadBefore { // a first start that does not answer is not left running
			_, _ = b.exec(ctx, cell, []string{"/usr/bin/systemctl", "stop", unit}, execOpts{})
		}
		return ops.DeployResult{Revision: rev, Outcome: "rolled_back", Verified: false, ObservedFor: observed}, nil
	}
	m := svcMeta{Kind: "app", Runtime: "node", StackApp: true, Label: a.Label, Port: port, Revision: rev, Units: []string{unit}, HealthPath: hc.Path, HealthCode: hc.ExpectedStatus,
		StartedAt: time.Now().UTC().Format(time.RFC3339)}
	if err := b.saveMeta(ctx, cell, svc, m); err != nil {
		return ops.DeployResult{}, err
	}
	return ops.DeployResult{Revision: rev, Outcome: "switched", Verified: true, ObservedFor: hc.ObserveSeconds, Restarts: b.restarts(ctx, cell, unit)}, nil
}
