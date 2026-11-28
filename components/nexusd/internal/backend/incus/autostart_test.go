package incus

import (
	"context"
	"reflect"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

func cfgOf(m *mockIncus, name string) map[string]string {
	return m.instances[name]["config"].(map[string]string)
}

// Autostart keys exist from the first moment: platform cells start before project cells.
func TestAutostartKeysSetOnCreate(t *testing.T) {
	m, b := newMock(t)
	ctx := context.Background()
	createCell(t, b, cellA)
	for role, ip := range map[string]string{"edge": "10.77.0.2", "panel": "10.77.0.7"} {
		if err := b.createInstance(ctx, instanceSpec{Name: "p-" + role, Role: role, IP: ip, Limits: lim}); err != nil {
			t.Fatal(err)
		}
	}
	want := map[string][3]string{
		cellA:     {"true", "10", "1"},
		"p-edge":  {"true", "100", "5"},
		"p-panel": {"true", "90", "15"},
	}
	for name, w := range want {
		c := cfgOf(m, name)
		if got := [3]string{c["boot.autostart"], c["boot.autostart.priority"], c["boot.autostart.delay"]}; got != w {
			t.Errorf("%s: %v, want %v", name, got, w)
		}
	}
	for role := range map[string]bool{"edge": true, "panel": true, "dns": true, "ssh": true, "mail": true, "scan": true, "ai": true} {
		if p, _ := autostartTuning(role); p <= 10 {
			t.Errorf("platform role %s must outrank project cells", role)
		}
	}
}

// Reconcile at start: old cells get the keys, running cells autostart, a deliberately stopped cell stays stopped.
func TestReconcileAutostart(t *testing.T) {
	m, b := newMock(t)
	ctx := context.Background()
	createCell(t, b, cellA) // running, will be stripped (older nexusd)
	createCell(t, b, cellB) // stopped on purpose
	if _, err := b.CellStop(ctx, ops.CellRef{Name: cellB}); err != nil {
		t.Fatal(err)
	}
	if err := b.createInstance(ctx, instanceSpec{Name: "p-edge", Role: "edge", IP: "10.77.0.2", Limits: lim}); err != nil {
		t.Fatal(err)
	}
	m.instances["p-edge"]["status"] = "Running"
	ca := cfgOf(m, cellA)
	delete(ca, "boot.autostart.priority")
	delete(ca, "boot.autostart.delay")
	ca["boot.autostart"] = "false"                      // e.g. started by hand with incus start
	cfgOf(m, "p-edge")["boot.autostart.priority"] = "5" // the operator's own value stays
	// a foreign instance and a temp export are not ours
	m.instances["other"] = map[string]any{"name": "other", "status": "Stopped", "type": "container", "config": map[string]string{}, "expanded_devices": map[string]any{}}
	m.instances["exp"] = map[string]any{"name": "exp", "status": "Stopped", "type": "container", "config": map[string]string{keyIsol: "x", keyTemp: "export", "boot.autostart": "false"}, "expanded_devices": map[string]any{}}

	for i := 0; i < 2; i++ { // idempotent
		rep, err := b.ReconcileAutostart(ctx)
		if err != nil {
			t.Fatal(err)
		}
		if i == 0 && (!reflect.DeepEqual(rep.Enabled, []string{cellA}) || !reflect.DeepEqual(rep.Tuned, []string{cellA})) {
			t.Errorf("first run: %+v", rep)
		}
		if i == 1 && (len(rep.Enabled)+len(rep.Tuned)+len(rep.Disabled) != 0) {
			t.Errorf("second run must change nothing: %+v", rep)
		}
	}
	if c := cfgOf(m, cellA); c["boot.autostart"] != "true" || c["boot.autostart.priority"] != "10" || c["boot.autostart.delay"] != "1" {
		t.Errorf("cellA: %v", c)
	}
	if got := cfgOf(m, cellB)["boot.autostart"]; got != "false" {
		t.Errorf("a deliberately stopped cell must stay off, got %q", got)
	}
	if got := cfgOf(m, "p-edge")["boot.autostart.priority"]; got != "5" {
		t.Errorf("operator value overwritten: %q", got)
	}
	if _, ok := cfgOf(m, "other")["boot.autostart"]; ok {
		t.Error("foreign instances are not touched")
	}
	if cfgOf(m, "exp")["boot.autostart"] != "false" || m.instances["exp"]["status"] != "Stopped" {
		t.Error("temp export instances are not touched")
	}
}

// A cell marked for deletion or quarantined never autostarts, even if the flag says so.
func TestReconcileAutostartMarkedCellsStayOff(t *testing.T) {
	m, b := newMock(t)
	ctx := context.Background()
	createCell(t, b, cellA)
	createCell(t, b, cellB)
	m.instances[cellA]["status"] = "Stopped"
	m.instances[cellB]["status"] = "Stopped"
	cfgOf(m, cellA)[keyPurge] = "2099-01-01T00:00:00Z"
	cfgOf(m, cellB)[keyQuar] = "{}"
	rep, err := b.ReconcileAutostart(ctx)
	if err != nil {
		t.Fatal(err)
	}
	if len(rep.Disabled) != 2 || cfgOf(m, cellA)["boot.autostart"] != "false" || cfgOf(m, cellB)["boot.autostart"] != "false" {
		t.Errorf("%+v %v %v", rep, cfgOf(m, cellA), cfgOf(m, cellB))
	}
	if started, err := b.StartStopped(ctx); err != nil || len(started) != 0 {
		t.Errorf("marked cells are never started: %v %v", started, err)
	}
}

// StartStopped: only stopped cells with autostart=true, platform before project, none that were stopped on purpose.
func TestStartStoppedRespectsIntentAndOrder(t *testing.T) {
	m, b := newMock(t)
	ctx := context.Background()
	createCell(t, b, cellA) // crashed: stopped, autostart true
	createCell(t, b, cellB) // stopped on purpose
	if err := b.createInstance(ctx, instanceSpec{Name: "p-edge", Role: "edge", IP: "10.77.0.2", Limits: lim}); err != nil {
		t.Fatal(err)
	}
	m.instances[cellA]["status"] = "Stopped"
	m.instances["p-edge"]["status"] = "Stopped"
	if _, err := b.CellStop(ctx, ops.CellRef{Name: cellB}); err != nil {
		t.Fatal(err)
	}
	var slept []time.Duration
	b.sleep = func(d time.Duration) { slept = append(slept, d) }
	started, err := b.StartStopped(ctx)
	if err != nil {
		t.Fatal(err)
	}
	if !reflect.DeepEqual(started, []string{"p-edge", cellA}) {
		t.Fatalf("started %v, want edge first then cellA", started)
	}
	if m.instances[cellB]["status"] != "Stopped" || cfgOf(m, cellB)["boot.autostart"] != "false" {
		t.Error("deliberately stopped cell was started")
	}
	if m.instances["p-edge"]["status"] != "Running" || m.instances[cellA]["status"] != "Running" {
		t.Error("cells not running")
	}
	if !reflect.DeepEqual(slept, []time.Duration{5 * time.Second, time.Second}) {
		t.Errorf("boot.autostart.delay not honoured: %v", slept)
	}
}

// Real host: after an OOM crash active customer cells were Stopped without a recorded intent (older nexusd never wrote
// boot.autostart); the first reconcile marked them "stopped on purpose" and they stayed down after the next reboot.
// Without a recorded intent a stopped cell must come back; cell.stop/cell.start record the intent.
func TestReconcileAutostartCrashStoppedCellsComeBack(t *testing.T) {
	m, b := newMock(t)
	ctx := context.Background()
	createCell(t, b, cellA)
	m.instances[cellA]["status"] = "Stopped"
	delete(cfgOf(m, cellA), "boot.autostart") // older nexusd: no key at all
	rep, err := b.ReconcileAutostart(ctx)
	if err != nil {
		t.Fatal(err)
	}
	if cfgOf(m, cellA)["boot.autostart"] != "true" || !reflect.DeepEqual(rep.Enabled, []string{cellA}) {
		t.Fatalf("crash-stopped cell without intent must autostart: %v %+v", cfgOf(m, cellA), rep)
	}
	if _, err := b.CellStop(ctx, ops.CellRef{Name: cellA}); err != nil {
		t.Fatal(err)
	}
	if cfgOf(m, cellA)["boot.autostart"] != "false" {
		t.Fatal("cell.stop must record the intent")
	}
	if _, err := b.CellStart(ctx, ops.CellRef{Name: cellA}); err != nil {
		t.Fatal(err)
	}
	if cfgOf(m, cellA)["boot.autostart"] != "true" {
		t.Fatal("cell.start must record the intent")
	}
}
