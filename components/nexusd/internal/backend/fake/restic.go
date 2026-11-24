package fake

import (
	"context"
	"crypto/sha256"
	"encoding/binary"
	"encoding/hex"
	"fmt"
	"path"
	"sort"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Simulation of restic on targets (contracts/nexusd-ops.md, "restic"). The
// repositories live in memory only: the fake keeps no credentials, only the
// SHA-256 of the passphrase (wrong passphrase answers backup.wrong_passphrase).
// Sizes, file counts and durations are deterministic functions of the cell and
// the number of earlier snapshots, so tests can rely on them.

type resticSnap struct {
	ID        string
	Time      time.Time
	Cell      string
	Tags      []string
	Bytes     int64 // total size of the data
	Added     int64 // bytes this snapshot added after deduplication
	Files     int
	Databases bool
	Mail      bool
}

type resticRepoState struct {
	ID       string
	PassHash string
	Created  time.Time
	Snaps    []resticSnap
	Counter  int
}

// resticState is the whole simulated repository store (key: target identity hash).
type resticState struct {
	repos map[string]*resticRepoState
}

func repoKey(t ops.BackupTarget) string {
	sum := sha256.Sum256([]byte(t.Type + "|" + t.Identity() + "|" + t.Hash()))
	return hex.EncodeToString(sum[:])
}

func passHash(p string) string {
	sum := sha256.Sum256([]byte("restic-fake|" + p))
	return hex.EncodeToString(sum[:])
}

func seed(parts ...string) uint64 {
	sum := sha256.Sum256([]byte(strings.Join(parts, "|")))
	return binary.BigEndian.Uint64(sum[:8])
}

// target hook: failure of a target (test hook, see FailTargets).
func (b *Backend) targetFails(t ops.BackupTarget) error {
	if code, ok := b.FailTargets[t.Identity()]; ok {
		return ops.Errorf(code, "target '%s' failed (simulated)", t.Identity())
	}
	return nil
}

func (b *Backend) repo(t ops.BackupTarget, pass string, mustExist bool) (*resticRepoState, error) {
	if err := b.targetFails(t); err != nil {
		return nil, err
	}
	if b.restic.repos == nil {
		b.restic.repos = map[string]*resticRepoState{}
	}
	r, ok := b.restic.repos[repoKey(t)]
	if !ok {
		if mustExist {
			return nil, ops.Errorf(ops.CodeBackupRepoNotFound, "no repository at '%s'", t.Identity())
		}
		return nil, nil
	}
	if r.PassHash != passHash(pass) {
		return nil, ops.Errorf(ops.CodeBackupWrongPassphrase, "wrong passphrase for the repository")
	}
	return r, nil
}

// ResticInit creates the repository (409 if there is one already).
func (b *Backend) ResticInit(_ context.Context, a ops.ResticInitArgs) (ops.ResticInitResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if err := b.targetFails(a.Target); err != nil {
		return ops.ResticInitResult{}, err
	}
	if b.restic.repos == nil {
		b.restic.repos = map[string]*resticRepoState{}
	}
	key := repoKey(a.Target)
	if _, ok := b.restic.repos[key]; ok {
		return ops.ResticInitResult{}, ops.Errorf(ops.CodeBackupRepoExists, "a repository exists at '%s'", a.Target.Identity())
	}
	id := hex.EncodeToString([]byte(key))[:64]
	b.restic.repos[key] = &resticRepoState{ID: id, PassHash: passHash(a.Passphrase), Created: b.now().UTC()}
	return ops.ResticInitResult{RepositoryID: id, Version: 2, Created: true}, nil
}

// ResticBackup adds a snapshot of the cell (or of the platform state).
func (b *Backend) ResticBackup(_ context.Context, a ops.ResticBackupArgs) (ops.ResticBackupResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	r, err := b.repo(a.Target, a.Passphrase, true)
	if err != nil {
		return ops.ResticBackupResult{}, err
	}
	var disk int64 = 8
	if a.Cell != "platform" {
		c, err := b.active(a.Cell)
		if err != nil {
			return ops.ResticBackupResult{}, err
		}
		if _, err := b.snapshotIndex(a.Cell, *a.SnapshotID); err != nil {
			return ops.ResticBackupResult{}, err
		}
		disk = int64(c.Limits.DiskGB)
	}
	h := seed(a.Cell)
	total := (30+int64(h%200))<<20 + disk<<22
	files := 800 + int(h%1200)
	var added int64
	var fNew, fChanged int
	prev := lastOfCell(r, a.Cell)
	if prev == nil {
		added, fNew = total*6/10, files // first run: everything, compressed
	} else {
		added = total / 40
		fNew = 3 + r.Counter%7
		fChanged = 10 + int(h%25)
		files = prev.Files + fNew
		total = prev.Bytes + added
	}
	dbs, mail := a.Databases != nil && *a.Databases, a.Mail != nil && *a.Mail
	if dbs {
		total += 12 << 20
	}
	r.Counter++
	id := fmt.Sprintf("%08x", seed(r.ID, a.Cell, fmt.Sprint(r.Counter))&0xffffffff)
	now := b.now().UTC()
	r.Snaps = append(r.Snaps, resticSnap{ID: id, Time: now, Cell: a.Cell, Tags: append([]string{}, a.Tags...), Bytes: total, Added: added, Files: files, Databases: dbs, Mail: mail})
	return ops.ResticBackupResult{
		ResticSnapshotID: id, FilesNew: fNew, FilesChanged: fChanged, BytesAdded: added, BytesTotal: total,
		DurationSeconds: 3 + float64(added>>20)/25,
	}, nil
}

func lastOfCell(r *resticRepoState, cell string) *resticSnap {
	for i := len(r.Snaps) - 1; i >= 0; i-- {
		if r.Snaps[i].Cell == cell {
			return &r.Snaps[i]
		}
	}
	return nil
}

func (r *resticRepoState) find(id string) (*resticSnap, error) {
	for i := range r.Snaps {
		if r.Snaps[i].ID == id {
			return &r.Snaps[i], nil
		}
	}
	return nil, ops.Errorf(ops.CodeSnapshotNotFound, "snapshot '%s' not found in the repository", id)
}

// ResticCheck simulates restic check (Corrupt makes it fail).
func (b *Backend) ResticCheck(_ context.Context, a ops.ResticCheckArgs) (ops.ResticCheckResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	r, err := b.repo(a.Target, a.Passphrase, true)
	if err != nil {
		return ops.ResticCheckResult{}, err
	}
	var stored int64
	for _, s := range r.Snaps {
		stored += s.Added
	}
	packs := int(stored>>22) + 1
	dur := 1 + float64(packs)/50
	switch a.ReadData {
	case "subset":
		packs = packs * a.SubsetPercent / 100
		if packs < 1 {
			packs = 1
		}
	case "all":
		dur *= 6
	}
	if b.Corrupt[a.Target.Identity()] {
		return ops.ResticCheckResult{OK: false, Errors: 3, PacksChecked: packs, DurationSeconds: dur}, nil
	}
	return ops.ResticCheckResult{OK: true, PacksChecked: packs, DurationSeconds: dur}, nil
}

// ResticRestore simulates a restore; in place and files take a snapshot of the current state first (N2).
func (b *Backend) ResticRestore(_ context.Context, a ops.ResticRestoreArgs) (ops.ResticRestoreResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	r, err := b.repo(a.Target, a.Passphrase, true)
	if err != nil {
		return ops.ResticRestoreResult{}, err
	}
	s, err := r.find(a.ResticSnapshotID)
	if err != nil {
		return ops.ResticRestoreResult{}, err
	}
	res := ops.ResticRestoreResult{}
	switch a.To.Mode {
	case "new_cell":
		if _, ok := b.st.Cells[a.To.Cell]; !ok {
			b.st.Cells[a.To.Cell] = newCell(a.To.Cell, "restored", "standard", ops.Limits{CPU: 1, MemoryMB: 512, DiskGB: 5}, b.ts())
		}
		res.FilesRestored, res.Bytes = s.Files, s.Bytes
	default:
		c, err := b.active(a.To.Cell)
		if err != nil {
			return res, err
		}
		pre := b.newSnapshot(c, "pre-restore", "crash")
		res.PreRestoreSnapshotID = &pre.ID
		switch a.To.Mode {
		case "in_place":
			res.FilesRestored, res.Bytes = s.Files, s.Bytes
		case "files":
			for _, p := range a.To.Paths {
				if _, _, ok := lsKind(s, p); !ok {
					return res, ops.Errorf(ops.CodeBackupPathNotFound, "path '%s' is not in the snapshot", p)
				}
				res.FilesRestored += 1 + int(seed(p)%20)
				res.Bytes += int64(seed(p)%900+1) << 10
			}
		case "databases":
			if !s.Databases {
				return res, ops.Errorf(ops.CodeBackupPathNotFound, "the snapshot holds no database dumps")
			}
			n := len(a.To.Services)
			if n == 0 {
				n = 1
			}
			res.FilesRestored, res.Bytes = n, int64(n)*(12<<20)
		}
		if err := b.save(); err != nil {
			return res, err
		}
	}
	return res, nil
}

// ResticForget applies the retention policy (restic keep rules per cell group).
func (b *Backend) ResticForget(_ context.Context, a ops.ResticForgetArgs) (ops.ResticForgetResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	r, err := b.repo(a.Target, a.Passphrase, true)
	if err != nil {
		return ops.ResticForgetResult{}, err
	}
	keep := map[string]bool{}
	groups := map[string][]int{}
	for i, s := range r.Snaps {
		groups[s.Cell] = append(groups[s.Cell], i)
	}
	for _, idx := range groups {
		sort.Slice(idx, func(x, y int) bool { return r.Snaps[idx[x]].Time.After(r.Snaps[idx[y]].Time) }) // newest first
		rule := func(n int, key func(time.Time) string) {
			seen := map[string]bool{}
			for _, i := range idx {
				if n <= 0 {
					return
				}
				k := key(r.Snaps[i].Time)
				if !seen[k] {
					seen[k] = true
					keep[r.Snaps[i].ID] = true
					n--
				}
			}
		}
		p := a.Policy
		rule(p.Hourly, func(t time.Time) string { return t.Format("2006-01-02T15") })
		rule(p.Daily, func(t time.Time) string { return t.Format("2006-01-02") })
		rule(p.Weekly, func(t time.Time) string { y, w := t.ISOWeek(); return fmt.Sprintf("%d-%02d", y, w) })
		rule(p.Monthly, func(t time.Time) string { return t.Format("2006-01") })
		rule(p.Yearly, func(t time.Time) string { return t.Format("2006") })
	}
	var kept []resticSnap
	res := ops.ResticForgetResult{}
	for _, s := range r.Snaps {
		if keep[s.ID] {
			kept = append(kept, s)
			res.KeptSnapshots++
		} else {
			res.RemovedSnapshots++
			if a.Prune {
				res.ReclaimedBytes += s.Added
			}
		}
	}
	if !a.DryRun {
		r.Snaps = kept
	}
	return res, nil
}

// ResticStatus reports counts and sizes.
func (b *Backend) ResticStatus(_ context.Context, a ops.ResticStatusArgs) (ops.ResticStatusResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	r, err := b.repo(a.Target, a.Passphrase, true)
	if err != nil {
		return ops.ResticStatusResult{}, err
	}
	res := ops.ResticStatusResult{SnapshotCount: len(r.Snaps)}
	var last time.Time
	for _, s := range r.Snaps {
		res.RawBytes += s.Bytes
		res.StoredBytes += s.Added
		if s.Time.After(last) {
			last = s.Time
		}
	}
	if !last.IsZero() {
		t := last.Format(time.RFC3339)
		res.LastBackupAt = &t
	}
	return res, nil
}

// ResticSnapshots lists the snapshots (oldest first), optionally of one cell.
func (b *Backend) ResticSnapshots(_ context.Context, a ops.ResticSnapshotsArgs) (ops.ResticSnapshotsResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	r, err := b.repo(a.Target, a.Passphrase, true)
	if err != nil {
		return ops.ResticSnapshotsResult{}, err
	}
	out := ops.ResticSnapshotsResult{Snapshots: []ops.ResticSnapshot{}}
	for _, s := range r.Snaps {
		if a.Cell == "" || s.Cell == a.Cell {
			tags := s.Tags
			if tags == nil {
				tags = []string{}
			}
			out.Snapshots = append(out.Snapshots, ops.ResticSnapshot{ResticSnapshotID: s.ID, Time: s.Time.Format(time.RFC3339), Cell: s.Cell, Tags: tags, Bytes: s.Bytes, Files: s.Files})
		}
	}
	return out, nil
}

// The synthetic tree of every snapshot: /app, /data, /config (+ /db, /mail when they were saved), two sub-directories per directory below.
func rootDirs(s *resticSnap) []string {
	d := []string{"app", "config", "data"}
	if s.Databases {
		d = append(d, "db")
	}
	if s.Mail {
		d = append(d, "mail")
	}
	return d
}

const maxTreeDepth = 4

// lsKind tells what p is in the snapshot: dir or file.
func lsKind(s *resticSnap, p string) (kind string, size int64, ok bool) {
	p = path.Clean(p)
	if p == "/" {
		return "dir", 0, true
	}
	segs := strings.Split(strings.TrimPrefix(p, "/"), "/")
	found := false
	for _, d := range rootDirs(s) {
		found = found || d == segs[0]
	}
	if !found {
		return "", 0, false
	}
	for i, sg := range segs[1:] {
		depth := i + 1
		switch {
		case strings.HasPrefix(sg, "sub-") && depth < maxTreeDepth && (sg == "sub-a" || sg == "sub-b"):
		case strings.HasPrefix(sg, "file-") && i == len(segs)-2:
			return "file", int64(seed(p)%(2<<20)) + 1, true
		default:
			return "", 0, false
		}
	}
	return "dir", 0, true
}

// ResticLs lists one directory level (names and metadata only). Paths outside the tree answer 404.
func (b *Backend) ResticLs(_ context.Context, a ops.ResticLsArgs) (ops.ResticLsResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	r, err := b.repo(a.Target, a.Passphrase, true)
	if err != nil {
		return ops.ResticLsResult{}, err
	}
	s, err := r.find(a.ResticSnapshotID)
	if err != nil {
		return ops.ResticLsResult{}, err
	}
	dir := path.Clean(a.Path)
	if kind, _, ok := lsKind(s, dir); !ok || kind != "dir" {
		return ops.ResticLsResult{}, ops.Errorf(ops.CodeBackupPathNotFound, "path is not a directory of the snapshot")
	}
	mod := s.Time.Format(time.RFC3339)
	var names []ops.ResticLsEntry
	if dir == "/" {
		for _, d := range rootDirs(s) {
			names = append(names, ops.ResticLsEntry{Name: d, Type: "dir", ModifiedAt: &mod})
		}
	} else {
		depth := len(strings.Split(strings.TrimPrefix(dir, "/"), "/"))
		if depth < maxTreeDepth {
			names = append(names, ops.ResticLsEntry{Name: "sub-a", Type: "dir", ModifiedAt: &mod}, ops.ResticLsEntry{Name: "sub-b", Type: "dir", ModifiedAt: &mod})
		}
		for i := 1; i <= 4; i++ {
			n := fmt.Sprintf("file-%d.dat", i)
			sz := int64(seed(path.Join(dir, n))%(2<<20)) + 1
			names = append(names, ops.ResticLsEntry{Name: n, Type: "file", SizeBytes: &sz, ModifiedAt: &mod})
		}
	}
	res := ops.ResticLsResult{Entries: names}
	if len(names) > a.Limit {
		res.Entries, res.Truncated = names[:a.Limit], true
	}
	return res, nil
}

// ResticVerify simulates the restore test: restore into a temporary cell, check, discard.
func (b *Backend) ResticVerify(_ context.Context, a ops.ResticVerifyArgs) (ops.ResticVerifyResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	r, err := b.repo(a.Target, a.Passphrase, true)
	if err != nil {
		return ops.ResticVerifyResult{}, err
	}
	s, err := r.find(a.ResticSnapshotID)
	if err != nil {
		return ops.ResticVerifyResult{}, err
	}
	checks := []ops.ResticCheck{{ID: "restore", OK: true}, {ID: "files", OK: s.Files > 0, Detail: fmt.Sprintf("%d", s.Files)}}
	if s.Databases {
		checks = append(checks, ops.ResticCheck{ID: "database.starts", OK: true}, ops.ResticCheck{ID: "database.answers", OK: !b.FailVerify[a.ResticSnapshotID]})
	}
	ok := true
	for _, c := range checks {
		ok = ok && c.OK
	}
	return ops.ResticVerifyResult{OK: ok, Checks: checks, DurationSeconds: 4 + float64(s.Bytes>>26)}, nil
}

// BackupTargetTest simulates the probe: what the credentials of this target type can do.
func (b *Backend) BackupTargetTest(_ context.Context, a ops.BackupTargetTestArgs) (ops.BackupTargetTestResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if err := b.targetFails(a.Target); err != nil {
		return ops.BackupTargetTestResult{}, err
	}
	h := seed(a.Target.Identity())
	res := ops.BackupTargetTestResult{
		Reachable: true, Write: true, Read: true, ObjectLock: "none", AppendOnlyEnforceable: true,
		LatencyMs:             float64(15 + h%70),
		ThroughputMbPerSecond: ops.ThroughputMB{Up: float64(20 + h%80), Down: float64(40 + (h>>8)%160)},
	}
	denied := false
	switch a.Target.Type {
	case "s3", "b2", "azure", "gcs", "swift":
		denied = true // the object stores' policies of the write key are expected to deny deleting
		if a.Target.Type == "s3" && a.Target.Config.Provider != nil {
			switch *a.Target.Config.Provider {
			case "aws", "wasabi", "minio", "garage", "ceph", "backblaze_s3":
				res.ObjectLock = "governance"
			}
		}
	case "rest":
		denied = a.Target.Config.AppendOnly != nil && *a.Target.Config.AppendOnly
		res.AppendOnlyEnforceable = denied
	case "ftp":
		res.AppendOnlyEnforceable = false // FTP has no append-only: the credential can delete
	case "sftp", "local", "node", "rclone":
		res.AppendOnlyEnforceable = false
	}
	res.DeleteDenied = &denied
	if a.Target.Type == "sftp" {
		fp := str(a.Target.Config.HostKeyFingerprint)
		res.HostKeyFingerprint = &fp
	}
	return res, nil
}

func str(p *string) string {
	if p == nil {
		return ""
	}
	return *p
}
