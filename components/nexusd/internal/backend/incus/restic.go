package incus

import (
	"bufio"
	"bytes"
	"context"
	"crypto/sha256"
	"encoding/base64"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"net"
	"net/http"
	"net/url"
	"os"
	"path"
	"path/filepath"
	"sort"
	"strconv"
	"strings"
	"syscall"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/hostexec"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Backups with the host's restic (Q22, contracts/nexusd-ops.md "restic (Sicherung auf Ziele)").
//
// Source of a cell backup is the read-only Incus snapshot taken by the control plane (snapshot.create): on a
// btrfs or dir pool it is a directory below the pool (<pool>/containers-snapshots/<cell>/<snap>/rootfs), so restic
// reads exactly the frozen state. The tree is stored with the real path; ls and restore address it as
// `<id>:<path of the snapshot>` (restic's snapshot:subfolder form), the path being the one the snapshot records.
// Pools whose snapshots are not visible as directories (ZFS, LVM) are refused with backup.target_invalid-like
// backend error rather than backing up the live tree.
//
// Secrets: the passphrase and the ssh key go into a 0700 directory below /run/nexusd (tmpfs) for the one call, are
// removed afterwards and never appear in argv, errors, logs or results. S3 keys and REST passwords travel in the
// environment of the one restic process. Host keys of SFTP targets are pinned to the configured fingerprint
// (ssh-keyscan + SHA-256 comparison; the known_hosts file holds only the matching key), no trust on first use.
// Supported target types: local, sftp, s3, rest. b2/azure/gcs/swift/ftp/rclone/node need the rclone or SDK
// environment of the planned helper cell and answer backup.target_invalid.
//
// Not covered yet (documented in docs/qualitaet/host-e2e-2026-11-26-q22.md): consistent database dumps
// (`databases`, `mail` flags: the snapshot is crash consistent), restore mode `databases`, and the helper-cell
// isolation of restic (it runs as a host process of nexusd, argv and environment restricted by hostexec.CheckRestic).

const (
	resticTmpBase = "/run/nexusd"
	longRun       = 2 * time.Hour
	shortRun      = 20 * time.Minute
)

func (b *Backend) restic() hostexec.ResticRunner {
	if b.Restic != nil {
		return b.Restic
	}
	return hostexec.Exec{}
}

func (b *Backend) resticTmpBase() string {
	if b.ResticTmp != "" {
		return b.ResticTmp
	}
	return resticTmpBase
}

func (b *Backend) poolDir() string {
	if b.PoolDir != "" {
		return b.PoolDir
	}
	return "/var/lib/incus/storage-pools/" + b.Pool
}

func (b *Backend) cacheDir() string { return filepath.Join(b.NodeDir, "restic-cache") }
func (b *Backend) stageDir() string { return filepath.Join(b.NodeDir, "restic-stage") }

// repoSession is the prepared access to one repository for one operation.
type repoSession struct {
	b    *Backend
	dir  string
	head []string // global options up to and including --password-file
	env  []string
}

func (s *repoSession) close() { _ = os.RemoveAll(s.dir) }

func (s *repoSession) args(rest ...string) []string {
	return append(append([]string{}, s.head...), rest...)
}

func (s *repoSession) run(ctx context.Context, limit time.Duration, rest ...string) ([]byte, error) {
	out, err := s.b.restic().RunRestic(ctx, s.args(rest...), s.env, limit)
	return out, err
}

func targetUnsupported(t string) error {
	return ops.Errorf(ops.CodeBackupTargetInvalid, "target type '%s' is not available on this host yet (supported: local, sftp, s3, rest)", t)
}

// open writes passphrase (and key) to tmpfs, pins the host key and builds repository URL, options and environment.
func (b *Backend) open(ctx context.Context, t ops.BackupTarget, creds map[string]string, pass string) (*repoSession, error) {
	if err := os.MkdirAll(b.resticTmpBase(), 0o700); err != nil {
		return nil, ops.Errorf(ops.CodeBackend, "restic tmp: %v", err)
	}
	dir, err := os.MkdirTemp(b.resticTmpBase(), "restic-")
	if err != nil {
		return nil, ops.Errorf(ops.CodeBackend, "restic tmp: %v", err)
	}
	s := &repoSession{b: b, dir: dir}
	fail := func(e error) (*repoSession, error) { s.close(); return nil, e }
	if err := os.MkdirAll(b.cacheDir(), 0o700); err != nil {
		return fail(ops.Errorf(ops.CodeBackend, "restic cache: %v", err))
	}
	pw := filepath.Join(dir, "pw")
	if err := os.WriteFile(pw, []byte(pass), 0o600); err != nil {
		return fail(ops.Errorf(ops.CodeBackend, "restic tmp: %v", err))
	}
	c := t.Config
	var repo string
	var opts []string
	env := []string{"RESTIC_CACHE_DIR=" + b.cacheDir(), "HOME=" + b.cacheDir()}
	switch t.Type {
	case "local":
		repo = *c.Path
	case "sftp":
		port := 22
		if c.Port != nil {
			port = *c.Port
		}
		key := creds["privateKey"]
		if key == "" {
			return fail(ops.Errorf(ops.CodeBackupTargetInvalid, "credentials.privateKey is required for sftp"))
		}
		if creds["passphrase"] != "" {
			return fail(ops.Errorf(ops.CodeBackupTargetInvalid, "ssh keys with a passphrase are not supported; use a key without passphrase"))
		}
		idFile := filepath.Join(dir, "id")
		if err := os.WriteFile(idFile, []byte(strings.TrimRight(key, "\r\n")+"\n"), 0o600); err != nil {
			return fail(ops.Errorf(ops.CodeBackend, "restic tmp: %v", err))
		}
		khFile := filepath.Join(dir, "kh")
		if err := b.pinHostKey(ctx, *c.Host, port, *c.HostKeyFingerprint, khFile); err != nil {
			return fail(err)
		}
		opts = []string{"-o", fmt.Sprintf("sftp.command=ssh -F /dev/null -p %d -i %s -o IdentitiesOnly=yes -o BatchMode=yes -o UserKnownHostsFile=%s -o GlobalKnownHostsFile=/dev/null -o StrictHostKeyChecking=yes -l %s %s -s sftp", port, idFile, khFile, *c.Username, *c.Host)}
		// the path is taken as given: absolute ("/srv/x") or relative to where the login lands ("x"; Storage Boxes and the
		// SFTP gateway of a cell land in the home or project root, where "/x" would be the root of the filesystem)
		p := str(c.Path)
		repo = "sftp:" + *c.Username + "@" + *c.Host + ":" + p
	case "s3":
		if creds["accessKeyId"] == "" || creds["secretAccessKey"] == "" {
			return fail(ops.Errorf(ops.CodeBackupTargetInvalid, "credentials.accessKeyId and secretAccessKey are required for s3"))
		}
		env = append(env, "AWS_ACCESS_KEY_ID="+creds["accessKeyId"], "AWS_SECRET_ACCESS_KEY="+creds["secretAccessKey"])
		if c.Region != nil {
			env = append(env, "AWS_DEFAULT_REGION="+*c.Region)
		}
		host := "s3.amazonaws.com"
		if c.Endpoint != nil {
			host = *c.Endpoint
		}
		if c.PathStyle != nil && *c.PathStyle {
			opts = append(opts, "-o", "s3.bucket-lookup=path")
		}
		if c.StorageClass != nil {
			opts = append(opts, "-o", "s3.storage-class="+*c.StorageClass)
		}
		repo = "s3:" + host + "/" + *c.Bucket
		if p := strings.Trim(str(c.Prefix), "/"); p != "" {
			repo += "/" + p
		}
	case "rest":
		if creds["username"] != "" {
			env = append(env, "RESTIC_REST_USERNAME="+creds["username"], "RESTIC_REST_PASSWORD="+creds["password"])
		}
		repo = "rest:" + strings.TrimRight(*c.Endpoint, "/")
		if p := strings.Trim(str(c.Prefix), "/"); p != "" {
			repo += "/" + p
		}
		repo += "/"
	default:
		return fail(targetUnsupported(t.Type))
	}
	s.head = append([]string{"-r", repo}, opts...)
	s.head = append(s.head, "--password-file", pw)
	s.env = env
	return s, nil
}

func str(p *string) string {
	if p == nil {
		return ""
	}
	return *p
}

// pinHostKey fetches the host keys, keeps the one whose SHA-256 fingerprint equals want and writes it as known_hosts.
func (b *Backend) pinHostKey(ctx context.Context, host string, port int, want, khFile string) error {
	out, err := b.Exec.Run(ctx, hostexec.SSHKeyscan, []string{"-p", strconv.Itoa(port), "-t", "ed25519,ecdsa,rsa", "-T", "10", host}, nil)
	if err != nil || len(bytes.TrimSpace(out)) == 0 {
		return ops.Errorf(ops.CodeBackupTargetDown, "no ssh host key from %s:%d", host, port)
	}
	sc := bufio.NewScanner(bytes.NewReader(out))
	for sc.Scan() {
		f := strings.Fields(sc.Text())
		if len(f) < 3 || strings.HasPrefix(f[0], "#") {
			continue
		}
		blob, err := base64.StdEncoding.DecodeString(f[2])
		if err != nil {
			continue
		}
		sum := sha256.Sum256(blob)
		if "SHA256:"+base64.RawStdEncoding.EncodeToString(sum[:]) != want {
			continue
		}
		name := host
		if port != 22 {
			name = "[" + host + "]:" + strconv.Itoa(port)
		}
		return os.WriteFile(khFile, []byte(name+" "+f[1]+" "+f[2]+"\n"), 0o600)
	}
	return ops.Errorf(ops.CodeBackupHostKeyMismatch, "the host key of %s does not match the configured fingerprint", host)
}

// mapResticErr turns a restic failure into a stable op error (never the raw stderr).
func mapResticErr(err error) error {
	var re *hostexec.ResticError
	if !errors.As(err, &re) {
		var op *ops.Error
		if errors.As(err, &op) {
			return err
		}
		return ops.Errorf(ops.CodeBackend, "restic could not be run: %v", err)
	}
	switch re.Class {
	case hostexec.ClassWrongPassphrase:
		return ops.Errorf(ops.CodeBackupWrongPassphrase, "wrong repository passphrase")
	case hostexec.ClassNotFound:
		return ops.Errorf(ops.CodeBackupRepoNotFound, "no repository at the target")
	case hostexec.ClassExists:
		return ops.Errorf(ops.CodeBackupRepoExists, "a repository exists already")
	case hostexec.ClassUnreachable, hostexec.ClassDenied:
		return ops.Errorf(ops.CodeBackupTargetDown, "the target refused or could not be reached (%s)", re.Class)
	case hostexec.ClassLocked:
		return ops.Errorf(ops.CodeBackupObjectLocked, "the repository is locked")
	}
	// a plain error: nexusd logs it (scrubbed) and answers backend.error; the detail is stderr without credential-like lines
	return fmt.Errorf("restic failed (exit %d): %s", re.Exit, re.Detail)
}

func lastJSON(out []byte, typ string) map[string]any {
	var last map[string]any
	for _, l := range bytes.Split(out, []byte("\n")) {
		var m map[string]any
		if json.Unmarshal(l, &m) == nil && (typ == "" || m["message_type"] == typ) {
			last = m
		}
	}
	return last
}

func num(m map[string]any, k string) float64 {
	v, _ := m[k].(float64)
	return v
}

// ---- init

// ResticInit creates the repository.
func (b *Backend) ResticInit(ctx context.Context, a ops.ResticInitArgs) (ops.ResticInitResult, error) {
	s, err := b.open(ctx, a.Target, a.Credentials.Write, a.Passphrase)
	if err != nil {
		return ops.ResticInitResult{}, err
	}
	defer s.close()
	if _, err := s.run(ctx, shortRun, "init"); err != nil {
		return ops.ResticInitResult{}, mapResticErr(err)
	}
	out, err := s.run(ctx, shortRun, "--json", "cat", "config")
	if err != nil {
		return ops.ResticInitResult{}, mapResticErr(err)
	}
	var cfg map[string]any
	if json.Unmarshal(bytes.TrimSpace(out), &cfg) != nil { // restic prints this document indented over several lines (found with restic 0.18.0)
		cfg = lastJSON(out, "")
	}
	return ops.ResticInitResult{RepositoryID: fmt.Sprint(cfg["id"]), Version: int(num(cfg, "version")), Created: true}, nil
}

// ---- backup

func (b *Backend) idmapBase(ctx context.Context, cell string) string {
	in, err := b.instance(ctx, cell)
	if err != nil {
		return ""
	}
	return in.Config["volatile.idmap.base"]
}

// ResticBackup backs up the read-only snapshot of a cell (or the platform state).
func (b *Backend) ResticBackup(ctx context.Context, a ops.ResticBackupArgs) (ops.ResticBackupResult, error) {
	var root string
	tags := []string{"cell:" + a.Cell}
	var excl []string
	if a.Cell == "platform" {
		root = b.NodeDir
		excl = []string{filepath.Join(b.NodeDir, "exports"), b.cacheDir(), b.stageDir()}
	} else {
		cell, err := b.instance(ctx, a.Cell)
		if err != nil {
			return ops.ResticBackupResult{}, err
		}
		if err := b.refuseWithServices(cell, "the backup"); err != nil {
			return ops.ResticBackupResult{}, err
		}
		root = filepath.Join(b.poolDir(), "containers-snapshots", a.Cell, *a.SnapshotID, "rootfs")
		// the snapshot directory must be a real directory on the pool, not a link (restic itself stores links as links and never
		// follows them out of the tree; this guards the root we hand it)
		if st, err := os.Lstat(root); err != nil || !st.IsDir() {
			return ops.ResticBackupResult{}, ops.Errorf(ops.CodeBackupPathNotFound, "snapshot directory not found; the pool must be btrfs or dir (pool %s)", b.Pool)
		}
		poolReal, perr := filepath.EvalSymlinks(b.poolDir())
		if real, err := filepath.EvalSymlinks(root); err != nil || perr != nil || !strings.HasPrefix(real, poolReal+"/") {
			return ops.ResticBackupResult{}, ops.Errorf(ops.CodeBackupPathNotFound, "snapshot directory is not below the pool")
		}
		if base := b.idmapBase(ctx, a.Cell); base != "" {
			tags = append(tags, "idmap:"+base)
		}
	}
	s, err := b.open(ctx, a.Target, a.Credentials.Write, a.Passphrase)
	if err != nil {
		return ops.ResticBackupResult{}, err
	}
	defer s.close()
	rest := []string{"--json", "backup", "--host", "opennexus"}
	for _, t := range append(tags, a.Tags...) {
		rest = append(rest, "--tag", t)
	}
	for _, e := range append(excl, a.Excludes...) {
		rest = append(rest, "--exclude", e)
	}
	if a.Limits.UploadKbps != nil {
		rest = append(rest, "--limit-upload", strconv.Itoa(*a.Limits.UploadKbps))
	}
	if a.Limits.DownloadKbps != nil {
		rest = append(rest, "--limit-download", strconv.Itoa(*a.Limits.DownloadKbps))
	}
	rest = append(rest, root)
	start := time.Now()
	out, err := s.run(ctx, longRun, rest...)
	sum := lastJSON(out, "summary")
	var re *hostexec.ResticError
	if err != nil && !(errors.As(err, &re) && re.Exit == 3 && sum != nil) { // exit 3: some files unreadable, snapshot exists
		return ops.ResticBackupResult{}, mapResticErr(err)
	}
	if sum == nil {
		return ops.ResticBackupResult{}, ops.Errorf(ops.CodeBackend, "restic gave no backup summary")
	}
	return ops.ResticBackupResult{
		ResticSnapshotID: fmt.Sprint(sum["snapshot_id"]), FilesNew: int(num(sum, "files_new")), FilesChanged: int(num(sum, "files_changed")),
		BytesAdded: int64(num(sum, "data_added")), BytesTotal: int64(num(sum, "total_bytes_processed")), DurationSeconds: time.Since(start).Seconds(),
	}, nil
}

// ---- check / status / snapshots / ls

// ResticCheck runs restic check.
func (b *Backend) ResticCheck(ctx context.Context, a ops.ResticCheckArgs) (ops.ResticCheckResult, error) {
	s, err := b.open(ctx, a.Target, a.Credentials.Read, a.Passphrase)
	if err != nil {
		return ops.ResticCheckResult{}, err
	}
	defer s.close()
	rest := []string{"check"}
	switch a.ReadData {
	case "all":
		rest = append(rest, "--read-data")
	case "subset":
		rest = append(rest, "--read-data-subset", strconv.Itoa(a.SubsetPercent)+"%")
	}
	start := time.Now()
	_, err = s.run(ctx, longRun, rest...)
	res := ops.ResticCheckResult{OK: err == nil, DurationSeconds: time.Since(start).Seconds()}
	if err != nil {
		var re *hostexec.ResticError
		if errors.As(err, &re) && re.Class == hostexec.ClassOther {
			res.Errors = 1 // restic reports damage with exit 1; the details stay in the repository, not in our result
			return res, nil
		}
		return ops.ResticCheckResult{}, mapResticErr(err)
	}
	return res, nil
}

type resticSnap struct {
	ID      string   `json:"id"`
	ShortID string   `json:"short_id"`
	Time    string   `json:"time"`
	Paths   []string `json:"paths"`
	Tags    []string `json:"tags"`
	Summary *struct {
		Files int   `json:"total_files_processed"`
		Bytes int64 `json:"total_bytes_processed"`
	} `json:"summary"`
}

func (s *repoSession) snapshots(ctx context.Context, extra ...string) ([]resticSnap, error) {
	out, err := s.run(ctx, shortRun, append([]string{"--json", "snapshots"}, extra...)...)
	if err != nil {
		return nil, mapResticErr(err)
	}
	var l []resticSnap
	if err := json.Unmarshal(bytes.TrimSpace(out), &l); err != nil {
		return nil, ops.Errorf(ops.CodeBackend, "restic snapshots: unreadable answer")
	}
	return l, nil
}

func cellTag(tags []string) string {
	for _, t := range tags {
		if c, ok := strings.CutPrefix(t, "cell:"); ok {
			return c
		}
	}
	return ""
}

func tagValue(tags []string, prefix string) string {
	for _, t := range tags {
		if v, ok := strings.CutPrefix(t, prefix); ok {
			return v
		}
	}
	return ""
}

// ResticSnapshots lists the repository snapshots.
func (b *Backend) ResticSnapshots(ctx context.Context, a ops.ResticSnapshotsArgs) (ops.ResticSnapshotsResult, error) {
	s, err := b.open(ctx, a.Target, a.Credentials.Read, a.Passphrase)
	if err != nil {
		return ops.ResticSnapshotsResult{}, err
	}
	defer s.close()
	var extra []string
	if a.Cell != "" {
		extra = []string{"--tag", "cell:" + a.Cell}
	}
	l, err := s.snapshots(ctx, extra...)
	if err != nil {
		return ops.ResticSnapshotsResult{}, err
	}
	res := ops.ResticSnapshotsResult{Snapshots: []ops.ResticSnapshot{}}
	for _, x := range l {
		id := x.ShortID
		if id == "" && len(x.ID) >= 8 {
			id = x.ID[:8]
		}
		sn := ops.ResticSnapshot{ResticSnapshotID: id, Time: x.Time, Cell: cellTag(x.Tags), Tags: x.Tags}
		if sn.Tags == nil {
			sn.Tags = []string{}
		}
		if x.Summary != nil {
			sn.Bytes, sn.Files = x.Summary.Bytes, x.Summary.Files
		}
		res.Snapshots = append(res.Snapshots, sn)
	}
	return res, nil
}

// ResticStatus reports count, sizes, last backup and locks.
func (b *Backend) ResticStatus(ctx context.Context, a ops.ResticStatusArgs) (ops.ResticStatusResult, error) {
	s, err := b.open(ctx, a.Target, a.Credentials.Read, a.Passphrase)
	if err != nil {
		return ops.ResticStatusResult{}, err
	}
	defer s.close()
	l, err := s.snapshots(ctx)
	if err != nil {
		return ops.ResticStatusResult{}, err
	}
	res := ops.ResticStatusResult{SnapshotCount: len(l)}
	for _, x := range l {
		if res.LastBackupAt == nil || x.Time > *res.LastBackupAt {
			t := x.Time
			res.LastBackupAt = &t
		}
	}
	for mode, dst := range map[string]*int64{"raw-data": &res.StoredBytes, "restore-size": &res.RawBytes} {
		out, err := s.run(ctx, shortRun, "--json", "stats", "--mode", mode)
		if err != nil {
			return ops.ResticStatusResult{}, mapResticErr(err)
		}
		if m := lastJSON(out, ""); m != nil {
			*dst = int64(num(m, "total_size"))
		}
	}
	if out, err := s.run(ctx, shortRun, "-q", "list", "locks"); err == nil {
		res.Locks = len(strings.Fields(string(out)))
	}
	return res, nil
}

func normPath(p string) string {
	p = path.Clean("/" + p)
	return p
}

// ResticLs lists one directory level of a snapshot (names and metadata only).
func (b *Backend) ResticLs(ctx context.Context, a ops.ResticLsArgs) (ops.ResticLsResult, error) {
	s, err := b.open(ctx, a.Target, a.Credentials.Read, a.Passphrase)
	if err != nil {
		return ops.ResticLsResult{}, err
	}
	defer s.close()
	spec, _, err := s.spec(ctx, a.ResticSnapshotID)
	if err != nil {
		return ops.ResticLsResult{}, err
	}
	want := normPath(a.Path)
	out, err := s.run(ctx, shortRun, "--json", "ls", spec, want)
	if err != nil {
		return ops.ResticLsResult{}, mapResticErr(err)
	}
	res := ops.ResticLsResult{Entries: []ops.ResticLsEntry{}}
	for _, l := range bytes.Split(out, []byte("\n")) {
		var n struct {
			Path  string  `json:"path"`
			Type  string  `json:"type"`
			Size  *int64  `json:"size"`
			MTime *string `json:"mtime"`
			Kind  string  `json:"struct_type"`
		}
		if json.Unmarshal(l, &n) != nil || n.Path == "" || (n.Kind != "" && n.Kind != "node") || normPath(n.Path) == want || path.Dir(normPath(n.Path)) != want {
			continue
		}
		if len(res.Entries) >= a.Limit {
			res.Truncated = true
			break
		}
		typ := n.Type
		if typ != "dir" && typ != "symlink" {
			typ = "file"
		}
		e := ops.ResticLsEntry{Name: path.Base(n.Path), Type: typ, ModifiedAt: n.MTime}
		if typ == "file" {
			e.SizeBytes = n.Size
		}
		res.Entries = append(res.Entries, e)
	}
	sort.Slice(res.Entries, func(i, j int) bool { return res.Entries[i].Name < res.Entries[j].Name })
	return res, nil
}

// spec turns a restic snapshot id into `<id>:<recorded path>` and returns the snapshot's tags.
func (s *repoSession) spec(ctx context.Context, id string) (string, []string, error) {
	l, err := s.snapshots(ctx)
	if err != nil {
		return "", nil, err
	}
	for _, x := range l {
		if (x.ShortID == id || strings.HasPrefix(x.ID, id)) && len(x.Paths) > 0 {
			return id + ":" + x.Paths[0], x.Tags, nil
		}
	}
	return "", nil, ops.Errorf(ops.CodeBackupPathNotFound, "restic snapshot not found")
}

// ---- restore

// newStage makes a fresh, empty, root-private staging directory (0700) below the node state dir, outside any cell. The
// restore target is the subdirectory "tree" (restic applies the snapshot's root mode and owner to its target: that must
// not weaken the 0700 parent). The directory is removed by the caller.
func (b *Backend) newStage() (parent, tree string, err error) {
	sd := b.stageDir()
	if fi, e := os.Lstat(sd); e == nil && (fi.Mode()&os.ModeSymlink != 0 || !fi.IsDir()) {
		return "", "", ops.Errorf(ops.CodeBackend, "restic stage: %s is not a directory", sd)
	}
	if err := os.MkdirAll(sd, 0o700); err != nil {
		return "", "", ops.Errorf(ops.CodeBackend, "restic stage: %v", err)
	}
	_ = os.Chmod(sd, 0o700)
	parent, err = os.MkdirTemp(sd, "s-")
	if err != nil {
		return "", "", ops.Errorf(ops.CodeBackend, "restic stage: %v", err)
	}
	tree = filepath.Join(parent, "tree")
	if err := os.Mkdir(tree, 0o700); err != nil {
		_ = os.RemoveAll(parent)
		return "", "", ops.Errorf(ops.CodeBackend, "restic stage: %v", err)
	}
	return parent, tree, nil
}

const idSpan = 65536

// containerID turns a host-side id from the snapshot (shifted by the source cell's range) into the id inside the cell, which
// is what the Incus file API takes (Incus applies the target cell's own range). Ids outside the source range become 65534.
func containerID(raw, srcBase int) int {
	if srcBase <= 0 {
		if raw < idSpan {
			return raw
		}
		return 65534
	}
	if raw >= srcBase && raw < srcBase+idSpan {
		return raw - srcBase
	}
	return 65534
}

// pushNode creates one file, directory or symlink in the cell through the Incus file API. Incus resolves the path inside
// the cell (its own root, never the host's), so a symlink planted by the customer can lead anywhere inside the cell but
// never out of it, and nothing here writes a host path.
func (b *Backend) pushNode(ctx context.Context, cell, abs, typ string, mode os.FileMode, uid, gid int, body io.Reader) error {
	hdr := map[string]string{
		"Content-Type": "application/octet-stream", "X-Incus-type": typ,
		"X-Incus-mode": fmt.Sprintf("%04o", mode&0o1777), // setuid and setgid are never restored
		"X-Incus-uid":  strconv.Itoa(uid), "X-Incus-gid": strconv.Itoa(gid), "X-Incus-write": "overwrite",
	}
	p := "/1.0/instances/" + url.PathEscape(cell) + "/files?path=" + url.QueryEscape(abs)
	if typ == "symlink" {
		// the Incus file API refuses a symlink over an existing path even with X-Incus-write: overwrite (found on the real host:
		// sftp "symlink …: file exists" for /etc/alternatives/awk), so the old entry is removed first (unlink; a directory stays)
		_, _ = b.request(ctx, http.MethodDelete, p, nil, nil)
	}
	_, err := b.request(ctx, http.MethodPost, p, body, hdr)
	return err
}

// cleanRel validates a path inside the staging tree: no "..", no empty or "." segment, no NUL.
func cleanRel(rel string) error {
	if rel == "" || strings.ContainsRune(rel, 0) || !strings.HasPrefix(rel, "/") {
		return ops.Errorf(ops.CodeBackend, "restore: refused path")
	}
	for _, seg := range strings.Split(rel[1:], "/") {
		if seg == "" || seg == "." || seg == ".." {
			return ops.Errorf(ops.CodeBackend, "restore: refused path")
		}
	}
	return nil
}

const maxPushFile = int64(4) << 30

// placeTree moves a restored staging tree into the cell with the Incus file API. include (files mode) lists the requested
// paths, rename maps a requested path to its destination (".restored" suffix); other directories of the tree are only parents.
// Never followed or reproduced: hardlinks (every file is pushed as its own file), device nodes, fifos, sockets (skipped, counted).
func (b *Backend) placeTree(ctx context.Context, cell, tree string, srcBase int, include []string, rename map[string]string) (files int, size int64, skipped int, err error) {
	inSubtree := func(rel string) (string, bool) {
		if include == nil {
			return rel, true
		}
		for _, p := range include {
			if rel == p || strings.HasPrefix(rel, p+"/") {
				return rename[p] + rel[len(p):], true
			}
		}
		return rel, false
	}
	err = filepath.WalkDir(tree, func(p string, d fs.DirEntry, werr error) error {
		if werr != nil {
			return werr
		}
		if p == tree {
			return nil
		}
		rel := strings.TrimPrefix(p, tree)
		if err := cleanRel(rel); err != nil {
			return err
		}
		dst, in := inSubtree(rel)
		fi, err := d.Info()
		if err != nil {
			return err
		}
		st, _ := fi.Sys().(*syscall.Stat_t)
		uid, gid := 0, 0
		if st != nil {
			uid, gid = containerID(int(st.Uid), srcBase), containerID(int(st.Gid), srcBase)
		}
		wrap := func(err error) error {
			if err == nil {
				return nil
			}
			return fmt.Errorf("%s %s: %w", fi.Mode().Type(), dst, err) // paths and Incus messages hold no secrets
		}
		switch {
		case fi.Mode().IsDir():
			if !in { // a parent of a requested path: create when missing, never touch an existing one
				if _, ok, err := b.statOne(ctx, cell, dst); err != nil || ok {
					return err
				}
			}
			if err := b.pushNode(ctx, cell, dst, "directory", fi.Mode(), uid, gid, nil); err != nil {
				if e, ok, serr := b.statOne(ctx, cell, dst); serr == nil && ok && e.typ == "d" {
					return nil // exists already
				}
				return wrap(err)
			}
		case fi.Mode()&os.ModeSymlink != 0:
			t, err := os.Readlink(p)
			if err != nil {
				return err
			}
			if err := b.pushNode(ctx, cell, dst, "symlink", 0o777, uid, gid, strings.NewReader(t)); err != nil {
				return wrap(err)
			}
			files++
		case fi.Mode().IsRegular():
			if fi.Size() > maxPushFile {
				return ops.Errorf(ops.CodeBackend, "restore: a file is larger than %d GiB", maxPushFile>>30)
			}
			f, err := os.OpenFile(p, os.O_RDONLY|syscall.O_NOFOLLOW, 0)
			if err != nil {
				return err
			}
			err = b.pushNode(ctx, cell, dst, "file", fi.Mode(), uid, gid, f)
			f.Close()
			if err != nil && strings.Contains(err.Error(), "text file busy") {
				// a running program of the cell (found on the real host: /usr/bin/dbus-daemon): unlink it (the running process keeps
				// its inode) and write the new file
				_, _ = b.request(ctx, http.MethodDelete, "/1.0/instances/"+url.PathEscape(cell)+"/files?path="+url.QueryEscape(dst), nil, nil)
				f2, oerr := os.OpenFile(p, os.O_RDONLY|syscall.O_NOFOLLOW, 0)
				if oerr != nil {
					return oerr
				}
				err = b.pushNode(ctx, cell, dst, "file", fi.Mode(), uid, gid, f2)
				f2.Close()
			}
			if err != nil {
				return wrap(err)
			}
			files++
			size += fi.Size()
		default:
			skipped++
		}
		return nil
	})
	return
}

// ResticRestore restores into a cell. restic only ever writes the root-private staging directory; from there every node
// goes through the Incus file API (placeTree). in_place and new_cell restore the whole tree over the cell, files single paths.
func (b *Backend) ResticRestore(ctx context.Context, a ops.ResticRestoreArgs) (ops.ResticRestoreResult, error) {
	if a.To.Mode == "databases" {
		return ops.ResticRestoreResult{}, ops.Errorf(ops.CodeBackend, "restore mode databases is not available on this host yet (databases are part of the file tree: use in_place, new_cell or files)")
	}
	if _, err := b.instance(ctx, a.To.Cell); err != nil {
		return ops.ResticRestoreResult{}, err
	}
	s, err := b.open(ctx, a.Target, a.Credentials.Read, a.Passphrase)
	if err != nil {
		return ops.ResticRestoreResult{}, err
	}
	defer s.close()
	spec, tags, err := s.spec(ctx, a.ResticSnapshotID)
	if err != nil {
		return ops.ResticRestoreResult{}, err
	}
	srcBase, _ := strconv.Atoi(tagValue(tags, "idmap:"))
	res := ops.ResticRestoreResult{}
	var include []string
	rename := map[string]string{}
	if a.To.Mode == "files" {
		for _, p := range a.To.Paths {
			include = append(include, p)
			rename[p] = p
			if _, ok, err := b.statOne(ctx, a.To.Cell, p); err != nil {
				return res, err
			} else if ok && !a.To.Overwrite {
				rename[p] = p + ".restored"
			}
		}
	}
	if a.To.Mode == "in_place" {
		snap, err := b.SnapshotProtect(ctx, ops.ProtectArgs{Cell: a.To.Cell, Reason: "backup.restic.restore"})
		if err != nil {
			return res, err
		}
		res.PreRestoreSnapshotID = &snap.ID
	}
	parent, tree, err := b.newStage()
	if err != nil {
		return res, err
	}
	defer os.RemoveAll(parent)
	rest := []string{"--json", "restore", spec, "--target", tree}
	for _, p := range include {
		rest = append(rest, "--include", p)
	}
	if out, err := s.run(ctx, longRun, rest...); err != nil && !metadataOnlyFailure(out, err) {
		return res, mapResticErr(err)
	}
	files, size, _, err := b.placeTree(ctx, a.To.Cell, tree, srcBase, include, rename)
	if err != nil {
		var op *ops.Error
		if errors.As(err, &op) {
			return res, err
		}
		return res, fmt.Errorf("restore into the cell failed at %w", err) // a plain error: nexusd logs it (scrubbed) and answers backend.error
	}
	res.FilesRestored, res.Bytes = files, size
	return res, nil
}

// metadataOnlyFailure: restic exits 1 when it could not set some file metadata although every file was written (the unit runs
// with RestrictSUIDSGID, so restoring a setuid binary such as /usr/bin/su fails on the chmod; setuid is dropped on purpose
// anyway). The summary tells: all files restored means the tree is complete.
func metadataOnlyFailure(out []byte, err error) bool {
	var re *hostexec.ResticError
	if !errors.As(err, &re) || re.Exit != 1 || re.Class != hostexec.ClassOther {
		return false
	}
	if re.MetadataOnly { // restic reported only refused chmod/chown calls (found on the real host: 22 of them, no summary line)
		return true
	}
	m := lastJSON(out, "summary")
	return m != nil && num(m, "total_files") > 0 && num(m, "files_restored") >= num(m, "total_files")
}

// ---- forget

// ResticForget applies the retention policy (the 2nd signature is enforced by the op layer).
func (b *Backend) ResticForget(ctx context.Context, a ops.ResticForgetArgs) (ops.ResticForgetResult, error) {
	creds := a.Credentials.Maintenance
	if a.DryRun && len(creds) == 0 {
		creds = a.Credentials.Read
	}
	s, err := b.open(ctx, a.Target, creds, a.Passphrase)
	if err != nil {
		return ops.ResticForgetResult{}, err
	}
	defer s.close()
	var before int64
	stored := func() int64 {
		out, err := s.run(ctx, shortRun, "--json", "stats", "--mode", "raw-data")
		if err != nil {
			return 0
		}
		return int64(num(lastJSON(out, ""), "total_size"))
	}
	if a.Prune && !a.DryRun {
		before = stored()
	}
	rest := []string{"--json", "forget"}
	for _, k := range []struct {
		flag string
		n    int
	}{{"--keep-hourly", a.Policy.Hourly}, {"--keep-daily", a.Policy.Daily}, {"--keep-weekly", a.Policy.Weekly}, {"--keep-monthly", a.Policy.Monthly}, {"--keep-yearly", a.Policy.Yearly}} {
		if k.n > 0 {
			rest = append(rest, k.flag, strconv.Itoa(k.n))
		}
	}
	if a.Prune {
		rest = append(rest, "--prune")
	}
	if a.DryRun {
		rest = append(rest, "--dry-run")
	}
	out, err := s.run(ctx, longRun, rest...)
	if err != nil {
		return ops.ResticForgetResult{}, mapResticErr(err)
	}
	var groups []struct {
		Keep   []json.RawMessage `json:"keep"`
		Remove []json.RawMessage `json:"remove"`
	}
	start := bytes.IndexByte(out, '[')
	if start >= 0 {
		_ = json.Unmarshal(out[start:bytes.LastIndexByte(out, ']')+1], &groups)
	}
	res := ops.ResticForgetResult{}
	for _, g := range groups {
		res.KeptSnapshots += len(g.Keep)
		res.RemovedSnapshots += len(g.Remove)
	}
	if a.Prune && !a.DryRun {
		if after := stored(); before > after {
			res.ReclaimedBytes = before - after
		}
	}
	return res, nil
}

// ---- verify (restore test)

// ResticVerify restores a snapshot into a temporary directory, checks that files arrived and removes it again.
func (b *Backend) ResticVerify(ctx context.Context, a ops.ResticVerifyArgs) (ops.ResticVerifyResult, error) {
	start := time.Now()
	s, err := b.open(ctx, a.Target, a.Credentials.Read, a.Passphrase)
	if err != nil {
		return ops.ResticVerifyResult{}, err
	}
	defer s.close()
	spec, _, err := s.spec(ctx, a.ResticSnapshotID)
	if err != nil {
		return ops.ResticVerifyResult{}, err
	}
	parent, stage, err := b.newStage()
	if err != nil {
		return ops.ResticVerifyResult{}, err
	}
	defer os.RemoveAll(parent)
	res := ops.ResticVerifyResult{Checks: []ops.ResticCheck{}}
	_, rerr := s.run(ctx, longRun, "--json", "restore", spec, "--target", stage)
	res.Checks = append(res.Checks, ops.ResticCheck{ID: "restore", OK: rerr == nil})
	files := 0
	if rerr == nil {
		_ = filepath.WalkDir(stage, func(_ string, d fs.DirEntry, err error) error {
			if err == nil && !d.IsDir() {
				files++
			}
			return nil
		})
	}
	res.Checks = append(res.Checks, ops.ResticCheck{ID: "files", OK: files > 0, Detail: strconv.Itoa(files) + " files"})
	// database.starts / database.answers need a started copy of the cell (not part of this host implementation yet)
	res.OK = rerr == nil && files > 0
	res.DurationSeconds = time.Since(start).Seconds()
	return res, nil
}

// ---- target test

// BackupTargetTest probes reachability, write and read of a target.
func (b *Backend) BackupTargetTest(ctx context.Context, a ops.BackupTargetTestArgs) (ops.BackupTargetTestResult, error) {
	res := ops.BackupTargetTestResult{ObjectLock: "none", DeleteDenied: nil}
	start := time.Now()
	t := a.Target
	if t.Type == "sftp" {
		fp := str(t.Config.HostKeyFingerprint)
		port := 22
		if t.Config.Port != nil {
			port = *t.Config.Port
		}
		kh := filepath.Join(b.resticTmpBase(), "kh-"+randHex(6))
		if err := os.MkdirAll(b.resticTmpBase(), 0o700); err != nil {
			return res, ops.Errorf(ops.CodeBackend, "restic tmp: %v", err)
		}
		defer os.Remove(kh)
		if err := b.pinHostKey(ctx, *t.Config.Host, port, fp, kh); err != nil {
			return res, err
		}
		res.HostKeyFingerprint = &fp
	} else if t.Type == "s3" || t.Type == "rest" {
		host := ""
		if t.Config.Endpoint != nil {
			host = *t.Config.Endpoint
		}
		if err := dialEndpoint(ctx, host); err != nil {
			return res, ops.Errorf(ops.CodeBackupTargetDown, "target not reachable")
		}
	}
	res.Reachable = true
	res.LatencyMs = float64(time.Since(start).Milliseconds())
	// probe repository next to the real one: init proves write, cat config proves read; restic has no delete of a
	// whole repository, so the probe directory stays (named .nexus-probe, one per target)
	probe := t
	cfg := t.Config
	pp := strings.TrimRight(str(cfg.Path), "/") + "/.nexus-probe"
	switch t.Type {
	case "local", "sftp":
		cfg.Path = &pp
	case "s3", "rest":
		p := strings.Trim(str(cfg.Prefix), "/") + "/.nexus-probe"
		p = strings.TrimPrefix(p, "/")
		cfg.Prefix = &p
	}
	probe.Config = cfg
	wc := a.Credentials.Write
	rc := a.Credentials.Read
	if len(rc) == 0 {
		rc = wc
	}
	pass := "probe" + strings.Repeat("x", 30)
	s, err := b.open(ctx, probe, wc, pass)
	if err != nil {
		return res, err
	}
	defer s.close()
	t0 := time.Now()
	if _, err := s.run(ctx, shortRun, "init"); err != nil {
		var re *hostexec.ResticError
		if !(errors.As(err, &re) && re.Class == hostexec.ClassExists) {
			return res, mapResticErr(err)
		}
	}
	res.Write = true
	_ = t0
	if _, err := s.run(ctx, shortRun, "--json", "cat", "config"); err == nil {
		res.Read = true
	}
	res.AppendOnlyEnforceable = t.Type == "rest" || t.Type == "s3"
	return res, nil
}

func dialEndpoint(ctx context.Context, endpoint string) error {
	h := strings.TrimPrefix(strings.TrimPrefix(endpoint, "https://"), "http://")
	h, _, _ = strings.Cut(h, "/")
	if !strings.Contains(h, ":") {
		if strings.HasPrefix(endpoint, "http://") {
			h += ":80"
		} else {
			h += ":443"
		}
	}
	c, err := (&net.Dialer{Timeout: 8 * time.Second}).DialContext(ctx, "tcp", h)
	if err != nil {
		return err
	}
	return c.Close()
}
