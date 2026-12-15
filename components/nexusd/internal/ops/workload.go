package ops

import (
	"bytes"
	"encoding/json"
	"fmt"
	"net/netip"
	"net/url"
	"regexp"
	"strconv"
	"strings"
)

var (
	envKey     = regexp.MustCompile(`^[A-Za-z_][A-Za-z0-9_]{0,127}$`)
	imageName  = regexp.MustCompile(`^[a-z0-9][a-z0-9._:/-]{0,199}$`)
	imageTag   = regexp.MustCompile(`^[A-Za-z0-9_][A-Za-z0-9._-]{0,127}$`)
	catalogID  = regexp.MustCompile(`^[a-z0-9][a-z0-9-]{0,63}$`)
	dbName     = regexp.MustCompile(`^[a-z][a-z0-9_]{0,62}$`)
	dbVersion  = regexp.MustCompile(`^[0-9]+(\.[0-9]+){0,2}$`)
	exportID   = snapID
	hexSHA256  = regexp.MustCompile(`^[0-9a-f]{64}$`)
	tokenChars = regexp.MustCompile(`^[A-Za-z0-9_.~-]{8,256}$`)
	imgDigest  = regexp.MustCompile(`^sha256:[0-9a-f]{64}$`)
	healthPath = regexp.MustCompile(`^/[A-Za-z0-9._~/%=+:@,?-]{0,199}$`)
	composeSvc = regexp.MustCompile(`^[a-z0-9][a-z0-9_-]{0,62}$`)
)

// Source is a git source for workload.deploy.
type Source struct {
	Git string `json:"git"`
	Ref string `json:"ref"`
	// Private: the repository is read with the deploy key of the service (git.key.create), in a throw-away instance outside the
	// cell (ADR-0031). Only ssh://git@github.com/<owner>/<repo>.git.
	Private bool `json:"private,omitempty"`
	// Upload: the source is an archive that workload.upload.prepare staged in the cell (runtime node only). Git, Ref and
	// Private stay empty then.
	Upload *UploadSource `json:"upload,omitempty"`
	// Stack: the code is already in the cell below /srv/project, built by the install script of a store template with a stack app
	// (runtime node only, no git, no upload). Nothing is fetched or unpacked; the start command names the file to run.
	Stack bool `json:"stack,omitempty"`
}

// UploadSource names a staged archive (nexusd-ops.md, "Hochgeladene Node-Apps").
type UploadSource struct {
	// Name is the file name given to workload.upload.prepare (<24 hex>.zip|.tar.gz|.tgz); the directory is fixed by nexusd.
	Name string `json:"name"`
	// SHA256 is optional; if set the staged file must have this digest.
	SHA256 string `json:"sha256,omitempty"`
	// Limits may only lower the defaults, up to the ceilings of nodeapp.
	Limits *UploadLimits `json:"limits,omitempty"`
}

// UploadLimits bound an uploaded archive; zero fields mean the defaults (200 MiB, 1 GiB, 20000 entries).
type UploadLimits struct {
	MaxArchiveBytes  int64 `json:"maxArchiveBytes"`
	MaxUnpackedBytes int64 `json:"maxUnpackedBytes"`
	MaxEntries       int   `json:"maxEntries"`
}

var uploadStageName = regexp.MustCompile(`^[a-f0-9]{24}\.(zip|tar\.gz|tgz)$`)

// Validate checks the staged file name, the digest and the limits.
func (u UploadSource) Validate() error {
	if !uploadStageName.MatchString(u.Name) {
		return invalid("source.upload.name must be <24 hex>.zip, .tar.gz or .tgz")
	}
	if u.SHA256 != "" && !hexSHA256.MatchString(u.SHA256) {
		return invalid("source.upload.sha256 must be 64 lowercase hex digits")
	}
	if l := u.Limits; l != nil && (l.MaxArchiveBytes < 0 || l.MaxUnpackedBytes < 0 || l.MaxEntries < 0) {
		return invalid("source.upload.limits must not be negative")
	}
	return nil
}

