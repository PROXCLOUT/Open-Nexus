package incus

import (
	"context"
	"os"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// BC-22: after a host reboot Incus starts nothing of a service (boot.autostart=false); the boot pass of nexusd starts it after the
// same checks as every start.
func TestBootPassStartsServicesOnlyAfterTheChecks(t *testing.T) {
	m, b, _ := ociEnv(t)
	ctx := context.Background()
	deployOK(t, b, imgDeploy())
	name, cfg := onlyService(t, m)
	if cfg["boot.autostart"] != "false" || cfg[keyWant] != "true" {
		t.Fatalf("a running service: autostart %q want %q", cfg["boot.autostart"], cfg[keyWant])
	}
	reboot := func() { m.instances[name]["status"] = "Stopped" }

	reboot() // the cell is running (it autostarts), the service is not
	started, pending, err := b.StartServices(ctx)
	if err != nil || len(started) != 1 || len(pending) != 0 || m.instances[name]["status"] != "Running" {
		t.Fatalf("boot pass: %v %v %v %v", started, pending, err, m.instances[name]["status"])
	}
	if cfg["boot.autostart"] != "false" {
		t.Error("the start must not switch Incus' autostart on")
	}

	// revoked image: the boot pass does not start it
	reboot()
	setApproved(t, b)
	started, _, err = b.StartServices(ctx)
	if err != nil || len(started) != 0 || m.instances[name]["status"] == "Running" {
		t.Fatalf("an unapproved image must not start: %v %v %v", started, err, m.instances[name]["status"])
	}
	setApproved(t, b, "nginx@"+imgDigest)

	// drift: changed by hand
	cfg["raw.lxc"] = "lxc.cap.drop ="
	started, _, _ = b.StartServices(ctx)
	if len(started) != 0 || m.instances[name]["status"] == "Running" {
		t.Fatal("a drifted instance must not start")
	}
	cfg["raw.lxc"] = ociRawLXC()

	// the cell is not up yet: pending, not started, not an error
	cell := m.instances[cellA]
	cell["status"] = "Stopped"
	started, pending, err = b.StartServices(ctx)
	if err != nil || len(started) != 0 || len(pending) != 1 {
		t.Fatalf("cell down: %v %v %v", started, pending, err)
	}
	cell["status"] = "Running"

	// a service the operator stopped (want=false) stays stopped
	cfg[keyWant] = "false"
	if started, _, _ = b.StartServices(ctx); len(started) != 0 {
		t.Fatal("a service stopped on purpose must stay stopped")
	}
}

// BC-22: a hand-made boot.autostart=true is drift: the instance does not start and the start-up check halts it.
func TestAutostartOnAServiceIsDrift(t *testing.T) {
	m, b, _ := ociEnv(t)
	deployOK(t, b, imgDeploy())
	name, cfg := onlyService(t, m)
	cfg["boot.autostart"] = "true"
	rep, err := b.ReconcileServices(context.Background())
	if err != nil || len(rep.Drifted) != 1 || m.instances[name]["status"] == "Running" || cfg["boot.autostart"] != "false" {
		t.Fatalf("%+v %v %v %q", rep, err, m.instances[name]["status"], cfg["boot.autostart"])
	}
}

// BC-29: lifting a quarantine runs drift, approval and capability checks before anything is thawed.
func TestQuarantineReleaseRunsTheStartChecks(t *testing.T) {
	for _, tc := range []struct {
		name   string
		breakE func(b *Backend, cfg map[string]string)
	}{
		{"approval revoked", func(b *Backend, _ map[string]string) { setApproved(nil, b) }},
		{"drift", func(_ *Backend, cfg map[string]string) { cfg["limits.memory.swap"] = "true" }},
		{"kernel capabilities", func(b *Backend, _ map[string]string) {
			if err := os.WriteFile(b.KernelCapPath, []byte("41\n"), 0o600); err != nil {
				t.Fatal(err)
			}
		}},
	} {
		t.Run(tc.name, func(t *testing.T) {
			m, b, _ := ociEnv(t)
			ctx := context.Background()
			deployOK(t, b, imgDeploy())
			name, cfg := onlyService(t, m)
			if _, err := b.CellQuarantine(ctx, ops.CellQuarantineArgs{Name: cellA}); err != nil {
				t.Fatal(err)
			}
			tc.breakE(b, cfg)
			if _, err := b.CellRelease(ctx, ops.CellReleaseArgs{Name: cellA}); err != nil {
				t.Fatal(err)
			}
			if m.instances[name]["status"] != "Stopped" || cfg["boot.autostart"] != "false" || cfg[keyWant] != "false" || cfg[keyPrev] != "" {
				t.Errorf("must be stopped and not wanted: %v %q %q %q", m.instances[name]["status"], cfg["boot.autostart"], cfg[keyWant], cfg[keyPrev])
			}
		})
	}
}
