// Package rootfile reads the node's own trust anchors: files that only root may have written (approved-images, BC-04;
// approved-stacks, ADR-0030; the private deploy keys of stacks). nexusd reads them and refuses them unless the file and the
// directory it lives in belong to the expected owner and cannot be written by anybody else; a symlink in place of the file, a
// non-regular file or a file over the size limit is refused as well (fail closed). The checks run on the opened file, so there is
// no swap between check and read.
package rootfile

import (
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"syscall"
)

// States of a trust-anchor file.
const (
	StateOK       = "ok"
	StateMissing  = "missing"  // no file: nothing is approved
	StateInsecure = "insecure" // owner, mode, type, size or directory is wrong: nothing is approved
)

// CheckOwner verifies one path: owned by uid and not writable by group or others.
func CheckOwner(fi os.FileInfo, uid int, what string) error {
	st, ok := fi.Sys().(*syscall.Stat_t)
	if !ok {
		return fmt.Errorf("%s: owner cannot be read", what)
	}
	if int(st.Uid) != uid {
		return fmt.Errorf("%s is owned by uid %d, expected %d", what, st.Uid, uid)
	}
	if fi.Mode().Perm()&0o022 != 0 {
		return fmt.Errorf("%s is writable by group or others (mode %04o)", what, fi.Mode().Perm())
	}
	return nil
}

// Options tighten Read for secrets: Private additionally refuses a file or directory that group or others can READ (a private
// key: file 0600/0400, directory 0700).
type Options struct {
	UID     int
	Max     int64
	Private bool
}

// Read returns the content of path with its state. It never returns data together with a state other than ok.
func Read(path string, o Options) ([]byte, string, error) {
	if path == "" {
		return nil, StateMissing, errors.New("no path configured")
	}
	dir, err := os.Lstat(filepath.Dir(path))
	if err != nil {
		return nil, StateMissing, err
	}
	if !dir.IsDir() {
		return nil, StateInsecure, errors.New("the directory of the file is not a directory")
	}
	if err := CheckOwner(dir, o.UID, "directory "+filepath.Dir(path)); err != nil {
		return nil, StateInsecure, err
	}
	if o.Private && dir.Mode().Perm()&0o077 != 0 {
		return nil, StateInsecure, fmt.Errorf("directory %s is open to group or others (mode %04o)", filepath.Dir(path), dir.Mode().Perm())
	}
	f, err := os.OpenFile(path, os.O_RDONLY|syscall.O_NOFOLLOW|syscall.O_NONBLOCK, 0)
	if err != nil {
		if errors.Is(err, os.ErrNotExist) {
			return nil, StateMissing, err
		}
		return nil, StateInsecure, err
	}
	defer f.Close()
	fi, err := f.Stat()
	if err != nil {
		return nil, StateInsecure, err
	}
	if !fi.Mode().IsRegular() {
		return nil, StateInsecure, errors.New("not a regular file")
	}
	if err := CheckOwner(fi, o.UID, "file "+path); err != nil {
		return nil, StateInsecure, err
	}
	if o.Private && fi.Mode().Perm()&0o077 != 0 {
		return nil, StateInsecure, fmt.Errorf("file %s is open to group or others (mode %04o)", path, fi.Mode().Perm())
	}
	if o.Max > 0 && fi.Size() > o.Max {
		return nil, StateInsecure, errors.New("the file is too large")
	}
	r := io.Reader(f)
	if o.Max > 0 {
		r = io.LimitReader(f, o.Max+1)
	}
	data, err := io.ReadAll(r)
	if err != nil {
		return nil, StateInsecure, err
	}
	if o.Max > 0 && int64(len(data)) > o.Max {
		return nil, StateInsecure, errors.New("the file is too large")
	}
	return data, StateOK, nil
}
