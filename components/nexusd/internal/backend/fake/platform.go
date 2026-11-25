package fake

import (
	"context"
	"sort"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// The fake knows one platform cell: p-panel (ADR-0022), so the control plane's installation path can be tried against it.
// The other roles stay unsupported (they need a real host: Caddy, PowerDNS, Postfix, OpenSSH, ClamAV).

// PlatformCellEnsure records p-panel (idempotent: the same version and digest change nothing).
func (b *Backend) PlatformCellEnsure(ctx context.Context, a ops.PlatformCellEnsureArgs) (ops.PlatformCell, error) {
	if a.Role != "panel" {
		return b.Unsupported.PlatformCellEnsure(ctx, a)
	}
	b.mu.Lock()
	defer b.mu.Unlock()
	cur, ok := b.st.PlatformCells[a.Role]
	changed := !ok || cur.Version != a.Version || cur.ImageDigest != a.Image.Digest
	res := ops.PlatformCell{Cell: "p-panel", Role: a.Role, Version: a.Version, ImageDigest: a.Image.Digest, State: "running", Changed: changed}
	if changed {
		if b.st.PlatformCells == nil {
			b.st.PlatformCells = map[string]ops.PlatformCell{}
		}
		b.st.PlatformCells[a.Role] = res
		if err := b.save(); err != nil {
			return ops.PlatformCell{}, err
		}
	}
	return res, nil
}

// PlatformCellStatus lists the recorded platform cells.
func (b *Backend) PlatformCellStatus(ctx context.Context, a ops.PlatformCellStatusArgs) (ops.PlatformCellStatusResult, error) {
	if a.Role != "" && a.Role != "panel" {
		return b.Unsupported.PlatformCellStatus(ctx, a)
	}
	b.mu.Lock()
	defer b.mu.Unlock()
	res := ops.PlatformCellStatusResult{Cells: []ops.PlatformCellState{}}
	for role, c := range b.st.PlatformCells {
		res.Cells = append(res.Cells, ops.PlatformCellState{Cell: c.Cell, Role: role, Version: c.Version, State: c.State, Health: "healthy"})
	}
	sort.Slice(res.Cells, func(i, j int) bool { return res.Cells[i].Cell < res.Cells[j].Cell })
	return res, nil
}
