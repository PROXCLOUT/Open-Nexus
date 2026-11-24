package ops

import (
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"net/url"
	"regexp"
	"strings"
)

// Sicherung auf Ziele mit restic (contracts/nexusd-ops.md, "restic (Sicherung auf Ziele)").
//
// Secrets (passphrase, credentials) travel only inside the signed body. They
// are never part of an error text, a resource name, an event or a log line:
// validation messages name fields, never values. The real backend hands them
// to the one restic process via tmpfs file / process environment.

// Error codes of this section.
const (
	CodeBackupTargetInvalid   = "backup.target_invalid"
	CodeBackupRepoExists      = "backup.repository_exists"
	CodeBackupHostKeyMismatch = "backup.host_key_mismatch"
	CodeBackupRepoNotFound    = "backup.repository_not_found"
	CodeBackupPlainFTP        = "backup.plain_ftp_not_allowed"
	CodeBackupObjectLocked    = "backup.object_locked"
	CodeBackupWrongPassphrase = "backup.wrong_passphrase"
	CodeBackupPathNotFound    = "backup.path_not_found"
	CodeBackupTargetDown      = "backup.target_unreachable"
	CodeBackupRepoCorrupt     = "backup.repository_corrupt"
)

var (
	resticPassphrase = regexp.MustCompile(`^[A-Za-z0-9_-]{32,128}$`)
	resticSnapID     = regexp.MustCompile(`^[0-9a-f]{8,64}$`)
	hostRe           = regexp.MustCompile(`^[A-Za-z0-9]([A-Za-z0-9.-]{0,251}[A-Za-z0-9])?$`)
	ipv6Re           = regexp.MustCompile(`^[0-9A-Fa-f:]{2,45}$`)
	bucketRe         = regexp.MustCompile(`^[a-z0-9][a-z0-9._-]{1,62}$`)
	userRe           = regexp.MustCompile(`^[A-Za-z0-9._@-]{1,64}$`)
	regionRe         = regexp.MustCompile(`^[A-Za-z0-9-]{1,40}$`)
	pathRe           = regexp.MustCompile(`^[A-Za-z0-9._/@+=:-]{0,500}$`)
	storageClassRe   = regexp.MustCompile(`^[A-Z0-9_]{1,40}$`)
	hostKeyRe        = regexp.MustCompile(`^SHA256:[A-Za-z0-9+/]{43}$`)
	credKeyRe        = regexp.MustCompile(`^[A-Za-z][A-Za-z0-9]{0,31}$`)
	hookRe           = regexp.MustCompile(`^[a-z][a-z0-9_.]{0,63}$`)
	tagRe            = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9._:-]{0,63}$`)
	globRe           = regexp.MustCompile(`^[A-Za-z0-9._/*?@+=-]{1,200}$`)
)

// BackupTargetTypes are the supported target types.
var BackupTargetTypes = []string{"s3", "b2", "azure", "gcs", "swift", "sftp", "ftp", "rest", "local", "node", "rclone"}

// BackupTargetConfig is the typed connection (the same fields as the API's BackupTargetConfig).
type BackupTargetConfig struct {
	Provider           *string `json:"provider,omitempty"`
	Endpoint           *string `json:"endpoint,omitempty"`
	Region             *string `json:"region,omitempty"`
	Bucket             *string `json:"bucket,omitempty"`
	Prefix             *string `json:"prefix,omitempty"`
	PathStyle          *bool   `json:"pathStyle,omitempty"`
	StorageClass       *string `json:"storageClass,omitempty"`
	AccountName        *string `json:"accountName,omitempty"`
	Container          *string `json:"container,omitempty"`
	Host               *string `json:"host,omitempty"`
	Port               *int    `json:"port,omitempty"`
	Username           *string `json:"username,omitempty"`
	Path               *string `json:"path,omitempty"`
	HostKeyFingerprint *string `json:"hostKeyFingerprint,omitempty"`
	AppendOnly         *bool   `json:"appendOnly,omitempty"`
	NodeID             *string `json:"nodeId,omitempty"`
	RcloneBackend      *string `json:"rcloneBackend,omitempty"`
	FtpTls             *string `json:"ftpTls,omitempty"`
	AllowPlainFtp      *bool   `json:"allowPlainFtp,omitempty"`
	FtpTlsVerify       *bool   `json:"ftpTlsVerify,omitempty"`
}

// BackupTarget is the typed connection of one repository.
type BackupTarget struct {
	Type   string             `json:"type"`
	Config BackupTargetConfig `json:"config"`
}

// allowed config fields per target type.
var targetFields = map[string][]string{
	"s3":     {"provider", "endpoint", "region", "bucket", "prefix", "pathStyle", "storageClass"},
	"b2":     {"bucket", "prefix"},
	"azure":  {"accountName", "container", "prefix"},
	"gcs":    {"bucket", "prefix"},
	"swift":  {"endpoint", "container", "prefix", "region"},
	"sftp":   {"host", "port", "username", "path", "hostKeyFingerprint"},
	"ftp":    {"host", "port", "username", "path", "ftpTls", "allowPlainFtp", "ftpTlsVerify"},
	"rest":   {"endpoint", "prefix", "appendOnly"},
	"local":  {"path"},
	"node":   {"nodeId", "path"},
	"rclone": {"rcloneBackend", "path"},
}

var s3Providers = map[string]bool{"aws": true, "cloudflare_r2": true, "hetzner": true, "wasabi": true, "backblaze_s3": true, "ionos": true, "minio": true, "garage": true, "ceph": true, "other": true}

func (c BackupTargetConfig) present() map[string]bool {
	m := map[string]bool{}
	set := func(name string, ok bool) {
		if ok {
			m[name] = true
		}
	}
	set("provider", c.Provider != nil)
	set("endpoint", c.Endpoint != nil)
	set("region", c.Region != nil)
	set("bucket", c.Bucket != nil)
	set("prefix", c.Prefix != nil)
	set("pathStyle", c.PathStyle != nil)
	set("storageClass", c.StorageClass != nil)
	set("accountName", c.AccountName != nil)
	set("container", c.Container != nil)
	set("host", c.Host != nil)
	set("port", c.Port != nil)
	set("username", c.Username != nil)
	set("path", c.Path != nil)
	set("hostKeyFingerprint", c.HostKeyFingerprint != nil)
	set("appendOnly", c.AppendOnly != nil)
	set("nodeId", c.NodeID != nil)
	set("rcloneBackend", c.RcloneBackend != nil)
	set("ftpTls", c.FtpTls != nil)
	set("allowPlainFtp", c.AllowPlainFtp != nil)
	set("ftpTlsVerify", c.FtpTlsVerify != nil)
	return m
}

func str(p *string) string {
	if p == nil {
		return ""
	}
	return *p
}

// FtpTlsMode returns the effective FTP transport mode (default explicit TLS).
func (c BackupTargetConfig) FtpTlsMode() string {
	if c.FtpTls == nil || *c.FtpTls == "" {
		return "explicit"
	}
	return *c.FtpTls
}

func targetInvalid(format string, a ...any) error {
	return Errorf(CodeBackupTargetInvalid, format, a...)
}

// Validate checks the type, the fields allowed for it and every value against a fixed pattern.
func (t BackupTarget) Validate() error {
	allowed, ok := targetFields[t.Type]
	if !ok {
		return targetInvalid("unknown target type")
	}
	have := t.Config.present()
	ok2 := map[string]bool{}
	for _, f := range allowed {
		ok2[f] = true
	}
	for f := range have {
		if !ok2[f] {
			return targetInvalid("config field '%s' does not belong to type '%s'", f, t.Type)
		}
	}
	need := func(f string) error {
		if !have[f] {
			return targetInvalid("config field '%s' is required for type '%s'", f, t.Type)
		}
		return nil
	}
	c := t.Config
	check := func(name string, v *string, re *regexp.Regexp) error {
		if v != nil && !re.MatchString(*v) {
			return targetInvalid("config field '%s' is malformed", name)
		}
		return nil
	}
	pathOK := func(name string, v *string) error {
		if v == nil {
			return nil
		}
		if !pathRe.MatchString(*v) || strings.Contains(*v, "..") || strings.Contains(*v, "//") {
			return targetInvalid("config field '%s' is malformed", name)
		}
		return nil
	}
	for _, e := range []error{
		check("region", c.Region, regionRe), check("bucket", c.Bucket, bucketRe), check("storageClass", c.StorageClass, storageClassRe),
		check("accountName", c.AccountName, regexp.MustCompile(`^[a-z0-9]{3,24}$`)), check("container", c.Container, regexp.MustCompile(`^[A-Za-z0-9._-]{1,63}$`)),
		check("username", c.Username, userRe), check("hostKeyFingerprint", c.HostKeyFingerprint, hostKeyRe),
		check("nodeId", c.NodeID, regexp.MustCompile(`^[0-9A-Za-z_-]{1,40}$`)),
		pathOK("path", c.Path), pathOK("prefix", c.Prefix),
	} {
		if e != nil {
			return e
		}
	}
	if c.Provider != nil && !s3Providers[*c.Provider] {
		return targetInvalid("config field 'provider' is unknown")
	}
	if c.Host != nil && !hostRe.MatchString(*c.Host) && !ipv6Re.MatchString(*c.Host) {
		return targetInvalid("config field 'host' is malformed")
	}
	if c.Port != nil && (*c.Port < 1 || *c.Port > 65535) {
		return targetInvalid("config field 'port' is out of range")
	}
	if c.Endpoint != nil {
		u, err := url.Parse(*c.Endpoint)
		if err != nil || (u.Scheme != "https" && u.Scheme != "http") || u.Host == "" || u.User != nil || u.RawQuery != "" || u.Fragment != "" ||
			!regexp.MustCompile(`^[A-Za-z0-9.:/_\[\]-]{1,300}$`).MatchString(*c.Endpoint) {
			return targetInvalid("config field 'endpoint' must be an http(s) URL without credentials")
		}
	}
	if c.RcloneBackend != nil {
		switch *c.RcloneBackend {
		case "webdav", "nextcloud", "dropbox", "onedrive", "gdrive", "ftp":
		default:
			return targetInvalid("config field 'rcloneBackend' is unknown")
		}
	}
	if c.FtpTls != nil {
		switch *c.FtpTls {
		case "explicit", "implicit", "none":
		default:
			return targetInvalid("config field 'ftpTls' is unknown")
		}
	}
	var req []string
	switch t.Type {
	case "s3", "b2", "gcs":
		req = []string{"bucket"}
	case "azure":
		req = []string{"accountName", "container"}
	case "swift":
		req = []string{"endpoint", "container"}
	case "sftp":
		req = []string{"host", "username", "hostKeyFingerprint"} // no trust on first use
	case "ftp":
		req = []string{"host", "username"}
	case "rest":
		req = []string{"endpoint"}
	case "local":
		req = []string{"path"}
	case "node":
		req = []string{"nodeId"}
	case "rclone":
		req = []string{"rcloneBackend"}
	}
	for _, f := range req {
		if err := need(f); err != nil {
			return err
		}
	}
	if t.Type == "ftp" {
		// FTPS is the default; plain FTP only with the operator's explicit opt-in.
		if t.Config.FtpTlsMode() == "none" && (c.AllowPlainFtp == nil || !*c.AllowPlainFtp) {
			return Errorf(CodeBackupPlainFTP, "plain FTP needs the explicit opt-in allowPlainFtp")
		}
		if t.Config.FtpTlsMode() != "none" && c.AllowPlainFtp != nil && *c.AllowPlainFtp {
			return targetInvalid("allowPlainFtp is only valid together with ftpTls 'none'")
		}
	}
	if t.Type == "local" && !strings.HasPrefix(*c.Path, "/") {
		return targetInvalid("config field 'path' must be absolute")
	}
	return nil
}

// Identity is a stable, secret-free label of the repository ("ftp:host/path"), used as audit resource and for the fake's repository key.
func (t BackupTarget) Identity() string {
	c := t.Config
	where := ""
	for _, v := range []*string{c.Bucket, c.Host, c.Endpoint, c.AccountName, c.NodeID, c.RcloneBackend, c.Path} {
		if v != nil && *v != "" {
			where = *v
			break
		}
	}
	if where == "" {
		where = "-"
	}
	rest := str(c.Prefix) + str(c.Path) + str(c.Container)
	if t.Type == "sftp" || t.Type == "ftp" {
		rest = str(c.Path)
	}
	return t.Type + ":" + where + "/" + strings.TrimPrefix(rest, "/")
}

// Hash is a short secret-free digest of the target (type and config), used as approval target.
func (t BackupTarget) Hash() string {
	b, _ := json.Marshal(t)
	sum := sha256.Sum256(b)
	return hex.EncodeToString(sum[:8])
}

// BackupCredentials holds the credential classes; only the one the operation needs is present.
type BackupCredentials struct {
	Write       map[string]string `json:"write,omitempty"`
	Read        map[string]string `json:"read,omitempty"`
	Maintenance map[string]string `json:"maintenance,omitempty"`
}

func validClass(name string, m map[string]string) error {
	if len(m) > 8 {
		return invalid("credentials.%s has too many fields", name)
	}
	for k, v := range m {
		if !credKeyRe.MatchString(k) {
			return invalid("credentials.%s has a malformed field name", name)
		}
		if len(v) > 16384 {
			return invalid("credentials.%s.%s is too long", name, k)
		}
	}
	return nil
}

// validateFor checks the classes: need is required and non-empty (unless the type has no credentials), allowed classes may be present.
func (c BackupCredentials) validateFor(t BackupTarget, need string, optional ...string) error {
	byName := map[string]map[string]string{"write": c.Write, "read": c.Read, "maintenance": c.Maintenance}
	allowed := map[string]bool{need: true}
	for _, o := range optional {
		allowed[o] = true
	}
	for n, m := range byName {
		if len(m) > 0 && !allowed[n] {
			return invalid("credentials.%s is not accepted by this operation", n)
		}
		if err := validClass(n, m); err != nil {
			return err
		}
	}
	if t.Type != "local" && t.Type != "node" && len(byName[need]) == 0 {
		return invalid("credentials.%s is required", need)
	}
	return nil
}

func validPassphrase(p string) error {
	if !resticPassphrase.MatchString(p) {
		return invalid("passphrase must be 32-128 characters of A-Z a-z 0-9 _ -")
	}
	return nil
}

// ResticBase is the common part: repository, credentials, passphrase.
type resticRepo struct {
	Target      BackupTarget      `json:"target"`
	Credentials BackupCredentials `json:"credentials"`
	Passphrase  string            `json:"passphrase"`
}

func (r resticRepo) validate(need string, optional ...string) error {
	if err := r.Target.Validate(); err != nil {
		return err
	}
	if err := r.Credentials.validateFor(r.Target, need, optional...); err != nil {
		return err
	}
	return validPassphrase(r.Passphrase)
}

func backupCellOK(cell string) bool { return cell == "platform" || cellName.MatchString(cell) }

// ---- init

// ResticInitArgs: restic init.
type ResticInitArgs struct {
	Target      BackupTarget      `json:"target"`
	Credentials BackupCredentials `json:"credentials"`
	Passphrase  string            `json:"passphrase"`
}

// Validate checks target, write credentials and passphrase.
func (a ResticInitArgs) Validate() error { return resticRepo(a).validate("write") }

// ResticInitResult is the result of backup.restic.init.
type ResticInitResult struct {
	RepositoryID string `json:"repositoryId"`
	Version      int    `json:"version"`
	Created      bool   `json:"created"`
}

// ---- backup

// ResticLimits are transfer limits of one backup.
type ResticLimits struct {
	UploadKbps   *int `json:"uploadKbps"`
	DownloadKbps *int `json:"downloadKbps"`
	Connections  int  `json:"connections"`
}

// ResticBackupArgs: restic backup of a protected snapshot (or the platform state).
type ResticBackupArgs struct {
	Target      BackupTarget      `json:"target"`
	Credentials BackupCredentials `json:"credentials"`
	Passphrase  string            `json:"passphrase"`
	Cell        string            `json:"cell"`
	SnapshotID  *string           `json:"snapshotId"`
	Tags        []string          `json:"tags"`
	Excludes    []string          `json:"excludes"`
	Limits      ResticLimits      `json:"limits"`
	Hooks       []string          `json:"hooks"`
	Databases   *bool             `json:"databases,omitempty"`
	Mail        *bool             `json:"mail,omitempty"`
}

// Validate checks everything; `platform` has no snapshot id, a cell needs one.
func (a ResticBackupArgs) Validate() error {
	if err := (resticRepo{a.Target, a.Credentials, a.Passphrase}).validate("write"); err != nil {
		return err
	}
	if !backupCellOK(a.Cell) {
		return invalid("cell must be c-<ulid> or platform")
	}
	if a.Cell == "platform" {
		if a.SnapshotID != nil {
			return invalid("snapshotId must be null for the platform scope")
		}
	} else if a.SnapshotID == nil || !snapID.MatchString(*a.SnapshotID) {
		return invalid("snapshotId is required for a cell")
	}
	if len(a.Tags) > 16 || len(a.Excludes) > 100 || len(a.Hooks) > 16 {
		return invalid("too many tags, excludes or hooks")
	}
	for _, t := range a.Tags {
		if !tagRe.MatchString(t) {
			return invalid("malformed tag")
		}
	}
	for _, g := range a.Excludes {
		if !globRe.MatchString(g) || strings.Contains(g, "..") {
			return invalid("malformed exclude glob")
		}
	}
	for _, h := range a.Hooks {
		if !hookRe.MatchString(h) {
			return invalid("malformed hook")
		}
	}
	if a.Limits.Connections < 0 || a.Limits.Connections > 32 {
		return invalid("limits.connections must be 0-32")
	}
	for _, k := range []*int{a.Limits.UploadKbps, a.Limits.DownloadKbps} {
		if k != nil && (*k < 64 || *k > 10_000_000) {
			return invalid("limits kbps must be 64-10000000")
		}
	}
	return nil
}

// ResticBackupResult is the result of backup.restic.backup.
type ResticBackupResult struct {
	ResticSnapshotID string  `json:"resticSnapshotId"`
	FilesNew         int     `json:"filesNew"`
	FilesChanged     int     `json:"filesChanged"`
	BytesAdded       int64   `json:"bytesAdded"`
	BytesTotal       int64   `json:"bytesTotal"`
	DurationSeconds  float64 `json:"durationSeconds"`
}

// ---- check

// ResticCheckArgs: restic check.
type ResticCheckArgs struct {
	Target        BackupTarget      `json:"target"`
	Credentials   BackupCredentials `json:"credentials"`
	Passphrase    string            `json:"passphrase"`
	ReadData      string            `json:"readData"`
	SubsetPercent int               `json:"subsetPercent"`
}

// Validate checks readData and the subset share.
func (a ResticCheckArgs) Validate() error {
	if err := (resticRepo{a.Target, a.Credentials, a.Passphrase}).validate("read"); err != nil {
		return err
	}
	switch a.ReadData {
	case "none", "all":
		if a.SubsetPercent != 0 {
			return invalid("subsetPercent only with readData subset")
		}
	case "subset":
		if a.SubsetPercent < 1 || a.SubsetPercent > 100 {
			return invalid("subsetPercent must be 1-100")
		}
	default:
		return invalid("readData must be none, subset or all")
	}
	return nil
}

// ResticCheckResult is the result of backup.restic.check.
type ResticCheckResult struct {
	OK              bool    `json:"ok"`
	Errors          int     `json:"errors"`
	PacksChecked    int     `json:"packsChecked"`
	DurationSeconds float64 `json:"durationSeconds"`
}

// ---- restore

// ResticRestoreTo is where a restore goes.
type ResticRestoreTo struct {
	Cell      string   `json:"cell"`
	Mode      string   `json:"mode"`
	Paths     []string `json:"paths,omitempty"`
	Services  []string `json:"services,omitempty"`
	Overwrite bool     `json:"overwrite"`
}

// ResticRestoreArgs: restic restore.
type ResticRestoreArgs struct {
	Target           BackupTarget      `json:"target"`
	Credentials      BackupCredentials `json:"credentials"`
	Passphrase       string            `json:"passphrase"`
	ResticSnapshotID string            `json:"resticSnapshotId"`
	To               ResticRestoreTo   `json:"to"`
}

// ValidBackupPath reports whether p is a clean absolute path without traversal.
func ValidBackupPath(p string) bool {
	if len(p) == 0 || len(p) > 1024 || p[0] != '/' || !pathRe.MatchString(p) || strings.Contains(p, "//") {
		return false
	}
	for _, seg := range strings.Split(p, "/") {
		if seg == ".." || seg == "." {
			return false
		}
	}
	return true
}

// Validate checks mode-specific fields.
func (a ResticRestoreArgs) Validate() error {
	if err := (resticRepo{a.Target, a.Credentials, a.Passphrase}).validate("read"); err != nil {
		return err
	}
	if !resticSnapID.MatchString(a.ResticSnapshotID) {
		return invalid("resticSnapshotId is malformed")
	}
	if !cellName.MatchString(a.To.Cell) {
		return invalid("to.cell must be c-<ulid>")
	}
	if len(a.To.Paths) > 500 || len(a.To.Services) > 50 {
		return invalid("too many paths or services")
	}
	for _, p := range a.To.Paths {
		if !ValidBackupPath(p) {
			return invalid("to.paths contains a malformed path")
		}
	}
	for _, s := range a.To.Services {
		if !serviceName.MatchString(s) {
			return invalid("to.services contains a malformed service")
		}
	}
	switch a.To.Mode {
	case "files":
		if len(a.To.Paths) == 0 {
			return invalid("mode files needs to.paths")
		}
	case "in_place", "new_cell", "databases":
		if len(a.To.Paths) > 0 {
			return invalid("to.paths only with mode files")
		}
	default:
		return invalid("to.mode must be in_place, new_cell, files or databases")
	}
	if a.To.Mode != "databases" && len(a.To.Services) > 0 {
		return invalid("to.services only with mode databases")
	}
	return nil
}

// ResticRestoreResult is the result of backup.restic.restore.
type ResticRestoreResult struct {
	FilesRestored        int     `json:"filesRestored"`
	Bytes                int64   `json:"bytes"`
	PreRestoreSnapshotID *string `json:"preRestoreSnapshotId"`
}

// ---- forget

// ResticPolicy is the retention policy (counts).
type ResticPolicy struct {
	Hourly  int `json:"hourly"`
	Daily   int `json:"daily"`
	Weekly  int `json:"weekly"`
	Monthly int `json:"monthly"`
	Yearly  int `json:"yearly"`
}

// ResticForgetArgs: restic forget [--prune] [--dry-run].
type ResticForgetArgs struct {
	Target      BackupTarget      `json:"target"`
	Credentials BackupCredentials `json:"credentials"`
	Passphrase  string            `json:"passphrase"`
	Policy      ResticPolicy      `json:"policy"`
	Prune       bool              `json:"prune"`
	DryRun      bool              `json:"dryRun"`
}

// Validate: a real forget needs maintenance credentials, a dry run reads only.
func (a ResticForgetArgs) Validate() error {
	var err error
	if a.DryRun {
		err = (resticRepo{a.Target, a.Credentials, a.Passphrase}).validate("read", "maintenance")
		if err == nil && len(a.Credentials.Read) == 0 && len(a.Credentials.Maintenance) == 0 && a.Target.Type != "local" && a.Target.Type != "node" {
			err = invalid("credentials.read is required")
		}
	} else {
		err = (resticRepo{a.Target, a.Credentials, a.Passphrase}).validate("maintenance")
	}
	if err != nil {
		return err
	}
	for _, n := range []struct {
		v, max int
	}{{a.Policy.Hourly, 168}, {a.Policy.Daily, 400}, {a.Policy.Weekly, 260}, {a.Policy.Monthly, 120}, {a.Policy.Yearly, 30}} {
		if n.v < 0 || n.v > n.max {
			return invalid("policy value out of range")
		}
	}
	if a.Policy == (ResticPolicy{}) {
		return invalid("policy must keep something")
	}
	return nil
}

// ResticForgetResult is the result of backup.restic.forget.
type ResticForgetResult struct {
	RemovedSnapshots int   `json:"removedSnapshots"`
	KeptSnapshots    int   `json:"keptSnapshots"`
	ReclaimedBytes   int64 `json:"reclaimedBytes"`
}

// ---- status / snapshots / ls / verify

// ResticStatusArgs: repository status.
type ResticStatusArgs struct {
	Target      BackupTarget      `json:"target"`
	Credentials BackupCredentials `json:"credentials"`
	Passphrase  string            `json:"passphrase"`
}

// Validate checks target, read credentials and passphrase.
func (a ResticStatusArgs) Validate() error { return resticRepo(a).validate("read") }

// ResticStatusResult is the result of backup.restic.status.
type ResticStatusResult struct {
	SnapshotCount int     `json:"snapshotCount"`
	RawBytes      int64   `json:"rawBytes"`
	StoredBytes   int64   `json:"storedBytes"`
	LastBackupAt  *string `json:"lastBackupAt"`
	Locks         int     `json:"locks"`
}

// ResticSnapshotsArgs: list the snapshots of the repository, optionally of one cell.
type ResticSnapshotsArgs struct {
	Target      BackupTarget      `json:"target"`
	Credentials BackupCredentials `json:"credentials"`
	Passphrase  string            `json:"passphrase"`
	Cell        string            `json:"cell,omitempty"`
}

// Validate checks the optional cell filter.
func (a ResticSnapshotsArgs) Validate() error {
	if err := (resticRepo{a.Target, a.Credentials, a.Passphrase}).validate("read"); err != nil {
		return err
	}
	if a.Cell != "" && !backupCellOK(a.Cell) {
		return invalid("cell must be c-<ulid> or platform")
	}
	return nil
}

// ResticSnapshot is one repository snapshot.
type ResticSnapshot struct {
	ResticSnapshotID string   `json:"resticSnapshotId"`
	Time             string   `json:"time"`
	Cell             string   `json:"cell"`
	Tags             []string `json:"tags"`
	Bytes            int64    `json:"bytes"`
	Files            int      `json:"files"`
}

// ResticSnapshotsResult is the result of backup.restic.snapshots.
type ResticSnapshotsResult struct {
	Snapshots []ResticSnapshot `json:"snapshots"`
}

// ResticLsArgs: one directory level of a snapshot.
type ResticLsArgs struct {
	Target           BackupTarget      `json:"target"`
	Credentials      BackupCredentials `json:"credentials"`
	Passphrase       string            `json:"passphrase"`
	ResticSnapshotID string            `json:"resticSnapshotId"`
	Path             string            `json:"path"`
	Limit            int               `json:"limit"`
}

// Validate checks the path (absolute, clean) and the limit.
func (a ResticLsArgs) Validate() error {
	if err := (resticRepo{a.Target, a.Credentials, a.Passphrase}).validate("read"); err != nil {
		return err
	}
	if !resticSnapID.MatchString(a.ResticSnapshotID) {
		return invalid("resticSnapshotId is malformed")
	}
	if !ValidBackupPath(a.Path) {
		return invalid("path must be a clean absolute path")
	}
	if a.Limit < 1 || a.Limit > 5000 {
		return invalid("limit must be 1-5000")
	}
	return nil
}

// ResticLsEntry is a file entry of a snapshot (name and metadata only).
type ResticLsEntry struct {
	Name       string  `json:"name"`
	Type       string  `json:"type"`
	SizeBytes  *int64  `json:"sizeBytes"`
	ModifiedAt *string `json:"modifiedAt"`
}

// ResticLsResult is the result of backup.restic.ls.
type ResticLsResult struct {
	Entries   []ResticLsEntry `json:"entries"`
	Truncated bool            `json:"truncated"`
}

// ResticVerifyArgs: restore test into a temporary cell.
type ResticVerifyArgs struct {
	Target           BackupTarget      `json:"target"`
	Credentials      BackupCredentials `json:"credentials"`
	Passphrase       string            `json:"passphrase"`
	ResticSnapshotID string            `json:"resticSnapshotId"`
	Cell             string            `json:"cell"`
}

// Validate checks the snapshot and the cell the test is about.
func (a ResticVerifyArgs) Validate() error {
	if err := (resticRepo{a.Target, a.Credentials, a.Passphrase}).validate("read"); err != nil {
		return err
	}
	if !resticSnapID.MatchString(a.ResticSnapshotID) {
		return invalid("resticSnapshotId is malformed")
	}
	if !backupCellOK(a.Cell) {
		return invalid("cell must be c-<ulid> or platform")
	}
	return nil
}

// ResticCheck is one check of a restore test.
type ResticCheck struct {
	ID     string `json:"id"`
	OK     bool   `json:"ok"`
	Detail string `json:"detail,omitempty"`
}

// ResticVerifyResult is the result of backup.restic.verify.
type ResticVerifyResult struct {
	OK              bool          `json:"ok"`
	Checks          []ResticCheck `json:"checks"`
	DurationSeconds float64       `json:"durationSeconds"`
}

// ---- target test

// BackupTargetTestArgs: probe object write/read/delete test of a target.
type BackupTargetTestArgs struct {
	Target      BackupTarget      `json:"target"`
	Credentials BackupCredentials `json:"credentials"`
	Probe       bool              `json:"probe"`
}

// Validate: write credentials are required, read ones optional.
func (a BackupTargetTestArgs) Validate() error {
	if err := a.Target.Validate(); err != nil {
		return err
	}
	if !a.Probe {
		return invalid("probe must be true")
	}
	return a.Credentials.validateFor(a.Target, "write", "read")
}

// ThroughputMB is the measured speed.
type ThroughputMB struct {
	Up   float64 `json:"up"`
	Down float64 `json:"down"`
}

// BackupTargetTestResult is the result of backup.target.test.
type BackupTargetTestResult struct {
	Reachable             bool         `json:"reachable"`
	Write                 bool         `json:"write"`
	Read                  bool         `json:"read"`
	DeleteDenied          *bool        `json:"deleteDenied"`
	AppendOnlyEnforceable bool         `json:"appendOnlyEnforceable"`
	ObjectLock            string       `json:"objectLock"`
	LatencyMs             float64      `json:"latencyMs"`
	ThroughputMbPerSecond ThroughputMB `json:"throughputMbPerSecond"`
	HostKeyFingerprint    *string      `json:"hostKeyFingerprint,omitempty"`
}

func init() {
	res := func(a any) (string, string) {
		switch v := a.(type) {
		case ResticInitArgs:
			return "backup_target", v.Target.Identity()
		case ResticBackupArgs:
			return "backup_target", v.Target.Identity()
		case ResticCheckArgs:
			return "backup_target", v.Target.Identity()
		case ResticRestoreArgs:
			return "backup_target", v.Target.Identity()
		case ResticForgetArgs:
			return "backup_target", v.Target.Identity()
		case ResticStatusArgs:
			return "backup_target", v.Target.Identity()
		case ResticSnapshotsArgs:
			return "backup_target", v.Target.Identity()
		case ResticLsArgs:
			return "backup_target", v.Target.Identity()
		case ResticVerifyArgs:
			return "backup_target", v.Target.Identity()
		case BackupTargetTestArgs:
			return "backup_target", v.Target.Identity()
		}
		return "backup_target", ""
	}
	def[ResticInitArgs]("backup.restic.init", Spec{Resource: res})
	def[ResticBackupArgs]("backup.restic.backup", Spec{Resource: res, Async: true})
	def[ResticCheckArgs]("backup.restic.check", Spec{Resource: res, Async: true})
	def[ResticRestoreArgs]("backup.restic.restore", Spec{
		Resource: res, Async: true,
	})
	def[ResticForgetArgs]("backup.restic.forget", Spec{
		Resource: res, Async: true,
		Target: func(a any) string { // 2nd signature, but not for a dry run
			if f := a.(ResticForgetArgs); !f.DryRun {
				return "restic-forget/" + f.Target.Hash()
			}
			return ""
		},
		Destructive: func(a any) bool { return !a.(ResticForgetArgs).DryRun },
	})
	def[ResticStatusArgs]("backup.restic.status", Spec{Resource: res})
	def[ResticSnapshotsArgs]("backup.restic.snapshots", Spec{Resource: res})
	def[ResticLsArgs]("backup.restic.ls", Spec{Resource: res})
	def[ResticVerifyArgs]("backup.restic.verify", Spec{Resource: res, Async: true})
	def[BackupTargetTestArgs]("backup.target.test", Spec{Resource: res})
}
