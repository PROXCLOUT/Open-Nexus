package incus

import (
	"context"
	"log/slog"
	"net/http"
	"net/url"
	"os"
	"sort"
	"strconv"
	"strings"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Reconciliation of container services at the start of nexusd (BC-03, BC-13) and the check of the kernel's capabilities (BC-12).

// ServiceReport says what ReconcileServices did (for the log and the tests).
type ServiceReport struct {
	Checked    []string // service instances that were looked at
	Orphans    []string // no service record of the parent cell names them: stopped, autostart off
	Drifted    []string // the config or a device left the allowlist: stopped, autostart off
	Unapproved []string // the image is not on the node's approved-images list (BC-04): stopped, autostart off
}

// ReconcileServices looks at every container-service instance once, at start-up (no deploy is running yet):
//   - an instance that the service record of its parent cell does not name (a rollback that failed, a record that was restored
//     or lost, a cell that is gone) is an ORPHAN: it is stopped and its autostart switched off. It is not deleted: it may hold the
//     only copy of data, an operator decides;
//   - an instance whose config or devices are not on the allowlist (changed by hand on the host) is stopped and kept from
//     autostart, so Incus' own start after a host reboot does not bring it back unchecked.
//
// Errors of single instances are logged and returned at the end; they never stop the others.
func (b *Backend) ReconcileServices(ctx context.Context) (ServiceReport, error) {
	var rep ServiceReport
	all, err := b.instances(ctx)
	if err != nil {
		return rep, err
	}
	byName := map[string]instance{}
	for _, in := range all {
		byName[in.Name] = in
	}
	sort.Slice(all, func(i, j int) bool { return all[i].Name < all[j].Name })
	var first error
	for _, in := range all {
		if !isService(in) {
			continue
		}
		rep.Checked = append(rep.Checked, in.Name)
		reason := ""
		if !opaqueInst.MatchString(in.Name) {
			reason = "orphan"
		} else if parent, ok := byName[in.Config[keyParent]]; !ok {
			reason = "orphan"
		} else if m, ok := b.meta(parent, in.Config[keyService]); !ok || m.Image == nil || m.Image.Instance != in.Name {
			reason = "orphan"
		} else if err := b.checkDrift(in); err != nil {
			reason = "drift"
		} else if err := b.checkApproved(in); err != nil {
			reason = "unapproved"
		}
		if reason == "" {
			continue
		}
		slog.Warn("container service instance is stopped by the start-up check", "instance", in.Name, "reason", reason, "cell", in.Config[keyParent])
		switch reason {
		case "orphan":
			rep.Orphans = append(rep.Orphans, in.Name)
		case "unapproved":
			rep.Unapproved = append(rep.Unapproved, in.Name)
		default:
			rep.Drifted = append(rep.Drifted, in.Name)
		}
		if err := b.haltInstance(ctx, in); err != nil && first == nil {
			first = err
		}
	}
	return rep, first
}

// haltInstance switches autostart off and stops the instance. patchService cannot be used: an orphan or a drifted instance does
// not pass the allowlist, and this is a plain patch of one key.
func (b *Backend) haltInstance(ctx context.Context, in instance) error {
	if err := b.patchConfig(ctx, in.Name, map[string]string{"boot.autostart": "false", keyWant: "false"}); err != nil {
		return err
	}
	if in.Status == "Stopped" {
		return nil
	}
	return b.do(ctx, http.MethodPut, "/1.0/instances/"+url.PathEscape(in.Name)+"/state", map[string]any{"action": "stop", "timeout": 60, "force": true}, nil)
}

// ---- capabilities of the kernel (BC-12) ---------------------------------------------------------------------------------

// ociKnownCaps is the number of Linux capabilities the lists ociDroppedCaps and ociKeptCaps together account for
// (CAP_CHOWN = 0 ... CAP_CHECKPOINT_RESTORE = 40, so cap_last_cap = 40). The drop is a deny list (lxc.cap.keep cannot be used,
// Incus sets lxc.cap.drop itself): a capability that a newer kernel adds would stay in the container. A kernel that knows more
// capabilities than this refuses container services until somebody has put the new one on a list.
const ociKnownCaps = 41

func (b *Backend) capLastCapPath() string {
	if b.KernelCapPath != "" {
		return b.KernelCapPath
	}
	return "/proc/sys/kernel/cap_last_cap"
}

// KernelCapsCheck reads cap_last_cap and compares it with the lists; nil means "the lists cover every capability of this kernel".
// An unreadable value fails closed.
func (b *Backend) KernelCapsCheck() error {
	data, err := os.ReadFile(b.capLastCapPath())
	if err != nil {
		return ops.Errorf(ops.CodeOCIUnsupported, "the capability count of the kernel cannot be read: container services are refused")
	}
	last, err := strconv.Atoi(strings.TrimSpace(string(data)))
	if err != nil || last < 0 {
		return ops.Errorf(ops.CodeOCIUnsupported, "the capability count of the kernel is unreadable: container services are refused")
	}
	if last+1 > ociKnownCaps {
		return ops.Errorf(ops.CodeOCIUnsupported, "this kernel has %d capabilities, the container reduction knows %d: container services are refused until the lists are extended", last+1, ociKnownCaps)
	}
	return nil
}

// reconcileServiceRoutes brings the edge routes of container services back in line with the instances (BC-02): Caddy keeps its
// routes across a restart of the edge (--resume), so after a start of the edge, of nexusd or of the whole host a route may still
// name an address that its service no longer has (an update or a delete while the edge was down, a restored configuration).
// Every route of a container service is pointed at the address of the instance its record names; a service whose instance cannot
// be verified loses its routes.
func (b *Backend) reconcileServiceRoutes(ctx context.Context) error {
	all, err := b.instances(ctx)
	if err != nil {
		return err
	}
	for _, cell := range all {
		for _, svc := range serviceNames(cell) {
			m, ok := b.meta(cell, svc)
			if !ok || m.Image == nil {
				continue
			}
			inst, err := b.ownedInstance(ctx, cell.Name, svc, m.Image.Instance)
			if err != nil {
				if oe, ok := err.(*ops.Error); ok && oe.Code == ops.CodeServiceNotFound {
					if err := b.dropServiceRoutes(ctx, cell.Name, svc); err != nil {
						return err
					}
					continue
				}
				return err
			}
			if err := b.repointServiceRoutes(ctx, cell.Name, svc, inst.Config[keyIP], m.Port, m.Image); err != nil {
				return err
			}
		}
	}
	return nil
}

// StartServices is the boot pass (BC-22): a container service never carries boot.autostart=true, so Incus does not start it after a
// host reboot before nexusd has looked at it. nexusd starts the services that should run (want=true), that are stopped, that belong
// to a cell that runs and that no cell stop or quarantine holds (prev empty), each one through startInstance with the same checks
// (drift, approval, kernel capabilities) as any start. Services whose cell is not up yet are returned as pending; a transient
// error (Incus does not answer) is returned as error; a refusal of a check is logged and final (an operator decides).
func (b *Backend) StartServices(ctx context.Context) (started, pending []string, err error) {
	all, ierr := b.instances(ctx)
	if ierr != nil {
		return nil, nil, ierr
	}
	byName := map[string]instance{}
	for _, in := range all {
		byName[in.Name] = in
	}
	sort.Slice(all, func(i, j int) bool { return all[i].Name < all[j].Name })
	for _, in := range all {
		if !isService(in) || in.Config[keyWant] != "true" || in.Status != "Stopped" || in.Config[keyPrev] != "" || !opaqueInst.MatchString(in.Name) {
			continue
		}
		parent, ok := byName[in.Config[keyParent]]
		if !ok {
			continue // orphan: ReconcileServices halts it
		}
		if parent.Status != "Running" {
			pending = append(pending, in.Name)
			continue
		}
		if serr := b.startInstance(ctx, in); serr != nil {
			if _, final := serr.(*ops.Error); final {
				slog.Warn("container service is not started at boot: it fails a check", "instance", in.Name, "err", serr)
				continue
			}
			if err == nil {
				err = serr
			}
			continue
		}
		started = append(started, in.Name)
	}
	return started, pending, err
}

// ReconcileRoutes runs the route reconcile of the edge (BC-02, BC-24b) alone and repeatedly: an edge that came back later, a restored
// Caddy configuration or a failed route re-point of a rollback are corrected within one period. No running edge, nothing to do.
func (b *Backend) ReconcileRoutes(ctx context.Context) error {
	if in, err := b.instance(ctx, edgeName); err != nil || in.Status != "Running" {
		return nil
	}
	return b.reconcileServiceRoutes(ctx)
}
