// Package fake is an in-memory backend for development and tests. Its state
// is persisted atomically as a JSON file. It implements the full contract
// (soft delete, quarantine, egress, clone, builds, ...) without touching a
// host.
package fake

import (
	"context"
	"crypto/rand"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/fsutil"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/imageapproval"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/stackapprove"
	"os"
	"path/filepath"
	"sort"
	"sync"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/backend"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/node"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ticket"
)

// Grace period of cell.delete: default 7 days, never below 24 hours.
const (
	DefaultPurgeGrace = 7 * 24 * time.Hour
	MinPurgeGrace     = 24 * time.Hour
)

// hold remembers why a cell is not active.
type hold struct {
	PrevState  string `json:"prevState"`
	Source     string `json:"source,omitempty"` // quarantine: "cell" | "node"
	SnapshotID string `json:"snapshotId,omitempty"`
	MemoryRef  string `json:"memoryRef,omitempty"`
	At         string `json:"at,omitempty"`
}

type state struct {
	Version       string                         `json:"version"`
	Channel       string                         `json:"channel"`
	Cells         map[string]ops.Cell            `json:"cells"`
	Routes        map[string]ops.Route           `json:"routes"`
	Snapshots     map[string][]ops.Snapshot      `json:"snapshots"` // by cell
	Services      map[string]map[string]*service `json:"services"`  // cell -> service -> service
	SnapData      map[string]map[string]*service `json:"snapData"`  // "cell/snapshotId" -> services at snapshot time
	Evidence      map[string]bool                `json:"evidence"`  // "cell/snapshotId" -> protected from deletion
	Hold          map[string]*hold               `json:"hold"`      // cell -> quarantine or deletion info
	StashedRoutes map[string][]ops.Route         `json:"stashedRoutes"`
	Cron          map[string][]ops.CronJob       `json:"cron,omitempty"` // cell -> crontab jobs (cron.set)
	IsolatedAt    string                         `json:"isolatedAt,omitempty"`
	Baseline      *ops.BaselineResult            `json:"baseline,omitempty"`
	BaselineAt    string                         `json:"baselineAt,omitempty"`
	EdgePages     *edgePages                     `json:"edgePages,omitempty"`
	PlatformCells map[string]ops.PlatformCell    `json:"platformCells,omitempty"` // by role (only "panel")
	Runtimes      map[string]map[string]string   `json:"runtimes,omitempty"`      // cell -> kind -> installed version (runtime.install)
}

