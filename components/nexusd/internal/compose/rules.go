package compose

import (
	"sort"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Rule ids of the strict stack model (contracts/security-rules.md "Compose-Stacks"). The five existing compose rules of package
// ops keep their ids; the rest are new with ADR-0030. All of them are enforce-only and have no exceptions.
const (
	RuleNoPrivileged     = ops.RuleNoPrivileged
	RuleNoHostNetwork    = ops.RuleNoHostNetwork
	RuleNoHostMounts     = ops.RuleNoHostMounts
	RuleNoAddedCaps      = ops.RuleNoAddedCaps
	RuleNoPublicDB       = ops.RuleNoPublicDB
	RuleUnsupportedKey   = "compose.unsupported_key"
	RuleInterpolation    = "compose.interpolation_forbidden"
	RuleCommandString    = "compose.command_string"
	RuleHealthcheckShell = "compose.healthcheck_shell"
	RuleHostNamespace    = "compose.host_namespace"
	RuleSecurityOverride = "compose.security_override"
	RuleNetworkOverride  = "compose.network_override"
	RuleBuildOverride    = "compose.build_override"
	RuleVolumeShared     = "compose.volume_shared"
	RuleReplicas         = "compose.replicas"
	RulePlatform         = "compose.platform"
	RuleDependencyCycle  = "compose.dependency_cycle"
)

// Rules lists every rule id the strict model can report.
var Rules = []string{
	RuleNoPrivileged, RuleNoHostNetwork, RuleNoHostMounts, RuleNoAddedCaps, RuleNoPublicDB,
	RuleUnsupportedKey, RuleInterpolation, RuleCommandString, RuleHealthcheckShell, RuleHostNamespace, RuleSecurityOverride,
	RuleNetworkOverride, RuleBuildOverride, RuleVolumeShared, RuleReplicas, RulePlatform, RuleDependencyCycle,
}

// serviceKeyRule maps service keys that are refused outright to their rule (ADR-0030 3.2). Keys handled with a value check
// (privileged, cap_add, platform, scale, volumes, deploy) are not in this table.
var serviceKeyRule = map[string]string{
	"network_mode": RuleNoHostNetwork,
	"pid":          RuleHostNamespace, "ipc": RuleHostNamespace, "uts": RuleHostNamespace, "userns_mode": RuleHostNamespace,
	"cgroup":  RuleHostNamespace,
	"devices": RuleNoHostMounts, "device_cgroup_rules": RuleNoHostMounts, "gpus": RuleNoHostMounts, "volumes_from": RuleNoHostMounts,
	"tmpfs":        RuleNoHostMounts,
	"security_opt": RuleSecurityOverride, "sysctls": RuleSecurityOverride, "ulimits": RuleSecurityOverride,
	"oom_kill_disable": RuleSecurityOverride, "oom_score_adj": RuleSecurityOverride, "cgroup_parent": RuleSecurityOverride,
	"runtime": RuleSecurityOverride, "isolation": RuleSecurityOverride, "storage_opt": RuleSecurityOverride, "shm_size": RuleSecurityOverride,
	"extra_hosts": RuleNetworkOverride, "dns": RuleNetworkOverride, "dns_search": RuleNetworkOverride, "dns_opt": RuleNetworkOverride,
	"mac_address": RuleNetworkOverride, "hostname": RuleNetworkOverride, "domainname": RuleNetworkOverride, "links": RuleNetworkOverride,
	"external_links": RuleNetworkOverride,
	// later phases or never; refused like every unknown key
	"secrets": RuleUnsupportedKey, "configs": RuleUnsupportedKey, "profiles": RuleUnsupportedKey, "extends": RuleUnsupportedKey,
	"cap_drop": RuleUnsupportedKey, "read_only": RuleUnsupportedKey,
}

// ignoredServiceKeys are security-neutral and dropped (shown as "ignoriert" in the panel).
var ignoredServiceKeys = map[string]bool{"labels": true, "container_name": true, "pull_policy": true, "tty": true, "stdin_open": true, "init": true}

// buildKeyRule are refused keys of build (ADR-0030 3.2: compose.build_override).
var buildKeyRule = map[string]string{
	"network": RuleBuildOverride, "ssh": RuleBuildOverride, "secrets": RuleBuildOverride, "additional_contexts": RuleBuildOverride,
	"extra_hosts": RuleBuildOverride, "privileged": RuleBuildOverride, "entitlements": RuleBuildOverride,
}

// dbPorts are well-known database ports that are never published (compose.no_public_db_ports), the same list as compose.check.
var dbPorts = map[int]bool{
	3306: true, 33060: true, 5432: true, 6379: true, 27017: true, 27018: true, 1433: true, 1521: true,
	9042: true, 11211: true, 5984: true, 9200: true, 26257: true, 8529: true,
}

// stopSignals is the fixed list of stop_signal values.
var stopSignals = map[string]bool{"SIGTERM": true, "SIGINT": true, "SIGQUIT": true, "SIGHUP": true, "SIGUSR1": true, "SIGUSR2": true, "SIGWINCH": true}

// Result is the outcome of Parse: the model and all policy findings. A Result with violations must not be deployed.
type Result struct {
	Stack      *Stack          `json:"stack"`
	Violations []ops.Violation `json:"violations"`
}

// OK reports whether there are no violations.
func (r *Result) OK() bool { return r != nil && len(r.Violations) == 0 }

// Rules returns the sorted, distinct rule ids of the violations (params.rules of policy.violation).
func (r *Result) Rules() []string {
	seen := map[string]bool{}
	out := []string{}
	for _, v := range r.Violations {
		if !seen[v.Rule] {
			seen[v.Rule] = true
			out = append(out, v.Rule)
		}
	}
	sort.Strings(out)
	return out
}

// Err is nil without violations, else policy.violation with params.rules and params.violations (rule, service, path).
func (r *Result) Err() error {
	if r.OK() {
		return nil
	}
	e := ops.Errorf(ops.CodePolicyViolation, "compose file violates %d rule(s)", len(r.Rules()))
	e.Params = map[string]any{"rules": r.Rules(), "violations": r.Violations}
	return e
}

// CheckResult is the answer of compose.check on the strict model (contracts/nexusd-ops.md: same shape as before).
func (r *Result) CheckResult() ops.ComposeCheckResult {
	v := r.Violations
	if v == nil {
		v = []ops.Violation{}
	}
	return ops.ComposeCheckResult{OK: len(v) == 0, Violations: v}
}
