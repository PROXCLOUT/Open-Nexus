// Package ops defines the typed operations of nexusd: argument and result
// structs, validation and the stable error codes (see contracts/nexusd-ops.md).
package ops

import (
	"fmt"
	"net/url"
	"regexp"
	"strings"
)

// Defaults reported by host.info when no update has been applied.
const (
	DefaultVersion = "0.1.0"
	DefaultChannel = "stable"
)

// Stable error codes.
const (
	CodeCellNotFound     = "cell.not_found"
	CodeCellExists       = "cell.exists"
	CodeRouteNotFound    = "route.not_found"
	CodeSnapshotNotFound = "snapshot.not_found"
	CodeRequestConflict  = "request.conflict"
	CodeOpInvalid        = "op.invalid"
	CodeArgsInvalid      = "args.invalid"
	CodeInvalidSignature = "auth.invalid_signature"
	CodeStaleTimestamp   = "auth.stale_timestamp"
	CodeBackend          = "backend.error"
)

// Error is an operation error with a stable code. Message is for logs only.
type Error struct {
	Code    string `json:"code"`
	Message string `json:"message"`
}

// Errorf builds an Error.
func Errorf(code, format string, a ...any) *Error {
	return &Error{Code: code, Message: fmt.Sprintf(format, a...)}
}

func (e *Error) Error() string { return e.Code + ": " + e.Message }

// Status maps the error code to its HTTP status.
func (e *Error) Status() int {
	switch {
	case strings.HasPrefix(e.Code, "auth."):
		return 401
	case e.Code == CodeOpInvalid, e.Code == CodeArgsInvalid:
		return 400
	case strings.HasSuffix(e.Code, ".not_found"):
		return 404
	case e.Code == CodeCellExists, e.Code == CodeRequestConflict:
		return 409
	}
	return 500
}

func invalid(format string, a ...any) error { return Errorf(CodeArgsInvalid, format, a...) }

var (
	cellName = regexp.MustCompile(`^[a-z][a-z0-9-]{0,39}[a-z0-9]$`)
	dnsLabel = regexp.MustCompile(`^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$`)
	semver   = regexp.MustCompile(`^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.-]+)?$`)
	snapID   = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$`)
)

// Types shared by arguments and results.

// Limits are the resource limits of a cell.
type Limits struct {
	CPU      int `json:"cpu"`
	MemoryMB int `json:"memoryMB"`
	DiskGB   int `json:"diskGB"`
}

// Cell is a project cell.
type Cell struct {
	Name      string `json:"name"`
	State     string `json:"state"` // running | stopped | sleeping
	Isolation string `json:"isolation"`
	Limits    Limits `json:"limits"`
	CreatedAt string `json:"createdAt"`
}

// Route maps a hostname to a port in a cell.
type Route struct {
	Host string `json:"host"`
	Cell string `json:"cell"`
	Port int    `json:"port"`
	TLS  string `json:"tls"` // pending | active
}

// Snapshot is a point-in-time copy of a cell.
type Snapshot struct {
	ID        string `json:"id"`
	Cell      string `json:"cell"`
	Label     string `json:"label"`
	CreatedAt string `json:"createdAt"`
	SizeBytes int64  `json:"sizeBytes"`
}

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
	Isolation string `json:"isolation"`
	Limits    Limits `json:"limits"`
}

// Validate checks name, isolation and limit ranges.
func (a CellCreateArgs) Validate() error {
	if err := ValidName(a.Name); err != nil {
		return err
	}
	switch a.Isolation {
	case "standard", "hardened", "dedicated":
	default:
		return invalid("isolation must be standard, hardened or dedicated")
	}
	l := a.Limits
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
	Host string `json:"host"`
	Cell string `json:"cell"`
	Port int    `json:"port"`
}

// Validate checks host, cell and port.
func (a RouteSetArgs) Validate() error {
	if err := ValidHost(a.Host); err != nil {
		return err
	}
	if err := ValidName(a.Cell); err != nil {
		return err
	}
	if a.Port < 1 || a.Port > 65535 {
		return invalid("port must be 1-65535")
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
	Cell  string `json:"cell"`
	Label string `json:"label"`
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

// Source is a git source for workload.deploy.
type Source struct {
	Git string `json:"git"`
	Ref string `json:"ref"`
}

// DeployArgs are the arguments of workload.deploy.
type DeployArgs struct {
	Cell    string  `json:"cell"`
	Runtime string  `json:"runtime"`
	Source  *Source `json:"source"`
}

// Validate checks cell, runtime and source.
func (a DeployArgs) Validate() error {
	if err := ValidName(a.Cell); err != nil {
		return err
	}
	switch a.Runtime {
	case "static", "php", "php-legacy", "compose":
	default:
		return invalid("runtime must be static, php, php-legacy or compose")
	}
	if s := a.Source; s != nil {
		if err := validGit(s.Git); err != nil {
			return err
		}
		if r := s.Ref; r == "" || len(r) > 255 || r[0] == '-' || strings.Contains(r, "..") ||
			strings.IndexFunc(r, func(c rune) bool { return c <= ' ' || c == 0x7f }) >= 0 {
			return invalid("source.ref must be non-empty, without whitespace, control characters or '..' and not start with '-'")
		}
	}
	return nil
}

// validGit allows only https:// and ssh:// URLs with a host.
func validGit(g string) error {
	u, err := url.Parse(g)
	if err != nil || len(g) > 512 || g[0] == '-' || (u.Scheme != "https" && u.Scheme != "ssh") ||
		u.Host == "" || strings.IndexFunc(g, func(c rune) bool { return c <= ' ' || c == 0x7f }) >= 0 {
		return invalid("source.git must be an https:// or ssh:// URL with a host")
	}
	return nil
}

// LogsArgs are the arguments of workload.logs.
type LogsArgs struct {
	Cell  string `json:"cell"`
	Lines int    `json:"lines"`
}

// Validate checks cell and line count.
func (a LogsArgs) Validate() error {
	if err := ValidName(a.Cell); err != nil {
		return err
	}
	if a.Lines < 1 || a.Lines > 1000 {
		return invalid("lines must be 1-1000")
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

// DeployResult is the result of workload.deploy.
type DeployResult struct {
	Revision   string `json:"revision"`
	StartedAt  string `json:"startedAt"`
	FinishedAt string `json:"finishedAt"`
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
}

// UpdateResult is the result of system.update.apply.
type UpdateResult struct {
	Previous       string `json:"previous"`
	Staged         string `json:"staged"`
	RebootRequired bool   `json:"rebootRequired"`
}

// ValidName checks a cell name.
func ValidName(s string) error {
	if !cellName.MatchString(s) {
		return invalid("invalid cell name")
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
