package incus

import (
	"context"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

func TestMetricsLoadavg(t *testing.T) {
	dir := t.TempDir()
	if l1, _, _ := readLoadavg(filepath.Join(dir, "loadavg")); l1 != 0 {
		t.Error("missing file is 0")
	}
	if err := os.WriteFile(filepath.Join(dir, "loadavg"), []byte("0.52 1.25 2.50 1/300 4242\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	if a, b, c := readLoadavg(filepath.Join(dir, "loadavg")); a != 0.52 || b != 1.25 || c != 2.5 {
		t.Errorf("%v %v %v", a, b, c)
	}
}

// Real host: Incus reports 16384 bytes (btrfs exclusive) for a cloned cell; `du` inside the cell tells the size the files really have.
func TestMetricsCellDiskUsesDuWhenIncusReportsExclusiveOnly(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	m.instances[cellA]["status"] = "Running"
	m.states = map[string]map[string]any{cellA: {"disk": map[string]any{"root": map[string]any{"usage": 16384}}}}
	var argv []string
	calls := 0
	m.exec = func(a []string) (int, string) {
		if a[0] == duBin {
			argv = a
			calls++
			return 0, "900000000\t/\n5000\t/srv/project\n900005000\ttotal\n"
		}
		return 0, ""
	}
	cm, err := b.cellMetrics(context.Background(), mustInstance(t, b, cellA))
	if err != nil {
		t.Fatal(err)
	}
	if cm.DiskUsedBytes != 900005000 {
		t.Errorf("disk %d", cm.DiskUsedBytes)
	}
	if strings.Join(argv, " ") != "/usr/bin/du -sxc --block-size=1 -- / /srv/project" {
		t.Errorf("argv %q", argv)
	}
	// cached: no second walk within the TTL
	if cm, _ = b.cellMetrics(context.Background(), mustInstance(t, b, cellA)); cm.DiskUsedBytes != 900005000 || calls != 1 {
		t.Errorf("cache: %d after %d calls", cm.DiskUsedBytes, calls)
	}
	// after the TTL it measures again; a larger Incus value wins, a failing du keeps the Incus value
	b.duTTL = time.Nanosecond
	m.states[cellA]["disk"] = map[string]any{"root": map[string]any{"usage": 2000000000}}
	if cm, _ = b.cellMetrics(context.Background(), mustInstance(t, b, cellA)); cm.DiskUsedBytes != 2000000000 || calls != 2 {
		t.Errorf("max: %d after %d", cm.DiskUsedBytes, calls)
	}
	m.exec = func(a []string) (int, string) { return 1, "garbage" }
	if cm, _ = b.cellMetrics(context.Background(), mustInstance(t, b, cellA)); cm.DiskUsedBytes != 2000000000 {
		t.Errorf("failing du: %d", cm.DiskUsedBytes)
	}
}

func TestParseDuTotal(t *testing.T) {
	if v, ok := parseDuTotal("1\t/\n42\ttotal\n"); !ok || v != 42 {
		t.Error(v, ok)
	}
	for _, bad := range []string{"", "x\ttotal", "1\t/\n", "-5\ttotal"} {
		if _, ok := parseDuTotal(bad); ok {
			t.Errorf("%q", bad)
		}
	}
}
