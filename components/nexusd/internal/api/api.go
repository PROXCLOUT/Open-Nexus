// Package api is the HTTP surface of nexusd: signature verification (with the
// acting identity inside the signed material), replay protection, second
// signatures, the destructive rate limit, the local event log and dispatch of
// typed operations.
package api

import (
	"context"
	"crypto/ed25519"
	"crypto/sha256"
	"encoding/base64"
	"encoding/json"
	"errors"
	"io"
	"log/slog"
	"net/http"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"sync"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/admitted"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/approval"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/backend"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/eventlog"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/node"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pqsig"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pubkey"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ratelimit"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/transfer"
)

const (
	maxSkew   = 60 * time.Second
	replayTTL = 10 * time.Minute
	maxCache  = 4096 // replay cache entries; oldest are dropped first
	// maxCachedBody: larger answers of read-only ops are not cached (memory, B-18)
	maxCachedBody = 256 << 10
	opTimeout     = 140 * time.Second // below the server WriteTimeout (150 s)
	maxBody       = 8 << 20           // files.write carries up to 5 MiB of content
	maxReqIDLn    = 64
)

// File names inside the state directory.
const (
	EventLogFile      = "events.log"
	RateLimitFile     = "destructive-ratelimit.json"
	ApprovalStateFile = "approval-state.json"
)

type request struct {
	RequestID string             `json:"requestId"`
	Op        string             `json:"op"`
	Args      json.RawMessage    `json:"args"`
	Approval  *approval.Envelope `json:"approval"`
}

type response struct {
	OK     bool            `json:"ok"`
	Result any             `json:"result,omitempty"`
	Error  *ops.Error      `json:"error,omitempty"`
	Event  *eventlog.Event `json:"event,omitempty"`
}

type cached struct {
	hash    [sha256.Size]byte // of the raw request body
	status  int
	body    []byte
	expires time.Time
}

// runFn runs one validated operation.
type runFn func(ctx context.Context, args any) (any, error)

func bind[A, R any](f func(context.Context, A) (R, error)) runFn {
	return func(ctx context.Context, a any) (any, error) { return f(ctx, a.(A)) }
}

// Options configure a Handler.
type Options struct {
	// StateDir holds the event log, the rate limit and the approval state.
	StateDir string
	// ApproversPath is approvers.json (default <StateDir>/approvers.json).
	ApproversPath string
	// TrustedKeysPath, if set, is rewritten by host.keys.rotate and removed
	// by node.decommission.
	TrustedKeysPath string
	// DestructiveLimit sets the per-hour limit of unsigned destructive operations (host config, root only; 1–200, default 10).
	DestructiveLimit int
	// LoginOrigins are the origins of the control plane login; approvers on
	// the same origin/rpId are refused (ADR-0017 #1).
	LoginOrigins []string
	// NodeID provides the node_id of events and of approval challenges.
	NodeID func() string
	// Worker switches on the worker rules of ADR-0029: node binding mandatory, state gate (joined/active), role allowlist, join proof.
	Worker bool
	// RequireNodeBinding makes X-Nexus-Node mandatory (except for node.info,
	// the call that tells the client the id): a signed request is then valid
	// on exactly this node (B-05, B-16). Set for the incus backend.
	RequireNodeBinding bool
	// Admitted is the list of admitted worker nodes (main server only; nil = no admission on this node, e.g. a worker or a bare dev run).
	Admitted *admitted.Store
	// AdmittedChanged reloads the relay firewall after node.admit, node.revoke and node.join.expect (nil: nothing to reload).
	AdmittedChanged func(ctx context.Context) error
	// Decommission, if set, removes the node's other join state
	// (join state, pinned relay key) on node.decommission.
	Decommission func() error
	// PQKeys are the trusted ML-DSA-65 keys of the control plane (HP-08, from trusted-keys.pem via ParseKeySet). With one of them
	// every request needs X-Nexus-Signature-PQ next to X-Nexus-Signature (pqsig.Verifier, no fallback).
	PQKeys []pubkey.Key
	// PeerTLSPath is peer-tls.pem of a worker (the pinned relay transport keys); host.keys.rotate kind "transport" rewrites it (MN-31).
	// Default <StateDir>/peer-tls.pem.
	PeerTLSPath string
}

// Handler serves /v1/ops, /v1/events and /v1/health.
type Handler struct {
	b   backend.Backend
	opt Options
	run map[string]runFn
	log *slog.Logger
	now func() time.Time
	mux *http.ServeMux

	keysMu   sync.RWMutex
	keys     []ed25519.PublicKey
	pq       []pubkey.Key
	verifier *pqsig.Verifier // built from keys and pq; nil after node.decommission

	events *eventlog.Log
	appr   *approval.Verifier
	rl     *ratelimit.Limiter

	// started: requests signed before the second of this start are refused, so a
	// request captured before a restart cannot be replayed after it, when the
	// in-memory replay cache is empty (B-16). Clients with a clock behind get
	// auth.stale_timestamp and retry with a fresh timestamp.
	started time.Time

	mu    sync.Mutex // serialises operations; guards cache
	cache map[string]cached
	order []string // request ids in insertion (= expiry) order, for O(1) eviction

	staging *transfer.Staging // exports pushed by the relay for cell.import (MN-30)

	denyMu    sync.Mutex // caps the log rate of unauthenticated denials
	denyStart time.Time
	denyCount int
}

