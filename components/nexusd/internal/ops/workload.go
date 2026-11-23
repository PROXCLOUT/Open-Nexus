package ops

import (
	"net/url"
	"regexp"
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
)

// Source is a git source for workload.deploy.
type Source struct {
	Git string `json:"git"`
	Ref string `json:"ref"`
}

// Image is a container image reference.
type Image struct {
	Name string `json:"name"`
	Tag  string `json:"tag"`
}

// Catalog selects a catalog entry with its inputs.
type Catalog struct {
	ID     string         `json:"id"`
	Inputs map[string]any `json:"inputs"`
}

// DeployArgs are the arguments of workload.deploy.
type DeployArgs struct {
	Cell    string            `json:"cell"`
	Service string            `json:"service"`
	Kind    string            `json:"kind"` // website | app | catalog
	Runtime string            `json:"runtime"`
	Source  *Source           `json:"source"`
	Image   *Image            `json:"image"`
	Catalog *Catalog          `json:"catalog"`
	Port    *int              `json:"port"`
	Env     map[string]string `json:"env"`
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
		case "dockerfile", "compose", "auto":
			if a.Source == nil {
				return opInvalid("app runtime %s requires source", a.Runtime)
			}
			if a.Image != nil {
				return opInvalid("image must be null for runtime %s", a.Runtime)
			}
		case "image":
			if a.Image == nil {
				return opInvalid("app runtime image requires image")
			}
			if a.Source != nil {
				return opInvalid("source must be null for runtime image")
			}
		default:
			return invalid("app runtime must be dockerfile, compose, auto or image")
		}
		if a.Catalog != nil {
			return opInvalid("catalog must be null for kind app")
		}
		if a.Port == nil {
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
	if a.Port != nil && (*a.Port < 1 || *a.Port > 65535) {
		return invalid("port must be 1-65535")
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
	if i := a.Image; i != nil && (!imageName.MatchString(i.Name) || !imageTag.MatchString(i.Tag)) {
		return invalid("invalid image name or tag")
	}
	if c := a.Catalog; c != nil && !catalogID.MatchString(c.ID) {
		return invalid("invalid catalog id")
	}
	if len(a.Env) > 256 {
		return invalid("env has too many entries (max 256)")
	}
	for k, v := range a.Env {
		if !envKey.MatchString(k) || len(v) > 32<<10 || strings.ContainsRune(v, 0) {
			return invalid("invalid env entry")
		}
	}
	return nil
}

// ServiceRef addresses a service in a cell (workload.start/stop/restart/status,
// database.delete, database.rotate_password).
type ServiceRef struct {
	Cell    string `json:"cell"`
	Service string `json:"service"`
}

// Validate checks cell and service names.
func (a ServiceRef) Validate() error {
	if err := ValidName(a.Cell); err != nil {
		return err
	}
	return ValidService(a.Service)
}

// LogsArgs are the arguments of workload.logs.
type LogsArgs struct {
	Cell    string `json:"cell"`
	Service string `json:"service"`
	Lines   int    `json:"lines"`
}

// Validate checks cell, service and line count.
func (a LogsArgs) Validate() error {
	if err := (ServiceRef{a.Cell, a.Service}).Validate(); err != nil {
		return err
	}
	if a.Lines < 1 || a.Lines > 1000 {
		return invalid("lines must be 1-1000")
	}
	return nil
}

// WorkloadDeleteArgs are the arguments of workload.delete.
type WorkloadDeleteArgs struct {
	Cell      string `json:"cell"`
	Service   string `json:"service"`
	PurgeData bool   `json:"purgeData"`
}

// Validate checks cell and service names.
func (a WorkloadDeleteArgs) Validate() error { return ServiceRef{a.Cell, a.Service}.Validate() }

// WorkloadStatus is the status of a service or database.
type WorkloadStatus struct {
	Service   string `json:"service"`
	Kind      string `json:"kind"`   // website | app | catalog | database
	State     string `json:"state"`  // running | stopped | starting | failed | absent
	Health    string `json:"health"` // healthy | unhealthy | unknown
	Revision  string `json:"revision"`
	StartedAt string `json:"startedAt"`
	Restarts  int    `json:"restarts"`
}

// DatabaseCreateArgs are the arguments of database.create.
type DatabaseCreateArgs struct {
	Cell     string `json:"cell"`
	Service  string `json:"service"`
	Engine   string `json:"engine"`
	Version  string `json:"version"`
	Database string `json:"database"`
}

// Validate checks names, engine, version and database name.
func (a DatabaseCreateArgs) Validate() error {
	if err := (ServiceRef{a.Cell, a.Service}).Validate(); err != nil {
		return err
	}
	if a.Engine != "mariadb" && a.Engine != "postgres" {
		return invalid("engine must be mariadb or postgres")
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

// ImportFrom locates an export on the source node.
type ImportFrom struct {
	Address       string `json:"address"` // host:port (http) or http(s)://host:port
	ExportID      string `json:"exportId"`
	TransferToken string `json:"transferToken"`
	SHA256        string `json:"sha256"`
}

// ImportArgs are the arguments of cell.import.
type ImportArgs struct {
	Name      string     `json:"name"`
	Isolation string     `json:"isolation"`
	Limits    Limits     `json:"limits"`
	From      ImportFrom `json:"from"`
}

// Validate checks the cell definition and the transfer coordinates.
func (a ImportArgs) Validate() error {
	if err := (CellCreateArgs{Name: a.Name, Isolation: a.Isolation, Limits: a.Limits}).Validate(); err != nil {
		return err
	}
	f := a.From
	if !exportID.MatchString(f.ExportID) || !tokenChars.MatchString(f.TransferToken) || !hexSHA256.MatchString(f.SHA256) {
		return invalid("invalid from.exportId, from.transferToken or from.sha256")
	}
	_, err := NormalizeAddress(f.Address)
	return err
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
	return u.Scheme + "://" + u.Host, nil
}

// NodeInfo is the result of node.info.
type NodeInfo struct {
	Hostname           string `json:"hostname"`
	Version            string `json:"version"`
	Channel            string `json:"channel"`
	Backend            string `json:"backend"`
	PublicKey          string `json:"publicKey"`
	WireguardPublicKey string `json:"wireguardPublicKey"`
	Mode               string `json:"mode"` // standalone | worker
	Joined             bool   `json:"joined"`
	CPUCount           int    `json:"cpuCount"`
	MemoryTotalMB      int    `json:"memoryTotalMB"`
	UptimeSeconds      int64  `json:"uptimeSeconds"`
}
