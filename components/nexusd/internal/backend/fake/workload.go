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
	"github.com/opennexus/opennexus-os/components/nexusd/internal/imageapproval"
	"net/http"
	"sort"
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
	Kind      string     `json:"kind"` // website | app | catalog | database
	Label     string     `json:"label,omitempty"`
	Runtime   string     `json:"runtime,omitempty"`
	Port      int        `json:"port,omitempty"`
	Revision  string     `json:"revision,omitempty"`
	Desired   string     `json:"desired"` // running | stopped
	StartedAt string     `json:"startedAt,omitempty"`
	Restarts  int        `json:"restarts"`
	Env       *ops.Env   `json:"env,omitempty"`
	DocRoot   string     `json:"documentRoot,omitempty"` // websites: start directory below www
	Logs      []logEntry `json:"logs"`

	Engine       string `json:"engine,omitempty"`
	Version      string `json:"version,omitempty"`
	Database     string `json:"database,omitempty"`
	Username     string `json:"username,omitempty"`
	PasswordHash string `json:"passwordHash,omitempty"`
	RotatedAt    string `json:"rotatedAt,omitempty"`
	External     bool   `json:"external,omitempty"` // database.access.set: listens beyond the loopback address (ADR-0024)

	Ports    []ops.ImagePort   `json:"ports,omitempty"`    // runtime image: declared ports (port.set may publish only these)
	Volumes  []ops.ImageVolume `json:"volumes,omitempty"`  // runtime image: declared volumes
	ImageKey string            `json:"imageKey,omitempty"` // runtime image: registry/repo@digest (BC-04: checked at every start)
	Php      *phpState         `json:"php,omitempty"`      // settings of php.config.set
	Catalog  string            `json:"catalog,omitempty"`  // catalog template the service was deployed from

	Stack     *fakeStack `json:"stack,omitempty"`     // runtime compose with stack (stack.go)
	Unhealthy bool       `json:"unhealthy,omitempty"` // first deploy failed verification
	Deploying bool       `json:"-"`                   // set while a deploy runs; guards workload.busy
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
	st := ops.WorkloadStatus{Service: name, Label: s.Label, Kind: s.Kind, State: "stopped", Health: "unknown", Revision: s.Revision, StartedAt: s.StartedAt, Restarts: s.Restarts}
	if s.Desired != "running" || b.st.Cells[cell].State != "running" {
		return st
	}
	started, _ := time.Parse(time.RFC3339Nano, s.StartedAt)
	switch {
	case b.now().Sub(started) < startupDelay:
		st.State = "starting"
	case s.Unhealthy:
		st.State, st.Health = "failed", "unhealthy"
	default:
		st.State, st.Health = "running", "healthy"
	}
	return st
}

// policyCheck applies the compose rules to the compose file of a deploy, if
// the source provides one. Same rules as compose.check, enforced here alone.
func (b *Backend) policyCheck(a ops.DeployArgs) error {
	if b.ComposeSpec == nil {
		return nil
	}
	spec, ok := b.ComposeSpec(a)
	if !ok {
		return nil
	}
	res, err := ops.CheckCompose(spec, a.PolicyExceptions)
	if err != nil {
		return err
	}
	if res.OK {
		return nil
	}
	seen := map[string]bool{}
	var rules []string
	for _, v := range res.Violations {
		if !seen[v.Rule] {
			seen[v.Rule] = true
			rules = append(rules, v.Rule)
		}
	}
	sort.Strings(rules)
	e := ops.Errorf(ops.CodePolicyViolation, "compose file violates %d rule(s)", len(rules))
	e.Params = map[string]any{"rules": rules}
	return e
}