// New builds a Handler that accepts requests signed by any of keys.
func New(b backend.Backend, keys []ed25519.PublicKey, log *slog.Logger, opt Options) (*Handler, error) {
	if opt.StateDir == "" {
		return nil, errors.New("api: StateDir is required")
	}
	if opt.Worker { // a worker answers signed requests that name it, never anything else
		opt.RequireNodeBinding = true
	}
	if opt.ApproversPath == "" {
		opt.ApproversPath = filepath.Join(opt.StateDir, "approvers.json")
	}
	if opt.NodeID == nil {
		dir := opt.StateDir
		opt.NodeID = func() string { return node.ID(dir) }
	}
	h := &Handler{b: b, keys: keys, pq: opt.PQKeys, log: log, now: time.Now, cache: map[string]cached{}, opt: opt, started: time.Now()}
	if len(keys) > 0 {
		if h.verifier = VerifierOf(keys, opt.PQKeys); h.verifier == nil {
			return nil, errors.New("api: invalid trusted key set")
		}
	}
	h.staging = &transfer.Staging{Dir: filepath.Join(opt.StateDir, "imports"), Now: func() time.Time { return h.now() }}
	var err error
	if h.events, err = eventlog.Open(filepath.Join(opt.StateDir, EventLogFile), opt.NodeID); err != nil {
		return nil, err
	}
	h.appr = &approval.Verifier{
		Approvers: approval.Store{Path: opt.ApproversPath, LoginOrigins: opt.LoginOrigins},
		StatePath: filepath.Join(opt.StateDir, ApprovalStateFile),
		Now:       func() time.Time { return h.now() },
		NodeID:    opt.NodeID,
	}
	if h.rl, err = ratelimit.New(filepath.Join(opt.StateDir, RateLimitFile), opt.DestructiveLimit, func() time.Time { return h.now() }); err != nil {
		return nil, err
	}
	h.run = map[string]runFn{
		"host.info":           bind(b.HostInfo),
		"host.health":         bind(b.HostHealth),
		"node.baseline":       bind(b.NodeBaseline),
		"node.info":           bind(b.NodeInfo),
		"node.activate":       bind(h.activate),
		"metrics.sample":      bind(b.MetricsSample),
		"node.isolate":        bind(b.NodeIsolate),
		"node.release":        bind(b.NodeRelease),
		"node.decommission":   bind(h.decommission),
		"node.admit":          bind(h.nodeAdmit),
		"node.revoke":         bind(h.nodeRevoke),
		"node.admitted.list":  bind(h.nodeAdmittedList),
		"node.join.expect":    bind(h.nodeJoinExpect),
		"host.keys.rotate":    bind(h.rotateKeys),
		"system.update.apply": bind(b.SystemUpdateApply),
		"node.ports.set":      bind(b.NodePortsSet),
		"port.set":            bind(b.PortSet),
		"port.delete":         bind(b.PortDelete),
		"port.list":           bind(b.PortList),
		"inventory.collect":   bind(b.InventoryCollect),
		"wp.clone":            bind(b.WpClone),
		"cell.create":         bind(b.CellCreate),
		"cell.clone":          bind(b.CellClone),
		"cell.update_limits":  bind(b.CellUpdateLimits),
		"cell.delete":         bind(b.CellDelete),
		"cell.undelete":       bind(b.CellUndelete),
		"cell.purge":          bind(b.CellPurge),
		"cell.purge_now": bind(func(ctx context.Context, a ops.CellRef) (ops.Empty, error) {
			return b.CellPurge(ops.WithGraceWaived(ctx), a)
		}),
		"cell.start":      bind(b.CellStart),
		"cell.stop":       bind(b.CellStop),
		"cell.list":       bind(b.CellList),
		"cell.egress.set": bind(b.CellEgressSet),
		"cell.quarantine": bind(b.CellQuarantine),
		"cell.compare":    bind(b.CellCompare),
		"cell.release":    bind(b.CellRelease),
		"cell.export":     bind(b.CellExport),
		"cell.import": bind(func(ctx context.Context, a ops.ImportArgs) (ops.Cell, error) {
			return b.CellImport(transfer.WithStaging(ctx, h.staging), a) // from.importId: the export the relay pushed (MN-30)
		}),
		"cell.import.prepare": bind(func(_ context.Context, a ops.ImportPrepareArgs) (ops.ImportPrepareResult, error) {
			return h.staging.Prepare(a)
		}),
		"route.set":                bind(b.RouteSet),
		"route.delete":             bind(b.RouteDelete),
		"route.list":               bind(b.RouteList),
		"snapshot.create":          bind(b.SnapshotCreate),
		"snapshot.list":            bind(b.SnapshotList),
		"snapshot.diff":            bind(b.SnapshotDiff),
		"snapshot.restore":         bind(b.SnapshotRestore),
		"snapshot.delete":          bind(b.SnapshotDelete),
		"build.run":                bind(b.BuildRun),
		"compose.check":            bind(h.composeCheck),
		"workload.deploy":          bind(b.WorkloadDeploy),
		"workload.upload.prepare":  bind(b.WorkloadUploadPrepare),
		"workload.upload.inspect":  bind(b.WorkloadUploadInspect),
		"workload.logs":            bind(b.WorkloadLogs),
		"image.resolve":            bind(b.ImageResolve),
		"image.approvals.list":     bind(b.ImageApprovals),
		"stack.key.create":         bind(b.StackKeyCreate),
		"stack.key.rotate":         bind(b.StackKeyRotate),
		"stack.key.delete":         bind(b.StackKeyDelete),
		"git.key.create":           bind(b.GitKeyCreate),
		"git.key.rotate":           bind(b.GitKeyRotate),
		"git.key.delete":           bind(b.GitKeyDelete),
		"git.check":                bind(b.GitCheck),
		"stack.approvals.list":     bind(b.StackApprovals),
		"stack.inspect":            bind(b.StackInspect),
		"workload.start":           bind(b.WorkloadStart),
		"workload.stop":            bind(b.WorkloadStop),
		"workload.restart":         bind(b.WorkloadRestart),
		"workload.status":          bind(b.WorkloadStatus),
		"workload.delete":          bind(b.WorkloadDelete),
		"database.create":          bind(b.DatabaseCreate),
		"database.delete":          bind(b.DatabaseDelete),
		"database.rotate_password": bind(b.DatabaseRotatePassword),
		"database.access.set":      bind(b.DatabaseAccessSet),
		"store.script.run":         bind(b.StoreScriptRun),
		"store.script.start":       bind(b.StoreScriptStart),
		"store.script.status":      bind(b.StoreScriptStatus),
		"store.script.cancel":      bind(b.StoreScriptCancel),
		"platform.cell.ensure":     bind(b.PlatformCellEnsure),
		"platform.cell.status":     bind(b.PlatformCellStatus),
		"ingress.tunnel.set":       bind(b.IngressTunnelSet),
		"ingress.tunnel.status":    bind(b.IngressTunnelStatus),
		"files.list":               bind(b.FilesList),
		"files.stat":               bind(b.FilesStat),
		"files.read":               bind(b.FilesRead),
		"files.write":              bind(b.FilesWrite),
		"files.mkdir":              bind(b.FilesMkdir),
		"files.delete":             bind(b.FilesDelete),
		"files.move":               bind(b.FilesMove),
		"files.copy":               bind(b.FilesCopy),
		"files.chmod":              bind(b.FilesChmod),
		"files.extract":            bind(b.FilesExtract),
		"files.compress":           bind(b.FilesCompress),
		"cron.set":                 bind(b.CronSet),
		"cron.run":                 bind(b.CronRun),
		"dbadmin.start":            bind(b.DbAdminStart),
		"dbadmin.stop":             bind(b.DbAdminStop),
		"backup.restic.init":       bind(b.ResticInit),
		"backup.restic.backup":     bind(b.ResticBackup),
		"backup.restic.check":      bind(b.ResticCheck),
		"backup.restic.restore":    bind(b.ResticRestore),
		"backup.restic.forget":     bind(b.ResticForget),
		"backup.restic.status":     bind(b.ResticStatus),
		"backup.restic.snapshots":  bind(b.ResticSnapshots),
		"backup.restic.ls":         bind(b.ResticLs),
		"backup.restic.verify":     bind(b.ResticVerify),
		"backup.target.test":       bind(b.BackupTargetTest),
		"ai.runtime.set":           bind(b.AiRuntimeSet),
		"ai.runtime.status":        bind(b.AiRuntimeStatus),
		"ai.model.pull":            bind(b.AiModelPull),
		"ai.model.delete":          bind(b.AiModelDelete),
		"ai.model.list":            bind(b.AiModelList),
		"mail.webmail.set":         bind(b.MailWebmailSet),
		"mail.webmail.login.set":   bind(b.MailWebmailLoginSet),
		"mail.domain.set":          bind(b.MailDomainSet),
		"mail.domain.delete":       bind(b.MailDomainDelete),
		"mail.mailbox.set":         bind(b.MailMailboxSet),
		"mail.mailbox.delete":      bind(b.MailMailboxDelete),
		"mail.purge":               bind(b.MailPurge),
		"mail.purge_now": bind(func(ctx context.Context, a ops.MailPurgeArgs) (ops.MailPurgeResult, error) {
			return b.MailPurge(ops.WithGraceWaived(ctx), a)
		}),
		"mail.alias.set":             bind(b.MailAliasSet),
		"mail.alias.delete":          bind(b.MailAliasDelete),
		"mail.dkim.rotate":           bind(b.MailDKIMRotate),
		"mail.queue.status":          bind(b.MailQueueStatus),
		"mail.queue.list":            bind(b.MailQueueList),
		"mail.queue.action":          bind(b.MailQueueAction),
		"mail.quarantine.list":       bind(b.MailQuarantineList),
		"mail.quarantine.release":    bind(b.MailQuarantineRelease),
		"mail.quarantine.delete":     bind(b.MailQuarantineDelete),
		"mail.spam.stats":            bind(b.MailSpamStats),
		"mail.selftest":              bind(b.MailSelftest),
		"mail.cert.sync":             bind(b.MailCertSync),
		"mail.replication.set":       bind(b.MailReplicationSet),
		"edge.pages.set":             bind(b.EdgePagesSet),
		"edge.route.set":             bind(b.EdgeRouteSet),
		"edge.cert.status":           bind(b.EdgeCertStatus),
		"edge.cert.renew":            bind(b.EdgeCertRenew),
		"edge.cert.delete":           bind(b.EdgeCertDelete),
		"edge.acme.set":              bind(b.EdgeAcmeSet),
		"edge.acme.dns01.set":        bind(b.EdgeAcmeDNS01Set),
		"php.config.set":             bind(b.PhpConfigSet),
		"runtime.install":            bind(b.RuntimeInstall),
		"ssh.user.set":               bind(b.SSHUserSet),
		"ssh.user.delete":            bind(b.SSHUserDelete),
		"ssh.gateway.set":            bind(b.SSHGatewaySet),
		"dns.zone.set":               bind(b.DNSZoneSet),
		"dns.zone.delete":            bind(b.DNSZoneDelete),
		"dns.zone.status":            bind(b.DNSZoneStatus),
		"dns.record.set":             bind(b.DNSRecordSet),
		"dns.record.delete":          bind(b.DNSRecordDelete),
		"dns.secondary.set":          bind(b.DNSSecondarySet),
		"waf.config.set":             bind(b.WafConfigSet),
		"ips.config.set":             bind(b.IpsConfigSet),
		"ips.decisions.list":         bind(b.IpsDecisionsList),
		"ips.ban":                    bind(b.IpsBan),
		"ips.unban":                  bind(b.IpsUnban),
		"malware.scan.start":         bind(b.MalwareScanStart),
		"malware.scan.status":        bind(b.MalwareScanStatus),
		"malware.scan.report":        bind(b.MalwareScanReport),
		"malware.scan.cancel":        bind(b.MalwareScanCancel),
		"malware.signatures.update":  bind(b.MalwareSignaturesUpdate),
		"malware.quarantine.move":    bind(b.MalwareQuarantineMove),
		"malware.quarantine.restore": bind(b.MalwareQuarantineRestore),
		"malware.quarantine.delete":  bind(b.MalwareQuarantineDelete),
		"wp.inventory":               bind(b.WpInventory),
		"wp.update":                  bind(b.WpUpdate),
		"wp.maintenance":             bind(b.WpMaintenance),
		"wp.hardening":               bind(b.WpHardening),
		"wp.admin.reset_password":    bind(b.WpResetPassword),
		"wp.search_replace":          bind(b.WpSearchReplace),
		"terminal.open":              bind(b.TerminalOpen),
		"files.download.prepare":     bind(b.FilesDownloadPrepare),
		"files.upload.prepare":       bind(b.FilesUploadPrepare),
	}
	for name := range ops.Specs {
		if h.run[name] == nil {
			return nil, errors.New("api: op without runner: " + name)
		}
	}
	for name := range h.run {
		if _, ok := ops.Specs[name]; !ok {
			return nil, errors.New("api: runner without spec: " + name)
		}
	}
	h.mux = http.NewServeMux()
	h.mux.HandleFunc("GET /v1/health", func(w http.ResponseWriter, _ *http.Request) {
		writeJSON(w, 200, []byte(`{"ok":true}`))
	})
	h.mux.HandleFunc("POST /v1/ops", h.handleOps)
	h.mux.HandleFunc("GET /v1/events", h.handleEvents)
	if opt.Worker {
		h.mux.HandleFunc("POST /v1/join-proof", h.handleJoinProof)
		h.mux.HandleFunc("POST /v1/rekey-proof", h.handleRekeyProof)
	}
	h.mux.HandleFunc("GET /v1/exports/{id}", h.handleExport)
	h.mux.HandleFunc("PUT /v1/imports/{ticket}", h.handleImport)
	h.registerStreams()
	return h, nil
}

