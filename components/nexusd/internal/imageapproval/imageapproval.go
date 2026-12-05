// Package imageapproval is the node-local list of approved container images (ADR-0028, BC-04).
//
// The list is a plain file (default /etc/opennexus/approved-images), one entry per line:
//
//	registry/name@sha256:<64 hex>   # optional comment
//
// It is written ONLY by the operator on the host (`sudo nexusd images approve ...`, see cmd/nexusd) and READ by nexusd. This
// package has no write function on purpose: no operation, no backend and no code path that a (compromised) control plane can
// reach can add an entry. nexusd refuses the list unless the file, and the directory it lives in, belong to root and cannot be
// written by anybody else (fail closed): a file that another user could have written approves nothing.
package imageapproval

import (
	"bufio"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strings"
	"syscall"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// DefaultPath is where host-setup.sh creates the list.
const DefaultPath = "/etc/opennexus/approved-images"

// State of the list as seen by nexusd.
const (
	StateOK       = "ok"
	StateMissing  = "missing"  // no file: nothing is approved
	StateInsecure = "insecure" // owner, mode or directory is wrong: nothing is approved
)

// Policy says who must own the list. Production is root (uid 0); tests (and the fake backend in development) use their own uid.
type Policy struct {
	UID int
}

// RootPolicy is the policy of a real host.
var RootPolicy = Policy{UID: 0}

// Entry is one approved image.
type Entry struct {
	Image   string `json:"image"` // registry/repo@sha256:...
	Comment string `json:"comment,omitempty"`
}

// List is what was read from the file. State is never "ok" together with an error.
type List struct {
	Path    string
	State   string
	Err     error
	Entries []Entry
	set     map[string]bool
}

var (
	entryRe = regexp.MustCompile(`^[a-z0-9][a-z0-9._/-]*@sha256:[0-9a-f]{64}$`)
	// MaxBytes bounds the file: nexusd reads it on every check.
	MaxBytes = int64(1 << 20)
)

// Key builds the canonical key "registry/repo@digest" of an image. The name is normalized the way the registry client does
// (docker.io library prefix), so "nginx" and "docker.io/library/nginx" are the same image. Tags play no role.
func Key(name, digest string) (string, error) {
	ref, err := ops.ParseImage(name, "", digest)
	if err != nil {
		return "", err
	}
	if ref.Digest == "" {
		return "", errors.New("an approval needs the digest")
	}
	return ref.Registry + "/" + ref.Repo + "@" + ref.Digest, nil
}

// ParseKey checks and canonicalizes a complete "name@sha256:..." text.
func ParseKey(s string) (string, error) {
	name, digest, ok := strings.Cut(strings.TrimSpace(s), "@")
	if !ok {
		return "", errors.New("expected registry/name@sha256:<digest>")
	}
	return Key(name, digest)
}

// checkOwner verifies one path: owned by the policy uid and not writable by group or others.
func checkOwner(fi os.FileInfo, want Policy, what string) error {
	st, ok := fi.Sys().(*syscall.Stat_t)
	if !ok {
		return fmt.Errorf("%s: owner cannot be read", what)
	}
	if int(st.Uid) != want.UID {
		return fmt.Errorf("%s is owned by uid %d, expected %d", what, st.Uid, want.UID)
	}
	if fi.Mode().Perm()&0o022 != 0 {
		return fmt.Errorf("%s is writable by group or others (mode %04o)", what, fi.Mode().Perm())
	}
	return nil
}

// Load reads the list. It never returns an error: a list that cannot be trusted is a List with State missing/insecure and no
// entries, so every check against it says "not approved" (fail closed).
func Load(path string, pol Policy) *List {
	l := &List{Path: path, State: StateMissing, set: map[string]bool{}}
	if path == "" {
		l.Err = errors.New("no approved-images path configured")
		return l
	}
	dir, err := os.Lstat(filepath.Dir(path))
	if err != nil {
		l.Err = err
		return l
	}
	if !dir.IsDir() {
		l.State, l.Err = StateInsecure, errors.New("the directory of the list is not a directory")
		return l
	}
	if err := checkOwner(dir, pol, "directory "+filepath.Dir(path)); err != nil {
		l.State, l.Err = StateInsecure, err
		return l
	}
	// O_NOFOLLOW: a symlink in place of the file is refused; the checks run on the opened file (no swap between check and read)
	f, err := os.OpenFile(path, os.O_RDONLY|syscall.O_NOFOLLOW|syscall.O_NONBLOCK, 0)
	if err != nil {
		if errors.Is(err, os.ErrNotExist) {
			l.Err = err
			return l
		}
		l.State, l.Err = StateInsecure, err
		return l
	}
	defer f.Close()
	fi, err := f.Stat()
	if err != nil {
		l.State, l.Err = StateInsecure, err
		return l
	}
	if !fi.Mode().IsRegular() {
		l.State, l.Err = StateInsecure, errors.New("the list is not a regular file")
		return l
	}
	if err := checkOwner(fi, pol, "file "+path); err != nil {
		l.State, l.Err = StateInsecure, err
		return l
	}
	if fi.Size() > MaxBytes {
		l.State, l.Err = StateInsecure, errors.New("the list is too large")
		return l
	}
	entries, err := parse(io.LimitReader(f, MaxBytes))
	if err != nil {
		l.State, l.Err = StateInsecure, err
		return l
	}
	l.State, l.Entries = StateOK, entries
	for _, e := range entries {
		l.set[e.Image] = true
	}
	return l
}

// parse reads the lines. A line that is not an entry is skipped (it can only approve less, never more); a NUL byte refuses the file.
func parse(r io.Reader) ([]Entry, error) {
	var out []Entry
	seen := map[string]bool{}
	sc := bufio.NewScanner(r)
	sc.Buffer(make([]byte, 0, 4096), 64<<10)
	for sc.Scan() {
		line := sc.Text()
		if strings.ContainsRune(line, 0) {
			return nil, errors.New("the list contains a NUL byte")
		}
		body, comment, _ := strings.Cut(line, "#")
		body = strings.TrimSpace(body)
		if body == "" {
			continue
		}
		key, err := ParseKey(body)
		if err != nil || !entryRe.MatchString(key) || seen[key] {
			continue
		}
		seen[key] = true
		out = append(out, Entry{Image: key, Comment: strings.TrimSpace(comment)})
	}
	if err := sc.Err(); err != nil {
		return nil, err
	}
	sort.Slice(out, func(i, j int) bool { return out[i].Image < out[j].Image })
	return out, nil
}

// Approved reports whether name@digest is on the list. The name must match exactly (registry and repo): the same digest under
// another name is not approved, and neither is the same name with another digest.
func (l *List) Approved(name, digest string) bool {
	if l == nil || l.State != StateOK {
		return false
	}
	key, err := Key(name, digest)
	return err == nil && l.set[key]
}

// Check is Approved with the error nexusd answers with (image.not_approved, 403).
func (l *List) Check(name, digest string) error {
	if l.Approved(name, digest) {
		return nil
	}
	key, kerr := Key(name, digest)
	if kerr != nil {
		key = name + "@" + digest
	}
	e := ops.Errorf(ops.CodeImageNotApproved, "image %s is not on the approved-images list of this node", key)
	e.Params = map[string]any{"image": key}
	if l != nil && l.State == StateInsecure {
		e.Params["list"] = l.State
	}
	return e
}

// Result is the answer of image.approvals.list.
func (l *List) Result() ops.ImageApprovalsResult {
	res := ops.ImageApprovalsResult{Path: l.Path, State: l.State, Entries: []ops.ImageApproval{}}
	for _, e := range l.Entries {
		res.Entries = append(res.Entries, ops.ImageApproval{Image: e.Image, Comment: e.Comment})
	}
	return res
}

// Source gives the current list. Backends hold a Source and call it for every check: nothing is cached, so an approval or a
// revocation by the operator takes effect at once.
type Source func() *List

// FromFile is the Source of a file.
func FromFile(path string, pol Policy) Source {
	return func() *List { return Load(path, pol) }
}
