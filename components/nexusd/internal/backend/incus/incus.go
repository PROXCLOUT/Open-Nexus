// Package incus implements the backend on top of the Incus REST API (unix
// socket) and the Caddy admin API.
//
// UNTESTED SKELETON: compile-only until Stufe 0 on a real host. Operations
// that are not implemented yet return backend.error.
package incus

import (
	"bytes"
	"context"
	"crypto/rand"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/url"
	"os"
	"path"
	"runtime"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/backend"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/backend/caddy"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/node"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

const (
	baseImage   = "opennexus-base" // local image alias used for new cells
	keyIsol     = "user.opennexus.isolation"
	keyLabelPre = "user.opennexus.snapshot."
	keyCellName = "user.opennexus.label"
	keyPurge    = "user.opennexus.purge_after"
	keyEgress   = "user.opennexus.egress"
)

// Backend talks to Incus and Caddy.
type Backend struct {
	// Unsupported answers the fortress operations that are not written yet
	// (clone, quarantine, baseline, ...): backend.error until Stufe 0.
	backend.Unsupported

	http  *http.Client
	caddy *caddy.Client

	// NodeDir holds the node identity (keys, join state); Mode is
	// "standalone" or "worker". Both are set by main.
	NodeDir string
	Mode    string
}

// New connects to the Incus unix socket and the Caddy admin API.
func New(socket, caddyURL string) *Backend {
	return &Backend{
		http: &http.Client{Transport: &http.Transport{
			DialContext: func(ctx context.Context, _, _ string) (net.Conn, error) {
				return (&net.Dialer{}).DialContext(ctx, "unix", socket)
			},
		}},
		caddy: caddy.New(caddyURL),
	}
}

type statusError struct {
	status int
	msg    string
}

func (e *statusError) Error() string { return e.msg }

type envelope struct {
	Type      string          `json:"type"`
	Error     string          `json:"error"`
	Metadata  json.RawMessage `json:"metadata"`
	Operation string          `json:"operation"`
}

// do performs an Incus call and waits for async operations. out may be nil.
func (b *Backend) do(ctx context.Context, method, p string, in, out any) error {
	var body io.Reader
	if in != nil {
		data, err := json.Marshal(in)
		if err != nil {
			return err
		}
		body = bytes.NewReader(data)
	}
	req, err := http.NewRequestWithContext(ctx, method, "http://incus"+p, body)
	if err != nil {
		return err
	}
	resp, err := b.http.Do(req)
	if err != nil {
		return err
	}
	defer resp.Body.Close()
	var env envelope
	if err := json.NewDecoder(io.LimitReader(resp.Body, 8<<20)).Decode(&env); err != nil {
		return fmt.Errorf("incus %s %s: %w", method, p, err)
	}
	if resp.StatusCode >= 400 || env.Type == "error" {
		return &statusError{resp.StatusCode, fmt.Sprintf("incus %s %s: %s", method, p, env.Error)}
	}
	if env.Type == "async" {
		// wait for completion; the operation URL is /1.0/operations/<id>
		return b.do(ctx, http.MethodGet, env.Operation+"/wait?timeout=120", nil, nil)
	}
	if out != nil {
		return json.Unmarshal(env.Metadata, out)
	}
	return nil
}

// mapNotFound turns an Incus 404 into the given op error.
func mapNotFound(err error, code, msg string) error {
	if se, ok := err.(*statusError); ok && se.status == http.StatusNotFound {
		return ops.Errorf(code, "%s", msg)
	}
	return err
}

func notImplemented(what string) error {
	return ops.Errorf(ops.CodeBackend, "%s not implemented in incus backend", what)
}

type instance struct {
	Name            string                       `json:"name"`
	Status          string                       `json:"status"`
	Type            string                       `json:"type"`
	CreatedAt       time.Time                    `json:"created_at"`
	Config          map[string]string            `json:"config"`
	ExpandedDevices map[string]map[string]string `json:"expanded_devices"`
}

func (i instance) cell() ops.Cell {
	c := ops.Cell{
		Name: i.Name, Label: i.Config[keyCellName], State: "stopped", Isolation: i.Config[keyIsol],
		Egress: ops.Egress{Mode: "default", Allow: []string{}}, CreatedAt: i.CreatedAt.UTC().Format(time.RFC3339),
	}
	if i.Status == "Running" {
		c.State = "running"
	}
	if pa := i.Config[keyPurge]; pa != "" {
		c.State, c.PurgeAfter = "pending_deletion", &pa
	}
	c.Limits.CPU, _ = strconv.Atoi(i.Config["limits.cpu"])
	var mb, gb int
	fmt.Sscanf(i.Config["limits.memory"], "%dMiB", &mb)
	fmt.Sscanf(i.ExpandedDevices["root"]["size"], "%dGiB", &gb)
	c.Limits.MemoryMB, c.Limits.DiskGB = mb, gb
	return c
}

func (b *Backend) instance(ctx context.Context, name string) (instance, error) {
	var in instance
	err := b.do(ctx, http.MethodGet, "/1.0/instances/"+url.PathEscape(name), nil, &in)
	return in, mapNotFound(err, ops.CodeCellNotFound, fmt.Sprintf("cell '%s' not found", name))
}

// HostInfo reports host data from /proc.
func (b *Backend) HostInfo(context.Context, ops.NoArgs) (ops.HostInfo, error) {
	host, _ := os.Hostname()
	info := ops.HostInfo{Hostname: host, Version: ops.DefaultVersion, Channel: ops.DefaultChannel, Backend: "incus"}
	info.CPUCount = runtime.NumCPU()
	if data, err := os.ReadFile("/proc/uptime"); err == nil {
		f, _ := strconv.ParseFloat(strings.Fields(string(data))[0], 64)
		info.UptimeSeconds = int64(f)
	}
	if data, err := os.ReadFile("/proc/meminfo"); err == nil {
		var total, avail int
		for _, l := range strings.Split(string(data), "\n") {
			fmt.Sscanf(l, "MemTotal: %d kB", &total)
			fmt.Sscanf(l, "MemAvailable: %d kB", &avail)
		}
		info.MemoryTotalMB, info.MemoryUsedMB = total/1024, (total-avail)/1024
	}
	return info, nil
}

// HostHealth checks that Incus and Caddy answer.
func (b *Backend) HostHealth(ctx context.Context, _ ops.NoArgs) (ops.HostHealth, error) {
	h := ops.HostHealth{OK: true}
	add := func(name string, err error) {
		c := ops.Check{Name: name, OK: err == nil, Detail: "ok"}
		if err != nil {
			c.Detail, h.OK = err.Error(), false
		}
		h.Checks = append(h.Checks, c)
	}
	add("incus", b.do(ctx, http.MethodGet, "/1.0", nil, nil))
	_, err := b.caddy.List(ctx)
	add("caddy", err)
	return h, nil
}

// CellCreate creates and starts an instance from the base image.
func (b *Backend) CellCreate(ctx context.Context, a ops.CellCreateArgs) (ops.Cell, error) {
	_, err := b.instance(ctx, a.Name)
	if err == nil {
		return ops.Cell{}, ops.Errorf(ops.CodeCellExists, "cell '%s' already exists", a.Name)
	}
	if oe, ok := err.(*ops.Error); !ok || oe.Code != ops.CodeCellNotFound {
		return ops.Cell{}, err // not "does not exist": do not create blindly
	}
	typ := "container"
	if a.Isolation != "standard" {
		typ = "virtual-machine"
	}
	body := map[string]any{
		"name":   a.Name,
		"type":   typ,
		"source": map[string]any{"type": "image", "alias": baseImage},
		"config": map[string]string{
			"limits.cpu":    strconv.Itoa(a.Limits.CPU),
			"limits.memory": fmt.Sprintf("%dMiB", a.Limits.MemoryMB),
			keyIsol:         a.Isolation,
			keyCellName:     a.Label,
		},
		"devices": map[string]any{"root": map[string]string{
			"type": "disk", "path": "/", "pool": "default", "size": fmt.Sprintf("%dGiB", a.Limits.DiskGB),
		}},
	}
	if err := b.do(ctx, http.MethodPost, "/1.0/instances", body, nil); err != nil {
		return ops.Cell{}, err
	}
	return b.CellStart(ctx, ops.CellRef{Name: a.Name})
}

// PurgeGrace is the time between cell.delete and the earliest cell.purge.
var PurgeGrace = 7 * 24 * time.Hour

// CellDelete only marks: stop the instance and record purgeAfter. The data
// stays until cell.purge (UNTESTED; network cut-off is still missing).
func (b *Backend) CellDelete(ctx context.Context, a ops.CellRef) (ops.CellDeleteResult, error) {
	in, err := b.instance(ctx, a.Name)
	if err != nil {
		return ops.CellDeleteResult{}, err
	}
	if in.Status == "Running" {
		if _, err := b.CellStop(ctx, a); err != nil {
			return ops.CellDeleteResult{}, err
		}
	}
	after := time.Now().Add(PurgeGrace).UTC().Format(time.RFC3339)
	err = b.do(ctx, http.MethodPatch, "/1.0/instances/"+url.PathEscape(a.Name),
		map[string]any{"config": map[string]string{keyPurge: after}}, nil)
	return ops.CellDeleteResult{State: "pending_deletion", PurgeAfter: after}, err
}

func (b *Backend) action(ctx context.Context, name, action string) (ops.Cell, error) {
	if _, err := b.instance(ctx, name); err != nil {
		return ops.Cell{}, err
	}
	err := b.do(ctx, http.MethodPut, "/1.0/instances/"+url.PathEscape(name)+"/state",
		map[string]any{"action": action, "timeout": 60}, nil)
	if err != nil {
		return ops.Cell{}, err
	}
	in, err := b.instance(ctx, name)
	return in.cell(), err
}

// CellStart starts an instance (refused while quarantined or pending deletion
// is still to be implemented here, see the fake backend for the behaviour).
func (b *Backend) CellStart(ctx context.Context, a ops.CellRef) (ops.Cell, error) {
	return b.action(ctx, a.Name, "start")
}

// CellStop stops an instance.
func (b *Backend) CellStop(ctx context.Context, a ops.CellRef) (ops.Cell, error) {
	return b.action(ctx, a.Name, "stop")
}

// CellList lists instances that carry the nexusd isolation marker.
func (b *Backend) CellList(ctx context.Context, _ ops.NoArgs) (ops.CellList, error) {
	var all []instance
	if err := b.do(ctx, http.MethodGet, "/1.0/instances?recursion=2", nil, &all); err != nil {
		return ops.CellList{}, err
	}
	out := ops.CellList{Cells: []ops.Cell{}}
	for _, in := range all {
		if in.Config[keyIsol] != "" {
			out.Cells = append(out.Cells, in.cell())
		}
	}
	sort.Slice(out.Cells, func(i, j int) bool { return out.Cells[i].Name < out.Cells[j].Name })
	return out, nil
}

// RouteSet delegates to Caddy after checking the cell exists.
func (b *Backend) RouteSet(ctx context.Context, a ops.RouteSetArgs) (ops.Route, error) {
	if _, err := b.instance(ctx, a.Cell); err != nil {
		return ops.Route{}, err
	}
	return b.caddy.Set(ctx, a)
}

// RouteDelete delegates to Caddy.
func (b *Backend) RouteDelete(ctx context.Context, a ops.RouteDeleteArgs) (ops.Empty, error) {
	return ops.Empty{}, b.caddy.Delete(ctx, a.Host)
}

// RouteList delegates to Caddy.
func (b *Backend) RouteList(ctx context.Context, _ ops.NoArgs) (ops.RouteList, error) {
	r, err := b.caddy.List(ctx)
	return ops.RouteList{Routes: r}, err
}

// SnapshotCreate creates an Incus snapshot; the label is kept in instance
// config. a.Quiesce (N6) is not wired up yet: snapshots are "crash" consistent.
func (b *Backend) SnapshotCreate(ctx context.Context, a ops.SnapshotCreateArgs) (ops.Snapshot, error) {
	if _, err := b.instance(ctx, a.Cell); err != nil {
		return ops.Snapshot{}, err
	}
	rnd := make([]byte, 4)
	if _, err := rand.Read(rnd); err != nil {
		return ops.Snapshot{}, err
	}
	id := "snap-" + hex.EncodeToString(rnd)
	p := "/1.0/instances/" + url.PathEscape(a.Cell)
	if err := b.do(ctx, http.MethodPost, p+"/snapshots", map[string]any{"name": id, "stateful": false}, nil); err != nil {
		return ops.Snapshot{}, err
	}
	if err := b.do(ctx, http.MethodPatch, p, map[string]any{"config": map[string]string{keyLabelPre + id: a.Label}}, nil); err != nil {
		return ops.Snapshot{}, err
	}
	l, err := b.SnapshotList(ctx, ops.SnapshotListArgs{Cell: a.Cell})
	if err != nil {
		return ops.Snapshot{}, err
	}
	for _, s := range l.Snapshots {
		if s.ID == id {
			return s, nil
		}
	}
	return ops.Snapshot{}, ops.Errorf(ops.CodeBackend, "snapshot vanished after creation")
}

// SnapshotList lists snapshots of a cell.
func (b *Backend) SnapshotList(ctx context.Context, a ops.SnapshotListArgs) (ops.SnapshotList, error) {
	in, err := b.instance(ctx, a.Cell)
	if err != nil {
		return ops.SnapshotList{}, err
	}
	var raw []struct {
		Name      string    `json:"name"`
		CreatedAt time.Time `json:"created_at"`
		Size      int64     `json:"size"`
	}
	if err := b.do(ctx, http.MethodGet, "/1.0/instances/"+url.PathEscape(a.Cell)+"/snapshots?recursion=1", nil, &raw); err != nil {
		return ops.SnapshotList{}, err
	}
	out := ops.SnapshotList{Snapshots: []ops.Snapshot{}}
	for _, s := range raw {
		id := path.Base(s.Name)
		out.Snapshots = append(out.Snapshots, ops.Snapshot{
			ID: id, Cell: a.Cell, Label: in.Config[keyLabelPre+id],
			CreatedAt: s.CreatedAt.UTC().Format(time.RFC3339), SizeBytes: s.Size, Consistency: "crash",
		})
	}
	return out, nil
}

// SnapshotRestore takes a pre-restore snapshot first, then restores.
func (b *Backend) SnapshotRestore(ctx context.Context, a ops.SnapshotRef) (ops.RestoreResult, error) {
	if err := b.checkSnapshot(ctx, a); err != nil {
		return ops.RestoreResult{}, err
	}
	pre, err := b.SnapshotCreate(ctx, ops.SnapshotCreateArgs{Cell: a.Cell, Label: "pre-restore"})
	if err != nil {
		return ops.RestoreResult{}, err
	}
	err = b.do(ctx, http.MethodPut, "/1.0/instances/"+url.PathEscape(a.Cell), map[string]any{"restore": a.ID}, nil)
	return ops.RestoreResult{PreRestoreSnapshotID: pre.ID}, err
}

// SnapshotDelete deletes a snapshot.
func (b *Backend) SnapshotDelete(ctx context.Context, a ops.SnapshotRef) (ops.Empty, error) {
	if err := b.checkSnapshot(ctx, a); err != nil {
		return ops.Empty{}, err
	}
	return ops.Empty{}, b.do(ctx, http.MethodDelete, "/1.0/instances/"+url.PathEscape(a.Cell)+"/snapshots/"+url.PathEscape(a.ID), nil, nil)
}

func (b *Backend) checkSnapshot(ctx context.Context, a ops.SnapshotRef) error {
	l, err := b.SnapshotList(ctx, ops.SnapshotListArgs{Cell: a.Cell})
	if err != nil {
		return err
	}
	for _, s := range l.Snapshots {
		if s.ID == a.ID {
			return nil
		}
	}
	return ops.Errorf(ops.CodeSnapshotNotFound, "snapshot '%s' not found in cell '%s'", a.ID, a.Cell)
}

// Everything below is not implemented yet (UNTESTED SKELETON).

// WorkloadDeploy is not implemented yet.
func (b *Backend) WorkloadDeploy(context.Context, ops.DeployArgs) (ops.DeployResult, error) {
	return ops.DeployResult{}, notImplemented("workload.deploy")
}

// WorkloadLogs is not implemented yet.
func (b *Backend) WorkloadLogs(context.Context, ops.LogsArgs) (ops.LogsResult, error) {
	return ops.LogsResult{}, notImplemented("workload.logs")
}

// WorkloadStart is not implemented yet.
func (b *Backend) WorkloadStart(context.Context, ops.ServiceRef) (ops.WorkloadStatus, error) {
	return ops.WorkloadStatus{}, notImplemented("workload.start")
}

// WorkloadStop is not implemented yet.
func (b *Backend) WorkloadStop(context.Context, ops.ServiceRef) (ops.WorkloadStatus, error) {
	return ops.WorkloadStatus{}, notImplemented("workload.stop")
}

// WorkloadRestart is not implemented yet.
func (b *Backend) WorkloadRestart(context.Context, ops.RestartArgs) (ops.WorkloadStatus, error) {
	return ops.WorkloadStatus{}, notImplemented("workload.restart")
}

// WorkloadStatus is not implemented yet.
func (b *Backend) WorkloadStatus(context.Context, ops.ServiceRef) (ops.WorkloadStatus, error) {
	return ops.WorkloadStatus{}, notImplemented("workload.status")
}

// WorkloadDelete is not implemented yet.
func (b *Backend) WorkloadDelete(context.Context, ops.WorkloadDeleteArgs) (ops.Empty, error) {
	return ops.Empty{}, notImplemented("workload.delete")
}

// DatabaseCreate is not implemented yet.
func (b *Backend) DatabaseCreate(context.Context, ops.DatabaseCreateArgs) (ops.DatabaseCreateResult, error) {
	return ops.DatabaseCreateResult{}, notImplemented("database.create")
}

// DatabaseDelete is not implemented yet.
func (b *Backend) DatabaseDelete(context.Context, ops.ServiceRef) (ops.Empty, error) {
	return ops.Empty{}, notImplemented("database.delete")
}

// DatabaseRotatePassword is not implemented yet.
func (b *Backend) DatabaseRotatePassword(context.Context, ops.ServiceRef) (ops.RotateResult, error) {
	return ops.RotateResult{}, notImplemented("database.rotate_password")
}

// CellExport is not implemented yet.
func (b *Backend) CellExport(context.Context, ops.ExportArgs) (ops.ExportResult, error) {
	return ops.ExportResult{}, notImplemented("cell.export")
}

// CellImport is not implemented yet.
func (b *Backend) CellImport(context.Context, ops.ImportArgs) (ops.Cell, error) {
	return ops.Cell{}, notImplemented("cell.import")
}

// OpenExport is not implemented yet.
func (b *Backend) OpenExport(string, string) ([]byte, error) {
	return nil, notImplemented("exports")
}

// NodeInfo reports the node identity from NodeDir (set by main) and host data.
func (b *Backend) NodeInfo(context.Context, ops.NoArgs) (ops.NodeInfo, error) {
	mode := b.Mode
	if mode == "" {
		mode = "standalone"
	}
	info, err := node.Info(b.NodeDir, mode)
	if err != nil {
		return info, err
	}
	info.Backend = "incus"
	return info, nil
}

// SystemUpdateApply is not implemented yet.
func (b *Backend) SystemUpdateApply(context.Context, ops.UpdateArgs) (ops.UpdateResult, error) {
	return ops.UpdateResult{}, notImplemented("system.update.apply")
}

// CellPurge deletes the instance for good (the api layer checked the second
// signature and the rate limit; the grace period is checked here). UNTESTED.
func (b *Backend) CellPurge(ctx context.Context, a ops.CellRef) (ops.Empty, error) {
	in, err := b.instance(ctx, a.Name)
	if err != nil {
		return ops.Empty{}, err
	}
	after := in.Config[keyPurge]
	if after == "" {
		return ops.Empty{}, ops.Errorf(ops.CodeCellNotPending, "cell '%s' is not pending deletion", a.Name)
	}
	if t, err := time.Parse(time.RFC3339, after); err != nil || time.Now().Before(t) {
		return ops.Empty{}, ops.Errorf(ops.CodeGracePeriodActive, "purge allowed after %s", after)
	}
	return ops.Empty{}, b.do(ctx, http.MethodDelete, "/1.0/instances/"+url.PathEscape(a.Name), nil, nil)
}

// CellUndelete clears the deletion mark (UNTESTED).
func (b *Backend) CellUndelete(ctx context.Context, a ops.CellRef) (ops.Cell, error) {
	in, err := b.instance(ctx, a.Name)
	if err != nil {
		return ops.Cell{}, err
	}
	if in.Config[keyPurge] == "" {
		return ops.Cell{}, ops.Errorf(ops.CodeCellNotPending, "cell '%s' is not pending deletion", a.Name)
	}
	err = b.do(ctx, http.MethodPatch, "/1.0/instances/"+url.PathEscape(a.Name),
		map[string]any{"config": map[string]string{keyPurge: ""}}, nil)
	if err != nil {
		return ops.Cell{}, err
	}
	in, err = b.instance(ctx, a.Name)
	return in.cell(), err
}
