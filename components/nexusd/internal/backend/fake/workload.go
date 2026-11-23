package fake

import (
	"context"
	"crypto/rand"
	"crypto/sha256"
	"crypto/subtle"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"net/http"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/node"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/transfer"
)

const (
	maxLogLines  = 1000
	startupDelay = 2 * time.Second // "starting" window after deploy/start/restart
	exportTTL    = time.Hour
	exportFormat = "opennexus-fake-export/1"
)

// logEntry is one line of the append-only ring buffer of a service.
type logEntry struct {
	Time   string `json:"time"`
	Stream string `json:"stream"`
	Text   string `json:"text"`
}

// service is a workload or database inside a cell. Env and the password hash
// live only in the state file; they never appear in logs or results.
type service struct {
	Kind      string            `json:"kind"` // website | app | catalog | database
	Runtime   string            `json:"runtime,omitempty"`
	Port      int               `json:"port,omitempty"`
	Revision  string            `json:"revision,omitempty"`
	Desired   string            `json:"desired"` // running | stopped
	StartedAt string            `json:"startedAt,omitempty"`
	Restarts  int               `json:"restarts"`
	Env       map[string]string `json:"env,omitempty"`
	Logs      []logEntry        `json:"logs"`

	Engine       string `json:"engine,omitempty"`
	Version      string `json:"version,omitempty"`
	Database     string `json:"database,omitempty"`
	Username     string `json:"username,omitempty"`
	PasswordHash string `json:"passwordHash,omitempty"`
	RotatedAt    string `json:"rotatedAt,omitempty"`

	Deploying bool `json:"-"` // set while a deploy runs; guards workload.busy
}

type export struct {
	data      []byte
	tokenHash [sha256.Size]byte
	expires   time.Time
}

type exportPayload struct {
	Format   string              `json:"format"`
	Source   string              `json:"source"`
	Services map[string]*service `json:"services"`
}

func cloneServices(in map[string]*service) map[string]*service {
	out := map[string]*service{}
	data, _ := json.Marshal(in)
	json.Unmarshal(data, &out)
	return out
}

func (s *service) logf(now time.Time, stream, format string, a ...any) {
	s.Logs = append(s.Logs, logEntry{Time: now.UTC().Format(time.RFC3339Nano), Stream: stream, Text: fmt.Sprintf(format, a...)})
	if n := len(s.Logs); n > maxLogLines {
		s.Logs = append([]logEntry(nil), s.Logs[n-maxLogLines:]...)
	}
}

func randToken(n int) string {
	b := make([]byte, n)
	if _, err := rand.Read(b); err != nil {
		panic(err) // the OS random source failing is unrecoverable
	}
	return base64.RawURLEncoding.EncodeToString(b)
}

// svc returns the service or service.not_found.
func (b *Backend) svc(cell, name string) (*service, error) {
	if _, err := b.cell(cell); err != nil {
		return nil, err
	}
	s, ok := b.st.Services[cell][name]
	if !ok {
		return nil, ops.Errorf(ops.CodeServiceNotFound, "service '%s' not found in cell '%s'", name, cell)
	}
	return s, nil
}

func (b *Backend) put(cell, name string, s *service) {
	if b.st.Services[cell] == nil {
		b.st.Services[cell] = map[string]*service{}
	}
	b.st.Services[cell][name] = s
}

// status derives state and health from the desired state, the startup window
// and the dev-only failure switch.
func (b *Backend) status(cell, name string, s *service) ops.WorkloadStatus {
	st := ops.WorkloadStatus{Service: name, Kind: s.Kind, State: "stopped", Health: "unknown", Revision: s.Revision, StartedAt: s.StartedAt, Restarts: s.Restarts}
	if s.Desired != "running" || b.st.Cells[cell].State != "running" {
		return st
	}
	started, _ := time.Parse(time.RFC3339Nano, s.StartedAt)
	switch {
	case b.now().Sub(started) < startupDelay:
		st.State = "starting"
	case b.failSvc == cell+"/"+name:
		st.State, st.Health = "failed", "unhealthy"
	default:
		st.State, st.Health = "running", "healthy"
	}
	return st
}

