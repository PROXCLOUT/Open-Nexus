package fake

import (
	"context"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

func TestPanelRoute(t *testing.T) {
	b, err := New(t.TempDir())
	if err != nil {
		t.Fatal(err)
	}
	ctx := context.Background()
	args := ops.RouteSetArgs{Host: "panel.example.com", Cell: "p-panel", Service: "panel", Port: 80}
	if _, err := b.RouteSet(ctx, args); err == nil {
		t.Fatal("no panel cell, no route")
	}
	ensure := ops.PlatformCellEnsureArgs{Role: "panel", Version: "1.0.0"}
	ensure.Image.Digest = "sha256:" + strings.Repeat("b", 64)
	if _, err := b.PlatformCellEnsure(ctx, ensure); err != nil {
		t.Fatal(err)
	}
	r, err := b.RouteSet(ctx, args)
	if err != nil || r.Host != "panel.example.com" {
		t.Fatalf("%+v %v", r, err)
	}
}
