package ops

import "regexp"

// workload.deploy with "stack" (contracts/nexusd-ops.md, "workload.deploy mit Stack"): the shapes and the checks that need no host.

var (
	commitSHA   = regexp.MustCompile(`^[0-9a-f]{40}$`)
	composeName = regexp.MustCompile(`^[a-z][a-z0-9-]{0,30}$`)
	stackVolume = regexp.MustCompile(`^[a-z0-9][a-z0-9_-]{0,62}$`)
	stackHost   = regexp.MustCompile(`^[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?$`)
)

// MaxStackServices is the limit of services in a stack (ADR-0030 4.3).
const MaxStackServices = 12

// StackDeploy is the "stack" field of workload.deploy (kind app, runtime compose).
type StackDeploy struct {
	ID            string                      `json:"id"`
	Ref           string                      `json:"ref"` // ref name the commit comes from; checked against the approved ref rule
	Commit        string                      `json:"commit"`
	ComposeSHA256 string                      `json:"composeSha256"`
	Services      map[string]StackServiceSpec `json:"services"`
	Volumes       map[string]StackVolumeSpec  `json:"volumes"`
	Egress        []string                    `json:"egress"`
	BuildHosts    []string                    `json:"buildHosts"`
}

// StackServiceSpec is what the operator decided for one compose service (limits are mandatory).
type StackServiceSpec struct {
	Limits      Limits            `json:"limits"`
	RoutePort   int               `json:"routePort,omitempty"`
	PublicPorts []StackPublicPort `json:"publicPorts,omitempty"`
	Health      *StackHealth      `json:"health,omitempty"`
}

// StackPublicPort assigns a typed public port to a container port (checked here; the port table integration is phase 2).
type StackPublicPort struct {
	ContainerPort int    `json:"containerPort"`
	PublicPort    int    `json:"publicPort"`
	Proto         string `json:"proto"`
}

// StackHealth is the external health check of a service (x-opennexus health shape): http path + port, or tcp port.
type StackHealth struct {
	HTTP string `json:"http,omitempty"`
	Port int    `json:"port,omitempty"`
	TCP  int    `json:"tcp,omitempty"`
}

// StackVolumeSpec sizes one compose volume.
type StackVolumeSpec struct {
	SizeGB int `json:"sizeGB"`
}

// Validate checks every field of the stack part of a deploy (shape only; the compose file is compared in the backend).
func (s StackDeploy) Validate() error {
	if err := ValidStackID(s.ID); err != nil {
		return err
	}
	if err := validRef(s.Ref); err != nil {
		return err
	}
	if !commitSHA.MatchString(s.Commit) {
		return invalid("stack.commit must be a 40 hex commit SHA")
	}
	if !sha256Hex.MatchString(s.ComposeSHA256) {
		return invalid("stack.composeSha256 must be 64 hex characters")
	}
	if len(s.Services) < 1 || len(s.Services) > MaxStackServices {
		return invalid("stack.services needs 1 to %d services", MaxStackServices)
	}
	for name, sv := range s.Services {
		if !composeName.MatchString(name) {
			return invalid("invalid compose service name in stack.services")
		}
		if err := sv.Limits.Validate(); err != nil {
			return err
		}
		if sv.RoutePort < 0 || sv.RoutePort > 65535 {
			return invalid("stack.services.%s.routePort out of range", name)
		}
		if len(sv.PublicPorts) > MaxServicePorts {
			return Errorf(CodePortsForbidden, "at most %d public ports", MaxServicePorts)
		}
		for _, p := range sv.PublicPorts {
			if p.Proto != "tcp" && p.Proto != "udp" || p.ContainerPort < 1 || p.ContainerPort > 65535 || p.PublicPort < 1 || p.PublicPort > 65535 {
				return invalid("invalid publicPorts entry")
			}
			if ReservedPublicPort(p.PublicPort) {
				return Errorf(CodePortsForbidden, "public port %d is reserved", p.PublicPort)
			}
			if TargetPortForbidden(p.Proto, p.ContainerPort) {
				return Errorf(CodePortTargetForbidden, "container port %d may not be published", p.ContainerPort)
			}
		}
		if h := sv.Health; h != nil {
			switch {
			case h.TCP != 0 && (h.HTTP != "" || h.Port != 0):
				return invalid("health.tcp excludes http and port")
			case h.TCP != 0:
				if h.TCP < 1 || h.TCP > 65535 {
					return invalid("health.tcp out of range")
				}
			case !healthPath.MatchString(h.HTTP) || h.Port < 1 || h.Port > 65535:
				return invalid("health needs {http: /path, port} or {tcp: port}")
			}
		}
	}
	if len(s.Volumes) > MaxImageVolumes*MaxStackServices {
		return invalid("too many stack volumes")
	}
	for name, v := range s.Volumes {
		if !stackVolume.MatchString(name) || v.SizeGB < 1 || v.SizeGB > 4096 {
			return Errorf(CodeVolumeInvalid, "stack volume %q needs sizeGB 1-4096", name)
		}
	}
	if err := ValidateEgressAllow(s.Egress); err != nil {
		return err
	}
	if len(s.BuildHosts) > 16 {
		return invalid("too many buildHosts")
	}
	for _, h := range s.BuildHosts {
		if !stackHost.MatchString(h) || ForbiddenEgressHost(h) {
			return invalid("invalid buildHosts entry")
		}
	}
	return nil
}

