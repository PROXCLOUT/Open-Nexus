package stackfetch

import (
	"archive/tar"
	"errors"
	"fmt"
	"io"
	"os"
	"path"
	"sort"
	"strings"
)

// Reading the archive of a fetched commit (`git archive`, written inside the throw-away instance). nexusd reads the compose file
// from it and, for a build, hands the build context to the builder instance entry by entry after checking every name: the archive
// is repository content and so untrusted, however carefully it was fetched.

// ComposeFileNames are the file names nexusd reads, in this order, from the root of the repository (the order of the Compose
// specification). Only the root: no search in subdirectories, no COMPOSE_FILE, no include.
var ComposeFileNames = []string{"compose.yaml", "compose.yml", "docker-compose.yaml", "docker-compose.yml"}

// Limits of what nexusd accepts from an archive.
const (
	MaxEntries  = 200000
	MaxComposeB = 256 << 10
)

// CleanName normalises the name of an archive entry: relative, no "..", no NUL or backslash, no empty or "." parts. The result is
// slash separated without a leading or trailing slash; "" means the root itself.
func CleanName(name string) (string, error) {
	if strings.ContainsAny(name, "\x00\\") || strings.HasPrefix(name, "/") {
		return "", fmt.Errorf("unsafe archive entry name")
	}
	name = strings.TrimSuffix(name, "/")
	if name == "" || name == "." {
		return "", nil
	}
	for _, part := range strings.Split(name, "/") {
		if part == "" || part == "." || part == ".." {
			return "", fmt.Errorf("unsafe archive entry name")
		}
	}
	return name, nil
}

// SafeLinkTarget reports whether a symlink of the archive at name points to a target that stays inside the tree: relative, and
// after resolving it against the directory of the link still below the root.
func SafeLinkTarget(name, target string) bool {
	if target == "" || strings.ContainsAny(target, "\x00\\") || strings.HasPrefix(target, "/") {
		return false
	}
	resolved := path.Join(path.Dir(name), target)
	return resolved != ".." && !strings.HasPrefix(resolved, "../") && resolved != "/" && !strings.HasPrefix(resolved, "/")
}

// EntryKind is what nexusd passes on: regular files, directories and (safe) symlinks. Hard links, devices, FIFOs and everything
// else are dropped.
type EntryKind int

const (
	KindFile EntryKind = iota
	KindDir
	KindSymlink
)

// Entry is one accepted archive entry (name relative to the visited prefix).
type Entry struct {
	Name   string
	Kind   EntryKind
	Mode   int64 // permission bits only (0755 or 0644 for files, 0755 for dirs)
	Size   int64
	Target string // symlinks
}

// Walk reads the tar file at tarPath and calls visit for every accepted entry below prefix ("" or "." = everything), with names
// relative to prefix. Entries outside the prefix, dropped kinds and symlinks that leave the tree are skipped (counted in the
// returned Skipped). The reader of a file entry is valid only during the call. maxBytes bounds the sum of file sizes.
func Walk(tarPath, prefix string, maxBytes int64, visit func(Entry, io.Reader) error) (skipped int, err error) {
	f, err := os.Open(tarPath)
	if err != nil {
		return 0, err
	}
	defer f.Close()
	pfx, err := CleanName(prefix)
	if err != nil {
		return 0, err
	}
	tr := tar.NewReader(f)
	var total int64
	count := 0
	for {
		h, err := tr.Next()
		if errors.Is(err, io.EOF) {
			return skipped, nil
		}
		if err != nil {
			return skipped, err
		}
		if h.Typeflag == tar.TypeXGlobalHeader { // git archive writes the commit id here
			continue
		}
		count++
		if count > MaxEntries {
			return skipped, fmt.Errorf("the archive has more than %d entries", MaxEntries)
		}
		name, err := CleanName(h.Name)
		if err != nil {
			return skipped, err
		}
		rel := name
		if pfx != "" {
			if name == pfx {
				rel = ""
			} else if r, ok := strings.CutPrefix(name, pfx+"/"); ok {
				rel = r
			} else {
				continue
			}
		}
		e := Entry{Name: rel}
		switch h.Typeflag {
		case tar.TypeDir:
			e.Kind, e.Mode = KindDir, 0o755
		case tar.TypeReg:
			e.Kind, e.Size, e.Mode = KindFile, h.Size, 0o644
			if h.Mode&0o111 != 0 {
				e.Mode = 0o755
			}
			total += h.Size
			if total > maxBytes {
				return skipped, fmt.Errorf("the archive is larger than %d bytes", maxBytes)
			}
		case tar.TypeSymlink:
			if !SafeLinkTarget(name, h.Linkname) {
				skipped++
				continue
			}
			e.Kind, e.Mode, e.Target = KindSymlink, 0o777, h.Linkname
		default:
			skipped++
			continue
		}
		if rel == "" && e.Kind != KindDir {
			skipped++
			continue
		}
		if err := visit(e, tr); err != nil {
			return skipped, err
		}
	}
}

// ReadCompose finds the compose file in the root of the archive and returns its name and content, plus the names of all regular
// files in the root (for the warnings of stack.inspect). The file must be at most 256 KiB.
func ReadCompose(tarPath string) (name string, content []byte, rootFiles []string, err error) {
	found := map[string][]byte{}
	_, err = Walk(tarPath, "", 4<<30, func(e Entry, r io.Reader) error {
		if e.Kind != KindFile || strings.Contains(e.Name, "/") {
			return nil
		}
		rootFiles = append(rootFiles, e.Name)
		for _, n := range ComposeFileNames {
			if e.Name == n {
				if e.Size > MaxComposeB {
					return fmt.Errorf("%s is larger than %d bytes", n, MaxComposeB)
				}
				b, err := io.ReadAll(io.LimitReader(r, MaxComposeB+1))
				if err != nil {
					return err
				}
				found[n] = b
			}
		}
		return nil
	})
	if err != nil {
		return "", nil, nil, err
	}
	sort.Strings(rootFiles)
	for _, n := range ComposeFileNames {
		if b, ok := found[n]; ok {
			return n, b, rootFiles, nil
		}
	}
	return "", nil, rootFiles, ErrNoCompose
}

// ErrNoCompose: the commit has no compose file in its root.
var ErrNoCompose = errors.New("the commit has no compose file in its root (compose.yaml, compose.yml, docker-compose.yaml or docker-compose.yml)")