// WorkloadDeploy creates or replaces a service. The revision is a short hash
// of the source and the time.
func (b *Backend) WorkloadDeploy(_ context.Context, a ops.DeployArgs) (ops.DeployResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if _, err := b.cell(a.Cell); err != nil {
		return ops.DeployResult{}, err
	}
	old := b.st.Services[a.Cell][a.Service]
	if old != nil {
		if old.Deploying {
			return ops.DeployResult{}, ops.Errorf(ops.CodeWorkloadBusy, "a deploy of '%s' is already running", a.Service)
		}
		if old.Kind == "database" {
			return ops.DeployResult{}, ops.Errorf(ops.CodeArgsInvalid, "service '%s' is a database", a.Service)
		}
	}
	src := a.Runtime
	switch {
	case a.Source != nil:
		src = a.Source.Git + "\n" + a.Source.Ref
	case a.Image != nil:
		src = a.Image.Name + ":" + a.Image.Tag
	case a.Catalog != nil:
		src = "catalog:" + a.Catalog.ID
	}
	now := b.now().UTC()
	sum := sha256.Sum256([]byte(src + "\n" + now.Format(time.RFC3339Nano)))
	rev := hex.EncodeToString(sum[:])[:12]
	s := &service{Kind: a.Kind, Runtime: a.Runtime, Revision: rev, Desired: "running", StartedAt: now.Format(time.RFC3339Nano), Env: a.Env}
	if old != nil {
		s.Logs, s.Restarts = old.Logs, old.Restarts+1
	}
	if a.Port != nil {
		s.Port = *a.Port
	}
	s.logf(now, "stdout", "deploy %s: kind=%s runtime=%s", rev, a.Kind, a.Runtime)
	s.logf(now, "stdout", "service started (revision %s)", rev)
	b.put(a.Cell, a.Service, s)
	ts := now.Format(time.RFC3339)
	return ops.DeployResult{Revision: rev, StartedAt: ts, FinishedAt: ts}, b.save()
}

// WorkloadLogs returns the newest lines of the service's ring buffer. The
// buffer only grows on events, so repeated calls return identical lines.
func (b *Backend) WorkloadLogs(_ context.Context, a ops.LogsArgs) (ops.LogsResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	s, err := b.svc(a.Cell, a.Service)
	if err != nil {
		return ops.LogsResult{}, err
	}
	l := s.Logs
	if len(l) > a.Lines {
		l = l[len(l)-a.Lines:]
	}
	out := ops.LogsResult{Lines: make([]ops.LogLine, 0, len(l))}
	for _, e := range l {
		out.Lines = append(out.Lines, ops.LogLine{Time: e.Time, Stream: e.Stream, Text: e.Text})
	}
	return out, nil
}

// lifecycle applies start, stop or restart to a service.
func (b *Backend) lifecycle(a ops.ServiceRef, action string) (ops.WorkloadStatus, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	s, err := b.svc(a.Cell, a.Service)
	if err != nil {
		return ops.WorkloadStatus{}, err
	}
	if s.Deploying {
		return ops.WorkloadStatus{}, ops.Errorf(ops.CodeWorkloadBusy, "a deploy of '%s' is running", a.Service)
	}
	now := b.now().UTC()
	switch action {
	case "start":
		if s.Desired != "running" {
			s.Desired, s.StartedAt = "running", now.Format(time.RFC3339Nano)
			s.logf(now, "stdout", "service started")
		}
	case "stop":
		if s.Desired == "running" {
			s.Desired = "stopped"
			s.logf(now, "stdout", "service stopped")
		}
	case "restart":
		s.Desired, s.StartedAt = "running", now.Format(time.RFC3339Nano)
		s.Restarts++
		s.logf(now, "stdout", "service restarted")
	}
	return b.status(a.Cell, a.Service, s), b.save()
}

// WorkloadStart starts a service.
func (b *Backend) WorkloadStart(_ context.Context, a ops.ServiceRef) (ops.WorkloadStatus, error) {
	return b.lifecycle(a, "start")
}

// WorkloadStop stops a service.
func (b *Backend) WorkloadStop(_ context.Context, a ops.ServiceRef) (ops.WorkloadStatus, error) {
	return b.lifecycle(a, "stop")
}

// WorkloadRestart restarts a service.
func (b *Backend) WorkloadRestart(_ context.Context, a ops.ServiceRef) (ops.WorkloadStatus, error) {
	return b.lifecycle(a, "restart")
}

