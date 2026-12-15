// Package ops defines the typed operations of nexusd: argument and result
// structs, validation and the stable error codes (see contracts/nexusd-ops.md).
package ops

import (
	"fmt"
	"net/url"
	"regexp"
	"strings"
	"time"
)

// Defaults reported by host.info when no update has been applied.
const (
	DefaultVersion = "0.1.0"
	DefaultChannel = "stable"
)

// Stable error codes.
const (
	CodeCellNotFound      = "cell.not_found"
	CodeCellExists        = "cell.exists"
	CodeRouteNotFound     = "route.not_found"
	CodeSnapshotNotFound  = "snapshot.not_found"
	CodeServiceNotFound   = "service.not_found"
	CodeWorkloadBusy      = "workload.busy"
	CodeDatabaseExists    = "database.exists"
	CodeDatabaseNotFound  = "database.not_found"
	CodeExportNotFound    = "export.not_found"
	CodeNodeNotJoined     = "node.not_joined"
	CodeInvalidTransfer   = "auth.invalid_transfer_token"
	CodeRequestConflict   = "request.conflict"
	CodeOpInvalid         = "op.invalid"
	CodeArgsInvalid       = "args.invalid"
	CodeInvalidSignature  = "auth.invalid_signature"
	CodeStaleTimestamp    = "auth.stale_timestamp"
	CodeNodeMismatch      = "auth.node_mismatch" // request signed for another node, or without a node binding (B-05/B-16)
	CodeBackend           = "backend.error"
	CodeTransferBusy      = "transfer.busy"      // too many staged imports wait (MN-30)
	CodeTransferIntegrity = "transfer.integrity" // a pushed export has another size or hash than announced (MN-30)

	CodeActorInvalid        = "actor.invalid"
	CodeApprovalRequired    = "approval.required"
	CodeApprovalInvalid     = "approval.invalid"
	CodeApprovalUnknownCred = "approval.unknown_credential"
	CodeRateLimited         = "destructive.rate_limited"
	CodePort25Forbidden     = "egress.port25_forbidden"
	CodeEgressInvalid       = "egress.invalid"
	CodePolicyViolation     = "policy.violation"
	CodeCellQuarantined     = "cell.quarantined"
	CodeCellNotQuarantined  = "cell.not_quarantined"
	CodeCellPendingDeletion = "cell.pending_deletion"
	CodeCellNotPending      = "cell.not_pending_deletion"
	CodeGracePeriodActive   = "cell.grace_period_active"
	CodeBuildQueueFull      = "build.queue_full"
	CodeEventsAfterInvalid  = "events.after_invalid"
	CodeNodeBaselineFailed  = "node.baseline_failed"
	CodeNodeIsolated        = "node.isolated"
	CodeEvidenceProtected   = "snapshot.evidence_protected"
	CodeStoreScriptHash     = "store.script_hash_mismatch"
	CodeSshKeyInvalid       = "ssh.key_invalid"
	CodeSshLoginExists      = "ssh.login_exists"
)

// Error is an operation error with a stable code. Message is for logs only.
type Error struct {
	Code    string         `json:"code"`
	Message string         `json:"message"`
	Params  map[string]any `json:"params,omitempty"`
}

// Errorf builds an Error.
func Errorf(code, format string, a ...any) *Error {
	return &Error{Code: code, Message: fmt.Sprintf(format, a...)}
}

func (e *Error) Error() string { return e.Code + ": " + e.Message }

