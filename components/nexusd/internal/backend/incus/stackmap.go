package incus

import (
	"fmt"
	"sort"
	"strconv"
	"strings"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/compose"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/registry"
)

// Mapping of a compose service onto the pieces of its Incus instance (ADR-0030 3.1 and 4). Pure functions: nothing here talks to
// Incus. Every value that ends up in the instance config goes through serviceBody/checkServiceInstance afterwards.

// stackEnv builds the environment of one service. vars are the variables the control plane assigned to this service (env per
// compose service, from the variable store, never from the repository). Precedence as in Compose: the variables of the sets
// (env_file) first, the `environment` entries of the file over them; `${NAME}` and `${NAME:-default}` read vars only (never the
// server's environment); the list form "- NAME" passes the variable of the same name if there is one.
//
// A `${NAME}` without a default that vars does not hold is NOT silently empty (fail closed): the second result lists such names,
// the deploy refuses the whole stack with stack.variables_missing. A variable that is set to an empty value counts as provided.
func stackEnv(sv *compose.Service, vars map[string]string) (map[string]string, []string, error) {
	out := map[string]string{}
	for k, v := range vars {
		out[k] = v
	}
	lookup := func(name string) (string, bool) { v, ok := vars[name]; return v, ok }
	var missing []string
	for _, e := range sv.Environment {
		switch {
		case e.Ref:
			if v, ok := vars[e.Name]; ok {
				out[e.Name] = v
			}
		default:
			v, miss, err := compose.InterpolateStrict(e.Value, lookup)
			if err != nil {
				return nil, nil, ops.Errorf(ops.CodeArgsInvalid, "services.%s.environment.%s: %v", sv.Name, e.Name, err)
			}
			missing = append(missing, miss...)
			out[e.Name] = v
		}
	}
	if len(out) > compose.MaxEnv {
		return nil, nil, ops.Errorf(ops.CodeArgsInvalid, "services.%s: more than %d environment variables", sv.Name, compose.MaxEnv)
	}
	return out, missing, nil
}

// missingVariables is the refusal for names `${NAME}` needs but the variable store of the stack does not hold: one error that
// lists every service.NAME at once (the operator fixes them in one go), never a value.
func missingVariables(missing []string) error {
	sort.Strings(missing)
	e := ops.Errorf(ops.CodeStackVariablesMissing, "the variable store of the stack lacks %d variable(s) that the compose file uses without a default: %s", len(missing), strings.Join(missing, ", "))
	e.Params = map[string]any{"variables": strings.Join(missing, ",")}
	return e
}

// stackUser maps compose `user: uid[:gid]` onto oci.uid and oci.gid. The group is always explicit (phase-0 finding: without a group
// a process runs with gid 0): the file's gid, else the gid the image declares for this uid, else the uid itself.
func stackUser(u *compose.User, imageUser string) (uid, gid *int) {
	if u == nil {
		return nil, nil
	}
	id := u.UID
	g := id
	if u.GID != nil {
		g = *u.GID
	} else if us, gs, ok := strings.Cut(imageUser, ":"); ok {
		if n, err := strconv.Atoi(us); err == nil && n == id {
			if m, err := strconv.Atoi(gs); err == nil && m >= 0 && m <= 65535 {
				g = m
			}
		}
	}
	return &id, &g
}

// stackMounts turns the named volumes of a service into attachments (the volume names are filled in by the deploy) and runs the
// path rules of ADR-0028 2.1 once more on the finished list.
func stackMounts(sv *compose.Service, sizes map[string]int) ([]volAttach, []ops.ImageVolume, error) {
	var att []volAttach
	var vols []ops.ImageVolume
	for _, m := range sv.Mounts {
		sz, ok := sizes[m.Volume]
		if !ok {
			return nil, nil, ops.Errorf(ops.CodeVolumeInvalid, "services.%s: volume %q has no size in stack.volumes", sv.Name, m.Volume)
		}
		att = append(att, volAttach{Vol: m.Volume, Path: m.Path, ReadOnly: m.ReadOnly})
		vols = append(vols, ops.ImageVolume{Name: m.Volume, Path: m.Path, SizeGB: sz})
	}
	if err := ops.ValidateVolumes(vols); err != nil {
		return nil, nil, err
	}
	return att, vols, nil
}

// stackCommand is oci.entrypoint of a service ("" = the image decides). See entrypointString.
func stackCommand(sv *compose.Service, img registry.Image) (string, error) {
	argv, override := effectiveCommand(sv.HasEntry, sv.Entrypoint, sv.HasCommand, sv.Command, img.Entrypoint, img.Cmd)
	if !override {
		return "", nil
	}
	return entrypointString(argv, "services."+sv.Name+".command")
}

// dnsRecords names every service and alias of the stack with its address.
func stackDNSRecords(stack *compose.Stack, ips map[string]string) ([]dnsRecord, error) {
	var out []dnsRecord
	for _, sv := range stack.Services {
		ip, ok := ips[sv.Name]
		if !ok {
			return nil, fmt.Errorf("service %s has no address", sv.Name)
		}
		a, err := parseStackAddr(ip)
		if err != nil {
			return nil, err
		}
		out = append(out, dnsRecord{Name: sv.Name, IP: a})
		for _, al := range sv.Aliases {
			out = append(out, dnsRecord{Name: al, IP: a})
		}
	}
	return out, nil
}

// stackNames lists the service names of a stack in the order they start (depends_on); services the order misses (cannot happen after
// Parse) are appended sorted, so no service is ever skipped silently.
func stackOrder(stack *compose.Stack) []string {
	seen := map[string]bool{}
	var out []string
	for _, n := range stack.StartOrder {
		if stack.Service(n) != nil && !seen[n] {
			seen[n] = true
			out = append(out, n)
		}
	}
	var rest []string
	for _, sv := range stack.Services {
		if !seen[sv.Name] {
			rest = append(rest, sv.Name)
		}
	}
	sort.Strings(rest)
	return append(out, rest...)
}

// stackHealth is what nexusd runs against a service after the start: the external check of the operator (stack.services) over the
// x-opennexus one of the file, else the exec check of the file, else "the instance runs".
type stackHC struct {
	Test        []string `json:"test,omitempty"` // argument vector, no shell
	IntervalS   int      `json:"intervalS,omitempty"`
	TimeoutS    int      `json:"timeoutS,omitempty"`
	StartPeriod int      `json:"startPeriodS,omitempty"`
	Retries     int      `json:"retries,omitempty"`
}

func stackHealthOf(sv *compose.Service, spec ops.StackServiceSpec) (*ops.StackHealth, *stackHC) {
	var ext *ops.StackHealth
	switch {
	case spec.Health != nil:
		h := *spec.Health
		ext = &h
	case sv.Health != nil && (sv.Health.TCP != 0 || sv.Health.Port != 0):
		ext = &ops.StackHealth{HTTP: sv.Health.HTTPPath, Port: sv.Health.Port, TCP: sv.Health.TCP}
	}
	hc := sv.Healthcheck
	if ext != nil || hc == nil || hc.Disable || len(hc.Test) == 0 {
		return ext, nil
	}
	return nil, &stackHC{Test: hc.Test, IntervalS: int(hc.Interval.Seconds()), TimeoutS: int(hc.Timeout.Seconds()), StartPeriod: int(hc.StartPeriod.Seconds()), Retries: hc.Retries}
}