// Events returns the local event log (for the start event and tests).
func (h *Handler) Events() *eventlog.Log { return h.events }

// ServeHTTP implements http.Handler.
func (h *Handler) ServeHTTP(w http.ResponseWriter, r *http.Request) { h.mux.ServeHTTP(w, r) }

// actorRe: <type>:<id>[;obo=<id>], at most 128 ASCII characters.
var actorRe = regexp.MustCompile(`^(user|automation|agent|extension|support|system):([A-Za-z0-9._-]{1,64})(?:;obo=([A-Za-z0-9._-]{1,64}))?$`)

type actor struct{ typ, id, obo string }

func parseActor(s string) (actor, bool) {
	m := actorRe.FindStringSubmatch(s)
	if m == nil || len(s) > 128 {
		return actor{}, false
	}
	return actor{typ: m[1], id: m[2], obo: m[3]}, true
}

func (a actor) event() eventlog.Actor {
	e := eventlog.Actor{Type: a.typ, ID: a.id}
	if a.obo != "" {
		o := a.obo
		e.OnBehalfOf = &o
	}
	return e
}

func (h *Handler) handleOps(w http.ResponseWriter, r *http.Request) {
	start := time.Now()
	body, err := io.ReadAll(http.MaxBytesReader(w, r.Body, maxBody))
	if err != nil {
		h.reply(w, 400, ops.Errorf(ops.CodeArgsInvalid, "cannot read body"))
		return
	}
	act, bound, aerr := h.authenticateNode(r, body)
	if aerr != nil {
		h.log.Warn("request rejected", "code", aerr.Code, "remote", r.RemoteAddr)
		h.logDenied(aerr.Code)
		h.reply(w, aerr.Status(), aerr)
		return
	}

	var req request
	if e := ops.DecodeStrict(body, &req); e != nil {
		h.reply(w, e.Status(), e)
		return
	}
	if n := len(req.RequestID); n == 0 || n > maxReqIDLn {
		e := ops.Errorf(ops.CodeArgsInvalid, "requestId must be 1-%d characters", maxReqIDLn)
		h.reply(w, e.Status(), e)
		return
	}
	if h.opt.RequireNodeBinding && !bound && req.Op != "node.info" {
		e := ops.Errorf(ops.CodeNodeMismatch, "X-Nexus-Node is required (ask node.info for the id)")
		h.logDenied(e.Code)
		h.reply(w, e.Status(), e)
		return
	}

	ctx, cancel := context.WithTimeout(r.Context(), opTimeout)
	defer cancel()
	h.mu.Lock()
	defer h.mu.Unlock()
	now := h.now()
	h.evict(now)
	hash := sha256.Sum256(body)
	if c, ok := h.cache[req.RequestID]; ok {
		if c.hash != hash {
			e := ops.Errorf(ops.CodeRequestConflict, "requestId already used with a different request")
			h.reply(w, e.Status(), e)
			return
		}
		h.log.Info("replayed response", "requestId", req.RequestID, "op", req.Op)
		writeJSON(w, c.status, c.body)
		return
	}

	status, out := h.execute(ctx, req, act)
	// Transient backend failures must stay retryable. Big answers of read-only
	// ops (files.read: up to 5 MiB) are not kept: 4096 of them would be 20 GiB (B-18);
	// a replay of such a read simply runs again.
	if status < 500 && !(len(out) > maxCachedBody && ops.ReadOnly(req.Op)) {
		h.cache[req.RequestID] = cached{hash: hash, status: status, body: out, expires: now.Add(replayTTL)}
		h.order = append(h.order, req.RequestID)
	}
	h.log.Info("op", "requestId", req.RequestID, "op", req.Op, "status", status, "ms", time.Since(start).Milliseconds())
	writeJSON(w, status, out)
}

