package fake

import (
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

func TestMetricsSampleGrows(t *testing.T) {
	b := newBackend(t)
	r1, err := b.MetricsSample(ctx, ops.MetricsSampleArgs{})
	if err != nil || len(r1.Cells) != 1 || r1.Cells[0].Cell != cellA {
		t.Fatalf("%+v %v", r1, err)
	}
	r2, _ := b.MetricsSample(ctx, ops.MetricsSampleArgs{Cells: []string{cellA}})
	if r2.Cells[0].CPUSeconds <= r1.Cells[0].CPUSeconds || r2.Cells[0].NetInBytes <= r1.Cells[0].NetInBytes || r2.Node.NetOutBytes <= r1.Node.NetOutBytes {
		t.Fatalf("counters must grow: %+v %+v", r1, r2)
	}
	if l := r2.Cells[0].MemoryLimitBytes; l == nil || *l != 512<<20 {
		t.Fatalf("limit %v", l)
	}
	if r3, _ := b.MetricsSample(ctx, ops.MetricsSampleArgs{Cells: []string{"c-01h00000000000000000000009"}}); len(r3.Cells) != 0 {
		t.Fatal("unknown cell must be skipped")
	}
}
