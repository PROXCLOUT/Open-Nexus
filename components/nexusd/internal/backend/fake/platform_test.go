package fake

import (
	"context"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

func TestPanelPlatformCell(t *testing.T) {
	b, err := New(t.TempDir())
	if err != nil {
		t.Fatal(err)
	}
	ctx := context.Background()
	args := ops.PlatformCellEnsureArgs{Role: "panel", Version: "1.0.0"}
	args.Image.Digest = "sha256:" + strings.Repeat("a", 64)
	res, err := b.PlatformCellEnsure(ctx, args)
	if err != nil || res.Cell != "p-panel" || !res.Changed || res.State != "running" {
		t.Fatalf("%+v %v", res, err)
	}
	if res, err = b.PlatformCellEnsure(ctx, args); err != nil || res.Changed {
		t.Fatalf("second call must change nothing: %+v %v", res, err)
	}
	st, err := b.PlatformCellStatus(ctx, ops.PlatformCellStatusArgs{Role: "panel"})
	if err != nil || len(st.Cells) != 1 || st.Cells[0].Cell != "p-panel" {
		t.Fatalf("%+v %v", st, err)
	}
	args.Role = "edge"
	if _, err := b.PlatformCellEnsure(ctx, args); err == nil {
		t.Fatal("the other roles stay unsupported in the fake")
	}
}