// Locked runs fn under the lock that serialises operations (BC-24): the reconcile passes of the daemon must not interleave with
// a deploy or an update that is half done.
func (h *Handler) Locked(fn func()) {
	h.mu.Lock()
	defer h.mu.Unlock()
	fn()
}

// SweepProtectedSnapshots deletes the protected snapshots whose grace period
// has passed. It is the only deletion of snapshots without a second
// signature: nobody asks, the snapshots are nexusd's own and their time is
// up. Every deletion is recorded; nothing is deleted while the log cannot be
// written (no change without a record). Called by the daemon at start and hourly.
func (h *Handler) SweepProtectedSnapshots(ctx context.Context) int {
	h.mu.Lock()
	defer h.mu.Unlock()
	if err := h.events.Writable(); err != nil {
		h.log.Error("snapshot sweep skipped: event log not writable", "err", err)
		return 0
	}
	gone, err := h.b.SnapshotExpire(ctx, h.now())
	if err != nil {
		h.log.Error("snapshot sweep failed", "err", err)
	}
	for _, s := range gone {
		exp := ""
		if s.ExpiresAt != nil {
			exp = *s.ExpiresAt
		}
		if _, aerr := h.events.Append(eventlog.Event{
			Severity: "info", Category: "backup", Action: "nexusd.snapshot.expired", Result: "success",
			Actor:    eventlog.Actor{Type: "system", ID: "nexusd"},
			Resource: &eventlog.Resource{Type: "snapshot", ID: s.ID},
			Metadata: map[string]any{"cell": s.Cell, "snapshot_id": s.ID, "label": s.Label, "expired_at": exp},
		}); aerr != nil {
			h.log.Error("event log write failed", "err", aerr)
		}
	}
	return len(gone)
}