// Backend is the fake backend.
type Backend struct {
	// Unsupported answers the real-hosting ops (platform cells, tunnel, files).
	backend.Unsupported

	mu      sync.Mutex
	path    string
	dir     string
	st      state
	started time.Time
	now     func() time.Time
	samples int // metrics.sample calls so far (memory only): the counters grow with it

	// Mode is reported by node.info: "standalone" (default) or "worker".
	Mode string
	// PurgeGrace is the time between cell.delete and the earliest cell.purge.
	PurgeGrace time.Duration
	// Approved is the node's list of approved container images (BC-04). nil: the simulation does not check (tests of other topics).
	Approved imageapproval.Source
	// StackApproved is the node's list of approved stacks and StackKeys the key store (ADR-0030). nil list: the simulation does not check.
	StackApproved stackapprove.Source
	StackKeys     stackapprove.KeyStore
	// failSvc ("<cell>/<service>") is unhealthy; set from NEXUSD_FAKE_FAIL_SERVICE (dev only).
	failSvc string
	exports map[string]*export
	// stream tickets (terminal, file download/upload); memory only
	tickets     *ticket.Store
	streamsOnce sync.Once
	// scriptRuns records store.script.run calls (memory only, no env values).
	scriptRuns    []ScriptRun
	storeRuns     map[string]*fakeRun       // store.script.start: "<cell>\x00<runId>" (memory only)
	dbadmin       map[string]dbAdminSession // "<cell>/<service>" -> running database administration (memory only)
	restic        resticState               // simulated restic repositories (memory only, no credentials)
	sshUsers      map[string]sshUserRec
	sshGateway    *ops.SSHGatewaySetArgs
	sshHostKeys   []string
	dns           dnsState                // simulated PowerDNS (memory only)
	mail          mailFake                // simulated mail cell (memory only)
	webmail       ops.MailWebmailSetArgs  // last mail.webmail.set (memory only)
	ai            fakeAI                  // p-ai (ai.go)
	webmailLogins map[string]webmailLogin // token hash -> one-time webmail sign-in (memory only)
	sec           secState                // WAF, intrusion prevention and malware scan (memory only)
	SecHooks                              // test and dev hooks of the security fakes
	wp            map[string]*wpSite      // simulated WordPress installations "<cell>|<service>|<path>" (memory only)
	wpFail        map[string]bool         // components whose simulated update fails
	ports         []ops.PortForward       // last node.ports.set (memory only)
	svcPorts      []ops.ServicePort       // port.set (memory only)

	// Test and dev hooks.
	// restic simulation hooks (key: target identity, e.g. "ftp:host/path"): FailTargets maps to an error code every
	// restic op on that target answers; Corrupt makes `restic check` report errors; FailVerify (key: restic snapshot id)
	// makes the restore test's database.answers check fail.
	FailTargets map[string]string
	Corrupt     map[string]bool
	FailVerify  map[string]bool

	FailHealth   map[string]bool                                                   // "<cell>/<service>" fails its deploy verification
	BaselineFail map[string]string                                                 // check id -> detail: that baseline check fails
	QuiesceFails bool                                                              // quiesce hooks fail: snapshots become "crash"
	ComposeSpec  func(ops.DeployArgs) (spec string, ok bool)                       // compose file of a deploy (checked against the rules)
	BuildSim     func(ops.BuildRunArgs) (outcome string, seconds int, wait func()) // build simulation

	// Build queue (N8): one build at a time, BuildQueueMax waiting.
	BuildQueueMax int
	qmu           sync.Mutex
	slots         chan struct{}
	waiting       int
}

