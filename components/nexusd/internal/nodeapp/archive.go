// Package nodeapp holds the pure (no I/O, no process) logic of Node.js apps that come as an uploaded archive: the safety
// rules for ZIP / tar.gz listings, the start command detection and the validation of start commands. The Incus backend
// feeds it the listings that unzip / tar print inside the cell; nothing here runs a program.
package nodeapp

import (
	"errors"
	"fmt"
	"path"
	"regexp"
	"sort"
	"strconv"
	"strings"
)

// Limits bound an archive. Zero fields mean the defaults.
type Limits struct {
	MaxArchiveBytes  int64 // compressed size of the uploaded file
	MaxUnpackedBytes int64 // sum of the declared sizes of all members
	MaxEntries       int
}

// Defaults and hard ceilings (the caller may ask for less or more than the default, never more than the ceiling).
const (
	DefaultArchiveBytes  = 200 << 20
	DefaultUnpackedBytes = 1 << 30
	DefaultEntries       = 20000
	CeilArchiveBytes     = 1 << 30
	CeilUnpackedBytes    = 4 << 30
	CeilEntries          = 100000
	// a ratio above this with an unpacked size above bombFloor is a decompression bomb
	maxRatio  = 200
	bombFloor = 64 << 20
)

// Resolve fills the defaults and clamps to the ceilings.
func (l Limits) Resolve() Limits {
	if l.MaxArchiveBytes <= 0 {
		l.MaxArchiveBytes = DefaultArchiveBytes
	}
	if l.MaxUnpackedBytes <= 0 {
		l.MaxUnpackedBytes = DefaultUnpackedBytes
	}
	if l.MaxEntries <= 0 {
		l.MaxEntries = DefaultEntries
	}
	l.MaxArchiveBytes = min(l.MaxArchiveBytes, CeilArchiveBytes)
	l.MaxUnpackedBytes = min(l.MaxUnpackedBytes, CeilUnpackedBytes)
	l.MaxEntries = min(l.MaxEntries, CeilEntries)
	return l
}

// Entry is one member of an archive.
type Entry struct {
	Name string
	Kind byte // 'f' file, 'd' directory, 'l' symlink, 'h' hardlink, 'x' device, fifo or socket
	Size int64
	// Setuid is set for setuid and setgid members.
	Setuid bool
}

// ErrUnsafe is wrapped by every refusal of the archive checks.
var ErrUnsafe = errors.New("unsafe archive")

func unsafef(format string, a ...any) error {
	return fmt.Errorf("%w: %s", ErrUnsafe, fmt.Sprintf(format, a...))
}

// Format is zip or tar.gz.
func Format(name string) (string, bool) {
	l := strings.ToLower(name)
	switch {
	case strings.HasSuffix(l, ".zip"):
		return "zip", true
	case strings.HasSuffix(l, ".tar.gz"), strings.HasSuffix(l, ".tgz"):
		return "tar.gz", true
	}
	return "", false
}

var zipVersion = regexp.MustCompile(`^[0-9]+\.[0-9]+$`)

// ParseZipListing combines `unzip -Z1` (names, one per line) with `unzip -Z` (permissions and sizes). Lines of the long
// listing that are no member (headers, the summary) are skipped; if the two listings disagree on the number of members
// (a name with a line break, a malformed archive) the archive is refused.
func ParseZipListing(names, long string) ([]Entry, error) {
	nl := splitLines(names)
	var parsed []Entry
	for _, l := range splitLines(long) {
		f := strings.Fields(l)
		if len(f) < 9 || !zipVersion.MatchString(f[1]) {
			continue
		}
		size, err := strconv.ParseInt(f[3], 10, 64)
		if err != nil || size < 0 {
			return nil, unsafef("unreadable member size")
		}
		parsed = append(parsed, entryOf(f[0], size))
	}
	if len(parsed) != len(nl) {
		return nil, unsafef("the listings of the archive disagree")
	}
	for i := range parsed {
		parsed[i].Name = nl[i]
	}
	return parsed, nil
}

// ParseTarListing combines `tar -tf` (names) with `tar -tvf` (type, permissions, size).
func ParseTarListing(names, long string) ([]Entry, error) {
	nl := splitLines(names)
	var parsed []Entry
	for _, l := range splitLines(long) {
		f := strings.Fields(l)
		if len(f) < 6 || len(f[0]) < 10 {
			return nil, unsafef("unreadable listing line")
		}
		var size int64
		if k := f[0][0]; k == '-' || k == 'd' {
			var err error
			if size, err = strconv.ParseInt(f[2], 10, 64); err != nil || size < 0 {
				return nil, unsafef("unreadable member size")
			}
		}
		parsed = append(parsed, entryOf(f[0], size))
	}
	if len(parsed) != len(nl) {
		return nil, unsafef("the listings of the archive disagree")
	}
	for i := range parsed {
		parsed[i].Name = nl[i]
	}
	return parsed, nil
}

