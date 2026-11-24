package fake

import (
	"context"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/defaultpages"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

type edgePages = defaultpages.Custom

// EdgePagesSet stores the pages (replacing all earlier ones; an empty set removes them), like the real edge keeps
// them on disk. The arguments are already validated by ops.
func (b *Backend) EdgePagesSet(_ context.Context, a ops.EdgePagesSetArgs) (ops.EdgePagesSetResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	now := b.now().UTC().Format("2006-01-02T15:04:05Z07:00")
	if len(a.Pages) == 0 {
		b.st.EdgePages = nil
		return ops.EdgePagesSetResult{AppliedAt: now}, b.save()
	}
	c := &edgePages{Pages: map[string]string{}, ProductName: a.Branding.ProductName, AppliedAt: now}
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
	b.st.EdgePages = c
	return ops.EdgePagesSetResult{Pages: len(a.Pages), Bytes: total, AppliedAt: now}, b.save()
}

// EdgePage returns the pushed page (test and dev aid); ok is false while only the built-in pages apply.
func (b *Backend) EdgePage(name, lang string) (html string, ok bool) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if b.st.EdgePages == nil {
		return "", false
	}
	html, ok = b.st.EdgePages.Pages[name+"."+lang]
	return html, ok
}
