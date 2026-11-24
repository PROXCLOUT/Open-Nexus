package incus

import (
	"context"
	"os"
	"path/filepath"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

func writeProc(t *testing.T, dir, stat string) {
	t.Helper()
	must := func(p, s string) {
		if err := os.MkdirAll(filepath.Dir(filepath.Join(dir, p)), 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(filepath.Join(dir, p), []byte(s), 0o644); err != nil {
			t.Fatal(err)
		}
	}
	must("stat", stat)
	must("meminfo", "MemTotal:       16000000 kB\nMemFree:         1000000 kB\nMemAvailable:    4000000 kB\n")
	must("net/dev", "Inter-|   Receive                                                |  Transmit\n"+
		" face |bytes    packets errs drop fifo frame compressed multicast|bytes    packets errs drop fifo colls carrier compressed\n"+
		"    lo: 999999 10 0 0 0 0 0 0 999999 10 0 0 0 0 0 0\n"+
		"  eth0: 1000 10 0 0 0 0 0 0 2000 10 0 0 0 0 0 0\n"+
		"nexusbr0: 777777 10 0 0 0 0 0 0 888888 10 0 0 0 0 0 0\n"+
		" veth1: 30 1 0 0 0 0 0 0 40 1 0 0 0 0 0 0\n")
}

func TestMetricsSample(t *testing.T) {
	m, b := newMock(t)
	proc := t.TempDir()
	b.ProcDir = proc
	writeProc(t, proc, "cpu  100 0 100 700 100 0 0 0 50 0\ncpu0 1 1 1 1\n")
	createCell(t, b, cellA)
	createCell(t, b, cellB)
	m.instances[cellA]["status"] = "Running"
	m.instances["p-edge"] = map[string]any{"name": "p-edge", "status": "Running", "config": map[string]string{keyRole: "edge"}}
	m.poolRes = map[string]any{"space": map[string]any{"used": 100, "total": 1000}}
	m.states = map[string]map[string]any{cellA: {
		"cpu": map[string]any{"usage": 2500000000}, "memory": map[string]any{"usage": 5000},
		"disk":    map[string]any{"root": map[string]any{"usage": 7000}},
		"network": map[string]any{"eth0": map[string]any{"counters": map[string]any{"bytes_received": 11, "bytes_sent": 22}}, "lo": map[string]any{}},
	}}
	ctx := context.Background()
	r, err := b.MetricsSample(ctx, ops.MetricsSampleArgs{})
	if err != nil {
		t.Fatal(err)
	}
	// first sample: share since boot: total (8 fields) 1000, idle+iowait 800 -> 20 %
	if r.Node.CPUPercent < 19.99 || r.Node.CPUPercent > 20.01 {
		t.Errorf("cpu %v", r.Node.CPUPercent)
	}
	if r.Node.MemoryTotalBytes != 16000000<<10 || r.Node.MemoryUsedBytes != 12000000<<10 {
		t.Errorf("mem %+v", r.Node)
	}
	if r.Node.DiskUsedBytes != 100 || r.Node.DiskTotalBytes != 1000 {
		t.Errorf("disk %+v", r.Node)
	}
	if r.Node.NetInBytes != 1030 || r.Node.NetOutBytes != 2040 { // no lo, no bridge
		t.Errorf("net %+v", r.Node)
	}
	if len(r.Cells) != 2 || r.Cells[0].Cell != cellA {
		t.Fatalf("cells %+v", r.Cells) // platform cell p-edge is not listed
	}
	a, bb := r.Cells[0], r.Cells[1]
	if a.CPUSeconds != 2.5 || a.MemoryUsedBytes != 5000 || a.DiskUsedBytes != 7000 || a.NetInBytes != 11 || a.NetOutBytes != 22 {
		t.Errorf("cell a %+v", a)
	}
	if a.MemoryLimitBytes == nil || *a.MemoryLimitBytes != 1024<<20 || a.DiskLimitBytes == nil || *a.DiskLimitBytes != 8<<30 {
		t.Errorf("limits %+v", a)
	}
	if bb.CPUSeconds != 0 || bb.NetInBytes != 0 || bb.Services == nil || len(bb.Services) != 0 {
		t.Errorf("stopped cell b %+v", bb)
	}

	// second sample: delta only (+100 busy of +200 total -> 50 %)
	writeProc(t, proc, "cpu  200 0 100 800 100 0 0 0 0 0\n")
	if r, err = b.MetricsSample(ctx, ops.MetricsSampleArgs{Cells: []string{cellB, "c-01h00000000000000000000009"}}); err != nil {
		t.Fatal(err)
	}
	if r.Node.CPUPercent < 49.99 || r.Node.CPUPercent > 50.01 {
		t.Errorf("cpu delta %v", r.Node.CPUPercent)
	}
	if len(r.Cells) != 1 || r.Cells[0].Cell != cellB { // filter; unknown cells are skipped
		t.Errorf("filtered %+v", r.Cells)
	}
}

func TestMetricsSampleErrors(t *testing.T) {
	m, b := newMock(t)
	b.ProcDir = t.TempDir() // empty: /proc/stat missing
	if _, err := b.MetricsSample(context.Background(), ops.MetricsSampleArgs{}); err == nil {
		t.Fatal("missing /proc/stat must fail")
	}
	writeProc(t, b.ProcDir, "cpu  1 0 1 1 0 0 0 0\n")
	if _, err := b.MetricsSample(context.Background(), ops.MetricsSampleArgs{}); err == nil { // no pool resources
		t.Fatal("missing pool must fail")
	}
	m.poolRes = map[string]any{"space": map[string]any{"used": 1, "total": 2}}
	if _, err := b.MetricsSample(context.Background(), ops.MetricsSampleArgs{}); err != nil {
		t.Fatal(err)
	}
}

func TestParseSize(t *testing.T) {
	for in, want := range map[string]int64{"512MiB": 512 << 20, "5GiB": 5 << 30, "1024": 1024, "": 0, "x": 0, "5GB": 0, "-1MiB": 0} {
		if got := parseSize(in); got != want {
			t.Errorf("%q: %d want %d", in, got, want)
		}
	}
}
