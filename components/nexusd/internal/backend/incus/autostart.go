package incus

import (
	"context"
	"sort"
	"strconv"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Autostart after a reboot ("OpenNexus startet immer automatisch").
//
// Incus starts every instance with boot.autostart=true when its daemon starts, highest boot.autostart.priority first,
// waiting boot.autostart.delay seconds after each. Platform cells come before project cells (the edge and the panel
// first: everything else is reached through them). The keys are written at create time (createInstance) and re-applied
// by ReconcileAutostart whenever nexusd starts, so cells made by an older nexusd get them too.
//
// The operator's intent is the value of boot.autostart itself: cell.stop, cell.delete, quarantine and a pending
// deletion set it to false, and nothing here ever turns a stopped cell's false back to true. Only a RUNNING cell is
// switched to true (it is running, so somebody wants it running).
const (
	keyAutoPrio  = "boot.autostart.priority"
	keyAutoDelay = "boot.autostart.delay"
	keyAutoOn    = "boot.autostart"
)

// autostartTuning returns priority and delay (seconds) for a role; role "" is a project cell.
func autostartTuning(role string) (prio, delay int) {
	switch role {
	case "edge":
		return 100, 5
	case "panel":
		return 90, 15 // PostgreSQL, PHP-FPM, Caddy and the worker come up in the cell
	case "dns":
		return 80, 2
	case "ssh":
		return 70, 2
	case "mail":
		return 60, 5
	case "scan":
		return 50, 2
	case "ai":
		return 40, 2
	case "":
		return 10, 1
	default:
		return 30, 2
	}
}

// autostartConfig is the pair of keys for a new instance.
func autostartConfig(role string) map[string]string {
	p, d := autostartTuning(role)
	return map[string]string{keyAutoPrio: strconv.Itoa(p), keyAutoDelay: strconv.Itoa(d)}
}

// AutostartReport says what ReconcileAutostart changed (for the log and the tests).
type AutostartReport struct {
	Tuned    []string // priority/delay keys added
	Enabled  []string // running cells whose boot.autostart was not true
	Disabled []string // marked cells (pending deletion, quarantine) whose boot.autostart was not false
	Skipped  []string // stopped cells that stay stopped on purpose
}

// ours reports whether an instance is a project or platform cell of this nexusd.
func ours(in instance) bool {
	return (in.Config[keyIsol] != "" || in.Config[keyRole] != "") && in.Config[keyTemp] == ""
}

// ReconcileAutostart brings boot.autostart, .priority and .delay of all cells to the rule above. Idempotent; call it
// at start-up (after the firewall is back).
func (b *Backend) ReconcileAutostart(ctx context.Context) (AutostartReport, error) {
	var rep AutostartReport
	all, err := b.instances(ctx)
	if err != nil {
		return rep, err
	}
	sort.Slice(all, func(i, j int) bool { return all[i].Name < all[j].Name })
	for _, in := range all {
		if !ours(in) {
			continue
		}
		patch := map[string]string{}
		for k, v := range autostartConfig(in.Config[keyRole]) {
			if _, ok := in.Config[k]; !ok { // an operator's own value stays
				patch[k] = v
			}
		}
		if len(patch) > 0 {
			rep.Tuned = append(rep.Tuned, in.Name)
		}
		cur := in.Config[keyAutoOn]
		switch {
		case in.Config[keyPurge] != "" || in.Config[keyQuar] != "":
			if cur != "false" {
				patch[keyAutoOn] = "false"
				rep.Disabled = append(rep.Disabled, in.Name)
			}
		case in.Status == "Running":
			if cur != "true" {
				patch[keyAutoOn] = "true"
				rep.Enabled = append(rep.Enabled, in.Name)
			}
		default: // stopped: a recorded intent (cell.stop writes "false") is kept. Without one the cell stopped because the
			// host went down (found on the first real host: after an OOM crash active customer cells were marked "stopped
			// on purpose" and stayed down after the next reboot) - it should run.
			if cur == "" {
				patch[keyAutoOn] = "true"
				rep.Enabled = append(rep.Enabled, in.Name)
			} else if cur != "true" {
				rep.Skipped = append(rep.Skipped, in.Name)
			}
		}
		if len(patch) > 0 {
			if err := b.patchConfig(ctx, in.Name, patch); err != nil {
				return rep, err
			}
		}
	}
	return rep, nil
}

// StartStopped starts cells that are stopped although boot.autostart=true (Incus failed to start them, or they
// crashed after its own start-up pass), platform cells first. Call it once, a while after start-up, so it does not
// race the Incus start-up pass. An error of one cell is returned at the end but never stops the others.
func (b *Backend) StartStopped(ctx context.Context) ([]string, error) {
	all, err := b.instances(ctx)
	if err != nil {
		return nil, err
	}
	var todo []instance
	for _, in := range all {
		if ours(in) && in.Status == "Stopped" && in.Config[keyAutoOn] == "true" && in.Config[keyPurge] == "" && in.Config[keyQuar] == "" {
			todo = append(todo, in)
		}
	}
	prio := func(in instance) int { p, _ := strconv.Atoi(in.Config[keyAutoPrio]); return p }
	sort.SliceStable(todo, func(i, j int) bool {
		if pi, pj := prio(todo[i]), prio(todo[j]); pi != pj {
			return pi > pj
		}
		return todo[i].Name < todo[j].Name
	})
	var started []string
	var first error
	for _, in := range todo {
		if _, err := b.action(ctx, in.Name, "start"); err != nil {
			if first == nil {
				first = ops.Errorf(ops.CodeBackend, "autostart %s: %v", in.Name, err)
			}
			continue
		}
		started = append(started, in.Name)
		d, _ := strconv.Atoi(in.Config[keyAutoDelay])
		b.sleep(time.Duration(d) * time.Second)
	}
	return started, first
}
