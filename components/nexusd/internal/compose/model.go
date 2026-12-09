// Package compose is the strict, typed model of the Compose subset that nexusd accepts for operator stacks (ADR-0030 section 3,
// contracts/nexusd-ops.md "Eigene Compose-Stacks").
//
// nexusd parses the Compose file of a stack revision itself (every layer holds on its own; the control plane checks the same for
// display, nexusd decides). The reader is the fail-closed YAML reader of package ops (no anchors, aliases, merge keys, tags,
// duplicate keys, tabs, multiple documents; at most 256 KiB). Every key that is not expressly supported is a policy violation
// (compose.unsupported_key or a more specific rule) with its path; a value that is malformed is args.invalid. There are no
// policyExceptions for stacks. Nothing in this package touches the host: it only turns text into a Stack or refuses it.
package compose

import "time"

// Limits of the stack model (ADR-0030 section 4.3, operator decision 8).
const (
	MaxServices          = 12
	MaxSpecBytes         = 256 << 10
	MaxArgs              = 256      // command, entrypoint, healthcheck test
	MaxArgLen            = 4096     // one argument
	MaxArgsTotal         = 64 << 10 // all arguments of one vector
	MaxEnv               = 128      // variables of one service
	MaxEnvValue          = 4096
	MaxPorts             = 32 // ports plus expose of one service
	MaxPortRange         = 1024
	MaxVolumesPerService = 16
	MaxAliases           = 8
	MaxBuildArgs         = 64
	MaxEnvFiles          = 8
	DefaultVolumeSizeGB  = 5
	MaxVolumeSizeGB      = 4096
	MaxStopGrace         = 120 * time.Second
	MinCPUs              = 0.01
	MaxCPUs              = 64
	MinMemoryBytes       = int64(16) << 20
	MaxMemoryBytes       = int64(256) << 30
)

// Healthcheck bounds (ADR-0030 3.1: "mit Ober- und Untergrenzen") and the Compose defaults.
const (
	MinHealthInterval     = time.Second
	MaxHealthInterval     = 10 * time.Minute
	MinHealthTimeout      = time.Second
	MaxHealthTimeout      = 5 * time.Minute
	MaxHealthStartPeriod  = 30 * time.Minute
	MaxHealthRetries      = 50
	DefaultHealthInterval = 30 * time.Second
	DefaultHealthTimeout  = 30 * time.Second
	DefaultHealthRetries  = 3
)

// Stack is a parsed and checked Compose file. Services are sorted by name; StartOrder follows depends_on.
type Stack struct {
	Services   []*Service `json:"services"`
	Volumes    []*Volume  `json:"volumes"`
	Network    string     `json:"network,omitempty"` // name of the one declared network ("" = the implicit default network)
	StartOrder []string   `json:"startOrder"`
	// Ignored lists security-neutral keys that were read and dropped (labels, container_name, ...), for the panel ("ignoriert").
	Ignored []string `json:"ignored"`
}

// Service is one Compose service; it becomes one OCI instance (ADR-0030 section 4).
type Service struct {
	Name string `json:"name"`
	// Image is the reference as written ("postgres:16", "ghcr.io/o/r@sha256:..."). With Build set it is only a display name.
	Image       string   `json:"image,omitempty"`
	ImageRef    *Image   `json:"imageRef,omitempty"` // parsed Image; nil when Build is set
	Build       *Build   `json:"build,omitempty"`
	Command     []string `json:"command,omitempty"`
	HasCommand  bool     `json:"hasCommand,omitempty"` // command was given (an empty list clears the image's CMD)
	Entrypoint  []string `json:"entrypoint,omitempty"`
	HasEntry    bool     `json:"hasEntrypoint,omitempty"`
	Environment []EnvVar `json:"environment"`
	// EnvFiles are names of variable sets in the panel (never files read from the repository, ADR-0030 section 5).
	EnvFiles    []string      `json:"envFiles,omitempty"`
	Ports       []Port        `json:"ports"`
	Expose      []Port        `json:"expose"`
	Mounts      []Mount       `json:"mounts"`
	DependsOn   []Dependency  `json:"dependsOn"`
	Healthcheck *Healthcheck  `json:"healthcheck,omitempty"`
	Restart     string        `json:"restart"` // no | always | on-failure | unless-stopped
	RestartMax  int           `json:"restartMax,omitempty"`
	User        *User         `json:"user,omitempty"`
	WorkingDir  string        `json:"workingDir,omitempty"`
	Aliases     []string      `json:"aliases"`
	CPUs        float64       `json:"cpus,omitempty"`        // 0 = panel default
	MemoryBytes int64         `json:"memoryBytes,omitempty"` // 0 = panel default
	StopGrace   time.Duration `json:"stopGrace,omitempty"`
	StopSignal  string        `json:"stopSignal,omitempty"`
	Health      *ExtHealth    `json:"health,omitempty"` // x-opennexus.services.<name>.health
	WebPort     int           `json:"webPort,omitempty"`
	Ignored     []string      `json:"-"`
}