// WorkloadDeploy creates or replaces a service (N10): the new revision is
// verified (health check, observation) before it replaces the old one. A
// failing verification keeps the old revision running (rolled_back). The
// verification is simulated; FailHealth and NEXUSD_FAKE_FAIL_SERVICE make it fail.
func (b *Backend) WorkloadDeploy(_ context.Context, a ops.DeployArgs) (ops.DeployResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if _, err := b.active(a.Cell); err != nil {
		return ops.DeployResult{}, err
	}
	if err := b.policyCheck(a); err != nil {
		return ops.DeployResult{}, err
	}
	if a.Runtime == "image" {
		if err := b.imageDeployChecks(a); err != nil {
			return ops.DeployResult{}, err
		}
	}
	startLine := ""
	if a.Source != nil && a.Source.Upload != nil {
		var err error
		if startLine, err = b.checkUploadDeploy(a); err != nil {
			return ops.DeployResult{}, err
		}
	}
	if a.Source != nil && a.Source.Private {
		if _, err := b.gitRead(a.Cell, a.Service, a.Source.Git, a.Source.Ref); err != nil {
			return ops.DeployResult{}, err
		}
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
	if old != nil && (old.Stack != nil) != (a.Stack != nil) {
		return ops.DeployResult{}, ops.Errorf(ops.CodeArgsInvalid, "service '%s' exists as something else (stack or not): delete it first", a.Service)
	}
	if a.Stack != nil {
		if err := b.stackDeployChecks(a); err != nil {
			return ops.DeployResult{}, err
		}
		if b.failSvc == a.Cell+"/"+a.Service || b.FailHealth[a.Cell+"/"+a.Service] {
			rev := ""
			if old != nil {
				rev = old.Revision
			}
			return ops.DeployResult{Revision: rev, Outcome: "rolled_back", Verified: false, ObservedFor: 10, Restarts: 3}, nil
		}
		return b.deployStackFake(a, old)
	}
	src := a.Runtime
	switch {
	case a.Source != nil:
		src = a.Source.Git + "\n" + a.Source.Ref
		if a.Source.Upload != nil {
			src = "upload:" + a.Source.Upload.Name
		}
	case a.Image != nil:
		src = a.Image.Name + ":" + a.Image.Tag + "@" + a.Image.Digest
	case a.Catalog != nil:
		src = "catalog:" + a.Catalog.ID
	}
	now := b.now().UTC()
	sum := sha256.Sum256([]byte(src + "\n" + now.Format(time.RFC3339Nano)))
	rev := hex.EncodeToString(sum[:])[:12]
	observe := 60
	if h := a.HealthCheck; h != nil && h.ObserveSeconds > 0 {
		observe = h.ObserveSeconds
	}
	ts := now.Format(time.RFC3339)
	key := a.Cell + "/" + a.Service
	failing := b.failSvc == key || b.FailHealth[key]

	if failing && old != nil {
		// The old revision keeps running unchanged; only a log line is added.
		old.logf(now, "stderr", "deploy %s failed verification, rolled back to %s", rev, old.Revision)
		if a.ExclusiveVolume {
			old.logf(now, "stdout", "old revision restarted after failed exclusive deploy")
		}
		return ops.DeployResult{Revision: rev, StartedAt: ts, FinishedAt: ts, Outcome: "rolled_back", Verified: false,
			ObservedFor: min(observe, 10), Restarts: 3}, b.save()
	}

	env := a.Env
	s := &service{Kind: a.Kind, Label: a.Label, Runtime: a.Runtime, Revision: rev, Desired: "running", StartedAt: now.Format(time.RFC3339Nano), Env: &env, DocRoot: a.DocumentRoot}
	if old != nil {
		s.Logs, s.Restarts = old.Logs, old.Restarts+1
		if s.Label == "" {
			s.Label = old.Label
		}
	}
	if a.Port != nil {
		s.Port = *a.Port
	}
	if a.Runtime == "image" {
		s.Ports, s.Volumes = a.Ports, a.Volumes
		s.ImageKey, _ = imageapproval.Key(a.Image.Name, a.Image.Digest)
		if old != nil && len(old.Volumes) > 0 {
			s.logf(now, "stdout", "volumes of the previous revision adopted by name")
		}
	}
	if a.Catalog != nil {
		s.Catalog = a.Catalog.ID
	}
	s.logf(now, "stdout", "deploy %s: kind=%s runtime=%s", rev, a.Kind, a.Runtime)
	if startLine != "" {
		s.logf(now, "stdout", "start command: %s", startLine)
		b.dropStaged(a)
	}
	if old != nil && a.ExclusiveVolume {
		s.logf(now, "stdout", "old revision %s stopped before the new one (exclusive volume)", old.Revision)
	}
	s.logf(now, "stdout", "service started (revision %s)", rev)
	s.Unhealthy = failing
	b.put(a.Cell, a.Service, s)
	res := ops.DeployResult{Revision: rev, StartedAt: ts, FinishedAt: ts, Outcome: "switched", Verified: true, ObservedFor: observe}
	if failing { // first deploy, nothing to fall back to: the service exists but is unhealthy
		res.Outcome, res.Verified, res.ObservedFor, res.Restarts = "rolled_back", false, min(observe, 10), 3
	}
	return res, b.save()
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
	if s.Stack != nil {
		if a.ComposeService == "" {
			return ops.LogsResult{}, ops.Errorf(ops.CodeArgsInvalid, "composeService is required for the logs of a stack")
		}
		if _, err := s.stackTargets(a.ComposeService); err != nil {
			return ops.LogsResult{}, err
		}
	} else if a.ComposeService != "" {
		return ops.LogsResult{}, ops.Errorf(ops.CodeArgsInvalid, "service '%s' is not a stack: composeService does not apply", a.Service)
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

// lifecycle applies start, stop or restart to a service. A restart with env
// replaces the whole environment of the service (no new revision).
func (b *Backend) lifecycle(a ops.ServiceRef, action string, env *ops.Env) (ops.WorkloadStatus, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if _, err := b.active(a.Cell); err != nil {
		return ops.WorkloadStatus{}, err
	}
	s, err := b.svc(a.Cell, a.Service)
	if err != nil {
		return ops.WorkloadStatus{}, err
	}
	if s.Deploying {
		return ops.WorkloadStatus{}, ops.Errorf(ops.CodeWorkloadBusy, "a deploy of '%s' is running", a.Service)
	}
	if s.Stack != nil {
		return b.stackLifecycle(a, s, action, env)
	}
	if a.ComposeService != "" {
		return ops.WorkloadStatus{}, ops.Errorf(ops.CodeArgsInvalid, "service '%s' is not a stack: composeService does not apply", a.Service)
	}
	if env != nil {
		if s.Kind == "database" {
			return ops.WorkloadStatus{}, ops.Errorf(ops.CodeArgsInvalid, "'%s' is a database: env is not applicable", a.Service)
		}
		if env.Nested != nil && !(s.Kind == "app" && s.Runtime == "compose") {
			return ops.WorkloadStatus{}, ops.Errorf(ops.CodeArgsInvalid, "nested env is only for compose apps")
		}
	}
	if s.Runtime == "image" && (action == "start" || action == "restart") {
		if err := b.checkImageApproved(s.ImageKey); err != nil { // BC-04
			return ops.WorkloadStatus{}, err
		}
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
		if env != nil {
			e := *env
			s.Env = &e
			s.logf(now, "stdout", "environment replaced, service restarted") // never the values
		} else {
			s.logf(now, "stdout", "service restarted")
		}
	}
	return b.status(a.Cell, a.Service, s), b.save()
}

// WorkloadStart starts a service.
func (b *Backend) WorkloadStart(_ context.Context, a ops.ServiceRef) (ops.WorkloadStatus, error) {
	return b.lifecycle(a, "start", nil)
}

// WorkloadStop stops a service.
func (b *Backend) WorkloadStop(_ context.Context, a ops.ServiceRef) (ops.WorkloadStatus, error) {
	return b.lifecycle(a, "stop", nil)
}

// WorkloadRestart restarts a service.
func (b *Backend) WorkloadRestart(_ context.Context, a ops.RestartArgs) (ops.WorkloadStatus, error) {
	if a.DocumentRoot != nil {
		b.mu.Lock()
		s, err := b.svc(a.Cell, a.Service)
		if err == nil && s.Kind != "website" {
			err = ops.Errorf(ops.CodeOpInvalid, "documentRoot is only allowed for websites")
		}
		if err == nil {
			s.DocRoot = *a.DocumentRoot
		}
		b.mu.Unlock()
		if err != nil {
			return ops.WorkloadStatus{}, err
		}
	}
	return b.lifecycle(ops.ServiceRef{Cell: a.Cell, Service: a.Service, ComposeService: a.ComposeService}, "restart", a.Env)
}

// WorkloadStatus reports state and health.
func (b *Backend) WorkloadStatus(_ context.Context, a ops.ServiceRef) (ops.WorkloadStatus, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	s, err := b.svc(a.Cell, a.Service)
	if err != nil {
		return ops.WorkloadStatus{}, err
	}
	if s.Stack != nil {
		return b.stackStatus(a.Cell, a.Service, s, a.ComposeService)
	}
	if a.ComposeService != "" {
		return ops.WorkloadStatus{}, ops.Errorf(ops.CodeArgsInvalid, "service '%s' is not a stack: composeService does not apply", a.Service)
	}
	return b.status(a.Cell, a.Service, s), nil
}

// WorkloadDelete removes a service and the routes that point to it.
// Databases are removed with database.delete.
func (b *Backend) WorkloadDelete(_ context.Context, a ops.WorkloadDeleteArgs) (ops.Empty, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if _, err := b.active(a.Cell); err != nil {
		return ops.Empty{}, err
	}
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
	if s.Stack != nil && a.ComposeService != "" && len(s.Stack.Services) > 1 {
		if _, err := s.stackTargets(a.ComposeService); err != nil {
			return ops.Empty{}, err
		}
		var rest []string
		for _, n := range s.Stack.Services {
			if n != a.ComposeService {
				rest = append(rest, n)
			}
		}
		s.Stack.Services = rest
		delete(s.Stack.Desired, a.ComposeService)
		return ops.Empty{}, b.save()
	}
	if s.Stack == nil && a.ComposeService != "" {
		return ops.Empty{}, ops.Errorf(ops.CodeArgsInvalid, "service '%s' is not a stack: composeService does not apply", a.Service)
	}
	_ = b.gitKeys(a.Cell).Delete(a.Service) // the deploy key of a private repository goes with the service (ADR-0031)
	b.removeService(a.Cell, a.Service)
	b.dropSvcPortsOf(a.Cell, a.Service)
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
	if _, err := b.active(a.Cell); err != nil {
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
		Kind: "database", Label: a.Label, Port: port, Desired: "running", StartedAt: now.Format(time.RFC3339Nano),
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
	if _, err := b.active(a.Cell); err != nil {
		return ops.Empty{}, err
	}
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
	if _, err := b.active(a.Cell); err != nil {
		return ops.RotateResult{}, err
	}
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
	isolated := b.notIsolated()
	b.mu.Unlock()
	if isolated != nil {
		return ops.Cell{}, isolated
	}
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
	c := newCell(a.Name, a.Label, a.Isolation, a.Limits, b.ts())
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

// BuildRun simulates a build in a throw-away cell b-<ulid> with hard limits.
// One build runs at a time per node; up to BuildQueueMax wait, further ones
// get build.queue_full. A timeout or OOM ends only the build (N8).
func (b *Backend) BuildRun(ctx context.Context, a ops.BuildRunArgs) (ops.BuildResult, error) {
	b.mu.Lock()
	_, err := b.active(a.Cell)
	if err == nil {
		err = b.notIsolated()
	}
	b.mu.Unlock()
	if err != nil {
		return ops.BuildResult{}, err
	}
	select {
	case b.slots <- struct{}{}:
	default:
		b.qmu.Lock()
		if b.waiting >= b.BuildQueueMax {
			b.qmu.Unlock()
			return ops.BuildResult{}, ops.Errorf(ops.CodeBuildQueueFull, "build queue is full (%d waiting)", b.BuildQueueMax)
		}
		b.waiting++
		b.qmu.Unlock()
		select {
		case b.slots <- struct{}{}:
		case <-ctx.Done():
			b.qmu.Lock()
			b.waiting--
			b.qmu.Unlock()
			return ops.BuildResult{}, ctx.Err()
		}
		b.qmu.Lock()
		b.waiting--
		b.qmu.Unlock()
	}
	defer func() { <-b.slots }()

	outcome, seconds, wait := "succeeded", 1, func() {}
	switch a.Source.Ref {
	case "fake-oom":
		outcome, seconds = "oom", 3
	case "fake-timeout":
		outcome, seconds = "timeout", a.Limits.TimeoutSeconds
	case "fake-fail":
		outcome = "failed"
	}
	if b.BuildSim != nil {
		outcome, seconds, wait = b.BuildSim(a)
		if wait == nil {
			wait = func() {}
		}
	}
	wait()
	res := ops.BuildResult{BuildID: a.BuildID, Outcome: outcome, DurationSeconds: seconds}
	if outcome == "succeeded" {
		sum := sha256.Sum256([]byte(a.Source.Git + "\n" + a.Source.Ref + "\n" + a.Dockerfile))
		digest, sbom := "sha256:"+hex.EncodeToString(sum[:]), "sbom/"+a.BuildCell()+".spdx.json"
		res.ImageDigest, res.SBOMRef = &digest, &sbom
	}
	return res, nil
}