// validateStack checks what a deploy with "stack" adds to DeployArgs (called by DeployArgs.Validate): only kind app with runtime
// compose; the source is the repository and the COMMIT of the approved ref; no exceptions; the nested env names compose services
// of the stack; none of the fields of the other runtimes.
func (a DeployArgs) validateStack() error {
	if a.Kind != "app" || a.Runtime != "compose" {
		return opInvalid("stack is only allowed for kind app with runtime compose")
	}
	if a.Source == nil || !commitSHA.MatchString(a.Source.Ref) {
		return invalid("a stack deploy needs source.ref as a 40 hex commit SHA")
	}
	if a.Source.Ref != a.Stack.Commit {
		return invalid("source.ref and stack.commit differ")
	}
	if len(a.PolicyExceptions) != 0 {
		return opInvalid("policyExceptions never apply to stacks")
	}
	if a.imageFieldsSet() || a.Port != nil || a.HealthCheck != nil || a.Catalog != nil || a.Php != nil || a.Node != nil || a.Binary != nil {
		return opInvalid("a stack deploy takes no port, healthCheck, ports, volumes, limits, egress or upstream of its own: they are per service in stack")
	}
	if err := a.Stack.Validate(); err != nil {
		return err
	}
	if a.Env.Flat != nil {
		return invalid("a stack deploy needs env per compose service")
	}
	for svc := range a.Env.Nested {
		if _, ok := a.Stack.Services[svc]; !ok {
			return invalid("env names the compose service %q, which is not in stack.services", svc)
		}
	}
	return nil
}

// ValidComposeService checks the optional composeService of workload.* (empty = the whole stack).
func ValidComposeService(name string) error {
	if name != "" && !composeName.MatchString(name) {
		return invalid("invalid composeService")
	}
	return nil
}

// StackServiceResult is one entry of services in the result of a stack deploy.
type StackServiceResult struct {
	Name     string `json:"name"`
	Instance string `json:"instance"`
	Digest   string `json:"digest"`
	Healthy  bool   `json:"healthy"`
}

// StackServiceState is one compose service in the status of a stack.
type StackServiceState struct {
	Name     string `json:"name"`
	Instance string `json:"instance"`
	State    string `json:"state"`
	Health   string `json:"health"`
	Restarts int    `json:"restarts"`
}

// StackLimitsSum is the sum of the limits of all services (for the quota; the control plane computes the same before it asks).
func (s StackDeploy) StackLimitsSum() Limits {
	var sum Limits
	for _, sv := range s.Services {
		sum.CPU += sv.Limits.CPU
		sum.MemoryMB += sv.Limits.MemoryMB
		sum.DiskGB += sv.Limits.DiskGB
	}
	return sum
}