// evict drops expired replay-cache entries from the front of the insertion
// queue (all entries share one TTL) and enforces the size cap. Caller holds mu.
func (h *Handler) evict(now time.Time) {
	n := 0
	for n < len(h.order) && (len(h.order)-n >= maxCache || now.After(h.cache[h.order[n]].expires)) {
		delete(h.cache, h.order[n])
		n++
	}
	if n > 0 {
		h.order = append(h.order[:0], h.order[n:]...)
	}
}

// execute runs the pipeline: gate, strict decoding, second signature,
// destructive rate limit, operation, event.
func (h *Handler) execute(ctx context.Context, req request, act actor) (int, []byte) {
	spec, ok := ops.Specs[req.Op]
	if !ok {
		e := ops.Errorf(ops.CodeOpInvalid, "unknown op '%s'", req.Op)
		return e.Status(), marshal(response{Error: e})
	}
	call := &call{req: req, act: act, spec: spec, meta: map[string]any{}}
	ctx = ops.WithMeta(ctx, call.meta) // backends add identifiers (image digest, effective uid) to the event
	if e := h.workerGate(req.Op); e != nil {
		return e.Status(), marshal(response{Error: e})
	}
	args, derr := spec.Decode(req.Args)
	if derr != nil {
		return h.finish(call, nil, derr)
	}
	call.args = args
	if imageOperatorOnly(req.Op, args) && !operatorImageActor(act) {
		call.denied = true
		return h.finish(call, nil, ops.Errorf(ops.CodeImageOperatorOnly, "container images are limited to operator-curated templates"))
	}
	if rootShellOnly(req.Op, args) && !rootShellActor(act) {
		call.denied = true
		return h.finish(call, nil, ops.Errorf(ops.CodeOpInvalid, "asRoot is only accepted from a support or system actor"))
	}
	if tg := approvalTarget(spec, args); tg != "" {
		ap, aerr := h.appr.Verify(req.Approval, req.Op, tg)
		if aerr != nil {
			call.denied = true
			call.critical = call.critical || aerr.Code == ops.CodeBackend // unreadable approval state
			call.meta["approval_error"] = aerr.Code
			return h.finish(call, nil, aerr)
		}
		call.meta["approver"] = ap.Name
		call.meta["credential_id"] = ap.CredentialID
	}
	// The limit protects against a control plane acting ALONE. An operation a human signed with an approver passkey
	// (verified above) is already bounded by that signature – it does not count (operator wish: bulk/purge-now as owner
	// hit destructive.rate_limited on the first real host).
	humanSigned := approvalTarget(spec, args) != ""
	if spec.Destructive != nil && spec.Destructive(args) && !humanSigned {
		allowed, err := h.rl.Allow()
		if err != nil {
			h.log.Error("rate limit state", "err", err)
			return h.finish(call, nil, ops.Errorf(ops.CodeBackend, "rate limit state unavailable"))
		}
		if !allowed {
			call.denied, call.critical = true, true
			call.meta["limit_per_hour"] = h.rl.Limit()
			return h.finish(call, nil, ops.Errorf(ops.CodeRateLimited, "at most %d destructive operations per hour", h.rl.Limit()))
		}
	}
	if !ops.ReadOnly(req.Op) { // no change without a record (B-20)
		if werr := h.events.Writable(); werr != nil {
			h.log.Error("event log not writable: refusing to change anything", "op", req.Op, "err", werr)
			call.critical = true
			return h.finish(call, nil, ops.Errorf(ops.CodeBackend, "event log not writable"))
		}
	}
	if spec.Protect != nil { // ADR-0017 no. 2: nexusd's own snapshot BEFORE data is destroyed
		if cell := spec.Protect(args); cell != "" {
			snap, perr := h.b.SnapshotProtect(ctx, ops.ProtectArgs{Cell: cell, Reason: req.Op})
			if perr != nil {
				var oe *ops.Error
				if !errors.As(perr, &oe) { // the cell's own errors (not found, quarantined) pass through
					h.log.Error("protected snapshot failed: refusing to destroy data", "op", req.Op, "cell", cell, "err", ops.Scrub(perr.Error()))
					perr = ops.Errorf(ops.CodeBackend, "protected snapshot failed: nothing was changed")
				}
				return h.finish(call, nil, perr)
			}
			call.meta["protected_snapshot"] = snap.ID
			if snap.ExpiresAt != nil {
				call.meta["protected_until"] = *snap.ExpiresAt
			}
		}
	}
	fn := h.run[req.Op]
	if spec.Async { // builds must not block every other operation
		h.mu.Unlock()
		res, err := fn(ctx, args)
		h.mu.Lock()
		return h.finish(call, res, err)
	}
	res, err := fn(ctx, args)
	return h.finish(call, res, err)
}