func splitLines(s string) []string {
	var out []string
	for _, l := range strings.Split(strings.TrimRight(s, "\n"), "\n") {
		if l != "" {
			out = append(out, l)
		}
	}
	return out
}

func entryOf(perms string, size int64) Entry {
	e := Entry{Size: size, Kind: 'f'}
	switch perms[0] {
	case 'd':
		e.Kind = 'd'
	case 'l':
		e.Kind = 'l'
	case 'h':
		e.Kind = 'h'
	case 'c', 'b', 'p', 's':
		e.Kind = 'x'
	}
	if len(perms) >= 10 {
		e.Setuid = strings.ContainsAny(perms[3:4], "sS") || strings.ContainsAny(perms[6:7], "sS")
	}
	return e
}

// SafeName rejects absolute names, ".." segments, backslashes and control characters.
func SafeName(n string) bool {
	if n == "" || len(n) > 1024 || strings.HasPrefix(n, "/") || strings.Contains(n, "\\") {
		return false
	}
	for _, r := range n {
		if r < 0x20 || r == 0x7f {
			return false
		}
	}
	for _, seg := range strings.Split(n, "/") {
		if seg == ".." {
			return false
		}
	}
	return true
}

// Check applies the limits and the member rules. archiveBytes is the compressed size of the file.
//
// Links are refused altogether (stricter than "pointing outside"): the listing of a ZIP does not show link targets and a
// link inside the tree can still be pointed outside by a later member; a prebuilt bundle needs none.
func Check(es []Entry, archiveBytes int64, lim Limits) error {
	lim = lim.Resolve()
	if archiveBytes > lim.MaxArchiveBytes {
		return unsafef("the archive is larger than %d bytes", lim.MaxArchiveBytes)
	}
	if len(es) == 0 {
		return unsafef("the archive is empty")
	}
	if len(es) > lim.MaxEntries {
		return unsafef("more than %d entries", lim.MaxEntries)
	}
	var total int64
	for _, e := range es {
		if !SafeName(e.Name) {
			return unsafef("a member has an unsafe name")
		}
		switch e.Kind {
		case 'l', 'h':
			return unsafef("the archive contains links")
		case 'x':
			return unsafef("the archive contains device files or special files")
		}
		if e.Setuid {
			return unsafef("the archive contains setuid or setgid files")
		}
		total += e.Size
		if total > lim.MaxUnpackedBytes || total < 0 {
			return unsafef("the archive would unpack to more than %d bytes", lim.MaxUnpackedBytes)
		}
	}
	if total > bombFloor && archiveBytes > 0 && total/archiveBytes > maxRatio {
		return unsafef("the compression ratio is implausible (decompression bomb)")
	}
	return nil
}

// Clean turns a member name into a relative path without "./" prefix and trailing slash ("" for the root itself).
func Clean(n string) string {
	c := path.Clean(n)
	if c == "." {
		return ""
	}
	return c
}

// StripPrefix returns the single top-level directory of the archive ("" if there is none): it exists when all members live
// below exactly one directory (ignoring macOS `__MACOSX` metadata). That directory is removed when unpacking.
func StripPrefix(es []Entry) string {
	tops := map[string]bool{}
	nested := map[string]bool{}
	for _, e := range es {
		c := Clean(e.Name)
		if c == "" {
			continue
		}
		first, _, hasRest := strings.Cut(c, "/")
		if first == "__MACOSX" {
			continue
		}
		tops[first] = true
		if hasRest || e.Kind == 'd' {
			nested[first] = true
		}
	}
	if len(tops) != 1 {
		return ""
	}
	for t := range tops {
		if nested[t] {
			return t
		}
	}
	return ""
}

// Files lists the regular files of the archive as relative paths below the stripped top-level directory.
func Files(es []Entry) []string {
	strip := StripPrefix(es)
	var out []string
	for _, e := range es {
		if e.Kind != 'f' {
			continue
		}
		c := Clean(e.Name)
		if strings.HasPrefix(c, "__MACOSX/") {
			continue
		}
		if strip != "" {
			c = strings.TrimPrefix(c, strip+"/")
		}
		if c != "" {
			out = append(out, c)
		}
	}
	sort.Strings(out)
	return out
}
