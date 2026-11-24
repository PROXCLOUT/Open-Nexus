package fake

import (
	"crypto/sha256"
	"encoding/hex"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

func TestEdgePagesSetStoresAndResets(t *testing.T) {
	b := newBackend(t)
	html := "<p>{{hostname}}</p>"
	sum := sha256.Sum256([]byte(html))
	accent, panel := "#2459d1", "https://panel.example.com"
	a := ops.EdgePagesSetArgs{Pages: map[string]ops.EdgePage{"empty-site.de": {HTML: html, SHA256: hex.EncodeToString(sum[:])}}, Branding: ops.EdgeBranding{ProductName: "Acme", Accent: &accent}, PanelURL: &panel}
	if err := a.Validate(); err != nil {
		t.Fatal(err)
	}
	res, err := b.EdgePagesSet(ctx, a)
	if err != nil || res.Pages != 1 || res.Bytes != len(html) || res.AppliedAt == "" {
		t.Fatalf("%+v %v", res, err)
	}
	if got, ok := b.EdgePage("empty-site", "de"); !ok || got != html {
		t.Fatal("page not stored")
	}
	if _, ok := b.EdgePage("empty-site", "en"); ok {
		t.Fatal("only pushed pages are stored")
	}
	// survives a restart (state file)
	b2, err := New(b.dir)
	if err != nil {
		t.Fatal(err)
	}
	if _, ok := b2.EdgePage("empty-site", "de"); !ok {
		t.Fatal("pages lost after restart")
	}
	// an empty set resets to the built-in pages
	if _, err := b.EdgePagesSet(ctx, ops.EdgePagesSetArgs{Pages: map[string]ops.EdgePage{}, Branding: ops.EdgeBranding{ProductName: "Acme"}}); err != nil {
		t.Fatal(err)
	}
	if _, ok := b.EdgePage("empty-site", "de"); ok {
		t.Fatal("reset did not remove the pages")
	}
}
