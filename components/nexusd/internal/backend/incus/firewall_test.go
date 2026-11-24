package incus

import (
	"context"
	"errors"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/hostexec"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// T-01 (B-01), unit part: the ruleset on disk is exactly the one that was
// applied, written atomically (no temp files left), mode 0600.
func TestRulesetIsPersistedAtomicallyAfterTheDryCheck(t *testing.T) {
	_, b := newMock(t)
	createCell(t, b, cellA)
	f := nftFake(b)
	last := f.Stdin[len(f.Stdin)-1]
	disk, err := os.ReadFile(b.firewallFile())
	if err != nil {
		t.Fatal(err)
	}
	if string(disk) != string(last) {
		t.Fatalf("file and applied script differ:\n%s\n---\n%s", disk, last)
	}
	if st, _ := os.Stat(b.firewallFile()); st.Mode().Perm() != 0o600 {
		t.Errorf("mode %v", st.Mode())
	}
	if m, _ := filepath.Glob(filepath.Join(b.NodeDir, ".tmp-*")); len(m) != 0 {
		t.Errorf("temp files left behind: %v", m)
	}
	// every load is preceded by the dry check of the same script
	for i := 0; i+1 < len(f.Calls); i += 2 {
		if f.Calls[i] != hostexec.Nft+" -c -f -" || f.Calls[i+1] != hostexec.Nft+" -f -" || string(f.Stdin[i]) != string(f.Stdin[i+1]) {
			t.Fatalf("calls %d/%d: %v", i, i+1, f.Calls)
		}
	}
}

// A script nft refuses never replaces the file the boot service loads.
func TestRefusedRulesetDoesNotReplaceTheFile(t *testing.T) {
	_, b := newMock(t)
	createCell(t, b, cellA)
	before, _ := os.ReadFile(b.firewallFile())
	nftFake(b).Err = errors.New("nft: syntax error")
	if _, err := b.CellEgressSet(context.Background(), ops.CellEgressSetArgs{Name: cellA, Mode: "strict", Allow: []string{"api.example.com:443"}}); err == nil {
		t.Fatal("must fail")
	}
	after, _ := os.ReadFile(b.firewallFile())
	if string(before) != string(after) {
		t.Fatalf("file changed although the check failed:\n%s", after)
	}
}

// Fresh host: the baseline is closed (nothing leaves the bridge), it is never
// overwritten, and nexusd restores the file at start (also when it is missing).
func TestSeedFirewallIsClosedAndNeverOverwrites(t *testing.T) {
	dir := t.TempDir()
	created, err := SeedFirewall(dir, "nexusbr0")
	if err != nil || !created {
		t.Fatalf("%v %v", created, err)
	}
	data, _ := os.ReadFile(filepath.Join(dir, FirewallFile))
	for _, want := range []string{"table inet opennexus", `iifname "nexusbr0" drop`, `oifname "nexusbr0" ct state new drop`, "tcp dport 25"} {
		if !strings.Contains(string(data), want) {
			t.Errorf("baseline lacks %q:\n%s", want, data)
		}
	}
	if strings.Contains(string(data), "accept\n\t\tiifname") && strings.Contains(string(data), "ip saddr") {
		t.Errorf("the baseline must not allow any cell:\n%s", data)
	}
	os.WriteFile(filepath.Join(dir, FirewallFile), []byte("custom"), 0o600)
	if created, err := SeedFirewall(dir, "nexusbr0"); err != nil || created {
		t.Fatalf("an existing file stays: %v %v", created, err)
	}
	if got, _ := os.ReadFile(filepath.Join(dir, FirewallFile)); string(got) != "custom" {
		t.Fatalf("overwritten: %s", got)
	}
}

func TestRestoreFirewallOnAFreshHostLoadsTheBaseline(t *testing.T) {
	_, b := newMock(t)
	if err := b.RestoreFirewall(context.Background()); err != nil {
		t.Fatal(err)
	}
	f := nftFake(b)
	if len(f.Stdin) != 1 || !strings.Contains(string(f.Stdin[0]), `iifname "nexusbr0" drop`) {
		t.Fatalf("baseline not loaded: %v", f.Calls)
	}
	// and a damaged file is an error (nexusd does not start, the unit refuses to load it)
	f.Err = errors.New("nft: syntax error")
	if err := b.RestoreFirewall(context.Background()); err == nil {
		t.Fatal("a ruleset nft refuses must fail the restore")
	}
}
