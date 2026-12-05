package incus

import (
	"encoding/json"
	"os"
	"path/filepath"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/fsutil"
)

// Cool-down of released service addresses (BC-01). The address of a container service is freed when its instance is removed
// (update, delete, purge). Whatever still points at it (an edge route that a failed cleanup left, an autosaved Caddy route that
// revives with the edge, a DNAT entry) must not meet another tenant's instance: allocIP does not hand such an address out
// again for the cool-down. The marks are kept in NodeDir so a restart of nexusd does not forget them.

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

// coolLocked reads the marks once (the caller holds coolMu).
func (b *Backend) coolLocked() map[string]int64 {
	if b.cool == nil {
		b.cool = map[string]int64{}
		if b.NodeDir != "" {
			if data, err := os.ReadFile(filepath.Join(b.NodeDir, ipCooldownFile)); err == nil {
				_ = json.Unmarshal(data, &b.cool)
			}
		}
	}
	return b.cool
}

// releaseIP marks the address of a removed service instance as not to be reused for the cool-down.
func (b *Backend) releaseIP(ip string) {
	if ip == "" {
		return
	}
	b.coolMu.Lock()
	defer b.coolMu.Unlock()
	m := b.coolLocked()
	now := time.Now().Unix()
	for k, exp := range m {
		if exp <= now {
			delete(m, k)
		}
	}
	m[ip] = time.Now().Add(b.cooldown()).Unix()
	if b.NodeDir != "" {
		data, _ := json.Marshal(m)
		_ = fsutil.WriteAtomic(filepath.Join(b.NodeDir, ipCooldownFile), data, 0o600)
	}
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