// Image is a container image reference.
type Image struct {
	Name   string `json:"name"`
	Tag    string `json:"tag"`
	Digest string `json:"digest,omitempty"`
}

// HealthCheck is the deploy verification of N10. Zero fields mean defaults:
// path "/", any 2xx/3xx, timeout 5 s, observation 60 s.
type HealthCheck struct {
	// TCP, if set, is the whole check: a TCP connect to this port (runtime image only); every other field stays zero.
	TCP            *int   `json:"tcp,omitempty"`
	Path           string `json:"path"`
	ExpectedStatus int    `json:"expectedStatus"`
	TimeoutSeconds int    `json:"timeoutSeconds"`
	ObserveSeconds int    `json:"observeSeconds"`
	// TLS is set by nexusd itself (binary.tls), never by the caller: the probe speaks HTTPS to the cell address and does not verify
	// the certificate (the target is the workload inside the cell).
	TLS bool `json:"-"`
}

// Validate checks the ranges.
func (h HealthCheck) Validate() error {
	if h.TCP != nil {
		if *h.TCP < 1 || *h.TCP > 65535 || h.Path != "" || h.ExpectedStatus != 0 || h.TimeoutSeconds != 0 || h.ObserveSeconds != 0 {
			return invalid("healthCheck.tcp is a port (1-65535) and excludes the other fields")
		}
		return nil
	}
	if !healthPath.MatchString(h.Path) {
		return invalid("invalid healthCheck.path")
	}
	if h.ExpectedStatus != 0 && (h.ExpectedStatus < 100 || h.ExpectedStatus > 599) {
		return invalid("healthCheck.expectedStatus must be 100-599")
	}
	if h.TimeoutSeconds < 0 || h.TimeoutSeconds > 300 || h.ObserveSeconds < 0 || h.ObserveSeconds > 600 {
		return invalid("healthCheck.timeoutSeconds 0-300, observeSeconds 0-600")
	}
	return nil
}

// Env is an environment set: flat {KEY: value}, or for compose apps nested
// per compose service {"<service>": {KEY: value}} (N7). Mixed forms are
// rejected. The values never appear in logs, results or events.
type Env struct {
	Flat   map[string]string
	Nested map[string]map[string]string
}

// UnmarshalJSON accepts the flat and the nested form.
func (e *Env) UnmarshalJSON(data []byte) error {
	if string(bytes.TrimSpace(data)) == "null" {
		return nil
	}
	var raw map[string]json.RawMessage
	if err := json.Unmarshal(data, &raw); err != nil {
		return err
	}
	e.Flat, e.Nested = map[string]string{}, map[string]map[string]string{}
	for k, v := range raw {
		if len(v) > 0 && v[0] == '{' {
			var m map[string]string
			if err := json.Unmarshal(v, &m); err != nil {
				return err
			}
			e.Nested[k] = m
		} else {
			var s string
			if err := json.Unmarshal(v, &s); err != nil {
				return err
			}
			e.Flat[k] = s
		}
	}
	if len(e.Flat) > 0 && len(e.Nested) > 0 {
		return fmt.Errorf("env mixes flat and nested entries")
	}
	if len(e.Nested) == 0 {
		e.Nested = nil
	} else {
		e.Flat = nil
	}
	return nil
}

// MarshalJSON writes the form that is set.
func (e Env) MarshalJSON() ([]byte, error) {
	if e.Nested != nil {
		return json.Marshal(e.Nested)
	}
	if e.Flat == nil {
		return []byte("{}"), nil
	}
	return json.Marshal(e.Flat)
}

