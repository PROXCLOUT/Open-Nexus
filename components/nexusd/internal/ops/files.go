package ops

import (
	"regexp"
	"strings"
	"unicode/utf8"
)

// Dateimanager (contracts/nexusd-ops.md, "Dateien"). Not implemented from the
// contract: files.download.prepare (needs the ticket download route).

var (
	pathChars = regexp.MustCompile(`^/[A-Za-z0-9._ @%+=,~/-]*$`)
	modeRe    = regexp.MustCompile(`^0?[0-7]{3}$`)
)

// Limits of the file manager.
const (
	MaxFileContent  = 5 << 20
	MaxFileReadSize = 5 << 20
	MaxFilePaths    = 100
)

// ValidFilePath checks a path relative to the service root: absolute-looking
// ("/" is the root), normalised, at most 1024 characters, no "..", no
// control or shell characters.
func ValidFilePath(p string) error {
	if len(p) == 0 || len(p) > 1024 || !pathChars.MatchString(p) {
		return Errorf(CodeFilesPathInvalid, "invalid path")
	}
	if p == "/" {
		return nil
	}
	if strings.HasSuffix(p, "/") {
		return Errorf(CodeFilesPathInvalid, "path must not end with /")
	}
	for _, seg := range strings.Split(p[1:], "/") {
		if seg == "" || seg == "." || seg == ".." || seg != strings.TrimSpace(seg) {
			return Errorf(CodeFilesPathInvalid, "invalid path segment")
		}
	}
	return nil
}

// DeniedFilePath reports system paths that are never reachable (even inside
// the root): /.nexus/**, /.releases/** (nexusd's own release store), any
// .git/config.
func DeniedFilePath(p string) bool {
	segs := strings.Split(strings.Trim(p, "/"), "/")
	for i, s := range segs {
		if i == 0 && (s == ".nexus" || s == ".releases") {
			return true
		}
		if s == ".git" && i+1 < len(segs) && segs[i+1] == "config" {
			return true
		}
	}
	return false
}

// FilesBase addresses the root: a cell, and optionally a service whose
// root (web or app directory) is used; null = the environment root.
type FilesBase struct {
	Cell    string  `json:"cell"`
	Service *string `json:"service"`
}

// Validate checks cell and service.
func (b FilesBase) Validate() error {
	if err := ValidName(b.Cell); err != nil {
		return err
	}
	if b.Service != nil {
		return ValidService(*b.Service)
	}
	return nil
}

func validPaths(ps []string) error {
	if len(ps) < 1 || len(ps) > MaxFilePaths {
		return invalid("1-%d paths expected", MaxFilePaths)
	}
	for _, p := range ps {
		if err := ValidFilePath(p); err != nil {
			return err
		}
	}
	return nil
}

func validMode(m string) error {
	if !modeRe.MatchString(m) {
		return Errorf(CodeFilesModeInvalid, "mode must be octal like 0644 (no setuid/setgid/sticky)")
	}
	return nil
}

// FilesListArgs are the arguments of files.list.
type FilesListArgs struct {
	FilesBase
	Path  string `json:"path"`
	Limit int    `json:"limit"`
}

// Validate checks base, path and limit.
func (a FilesListArgs) Validate() error {
	if err := a.FilesBase.Validate(); err != nil {
		return err
	}
	if a.Limit < 1 || a.Limit > 1000 {
		return invalid("limit must be 1-1000")
	}
	return ValidFilePath(a.Path)
}

// FilesPathArgs address one path (files.stat).
type FilesPathArgs struct {
	FilesBase
	Path string `json:"path"`
}

// Validate checks base and path.
func (a FilesPathArgs) Validate() error {
	if err := a.FilesBase.Validate(); err != nil {
		return err
	}
	return ValidFilePath(a.Path)
}

// FilesReadArgs are the arguments of files.read.
type FilesReadArgs struct {
	FilesBase
	Path     string `json:"path"`
	MaxBytes int    `json:"maxBytes"`
}

// Validate checks base, path and limit.
func (a FilesReadArgs) Validate() error {
	if err := a.FilesBase.Validate(); err != nil {
		return err
	}
	if a.MaxBytes < 1 || a.MaxBytes > MaxFileReadSize {
		return invalid("maxBytes must be 1-%d", MaxFileReadSize)
	}
	return ValidFilePath(a.Path)
}

// FilesWriteArgs are the arguments of files.write.
type FilesWriteArgs struct {
	FilesBase
	Path          string  `json:"path"`
	Content       string  `json:"content"`
	ExpectedMtime *string `json:"expectedMtime"`
	Mode          string  `json:"mode"`
	Overwrite     bool    `json:"overwrite"`
}

