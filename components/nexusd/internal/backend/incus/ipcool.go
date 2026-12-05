package incus

import (
	"encoding/json"
	"log/slog"
	"os"
	"path/filepath"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/fsutil"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Cool-down of released service addresses (BC-01). The address of a container service is freed when its instance is removed
// (update, delete, purge). Whatever still points at it (an edge route that a failed cleanup left, an autosaved Caddy route that
// revives with the edge, a DNAT entry) must not meet another tenant's instance: allocIP does not hand such an address out
// again for the cool-down. The marks are kept in NodeDir so a restart of nexusd does not forget them.
//
// Cost (BC-26d): every update of a container service holds its old address for the cool-down in the shared /24 (about 240 addresses
// for cells, platform cells and services together); roughly 240 updates within 30 minutes would exhaust it, and allocIP then
// answers "no free address" instead of reusing one. Phase 0 decides between a shorter rest and a larger network.

const (
	ipCooldownFile    = "ip-cooldown.json"
	defaultIPCooldown = 30 * time.Minute
)

func (b *Backend) cooldown() time.Duration {
	if b.IPCooldown > 0 {
		return b.IPCooldown
	}
	return defaultIPCooldown
}

// coolLocked reads the marks once (the caller holds coolMu). A file that cannot be read or parsed, or that holds "null", gives an
// empty map (never a nil map: writing into it would panic); a damaged file is logged, the next write replaces it.
func (b *Backend) coolLocked() map[string]int64 {
	if b.cool == nil {
		m := map[string]int64{}
		if b.NodeDir != "" {
			if data, err := os.ReadFile(filepath.Join(b.NodeDir, ipCooldownFile)); err == nil {
				if err := json.Unmarshal(data, &m); err != nil {
					slog.Warn("the address cool-down file is damaged and is ignored", "err", err)
					m = map[string]int64{}
				}
				if m == nil {
					m = map[string]int64{}
				}
			}
		}
		b.cool = m
	}
	return b.cool
}

// releaseIP marks the address of a service instance or a cell that is about to be removed as not to be reused for the cool-down.
// It runs BEFORE the removal (a crash in between must not lose the mark) and its failure fails the operation: a mark that is not
// on disk is forgotten by the next start of nexusd (BC-26).
func (b *Backend) releaseIP(ip string) error {
	if ip == "" {
		return nil
	}
	b.coolMu.Lock()
	defer b.coolMu.Unlock()
	m := b.coolLocked()
	now := time.Now().Unix()
	next := make(map[string]int64, len(m)+1)
	for k, exp := range m {
		if exp > now {
			next[k] = exp
		}
	}
	next[ip] = time.Now().Add(b.cooldown()).Unix()
	if b.NodeDir != "" {
		data, err := json.Marshal(next)
		if err != nil {
			return err
		}
		if err := fsutil.WriteAtomic(filepath.Join(b.NodeDir, ipCooldownFile), data, 0o600); err != nil {
			return ops.Errorf(ops.CodeBackend, "the address cool-down could not be written: nothing was removed")
		}
	}
	b.cool = next // in memory only after the disk has it
	return nil
}

// coolingIPs are the addresses that must not be handed out now.
func (b *Backend) coolingIPs() map[string]bool {
	b.coolMu.Lock()
	defer b.coolMu.Unlock()
	out := map[string]bool{}
	now := time.Now().Unix()
	for ip, exp := range b.coolLocked() {
		if exp > now {
			out[ip] = true
		}
	}
	return out
}
