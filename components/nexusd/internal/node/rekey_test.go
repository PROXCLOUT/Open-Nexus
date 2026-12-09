package node

import (
	"crypto/rand"
	"encoding/json"
	"errors"
	"os"
	"path/filepath"
	"testing"
	"time"
)

func joinedDir(t *testing.T) string {
	t.Helper()
	dir := t.TempDir()
	if _, err := EnsureIdentity(dir); err != nil {
		t.Fatal(err)
	}
	j := Joined{NodeID: "node_worker1", Name: "w1", Roles: []string{"web"}, Address: "203.0.113.7:7701", PanelAddresses: []string{"198.51.100.1"}, Active: true}
	raw, _ := json.Marshal(j)
	if err := os.WriteFile(filepath.Join(dir, JoinedFile), raw, 0o640); err != nil {
		t.Fatal(err)
	}
	return dir
}

// MN-31: the old identity vouches for the new one, bound to one connection; nothing else counts.
func TestRekeyProof(t *testing.T) {
	dir := joinedDir(t)
	now := time.Date(2026, 12, 9, 10, 0, 0, 0, time.UTC)
	old, _ := EnsureIdentity(dir)
	if _, err := AnswerRekeyProof(dir, now, make([]byte, 32)); !errors.Is(err, ErrProofRefused) {
		t.Fatalf("answered without a rekey: %v", err)
	}
	r, err := Rekey(dir, now)
	if err != nil {
		t.Fatal(err)
	}
	cur, _ := EnsureIdentity(dir)
	if r.PreviousFingerprint != old.Fingerprint() || r.Fingerprint != cur.Fingerprint() || cur.Fingerprint() == old.Fingerprint() {
		t.Fatalf("fingerprints: %+v", r)
	}
	if j, _ := LoadJoined(dir); j.Active {
		t.Fatal("a rekeyed node stays active")
	}
	if fi, err := os.Stat(filepath.Join(dir, PrevKeyFile)); err != nil || fi.Mode().Perm() != 0o600 {
		t.Fatalf("previous key: %v", err)
	}
	exp := make([]byte, 32)
	rand.Read(exp)
	ans, err := AnswerRekeyProof(dir, now, exp)
	if err != nil {
		t.Fatal(err)
	}
	if !VerifyRekeyProof(old.Keys, cur.Keys, "node_worker1", exp, ans.Signature, ans.SignaturePQ) {
		t.Fatal("valid proof refused")
	}
	other := make([]byte, 32)
	rand.Read(other)
	for name, ok := range map[string]bool{
		"other connection":  VerifyRekeyProof(old.Keys, cur.Keys, "node_worker1", other, ans.Signature, ans.SignaturePQ),
		"other node":        VerifyRekeyProof(old.Keys, cur.Keys, "node_other", exp, ans.Signature, ans.SignaturePQ),
		"other new set":     VerifyRekeyProof(old.Keys, old.Keys, "node_worker1", exp, ans.Signature, ans.SignaturePQ),
		"signed by new":     VerifyRekeyProof(cur.Keys, cur.Keys, "node_worker1", exp, ans.Signature, ans.SignaturePQ),
		"truncated":         VerifyRekeyProof(old.Keys, cur.Keys, "node_worker1", exp, ans.Signature[:10], ans.SignaturePQ),
		"without ML-DSA-65": VerifyRekeyProof(old.Keys, cur.Keys, "node_worker1", exp, ans.Signature, nil), // MN-41: the old set is hybrid
		"downgrade":         VerifyRekeyProof(old.Keys, cur.Keys[:1], "node_worker1", exp, ans.Signature, ans.SignaturePQ),
	} {
		if ok {
			t.Errorf("%s: accepted", name)
		}
	}
	// a second rekey before the admission: the admitted (first) identity still proves
	if _, err := Rekey(dir, now); err != nil {
		t.Fatal(err)
	}
	third, _ := EnsureIdentity(dir)
	ans, err = AnswerRekeyProof(dir, now, exp)
	if err != nil || !VerifyRekeyProof(old.Keys, third.Keys, "node_worker1", exp, ans.Signature, ans.SignaturePQ) {
		t.Fatalf("second rekey: %v", err)
	}
	// limits: answers and lifetime
	for i := 0; i < MaxProofAnswers; i++ {
		AnswerRekeyProof(dir, now, exp)
	}
	if _, err := AnswerRekeyProof(dir, now, exp); !errors.Is(err, ErrProofExhausted) {
		t.Fatalf("too many answers: %v", err)
	}
	if _, err := Rekey(dir, now); err != nil {
		t.Fatal(err)
	}
	if _, err := AnswerRekeyProof(dir, now.Add(RekeyLifetime+time.Second), exp); !errors.Is(err, ErrProofExpired) {
		t.Fatalf("after expiry: %v", err)
	}
	// activation forgets the previous key
	if _, err := Activate(dir, now); err != nil {
		t.Fatal(err)
	}
	for _, f := range []string{PrevKeyFile, RekeyFile} {
		if _, err := os.Stat(filepath.Join(dir, f)); !errors.Is(err, os.ErrNotExist) {
			t.Errorf("%s survived the activation", f)
		}
	}
}

func TestRekeyNeedsAJoin(t *testing.T) {
	dir := t.TempDir()
	if _, err := Rekey(dir, time.Now()); err == nil {
		t.Fatal("rekey of a node that never joined")
	}
}

func TestSetPanelAddresses(t *testing.T) {
	dir := joinedDir(t)
	for _, bad := range [][]string{{}, {"127.0.0.1"}, {"fe80::1"}, {"panel.example.com"}, {"203.0.113.7"}, {"::ffff:198.51.100.2"}, {"224.0.0.1"}} {
		if _, err := SetPanelAddresses(dir, bad); err == nil {
			t.Errorf("%v accepted", bad)
		}
	}
	j, err := SetPanelAddresses(dir, []string{" 198.51.100.9", "2001:db8::9", "198.51.100.9"})
	if err != nil || len(j.PanelAddresses) != 2 || j.PanelAddresses[0] != "198.51.100.9" {
		t.Fatalf("%v %v", j, err)
	}
	if again, _ := LoadJoined(dir); again.PanelAddresses[1] != "2001:db8::9" || again.NodeID != "node_worker1" {
		t.Fatalf("not stored: %+v", again)
	}
}
