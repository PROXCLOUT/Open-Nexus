package ops

import "regexp"

// Lokale KI in der Plattformzelle p-ai (contracts/nexusd-ops.md, "Lokale KI", ADR-0026).
// ai.runtime.set creates/updates/removes p-ai and installs Ollama from the pinned release artifact inside the cell;
// ai.runtime.status reports state and use; ai.model.pull/delete/list manage models inside p-ai with a fixed argument
// vector (no shell, the model name is validated by a strict pattern).

// Error codes of the local AI runtime.
const (
	CodeAiVersionUnknown   = "ai.version_unknown"
	CodeAiRuntimeNotReady  = "ai.runtime_not_ready"
	CodeAiChecksumMismatch = "ai.checksum_mismatch"
	CodeAiModelBusy        = "ai.model_busy"
	CodeAiModelNotFound    = "ai.model_not_found"
	CodeAiProvisionFailed  = "ai.provision_failed"
)

// Limits and defaults of the local AI runtime.
const (
	AiRuntimeVersion      = "0.40.18" // pinned default; nexusd knows the SHA-256 of the artifact per version and architecture
	AiPort                = 11434
	MinAiMemoryMB         = 512
	MaxAiMemoryMB         = 262144
	MinAiDiskGB           = 8 // the release archive (about 1.7 GB) is unpacked in the cell
	MaxAiDiskGB           = 2000
	MaxAiCPUs             = 64
	MaxAiKeepAliveMinutes = 1440
	MaxAiAllowCells       = 50
	aiModelSegment        = `[a-z0-9][a-z0-9_-]{0,38}`
	aiModelNameLen        = 128
)

var aiStatus = map[string]int{
	CodeAiVersionUnknown:  400,
	CodeAiRuntimeNotReady: 409, CodeAiModelBusy: 409, CodeAiModelNotFound: 404,
	CodeAiChecksumMismatch: 502, CodeAiProvisionFailed: 502,
}

func init() {
	for k, v := range aiStatus {
		securityStatus[k] = v
	}
}

// aiModel: [namespace/]name[:tag], lower case, no host part (a dot is not allowed in the namespace), so a name never points to another registry.
var aiModel = regexp.MustCompile(`^(` + aiModelSegment + `/)?[a-z0-9][a-z0-9._-]{0,62}(:[A-Za-z0-9][A-Za-z0-9._-]{0,62})?$`)

// AiLimits are the resource limits of p-ai.
type AiLimits struct {
	MemoryMB         int `json:"memoryMB"`
	DiskGB           int `json:"diskGB"`
	CPUs             int `json:"cpus"`
	KeepAliveMinutes int `json:"keepAliveMinutes"`
}

// Validate checks the ranges.
func (l AiLimits) Validate() error {
	if l.MemoryMB < MinAiMemoryMB || l.MemoryMB > MaxAiMemoryMB {
		return invalid("limits.memoryMB must be %d-%d", MinAiMemoryMB, MaxAiMemoryMB)
	}
	if l.DiskGB < MinAiDiskGB || l.DiskGB > MaxAiDiskGB {
		return invalid("limits.diskGB must be %d-%d", MinAiDiskGB, MaxAiDiskGB)
	}
	if l.CPUs < 1 || l.CPUs > MaxAiCPUs {
		return invalid("limits.cpus must be 1-%d", MaxAiCPUs)
	}
	if l.KeepAliveMinutes < 0 || l.KeepAliveMinutes > MaxAiKeepAliveMinutes {
		return invalid("limits.keepAliveMinutes must be 0-%d", MaxAiKeepAliveMinutes)
	}
	return nil
}

// AiRuntimeSetArgs are the arguments of ai.runtime.set.
type AiRuntimeSetArgs struct {
	Enabled bool `json:"enabled"`
	// Version is the pinned Ollama release (empty: AiRuntimeVersion); only versions nexusd knows the checksum of are accepted.
	Version string   `json:"version,omitempty"`
	Limits  AiLimits `json:"limits"`
	// AllowCells are project cells (c-<ulid>) that may reach Ollama (port 11434). Default empty: no project cell can.
	AllowCells []string `json:"allowCells,omitempty"`
}

// Validate checks version, limits and the allowed cells.
func (a AiRuntimeSetArgs) Validate() error {
	if a.Version != "" && !platformVersion.MatchString(a.Version) {
		return invalid("invalid version")
	}
	if err := a.Limits.Validate(); err != nil {
		return err
	}
	if len(a.AllowCells) > MaxAiAllowCells {
		return invalid("allowCells has at most %d entries", MaxAiAllowCells)
	}
	for _, c := range a.AllowCells {
		if !cellName.MatchString(c) {
			return invalid("allowCells must be project cell names")
		}
	}
	return nil
}

// AiRuntimeStatus is the result of ai.runtime.set and ai.runtime.status.
type AiRuntimeStatus struct {
	State        string   `json:"state"` // absent | installing | ready | stopped | error
	Version      string   `json:"version"`
	Address      string   `json:"address"` // the address of p-ai ("" while absent)
	Port         int      `json:"port"`
	Error        string   `json:"error,omitempty"` // error code of the last failed installation
	Limits       AiLimits `json:"limits"`
	MemoryUsedMB int      `json:"memoryUsedMB"`
	DiskUsedGB   float64  `json:"diskUsedGB"`
	LoadedModels []string `json:"loadedModels"`
	AllowCells   []string `json:"allowCells"`
	Changed      bool     `json:"changed"`
}

// AiModelArgs are the arguments of ai.model.pull and ai.model.delete.
type AiModelArgs struct {
	Name string `json:"name"`
}

// Validate checks the model name against the strict pattern.
func (a AiModelArgs) Validate() error {
	if !ValidAiModel(a.Name) {
		return invalid("model name must be [namespace/]name[:tag] in lower case")
	}
	return nil
}

// ValidAiModel reports whether name passes the model name pattern.
func ValidAiModel(name string) bool { return len(name) <= aiModelNameLen && aiModel.MatchString(name) }

// AiModel is one model of ai.model.list.
type AiModel struct {
	Name      string `json:"name"`
	State     string `json:"state"` // pulling | ready | failed
	SizeBytes int64  `json:"sizeBytes"`
	Loaded    bool   `json:"loaded"`
	Error     string `json:"error,omitempty"`
}

// AiModelList is the result of ai.model.list.
type AiModelList struct {
	Models []AiModel `json:"models"`
}

// AiModelResult is the result of ai.model.pull (the pull runs in the background, watch ai.model.list) and ai.model.delete.
type AiModelResult struct {
	Name  string `json:"name"`
	State string `json:"state"` // pulling | deleted
}

func init() {
	ai := func(any) (string, string) { return "cell", "p-ai" }
	def[AiRuntimeSetArgs]("ai.runtime.set", Spec{Resource: ai})
	def[NoArgs]("ai.runtime.status", Spec{Resource: ai})
	def[AiModelArgs]("ai.model.pull", Spec{Resource: ai})
	def[AiModelArgs]("ai.model.delete", Spec{Resource: ai})
	def[NoArgs]("ai.model.list", Spec{Resource: ai})
}
