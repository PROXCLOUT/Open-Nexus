package admitted

import (
	"context"
	"crypto/ed25519"
	"crypto/rand"
	"crypto/x509"
	"encoding/pem"
	"net/netip"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/hostexec"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pubkey"
)

func entry(t *testing.T, id, addr string) Node {
	t.Helper()
	pub, _, _ := ed25519.GenerateKey(rand.Reader)
	der, _ := x509.MarshalPKIXPublicKey(pub)
	p := string(pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: der}))
	k, err := pubkey.ParseOne([]byte(p), pubkey.Ed25519)
	if err != nil {
		t.Fatal(err)
	}
	return Node{NodeID: id, Address: addr, Fingerprint: pubkey.Hex(pubkey.SetFingerprint([]pubkey.Key{k})), Keys: []string{p}, AdmittedAt: "2026-12-06T10:00:00Z"}
}

func store(t *testing.T) *Store {
	return &Store{Dir: filepath.Join(t.TempDir(), "relay"), Bridge: netip.MustParsePrefix("10.77.0.0/24"), Now: func() time.Time { return time.Date(2026, 12, 6, 10, 0, 0, 0, time.UTC) }}
}

func TestAdmitRevokeAndValidation(t *testing.T) {
	s := store(t)
	a, b := entry(t, "node_a", "203.0.113.7:7701"), entry(t, "node_b", "203.0.113.8:7701")
	if err := s.Admit(a); err != nil {
		t.Fatal(err)
	}
	if err := s.Admit(b); err != nil {
		t.Fatal(err)
	}
	dup := entry(t, "node_c", "203.0.113.7:7701")
	if err := s.Admit(dup); err == nil {
		t.Fatal("the address of another node was accepted")
	}
	wrongFP := entry(t, "node_d", "203.0.113.9:7701")
	wrongFP.Fingerprint = strings.Repeat("0", 64)
	for name, n := range map[string]Node{
		"fingerprint": wrongFP,
		"port":        entry(t, "node_e", "203.0.113.9:22"),
		"name":        entry(t, "node_e", "example.com:7701"),
		"bridge":      entry(t, "node_e", "10.77.0.5:7701"),
		"loopback":    entry(t, "node_e", "127.0.0.1:7701"),
		"id":          entry(t, "../x", "203.0.113.9:7701"),
	} {
		if err := s.Admit(n); err == nil {
			t.Errorf("%s: accepted", name)
		}
	}
	list, err := s.Admitted()
	if err != nil || len(list) != 2 || list[0].NodeID != "node_a" {
		t.Fatalf("%v %+v", err, list)
	}
	if ok, err := s.Revoke("node_a"); !ok || err != nil {
		t.Fatalf("%v %v", ok, err)
	}
	if ok, _ := s.Revoke("node_a"); ok {
		t.Fatal("second revoke reported a removal")
	}
	if list, _ := s.Admitted(); len(list) != 1 {
		t.Fatalf("%+v", list)
	}
}

// A damaged or tampered list is an error, never an empty or partial list that somebody could mistake for "all good".
func TestDamagedListIsAnError(t *testing.T) {
	s := store(t)
	if err := s.Admit(entry(t, "node_a", "203.0.113.7:7701")); err != nil {
		t.Fatal(err)
	}
	path := filepath.Join(s.Dir, AdmittedFile)
	good, _ := os.ReadFile(path)
	for name, mut := range map[string]string{
		"unknown field": strings.Replace(string(good), `"v": 1`, `"v": 1, "extra": true`, 1),
		"version":       strings.Replace(string(good), `"v": 1`, `"v": 2`, 1),
		"trailing":      string(good) + "{}",
		"address":       strings.Replace(string(good), "203.0.113.7:7701", "203.0.113.7:7702", 1),
		"junk":          "not json",
	} {
		os.WriteFile(path, []byte(mut), 0o644)
		if _, err := s.Admitted(); err == nil {
			t.Errorf("%s: accepted", name)
		}
	}
}

func TestExpectAndExpiry(t *testing.T) {
	s := store(t)
	now := s.Now()
	if _, err := s.Expect("node_a", "203.0.113.7:7701", 15*time.Minute); err != nil {
		t.Fatal(err)
	}
	if j, _ := s.Active(); len(j) != 1 {
		t.Fatalf("%+v", j)
	}
	s.Now = func() time.Time { return now.Add(16 * time.Minute) }
	if j, _ := s.Active(); len(j) != 0 {
		t.Fatalf("an expired first-contact target is still active: %+v", j)
	}
	s.Now = func() time.Time { return now }
	if _, err := s.Expect("node_a", "203.0.113.7:7701", time.Second); err == nil {
		t.Fatal("ttl below the minimum")
	}
	if err := s.Admit(entry(t, "node_a", "203.0.113.7:7701")); err != nil {
		t.Fatal(err)
	}
	if j, _ := s.Active(); len(j) != 0 {
		t.Fatal("admission must end the joining window")
	}
	if _, err := s.Expect("node_a", "203.0.113.7:7701", time.Minute); err == nil {
		t.Fatal("an admitted node cannot go back to joining")
	}
}

func TestRuleset(t *testing.T) {
	now := time.Date(2026, 12, 6, 10, 0, 0, 0, time.UTC)
	nodes := []Node{{Address: "203.0.113.8:7701"}, {Address: "203.0.113.7:7701"}, {Address: "[2001:db8::7]:7701"}}
	joining := []Joining{{Address: "198.51.100.4:7701", ExpiresAt: now.Add(15 * time.Minute).Format(time.RFC3339)}, {Address: "198.51.100.5:7701", ExpiresAt: now.Add(-time.Minute).Format(time.RFC3339)}}
	got := Ruleset(997, nodes, joining, now)
	for _, want := range []string{
		"delete table inet opennexus_relay", "203.0.113.7 . 7701, 203.0.113.8 . 7701", "2001:db8::7 . 7701",
		"198.51.100.4 . 7701 timeout 900s", "meta skuid != 997 return", "drop",
	} {
		if !strings.Contains(got, want) {
			t.Errorf("missing %q in:\n%s", want, got)
		}
	}
	if strings.Contains(got, "198.51.100.5") {
		t.Error("an expired first-contact target is in the ruleset")
	}
	if strings.Contains(Ruleset(-1, nodes, nil, now), "chain out") {
		t.Error("no relay user: no chain")
	}
	if Ruleset(997, nodes, joining, now) != got {
		t.Error("not deterministic")
	}
}

func TestFirewallApplyChecksThenLoads(t *testing.T) {
	s := store(t)
	if err := s.Admit(entry(t, "node_a", "203.0.113.7:7701")); err != nil {
		t.Fatal(err)
	}
	fake := &hostexec.Fake{}
	fw := &Firewall{Exec: fake, StateDir: t.TempDir(), RelayUID: 997}
	if err := fw.Apply(context.Background(), s); err != nil {
		t.Fatal(err)
	}
	if len(fake.Calls) != 2 || !strings.HasSuffix(fake.Calls[0], "nft -c -f -") || !strings.HasSuffix(fake.Calls[1], "nft -f -") {
		t.Fatalf("calls: %v", fake.Calls)
	}
	if string(fake.Stdin[0]) != string(fake.Stdin[1]) {
		t.Fatal("the checked script is not the loaded script")
	}
	if _, err := os.Stat(filepath.Join(fw.StateDir, FirewallFile)); err != nil {
		t.Fatal("not persisted for the boot service")
	}
}
