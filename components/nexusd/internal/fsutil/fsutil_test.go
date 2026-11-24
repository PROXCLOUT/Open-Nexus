package fsutil

import (
	"os"
	"path/filepath"
	"testing"
)

func TestWriteAtomicModeAndSymlink(t *testing.T) {
	dir := t.TempDir()
	victim := filepath.Join(dir, "victim")
	if err := os.WriteFile(victim, []byte("keep"), 0o600); err != nil {
		t.Fatal(err)
	}
	p := filepath.Join(dir, "state")
	if err := os.Symlink(victim, p); err != nil {
		t.Fatal(err)
	}
	if err := WriteAtomic(p, []byte("new"), 0o600); err != nil {
		t.Fatal(err)
	}
	if b, _ := os.ReadFile(victim); string(b) != "keep" {
		t.Fatalf("symlink target was written: %q", b)
	}
	st, err := os.Lstat(p)
	if err != nil || st.Mode()&os.ModeSymlink != 0 || st.Mode().Perm() != 0o600 {
		t.Fatalf("want regular 0600 file, got %v %v", st, err)
	}
	if es, _ := filepath.Glob(filepath.Join(dir, ".tmp-*")); len(es) != 0 {
		t.Fatalf("temp files left: %v", es)
	}
}
