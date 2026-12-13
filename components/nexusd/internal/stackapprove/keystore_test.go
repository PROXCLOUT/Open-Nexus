package stackapprove

import (
	"context"
	"errors"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

const ksID = "st-01h00000000000000000000001"

func newKS(t *testing.T) KeyStore {
	t.Helper()
	return KeyStore{Dir: filepath.Join(t.TempDir(), "stacks"), UID: os.Geteuid()}
}

func TestKeyCreateIsIdempotentAndWritesPrivateFile(t *testing.T) {
	ks := newKS(t)
	a, err := ks.Create(ksID)
	if err != nil {
		t.Fatal(err)
	}
	if !strings.HasPrefix(a.PublicKey, "ssh-ed25519 AAAA") || !strings.HasSuffix(a.PublicKey, " opennexus-"+ksID) || !ValidFingerprint(a.Fingerprint) || a.Pending {
		t.Fatalf("result %+v", a)
	}
	if strings.Contains(a.PublicKey, "PRIVATE") {
		t.Fatal("private key in the answer")
	}
	fi, err := os.Stat(KeyPath(ks.Dir, ksID))
	if err != nil || fi.Mode().Perm() != 0o600 {
		t.Fatalf("key file: %v %v", fi, err)
	}
	if d, _ := os.Stat(filepath.Dir(KeyPath(ks.Dir, ksID))); d.Mode().Perm() != 0o700 {
		t.Fatalf("directory mode %v", d.Mode().Perm())
	}
	b, err := ks.Create(ksID)
	if err != nil || b != a {
		t.Fatalf("second create must return the same key: %+v %v", b, err)
	}
	// the console reads the same fingerprint from the file
	if _, fp, err := ReadKeyFingerprint(ks.Dir, ksID, ks.UID); err != nil || fp != a.Fingerprint {
		t.Fatalf("console fingerprint %q %v", fp, err)
	}
}

func TestKeyCreateRejectsBadID(t *testing.T) {
	ks := newKS(t)
	for _, id := range []string{"", "st-x", "../st-01h00000000000000000000001", "c-01h00000000000000000000001"} {
		if _, err := ks.Create(id); err == nil {
			t.Fatalf("%q accepted", id)
		}
	}
}

func TestKeyRotateNeedsAKeyThenIsPendingThenPromotes(t *testing.T) {
	ks := newKS(t)
	_, err := ks.Rotate(context.Background(), ksID)
	var oe *ops.Error
	if !errors.As(err, &oe) || oe.Code != ops.CodeStackKeyMissing {
		t.Fatalf("rotate without a key: %v", err)
	}
	cur, _ := ks.Create(ksID)
	next, err := ks.Rotate(context.Background(), ksID)
	if err != nil || !next.Pending || next.Fingerprint == cur.Fingerprint {
		t.Fatalf("rotate: %+v %v", next, err)
	}
	if _, fp, _ := ReadKeyFingerprint(ks.Dir, ksID, ks.UID); fp != cur.Fingerprint {
		t.Fatal("the old key must stay valid until the new one is promoted")
	}
	again, _ := ks.Rotate(context.Background(), ksID) // no probe: stays pending, same next key
	if !again.Pending || again.Fingerprint != next.Fingerprint {
		t.Fatalf("second rotate without a probe: %+v", again)
	}
	ks.Probe = func(context.Context, string, string) error { return errors.New("denied") }
	if r, _ := ks.Rotate(context.Background(), ksID); !r.Pending {
		t.Fatal("a failed probe must not promote")
	}
	ks.Probe = func(_ context.Context, id, p string) error {
		if id != ksID || filepath.Base(p) != NextKeyFileName {
			t.Fatalf("probe got %q %q", id, p)
		}
		return nil
	}
	done, err := ks.Rotate(context.Background(), ksID)
	if err != nil || done.Pending || done.Fingerprint != next.Fingerprint {
		t.Fatalf("promotion: %+v %v", done, err)
	}
	if _, fp, _ := ReadKeyFingerprint(ks.Dir, ksID, ks.UID); fp != next.Fingerprint {
		t.Fatal("the promoted key must be the current one")
	}
	if _, err := os.Stat(filepath.Join(ks.Dir, ksID, NextKeyFileName)); !os.IsNotExist(err) {
		t.Fatal("the next file must be gone after promotion")
	}
}

func TestKeyDelete(t *testing.T) {
	ks := newKS(t)
	if err := ks.Delete(ksID); err != nil {
		t.Fatalf("deleting nothing: %v", err)
	}
	ks.Create(ksID)
	if err := ks.Delete(ksID); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(filepath.Join(ks.Dir, ksID)); !os.IsNotExist(err) {
		t.Fatal("directory stays")
	}
	_, _, err := ReadKeyFingerprint(ks.Dir, ksID, ks.UID)
	var oe *ops.Error
	if !errors.As(err, &oe) || oe.Code != ops.CodeStackKeyMissing {
		t.Fatalf("after delete: %v", err)
	}
}

func TestKeyDeleteDoesNotFollowASymlink(t *testing.T) {
	ks := newKS(t)
	victim := t.TempDir()
	if err := os.WriteFile(filepath.Join(victim, "keep"), []byte("x"), 0o600); err != nil {
		t.Fatal(err)
	}
	if err := os.MkdirAll(ks.Dir, 0o700); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(victim, filepath.Join(ks.Dir, ksID)); err != nil {
		t.Fatal(err)
	}
	if err := ks.Delete(ksID); err == nil {
		t.Fatal("a symlink in place of the directory must be refused")
	}
	if _, err := os.Stat(filepath.Join(victim, "keep")); err != nil {
		t.Fatal("the target of the symlink was touched")
	}
	if _, err := ks.Create(ksID); err == nil {
		t.Fatal("create must not write through a symlink")
	}
}