// New opens (or initialises) the state file in dir.
func New(dir string) (*Backend, error) {
	if err := os.MkdirAll(dir, 0o750); err != nil {
		return nil, err
	}
	b := &Backend{
		path: filepath.Join(dir, "state.json"), dir: dir, started: time.Now(), now: time.Now, Mode: "standalone",
		failSvc: os.Getenv("NEXUSD_FAKE_FAIL_SERVICE"), exports: map[string]*export{},
		PurgeGrace: DefaultPurgeGrace, BuildQueueMax: 8, slots: make(chan struct{}, 1),
		FailHealth: map[string]bool{}, BaselineFail: map[string]string{},
		FailTargets: map[string]string{}, Corrupt: map[string]bool{}, FailVerify: map[string]bool{},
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
	if b.st.Evidence == nil {
		b.st.Evidence = map[string]bool{}
	}
	if b.st.Hold == nil {
		b.st.Hold = map[string]*hold{}
	}
	if b.st.StashedRoutes == nil {
		b.st.StashedRoutes = map[string][]ops.Route{}
	}
	if _, err := node.EnsureIdentity(dir); err != nil {
		return nil, err
	}
	return b, nil
}

// SetPurgeGrace sets the grace period of cell.delete; below 24 h is refused.
func (b *Backend) SetPurgeGrace(d time.Duration) error {
	if d < MinPurgeGrace {
		return fmt.Errorf("purge grace must be at least %s", MinPurgeGrace)
	}
	b.mu.Lock()
	b.PurgeGrace = d
	b.mu.Unlock()
	return nil
}

// SetNow replaces the clock (tests).
func (b *Backend) SetNow(f func() time.Time) {
	b.mu.Lock()
	b.now = f
	b.mu.Unlock()
}

func (b *Backend) ts() string { return b.now().UTC().Format(time.RFC3339) }

// save writes the state atomically (temp file, fsync, rename).
func (b *Backend) save() error {
	data, err := json.MarshalIndent(b.st, "", "  ")
	if err != nil {
		return err
	}
	return fsutil.WriteAtomic(b.path, data, 0o600)
}

func (b *Backend) cell(name string) (ops.Cell, error) {
	c, ok := b.st.Cells[name]
	if !ok {
		return c, ops.Errorf(ops.CodeCellNotFound, "cell '%s' not found", name)
	}
	return c, nil
}

// active returns the cell if it may be changed: not quarantined, not
// pending deletion.
func (b *Backend) active(name string) (ops.Cell, error) {
	c, err := b.cell(name)
	if err != nil {
		return c, err
	}
	switch c.State {
	case "quarantined":
		return c, ops.Errorf(ops.CodeCellQuarantined, "cell '%s' is quarantined", name)
	case "pending_deletion":
		return c, ops.Errorf(ops.CodeCellPendingDeletion, "cell '%s' is pending deletion", name)
	}
	return c, nil
}

func (b *Backend) notIsolated() error {
	if b.st.IsolatedAt != "" {
		return ops.Errorf(ops.CodeNodeIsolated, "node is isolated")
	}
	return nil
}

func newCell(name, label, isolation string, l ops.Limits, created string) ops.Cell {
	return ops.Cell{
		Name: name, Label: label, State: "running", Isolation: isolation, Limits: l,
		Egress: ops.Egress{Mode: "default", Allow: []string{}}, CreatedAt: created,
	}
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
	if err := b.notIsolated(); err != nil {
		return ops.Cell{}, err
	}
	if _, ok := b.st.Cells[a.Name]; ok {
		return ops.Cell{}, ops.Errorf(ops.CodeCellExists, "cell '%s' already exists", a.Name)
	}
	c := newCell(a.Name, a.Label, a.Isolation, a.Limits, b.ts())
	b.st.Cells[a.Name] = c
	return c, b.save()
}

// CellClone creates a new cell from a snapshot of another one. Secrets are
// never part of a clone: the env of the services is dropped. Without
// copyData the database services are left out.
func (b *Backend) CellClone(_ context.Context, a ops.CellCloneArgs) (ops.Cell, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if err := b.notIsolated(); err != nil {
		return ops.Cell{}, err
	}
	src, err := b.cell(a.From.Cell)
	if err != nil {
		return ops.Cell{}, err
	}
	if _, err := b.snapshotIndex(a.From.Cell, a.From.SnapshotID); err != nil {
		return ops.Cell{}, err
	}
	if _, ok := b.st.Cells[a.Name]; ok {
		return ops.Cell{}, ops.Errorf(ops.CodeCellExists, "cell '%s' already exists", a.Name)
	}
	limits := src.Limits
	if a.Limits != nil {
		limits = *a.Limits
	}
	c := newCell(a.Name, a.Label, src.Isolation, limits, b.ts())
	svcs := cloneServices(b.st.SnapData[a.From.Cell+"/"+a.From.SnapshotID])
	now := b.now().UTC()
	for n, s := range svcs {
		if s.Kind == "database" && !a.CopyData {
			delete(svcs, n)
			continue
		}
		s.Env, s.Logs = nil, nil
		s.StartedAt = now.Format(time.RFC3339Nano)
		s.logf(now, "stdout", "cloned from snapshot of cell '%s'", a.From.Cell)
	}
	b.st.Cells[a.Name] = c
	b.st.Services[a.Name] = svcs
	return c, b.save()
}

// CellUpdateLimits changes the limits. Raising or keeping memory applies
// live; lowering memory needs a short restart (simulated).
func (b *Backend) CellUpdateLimits(_ context.Context, a ops.CellUpdateLimitsArgs) (ops.CellLimitsResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	c, err := b.active(a.Name)
	if err != nil {
		return ops.CellLimitsResult{}, err
	}
	restarted := a.Limits.MemoryMB < c.Limits.MemoryMB && c.State == "running"
	c.Limits = a.Limits
	b.st.Cells[a.Name] = c
	return ops.CellLimitsResult{Cell: c, Restarted: restarted}, b.save()
}

// CellDelete only marks the cell: stopped, off the network (routes parked),
// data stays until cell.purge after the grace period.
func (b *Backend) CellDelete(_ context.Context, a ops.CellRef) (ops.CellDeleteResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	c, err := b.cell(a.Name)
	if err != nil {
		return ops.CellDeleteResult{}, err
	}
	switch c.State {
	case "pending_deletion": // idempotent
		return ops.CellDeleteResult{State: c.State, PurgeAfter: *c.PurgeAfter}, nil
	case "quarantined":
		return ops.CellDeleteResult{}, ops.Errorf(ops.CodeCellQuarantined, "cell '%s' is quarantined (evidence is kept)", a.Name)
	}
	after := b.now().UTC().Add(b.PurgeGrace).Format(time.RFC3339)
	b.st.Hold[a.Name] = &hold{PrevState: c.State, At: b.ts()}
	c.State, c.PurgeAfter = "pending_deletion", &after
	b.st.Cells[a.Name] = c
	for h, r := range b.st.Routes {
		if r.Cell == a.Name {
			b.st.StashedRoutes[a.Name] = append(b.st.StashedRoutes[a.Name], r)
			delete(b.st.Routes, h)
		}
	}
	return ops.CellDeleteResult{State: c.State, PurgeAfter: after}, b.save()
}

// CellUndelete reverts cell.delete (until the cell is purged).
func (b *Backend) CellUndelete(_ context.Context, a ops.CellRef) (ops.Cell, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	c, err := b.cell(a.Name)
	if err != nil {
		return c, err
	}
	if c.State != "pending_deletion" {
		return c, ops.Errorf(ops.CodeCellNotPending, "cell '%s' is not pending deletion", a.Name)
	}
	c.State, c.PurgeAfter = "stopped", nil
	if h := b.st.Hold[a.Name]; h != nil && h.PrevState != "" {
		c.State = h.PrevState
	}
	delete(b.st.Hold, a.Name)
	b.st.Cells[a.Name] = c
	for _, r := range b.st.StashedRoutes[a.Name] {
		if _, taken := b.st.Routes[r.Host]; !taken {
			b.st.Routes[r.Host] = r
		}
	}
	delete(b.st.StashedRoutes, a.Name)
	return c, b.save()
}

// CellPurge removes a cell with everything in it, after the grace period.
func (b *Backend) CellPurge(ctx context.Context, a ops.CellRef) (ops.Empty, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	c, err := b.cell(a.Name)
	if err != nil {
		return ops.Empty{}, err
	}
	if c.State != "pending_deletion" || c.PurgeAfter == nil {
		return ops.Empty{}, ops.Errorf(ops.CodeCellNotPending, "cell '%s' is not pending deletion", a.Name)
	}
	if t, err := time.Parse(time.RFC3339, *c.PurgeAfter); err != nil || (b.now().Before(t) && !ops.GraceWaived(ctx)) {
		return ops.Empty{}, ops.Errorf(ops.CodeGracePeriodActive, "purge allowed after %s", *c.PurgeAfter)
	}
	delete(b.st.Cells, a.Name)
	b.dropSvcPorts(a.Name)
	delete(b.st.Snapshots, a.Name)
	delete(b.st.Services, a.Name)
	delete(b.st.Hold, a.Name)
	delete(b.st.StashedRoutes, a.Name)
	for _, m := range []map[string]bool{b.st.Evidence} {
		for k := range m {
			if hasCellPrefix(k, a.Name) {
				delete(m, k)
			}
		}
	}
	for k := range b.st.SnapData {
		if hasCellPrefix(k, a.Name) {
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

func hasCellPrefix(key, cell string) bool {
	return len(key) > len(cell) && key[:len(cell)+1] == cell+"/"
}

func (b *Backend) setState(name, st string) (ops.Cell, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	c, err := b.active(name)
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

// CellEgressSet stores the egress policy. The api layer and ops.Validate
// already rejected port 25; nothing here can re-open it.
func (b *Backend) CellEgressSet(_ context.Context, a ops.CellEgressSetArgs) (ops.EgressResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	c, err := b.active(a.Name)
	if err != nil {
		return ops.EgressResult{}, err
	}
	allow := append([]string{}, a.Allow...)
	c.Egress = ops.Egress{Mode: a.Mode, Allow: allow}
	b.st.Cells[a.Name] = c
	return ops.EgressResult{Name: a.Name, Mode: a.Mode, Allow: allow, AppliedAt: b.ts()}, b.save()
}

// quarantine freezes a cell and takes the evidence; caller holds b.mu.
func (b *Backend) quarantine(c ops.Cell, memory bool, source string) (ops.QuarantineResult, error) {
	if h := b.st.Hold[c.Name]; c.State == "quarantined" && h != nil {
		res := ops.QuarantineResult{SnapshotID: h.SnapshotID, QuarantinedAt: h.At}
		if h.MemoryRef != "" {
			ref := h.MemoryRef
			res.MemoryDumpRef = &ref
		}
		return res, nil
	}
	snap := b.newSnapshot(c, "quarantine-evidence", "crash")
	b.st.Evidence[c.Name+"/"+snap.ID] = true
	h := &hold{PrevState: c.State, Source: source, SnapshotID: snap.ID, At: b.ts()}
	res := ops.QuarantineResult{SnapshotID: snap.ID, QuarantinedAt: h.At}
	if memory {
		h.MemoryRef = "evidence://" + c.Name + "/" + snap.ID + ".mem"
		ref := h.MemoryRef
		res.MemoryDumpRef = &ref
	}
	b.st.Hold[c.Name] = h
	c.State = "quarantined"
	b.st.Cells[c.Name] = c
	return res, nil
}

// CellQuarantine cuts the network (routes point to the maintenance page),
// freezes the cell and stores a protected snapshot plus optional memory image.
func (b *Backend) CellQuarantine(_ context.Context, a ops.CellQuarantineArgs) (ops.QuarantineResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	c, err := b.cell(a.Name)
	if err != nil {
		return ops.QuarantineResult{}, err
	}
	if c.State == "pending_deletion" {
		return ops.QuarantineResult{}, ops.Errorf(ops.CodeCellPendingDeletion, "cell '%s' is pending deletion", a.Name)
	}
	res, err := b.quarantine(c, a.Evidence.Memory, "cell")
	if err != nil {
		return res, err
	}
	return res, b.save()
}

// CellRelease lifts a quarantine (false alarm) or hands the routes to a
// replacement cell; the old cell stays quarantined.
func (b *Backend) CellRelease(_ context.Context, a ops.CellReleaseArgs) (ops.ReleaseResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	c, err := b.cell(a.Name)
	if err != nil {
		return ops.ReleaseResult{}, err
	}
	if c.State != "quarantined" {
		return ops.ReleaseResult{}, ops.Errorf(ops.CodeCellNotQuarantined, "cell '%s' is not quarantined", a.Name)
	}
	if err := b.notIsolated(); err != nil {
		return ops.ReleaseResult{}, err
	}
	if a.Replacement == "" {
		st := "stopped"
		if h := b.st.Hold[a.Name]; h != nil && h.PrevState != "" {
			st = h.PrevState
		}
		c.State = st
		b.st.Cells[a.Name] = c
		delete(b.st.Hold, a.Name)
		return ops.ReleaseResult{Cell: c}, b.save()
	}
	rep, err := b.active(a.Replacement)
	if err != nil {
		return ops.ReleaseResult{}, err
	}
	var moved []ops.Route
	for _, r := range b.st.Routes {
		if r.Cell != a.Name {
			continue
		}
		if _, ok := b.st.Services[a.Replacement][r.Service]; !ok {
			return ops.ReleaseResult{}, ops.Errorf(ops.CodeServiceNotFound,
				"replacement '%s' has no service '%s' for host '%s'", a.Replacement, r.Service, r.Host)
		}
		moved = append(moved, r)
	}
	for _, r := range moved { // atomic: validated above, applied together, one save
		r.Cell = a.Replacement
		b.st.Routes[r.Host] = r
	}
	retired := a.Name
	return ops.ReleaseResult{Cell: rep, Retired: &retired}, b.save()
}

// CellCompare lists service-level differences (metadata only, never contents).
func (b *Backend) CellCompare(_ context.Context, a ops.CellCompareArgs) (ops.CompareResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if _, err := b.cell(a.Name); err != nil {
		return ops.CompareResult{}, err
	}
	if _, err := b.cell(a.Other); err != nil {
		return ops.CompareResult{}, err
	}
	base, other := b.st.Services[a.Name], b.st.Services[a.Other]
	names := map[string]bool{}
	for n := range base {
		names[n] = true
	}
	for n := range other {
		names[n] = true
	}
	sorted := make([]string, 0, len(names))
	for n := range names {
		sorted = append(sorted, n)
	}
	sort.Strings(sorted)
	res := ops.CompareResult{Paths: []ops.PathChange{}}
	add := func(p, change string) {
		switch change {
		case "added":
			res.Added++
		case "removed":
			res.Removed++
		default:
			res.Modified++
		}
		if len(res.Paths) < ops.MaxComparePaths {
			res.Paths = append(res.Paths, ops.PathChange{Path: p, Change: change})
		} else {
			res.Truncated = true
		}
	}
	for _, n := range sorted {
		x, y := base[n], other[n]
		switch {
		case x == nil:
			add("services/"+n, "added")
		case y == nil:
			add("services/"+n, "removed")
		default:
			for _, d := range serviceDiff(x, y) {
				add("services/"+n+"/"+d, "modified")
			}
		}
	}
	return res, nil
}

// serviceDiff names the attributes in which two services differ.
func serviceDiff(x, y *service) []string {
	var d []string
	if x.Kind != y.Kind || x.Runtime != y.Runtime {
		d = append(d, "kind")
	}
	if x.Revision != y.Revision {
		d = append(d, "revision")
	}
	if x.Port != y.Port {
		d = append(d, "port")
	}
	if x.Desired != y.Desired {
		d = append(d, "desired")
	}
	if string(jsonBytes(x.Env)) != string(jsonBytes(y.Env)) {
		d = append(d, "env") // only the fact, never the values
	}
	return d
}

func jsonBytes(v any) []byte {
	b, _ := json.Marshal(v)
	return b
}

// RouteSet creates or replaces a route; TLS is active immediately.
func (b *Backend) RouteSet(_ context.Context, a ops.RouteSetArgs) (ops.Route, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if a.IsPanel() {
		if _, ok := b.st.PlatformCells["panel"]; !ok {
			return ops.Route{}, ops.Errorf(ops.CodeBackend, "the panel cell does not exist: run platform.cell.ensure {role: panel} first")
		}
	} else {
		if _, err := b.active(a.Cell); err != nil {
			return ops.Route{}, err
		}
		if _, ok := b.st.Services[a.Cell][a.Service]; !ok {
			return ops.Route{}, ops.Errorf(ops.CodeServiceNotFound, "service '%s' not found in cell '%s'", a.Service, a.Cell)
		}
	}
	r := ops.Route{Host: a.Host, Cell: a.Cell, Service: a.Service, Port: a.Port, TLS: "active", Page: a.Page, Options: !a.Options.Empty()}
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

// newSnapshot records a snapshot; caller holds b.mu and saves.
func (b *Backend) newSnapshot(c ops.Cell, label, consistency string) ops.Snapshot {
	id := make([]byte, 4)
	if _, err := rand.Read(id); err != nil {
		panic(err) // the OS random source failing is unrecoverable
	}
	s := ops.Snapshot{
		ID: "snap-" + hex.EncodeToString(id), Cell: c.Name, Label: label, Consistency: consistency,
		CreatedAt: b.ts(), SizeBytes: int64(c.Limits.DiskGB) << 24, // 16 MiB per disk GB
	}
	b.st.Snapshots[c.Name] = append(b.st.Snapshots[c.Name], s)
	b.st.SnapData[c.Name+"/"+s.ID] = cloneServices(b.st.Services[c.Name])
	return s
}

// newProtectedSnapshot records a snapshot nexusd takes itself (ADR-0017 no. 2):
// protected from everything but snapshot.delete with a second signature, and
// removed by SnapshotExpire once ops.ProtectedGrace has passed. Caller holds b.mu and saves.
func (b *Backend) newProtectedSnapshot(c ops.Cell, label string) ops.Snapshot {
	s := b.newSnapshot(c, label, "crash")
	exp := b.now().Add(ops.ProtectedGrace).UTC().Format(time.RFC3339)
	list := b.st.Snapshots[c.Name]
	list[len(list)-1].Protected, list[len(list)-1].ExpiresAt = true, &exp
	s.Protected, s.ExpiresAt = true, &exp
	return s
}

// SnapshotProtect takes the protected snapshot that precedes a destructive op.
func (b *Backend) SnapshotProtect(_ context.Context, a ops.ProtectArgs) (ops.Snapshot, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	c, err := b.active(a.Cell)
	if err != nil {
		return ops.Snapshot{}, err
	}
	s := b.newProtectedSnapshot(c, ops.ProtectedLabel(a.Reason))
	return s, b.save()
}

// SnapshotExpire deletes the protected snapshots whose expiry has passed.
func (b *Backend) SnapshotExpire(_ context.Context, now time.Time) ([]ops.Snapshot, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	var gone []ops.Snapshot
	for cell, list := range b.st.Snapshots {
		keep := list[:0:0]
		for _, s := range list {
			exp, err := time.Parse(time.RFC3339, derefStr(s.ExpiresAt))
			if s.Protected && err == nil && !now.Before(exp) && !b.st.Evidence[cell+"/"+s.ID] {
				gone = append(gone, s)
				delete(b.st.SnapData, cell+"/"+s.ID)
				continue
			}
			keep = append(keep, s)
		}
		b.st.Snapshots[cell] = keep
	}
	if len(gone) == 0 {
		return nil, nil
	}
	sort.Slice(gone, func(i, j int) bool { return gone[i].Cell+gone[i].ID < gone[j].Cell+gone[j].ID })
	return gone, b.save()
}

func derefStr(s *string) string {
	if s == nil {
		return ""
	}
	return *s
}

// SnapshotCreate records a snapshot with a random id and a synthetic size.
// With quiesce the databases are quiesced (N6): application consistency, or
// crash consistency if the hook fails.
func (b *Backend) SnapshotCreate(_ context.Context, a ops.SnapshotCreateArgs) (ops.Snapshot, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	c, err := b.active(a.Cell)
	if err != nil {
		return ops.Snapshot{}, err
	}
	consistency := "crash"
	if a.Quiesce && !b.QuiesceFails {
		consistency = "application"
	}
	s := b.newSnapshot(c, a.Label, consistency)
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

// SnapshotDiff reports what a restore would lose (N2): services changed,
// new and removed since the snapshot; databases have unknown row counts.
func (b *Backend) SnapshotDiff(_ context.Context, a ops.SnapshotRef) (ops.SnapshotDiffResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	i, err := b.snapshotIndex(a.Cell, a.ID)
	if err != nil {
		return ops.SnapshotDiffResult{}, err
	}
	then, now := b.st.SnapData[a.Cell+"/"+a.ID], b.st.Services[a.Cell]
	res := ops.SnapshotDiffResult{Since: b.st.Snapshots[a.Cell][i].CreatedAt, Databases: []ops.DatabaseDiff{}}
	names := []string{}
	for n, s := range now {
		old := then[n]
		switch {
		case old == nil:
			res.NewFiles++
		case len(serviceDiff(old, s)) > 0:
			res.ChangedFiles++
		}
		if s.Kind == "database" && old != nil {
			names = append(names, n)
		}
	}
	for n := range then {
		if now[n] == nil {
			res.RemovedFiles++
		}
	}
	sort.Strings(names)
	for _, n := range names {
		res.Databases = append(res.Databases, ops.DatabaseDiff{Service: n}) // row counts are unknown in the fake
	}
	return res, nil
}

// SnapshotRestore first snapshots the current state (always), then replaces
// the services of the cell with those captured by the snapshot.
func (b *Backend) SnapshotRestore(_ context.Context, a ops.SnapshotRef) (ops.RestoreResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if _, err := b.snapshotIndex(a.Cell, a.ID); err != nil {
		return ops.RestoreResult{}, err
	}
	c, err := b.active(a.Cell)
	if err != nil {
		return ops.RestoreResult{}, err
	}
	pre := b.newProtectedSnapshot(c, "pre-restore") // nexusd's own, protected: the restore itself destroys current data
	b.st.Services[a.Cell] = cloneServices(b.st.SnapData[a.Cell+"/"+a.ID])
	return ops.RestoreResult{PreRestoreSnapshotID: pre.ID}, b.save()
}

// SnapshotDelete removes a snapshot; evidence snapshots are protected.
func (b *Backend) SnapshotDelete(_ context.Context, a ops.SnapshotRef) (ops.Empty, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	i, err := b.snapshotIndex(a.Cell, a.ID)
	if err != nil {
		return ops.Empty{}, err
	}
	if _, err := b.active(a.Cell); err != nil {
		return ops.Empty{}, err
	}
	if b.st.Evidence[a.Cell+"/"+a.ID] {
		return ops.Empty{}, ops.Errorf(ops.CodeEvidenceProtected, "snapshot '%s' is evidence and cannot be deleted", a.ID)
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

// NodeBaseline runs the (simulated) baseline checks; BaselineFail makes
// individual checks fail.
func (b *Backend) NodeBaseline(context.Context, ops.NoArgs) (ops.BaselineResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	res := ops.BaselineResult{OK: true, CheckedAt: b.ts(), Checks: []ops.BaselineCheck{}}
	for _, id := range ops.BaselineIDs {
		c := ops.BaselineCheck{ID: id, OK: true, Detail: "ok"}
		if d, bad := b.BaselineFail[id]; bad {
			c.OK, c.Detail, res.OK = false, d, false
		}
		if id == "keys.pinned" && b.Mode == "worker" && c.OK { // a worker also pins the transport keys of the relay
			if d, err := node.CheckKeysPinned("", b.dir, "", true); err != nil {
				c.OK, c.Detail, res.OK = false, err.Error(), false
			} else {
				c.Detail = d
			}
		}
		res.Checks = append(res.Checks, c)
	}
	if b.Mode == "worker" {
		for _, id := range ops.BaselineWorkerIDs {
			c := ops.BaselineCheck{ID: id, OK: true}
			if d, bad := b.BaselineFail[id]; bad {
				c.Detail, c.OK = d, false
			} else if d, err := node.CheckTransport(b.dir, ""); err != nil {
				c.Detail, c.OK = err.Error(), false
			} else {
				c.Detail = d
			}
			if !c.OK {
				res.OK = false
			}
			res.Checks = append(res.Checks, c)
		}
	}
	b.st.Baseline, b.st.BaselineAt = &res, b.now().UTC().Format(time.RFC3339Nano)
	return res, b.save()
}

// NodeIsolate quarantines every cell of the node (except cells pending
// deletion) and marks the node isolated.
func (b *Backend) NodeIsolate(_ context.Context, a ops.NodeIsolateArgs) (ops.IsolateResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	names := make([]string, 0, len(b.st.Cells))
	for n := range b.st.Cells {
		names = append(names, n)
	}
	sort.Strings(names)
	res := ops.IsolateResult{Cells: []ops.IsolatedCell{}, IsolatedAt: b.ts()}
	for _, n := range names {
		c := b.st.Cells[n]
		if c.State == "pending_deletion" {
			continue
		}
		q, err := b.quarantine(c, a.Evidence.Memory, "node")
		if err != nil {
			return ops.IsolateResult{}, err
		}
		res.Cells = append(res.Cells, ops.IsolatedCell{Name: n, SnapshotID: q.SnapshotID, MemoryDumpRef: q.MemoryDumpRef})
	}
	if b.st.IsolatedAt == "" {
		b.st.IsolatedAt = b.now().UTC().Format(time.RFC3339Nano)
	}
	return res, b.save()
}

// NodeRelease lifts the node isolation; it needs a passed node.baseline
// that ran after the isolation. Cells quarantined by node.isolate return to
// their previous state, cells quarantined individually stay quarantined.
func (b *Backend) NodeRelease(context.Context, ops.NoArgs) (ops.NodeReleaseResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if b.st.IsolatedAt != "" {
		iso, _ := time.Parse(time.RFC3339Nano, b.st.IsolatedAt)
		at, _ := time.Parse(time.RFC3339Nano, b.st.BaselineAt)
		if b.st.Baseline == nil || !b.st.Baseline.OK || at.Before(iso) {
			return ops.NodeReleaseResult{}, ops.Errorf(ops.CodeNodeBaselineFailed, "run a passing node.baseline before node.release")
		}
	}
	for n, h := range b.st.Hold {
		if h.Source != "node" {
			continue
		}
		if c, ok := b.st.Cells[n]; ok && c.State == "quarantined" {
			c.State = h.PrevState
			b.st.Cells[n] = c
		}
		delete(b.st.Hold, n)
	}
	b.st.IsolatedAt = ""
	return ops.NodeReleaseResult{ReleasedAt: b.ts()}, b.save()
}