// Status maps the error code to its HTTP status.
func (e *Error) Status() int {
	switch e.Code {
	case CodeOpInvalid, CodeArgsInvalid, CodeStoreScriptHash, CodePort25Forbidden, CodeEgressInvalid, CodePolicyViolation, CodeEventsAfterInvalid,
		CodePlatformRoleInvalid, CodeIngressOrigin, CodeFilesPathInvalid, CodeFilesArchiveUnsafe, CodeFilesModeInvalid, CodeSshKeyInvalid,
		CodeBackupTargetInvalid, CodeRuntimeExtensionForbidden, CodeTransferIntegrity, CodeNodeStartUndetected, CodeSystemPackageForbidden:
		return 400
	case CodeBackupRepoNotFound, CodeBackupPathNotFound, CodeRuntimeVersionUnavailable, CodeStoreRunNotFound, CodeUploadMissing:
		return 404
	case CodeBackupWrongPassphrase:
		return 403
	case CodeBackupTargetDown:
		return 502
	case CodeFilesPathDenied:
		return 403
	case CodeFilesTooLarge:
		return 413
	case CodeFilesNotText:
		return 415
	case CodeActorInvalid:
		return 401
	case CodeNodeRoleForbidden:
		return 403
	case CodeNodeAddressInvalid:
		return 422
	case CodeNodeUnreachable:
		return 502
	case CodeApprovalRequired, CodeApprovalInvalid, CodeApprovalUnknownCred:
		return 403
	case CodeRateLimited:
		return 429
	case CodeCellExists, CodeRequestConflict, CodeWorkloadBusy, CodeDatabaseExists, CodeNodeNotJoined, CodeNodeNotActive,
		CodeCellQuarantined, CodeCellNotQuarantined, CodeCellPendingDeletion, CodeCellNotPending,
		CodeGracePeriodActive, CodeBuildQueueFull, CodeNodeBaselineFailed, CodeNodeNotAdmitted, CodeNodePinMismatch, CodeNodeJoinProofFailed, CodeNodeIsolated, CodeEvidenceProtected,
		CodePlatformCellProtected, CodeFilesConflict, CodeFilesExists, CodeSshLoginExists,
		CodeBackupRepoExists, CodeBackupHostKeyMismatch, CodeBackupObjectLocked, CodeStoreRunConflict, CodeTransferBusy:
		return 409
	}
	switch {
	case dnsStatus[e.Code] != 0:
		return dnsStatus[e.Code]
	case securityStatus[e.Code] != 0:
		return securityStatus[e.Code]
	case mailStatus[e.Code] != 0:
		return mailStatus[e.Code]
	case strings.HasPrefix(e.Code, "auth."):
		return 401
	case strings.HasSuffix(e.Code, ".not_found"):
		return 404
	}
	return 500
}

func invalid(format string, a ...any) error { return Errorf(CodeArgsInvalid, format, a...) }