// call carries the state of one operation through the pipeline.
type call struct {
	req      request
	act      actor
	spec     ops.Spec
	args     any
	meta     map[string]any
	denied   bool
	critical bool
}

// finish builds the event (appended to the local log) and the response.
func (h *Handler) finish(c *call, res any, err error) (int, []byte) {
	var oe *ops.Error
	if err != nil && !errors.As(err, &oe) {
		h.log.Error("backend failure", "op", c.req.Op, "err", ops.Scrub(err.Error()))
		oe = ops.Errorf(ops.CodeBackend, "backend failure")
	}
	result := "success"
	switch {
	case c.denied:
		result = "denied"
	case oe != nil:
		result = "failure"
	}
	for k, v := range argMetadata(c.args) {
		c.meta[k] = v
	}
	if oe == nil {
		for k, v := range resultMetadata(res) {
			c.meta[k] = v
		}
	} else {
		c.meta["error_code"] = oe.Code
	}
	ev := eventlog.Event{
		Severity: severity(c, oe, result), Category: category(c.req.Op), Action: "nexusd." + c.req.Op, Result: result,
		Actor: c.act.event(), RequestID: c.req.RequestID, Metadata: c.meta,
	}
	if c.spec.Resource != nil && c.args != nil {
		if t, id := c.spec.Resource(c.args); t != "" {
			ev.Resource = &eventlog.Resource{Type: t, ID: id}
		}
	}
	if oe != nil && oe.Code == ops.CodePort25Forbidden {
		ev.PolicyID = "egress.port25_blocked"
	}
	if oe != nil && oe.Code == ops.CodePolicyViolation {
		if rules, ok := oe.Params["rules"].([]string); ok && len(rules) > 0 {
			ev.PolicyID = rules[0]
		}
	}
	logged, lerr := h.events.Append(ev)
	var evp *eventlog.Event
	if lerr != nil {
		h.log.Error("event log write failed", "err", lerr, "op", c.req.Op)
		if oe == nil && !ops.ReadOnly(c.req.Op) {
			// The change happened but cannot be recorded: never report plain
			// success (B-20). The caller sees an error and the journal says why.
			oe = ops.Errorf(ops.CodeBackend, "operation done but the event could not be recorded")
			return oe.Status(), marshal(response{Error: oe})
		}
	} else {
		evp = &logged
	}
	if oe != nil {
		return oe.Status(), marshal(response{Error: oe, Event: evp})
	}
	return 200, marshal(response{OK: true, Result: res, Event: evp})
}

