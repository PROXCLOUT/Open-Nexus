package fake

import (
	"archive/tar"
	"archive/zip"
	"compress/gzip"
	"context"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"os"
	"path"
	"path/filepath"
	"sort"
	"strings"
	"time"
	"unicode/utf8"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/fsutil"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// File manager of the fake backend (files.*): the "cell" is a directory below
// <state-dir>/cells/<cell>; a service uses the sub directory <service>. The
// content is real, so the browser and the editor of the dev stack work on it.
// Paths are validated by ops (no "..", no control characters), symlinks are
// never created, archive entries are checked against the target (Zip-Slip).

const fileOwner = "project"

// filesRoot returns (and seeds) the sandbox directory of a cell or service.
func (b *Backend) filesRoot(base ops.FilesBase) (string, error) {
	if _, err := b.active(base.Cell); err != nil {
		return "", err
	}
	root := filepath.Join(b.dir, "cells", base.Cell)
	if base.Service != nil {
		root = filepath.Join(root, *base.Service)
	}
	if _, err := os.Stat(root); errors.Is(err, fs.ErrNotExist) {
		if err := seedSandbox(root, base.Service != nil); err != nil {
			return "", ops.Errorf(ops.CodeBackend, "sandbox: %v", err)
		}
	}
	return root, nil
}

func seedSandbox(root string, service bool) error {
	if err := os.MkdirAll(root, 0o750); err != nil {
		return err
	}
	if !service {
		return os.WriteFile(filepath.Join(root, "README.txt"), []byte("Umgebungs-Wurzel (Entwicklungs-Sandbox).\n"), 0o640)
	}
	seed := map[string]string{
		"index.html":    "<!doctype html>\n<html lang=\"de\">\n<head>\n  <meta charset=\"utf-8\">\n  <title>Willkommen</title>\n  <link rel=\"stylesheet\" href=\"css/style.css\">\n</head>\n<body>\n  <h1>Hallo Welt</h1>\n  <script src=\"js/app.js\"></script>\n</body>\n</html>\n",
		"css/style.css": "body {\n  font-family: system-ui, sans-serif;\n  margin: 2rem;\n}\n",
		"js/app.js":     "console.log('OpenNexus')\n",
		"config.php":    "<?php\nreturn ['debug' => false];\n",
		"README.md":     "# Projekt\n\nDiese Dateien liegen in der Entwicklungs-Sandbox von nexusd.\n",
	}
	for name, content := range seed {
		p := filepath.Join(root, filepath.FromSlash(name))
		if err := os.MkdirAll(filepath.Dir(p), 0o750); err != nil {
			return err
		}
		if err := os.WriteFile(p, []byte(content), 0o640); err != nil {
			return err
		}
	}
	return nil
}

// resolve maps a validated path onto the sandbox; system paths are denied.
func resolve(root, p string) (string, error) {
	if err := ops.ValidFilePath(p); err != nil {
		return "", err
	}
	if ops.DeniedFilePath(p) {
		return "", ops.Errorf(ops.CodeFilesPathDenied, "path is not reachable")
	}
	if p == "/" {
		return root, nil
	}
	return filepath.Join(root, filepath.FromSlash(p[1:])), nil
}

func notFound(p string) error { return ops.Errorf(ops.CodeFilesNotFound, "'%s' not found", p) }

func mtimeOf(fi os.FileInfo) string { return fi.ModTime().UTC().Format(time.RFC3339Nano) }

func typeOf(fi os.FileInfo) string {
	switch {
	case fi.IsDir():
		return "dir"
	case fi.Mode()&os.ModeSymlink != 0:
		return "symlink"
	}
	return "file"
}

func modeOf(fi os.FileInfo) string { return fmt.Sprintf("%04o", fi.Mode().Perm()) }

func (b *Backend) lstat(abs, p string) (os.FileInfo, error) {
	fi, err := os.Lstat(abs)
	if errors.Is(err, fs.ErrNotExist) {
		return nil, notFound(p)
	}
	if err != nil {
		return nil, ops.Errorf(ops.CodeBackend, "%v", err)
	}
	return fi, nil
}

// FilesList lists a directory (directories first, then by name).
func (b *Backend) FilesList(_ context.Context, a ops.FilesListArgs) (ops.FilesListResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	root, err := b.filesRoot(a.FilesBase)
	if err != nil {
		return ops.FilesListResult{}, err
	}
	abs, err := resolve(root, a.Path)
	if err != nil {
		return ops.FilesListResult{}, err
	}
	fi, err := b.lstat(abs, a.Path)
	if err != nil {
		return ops.FilesListResult{}, err
	}
	if !fi.IsDir() {
		return ops.FilesListResult{}, ops.Errorf(ops.CodeArgsInvalid, "'%s' is not a directory", a.Path)
	}
	items, err := os.ReadDir(abs)
	if err != nil {
		return ops.FilesListResult{}, ops.Errorf(ops.CodeBackend, "%v", err)
	}
	entries := []ops.FileEntry{}
	for _, it := range items {
		if a.Path == "/" && (it.Name() == ".nexus" || it.Name() == ".releases") {
			continue
		}
		info, err := it.Info()
		if err != nil {
			continue
		}
		entries = append(entries, ops.FileEntry{Name: it.Name(), Type: typeOf(info), Size: info.Size(), Mtime: mtimeOf(info), Mode: modeOf(info), Owner: fileOwner})
	}
	sort.SliceStable(entries, func(i, j int) bool {
		if (entries[i].Type == "dir") != (entries[j].Type == "dir") {
			return entries[i].Type == "dir"
		}
		return entries[i].Name < entries[j].Name
	})
	res := ops.FilesListResult{Entries: entries}
	if len(entries) > a.Limit {
		res.Entries, res.Truncated = entries[:a.Limit], true
	}
	return res, nil
}

// FilesStat describes one path.
func (b *Backend) FilesStat(_ context.Context, a ops.FilesPathArgs) (ops.FilesStatResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	root, err := b.filesRoot(a.FilesBase)
	if err != nil {
		return ops.FilesStatResult{}, err
	}
	abs, err := resolve(root, a.Path)
	if err != nil {
		return ops.FilesStatResult{}, err
	}
	fi, err := b.lstat(abs, a.Path)
	if err != nil {
		return ops.FilesStatResult{}, err
	}
	return ops.FilesStatResult{Type: typeOf(fi), Size: fi.Size(), Mtime: mtimeOf(fi), Mode: modeOf(fi), Owner: fileOwner}, nil
}

// FilesRead reads a text file; binary or too large files answer content: null.
func (b *Backend) FilesRead(_ context.Context, a ops.FilesReadArgs) (ops.FilesReadResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	root, err := b.filesRoot(a.FilesBase)
	if err != nil {
		return ops.FilesReadResult{}, err
	}
	abs, err := resolve(root, a.Path)
	if err != nil {
		return ops.FilesReadResult{}, err
	}
	fi, err := b.lstat(abs, a.Path)
	if err != nil {
		return ops.FilesReadResult{}, err
	}
	if fi.IsDir() {
		return ops.FilesReadResult{}, ops.Errorf(ops.CodeArgsInvalid, "'%s' is a directory", a.Path)
	}
	res := ops.FilesReadResult{Size: fi.Size(), Mtime: mtimeOf(fi)}
	if fi.Size() > int64(a.MaxBytes) {
		return res, nil
	}
	data, err := os.ReadFile(abs)
	if err != nil {
		return res, ops.Errorf(ops.CodeBackend, "%v", err)
	}
	if !utf8.Valid(data) || strings.IndexByte(string(data), 0) >= 0 {
		res.Binary = true
		return res, nil
	}
	s := string(data)
	res.Content = &s
	return res, nil
}

// FilesWrite writes a file atomically; expectedMtime guards against concurrent changes.
func (b *Backend) FilesWrite(_ context.Context, a ops.FilesWriteArgs) (ops.FilesWriteResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	root, err := b.filesRoot(a.FilesBase)
	if err != nil {
		return ops.FilesWriteResult{}, err
	}
	abs, err := resolve(root, a.Path)
	if err != nil {
		return ops.FilesWriteResult{}, err
	}
	if fi, err := os.Lstat(abs); err == nil {
		if fi.IsDir() {
			return ops.FilesWriteResult{}, ops.Errorf(ops.CodeFilesExists, "'%s' is a directory", a.Path)
		}
		if a.ExpectedMtime != nil {
			want, perr := time.Parse(time.RFC3339Nano, *a.ExpectedMtime)
			if perr != nil || !want.Equal(fi.ModTime()) {
				e := ops.Errorf(ops.CodeFilesConflict, "the file changed since it was read")
				e.Params = map[string]any{"mtime": mtimeOf(fi)}
				return ops.FilesWriteResult{}, e
			}
		} else if !a.Overwrite {
			return ops.FilesWriteResult{}, ops.Errorf(ops.CodeFilesExists, "'%s' already exists", a.Path)
		}
	} else if a.ExpectedMtime != nil {
		return ops.FilesWriteResult{}, notFound(a.Path)
	}
	if pi, err := os.Stat(filepath.Dir(abs)); err != nil || !pi.IsDir() {
		return ops.FilesWriteResult{}, notFound(path.Dir(a.Path))
	}
	mode := os.FileMode(0o640)
	if a.Mode != "" {
		mode = parseMode(a.Mode)
	}
	if err := fsutil.WriteAtomic(abs, []byte(a.Content), mode); err != nil {
		return ops.FilesWriteResult{}, ops.Errorf(ops.CodeBackend, "%v", err)
	}
	fi, err := os.Stat(abs)
	if err != nil {
		return ops.FilesWriteResult{}, ops.Errorf(ops.CodeBackend, "%v", err)
	}
	return ops.FilesWriteResult{Mtime: mtimeOf(fi), Size: fi.Size()}, nil
}

func parseMode(m string) os.FileMode {
	var v uint32
	for _, c := range m {
		v = v<<3 | uint32(c-'0')
	}
	return os.FileMode(v & 0o777)
}

// FilesMkdir creates a directory.
func (b *Backend) FilesMkdir(_ context.Context, a ops.FilesMkdirArgs) (ops.Empty, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	root, err := b.filesRoot(a.FilesBase)
	if err != nil {
		return ops.Empty{}, err
	}
	abs, err := resolve(root, a.Path)
	if err != nil {
		return ops.Empty{}, err
	}
	if _, err := os.Lstat(abs); err == nil {
		return ops.Empty{}, ops.Errorf(ops.CodeFilesExists, "'%s' already exists", a.Path)
	}
	if a.Parents {
		err = os.MkdirAll(abs, 0o750)
	} else if pi, serr := os.Stat(filepath.Dir(abs)); serr != nil || !pi.IsDir() {
		return ops.Empty{}, notFound(path.Dir(a.Path))
	} else {
		err = os.Mkdir(abs, 0o750)
	}
	if err != nil {
		return ops.Empty{}, ops.Errorf(ops.CodeBackend, "%v", err)
	}
	return ops.Empty{}, nil
}

func treeSize(abs string) (n int, bytes int64) {
	_ = filepath.WalkDir(abs, func(_ string, d fs.DirEntry, err error) error {
		if err != nil {
			return nil
		}
		n++
		if info, ierr := d.Info(); ierr == nil && !d.IsDir() {
			bytes += info.Size()
		}
		return nil
	})
	return n, bytes
}

// FilesDelete deletes files and (recursively) directories; the root never.
func (b *Backend) FilesDelete(_ context.Context, a ops.FilesDeleteArgs) (ops.FilesDeletedResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	root, err := b.filesRoot(a.FilesBase)
	if err != nil {
		return ops.FilesDeletedResult{}, err
	}
	var res ops.FilesDeletedResult
	for _, p := range a.Paths {
		if p == "/" {
			return res, ops.Errorf(ops.CodeFilesPathDenied, "cannot delete the root")
		}
		abs, err := resolve(root, p)
		if err != nil {
			return res, err
		}
		fi, err := b.lstat(abs, p)
		if err != nil {
			return res, err
		}
		if fi.IsDir() && !a.Recursive {
			return res, ops.Errorf(ops.CodeArgsInvalid, "'%s' is a directory (recursive required)", p)
		}
		n, size := treeSize(abs)
		if err := os.RemoveAll(abs); err != nil {
			return res, ops.Errorf(ops.CodeBackend, "%v", err)
		}
		res.Deleted += n
		res.Bytes += size
	}
	return res, nil
}

// target of a move/copy: into an existing directory or the exact name.
func destination(abs string, src string) string {
	if fi, err := os.Stat(abs); err == nil && fi.IsDir() {
		return filepath.Join(abs, filepath.Base(src))
	}
	return abs
}

// FilesMove moves or renames.
func (b *Backend) FilesMove(_ context.Context, a ops.FilesMoveArgs) (ops.FilesMovedResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	root, err := b.filesRoot(a.FilesBase)
	if err != nil {
		return ops.FilesMovedResult{}, err
	}
	to, err := resolve(root, a.To)
	if err != nil {
		return ops.FilesMovedResult{}, err
	}
	var res ops.FilesMovedResult
	for _, p := range a.From {
		if p == "/" {
			return res, ops.Errorf(ops.CodeFilesPathDenied, "cannot move the root")
		}
		src, err := resolve(root, p)
		if err != nil {
			return res, err
		}
		if _, err := b.lstat(src, p); err != nil {
			return res, err
		}
		dst := to
		if len(a.From) > 1 {
			dst = filepath.Join(to, filepath.Base(src))
		} else {
			dst = destination(to, src)
		}
		if dst == src || strings.HasPrefix(dst, src+string(filepath.Separator)) {
			return res, ops.Errorf(ops.CodeArgsInvalid, "cannot move '%s' into itself", p)
		}
		if _, err := os.Lstat(dst); err == nil {
			if !a.Overwrite {
				return res, ops.Errorf(ops.CodeFilesExists, "'%s' already exists", a.To)
			}
			if err := os.RemoveAll(dst); err != nil {
				return res, ops.Errorf(ops.CodeBackend, "%v", err)
			}
		}
		if pi, err := os.Stat(filepath.Dir(dst)); err != nil || !pi.IsDir() {
			return res, notFound(path.Dir(a.To))
		}
		if err := os.Rename(src, dst); err != nil {
			return res, ops.Errorf(ops.CodeBackend, "%v", err)
		}
		res.Moved++
	}
	return res, nil
}

func copyTree(src, dst string, recursive bool) (n int, bytes int64, err error) {
	fi, err := os.Lstat(src)
	if err != nil {
		return 0, 0, err
	}
	switch {
	case fi.Mode()&os.ModeSymlink != 0:
		return 0, 0, nil
	case fi.IsDir():
		if !recursive {
			return 0, 0, ops.Errorf(ops.CodeArgsInvalid, "directory needs recursive")
		}
		if err := os.MkdirAll(dst, 0o750); err != nil {
			return 0, 0, err
		}
		items, err := os.ReadDir(src)
		if err != nil {
			return 0, 0, err
		}
		for _, it := range items {
			c, bt, err := copyTree(filepath.Join(src, it.Name()), filepath.Join(dst, it.Name()), recursive)
			if err != nil {
				return n, bytes, err
			}
			n, bytes = n+c, bytes+bt
		}
		return n + 1, bytes, nil
	}
	data, err := os.ReadFile(src)
	if err != nil {
		return 0, 0, err
	}
	if err := os.WriteFile(dst, data, fi.Mode().Perm()); err != nil {
		return 0, 0, err
	}
	return 1, int64(len(data)), nil
}

// FilesCopy copies files and directories.
func (b *Backend) FilesCopy(_ context.Context, a ops.FilesCopyArgs) (ops.FilesCopiedResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	root, err := b.filesRoot(a.FilesBase)
	if err != nil {
		return ops.FilesCopiedResult{}, err
	}
	to, err := resolve(root, a.To)
	if err != nil {
		return ops.FilesCopiedResult{}, err
	}
	var res ops.FilesCopiedResult
	for _, p := range a.From {
		src, err := resolve(root, p)
		if err != nil {
			return res, err
		}
		if _, err := b.lstat(src, p); err != nil {
			return res, err
		}
		dst := to
		if len(a.From) > 1 {
			dst = filepath.Join(to, filepath.Base(src))
		} else {
			dst = destination(to, src)
		}
		if dst == src || strings.HasPrefix(dst, src+string(filepath.Separator)) {
			return res, ops.Errorf(ops.CodeArgsInvalid, "cannot copy '%s' into itself", p)
		}
		if _, err := os.Lstat(dst); err == nil {
			if !a.Overwrite {
				return res, ops.Errorf(ops.CodeFilesExists, "'%s' already exists", a.To)
			}
			if err := os.RemoveAll(dst); err != nil {
				return res, ops.Errorf(ops.CodeBackend, "%v", err)
			}
		}
		n, bytes, err := copyTree(src, dst, a.Recursive)
		if err != nil {
			var oe *ops.Error
			if errors.As(err, &oe) {
				return res, oe
			}
			return res, ops.Errorf(ops.CodeBackend, "%v", err)
		}
		res.Copied += n
		res.Bytes += bytes
	}
	return res, nil
}

// FilesChmod changes the permission bits.
func (b *Backend) FilesChmod(_ context.Context, a ops.FilesChmodArgs) (ops.FilesChangedResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	root, err := b.filesRoot(a.FilesBase)
	if err != nil {
		return ops.FilesChangedResult{}, err
	}
	mode := parseMode(a.Mode)
	var res ops.FilesChangedResult
	for _, p := range a.Paths {
		abs, err := resolve(root, p)
		if err != nil {
			return res, err
		}
		fi, err := b.lstat(abs, p)
		if err != nil {
			return res, err
		}
		apply := func(target string) error {
			if err := os.Chmod(target, mode|0o400); err != nil {
				return err
			}
			res.Changed++
			return nil
		}
		if fi.IsDir() && a.Recursive {
			err = filepath.WalkDir(abs, func(q string, d fs.DirEntry, werr error) error {
				if werr != nil || d.Type()&os.ModeSymlink != 0 {
					return nil
				}
				if d.IsDir() {
					return os.Chmod(q, mode|0o700)
				}
				return apply(q)
			})
		} else if fi.Mode()&os.ModeSymlink == 0 {
			if fi.IsDir() {
				err = os.Chmod(abs, mode|0o700)
				res.Changed++
			} else {
				err = apply(abs)
			}
		}
		if err != nil {
			return res, ops.Errorf(ops.CodeBackend, "%v", err)
		}
	}
	return res, nil
}

func unsafeArchive(format string, a ...any) error {
	return ops.Errorf(ops.CodeFilesArchiveUnsafe, format, a...)
}

// inside reports whether name (an archive entry) stays within target.
func inside(target, name string) (string, error) {
	clean := path.Clean("/" + strings.ReplaceAll(name, "\\", "/"))
	if strings.HasPrefix(name, "/") || strings.ContainsRune(name, 0) {
		return "", unsafeArchive("entry '%s' leaves the target", name)
	}
	for _, seg := range strings.Split(strings.ReplaceAll(name, "\\", "/"), "/") {
		if seg == ".." {
			return "", unsafeArchive("entry '%s' leaves the target", name)
		}
	}
	abs := filepath.Join(target, filepath.FromSlash(clean[1:]))
	if abs != target && !strings.HasPrefix(abs, target+string(filepath.Separator)) {
		return "", unsafeArchive("entry '%s' leaves the target", name)
	}
	return abs, nil
}

type extractor struct {
	target string
	limits ops.ArchiveLimits
	files  int
	bytes  int64
}

func (x *extractor) dir(name string) error {
	abs, err := inside(x.target, name)
	if err != nil {
		return err
	}
	return os.MkdirAll(abs, 0o750)
}

func (x *extractor) file(name string, r io.Reader, mode os.FileMode) error {
	abs, err := inside(x.target, name)
	if err != nil {
		return err
	}
	x.files++
	if x.files > x.limits.MaxFiles {
		return unsafeArchive("too many files")
	}
	if err := os.MkdirAll(filepath.Dir(abs), 0o750); err != nil {
		return err
	}
	f, err := os.OpenFile(abs, os.O_WRONLY|os.O_CREATE|os.O_TRUNC, (mode&0o777)|0o600)
	if err != nil {
		return err
	}
	defer f.Close()
	n, err := io.Copy(f, io.LimitReader(r, x.limits.MaxBytes-x.bytes+1))
	x.bytes += n
	if x.bytes > x.limits.MaxBytes {
		return unsafeArchive("archive too large when extracted")
	}
	return err
}

// FilesExtract extracts zip, tar and tar.gz archives with Zip-Slip and size checks.
func (b *Backend) FilesExtract(_ context.Context, a ops.FilesExtractArgs) (ops.FilesExtractedResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	root, err := b.filesRoot(a.FilesBase)
	if err != nil {
		return ops.FilesExtractedResult{}, err
	}
	arc, err := resolve(root, a.Archive)
	if err != nil {
		return ops.FilesExtractedResult{}, err
	}
	target, err := resolve(root, a.Target)
	if err != nil {
		return ops.FilesExtractedResult{}, err
	}
	if _, err := b.lstat(arc, a.Archive); err != nil {
		return ops.FilesExtractedResult{}, err
	}
	if err := os.MkdirAll(target, 0o750); err != nil {
		return ops.FilesExtractedResult{}, ops.Errorf(ops.CodeBackend, "%v", err)
	}
	x := &extractor{target: target, limits: a.Limits}
	f, err := os.Open(arc)
	if err != nil {
		return ops.FilesExtractedResult{}, ops.Errorf(ops.CodeBackend, "%v", err)
	}
	defer f.Close()
	switch a.Format {
	case "zip":
		fi, _ := f.Stat()
		zr, zerr := zip.NewReader(f, fi.Size())
		if zerr != nil {
			return ops.FilesExtractedResult{}, unsafeArchive("not a zip archive")
		}
		for _, e := range zr.File {
			if e.Mode()&os.ModeSymlink != 0 {
				err = unsafeArchive("symlink '%s' in archive", e.Name)
			} else if e.FileInfo().IsDir() {
				err = x.dir(e.Name)
			} else {
				var rc io.ReadCloser
				if rc, err = e.Open(); err == nil {
					err = x.file(e.Name, rc, e.Mode())
					rc.Close()
				}
			}
			if err != nil {
				break
			}
		}
	default:
		var r io.Reader = f
		if a.Format == "tar.gz" {
			gz, gerr := gzip.NewReader(f)
			if gerr != nil {
				return ops.FilesExtractedResult{}, unsafeArchive("not a gzip archive")
			}
			defer gz.Close()
			r = gz
		}
		tr := tar.NewReader(r)
		for {
			h, terr := tr.Next()
			if terr == io.EOF {
				break
			}
			if terr != nil {
				err = unsafeArchive("not a tar archive")
				break
			}
			switch h.Typeflag {
			case tar.TypeDir:
				err = x.dir(h.Name)
			case tar.TypeReg:
				err = x.file(h.Name, tr, os.FileMode(h.Mode))
			default:
				err = unsafeArchive("entry '%s' has an unsupported type", h.Name)
			}
			if err != nil {
				break
			}
		}
	}
	if err != nil {
		var oe *ops.Error
		if errors.As(err, &oe) {
			return ops.FilesExtractedResult{}, oe
		}
		return ops.FilesExtractedResult{}, ops.Errorf(ops.CodeBackend, "%v", err)
	}
	return ops.FilesExtractedResult{Files: x.files, Bytes: x.bytes}, nil
}

// FilesCompress packs paths into a zip or tar.gz archive.
func (b *Backend) FilesCompress(_ context.Context, a ops.FilesCompressArgs) (ops.FilesCompressedResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	root, err := b.filesRoot(a.FilesBase)
	if err != nil {
		return ops.FilesCompressedResult{}, err
	}
	target, err := resolve(root, a.Target)
	if err != nil {
		return ops.FilesCompressedResult{}, err
	}
	if _, err := os.Lstat(target); err == nil {
		return ops.FilesCompressedResult{}, ops.Errorf(ops.CodeFilesExists, "'%s' already exists", a.Target)
	}
	out, err := os.Create(target)
	if err != nil {
		return ops.FilesCompressedResult{}, notFound(path.Dir(a.Target))
	}
	var zw *zip.Writer
	var tw *tar.Writer
	var gz *gzip.Writer
	if a.Format == "zip" {
		zw = zip.NewWriter(out)
	} else {
		gz = gzip.NewWriter(out)
		tw = tar.NewWriter(gz)
	}
	add := func(abs, name string, fi os.FileInfo) error {
		if abs == target || fi.Mode()&os.ModeSymlink != 0 {
			return nil
		}
		if fi.IsDir() {
			name += "/"
		}
		if zw != nil {
			h, err := zip.FileInfoHeader(fi)
			if err != nil {
				return err
			}
			h.Name, h.Method = name, zip.Deflate
			w, err := zw.CreateHeader(h)
			if err != nil || fi.IsDir() {
				return err
			}
			data, err := os.ReadFile(abs)
			if err != nil {
				return err
			}
			_, err = w.Write(data)
			return err
		}
		h, err := tar.FileInfoHeader(fi, "")
		if err != nil {
			return err
		}
		h.Name = name
		if err := tw.WriteHeader(h); err != nil || fi.IsDir() {
			return err
		}
		data, err := os.ReadFile(abs)
		if err != nil {
			return err
		}
		_, err = tw.Write(data)
		return err
	}
	for _, p := range a.Paths {
		abs, rerr := resolve(root, p)
		if rerr != nil {
			err = rerr
			break
		}
		base := filepath.Dir(abs)
		if p == "/" {
			base = abs
		}
		err = filepath.WalkDir(abs, func(q string, d fs.DirEntry, werr error) error {
			if werr != nil {
				return werr
			}
			info, ierr := d.Info()
			if ierr != nil {
				return ierr
			}
			rel, _ := filepath.Rel(base, q)
			if rel == "." {
				return nil
			}
			return add(q, filepath.ToSlash(rel), info)
		})
		if err != nil {
			break
		}
	}
	if zw != nil {
		if cerr := zw.Close(); err == nil {
			err = cerr
		}
	} else {
		if cerr := tw.Close(); err == nil {
			err = cerr
		}
		if cerr := gz.Close(); err == nil {
			err = cerr
		}
	}
	if cerr := out.Close(); err == nil {
		err = cerr
	}
	if err != nil {
		_ = os.Remove(target)
		var oe *ops.Error
		if errors.As(err, &oe) {
			return ops.FilesCompressedResult{}, oe
		}
		return ops.FilesCompressedResult{}, ops.Errorf(ops.CodeBackend, "%v", err)
	}
	fi, _ := os.Stat(target)
	return ops.FilesCompressedResult{Bytes: fi.Size()}, nil
}