// Validate checks key and value shapes; nested is only allowed when the
// caller says so.
func (e Env) Validate(nestedOK bool) error {
	if e.Nested != nil && !nestedOK {
		return invalid("nested env is only allowed for compose apps")
	}
	check := func(m map[string]string) error {
		if len(m) > 256 {
			return invalid("env has too many entries (max 256)")
		}
		for k, v := range m {
			if !envKey.MatchString(k) || len(v) > 32<<10 || strings.ContainsRune(v, 0) {
				return invalid("invalid env entry")
			}
		}
		return nil
	}
	if err := check(e.Flat); err != nil {
		return err
	}
	if len(e.Nested) > 64 {
		return invalid("env has too many compose services (max 64)")
	}
	for svc, m := range e.Nested {
		if !composeSvc.MatchString(svc) {
			return invalid("invalid compose service name in env")
		}
		if err := check(m); err != nil {
			return err
		}
	}
	return nil
}

// Catalog selects a catalog entry with its inputs.
type Catalog struct {
	ID     string         `json:"id"`
	Inputs map[string]any `json:"inputs"`
}

// DeployArgs are the arguments of workload.deploy.
type DeployArgs struct {
	Cell             string       `json:"cell"`
	Service          string       `json:"service"`
	Label            string       `json:"label"`
	Kind             string       `json:"kind"` // website | app | catalog
	Runtime          string       `json:"runtime"`
	Source           *Source      `json:"source"`
	Image            *Image       `json:"image"`
	Catalog          *Catalog     `json:"catalog"`
	Port             *int         `json:"port"`
	Env              Env          `json:"env"`
	HealthCheck      *HealthCheck `json:"healthCheck"`
	ExclusiveVolume  bool         `json:"exclusiveVolume"`
	PolicyExceptions []string     `json:"policyExceptions"`
	// DocumentRoot is the start directory of a website, relative to the web root of the environment (www); "" = ".".
	DocumentRoot string `json:"documentRoot,omitempty"`
	// Additive extension of the runtimes (nexusd-ops.md, "Laufzeiten und Pakete"): only for php websites / node apps, null otherwise.
	Php  *PhpDeploy  `json:"php,omitempty"`
	Node *NodeDeploy `json:"node,omitempty"`
	// Binary: only for kind app with runtime binary (a prebuilt release program), null otherwise.
	Binary *BinaryDeploy `json:"binary,omitempty"`
	// Only for runtime image (container services, ADR-0028); absent otherwise.
	Ports               []ImagePort    `json:"ports,omitempty"`
	Volumes             []ImageVolume  `json:"volumes,omitempty"`
	Limits              *Limits        `json:"limits,omitempty"`
	Egress              []string       `json:"egress,omitempty"`
	Upstream            *ImageUpstream `json:"upstream,omitempty"`
	TLSInsecureInternal bool           `json:"tlsInsecureInternal,omitempty"`
	RunAsNonRoot        bool           `json:"runAsNonRoot,omitempty"`
	// Only for kind app, runtime compose: an operator stack (ADR-0030); absent otherwise.
	Stack *StackDeploy `json:"stack,omitempty"`
}

func opInvalid(format string, a ...any) error { return Errorf(CodeOpInvalid, format, a...) }