func severity(c *call, oe *ops.Error, result string) string {
	switch {
	case c.critical:
		return "critical"
	case result == "denied" || result == "failure":
		return "warning"
	}
	switch c.req.Op {
	case "cell.quarantine", "cell.release", "node.isolate", "cell.purge", "cell.purge_now", "mail.purge_now", "node.decommission", "host.keys.rotate":
		return "warning"
	}
	return "info"
}

func category(op string) string {
	switch {
	case op == "cell.egress.set" || op == "database.access.set" || strings.HasPrefix(op, "route.") || strings.HasPrefix(op, "port."):
		return "network"
	case strings.HasPrefix(op, "snapshot."):
		return "backup"
	case op == "build.run" || op == "workload.deploy" || op == "stack.inspect" || op == "git.check":
		return "deployment"
	case op == "database.rotate_password":
		return "secret"
	case strings.HasPrefix(op, "stack.key.") || strings.HasPrefix(op, "git.key."):
		return "security"
	case op == "cell.quarantine" || op == "cell.release" || op == "compose.check" || op == "host.keys.rotate" ||
		strings.HasPrefix(op, "node."):
		return "security"
	case strings.HasPrefix(op, "host.") || op == "system.update.apply":
		return "system"
	}
	return "resource"
}

// authenticateNode checks the actor header and the signature over
// timestamp "\n" actor "\n" payload (body, or the request URI for GET) and reports whether the request carried a
// node binding. With X-Nexus-Node the signed material is
// timestamp "\n" actor "\n" "node:" id "\n" payload (a payload never starts
// with "node:": bodies are JSON, GET payloads start with "/"); without it
// the old form. The binding must name this node.
func (h *Handler) authenticateNode(r *http.Request, payload []byte) (actor, bool, *ops.Error) {
	ts := r.Header.Get("X-Nexus-Timestamp")
	actorHdr := r.Header.Get("X-Nexus-Actor")
	nodeHdr := r.Header.Get("X-Nexus-Node")
	sig, err := base64.StdEncoding.DecodeString(r.Header.Get("X-Nexus-Signature"))
	if err != nil || len(sig) != ed25519.SignatureSize {
		return actor{}, false, ops.Errorf(ops.CodeInvalidSignature, "missing or malformed signature")
	}
	// HP-08: the ML-DSA-65 signature over the same material; mandatory as soon as trusted-keys.pem holds an ML-DSA-65 key.
	var pqSig []byte
	if v := r.Header.Get("X-Nexus-Signature-PQ"); v != "" {
		if pqSig, err = base64.StdEncoding.DecodeString(v); err != nil {
			return actor{}, false, ops.Errorf(ops.CodeInvalidSignature, "malformed ML-DSA-65 signature")
		}
	}
	prefix := ts + "\n" + actorHdr + "\n"
	if nodeHdr != "" {
		prefix += "node:" + nodeHdr + "\n"
	}
	msg := append([]byte(prefix), payload...)
	h.keysMu.RLock()
	v := h.verifier
	h.keysMu.RUnlock()
	if v == nil {
		return actor{}, false, ops.Errorf(ops.CodeInvalidSignature, "signature does not match any trusted key")
	}
	if verr := v.Verify(msg, sig, pqSig); verr != nil {
		if errors.Is(verr, pqsig.ErrPQMissing) {
			return actor{}, false, ops.Errorf(ops.CodeInvalidSignature, "ML-DSA-65 signature required (X-Nexus-Signature-PQ)")
		}
		return actor{}, false, ops.Errorf(ops.CodeInvalidSignature, "signature does not match any trusted key")
	}
	secs, err := strconv.ParseInt(ts, 10, 64)
	if err != nil {
		return actor{}, false, ops.Errorf(ops.CodeStaleTimestamp, "timestamp is not a unix time")
	}
	if d := h.now().Sub(time.Unix(secs, 0)); d > maxSkew || d < -maxSkew {
		return actor{}, false, ops.Errorf(ops.CodeStaleTimestamp, "timestamp outside +-%s", maxSkew)
	}
	if secs < h.started.Unix() {
		return actor{}, false, ops.Errorf(ops.CodeStaleTimestamp, "request signed before this nexusd started")
	}
	if nodeHdr != "" && nodeHdr != h.opt.NodeID() {
		return actor{}, false, ops.Errorf(ops.CodeNodeMismatch, "request is signed for another node")
	}
	a, ok := parseActor(actorHdr)
	if !ok {
		return actor{}, false, ops.Errorf(ops.CodeActorInvalid, "X-Nexus-Actor must be <type>:<id>[;obo=<id>]")
	}
	return a, nodeHdr != "", nil
}

