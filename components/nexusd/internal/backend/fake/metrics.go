package fake

import (
	"context"
	"sort"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// MetricsSample answers metrics.sample with deterministic numbers: gauges are
// constant, the cumulative counters grow with every call (n-th sample).
// Cells that do not exist are skipped; limits come from the cell's limits.
func (b *Backend) MetricsSample(_ context.Context, a ops.MetricsSampleArgs) (ops.MetricsSampleResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	b.samples++
	n := int64(b.samples)
	want := map[string]bool{}
	for _, c := range a.Cells {
		want[c] = true
	}
	names := make([]string, 0, len(b.st.Cells))
	for name := range b.st.Cells {
		if len(want) == 0 || want[name] {
			names = append(names, name)
		}
	}
	sort.Strings(names)
	const mib, gib = int64(1 << 20), int64(1 << 30)
	out := ops.MetricsSampleResult{
		Time: b.now().UTC().Format(time.RFC3339),
		Node: ops.NodeMetrics{
			CPUPercent: 12.5, MemoryUsedBytes: 8 * gib, MemoryTotalBytes: 64 * gib,
			DiskUsedBytes: 50 * gib, DiskTotalBytes: 500 * gib, NetInBytes: 3000 * n, NetOutBytes: 6000 * n,
			Load1: 0.5, Load5: 0.4, Load15: 0.3,
		},
		Cells: []ops.CellMetrics{},
	}
	for _, name := range names {
		c := b.st.Cells[name]
		cm := ops.CellMetrics{
			Cell: name, CPUSeconds: 15 * float64(n), MemoryUsedBytes: 200 * mib, DiskUsedBytes: gib,
			NetInBytes: 3000 * n, NetOutBytes: 6000 * n, Services: []ops.ServiceMetrics{},
		}
		if c.Limits.MemoryMB > 0 {
			v := int64(c.Limits.MemoryMB) * mib
			cm.MemoryLimitBytes = &v
		}
		if c.Limits.DiskGB > 0 {
			v := int64(c.Limits.DiskGB) * gib
			cm.DiskLimitBytes = &v
		}
		svcs := make([]string, 0, len(b.st.Services[name]))
		for s := range b.st.Services[name] {
			svcs = append(svcs, s)
		}
		sort.Strings(svcs)
		for _, s := range svcs {
			cm.Services = append(cm.Services, ops.ServiceMetrics{Service: s, CPUSeconds: 5 * float64(n), MemoryUsedBytes: 50 * mib})
		}
		out.Cells = append(out.Cells, cm)
	}
	return out, nil
}
