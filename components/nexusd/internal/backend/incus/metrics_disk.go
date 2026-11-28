package incus

import (
	"context"
	"strconv"
	"strings"
	"time"
)

// Disk per cell. The Incus instance state reports on btrfs only the EXCLUSIVE bytes of the cell's subvolume; cells cloned from an
// image share almost everything and showed 16384 bytes (docs/qualitaet/host-e2e-2026-11-26-q22.md §C, error 5). So the used size is the
// larger of that value and what `du` inside the cell counts (every file of the cell once, shared extents included: the "referenced"
// size the customer sees). `du` walks the tree, therefore it runs at most every duDefaultTTL per cell and for at most
// duMaxPerSample cells per metrics.sample; in between the last measurement stands. Fixed argument vector, no shell.

const (
	duBin           = "/usr/bin/du"
	duDefaultTTL    = 10 * time.Minute
	duTimeout       = 25 * time.Second
	duMaxPerSample  = 2
	duFailureWaitFx = 3 // after a failed `du` the next try is duDefaultTTL/3 later
)

type duEntry struct {
	at    time.Time
	bytes int64
	ok    bool
}

func (b *Backend) cellDiskUsed(ctx context.Context, cell string, incusUsage int64) int64 {
	ttl := b.duTTL
	if ttl == 0 {
		ttl = duDefaultTTL
	}
	b.duMu.Lock()
	if b.duCache == nil {
		b.duCache = map[string]duEntry{}
	}
	e, have := b.duCache[cell]
	due := !have || time.Since(e.at) >= ttl || (!e.ok && time.Since(e.at) >= ttl/duFailureWaitFx)
	if due && b.duRefreshed >= duMaxPerSample {
		due = false
	}
	if due {
		b.duRefreshed++
	}
	b.duMu.Unlock()

	if due {
		e = duEntry{at: time.Now()}
		cctx, cancel := context.WithTimeout(ctx, duTimeout)
		r, err := b.exec(cctx, cell, []string{duBin, "-sxc", "--block-size=1", "--", "/", "/srv/project"}, execOpts{})
		cancel()
		if err == nil {
			if v, ok := parseDuTotal(string(r.Stdout)); ok {
				e.bytes, e.ok = v, true
			}
		}
		b.duMu.Lock()
		b.duCache[cell] = e
		b.duMu.Unlock()
	}
	if e.ok && e.bytes > incusUsage {
		return e.bytes
	}
	return incusUsage
}

// parseDuTotal reads the `total` line of `du -c` ("<bytes>\ttotal").
func parseDuTotal(out string) (int64, bool) {
	lines := strings.Split(strings.TrimSpace(out), "\n")
	for i := len(lines) - 1; i >= 0; i-- {
		f := strings.Fields(lines[i])
		if len(f) == 2 && f[1] == "total" {
			v, err := strconv.ParseInt(f[0], 10, 64)
			return v, err == nil && v >= 0
		}
	}
	return 0, false
}
