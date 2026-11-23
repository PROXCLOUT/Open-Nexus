// Package fake is an in-memory backend for development and tests. Its state
// is persisted atomically as a JSON file.
package fake

import (
	"context"
	"crypto/rand"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"sort"
	"strings"
	"sync"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/node"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

type state struct {
	Version   string                         `json:"version"`
	Channel   string                         `json:"channel"`
	Cells     map[string]ops.Cell            `json:"cells"`
	Routes    map[string]ops.Route           `json:"routes"`
	Snapshots map[string][]ops.Snapshot      `json:"snapshots"` // by cell
	Services  map[string]map[string]*service `json:"services"`  // cell -> service -> service
	SnapData  map[string]map[string]*service `json:"snapData"`  // "cell/snapshotId" -> services at snapshot time
}

// Backend is the fake backend.
type Backend struct {
	mu      sync.Mutex
	path    string
	dir     string
	st      state
	started time.Time
	now     func() time.Time

	// Mode is reported by node.info: "standalone" (default) or "worker".
	Mode string
	// failSvc ("<cell>/<service>") is unhealthy; set from NEXUSD_FAKE_FAIL_SERVICE (dev only).
	failSvc string
	exports map[string]*export
}

// New opens (or initialises) the state file in dir.
func New(dir string) (*Backend, error) {
	if err := os.MkdirAll(dir, 0o750); err != nil {
		return nil, err
	}
	b := &Backend{
		path: filepath.Join(dir, "state.json"), dir: dir, started: time.Now(), now: time.Now, Mode: "standalone",
		failSvc: os.Getenv("NEXUSD_FAKE_FAIL_SERVICE"), exports: map[string]*export{},
	}
	data, err := os.ReadFile(b.path)
	switch {
	case err == nil:
		if err := json.Unmarshal(data, &b.st); err != nil {
			return nil, fmt.Errorf("read %s: %w", b.path, err)
		}
	case os.IsNotExist(err):
	default:
		return nil, err
	}
	if b.st.Version == "" {
		b.st.Version = ops.DefaultVersion
	}
	if b.st.Channel == "" {
		b.st.Channel = ops.DefaultChannel
	}
	if b.st.Cells == nil {
		b.st.Cells = map[string]ops.Cell{}
	}
	if b.st.Routes == nil {
		b.st.Routes = map[string]ops.Route{}
	}
	if b.st.Snapshots == nil {
		b.st.Snapshots = map[string][]ops.Snapshot{}
	}
	if b.st.Services == nil {
		b.st.Services = map[string]map[string]*service{}
	}
	if b.st.SnapData == nil {
		b.st.SnapData = map[string]map[string]*service{}
	}
	if _, err := node.EnsureIdentity(dir); err != nil {
		return nil, err
	}
	return b, nil
}

func (b *Backend) ts() string { return b.now().UTC().Format(time.RFC3339) }

// save writes the state atomically (temp file, fsync, rename).
func (b *Backend) save() error {
	data, err := json.MarshalIndent(b.st, "", "  ")
	if err != nil {
		return err
	}
	tmp, err := os.CreateTemp(filepath.Dir(b.path), "state-*.tmp")
	if err != nil {
		return err
	}
	defer os.Remove(tmp.Name())
	if _, err := tmp.Write(data); err != nil {
		tmp.Close()
		return err
	}
	if err := tmp.Sync(); err != nil {
		tmp.Close()
		return err
	}
	if err := tmp.Close(); err != nil {
		return err
	}
	return os.Rename(tmp.Name(), b.path)
}

func (b *Backend) cell(name string) (ops.Cell, error) {
	c, ok := b.st.Cells[name]
	if !ok {
		return c, ops.Errorf(ops.CodeCellNotFound, "cell '%s' not found", name)
	}
	return c, nil
}

// HostInfo reports synthetic host data and the version from state.
func (b *Backend) HostInfo(context.Context, ops.NoArgs) (ops.HostInfo, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	host, _ := os.Hostname()
	used := 512
	for _, c := range b.st.Cells {
		if c.State == "running" {
			used += c.Limits.MemoryMB / 4
		}
	}
	return ops.HostInfo{
		Hostname: host, Version: b.st.Version, Channel: b.st.Channel,
		UptimeSeconds: int64(b.now().Sub(b.started).Seconds()),
		CPUCount:      8, MemoryTotalMB: 16384, MemoryUsedMB: used, Backend: "fake",
	}, nil
}

// HostHealth always reports healthy.
func (b *Backend) HostHealth(context.Context, ops.NoArgs) (ops.HostHealth, error) {
	return ops.HostHealth{OK: true, Checks: []ops.Check{{Name: "state", OK: true, Detail: b.path}}}, nil
}

// CellCreate creates a running cell.
func (b *Backend) CellCreate(_ context.Context, a ops.CellCreateArgs) (ops.Cell, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if _, ok := b.st.Cells[a.Name]; ok {
		return ops.Cell{}, ops.Errorf(ops.CodeCellExists, "cell '%s' already exists", a.Name)
	}
	c := ops.Cell{Name: a.Name, State: "running", Isolation: a.Isolation, Limits: a.Limits, CreatedAt: b.ts()}
	b.st.Cells[a.Name] = c
	return c, b.save()
}

// CellDelete removes a cell with its routes and snapshots.
func (b *Backend) CellDelete(_ context.Context, a ops.CellRef) (ops.Empty, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if _, err := b.cell(a.Name); err != nil {
		return ops.Empty{}, err
	}
	delete(b.st.Cells, a.Name)
	delete(b.st.Snapshots, a.Name)
	delete(b.st.Services, a.Name)
	for k := range b.st.SnapData {
		if strings.HasPrefix(k, a.Name+"/") {
			delete(b.st.SnapData, k)
		}
	}
	for h, r := range b.st.Routes {
		if r.Cell == a.Name {
			delete(b.st.Routes, h)
		}
	}
	return ops.Empty{}, b.save()
}

func (b *Backend) setState(name, st string) (ops.Cell, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	c, err := b.cell(name)
	if err != nil {
		return c, err
	}
	c.State = st
	b.st.Cells[name] = c
	return c, b.save()
}

// CellStart starts a cell.
func (b *Backend) CellStart(_ context.Context, a ops.CellRef) (ops.Cell, error) {
	return b.setState(a.Name, "running")
}

// CellStop stops a cell.
func (b *Backend) CellStop(_ context.Context, a ops.CellRef) (ops.Cell, error) {
	return b.setState(a.Name, "stopped")
}

// CellList lists cells sorted by name.
func (b *Backend) CellList(context.Context, ops.NoArgs) (ops.CellList, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	out := ops.CellList{Cells: []ops.Cell{}}
	for _, c := range b.st.Cells {
		out.Cells = append(out.Cells, c)
	}
	sort.Slice(out.Cells, func(i, j int) bool { return out.Cells[i].Name < out.Cells[j].Name })
	return out, nil
}

// RouteSet creates or replaces a route; TLS is active immediately.
func (b *Backend) RouteSet(_ context.Context, a ops.RouteSetArgs) (ops.Route, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if _, err := b.cell(a.Cell); err != nil {
		return ops.Route{}, err
	}
	if _, ok := b.st.Services[a.Cell][a.Service]; !ok {
		return ops.Route{}, ops.Errorf(ops.CodeServiceNotFound, "service '%s' not found in cell '%s'", a.Service, a.Cell)
	}
	r := ops.Route{Host: a.Host, Cell: a.Cell, Service: a.Service, Port: a.Port, TLS: "active"}
	b.st.Routes[a.Host] = r
	return r, b.save()
}

// RouteDelete removes a route.
func (b *Backend) RouteDelete(_ context.Context, a ops.RouteDeleteArgs) (ops.Empty, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if _, ok := b.st.Routes[a.Host]; !ok {
		return ops.Empty{}, ops.Errorf(ops.CodeRouteNotFound, "route '%s' not found", a.Host)
	}
	delete(b.st.Routes, a.Host)
	return ops.Empty{}, b.save()
}

// RouteList lists routes sorted by host.
func (b *Backend) RouteList(context.Context, ops.NoArgs) (ops.RouteList, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	out := ops.RouteList{Routes: []ops.Route{}}
	for _, r := range b.st.Routes {
		out.Routes = append(out.Routes, r)
	}
	sort.Slice(out.Routes, func(i, j int) bool { return out.Routes[i].Host < out.Routes[j].Host })
	return out, nil
}

// SnapshotCreate records a snapshot with a random id and a synthetic size.
func (b *Backend) SnapshotCreate(_ context.Context, a ops.SnapshotCreateArgs) (ops.Snapshot, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	c, err := b.cell(a.Cell)
	if err != nil {
		return ops.Snapshot{}, err
	}
	id := make([]byte, 4)
	if _, err := rand.Read(id); err != nil {
		return ops.Snapshot{}, err
	}
	s := ops.Snapshot{
		ID: "snap-" + hex.EncodeToString(id), Cell: a.Cell, Label: a.Label,
		CreatedAt: b.ts(), SizeBytes: int64(c.Limits.DiskGB) << 24, // 16 MiB per disk GB
	}
	b.st.Snapshots[a.Cell] = append(b.st.Snapshots[a.Cell], s)
	b.st.SnapData[a.Cell+"/"+s.ID] = cloneServices(b.st.Services[a.Cell])
	return s, b.save()
}

// SnapshotList lists the snapshots of a cell, oldest first.
func (b *Backend) SnapshotList(_ context.Context, a ops.SnapshotListArgs) (ops.SnapshotList, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if _, err := b.cell(a.Cell); err != nil {
		return ops.SnapshotList{}, err
	}
	return ops.SnapshotList{Snapshots: append([]ops.Snapshot{}, b.st.Snapshots[a.Cell]...)}, nil
}

func (b *Backend) snapshotIndex(cell, id string) (int, error) {
	if _, err := b.cell(cell); err != nil {
		return 0, err
	}
	for i, s := range b.st.Snapshots[cell] {
		if s.ID == id {
			return i, nil
		}
	}
	return 0, ops.Errorf(ops.CodeSnapshotNotFound, "snapshot '%s' not found in cell '%s'", id, cell)
}

// SnapshotRestore replaces the services of the cell with those captured by the snapshot.
func (b *Backend) SnapshotRestore(_ context.Context, a ops.SnapshotRef) (ops.Empty, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if _, err := b.snapshotIndex(a.Cell, a.ID); err != nil {
		return ops.Empty{}, err
	}
	b.st.Services[a.Cell] = cloneServices(b.st.SnapData[a.Cell+"/"+a.ID])
	return ops.Empty{}, b.save()
}

// SnapshotDelete removes a snapshot.
func (b *Backend) SnapshotDelete(_ context.Context, a ops.SnapshotRef) (ops.Empty, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	i, err := b.snapshotIndex(a.Cell, a.ID)
	if err != nil {
		return ops.Empty{}, err
	}
	s := b.st.Snapshots[a.Cell]
	b.st.Snapshots[a.Cell] = append(s[:i:i], s[i+1:]...)
	delete(b.st.SnapData, a.Cell+"/"+a.ID)
	return ops.Empty{}, b.save()
}

// SystemUpdateApply stages a version and simulates the reboot: host.info
// reports the new version immediately afterwards.
func (b *Backend) SystemUpdateApply(_ context.Context, a ops.UpdateArgs) (ops.UpdateResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	prev := b.st.Version
	b.st.Version = a.Version
	return ops.UpdateResult{Previous: prev, Staged: a.Version, RebootRequired: true}, b.save()
}
