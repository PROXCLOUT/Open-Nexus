package incus

import (
	"context"
	"fmt"
	"net/url"
	"path"
	"sort"
	"strconv"
	"strings"
	"time"
	"unicode/utf8"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// File manager (files.*, contract "Dateien"). Everything is confined to the
// root of the service (website: /srv/project/www, app: its current release;
// service null: the environment root /srv/project):
//
//   - paths are validated by the op schema (relative to the root, no "..",
//     no control or shell characters) and screened against denied system
//     paths (/.nexus, /.releases, .git/config);
//   - before every access the path is resolved INSIDE the cell with
//     `realpath -m` (fixed argv) and the resolved path must still be the
//     resolved root or below it (files.path_invalid otherwise). Operations on a
//     link itself (stat, delete, move, copy source) resolve only the parent
//     directory. The check is not atomic with the access (a process in the cell
//     could swap a path in between; the contract asks for RESOLVE_BENEATH
//     semantics, which the Incus file API cannot give): the cell is the
//     security boundary, the confinement keeps honest users and the web UI
//     inside the project. The deny list is applied to the resolved path as
//     well as to the requested one (B-23). A process of the customer can at
//     worst make nexusd read or write, as root of ITS OWN cell, a file inside
//     that cell; there is no path to the host;
//   - changing operations run as the unprivileged user `project` (uid 1000);
//     files.write stores through the Incus file API with that uid, into a
//     temporary file next to the target followed by an atomic rename;
//   - archives are listed before extraction: absolute names, "..", backslashes,
//     members that are not plain files or directories (links, devices) and
//     listings beyond the limits (files, total bytes) are refused with
//     files.archive_unsafe before anything is written;
//   - snapshots before saving are the control plane's job (contract); nexusd
//     adds none.
//
// Not implemented: files.download.prepare (ticket download route).
// Only the Incus file API and exec with fixed argv are used; no shell.

const maxListHard = 5000

func (b *Backend) filesRoot(ctx context.Context, base ops.FilesBase) (string, error) {
	in, err := b.runningCell(ctx, base.Cell)
	if err != nil {
		return "", err
	}
	if err := b.ensureBase(ctx, base.Cell); err != nil {
		return "", err
	}
	root := projectRoot
	if base.Service != nil {
		m, ok := b.meta(in, *base.Service)
		if !ok {
			return "", ops.Errorf(ops.CodeServiceNotFound, "service '%s' not found in cell '%s'", *base.Service, base.Cell)
		}
		if m.Image != nil || m.Stack != nil { // a container service has no files in the cell (ADR-0028: no filesRoot for services)
			return "", ops.Errorf(ops.CodeOpInvalid, "service '%s' is a container service: it has no files in the cell", *base.Service)
		}
		switch {
		case m.Kind == "website":
			root = projectRoot + "/www"
		case m.StackApp || m.Runtime == "node" && !b.test(ctx, base.Cell, "-d", projectRoot+"/.releases/"+*base.Service):
			// the node app of a store template stack runs from the project directory (source.stack, no releases);
			// apps deployed before the flag existed are recognised by the missing releases directory
		default:
			root = projectRoot + "/.releases/" + *base.Service + "/current"
		}
	}
	return b.realpath(ctx, base.Cell, root)
}

// resolve returns the absolute, symlink-resolved path of rel below root.
// followLast=false resolves only the parent (operations on the link itself).
func (b *Backend) resolve(ctx context.Context, cell, root, rel string, followLast bool) (string, error) {
	if ops.DeniedFilePath(rel) {
		return "", ops.Errorf(ops.CodeFilesPathDenied, "path is not accessible")
	}
	abs := root
	if rel != "/" {
		abs += rel
	}
	if !followLast && rel != "/" {
		dir, err := b.realpath(ctx, cell, path.Dir(abs))
		if err != nil {
			return "", err
		}
		res := dir + "/" + path.Base(abs)
		return res, confined(root, res, dir+"/x")
	}
	res, err := b.realpath(ctx, cell, abs)
	if err != nil {
		return "", err
	}
	return res, confined(root, res, res)
}

// confined checks the RESOLVED path: it must lie below root (probe) and the
// deny list applies to where the path really points, not to the name that
// was asked for (a link "x -> .git/config" must not open the file, B-23).
func confined(root, resolved, probe string) error {
	if err := within(root, probe); err != nil {
		return err
	}
	rel := strings.TrimPrefix(resolved, root)
	if rel == "" {
		rel = "/"
	}
	if ops.DeniedFilePath(rel) {
		return ops.Errorf(ops.CodeFilesPathDenied, "path is not accessible")
	}
	return nil
}

func within(root, p string) error {
	if p == root || strings.HasPrefix(p, root+"/") {
		return nil
	}
	return ops.Errorf(ops.CodeFilesPathInvalid, "path leaves the root")
}

func (b *Backend) realpath(ctx context.Context, cell, p string) (string, error) {
	r, err := b.run(ctx, cell, []string{"/usr/bin/realpath", "-m", "--", p}, execOpts{})
	if err != nil {
		return "", err
	}
	out := strings.TrimSpace(string(r.Stdout))
	if !strings.HasPrefix(out, "/") {
		return "", ops.Errorf(ops.CodeBackend, "realpath returned %q", out)
	}
	return out, nil
}

type rawEntry struct {
	typ, name, mode, owner, link string
	size                         int64
	mtime                        time.Time
	uid, gid                     int
}

const findFormat = "%y\\t%s\\t%m\\t%T@\\t%u:%g\\t%U\\t%G\\t%l\\t%f\\0"

func parseEntry(rec string) (rawEntry, bool) {
	f := strings.SplitN(rec, "\t", 9) // the name is last and may contain tabs
	if len(f) != 9 {
		return rawEntry{}, false
	}
	e := rawEntry{typ: f[0], mode: "0" + f[2], owner: f[4], link: f[7], name: f[8]}
	e.size, _ = strconv.ParseInt(f[1], 10, 64)
	secs, frac, _ := strings.Cut(f[3], ".")
	s, _ := strconv.ParseInt(secs, 10, 64)
	ns, _ := strconv.ParseInt((frac + "000000000")[:9], 10, 64)
	e.mtime = time.Unix(s, ns).UTC()
	e.uid, _ = strconv.Atoi(f[5])
	e.gid, _ = strconv.Atoi(f[6])
	return e, true
}

// find lists the entries of a directory (depth 1) or describes abs (depth 0).
func (b *Backend) find(ctx context.Context, cell, abs string, depth int) ([]rawEntry, error) {
	argv := []string{"/usr/bin/find", abs, "-mindepth", strconv.Itoa(depth), "-maxdepth", strconv.Itoa(depth), "-printf", findFormat}
	r, err := b.exec(ctx, cell, argv, execOpts{})
	if err != nil {
		return nil, err
	}
	var out []rawEntry
	for _, rec := range strings.Split(string(r.Stdout), "\x00") {
		if e, ok := parseEntry(rec); ok {
			out = append(out, e)
		}
	}
	return out, nil
}

func (b *Backend) statOne(ctx context.Context, cell, abs string) (rawEntry, bool, error) {
	es, err := b.find(ctx, cell, abs, 0)
	if err != nil || len(es) == 0 {
		return rawEntry{}, false, err
	}
	return es[0], true, nil
}

func (e rawEntry) typeName() string {
	switch e.typ {
	case "f":
		return "file"
	case "d":
		return "dir"
	case "l":
		return "symlink"
	}
	return "file" // devices and sockets do not occur in project roots; reported as file
}

func (e rawEntry) entry() ops.FileEntry {
	fe := ops.FileEntry{Name: e.name, Type: e.typeName(), Size: e.size, Mtime: e.mtime.Format(time.RFC3339Nano), Mode: e.mode, Owner: e.owner}
	if e.typ == "l" {
		l := e.link
		fe.LinkTarget = &l
	}
	return fe
}

func notFound(rel string) error {
	return ops.Errorf(ops.CodeFilesNotFound, "'%s' does not exist", rel)
}

func (b *Backend) mustStat(ctx context.Context, cell, abs, rel string) (rawEntry, error) {
	e, ok, err := b.statOne(ctx, cell, abs)
	if err != nil {
		return e, err
	}
	if !ok {
		return e, notFound(rel)
	}
	return e, nil
}

// FilesList lists a directory.
func (b *Backend) FilesList(ctx context.Context, a ops.FilesListArgs) (ops.FilesListResult, error) {
	root, err := b.filesRoot(ctx, a.FilesBase)
	if err != nil {
		return ops.FilesListResult{}, err
	}
	abs, err := b.resolve(ctx, a.Cell, root, a.Path, true)
	if err != nil {
		return ops.FilesListResult{}, err
	}
	e, err := b.mustStat(ctx, a.Cell, abs, a.Path)
	if err != nil {
		return ops.FilesListResult{}, err
	}
	if e.typ != "d" {
		return ops.FilesListResult{}, ops.Errorf(ops.CodeFilesPathInvalid, "'%s' is not a directory", a.Path)
	}
	es, err := b.find(ctx, a.Cell, abs, 1)
	if err != nil {
		return ops.FilesListResult{}, err
	}
	sort.Slice(es, func(i, j int) bool { return es[i].name < es[j].name })
	res := ops.FilesListResult{Entries: []ops.FileEntry{}}
	limit := min(a.Limit, maxListHard)
	for _, x := range es {
		if ops.DeniedFilePath(joinRel(a.Path, x.name)) {
			continue // hidden system paths do not show up at all
		}
		if len(res.Entries) == limit {
			res.Truncated = true
			break
		}
		res.Entries = append(res.Entries, x.entry())
	}
	return res, nil
}

func joinRel(dir, name string) string {
	if dir == "/" {
		return "/" + name
	}
	return dir + "/" + name
}

// FilesStat describes one path (a link is described itself, not its target).
func (b *Backend) FilesStat(ctx context.Context, a ops.FilesPathArgs) (ops.FilesStatResult, error) {
	root, err := b.filesRoot(ctx, a.FilesBase)
	if err != nil {
		return ops.FilesStatResult{}, err
	}
	abs, err := b.resolve(ctx, a.Cell, root, a.Path, false)
	if err != nil {
		return ops.FilesStatResult{}, err
	}
	e, err := b.mustStat(ctx, a.Cell, abs, a.Path)
	if err != nil {
		return ops.FilesStatResult{}, err
	}
	fe := e.entry()
	return ops.FilesStatResult{Type: fe.Type, Size: fe.Size, Mtime: fe.Mtime, Mode: fe.Mode, Owner: fe.Owner}, nil
}

// FilesRead returns a file as UTF-8 text; binary or too large files answer content null.
func (b *Backend) FilesRead(ctx context.Context, a ops.FilesReadArgs) (ops.FilesReadResult, error) {
	root, err := b.filesRoot(ctx, a.FilesBase)
	if err != nil {
		return ops.FilesReadResult{}, err
	}
	abs, err := b.resolve(ctx, a.Cell, root, a.Path, true)
	if err != nil {
		return ops.FilesReadResult{}, err
	}
	e, err := b.mustStat(ctx, a.Cell, abs, a.Path)
	if err != nil {
		return ops.FilesReadResult{}, err
	}
	if e.typ != "f" {
		return ops.FilesReadResult{}, ops.Errorf(ops.CodeFilesPathInvalid, "'%s' is not a regular file", a.Path)
	}
	res := ops.FilesReadResult{Size: e.size, Mtime: e.mtime.Format(time.RFC3339Nano)}
	if e.size > int64(a.MaxBytes) {
		return res, nil // too large: content null, binary false (the UI offers a download)
	}
	data, err := b.getRaw(ctx, "/1.0/instances/"+url.PathEscape(a.Cell)+"/files?path="+url.QueryEscape(abs), int64(a.MaxBytes))
	if err != nil {
		return ops.FilesReadResult{}, err
	}
	if !utf8.Valid(data) || strings.ContainsRune(string(data), 0) {
		res.Binary = true
		return res, nil
	}
	s := string(data)
	res.Content = &s
	return res, nil
}

// FilesWrite writes a file atomically (temporary file, then rename).
func (b *Backend) FilesWrite(ctx context.Context, a ops.FilesWriteArgs) (ops.FilesWriteResult, error) {
	root, err := b.filesRoot(ctx, a.FilesBase)
	if err != nil {
		return ops.FilesWriteResult{}, err
	}
	abs, err := b.resolve(ctx, a.Cell, root, a.Path, true)
	if err != nil {
		return ops.FilesWriteResult{}, err
	}
	if abs == root {
		return ops.FilesWriteResult{}, ops.Errorf(ops.CodeFilesPathDenied, "cannot write the root")
	}
	mode, uid, gid := "0644", projectUID, projectUID
	e, exists, err := b.statOne(ctx, a.Cell, abs)
	if err != nil {
		return ops.FilesWriteResult{}, err
	}
	if exists {
		if e.typ != "f" {
			return ops.FilesWriteResult{}, ops.Errorf(ops.CodeFilesPathInvalid, "'%s' is not a regular file", a.Path)
		}
		if a.ExpectedMtime != nil {
			want, perr := time.Parse(time.RFC3339Nano, *a.ExpectedMtime)
			if perr != nil || !want.Equal(e.mtime) {
				oe := ops.Errorf(ops.CodeFilesConflict, "the file changed since it was read")
				oe.Params = map[string]any{"mtime": e.mtime.Format(time.RFC3339Nano)}
				return ops.FilesWriteResult{}, oe
			}
		} else if !a.Overwrite {
			return ops.FilesWriteResult{}, ops.Errorf(ops.CodeFilesExists, "'%s' already exists", a.Path)
		}
		mode, uid, gid = e.mode, e.uid, e.gid
	} else if a.ExpectedMtime != nil {
		return ops.FilesWriteResult{}, notFound(a.Path)
	}
	if a.Mode != "" {
		mode = "0" + strings.TrimLeft(a.Mode, "0")
	}
	tmp := fmt.Sprintf("%s.nexus-tmp-%d", abs, time.Now().UnixNano())
	if err := b.putFile(ctx, a.Cell, tmp, []byte(a.Content), mode, uid, gid); err != nil {
		return ops.FilesWriteResult{}, mapNotFound(err, ops.CodeFilesNotFound, "parent directory does not exist")
	}
	if _, err := b.run(ctx, a.Cell, []string{"/usr/bin/mv", "-f", "-T", "--", tmp, abs}, asProject); err != nil {
		_, _ = b.exec(ctx, a.Cell, []string{"/usr/bin/rm", "-f", "--", tmp}, asProject)
		return ops.FilesWriteResult{}, err
	}
	n, _, err := b.statOne(ctx, a.Cell, abs)
	if err != nil {
		return ops.FilesWriteResult{}, err
	}
	return ops.FilesWriteResult{Mtime: n.mtime.Format(time.RFC3339Nano), Size: int64(len(a.Content))}, nil
}

// FilesMkdir creates a directory (parents: like mkdir -p).
func (b *Backend) FilesMkdir(ctx context.Context, a ops.FilesMkdirArgs) (ops.Empty, error) {
	root, err := b.filesRoot(ctx, a.FilesBase)
	if err != nil {
		return ops.Empty{}, err
	}
	abs, err := b.resolve(ctx, a.Cell, root, a.Path, true)
	if err != nil {
		return ops.Empty{}, err
	}
	argv := []string{"/usr/bin/mkdir", "--", abs}
	if a.Parents {
		argv = []string{"/usr/bin/mkdir", "-p", "--", abs}
	}
	_, err = b.run(ctx, a.Cell, argv, asProject)
	return ops.Empty{}, err
}

// du returns the byte size of a path (apparent size, recursive).
func (b *Backend) du(ctx context.Context, cell, abs string) int64 {
	r, err := b.exec(ctx, cell, []string{"/usr/bin/du", "-sb", "--", abs}, execOpts{})
	if err != nil || r.Code != 0 {
		return 0
	}
	n, _ := strconv.ParseInt(strings.Fields(string(r.Stdout) + " 0")[0], 10, 64)
	return n
}

// FilesDelete removes files, links and (recursive) directories. The root never.
func (b *Backend) FilesDelete(ctx context.Context, a ops.FilesDeleteArgs) (ops.FilesDeletedResult, error) {
	root, err := b.filesRoot(ctx, a.FilesBase)
	if err != nil {
		return ops.FilesDeletedResult{}, err
	}
	res := ops.FilesDeletedResult{}
	for _, rel := range a.Paths {
		if rel == "/" {
			return res, ops.Errorf(ops.CodeFilesPathDenied, "the root cannot be deleted")
		}
		abs, err := b.resolve(ctx, a.Cell, root, rel, false)
		if err != nil {
			return res, err
		}
		e, err := b.mustStat(ctx, a.Cell, abs, rel)
		if err != nil {
			return res, err
		}
		size := b.du(ctx, a.Cell, abs)
		argv := []string{"/usr/bin/rm", "--", abs}
		switch {
		case e.typ == "d" && a.Recursive:
			argv = []string{"/usr/bin/rm", "-rf", "--", abs}
		case e.typ == "d":
			argv = []string{"/usr/bin/rmdir", "--", abs}
		}
		if _, err := b.run(ctx, a.Cell, argv, asProject); err != nil {
			return res, err
		}
		res.Deleted++
		res.Bytes += size
	}
	return res, nil
}

// destFor resolves the destination of a move/copy: into an existing
// directory, or the exact name (single source only).
func (b *Backend) destFor(ctx context.Context, cell, root, to, from string, n int) (string, error) {
	abs, err := b.resolve(ctx, cell, root, to, false)
	if err != nil {
		return "", err
	}
	if e, ok, _ := b.statOne(ctx, cell, abs); ok && e.typ == "d" {
		return abs + "/" + path.Base(from), nil
	}
	if n > 1 {
		return "", ops.Errorf(ops.CodeFilesPathInvalid, "several sources need an existing target directory")
	}
	return abs, nil
}

func (b *Backend) transfer(ctx context.Context, base ops.FilesBase, from []string, to string, overwrite bool, verb func(src, dst string) []string) (n int, bytes int64, err error) {
	root, err := b.filesRoot(ctx, base)
	if err != nil {
		return 0, 0, err
	}
	for _, rel := range from {
		if rel == "/" {
			return n, bytes, ops.Errorf(ops.CodeFilesPathDenied, "the root cannot be moved or copied")
		}
		src, err := b.resolve(ctx, base.Cell, root, rel, false)
		if err != nil {
			return n, bytes, err
		}
		if _, err := b.mustStat(ctx, base.Cell, src, rel); err != nil {
			return n, bytes, err
		}
		dst, err := b.destFor(ctx, base.Cell, root, to, rel, len(from))
		if err != nil {
			return n, bytes, err
		}
		if err := within(root, dst); err != nil {
			return n, bytes, err
		}
		if strings.HasPrefix(dst, src+"/") || dst == src {
			return n, bytes, ops.Errorf(ops.CodeFilesPathInvalid, "cannot move or copy onto or into itself")
		}
		if _, ok, _ := b.statOne(ctx, base.Cell, dst); ok && !overwrite {
			return n, bytes, ops.Errorf(ops.CodeFilesExists, "'%s' already exists", to)
		}
		size := b.du(ctx, base.Cell, src)
		if _, err := b.run(ctx, base.Cell, verb(src, dst), asProject); err != nil {
			return n, bytes, err
		}
		n++
		bytes += size
	}
	return n, bytes, nil
}

// FilesMove moves or renames.
func (b *Backend) FilesMove(ctx context.Context, a ops.FilesMoveArgs) (ops.FilesMovedResult, error) {
	n, _, err := b.transfer(ctx, a.FilesBase, a.From, a.To, a.Overwrite, func(src, dst string) []string {
		return []string{"/usr/bin/mv", "-f", "-T", "--", src, dst}
	})
	return ops.FilesMovedResult{Moved: n}, err
}

// FilesCopy copies without following links; directories need recursive.
func (b *Backend) FilesCopy(ctx context.Context, a ops.FilesCopyArgs) (ops.FilesCopiedResult, error) {
	n, bytes, err := b.transfer(ctx, a.FilesBase, a.From, a.To, a.Overwrite, func(src, dst string) []string {
		if a.Recursive {
			return []string{"/usr/bin/cp", "-R", "-P", "-T", "--", src, dst}
		}
		return []string{"/usr/bin/cp", "-P", "-T", "--", src, dst}
	})
	return ops.FilesCopiedResult{Copied: n, Bytes: bytes}, err
}

// FilesChmod changes permission bits (no setuid/setgid/sticky: schema).
func (b *Backend) FilesChmod(ctx context.Context, a ops.FilesChmodArgs) (ops.FilesChangedResult, error) {
	root, err := b.filesRoot(ctx, a.FilesBase)
	if err != nil {
		return ops.FilesChangedResult{}, err
	}
	res := ops.FilesChangedResult{}
	mode := "0" + strings.TrimLeft(a.Mode, "0")
	for _, rel := range a.Paths {
		abs, err := b.resolve(ctx, a.Cell, root, rel, true)
		if err != nil {
			return res, err
		}
		if _, err := b.mustStat(ctx, a.Cell, abs, rel); err != nil {
			return res, err
		}
		argv := []string{"/usr/bin/chmod", mode, "--", abs}
		if a.Recursive {
			argv = []string{"/usr/bin/chmod", "-R", mode, "--", abs}
		}
		if _, err := b.run(ctx, a.Cell, argv, asProject); err != nil {
			return res, err
		}
		res.Changed++
	}
	return res, nil
}

// safeArchiveName rejects absolute names, ".." segments, backslashes, NULs.
func safeArchiveName(n string) bool {
	if n == "" || strings.HasPrefix(n, "/") || strings.ContainsAny(n, "\\\x00") {
		return false
	}
	for _, seg := range strings.Split(n, "/") {
		if seg == ".." {
			return false
		}
	}
	return true
}

func unsafeArchive(format string, a ...any) error {
	return ops.Errorf(ops.CodeFilesArchiveUnsafe, format, a...)
}

// FilesExtract extracts after listing the archive (see the package comment).
func (b *Backend) FilesExtract(ctx context.Context, a ops.FilesExtractArgs) (ops.FilesExtractedResult, error) {
	root, err := b.filesRoot(ctx, a.FilesBase)
	if err != nil {
		return ops.FilesExtractedResult{}, err
	}
	src, err := b.resolve(ctx, a.Cell, root, a.Archive, true)
	if err != nil {
		return ops.FilesExtractedResult{}, err
	}
	dst, err := b.resolve(ctx, a.Cell, root, a.Target, true)
	if err != nil {
		return ops.FilesExtractedResult{}, err
	}
	e, err := b.mustStat(ctx, a.Cell, src, a.Archive)
	if err != nil {
		return ops.FilesExtractedResult{}, err
	}
	if e.typ != "f" {
		return ops.FilesExtractedResult{}, ops.Errorf(ops.CodeFilesPathInvalid, "'%s' is not a regular file", a.Archive)
	}
	if t, err := b.mustStat(ctx, a.Cell, dst, a.Target); err != nil || t.typ != "d" {
		if err == nil {
			err = ops.Errorf(ops.CodeFilesPathInvalid, "target must be an existing directory")
		}
		return ops.FilesExtractedResult{}, err
	}
	var names, long, extract []string
	sizeField := 2 // tar -tv: perms owner size date time name
	switch a.Format {
	case "zip":
		names, long = []string{"/usr/bin/unzip", "-Z1", "--", src}, []string{"/usr/bin/unzip", "-Z", "--", src}
		extract = []string{"/usr/bin/unzip", "-q", "-n", "-d", dst, "--", src}
		sizeField = 3 // zipinfo: perms ver os size ...
	case "tar":
		names, long = []string{"/usr/bin/tar", "-tf", src}, []string{"/usr/bin/tar", "-tvf", src}
		extract = []string{"/usr/bin/tar", "-xf", src, "-C", dst, "--no-same-owner", "--no-same-permissions"}
	default:
		names, long = []string{"/usr/bin/tar", "-tzf", src}, []string{"/usr/bin/tar", "-tvzf", src}
		extract = []string{"/usr/bin/tar", "-xzf", src, "-C", dst, "--no-same-owner", "--no-same-permissions"}
	}
	r, err := b.run(ctx, a.Cell, names, asProject)
	if err != nil {
		return ops.FilesExtractedResult{}, err
	}
	count := 0
	for _, n := range strings.Split(strings.TrimSpace(string(r.Stdout)), "\n") {
		if n == "" {
			continue
		}
		if !safeArchiveName(n) {
			return ops.FilesExtractedResult{}, unsafeArchive("archive member with an unsafe name")
		}
		if count++; count > a.Limits.MaxFiles {
			return ops.FilesExtractedResult{}, unsafeArchive("more than %d members", a.Limits.MaxFiles)
		}
	}
	r, err = b.run(ctx, a.Cell, long, asProject)
	if err != nil {
		return ops.FilesExtractedResult{}, err
	}
	var total int64
	for _, l := range strings.Split(string(r.Stdout), "\n") {
		if l == "" {
			continue
		}
		if strings.ContainsAny(l[:1], "lhcbps") { // link, hardlink, device, fifo, socket
			return ops.FilesExtractedResult{}, unsafeArchive("archive contains links or special files")
		}
		if f := strings.Fields(l); (l[0] == '-') && len(f) > sizeField {
			n, _ := strconv.ParseInt(f[sizeField], 10, 64)
			total += n
		}
	}
	if total > a.Limits.MaxBytes {
		return ops.FilesExtractedResult{}, unsafeArchive("archive would extract to more than %d bytes", a.Limits.MaxBytes)
	}
	if _, err := b.run(ctx, a.Cell, extract, asProject); err != nil {
		return ops.FilesExtractedResult{}, err
	}
	return ops.FilesExtractedResult{Files: count, Bytes: total}, nil
}

// FilesCompress packs files and directories (relative to the root) into an archive.
func (b *Backend) FilesCompress(ctx context.Context, a ops.FilesCompressArgs) (ops.FilesCompressedResult, error) {
	root, err := b.filesRoot(ctx, a.FilesBase)
	if err != nil {
		return ops.FilesCompressedResult{}, err
	}
	dst, err := b.resolve(ctx, a.Cell, root, a.Target, false)
	if err != nil {
		return ops.FilesCompressedResult{}, err
	}
	if _, ok, err := b.statOne(ctx, a.Cell, dst); err != nil {
		return ops.FilesCompressedResult{}, err
	} else if ok {
		return ops.FilesCompressedResult{}, ops.Errorf(ops.CodeFilesExists, "'%s' already exists", a.Target)
	}
	var members []string
	for _, rel := range a.Paths {
		abs, err := b.resolve(ctx, a.Cell, root, rel, false)
		if err != nil {
			return ops.FilesCompressedResult{}, err
		}
		if _, err := b.mustStat(ctx, a.Cell, abs, rel); err != nil {
			return ops.FilesCompressedResult{}, err
		}
		if abs == dst || strings.HasPrefix(dst, abs+"/") {
			return ops.FilesCompressedResult{}, ops.Errorf(ops.CodeFilesPathInvalid, "the archive must not be inside what it packs")
		}
		members = append(members, "."+strings.TrimPrefix(abs, root)) // "./sub/file": never starts with "-"
	}
	argv := append([]string{"/usr/bin/zip", "-r", "-q", "-y", dst}, members...)
	if a.Format == "tar.gz" {
		argv = append([]string{"/usr/bin/tar", "-czf", dst, "-C", root, "--"}, members...)
	}
	if _, err := b.run(ctx, a.Cell, argv, execOpts{User: projectUID, Group: projectUID, Cwd: root}); err != nil {
		return ops.FilesCompressedResult{}, err
	}
	e, err := b.mustStat(ctx, a.Cell, dst, a.Target)
	if err != nil {
		return ops.FilesCompressedResult{}, err
	}
	return ops.FilesCompressedResult{Bytes: e.size}, nil
}
