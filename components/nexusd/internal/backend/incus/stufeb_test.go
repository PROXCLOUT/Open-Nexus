package incus

import (
	"context"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// T-14 (B-14, B-26): every container cell has a process cap, an I/O priority
// and no guest API; older cells are brought up to date on start; an operator's
// own limits.processes is kept.
func TestProcessAndIOLimitsOnEveryCell(t *testing.T) {
	m, b := newMock(t)
	ctx := context.Background()
	createCell(t, b, cellA)
	cfg := m.instances[cellA]["config"].(map[string]string)
	if cfg["limits.processes"] != "2048" || cfg["limits.disk.priority"] != "3" || cfg["security.guestapi"] != "false" {
		t.Errorf("config: %v", cfg)
	}
	// a cell from before B-14
	delete(cfg, "limits.processes")
	delete(cfg, "limits.disk.priority")
	cfg["security.guestapi"] = "true"
	if _, err := b.CellStop(ctx, ops.CellRef{Name: cellA}); err != nil {
		t.Fatal(err)
	}
	if _, err := b.CellStart(ctx, ops.CellRef{Name: cellA}); err != nil {
		t.Fatal(err)
	}
	if cfg["limits.processes"] != "2048" || cfg["limits.disk.priority"] != "3" || cfg["security.guestapi"] != "false" {
		t.Errorf("not brought up to date: %v", cfg)
	}
	cfg["limits.processes"] = "500"
	b.CellStop(ctx, ops.CellRef{Name: cellA})
	b.CellStart(ctx, ops.CellRef{Name: cellA})
	if cfg["limits.processes"] != "500" {
		t.Errorf("operator value overwritten: %v", cfg["limits.processes"])
	}
}

// T-15 (B-15): a pruned image that now resolves to another fingerprint is
// refused; the pin is not overwritten. The pinned fingerprint is accepted.
func TestPrunedImageWithOtherFingerprintIsRefused(t *testing.T) {
	m, b := newMock(t)
	ctx := context.Background()
	createCell(t, b, cellA)
	pinned := "fp-debian13-0123456789abcdef"
	delete(m.images, pinned) // pruned from the cache
	m.imageFP = "fp-evil-0123456789abcdef"
	if _, err := b.baseImage(ctx, false); err == nil || !strings.Contains(err.Error(), "pinned") {
		t.Fatalf("a changed image must be refused: %v", err)
	}
	if got := b.readPins()["container"].Fingerprint; got != pinned {
		t.Errorf("pin overwritten: %s", got)
	}
	m.imageFP = "" // the same image comes back
	if fp, err := b.baseImage(ctx, false); err != nil || fp != pinned {
		t.Errorf("pinned image must be accepted: %v %v", fp, err)
	}
}

// With an expected fingerprint (--image-fingerprint) the first pull is checked too.
func TestFirstPullIsCheckedAgainstExpectedFingerprint(t *testing.T) {
	_, b := newMock(t)
	b.ImageFingerprint = "fp-something-else-0123456789"
	if _, err := b.baseImage(context.Background(), false); err == nil || !strings.Contains(err.Error(), "expected") {
		t.Fatalf("want fingerprint mismatch: %v", err)
	}
	if len(b.readPins()) != 0 {
		t.Error("nothing may be pinned on mismatch")
	}
}
