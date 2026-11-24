package fake

import (
	"archive/zip"
	"bytes"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

func base() ops.FilesBase { return ops.FilesBase{Cell: cellA} }

func svcBase() ops.FilesBase {
	s := svcWeb
	return ops.FilesBase{Cell: cellA, Service: &s}
}

func TestFilesSandboxSeedAndList(t *testing.T) {
	b := newBackend(t)
	res, err := b.FilesList(ctx, ops.FilesListArgs{FilesBase: svcBase(), Path: "/", Limit: 100})
	if err != nil || len(res.Entries) == 0 || res.Entries[0].Type != "dir" {
		t.Fatalf("%+v %v", res, err)
	}
	if _, err := b.FilesList(ctx, ops.FilesListArgs{FilesBase: svcBase(), Path: "/nope", Limit: 10}); code(err) != ops.CodeFilesNotFound {
		t.Fatalf("got %v", err)
	}
	if _, err := b.FilesList(ctx, ops.FilesListArgs{FilesBase: svcBase(), Path: "/.nexus", Limit: 10}); code(err) != ops.CodeFilesPathDenied {
		t.Fatalf("system path must be denied, got %v", err)
	}
	if _, err := b.FilesList(ctx, ops.FilesListArgs{FilesBase: ops.FilesBase{Cell: cellB}, Path: "/", Limit: 10}); code(err) != ops.CodeCellNotFound {
		t.Fatalf("unknown cell: %v", err)
	}
	if res, _ := b.FilesList(ctx, ops.FilesListArgs{FilesBase: svcBase(), Path: "/", Limit: 1}); !res.Truncated || len(res.Entries) != 1 {
		t.Fatal("limit not applied")
	}
}

func TestFilesWriteConflictAndExists(t *testing.T) {
	b := newBackend(t)
	w, err := b.FilesWrite(ctx, ops.FilesWriteArgs{FilesBase: svcBase(), Path: "/a.txt", Content: "one"})
	if err != nil || w.Size != 3 {
		t.Fatalf("%+v %v", w, err)
	}
	if _, err := b.FilesWrite(ctx, ops.FilesWriteArgs{FilesBase: svcBase(), Path: "/a.txt", Content: "two"}); code(err) != ops.CodeFilesExists {
		t.Fatalf("existing without overwrite: %v", err)
	}
	stale := "2000-01-01T00:00:00Z"
	_, err = b.FilesWrite(ctx, ops.FilesWriteArgs{FilesBase: svcBase(), Path: "/a.txt", Content: "two", ExpectedMtime: &stale})
	if code(err) != ops.CodeFilesConflict || err.(*ops.Error).Params["mtime"] != w.Mtime {
		t.Fatalf("conflict must carry the current mtime: %v", err)
	}
	if _, err := b.FilesWrite(ctx, ops.FilesWriteArgs{FilesBase: svcBase(), Path: "/a.txt", Content: "two", ExpectedMtime: &w.Mtime}); err != nil {
		t.Fatal(err)
	}
	r, _ := b.FilesRead(ctx, ops.FilesReadArgs{FilesBase: svcBase(), Path: "/a.txt", MaxBytes: 100})
	if r.Content == nil || *r.Content != "two" {
		t.Fatalf("%+v", r)
	}
	if _, err := b.FilesWrite(ctx, ops.FilesWriteArgs{FilesBase: svcBase(), Path: "/missing/x.txt", Content: "x"}); code(err) != ops.CodeFilesNotFound {
		t.Fatalf("parent must exist: %v", err)
	}
}

func TestFilesReadBinaryAndTooLarge(t *testing.T) {
	b := newBackend(t)
	root, _ := b.filesRoot(svcBase())
	os.WriteFile(filepath.Join(root, "bin.dat"), []byte{0xff, 0, 1}, 0o640)
	if r, _ := b.FilesRead(ctx, ops.FilesReadArgs{FilesBase: svcBase(), Path: "/bin.dat", MaxBytes: 100}); !r.Binary || r.Content != nil {
		t.Fatalf("%+v", r)
	}
	if r, _ := b.FilesRead(ctx, ops.FilesReadArgs{FilesBase: svcBase(), Path: "/index.html", MaxBytes: 5}); r.Content != nil || r.Binary || r.Size <= 5 {
		t.Fatalf("too large must answer content null: %+v", r)
	}
}

func TestFilesMoveCopyDeleteChmod(t *testing.T) {
	b := newBackend(t)
	if _, err := b.FilesMkdir(ctx, ops.FilesMkdirArgs{FilesBase: svcBase(), Path: "/d/e", Parents: true}); err != nil {
		t.Fatal(err)
	}
	if _, err := b.FilesMkdir(ctx, ops.FilesMkdirArgs{FilesBase: svcBase(), Path: "/d/e", Parents: true}); code(err) != ops.CodeFilesExists {
		t.Fatalf("%v", err)
	}
	if m, err := b.FilesMove(ctx, ops.FilesMoveArgs{FilesBase: svcBase(), From: []string{"/README.md"}, To: "/d"}); err != nil || m.Moved != 1 {
		t.Fatalf("%+v %v", m, err)
	}
	if _, err := b.FilesStat(ctx, ops.FilesPathArgs{FilesBase: svcBase(), Path: "/d/README.md"}); err != nil {
		t.Fatal(err)
	}
	if _, err := b.FilesCopy(ctx, ops.FilesCopyArgs{FilesBase: svcBase(), From: []string{"/d"}, To: "/d2"}); code(err) != ops.CodeArgsInvalid {
		t.Fatalf("directory needs recursive: %v", err)
	}
	if c, err := b.FilesCopy(ctx, ops.FilesCopyArgs{FilesBase: svcBase(), From: []string{"/d"}, To: "/d2", Recursive: true}); err != nil || c.Copied < 2 {
		t.Fatalf("%+v %v", c, err)
	}
	if _, err := b.FilesMove(ctx, ops.FilesMoveArgs{FilesBase: svcBase(), From: []string{"/d"}, To: "/d/e"}); code(err) != ops.CodeArgsInvalid {
		t.Fatalf("into itself: %v", err)
	}
	if c, err := b.FilesChmod(ctx, ops.FilesChmodArgs{FilesBase: svcBase(), Paths: []string{"/d2/README.md"}, Mode: "0600"}); err != nil || c.Changed != 1 {
		t.Fatalf("%+v %v", c, err)
	}
	if st, _ := b.FilesStat(ctx, ops.FilesPathArgs{FilesBase: svcBase(), Path: "/d2/README.md"}); st.Mode != "0600" {
		t.Fatalf("mode %s", st.Mode)
	}
	if _, err := b.FilesDelete(ctx, ops.FilesDeleteArgs{FilesBase: svcBase(), Paths: []string{"/d2"}}); code(err) != ops.CodeArgsInvalid {
		t.Fatalf("directory needs recursive: %v", err)
	}
	if d, err := b.FilesDelete(ctx, ops.FilesDeleteArgs{FilesBase: svcBase(), Paths: []string{"/d2"}, Recursive: true}); err != nil || d.Deleted < 2 {
		t.Fatalf("%+v %v", d, err)
	}
	if _, err := b.FilesDelete(ctx, ops.FilesDeleteArgs{FilesBase: svcBase(), Paths: []string{"/"}, Recursive: true}); code(err) != ops.CodeFilesPathDenied {
		t.Fatalf("root must stay: %v", err)
	}
}

func TestFilesCompressExtractAndZipSlip(t *testing.T) {
	b := newBackend(t)
	for _, f := range []string{"zip", "tar.gz"} {
		target := "/out." + f
		if _, err := b.FilesCompress(ctx, ops.FilesCompressArgs{FilesBase: svcBase(), Paths: []string{"/css", "/index.html"}, Target: target, Format: f}); err != nil {
			t.Fatalf("%s: %v", f, err)
		}
		dest := "/x-" + strings.ReplaceAll(f, ".", "")
		res, err := b.FilesExtract(ctx, ops.FilesExtractArgs{FilesBase: svcBase(), Archive: target, Target: dest, Format: f, Limits: ops.ArchiveLimits{MaxBytes: 1 << 20, MaxFiles: 100}})
		if err != nil || res.Files != 2 {
			t.Fatalf("%s: %+v %v", f, res, err)
		}
		if _, err := b.FilesStat(ctx, ops.FilesPathArgs{FilesBase: svcBase(), Path: dest + "/css/style.css"}); err != nil {
			t.Fatalf("%s: %v", f, err)
		}
	}
	// Zip-Slip: an entry leaving the target is refused
	var buf bytes.Buffer
	zw := zip.NewWriter(&buf)
	w, _ := zw.Create("../../evil.txt")
	w.Write([]byte("x"))
	zw.Close()
	root, _ := b.filesRoot(svcBase())
	os.WriteFile(filepath.Join(root, "evil.zip"), buf.Bytes(), 0o640)
	_, err := b.FilesExtract(ctx, ops.FilesExtractArgs{FilesBase: svcBase(), Archive: "/evil.zip", Target: "/slip", Format: "zip", Limits: ops.ArchiveLimits{MaxBytes: 1 << 20, MaxFiles: 100}})
	if code(err) != ops.CodeFilesArchiveUnsafe {
		t.Fatalf("zip slip not refused: %v", err)
	}
	if _, serr := os.Stat(filepath.Join(root, "..", "evil.txt")); serr == nil {
		t.Fatal("entry written outside the target")
	}
	// size limit (zip bomb)
	_, err = b.FilesExtract(ctx, ops.FilesExtractArgs{FilesBase: svcBase(), Archive: "/out.zip", Target: "/small", Format: "zip", Limits: ops.ArchiveLimits{MaxBytes: 10, MaxFiles: 100}})
	if code(err) != ops.CodeFilesArchiveUnsafe {
		t.Fatalf("limit not enforced: %v", err)
	}
}

func TestCronSetRunAndCrontab(t *testing.T) {
	b := newBackend(t)
	jobs := []ops.CronJob{
		{ID: "job00000001", Schedule: "*/5 * * * *", Timezone: "Europe/Berlin", Command: "php artisan schedule:run", Enabled: true, TimeoutSeconds: 60},
		{ID: "job00000002", Schedule: "0 3 * * 1", Timezone: "Europe/Berlin", Command: "echo it's off; exit 3", Enabled: false, TimeoutSeconds: 60},
	}
	res, err := b.CronSet(ctx, ops.CronSetArgs{Cell: cellA, Jobs: jobs})
	if err != nil || res.Installed != 2 || res.Active != 1 {
		t.Fatalf("%+v %v", res, err)
	}
	data, err := os.ReadFile(filepath.Join(b.dir, "cells", cellA, ".nexus", "crontab"))
	if err != nil || !strings.Contains(string(data), "*/5 * * * * project nexus-cron job00000001") || !strings.Contains(string(data), `'echo it'\''s off; exit 3'`) || !strings.Contains(string(data), "\n#0 3 * * 1") {
		t.Fatalf("crontab:\n%s (%v)", data, err)
	}
	if _, err := b.FilesList(ctx, ops.FilesListArgs{FilesBase: base(), Path: "/.nexus", Limit: 10}); code(err) != ops.CodeFilesPathDenied {
		t.Fatalf("crontab must not be reachable through files: %v", err)
	}
	run, err := b.CronRun(ctx, ops.CronRunArgs{Cell: cellA, JobID: "job00000002"})
	if err != nil || run.ExitCode != 3 || !strings.Contains(run.Output, "exit status 3") {
		t.Fatalf("%+v %v", run, err)
	}
	if _, err := b.CronRun(ctx, ops.CronRunArgs{Cell: cellA, JobID: "job99999999"}); code(err) != CodeCronNotFound {
		t.Fatalf("%v", err)
	}
	b.CronSet(ctx, ops.CronSetArgs{Cell: cellA, Jobs: nil})
	if _, err := b.CronRun(ctx, ops.CronRunArgs{Cell: cellA, JobID: "job00000001"}); code(err) != CodeCronNotFound {
		t.Fatalf("removed job still runs: %v", err)
	}
}
