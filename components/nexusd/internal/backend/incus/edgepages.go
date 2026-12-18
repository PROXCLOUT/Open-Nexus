package incus

import (
	"context"
	"encoding/json"
	"log/slog"
	"os"
	"path/filepath"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/defaultpages"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/fsutil"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Default pages. The pushed pages (edge.pages.set) are kept on the node in NodeDir/edge-pages.json; website cells read
// them when they are deployed (empty-site fallback). applyEdgePages copies the finished pages (Caddy templates, all
// languages) into p-edge below defaultpages.PagesDir and installs the error route (502/503/504 -> error-502) in the edge
// Caddy; route.set with `page` then answers with the page of the visitor's language (caddy.PageRoute).
//
// UNTESTED on a real host (auf echtem Host ungetestet): the edge Caddy JSON is checked against an admin API mock only.

func (b *Backend) pagesFile() string { return filepath.Join(b.NodeDir, "edge-pages.json") }

func (b *Backend) loadPages() *defaultpages.Custom {
	if b.NodeDir == "" {
		return nil
	}
	raw, err := os.ReadFile(b.pagesFile())
	if err != nil {
		return nil
	}
	var c defaultpages.Custom
	if json.Unmarshal(raw, &c) != nil {
		return nil
	}
	return &c
}

// EdgePagesSet stores the pushed pages; an empty set removes them.
func (b *Backend) EdgePagesSet(ctx context.Context, a ops.EdgePagesSetArgs) (ops.EdgePagesSetResult, error) {
	now := time.Now().UTC().Format(time.RFC3339)
	if b.NodeDir == "" {
		return ops.EdgePagesSetResult{}, ops.Errorf(ops.CodeBackend, "edge.pages.set needs a node directory")
	}
	if len(a.Pages) == 0 {
		if err := os.Remove(b.pagesFile()); err != nil && !os.IsNotExist(err) {
			return ops.EdgePagesSetResult{}, ops.Errorf(ops.CodeBackend, "remove pages: %v", err)
		}
		return ops.EdgePagesSetResult{AppliedAt: now}, b.applyEdgePagesIfEdge(ctx)
	}
	c := defaultpages.Custom{Pages: map[string]string{}, ProductName: a.Branding.ProductName, AppliedAt: now}
	total := 0
	for k, p := range a.Pages {
		c.Pages[k] = p.HTML
		total += len(p.HTML)
	}
	if a.Branding.Accent != nil {
		c.Accent = *a.Branding.Accent
	}
	if a.Branding.LogoSvg != nil {
		c.LogoSVG = *a.Branding.LogoSvg
	}
	if a.PanelURL != nil {
		c.PanelURL = *a.PanelURL
	}
	raw, _ := json.Marshal(c)
	if err := fsutil.WriteAtomic(b.pagesFile(), raw, 0o600); err != nil {
		return ops.EdgePagesSetResult{}, ops.Errorf(ops.CodeBackend, "store pages: %v", err)
	}
	return ops.EdgePagesSetResult{Pages: len(a.Pages), Bytes: total, AppliedAt: now}, b.applyEdgePagesIfEdge(ctx)
}

// emptySiteFiles are the files a website cell gets in defaultpages.PagesDir: empty-site in every language, prepared for
// Caddy's `templates` directive.
func (b *Backend) emptySiteFiles() map[string][]byte {
	c := b.loadPages()
	out := map[string][]byte{}
	for _, lang := range defaultpages.Languages {
		page, err := c.Page("empty-site", lang)
		if err != nil {
			continue
		}
		out["empty-site."+lang+".html"] = []byte(defaultpages.CaddyTemplate(page))
	}
	return out
}

// applyEdgePagesIfEdge applies the pages when the edge cell runs; without an edge nothing is to do (the pages are
// applied when the edge is provisioned or the first route with a page is set).
func (b *Backend) applyEdgePagesIfEdge(ctx context.Context) error {
	if in, err := b.instance(ctx, edgeName); err != nil || in.Status != "Running" {
		return nil
	}
	return b.applyEdgePages(ctx)
}

// applyEdgePages writes every page (empty-site too: the edge answers services without a web server with it) in every language into the edge
// cell, root-owned and read-only, and installs the error route in the edge Caddy. Idempotent.
func (b *Backend) applyEdgePages(ctx context.Context) error {
	if _, err := b.run(ctx, edgeName, []string{"/usr/bin/mkdir", "-p", defaultpages.PagesDir}, execOpts{}); err != nil {
		return err
	}
	c := b.loadPages()
	for _, p := range defaultpages.Pages() {
		for _, lang := range defaultpages.Languages {
			page, err := c.Page(p.Name, lang)
			if err != nil {
				return ops.Errorf(ops.CodeBackend, "page %s/%s: %v", p.Name, lang, err)
			}
			if err := b.putFile(ctx, edgeName, defaultpages.PagesDir+"/"+p.Name+"."+lang+".html", []byte(defaultpages.CaddyTemplate(page)), "0644", 0, 0); err != nil {
				return err
			}
		}
	}
	if err := b.caddy.EnsureErrors(ctx, defaultpages.PagesDir); err != nil {
		return err
	}
	return b.caddy.EnsureFallback(ctx, defaultpages.PagesDir)
}

// ReconcileEdge brings a running edge back to the state nexusd owns: the deny route, the default pages, the error route and
// the catch-all. Called at start (the edge may have been re-created or started after nexusd); idempotent. The customer routes
// are not touched here: they belong to the control plane (its reconcile run sets the missing ones again).
func (b *Backend) ReconcileEdge(ctx context.Context) error {
	if in, err := b.instance(ctx, edgeName); err != nil || in.Status != "Running" {
		return nil
	}
	// first: it restarts Caddy when it does not run because of the environment (v0.1.13 on the real VPS), so it must not
	// wait behind a call to the admin API
	if err := b.migrateGeneratedAccountKey(ctx); err != nil {
		return err
	}
	// an edge provisioned by an older nexusd still runs Debian's Caddy: bring the signed build in at start (the update
	// restarts nexusd; nothing else would trigger it on a host whose panel is only updated). A failed upgrade restored the
	// old Caddy: the edge keeps serving, the rest of the reconcile runs.
	if b.CaddyBinary != "" {
		if err := b.refreshEdgeDropIn(ctx); err != nil {
			slog.Warn("edge caddy upgrade at start failed", "error", ops.Scrub(err.Error()))
		}
	}
	if err := b.caddy.EnsureDenyFrom(ctx, []string{b.Subnet.Masked().String()}); err != nil {
		return err
	}
	if err := b.applyEdgePages(ctx); err != nil {
		return err
	}
	return b.reconcileServiceRoutes(ctx) // routes of container services follow their instances (BC-02)
}

// putEmptySite writes the empty-site pages into a website cell (root-owned, 0644).
func (b *Backend) putEmptySite(ctx context.Context, cell string) error {
	if _, err := b.run(ctx, cell, []string{"/usr/bin/mkdir", "-p", defaultpages.PagesDir}, execOpts{}); err != nil {
		return err
	}
	for name, content := range b.emptySiteFiles() {
		if err := b.putFile(ctx, cell, defaultpages.PagesDir+"/"+name, content, "0644", 0, 0); err != nil {
			return err
		}
	}
	return nil
}