// WorkloadStatus reports state and health.
func (b *Backend) WorkloadStatus(_ context.Context, a ops.ServiceRef) (ops.WorkloadStatus, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	s, err := b.svc(a.Cell, a.Service)
	if err != nil {
		return ops.WorkloadStatus{}, err
	}
	return b.status(a.Cell, a.Service, s), nil
}

// WorkloadDelete removes a service and the routes that point to it.
// Databases are removed with database.delete.
func (b *Backend) WorkloadDelete(_ context.Context, a ops.WorkloadDeleteArgs) (ops.Empty, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	s, err := b.svc(a.Cell, a.Service)
	if err != nil {
		return ops.Empty{}, err
	}
	if s.Deploying {
		return ops.Empty{}, ops.Errorf(ops.CodeWorkloadBusy, "a deploy of '%s' is running", a.Service)
	}
	if s.Kind == "database" {
		return ops.Empty{}, ops.Errorf(ops.CodeArgsInvalid, "'%s' is a database: use database.delete", a.Service)
	}
	b.removeService(a.Cell, a.Service)
	return ops.Empty{}, b.save()
}

func (b *Backend) removeService(cell, name string) {
	delete(b.st.Services[cell], name)
	for h, r := range b.st.Routes {
		if r.Cell == cell && r.Service == name {
			delete(b.st.Routes, h)
		}
	}
}

func (b *Backend) database(cell, name string) (*service, error) {
	if _, err := b.cell(cell); err != nil {
		return nil, err
	}
	s, ok := b.st.Services[cell][name]
	if !ok || s.Kind != "database" {
		return nil, ops.Errorf(ops.CodeDatabaseNotFound, "database '%s' not found in cell '%s'", name, cell)
	}
	return s, nil
}

func hashPW(p string) string {
	sum := sha256.Sum256([]byte(p))
	return hex.EncodeToString(sum[:])
}

// DatabaseCreate adds a database service and returns the generated password
// once; only its hash is stored.
func (b *Backend) DatabaseCreate(_ context.Context, a ops.DatabaseCreateArgs) (ops.DatabaseCreateResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if _, err := b.cell(a.Cell); err != nil {
		return ops.DatabaseCreateResult{}, err
	}
	if _, ok := b.st.Services[a.Cell][a.Service]; ok {
		return ops.DatabaseCreateResult{}, ops.Errorf(ops.CodeDatabaseExists, "service '%s' already exists in cell '%s'", a.Service, a.Cell)
	}
	port := 3306
	if a.Engine == "postgres" {
		port = 5432
	}
	user := a.Database
	if len(user) > 32 {
		user = user[:32]
	}
	pw := randToken(24)
	now := b.now().UTC()
	s := &service{
		Kind: "database", Port: port, Desired: "running", StartedAt: now.Format(time.RFC3339Nano),
		Engine: a.Engine, Version: a.Version, Database: a.Database, Username: user, PasswordHash: hashPW(pw),
	}
	s.logf(now, "stdout", "%s %s ready, database %s created", a.Engine, a.Version, a.Database)
	b.put(a.Cell, a.Service, s)
	return ops.DatabaseCreateResult{Host: a.Service, Port: port, Database: a.Database, Username: user, Password: pw}, b.save()
}

// DatabaseDelete removes the database service with its data.
func (b *Backend) DatabaseDelete(_ context.Context, a ops.ServiceRef) (ops.Empty, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if _, err := b.database(a.Cell, a.Service); err != nil {
		return ops.Empty{}, err
	}
	b.removeService(a.Cell, a.Service)
	return ops.Empty{}, b.save()
}

// DatabaseRotatePassword sets a new password, returned once, without a restart.
func (b *Backend) DatabaseRotatePassword(_ context.Context, a ops.ServiceRef) (ops.RotateResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	s, err := b.database(a.Cell, a.Service)
	if err != nil {
		return ops.RotateResult{}, err
	}
	pw := randToken(24)
	now := b.now().UTC()
	s.PasswordHash, s.RotatedAt = hashPW(pw), now.Format(time.RFC3339)
	s.logf(now, "stdout", "password rotated")
	return ops.RotateResult{Password: pw, RotatedAt: s.RotatedAt}, b.save()
}

