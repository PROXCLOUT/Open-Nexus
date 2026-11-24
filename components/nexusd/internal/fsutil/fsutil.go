// Package fsutil holds the one implementation of nexusd's durable,
// symlink-safe state file write.
package fsutil

import (
	"os"
	"path/filepath"
)

// WriteAtomic replaces path with data (permissions mode) via an exclusively
// created temp file in the same directory, fsync and rename. A symlink at
// path is replaced, never followed; a crash leaves the old or the new
// content, never a mix.
func WriteAtomic(path string, data []byte, mode os.FileMode) error {
	return WriteAtomicOwned(path, data, mode, -1, -1)
}

// WriteAtomicOwned is WriteAtomic with the file owner set (-1 keeps it).
func WriteAtomicOwned(path string, data []byte, mode os.FileMode, uid, gid int) error {
	tmp, err := os.CreateTemp(filepath.Dir(path), ".tmp-*") // O_EXCL, 0600
	if err != nil {
		return err
	}
	defer os.Remove(tmp.Name()) // no-op after a successful rename
	if err := tmp.Chmod(mode); err != nil {
		tmp.Close()
		return err
	}
	if uid >= 0 || gid >= 0 {
		if err := tmp.Chown(uid, gid); err != nil {
			tmp.Close()
			return err
		}
	}
	if _, err := tmp.Write(data); err != nil {
		tmp.Close()
		return err
	}
	if err := tmp.Sync(); err != nil {
		tmp.Close()
		return err
	}
	if err := tmp.Close(); err != nil {
		return err
	}
	return os.Rename(tmp.Name(), path)
}