// Validate checks base, path, size, UTF-8 and mode.
func (a FilesWriteArgs) Validate() error {
	if err := a.FilesBase.Validate(); err != nil {
		return err
	}
	if err := ValidFilePath(a.Path); err != nil {
		return err
	}
	if a.Path == "/" {
		return Errorf(CodeFilesPathDenied, "cannot write the root")
	}
	if len(a.Content) > MaxFileContent {
		return Errorf(CodeFilesTooLarge, "content larger than %d bytes", MaxFileContent)
	}
	if !utf8.ValidString(a.Content) {
		return invalid("content must be UTF-8")
	}
	if a.Mode != "" {
		return validMode(a.Mode)
	}
	return nil
}

// FilesMoveArgs are the arguments of files.move.
type FilesMoveArgs struct {
	FilesBase
	From      []string `json:"from"`
	To        string   `json:"to"`
	Overwrite bool     `json:"overwrite"`
}

// Validate checks base and paths.
func (a FilesMoveArgs) Validate() error {
	if err := a.FilesBase.Validate(); err != nil {
		return err
	}
	if err := validPaths(a.From); err != nil {
		return err
	}
	return ValidFilePath(a.To)
}

// FilesCopyArgs are the arguments of files.copy.
type FilesCopyArgs struct {
	FilesBase
	From      []string `json:"from"`
	To        string   `json:"to"`
	Overwrite bool     `json:"overwrite"`
	Recursive bool     `json:"recursive"`
}

// Validate checks base and paths.
func (a FilesCopyArgs) Validate() error {
	return FilesMoveArgs{a.FilesBase, a.From, a.To, a.Overwrite}.Validate()
}

// FilesDeleteArgs are the arguments of files.delete.
type FilesDeleteArgs struct {
	FilesBase
	Paths     []string `json:"paths"`
	Recursive bool     `json:"recursive"`
}

// Validate checks base and paths.
func (a FilesDeleteArgs) Validate() error {
	if err := a.FilesBase.Validate(); err != nil {
		return err
	}
	return validPaths(a.Paths)
}

// FilesMkdirArgs are the arguments of files.mkdir.
type FilesMkdirArgs struct {
	FilesBase
	Path    string `json:"path"`
	Parents bool   `json:"parents"`
}

// Validate checks base and path.
func (a FilesMkdirArgs) Validate() error { return FilesPathArgs{a.FilesBase, a.Path}.Validate() }

// FilesChmodArgs are the arguments of files.chmod.
type FilesChmodArgs struct {
	FilesBase
	Paths     []string `json:"paths"`
	Mode      string   `json:"mode"`
	Recursive bool     `json:"recursive"`
}

// Validate checks base, paths and mode.
func (a FilesChmodArgs) Validate() error {
	if err := a.FilesBase.Validate(); err != nil {
		return err
	}
	if err := validPaths(a.Paths); err != nil {
		return err
	}
	return validMode(a.Mode)
}

// ArchiveLimits bound an extraction (zip bombs).
type ArchiveLimits struct {
	MaxBytes int64 `json:"maxBytes"`
	MaxFiles int   `json:"maxFiles"`
}

// FilesExtractArgs are the arguments of files.extract.
type FilesExtractArgs struct {
	FilesBase
	Archive string        `json:"archive"`
	Target  string        `json:"target"`
	Format  string        `json:"format"` // zip | tar | tar.gz
	Limits  ArchiveLimits `json:"limits"`
}

// Validate checks base, paths, format and limits.
func (a FilesExtractArgs) Validate() error {
	if err := a.FilesBase.Validate(); err != nil {
		return err
	}
	if err := ValidFilePath(a.Archive); err != nil {
		return err
	}
	if err := ValidFilePath(a.Target); err != nil {
		return err
	}
	switch a.Format {
	case "zip", "tar", "tar.gz":
	default:
		return invalid("format must be zip, tar or tar.gz")
	}
	if a.Limits.MaxBytes < 1 || a.Limits.MaxBytes > 4<<30 || a.Limits.MaxFiles < 1 || a.Limits.MaxFiles > 1000000 {
		return invalid("limits out of range (maxBytes 1..4 GiB, maxFiles 1..1000000)")
	}
	return nil
}

// FilesCompressArgs are the arguments of files.compress.
type FilesCompressArgs struct {
	FilesBase
	Paths  []string `json:"paths"`
	Target string   `json:"target"`
	Format string   `json:"format"` // zip | tar.gz
}

// Validate checks base, paths and format.
func (a FilesCompressArgs) Validate() error {
	if err := a.FilesBase.Validate(); err != nil {
		return err
	}
	if err := validPaths(a.Paths); err != nil {
		return err
	}
	if a.Format != "zip" && a.Format != "tar.gz" {
		return invalid("format must be zip or tar.gz")
	}
	return ValidFilePath(a.Target)
}