var (
	cellName    = regexp.MustCompile(`^c-` + ulidRe + `$`)
	serviceName = regexp.MustCompile(`^s-` + ulidRe + `$`)
	buildName   = regexp.MustCompile(`^(b-)?(` + ulidRe + `)$`)
	labelRe     = regexp.MustCompile(`^[A-Za-z0-9 ._-]{0,64}$`)
	dnsLabel    = regexp.MustCompile(`^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$`)
	semver      = regexp.MustCompile(`^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.-]+)?$`)
	snapID      = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$`)
)

// ulidRe matches a lowercase Crockford-base32 ULID (N14).
const ulidRe = `[0-9a-hjkmnp-tv-z]{26}`

// Types shared by arguments and results.

// Limits are the resource limits of a cell.
type Limits struct {
	CPU      int `json:"cpu"`
	MemoryMB int `json:"memoryMB"`
	DiskGB   int `json:"diskGB"`
}

// Cell is a project cell.
type Cell struct {
	Name       string  `json:"name"`
	Label      string  `json:"label"`
	State      string  `json:"state"` // running | stopped | sleeping | quarantined | pending_deletion
	Isolation  string  `json:"isolation"`
	Limits     Limits  `json:"limits"`
	Egress     Egress  `json:"egress"`
	PurgeAfter *string `json:"purgeAfter"`
	CreatedAt  string  `json:"createdAt"`
}

// Egress is the outbound policy of a cell (cell.egress.set).
type Egress struct {
	Mode  string   `json:"mode"` // default | strict
	Allow []string `json:"allow"`
}

// Route maps a hostname to a port in a cell.
type Route struct {
	Host    string `json:"host"`
	Cell    string `json:"cell"`
	Service string `json:"service"`
	Port    int    `json:"port"`
	TLS     string `json:"tls"`            // pending | active
	Page    string `json:"page,omitempty"` // default page the edge answers with instead of forwarding
	// Options reports that web server settings are active; the settings themselves (password hashes) are never listed.
	Options bool `json:"options,omitempty"`
}

// Snapshot is a point-in-time copy of a cell.
type Snapshot struct {
	ID          string `json:"id"`
	Cell        string `json:"cell"`
	Label       string `json:"label"`
	CreatedAt   string `json:"createdAt"`
	SizeBytes   int64  `json:"sizeBytes"`
	Consistency string `json:"consistency"` // application | crash
	// Protected snapshots are taken by nexusd itself before data is destroyed
	// (ADR-0017 no. 2). They can only be deleted with a second signature
	// (snapshot.delete) and expire on their own at ExpiresAt.
	Protected bool    `json:"protected"`
	ExpiresAt *string `json:"expiresAt"`
}

// ProtectedGrace is how long a protected snapshot lives before nexusd removes
// it without anybody asking (configurable, never below 24 hours).
var ProtectedGrace = 7 * 24 * time.Hour

// MinProtectedGrace is the lower bound of ProtectedGrace.
const MinProtectedGrace = 24 * time.Hour

// ProtectArgs asks the backend for a protected snapshot; it is not an op
// (the control plane cannot request, shorten or skip it).
type ProtectArgs struct {
	Cell   string // the cell whose data is about to be destroyed
	Reason string // the op that needs it, e.g. "files.delete"
}

// ProtectedLabel is the label of the automatic snapshot taken for reason.
func ProtectedLabel(reason string) string { return "auto:" + reason }

// NoArgs is the argument type of operations without arguments.
type NoArgs struct{}

// Validate implements the argument contract.
func (NoArgs) Validate() error { return nil }

// Empty is the result of operations that return {}.
type Empty struct{}

// Arguments.

// CellCreateArgs are the arguments of cell.create.
type CellCreateArgs struct {
	Name      string `json:"name"`
	Label     string `json:"label"`
	Isolation string `json:"isolation"`
	Limits    Limits `json:"limits"`
}

// Validate checks name, isolation and limit ranges.
func (a CellCreateArgs) Validate() error {
	if err := ValidName(a.Name); err != nil {
		return err
	}
	if err := ValidLabel(a.Label); err != nil {
		return err
	}
	switch a.Isolation {
	case "standard", "hardened", "dedicated":
	default:
		return invalid("isolation must be standard, hardened or dedicated")
	}
	return a.Limits.Validate()
}

// Validate checks the limit ranges.
func (l Limits) Validate() error {
	if l.CPU < 1 || l.CPU > 64 || l.MemoryMB < 64 || l.MemoryMB > 262144 || l.DiskGB < 1 || l.DiskGB > 16384 {
		return invalid("limits out of range (cpu 1-64, memoryMB 64-262144, diskGB 1-16384)")
	}
	return nil
}

// CellRef addresses a cell (cell.delete, cell.start, cell.stop).
type CellRef struct {
	Name string `json:"name"`
}

// Validate checks the cell name.
func (a CellRef) Validate() error { return ValidName(a.Name) }

// RouteSetArgs are the arguments of route.set.
type RouteSetArgs struct {
	Host    string `json:"host"`
	Cell    string `json:"cell"`
	Service string `json:"service"`
	Port    int    `json:"port"`
	// Page, if set, makes the edge answer the host with that default page instead of forwarding
	// (maintenance | suspended | service-stopped | empty-site; empty = forward as usual).
	Page string `json:"page,omitempty"`
	// Options are the web server settings of the route (redirects, error pages, access protection, headers, upload limit);
	// a route.set without options removes them again, so the caller always sends the complete set.
	Options *RouteOptions `json:"options,omitempty"`
}

// PanelCell and PanelService name the one platform route: the hostname of the control plane itself (ADR-0022).
const (
	PanelCell    = "p-panel"
	PanelService = "panel"
)

// IsPanel reports whether the route points at the control plane in p-panel (not at a project cell).
func (a RouteSetArgs) IsPanel() bool { return a.Cell == PanelCell && a.Service == PanelService }

// Validate checks host, cell, service and port.
func (a RouteSetArgs) Validate() error {
	if err := ValidHost(a.Host); err != nil {
		return err
	}
	if a.IsPanel() {
		if a.Page != "" || !a.Options.Empty() {
			return invalid("the panel route has no page and no options")
		}
	} else {
		if err := ValidName(a.Cell); err != nil {
			return err
		}
		if err := ValidService(a.Service); err != nil {
			return err
		}
	}
	if a.Port < 1 || a.Port > 65535 {
		return invalid("port must be 1-65535")
	}
	switch a.Page {
	case "", "maintenance", "suspended", "service-stopped", "empty-site":
	default:
		return invalid("page must be maintenance, suspended, service-stopped or empty-site")
	}
	if a.Options != nil {
		return a.Options.Validate()
	}
	return nil
}

// RouteDeleteArgs are the arguments of route.delete.
type RouteDeleteArgs struct {
	Host string `json:"host"`
}

// Validate checks the host.
func (a RouteDeleteArgs) Validate() error { return ValidHost(a.Host) }

// SnapshotCreateArgs are the arguments of snapshot.create.
type SnapshotCreateArgs struct {
	Cell    string `json:"cell"`
	Label   string `json:"label"`
	Quiesce bool   `json:"quiesce"`
}

// Validate checks cell and label.
func (a SnapshotCreateArgs) Validate() error {
	if err := ValidName(a.Cell); err != nil {
		return err
	}
	if n := len(a.Label); n < 1 || n > 100 || strings.ContainsAny(a.Label, "\x00\r\n") {
		return invalid("label must be 1-100 characters without control characters")
	}
	return nil
}

// SnapshotListArgs are the arguments of snapshot.list.
type SnapshotListArgs struct {
	Cell string `json:"cell"`
}

// Validate checks the cell name.
func (a SnapshotListArgs) Validate() error { return ValidName(a.Cell) }

// SnapshotRef addresses a snapshot (snapshot.restore, snapshot.delete).
type SnapshotRef struct {
	Cell string `json:"cell"`
	ID   string `json:"id"`
}

// Validate checks cell and snapshot id.
func (a SnapshotRef) Validate() error {
	if err := ValidName(a.Cell); err != nil {
		return err
	}
	if !snapID.MatchString(a.ID) {
		return invalid("invalid snapshot id")
	}
	return nil
}

// validGit allows only https:// and ssh:// URLs with a host and no shell
// metacharacters (N4).
func validGit(g string) error {
	if g == "" {
		return invalid("source.git must be an https:// or ssh:// URL with a host")
	}
	u, err := url.Parse(g)
	if err == nil && !gitUserinfoOK(u) {
		return invalid("source.git must not contain credentials (user:token@): use a deploy key for private repositories")
	}
	if err != nil || len(g) > 512 || g[0] == '-' || (u.Scheme != "https" && u.Scheme != "ssh") ||
		u.Host == "" || strings.IndexFunc(g, func(c rune) bool { return c <= ' ' || c >= 0x7f }) >= 0 ||
		strings.ContainsAny(g, "\\;&|$`<>\"'(){}!*") {
		return invalid("source.git must be an https:// or ssh:// URL with a host")
	}
	return nil
}