// NodeInfo reports the node identity from the state directory.
func (b *Backend) NodeInfo(context.Context, ops.NoArgs) (ops.NodeInfo, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	mode := b.Mode
	if mode == "" {
		mode = "standalone"
	}
	info, err := node.Info(b.dir, mode)
	if err != nil {
		return info, err
	}
	info.Version, info.Channel, info.Backend = b.st.Version, b.st.Channel, "fake"
	info.CPUCount, info.MemoryTotalMB = 8, 16384
	info.UptimeSeconds = int64(b.now().Sub(b.started).Seconds())
	return info, nil
}

// CellExport serialises the services captured by a snapshot and registers a
// one-time, one-hour transfer token.
func (b *Backend) CellExport(_ context.Context, a ops.ExportArgs) (ops.ExportResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if _, err := b.snapshotIndex(a.Name, a.SnapshotID); err != nil {
		return ops.ExportResult{}, err
	}
	data, err := json.Marshal(exportPayload{Format: exportFormat, Source: a.Name, Services: b.st.SnapData[a.Name+"/"+a.SnapshotID]})
	if err != nil {
		return ops.ExportResult{}, err
	}
	now := b.now()
	for id, e := range b.exports {
		if now.After(e.expires) {
			delete(b.exports, id)
		}
	}
	id, token := "exp-"+randToken(9), "nxxt_"+randToken(24)
	e := &export{data: data, tokenHash: sha256.Sum256([]byte(token)), expires: now.Add(exportTTL)}
	b.exports[id] = e
	sum := sha256.Sum256(data)
	return ops.ExportResult{
		ExportID: id, SizeBytes: int64(len(data)), SHA256: hex.EncodeToString(sum[:]),
		TransferToken: token, ExpiresAt: e.expires.UTC().Format(time.RFC3339),
	}, nil
}

// OpenExport returns the export data for GET /v1/exports/{id}. The token is
// single-use: a successful read consumes the export.
func (b *Backend) OpenExport(id, token string) ([]byte, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	e, ok := b.exports[id]
	if !ok || b.now().After(e.expires) {
		delete(b.exports, id)
		return nil, ops.Errorf(ops.CodeExportNotFound, "export '%s' not found or expired", id)
	}
	got := sha256.Sum256([]byte(token))
	if subtle.ConstantTimeCompare(got[:], e.tokenHash[:]) != 1 {
		return nil, ops.Errorf(ops.CodeInvalidTransfer, "invalid transfer token")
	}
	delete(b.exports, id)
	return e.data, nil
}

// CellImport pulls an export from the source node, verifies it and creates
// the cell with the exported services.
func (b *Backend) CellImport(ctx context.Context, a ops.ImportArgs) (ops.Cell, error) {
	b.mu.Lock()
	_, exists := b.st.Cells[a.Name]
	b.mu.Unlock()
	if exists {
		return ops.Cell{}, ops.Errorf(ops.CodeCellExists, "cell '%s' already exists", a.Name)
	}
	data, err := transfer.Fetch(ctx, a.From, &http.Client{Timeout: 5 * time.Minute})
	if err != nil {
		return ops.Cell{}, err
	}
	var p exportPayload
	if err := json.Unmarshal(data, &p); err != nil || p.Format != exportFormat {
		return ops.Cell{}, ops.Errorf(ops.CodeArgsInvalid, "export has an unknown format")
	}
	b.mu.Lock()
	defer b.mu.Unlock()
	if _, ok := b.st.Cells[a.Name]; ok {
		return ops.Cell{}, ops.Errorf(ops.CodeCellExists, "cell '%s' already exists", a.Name)
	}
	c := ops.Cell{Name: a.Name, State: "running", Isolation: a.Isolation, Limits: a.Limits, CreatedAt: b.ts()}
	b.st.Cells[a.Name] = c
	b.st.Services[a.Name] = cloneServices(p.Services)
	now := b.now().UTC()
	for _, s := range b.st.Services[a.Name] {
		s.logf(now, "stdout", "imported from cell '%s'", p.Source)
		if s.Desired == "running" {
			s.StartedAt = now.Format(time.RFC3339Nano)
		}
	}
	return c, b.save()
}