// Results.

// FileEntry describes one file, directory or link.
type FileEntry struct {
	Name       string  `json:"name"`
	Type       string  `json:"type"` // file | dir | symlink
	Size       int64   `json:"size"`
	Mtime      string  `json:"mtime"`
	Mode       string  `json:"mode"`
	Owner      string  `json:"owner"`
	LinkTarget *string `json:"linkTarget"`
}

// FilesListResult is the result of files.list.
type FilesListResult struct {
	Entries   []FileEntry `json:"entries"`
	Truncated bool        `json:"truncated"`
}

// FilesStatResult is the result of files.stat.
type FilesStatResult struct {
	Type  string `json:"type"`
	Size  int64  `json:"size"`
	Mtime string `json:"mtime"`
	Mode  string `json:"mode"`
	Owner string `json:"owner"`
}

// FilesReadResult is the result of files.read.
type FilesReadResult struct {
	Content *string `json:"content"`
	Binary  bool    `json:"binary"`
	Size    int64   `json:"size"`
	Mtime   string  `json:"mtime"`
}

// FilesWriteResult is the result of files.write.
type FilesWriteResult struct {
	Mtime string `json:"mtime"`
	Size  int64  `json:"size"`
}

// FilesMovedResult is the result of files.move.
type FilesMovedResult struct {
	Moved int `json:"moved"`
}

// FilesCopiedResult is the result of files.copy.
type FilesCopiedResult struct {
	Copied int   `json:"copied"`
	Bytes  int64 `json:"bytes"`
}

// FilesDeletedResult is the result of files.delete.
type FilesDeletedResult struct {
	Deleted int   `json:"deleted"`
	Bytes   int64 `json:"bytes"`
}

// FilesChangedResult is the result of files.chmod.
type FilesChangedResult struct {
	Changed int `json:"changed"`
}

// FilesExtractedResult is the result of files.extract.
type FilesExtractedResult struct {
	Files int   `json:"files"`
	Bytes int64 `json:"bytes"`
}

// FilesCompressedResult is the result of files.compress.
type FilesCompressedResult struct {
	Bytes int64 `json:"bytes"`
}

func init() {
	cellRes := func(get func(any) string) func(any) (string, string) {
		return func(a any) (string, string) { return "cell", get(a) }
	}
	def[FilesListArgs]("files.list", Spec{Resource: cellRes(func(a any) string { return a.(FilesListArgs).Cell })})
	def[FilesPathArgs]("files.stat", Spec{Resource: cellRes(func(a any) string { return a.(FilesPathArgs).Cell })})
	def[FilesReadArgs]("files.read", Spec{Resource: cellRes(func(a any) string { return a.(FilesReadArgs).Cell })})
	def[FilesWriteArgs]("files.write", Spec{
		Resource: cellRes(func(a any) string { return a.(FilesWriteArgs).Cell }),
		Protect: func(a any) string {
			if w := a.(FilesWriteArgs); w.Overwrite {
				return w.Cell
			}
			return ""
		},
	})
	def[FilesMoveArgs]("files.move", Spec{
		Resource: cellRes(func(a any) string { return a.(FilesMoveArgs).Cell }),
		Protect: func(a any) string {
			if m := a.(FilesMoveArgs); m.Overwrite {
				return m.Cell
			}
			return ""
		},
	})
	def[FilesCopyArgs]("files.copy", Spec{
		Resource: cellRes(func(a any) string { return a.(FilesCopyArgs).Cell }),
		Protect: func(a any) string {
			if c := a.(FilesCopyArgs); c.Overwrite {
				return c.Cell
			}
			return ""
		},
	})
	def[FilesDeleteArgs]("files.delete", Spec{
		Resource:    cellRes(func(a any) string { return a.(FilesDeleteArgs).Cell }),
		Destructive: func(any) bool { return true },
		Protect:     func(a any) string { return a.(FilesDeleteArgs).Cell },
	})
	def[FilesMkdirArgs]("files.mkdir", Spec{Resource: cellRes(func(a any) string { return a.(FilesMkdirArgs).Cell })})
	def[FilesChmodArgs]("files.chmod", Spec{Resource: cellRes(func(a any) string { return a.(FilesChmodArgs).Cell })})
	def[FilesExtractArgs]("files.extract", Spec{ // may overwrite files of the target tree
		Resource: cellRes(func(a any) string { return a.(FilesExtractArgs).Cell }),
		Protect:  func(a any) string { return a.(FilesExtractArgs).Cell },
	})
	def[FilesCompressArgs]("files.compress", Spec{Resource: cellRes(func(a any) string { return a.(FilesCompressArgs).Cell })})
}
