package incus

import (
	"bufio"
	"bytes"
	"context"
	"fmt"
	"net/http"
	"net/url"
	"os"
	"path/filepath"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// metrics.sample: read-only; the only process is the fixed `systemctl show` call per cell. Node values come from
// /proc (ProcDir) and the Incus storage pool, per-cell values from the Incus
// instance state. Per-service values come from the systemd units inside the cell
// (metrics_services.go: one fixed `systemctl show` call per running cell).

type cpuTimes struct {
	total, idle uint64
	valid       bool
}

func (b *Backend) procDir() string {
	if b.ProcDir != "" {
		return b.ProcDir
	}
	return "/proc"
}

// MetricsSample samples the node and the cells managed by nexusd.
func (b *Backend) MetricsSample(ctx context.Context, a ops.MetricsSampleArgs) (ops.MetricsSampleResult, error) {
	out := ops.MetricsSampleResult{Time: time.Now().UTC().Format(time.RFC3339), Cells: []ops.CellMetrics{}}
	node, err := b.nodeMetrics(ctx)
	if err != nil {
		return out, err
	}
	out.Node = node
	b.duMu.Lock()
	b.duRefreshed = 0
	b.duMu.Unlock()
	want := map[string]bool{}
	for _, c := range a.Cells {
		want[c] = true
	}
	all, err := b.instances(ctx)
	if err != nil {
		return out, err
	}
	for _, in := range all {
		if in.Config[keyIsol] == "" || (len(want) > 0 && !want[in.Name]) { // only cells of nexusd
			continue
		}
		cm, err := b.cellMetrics(ctx, in)
		if err != nil {
			return out, err
		}
		out.Cells = append(out.Cells, cm)
	}
	sort.Slice(out.Cells, func(i, j int) bool { return out.Cells[i].Cell < out.Cells[j].Cell })
	return out, nil
}

// incusState is the part of GET /1.0/instances/<name>/state that is used.
type incusState struct {
	CPU struct {
		Usage int64 `json:"usage"` // ns
	} `json:"cpu"`
	Memory struct {
		Usage int64 `json:"usage"`
	} `json:"memory"`
	Disk map[string]struct {
		Usage int64 `json:"usage"`
	} `json:"disk"`
	Network map[string]struct {
		Counters struct {
			BytesReceived int64 `json:"bytes_received"`
			BytesSent     int64 `json:"bytes_sent"`
		} `json:"counters"`
	} `json:"network"`
}

func (b *Backend) cellMetrics(ctx context.Context, in instance) (ops.CellMetrics, error) {
	cm := ops.CellMetrics{Cell: in.Name, Services: []ops.ServiceMetrics{}}
	if v := parseSize(in.Config["limits.memory"]); v > 0 {
		cm.MemoryLimitBytes = &v
	}
	if v := parseSize(in.ExpandedDevices["root"]["size"]); v > 0 {
		cm.DiskLimitBytes = &v
	}
	if in.Status != "Running" { // a stopped instance has no counters
		return cm, nil
	}
	var st incusState
	if err := b.do(ctx, http.MethodGet, "/1.0/instances/"+url.PathEscape(in.Name)+"/state", nil, &st); err != nil {
		return cm, err
	}
	cm.CPUSeconds = float64(st.CPU.Usage) / 1e9
	cm.MemoryUsedBytes = st.Memory.Usage
	cm.DiskUsedBytes = b.cellDiskUsed(ctx, in.Name, st.Disk["root"].Usage)
	eth := st.Network["eth0"].Counters
	cm.NetInBytes, cm.NetOutBytes = eth.BytesReceived, eth.BytesSent
	cm.Services = b.serviceMetrics(ctx, in)
	return cm, nil
}

// parseSize reads an Incus size ("512MiB", "5GiB", "1024"); 0 if unset/unknown.
func parseSize(s string) int64 {
	s = strings.TrimSpace(s)
	i := strings.IndexFunc(s, func(r rune) bool { return r < '0' || r > '9' })
	num, unit := s, ""
	if i >= 0 {
		num, unit = s[:i], s[i:]
	}
	n, err := strconv.ParseInt(num, 10, 64)
	if err != nil || n < 0 {
		return 0
	}
	mult := map[string]int64{"": 1, "B": 1, "KiB": 1 << 10, "MiB": 1 << 20, "GiB": 1 << 30, "TiB": 1 << 40}
	m, ok := mult[unit]
	if !ok {
		return 0
	}
	return n * m
}

func (b *Backend) nodeMetrics(ctx context.Context) (ops.NodeMetrics, error) {
	var n ops.NodeMetrics
	var err error
	if n.CPUPercent, err = b.cpuPercent(); err != nil {
		return n, err
	}
	if n.MemoryTotalBytes, n.MemoryUsedBytes, err = readMeminfo(filepath.Join(b.procDir(), "meminfo")); err != nil {
		return n, err
	}
	if n.NetInBytes, n.NetOutBytes, err = readNetDev(filepath.Join(b.procDir(), "net", "dev"), b.bridge()); err != nil {
		return n, err
	}
	n.Load1, n.Load5, n.Load15 = readLoadavg(filepath.Join(b.procDir(), "loadavg"))
	var res struct {
		Space struct {
			Used  int64 `json:"used"`
			Total int64 `json:"total"`
		} `json:"space"`
	}
	pool := b.Pool
	if pool == "" {
		pool = "default"
	}
	if err := b.do(ctx, http.MethodGet, "/1.0/storage-pools/"+url.PathEscape(pool)+"/resources", nil, &res); err != nil {
		return n, err
	}
	n.DiskUsedBytes, n.DiskTotalBytes = res.Space.Used, res.Space.Total
	return n, nil
}

func (b *Backend) bridge() string {
	if b.Network == "" {
		return "nexusbr0"
	}
	return b.Network
}

// cpuPercent is the busy share since the previous call (since boot for the first one).
func (b *Backend) cpuPercent() (float64, error) {
	cur, err := readCPUTimes(filepath.Join(b.procDir(), "stat"))
	if err != nil {
		return 0, err
	}
	b.cpuMu.Lock()
	defer b.cpuMu.Unlock()
	last := b.cpuLast
	b.cpuLast = cur
	if !last.valid {
		last = cpuTimes{}
	}
	if cur.total <= last.total || cur.idle < last.idle {
		return 0, nil
	}
	dt, di := cur.total-last.total, cur.idle-last.idle
	if di > dt {
		di = dt
	}
	return float64(dt-di) * 100 / float64(dt), nil
}

func readCPUTimes(path string) (cpuTimes, error) {
	data, err := os.ReadFile(path)
	if err != nil {
		return cpuTimes{}, err
	}
	for _, l := range strings.Split(string(data), "\n") {
		f := strings.Fields(l)
		if len(f) < 5 || f[0] != "cpu" {
			continue
		}
		var c cpuTimes
		for i, s := range f[1:] {
			if i >= 8 { // guest times are already part of user/nice
				break
			}
			v, err := strconv.ParseUint(s, 10, 64)
			if err != nil {
				return cpuTimes{}, fmt.Errorf("%s: bad cpu line", path)
			}
			c.total += v
			if i == 3 || i == 4 { // idle, iowait
				c.idle += v
			}
		}
		c.valid = true
		return c, nil
	}
	return cpuTimes{}, fmt.Errorf("%s: no cpu line", path)
}

func readMeminfo(path string) (total, used int64, err error) {
	data, err := os.ReadFile(path)
	if err != nil {
		return 0, 0, err
	}
	var avail int64
	var haveT, haveA bool
	for _, l := range strings.Split(string(data), "\n") {
		var v int64
		switch {
		case strings.HasPrefix(l, "MemTotal:"):
			_, e := fmt.Sscanf(l, "MemTotal: %d kB", &v)
			total, haveT = v<<10, e == nil
		case strings.HasPrefix(l, "MemAvailable:"):
			_, e := fmt.Sscanf(l, "MemAvailable: %d kB", &v)
			avail, haveA = v<<10, e == nil
		}
	}
	if !haveT || !haveA || avail > total {
		return 0, 0, fmt.Errorf("%s: MemTotal/MemAvailable not readable", path)
	}
	return total, total - avail, nil
}

// readNetDev sums received/sent bytes of all interfaces except lo and skip.
func readNetDev(path, skip string) (in, out int64, err error) {
	data, err := os.ReadFile(path)
	if err != nil {
		return 0, 0, err
	}
	sc := bufio.NewScanner(bytes.NewReader(data))
	for sc.Scan() {
		name, rest, ok := strings.Cut(sc.Text(), ":")
		name = strings.TrimSpace(name)
		if !ok || name == "lo" || name == skip {
			continue
		}
		f := strings.Fields(rest)
		if len(f) < 9 {
			continue
		}
		rx, e1 := strconv.ParseInt(f[0], 10, 64)
		tx, e2 := strconv.ParseInt(f[8], 10, 64)
		if e1 != nil || e2 != nil {
			continue
		}
		in += rx
		out += tx
	}
	return in, out, nil
}

// readLoadavg reads the 1, 5 and 15 minute load; a missing or odd file is 0 (the load is a nice-to-have, never a reason to fail the sample).
func readLoadavg(path string) (l1, l5, l15 float64) {
	data, err := os.ReadFile(path)
	if err != nil {
		return 0, 0, 0
	}
	f := strings.Fields(string(data))
	if len(f) < 3 {
		return 0, 0, 0
	}
	l1, _ = strconv.ParseFloat(f[0], 64)
	l5, _ = strconv.ParseFloat(f[1], 64)
	l15, _ = strconv.ParseFloat(f[2], 64)
	return l1, l5, l15
}