// logDenied records unauthenticated rejections in the local log, capped at
// 30 per minute so an attacker cannot flood it.
func (h *Handler) logDenied(code string) {
	h.denyMu.Lock()
	now := h.now()
	if now.Sub(h.denyStart) > time.Minute {
		h.denyStart, h.denyCount = now, 0
	}
	h.denyCount++
	over := h.denyCount > 30
	h.denyMu.Unlock()
	if over {
		return
	}
	_, err := h.events.Append(eventlog.Event{
		Severity: "warning", Category: "authentication", Action: "nexusd.request", Result: "denied",
		Actor: eventlog.Actor{Type: "system", ID: "unauthenticated"}, Metadata: map[string]any{"error_code": code},
	})
	if err != nil {
		h.log.Error("event log write failed", "err", err)
	}
}

// handleEvents serves GET /v1/events?after=<seq>&limit=<n> (signed, actor
// system:ingest).
func (h *Handler) handleEvents(w http.ResponseWriter, r *http.Request) {
	act, bound, aerr := h.authenticateNode(r, []byte(r.URL.RequestURI()))
	if aerr == nil && h.opt.RequireNodeBinding && !bound {
		aerr = ops.Errorf(ops.CodeNodeMismatch, "X-Nexus-Node is required")
	}
	if aerr == nil && (act.typ != "system" || act.id != "ingest") {
		aerr = ops.Errorf(ops.CodeActorInvalid, "events are read by system:ingest")
	}
	if aerr != nil {
		h.logDenied(aerr.Code)
		h.reply(w, aerr.Status(), aerr)
		return
	}
	if e := h.workerActive(); e != nil {
		h.reply(w, e.Status(), e)
		return
	}
	q := r.URL.Query()
	after, limit := uint64(0), 100
	if s := q.Get("after"); s != "" {
		n, err := strconv.ParseUint(s, 10, 64)
		if err != nil {
			e := ops.Errorf(ops.CodeEventsAfterInvalid, "after must be a sequence number")
			h.reply(w, e.Status(), e)
			return
		}
		after = n
	}
	if s := q.Get("limit"); s != "" {
		n, err := strconv.Atoi(s)
		if err != nil || n < 1 || n > 1000 {
			e := ops.Errorf(ops.CodeArgsInvalid, "limit must be 1-1000")
			h.reply(w, e.Status(), e)
			return
		}
		limit = n
	}
	events, last, head, err := h.events.Read(after, limit)
	if err != nil {
		var oe *ops.Error
		if !errors.As(err, &oe) {
			h.log.Error("event log read failed", "err", err)
			oe = ops.Errorf(ops.CodeBackend, "event log unreadable")
		}
		h.reply(w, oe.Status(), oe)
		return
	}
	out, _ := json.Marshal(struct {
		OK      bool              `json:"ok"`
		Events  []json.RawMessage `json:"events"`
		LastSeq uint64            `json:"lastSeq"`
		Head    string            `json:"headHash"`
	}{true, events, last, head})
	writeJSON(w, 200, out)
}

// handleExport streams an export. It is the only data connection outside
// POST /v1/ops and the only one without a signature: the one-time transfer
// token authorises it.
func (h *Handler) handleExport(w http.ResponseWriter, r *http.Request) {
	if sb, ok := h.b.(exportStreamer); ok {
		rc, size, err := sb.OpenExportStream(r.PathValue("id"), r.Header.Get("X-Nexus-Transfer-Token"))
		if err != nil {
			h.exportError(w, err)
			return
		}
		defer rc.Close()
		w.Header().Set("Content-Type", "application/octet-stream")
		w.Header().Set("Content-Length", strconv.FormatInt(size, 10))
		n, _ := io.Copy(w, rc)
		h.log.Info("export streamed", "bytes", n)
		return
	}
	data, err := h.b.OpenExport(r.PathValue("id"), r.Header.Get("X-Nexus-Transfer-Token"))
	if err != nil {
		h.exportError(w, err)
		return
	}
	h.log.Info("export streamed", "bytes", len(data))
	w.Header().Set("Content-Type", "application/octet-stream")
	w.Header().Set("Content-Length", strconv.Itoa(len(data)))
	w.Write(data)
}

// exportStreamer is implemented by backends whose exports are too large to
// hold in memory (incus): the body is streamed from a file.
type exportStreamer interface {
	OpenExportStream(id, token string) (io.ReadCloser, int64, error)
}

func (h *Handler) exportError(w http.ResponseWriter, err error) {
	var oe *ops.Error
	if !errors.As(err, &oe) {
		h.log.Error("export failure", "err", err)
		oe = ops.Errorf(ops.CodeBackend, "backend failure")
	}
	h.reply(w, oe.Status(), oe)
}

func (h *Handler) reply(w http.ResponseWriter, status int, e *ops.Error) {
	writeJSON(w, status, marshal(response{Error: e}))
}

func marshal(v response) []byte {
	b, err := json.Marshal(v)
	if err != nil { // cannot happen for our own types
		return []byte(`{"ok":false,"error":{"code":"backend.error","message":"encoding failure"}}`)
	}
	return b
}

func writeJSON(w http.ResponseWriter, status int, body []byte) {
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(status)
	w.Write(body)
}

// composeCheck is compose.check: a pure function, no backend involved.
func (h *Handler) composeCheck(_ context.Context, a ops.ComposeCheckArgs) (ops.ComposeCheckResult, error) {
	return ops.CheckCompose(a.Spec, a.Exceptions)
}

// approvalTarget is the target of the second signature, "" if this call needs none (forget --dry-run).
func approvalTarget(spec ops.Spec, args any) string {
	if spec.Target == nil {
		return ""
	}
	return spec.Target(args)
}