// Validate checks cell, service and the per-kind field rules of the contract.
// Fields that must be null for a kind yield op.invalid; malformed values
// yield args.invalid.
func (a DeployArgs) Validate() error {
	if err := ValidName(a.Cell); err != nil {
		return err
	}
	if err := ValidService(a.Service); err != nil {
		return err
	}
	if err := ValidLabel(a.Label); err != nil {
		return err
	}
	if a.Stack != nil {
		if err := a.validateStack(); err != nil {
			return err
		}
	}
	if a.Php != nil && (a.Kind != "website" || (a.Runtime != "php" && a.Runtime != "php-legacy")) {
		return opInvalid("php is only allowed for kind website with runtime php or php-legacy")
	}
	if a.Node != nil && (a.Kind != "app" || a.Runtime != "node") {
		return opInvalid("node is only allowed for kind app with runtime node")
	}
	if a.Binary != nil && (a.Kind != "app" || a.Runtime != "binary") {
		return opInvalid("binary is only allowed for kind app with runtime binary")
	}
	switch a.Kind {
	case "website":
		switch a.Runtime {
		case "static", "php", "php-legacy":
		default:
			return invalid("website runtime must be static, php or php-legacy")
		}
		if a.Image != nil || a.Catalog != nil || a.Port != nil {
			return opInvalid("website allows only source (or null); image, catalog and port must be null")
		}
	case "app":
		switch a.Runtime {
		case "dockerfile", "compose", "auto", "node":
			if a.Source == nil {
				return opInvalid("app runtime %s requires source", a.Runtime)
			}
			if a.Image != nil {
				return opInvalid("image must be null for runtime %s", a.Runtime)
			}
		case "binary":
			if a.Binary == nil {
				return opInvalid("app runtime binary requires binary")
			}
			if a.Source != nil || a.Image != nil {
				return opInvalid("source and image must be null for runtime binary")
			}
		case "image":
			if a.Image == nil {
				return opInvalid("app runtime image requires image")
			}
			if a.Source != nil {
				return opInvalid("source must be null for runtime image")
			}
			if err := a.validateImage(); err != nil {
				return err
			}
		default:
			return invalid("app runtime must be dockerfile, compose, auto, node, binary or image")
		}
		if a.Catalog != nil {
			return opInvalid("catalog must be null for kind app")
		}
		if a.Port == nil && a.Runtime != "image" && a.Stack == nil { // a container service may have no web port (a game server)
			return opInvalid("port is required for kind app")
		}
	case "catalog":
		if a.Runtime != "compose" {
			return invalid("catalog runtime must be compose")
		}
		if a.Catalog == nil {
			return opInvalid("catalog is required for kind catalog")
		}
		if a.Source != nil || a.Image != nil {
			return opInvalid("source and image must be null for kind catalog")
		}
		if a.Port == nil {
			return opInvalid("port is required for kind catalog")
		}
	default:
		return invalid("kind must be website, app or catalog")
	}
	if a.imageFieldsSet() && (a.Kind != "app" || a.Runtime != "image") {
		return opInvalid("ports, volumes, limits, egress, upstream, tlsInsecureInternal and runAsNonRoot are only allowed for runtime image")
	}
	if a.Port != nil && (*a.Port < 1 || *a.Port > 65535) {
		return invalid("port must be 1-65535")
	}
	if s := a.Source; s != nil && s.Stack {
		if s.Git != "" || s.Ref != "" || s.Private || s.Upload != nil {
			return opInvalid("source.stack excludes git, ref, private and upload")
		}
		if a.Kind != "app" || a.Runtime != "node" {
			return opInvalid("source.stack is only allowed for kind app with runtime node")
		}
	} else if s := a.Source; s != nil && s.Upload != nil {
		if s.Git != "" || s.Ref != "" || s.Private {
			return opInvalid("source.upload excludes git, ref and private")
		}
		if a.Kind != "app" || a.Runtime != "node" {
			return opInvalid("source.upload is only allowed for kind app with runtime node")
		}
		if err := s.Upload.Validate(); err != nil {
			return err
		}
	} else if s != nil {
		if err := validGit(s.Git); err != nil {
			return err
		}
		if err := validRef(s.Ref); err != nil {
			return err
		}
		if s.Private {
			if err := ValidPrivateGit(s.Git); err != nil {
				return err
			}
		}
	}
	if i := a.Image; i != nil && a.Runtime != "image" && (!imageName.MatchString(i.Name) || !imageTag.MatchString(i.Tag) ||
		(i.Digest != "" && !imgDigest.MatchString(i.Digest))) {
		return invalid("invalid image name, tag or digest")
	}
	if h := a.HealthCheck; h != nil {
		if err := h.Validate(); err != nil {
			return err
		}
	}
	if err := ValidRuleIDs(a.PolicyExceptions); err != nil {
		return err
	}
	if c := a.Catalog; c != nil && !catalogID.MatchString(c.ID) {
		return invalid("invalid catalog id")
	}
	if a.DocumentRoot != "" {
		if a.Kind != "website" {
			return opInvalid("documentRoot is only allowed for kind website")
		}
		if err := ValidDocumentRoot(a.DocumentRoot); err != nil {
			return err
		}
	}
	if a.Php != nil {
		if err := a.Php.Validate(); err != nil {
			return err
		}
	}
	if a.Node != nil {
		if err := a.Node.validateFor(a.Source); err != nil {
			return err
		}
	}
	if a.Binary != nil {
		if err := a.Binary.Validate(); err != nil {
			return err
		}
	}
	if a.Kind == "app" && a.Runtime == "image" {
		return nil // validateImage checked the environment with the stricter rules
	}
	return a.Env.Validate(a.Kind == "app" && a.Runtime == "compose")
}

