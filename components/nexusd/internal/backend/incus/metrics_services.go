package incus

import (
	"context"
	"regexp"
	"sort"
	"strconv"
	"strings"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Per-service values of metrics.sample: the systemd units of the services inside a running cell, read with ONE
// `systemctl show` call per cell and a fixed argument vector (property list fixed, unit names from the service
// records, checked against unitRe; no shell). A unit without accounting reports 0. A failing call leaves the
// services list empty; the cell totals stay correct. NOT TESTED ON A REAL HOST (Incus mock only).

var unitRe = regexp.MustCompile(`^[A-Za-z0-9@:_.-]{1,100}\.service$`)

const (
	systemctlBin = "/usr/bin/systemctl"
	unsetU64     = 1<<64 - 1 // systemd's "no value" for MemoryCurrent and friends
)

func (b *Backend) serviceMetrics(ctx context.Context, in instance) []ops.ServiceMetrics {
	out := []ops.ServiceMetrics{}
	unitOf := map[string]string{} // unit -> service
	var units []string
	for _, svc := range serviceNames(in) {
		m, ok := b.meta(in, svc)
		if !ok {
			continue
		}
		for _, u := range m.Units {
			if _, dup := unitOf[u]; !dup && unitRe.MatchString(u) {
				unitOf[u] = svc
				units = append(units, u)
			}
		}
	}
	if len(units) == 0 {
		return out
	}
	sort.Strings(units)
	argv := append([]string{systemctlBin, "show", "--property=Id,CPUUsageNSec,MemoryCurrent,NRestarts", "--"}, units...)
	r, err := b.exec(ctx, in.Name, argv, execOpts{})
	if err != nil || r.Code != 0 {
		return out
	}
	per := map[string]*ops.ServiceMetrics{}
	for _, block := range strings.Split(string(r.Stdout), "\n\n") {
		kv := map[string]string{}
		for _, l := range strings.Split(block, "\n") {
			if k, v, ok := strings.Cut(l, "="); ok {
				kv[k] = strings.TrimSpace(v)
			}
		}
		svc, ok := unitOf[kv["Id"]]
		if !ok {
			continue
		}
		m := per[svc]
		if m == nil {
			m = &ops.ServiceMetrics{Service: svc}
			per[svc] = m
		}
		m.CPUSeconds += float64(unitU64(kv["CPUUsageNSec"])) / 1e9
		m.MemoryUsedBytes += int64(unitU64(kv["MemoryCurrent"]))
		m.Restarts += int(unitU64(kv["NRestarts"]))
	}
	for _, m := range per {
		out = append(out, *m)
	}
	sort.Slice(out, func(i, j int) bool { return out[i].Service < out[j].Service })
	return out
}

// unitU64 reads a systemd counter; "[not set]", empty and the all-ones value are 0.
func unitU64(s string) uint64 {
	v, err := strconv.ParseUint(s, 10, 64)
	if err != nil || v == unsetU64 || v > 1<<62 {
		return 0
	}
	return v
}