// Image is a pulled image reference, split the way the registry client of nexusd sees it (registry allowlist of ADR-0028).
type Image struct {
	Registry string `json:"registry"`
	Repo     string `json:"repo"`
	Tag      string `json:"tag,omitempty"`
	Digest   string `json:"digest,omitempty"`
}

// Build is a build of an own Dockerfile from the repository (ADR-0030 4.2).
type Build struct {
	Context    string            `json:"context"`    // relative, normalized, "." for the repository root
	Dockerfile string            `json:"dockerfile"` // relative to the context
	Args       map[string]string `json:"args"`       // not secret, shown in the panel
	Target     string            `json:"target,omitempty"`
}

// EnvVar is one variable. Value may contain ${VAR} and ${VAR:-default} (resolved from the stack's variable store by Interpolate);
// Ref is set for the list form "- KEY" without "=": the value is the stack variable of the same name.
type EnvVar struct {
	Name  string `json:"name"`
	Value string `json:"value,omitempty"`
	Ref   bool   `json:"ref,omitempty"`
}

// Port is a declaration (nothing is published by Compose; the operator assigns routes and public ports in the panel).
type Port struct {
	ContainerFrom int    `json:"containerFrom"`
	ContainerTo   int    `json:"containerTo"`
	HostFrom      int    `json:"hostFrom,omitempty"` // as written; only a hint for the panel
	HostTo        int    `json:"hostTo,omitempty"`
	HostIP        string `json:"hostIp,omitempty"`
	Proto         string `json:"proto"`    // tcp | udp
	Internal      bool   `json:"internal"` // bound to 127.0.0.1: only inside the stack
}

// Mount is a named volume mounted into a service.
type Mount struct {
	Volume   string `json:"volume"`
	Path     string `json:"path"`
	ReadOnly bool   `json:"readOnly,omitempty"`
}

// Dependency is one depends_on entry.
type Dependency struct {
	Service   string `json:"service"`
	Condition string `json:"condition"` // service_started | service_healthy
}

// Healthcheck is the exec form only (["CMD", ...]); CMD-SHELL is refused (operator decision 5).
type Healthcheck struct {
	Disable     bool          `json:"disable,omitempty"`
	Test        []string      `json:"test,omitempty"` // argument vector without the leading "CMD"
	Interval    time.Duration `json:"interval"`
	Timeout     time.Duration `json:"timeout"`
	StartPeriod time.Duration `json:"startPeriod"`
	Retries     int           `json:"retries"`
}

// User is the numeric user of a service. GID is nil when the file gives none; nexusd then sets the group explicitly itself
// (Phase-0 finding "exec --user N without a group runs as gid 0").
type User struct {
	UID int  `json:"uid"`
	GID *int `json:"gid,omitempty"`
}

// ExtHealth is the external health check of x-opennexus (run by nexusd from outside the instance).
type ExtHealth struct {
	HTTPPath string `json:"http,omitempty"`
	Port     int    `json:"port,omitempty"`
	TCP      int    `json:"tcp,omitempty"`
}

// Volume is a top-level named volume: one Incus custom volume with a mandatory size, used by exactly one service.
type Volume struct {
	Name    string `json:"name"`
	SizeGB  int    `json:"sizeGB"`
	SizeSet bool   `json:"sizeSet"` // from x-opennexus; otherwise the default (the panel may override)
	UsedBy  string `json:"usedBy,omitempty"`
}

// Service returns the service with this name or nil.
func (s *Stack) Service(name string) *Service {
	for _, sv := range s.Services {
		if sv.Name == name {
			return sv
		}
	}
	return nil
}