// RestartArgs are the arguments of workload.restart. Env, if set, replaces
// the complete environment of the service (no new revision).
type RestartArgs struct {
	Cell           string `json:"cell"`
	Service        string `json:"service"`
	ComposeService string `json:"composeService,omitempty"`
	Env            *Env   `json:"env"`
	// DocumentRoot (websites only): when set, the start directory is changed (Caddyfile re-rendered, no new revision).
	DocumentRoot *string `json:"documentRoot,omitempty"`
}

// Validate checks names and env shape.
func (a RestartArgs) Validate() error {
	if err := (ServiceRef{Cell: a.Cell, Service: a.Service, ComposeService: a.ComposeService}).Validate(); err != nil {
		return err
	}
	if a.DocumentRoot != nil {
		if err := ValidDocumentRoot(*a.DocumentRoot); err != nil {
			return err
		}
	}
	if a.Env != nil {
		return a.Env.Validate(true)
	}
	return nil
}

// ServiceRef addresses a service in a cell (workload.start/stop/restart/status,
// database.delete, database.rotate_password).
type ServiceRef struct {
	Cell    string `json:"cell"`
	Service string `json:"service"`
	// ComposeService names one compose service of the stack Service (workload.status|start|stop|restart|logs|delete only;
	// empty = the whole stack, or a service that is not a stack). Database operations refuse it.
	ComposeService string `json:"composeService,omitempty"`
}

// Validate checks cell and service names.
func (a ServiceRef) Validate() error {
	if err := ValidName(a.Cell); err != nil {
		return err
	}
	if err := ValidService(a.Service); err != nil {
		return err
	}
	return ValidComposeService(a.ComposeService)
}

// LogsArgs are the arguments of workload.logs.
type LogsArgs struct {
	Cell           string `json:"cell"`
	Service        string `json:"service"`
	ComposeService string `json:"composeService,omitempty"`
	Lines          int    `json:"lines"`
}

// Validate checks cell, service and line count.
func (a LogsArgs) Validate() error {
	if err := (ServiceRef{Cell: a.Cell, Service: a.Service, ComposeService: a.ComposeService}).Validate(); err != nil {
		return err
	}
	if a.Lines < 1 || a.Lines > 1000 {
		return invalid("lines must be 1-1000")
	}
	return nil
}

// WorkloadDeleteArgs are the arguments of workload.delete.
type WorkloadDeleteArgs struct {
	Cell           string `json:"cell"`
	Service        string `json:"service"`
	ComposeService string `json:"composeService,omitempty"`
	PurgeData      bool   `json:"purgeData"`
}

// Validate checks cell and service names.
func (a WorkloadDeleteArgs) Validate() error {
	return ServiceRef{Cell: a.Cell, Service: a.Service, ComposeService: a.ComposeService}.Validate()
}