// UpdateArgs are the arguments of system.update.apply.
type UpdateArgs struct {
	Version string `json:"version"`
}

// Validate checks the version string.
func (a UpdateArgs) Validate() error {
	if len(a.Version) > 64 || !semver.MatchString(a.Version) {
		return invalid("version must look like 1.2.3")
	}
	return nil
}

// Results.

// HostInfo is the result of host.info.
type HostInfo struct {
	Hostname      string `json:"hostname"`
	Version       string `json:"version"`
	Channel       string `json:"channel"`
	UptimeSeconds int64  `json:"uptimeSeconds"`
	CPUCount      int    `json:"cpuCount"`
	MemoryTotalMB int    `json:"memoryTotalMB"`
	MemoryUsedMB  int    `json:"memoryUsedMB"`
	Backend       string `json:"backend"`
	// Update is the last system.update.apply run of installer mode (additive; absent on every other host).
	Update *UpdateStatus `json:"update,omitempty"`
}

// UpdateStatus is the last installer-mode update run: State running|succeeded|failed, times RFC 3339 UTC. The output of
// the run is in the journal of the unit opennexus-update.service (one fixed name: one run at a time).
type UpdateStatus struct {
	State      string `json:"state"`
	Version    string `json:"version"`
	StartedAt  string `json:"startedAt"`
	FinishedAt string `json:"finishedAt,omitempty"`
}

