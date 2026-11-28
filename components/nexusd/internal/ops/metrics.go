package ops

// MaxMetricsCells bounds the cells list of metrics.sample.
const MaxMetricsCells = 500

// MetricsSampleArgs are the arguments of metrics.sample. An empty or missing
// list means every cell of the node.
type MetricsSampleArgs struct {
	Cells []string `json:"cells,omitempty"`
}

// Validate checks the cell names (c-<ulid>), the count and duplicates.
func (a MetricsSampleArgs) Validate() error {
	if len(a.Cells) > MaxMetricsCells {
		return invalid("at most %d cells", MaxMetricsCells)
	}
	seen := make(map[string]bool, len(a.Cells))
	for _, c := range a.Cells {
		if err := ValidName(c); err != nil {
			return err
		}
		if seen[c] {
			return invalid("duplicate cell in cells")
		}
		seen[c] = true
	}
	return nil
}

// NodeMetrics are the node values of metrics.sample (gauges, except the cumulative net counters).
type NodeMetrics struct {
	CPUPercent       float64 `json:"cpuPercent"`
	MemoryUsedBytes  int64   `json:"memoryUsedBytes"`
	MemoryTotalBytes int64   `json:"memoryTotalBytes"`
	DiskUsedBytes    int64   `json:"diskUsedBytes"`
	DiskTotalBytes   int64   `json:"diskTotalBytes"`
	NetInBytes       int64   `json:"netInBytes"`
	NetOutBytes      int64   `json:"netOutBytes"`
	// Load1, Load5, Load15 are the load averages of the node (additive; 0 when the host does not tell).
	Load1  float64 `json:"load1"`
	Load5  float64 `json:"load5"`
	Load15 float64 `json:"load15"`
}

// ServiceMetrics are the values of one service of a cell.
type ServiceMetrics struct {
	Service         string  `json:"service"`
	CPUSeconds      float64 `json:"cpuSeconds"`
	MemoryUsedBytes int64   `json:"memoryUsedBytes"`
	Restarts        int     `json:"restarts"`
}

// CellMetrics are the values of one cell; cpuSeconds and net* are cumulative.
type CellMetrics struct {
	Cell             string           `json:"cell"`
	CPUSeconds       float64          `json:"cpuSeconds"`
	MemoryUsedBytes  int64            `json:"memoryUsedBytes"`
	MemoryLimitBytes *int64           `json:"memoryLimitBytes"`
	DiskUsedBytes    int64            `json:"diskUsedBytes"`
	DiskLimitBytes   *int64           `json:"diskLimitBytes"`
	NetInBytes       int64            `json:"netInBytes"`
	NetOutBytes      int64            `json:"netOutBytes"`
	Services         []ServiceMetrics `json:"services"`
}

// MetricsSampleResult is the result of metrics.sample.
type MetricsSampleResult struct {
	Time  string        `json:"time"`
	Node  NodeMetrics   `json:"node"`
	Cells []CellMetrics `json:"cells"`
}