// WorkloadStatus is the status of a service or database.
type WorkloadStatus struct {
	Service   string `json:"service"`
	Label     string `json:"label"`
	Kind      string `json:"kind"`   // website | app | catalog | database
	State     string `json:"state"`  // running | stopped | starting | failed | absent
	Health    string `json:"health"` // healthy | unhealthy | unknown
	Revision  string `json:"revision"`
	StartedAt string `json:"startedAt"`
	Restarts  int    `json:"restarts"`
	// Services is set for a stack (workload.status without composeService): one entry per compose service.
	Services []StackServiceState `json:"services,omitempty"`
}

// DatabaseCreateArgs are the arguments of database.create.
type DatabaseCreateArgs struct {
	Cell     string `json:"cell"`
	Service  string `json:"service"`
	Label    string `json:"label"`
	Engine   string `json:"engine"`
	Version  string `json:"version"`
	Database string `json:"database"`
}

// Validate checks names, engine, version and database name.
func (a DatabaseCreateArgs) Validate() error {
	if err := (ServiceRef{Cell: a.Cell, Service: a.Service}).Validate(); err != nil {
		return err
	}
	if err := ValidLabel(a.Label); err != nil {
		return err
	}
	if a.Engine != "mariadb" && a.Engine != "mysql" && a.Engine != "postgres" {
		return invalid("engine must be mariadb, mysql or postgres")
	}
	if !dbVersion.MatchString(a.Version) || len(a.Version) > 20 {
		return invalid("invalid database version")
	}
	if !dbName.MatchString(a.Database) {
		return invalid("invalid database name")
	}
	return nil
}

// DatabaseCreateResult is the only place where a database password is emitted.
type DatabaseCreateResult struct {
	Host     string `json:"host"`
	Port     int    `json:"port"`
	Database string `json:"database"`
	Username string `json:"username"`
	Password string `json:"password"`
}

// RotateResult is the result of database.rotate_password.
type RotateResult struct {
	Password  string `json:"password"`
	RotatedAt string `json:"rotatedAt"`
}

// ExportArgs are the arguments of cell.export.
type ExportArgs struct {
	Name       string `json:"name"`
	SnapshotID string `json:"snapshotId"`
}

// Validate checks cell name and snapshot id.
func (a ExportArgs) Validate() error {
	if err := ValidName(a.Name); err != nil {
		return err
	}
	if !snapID.MatchString(a.SnapshotID) {
		return invalid("invalid snapshot id")
	}
	return nil
}

// ExportResult is the result of cell.export.
type ExportResult struct {
	ExportID      string `json:"exportId"`
	SizeBytes     int64  `json:"sizeBytes"`
	SHA256        string `json:"sha256"`
	TransferToken string `json:"transferToken"`
	ExpiresAt     string `json:"expiresAt"`
}

// ImportFrom locates an export: on the source node (address, exportId, transferToken: the target pulls it), or already pushed into this node's
// staging area by the relay (importId: a move between nodes, ADR-0029 MN-30, where the target has no route to the source). Exactly one form.
type ImportFrom struct {
	Address       string `json:"address,omitempty"` // host:port (http) or http(s)://host:port
	ExportID      string `json:"exportId,omitempty"`
	TransferToken string `json:"transferToken,omitempty"`
	ImportID      string `json:"importId,omitempty"`
	SHA256        string `json:"sha256"`
}

// ImportArgs are the arguments of cell.import.
type ImportArgs struct {
	Name      string     `json:"name"`
	Label     string     `json:"label"`
	Isolation string     `json:"isolation"`
	Limits    Limits     `json:"limits"`
	From      ImportFrom `json:"from"`
}

// Validate checks the cell definition and the transfer coordinates.
func (a ImportArgs) Validate() error {
	if err := (CellCreateArgs{Name: a.Name, Label: a.Label, Isolation: a.Isolation, Limits: a.Limits}).Validate(); err != nil {
		return err
	}
	f := a.From
	if f.ImportID != "" { // staged by the relay: nothing to pull, nothing to name
		if f.Address != "" || f.ExportID != "" || f.TransferToken != "" {
			return invalid("from: either importId or address, exportId and transferToken")
		}
		if !ImportIDRe.MatchString(f.ImportID) || !hexSHA256.MatchString(f.SHA256) {
			return invalid("invalid from.importId or from.sha256")
		}
		return nil
	}
	if !exportID.MatchString(f.ExportID) || !tokenChars.MatchString(f.TransferToken) || !hexSHA256.MatchString(f.SHA256) {
		return invalid("invalid from.exportId, from.transferToken or from.sha256")
	}
	_, err := NormalizeAddress(f.Address)
	return err
}