// Check is one entry of host.health.
type Check struct {
	Name   string `json:"name"`
	OK     bool   `json:"ok"`
	Detail string `json:"detail"`
}

// HostHealth is the result of host.health.
type HostHealth struct {
	OK     bool    `json:"ok"`
	Checks []Check `json:"checks"`
}

// CellList is the result of cell.list.
type CellList struct {
	Cells []Cell `json:"cells"`
}

// RouteList is the result of route.list.
type RouteList struct {
	Routes []Route `json:"routes"`
}

// SnapshotList is the result of snapshot.list.
type SnapshotList struct {
	Snapshots []Snapshot `json:"snapshots"`
}

// DeployResult is the result of workload.deploy (N10).
type DeployResult struct {
	Revision    string `json:"revision"`
	StartedAt   string `json:"startedAt"`
	FinishedAt  string `json:"finishedAt"`
	Outcome     string `json:"outcome"` // switched | rolled_back
	Verified    bool   `json:"verified"`
	ObservedFor int    `json:"observedFor"` // seconds
	Restarts    int    `json:"restarts"`
	// Services is set for a stack deploy: one entry per compose service.
	Services []StackServiceResult `json:"services,omitempty"`
}

// LogLine is one line of workload.logs.
type LogLine struct {
	Time   string `json:"time"`
	Stream string `json:"stream"` // stdout | stderr
	Text   string `json:"text"`
}

// LogsResult is the result of workload.logs.
type LogsResult struct {
	Lines []LogLine `json:"lines"`
	// Truncated is set when bytes, lines or the length of a line were cut (container services; always present).
	Truncated bool `json:"truncated"`
}

// UpdateResult is the result of system.update.apply.
type UpdateResult struct {
	Previous       string `json:"previous"`
	Staged         string `json:"staged"`
	RebootRequired bool   `json:"rebootRequired"`
}

// ValidName checks a cell name (c-<ulid>, N14).
func ValidName(s string) error {
	if !cellName.MatchString(s) {
		return invalid("invalid cell name (want c-<ulid>)")
	}
	return nil
}

// ValidService checks a service name (s-<ulid>, N14).
func ValidService(s string) error {
	if !serviceName.MatchString(s) {
		return invalid("invalid service name (want s-<ulid>)")
	}
	return nil
}

// ValidLabel checks the optional display label (N14); never used for addressing.
func ValidLabel(s string) error {
	if !labelRe.MatchString(s) {
		return invalid("invalid label (max 64 characters of A-Z a-z 0-9 space . _ -)")
	}
	return nil
}

// ValidHost checks a lowercase DNS name.
func ValidHost(s string) error {
	if len(s) == 0 || len(s) > 253 {
		return invalid("invalid host")
	}
	for _, l := range strings.Split(s, ".") {
		if !dnsLabel.MatchString(l) {
			return invalid("invalid host")
		}
	}
	return nil
}