// ImportIDRe is the shape of a staged import (cell.import.prepare).
var ImportIDRe = regexp.MustCompile(`^imp-[0-9a-f]{24}$`)

// MaxImportBytes bounds a staged import (the export limit of the incus backend).
const MaxImportBytes = 8 << 30

// ImportPrepareArgs are the arguments of cell.import.prepare: the target of a move announces the export it is about to receive through the relay.
type ImportPrepareArgs struct {
	SHA256    string `json:"sha256"`
	SizeBytes int64  `json:"sizeBytes"`
}

// Validate implements the strict decoding contract.
func (a ImportPrepareArgs) Validate() error {
	if !hexSHA256.MatchString(a.SHA256) {
		return invalid("sha256 must be 64 lower-case hex characters")
	}
	if a.SizeBytes < 1 || a.SizeBytes > MaxImportBytes {
		return invalid("sizeBytes must be 1..%d", int64(MaxImportBytes))
	}
	return nil
}

// ImportPrepareResult is the result of cell.import.prepare: the single-use ticket of PUT /v1/imports/{ticket} and the id cell.import names.
type ImportPrepareResult struct {
	ImportID  string `json:"importId"`
	Ticket    string `json:"ticket"`
	ExpiresAt string `json:"expiresAt"`
}

// NormalizeAddress turns "host:port" or "http(s)://host:port" into a base URL
// without path.
func NormalizeAddress(addr string) (string, error) {
	if !strings.Contains(addr, "://") {
		addr = "http://" + addr
	}
	u, err := url.Parse(addr)
	if err != nil || (u.Scheme != "http" && u.Scheme != "https") || u.Hostname() == "" || u.Port() == "" ||
		(u.Path != "" && u.Path != "/") || u.User != nil || u.RawQuery != "" || u.Fragment != "" {
		return "", invalid("from.address must be host:port")
	}
	if _, perr := netip.ParseAddr(u.Hostname()); perr != nil && ValidHost(u.Hostname()) != nil {
		return "", invalid("from.address host must be a DNS name or IP")
	}
	if p, perr := strconv.Atoi(u.Port()); perr != nil || p < 1 || p > 65535 || !digits.MatchString(u.Port()) {
		return "", invalid("from.address port must be 1-65535")
	}
	return u.Scheme + "://" + u.Host, nil
}

// APILevel is the level of the operation set; the control plane only sends the basic operations to a node more than one level away.
const APILevel = 1

// NodeInfo is the result of node.info.
type NodeInfo struct {
	NodeID        string   `json:"nodeId"` // the id approvals are bound to (ADR-0017)
	Hostname      string   `json:"hostname"`
	Version       string   `json:"version"`
	Channel       string   `json:"channel"`
	Backend       string   `json:"backend"`
	PublicKey     string   `json:"publicKey"`   // the first key of Keys (Ed25519, SPKI PEM)
	Keys          []string `json:"keys"`        // the key set of the identity (ADR-0029)
	Fingerprint   string   `json:"fingerprint"` // SHA-256 over the sorted single fingerprints, 64 hex
	APILevel      int      `json:"apiLevel"`
	Mode          string   `json:"mode"` // standalone | worker
	Joined        bool     `json:"joined"`
	Active        bool     `json:"active"`
	CPUCount      int      `json:"cpuCount"`
	MemoryTotalMB int      `json:"memoryTotalMB"`
	UptimeSeconds int64    `json:"uptimeSeconds"`
}
