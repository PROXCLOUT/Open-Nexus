package ops

import (
	"net/netip"
	"regexp"
)

// Einbruchsabwehr (CrowdSec | Fail2Ban in p-edge; contracts/nexusd-ops.md,
// "Einbruchsabwehr"): ips.config.set, ips.decisions.list, ips.ban, ips.unban.
// Exactly one engine runs per node.

// Error codes of the intrusion prevention.
const (
	CodeIpsEngineConflict    = "ips.engine_conflict"
	CodeIpsAllowlistRequired = "ips.allowlist_required"
	CodeIpsTargetProtected   = "ips.target_protected"
	CodeIpsNotConfigured     = "ips.not_configured"     // additive: ips.ban/unban before the first ips.config.set
	CodeIpsDecisionNotFound  = "ips.decision.not_found" // additive: ips.unban of an unknown decision (404 by suffix)
)

// Limits of the intrusion prevention.
const (
	MinBanSeconds      = 60
	MaxBanSeconds      = 365 * 24 * 3600
	MaxIpsAllowlist    = 500
	MaxIpsDecisionPage = 1000
)

// IpsEngines are the engines.
var IpsEngines = []string{"crowdsec", "fail2ban"}

// IpsScenarioIDs lists the scenarios (CrowdSec) or jails (Fail2Ban) per engine.
var IpsScenarioIDs = map[string][]string{
	"crowdsec": {"sshd", "sftp", "panel-login", "dovecot", "postfix", "wordpress-login", "waf-repeat", "http-probing", "http-crawl", "http-cve"},
	"fail2ban": {"sshd", "sftp", "panel-login", "dovecot", "postfix", "wordpress-login", "waf-repeat", "recidive"},
}

// IpsProtectedServices are the services the engine may protect.
var IpsProtectedServices = []string{"web", "panel", "ssh", "sftp", "mail", "wordpress"}

// IpsOrigins are the origins of a decision.
var IpsOrigins = []string{"engine", "manual", "community"}

var (
	ipsEnrollKey  = regexp.MustCompile(`^[A-Za-z0-9]{20,64}$`)
	ipsDecisionID = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$`)
	ipsCursor     = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$`)
	ipsReason     = regexp.MustCompile(`^[A-Za-z0-9 ._,:-]{1,200}$`)
)

// IpsScenario switches one scenario/jail; the optional values override the engine defaults.
type IpsScenario struct {
	ID                 string `json:"id"`
	Enabled            bool   `json:"enabled"`
	MaxRetry           *int   `json:"maxRetry,omitempty"`
	FindTimeSeconds    *int   `json:"findTimeSeconds,omitempty"`
	BanDurationSeconds *int   `json:"banDurationSeconds,omitempty"`
}

// IpsConsole is the CrowdSec console link; the enrollment key is a secret (never echoed).
type IpsConsole struct {
	EnrollmentKey *string `json:"enrollmentKey,omitempty"`
	Enabled       bool    `json:"enabled"`
}

// IpsConfigSetArgs are the arguments of ips.config.set.
type IpsConfigSetArgs struct {
	Engine             string        `json:"engine"`
	Scenarios          []IpsScenario `json:"scenarios"`
	BanDurationSeconds int           `json:"banDurationSeconds"`
	Allowlist          []string      `json:"allowlist"`
	CommunityBlocklist bool          `json:"communityBlocklist"`
	ShareSignals       bool          `json:"shareSignals"`
	Console            *IpsConsole   `json:"console"`
	ProtectedServices  []string      `json:"protectedServices"`
}

func inRange(p *int, lo, hi int) bool { return p == nil || (*p >= lo && *p <= hi) }

func contains(list []string, s string) bool {
	for _, x := range list {
		if x == s {
			return true
		}
	}
	return false
}

// Validate checks engine, scenarios per engine, ban duration, allowlist (CIDRs), console and services.
func (a IpsConfigSetArgs) Validate() error {
	if !contains(IpsEngines, a.Engine) {
		return invalid("engine must be crowdsec or fail2ban")
	}
	if len(a.Scenarios) > 64 {
		return invalid("at most 64 scenarios")
	}
	seen := map[string]bool{}
	for _, s := range a.Scenarios {
		if !contains(IpsScenarioIDs[a.Engine], s.ID) || seen[s.ID] {
			return invalid("unknown or repeated scenario for this engine")
		}
		seen[s.ID] = true
		if !inRange(s.MaxRetry, 1, 1000) || !inRange(s.FindTimeSeconds, 10, 7*24*3600) || !inRange(s.BanDurationSeconds, MinBanSeconds, MaxBanSeconds) {
			return invalid("scenario values out of range")
		}
	}
	if a.BanDurationSeconds < MinBanSeconds || a.BanDurationSeconds > MaxBanSeconds {
		return invalid("banDurationSeconds must be %d-%d", MinBanSeconds, MaxBanSeconds)
	}
	if len(a.Allowlist) > MaxIpsAllowlist {
		return invalid("at most %d allowlist entries", MaxIpsAllowlist)
	}
	entries := map[string]bool{}
	for _, c := range a.Allowlist {
		if _, err := ParseTarget(c); err != nil {
			return err
		}
		if entries[c] {
			return invalid("allowlist entry repeated")
		}
		entries[c] = true
	}
	if a.Engine == "fail2ban" && (a.CommunityBlocklist || a.ShareSignals || (a.Console != nil && a.Console.Enabled)) {
		return invalid("community blocklist, signal sharing and console need crowdsec")
	}
	if a.Console != nil {
		if k := a.Console.EnrollmentKey; k != nil && !ipsEnrollKey.MatchString(*k) {
			return invalid("invalid console enrollment key")
		}
	}
	if len(a.ProtectedServices) > len(IpsProtectedServices) {
		return invalid("too many protected services")
	}
	svc := map[string]bool{}
	for _, s := range a.ProtectedServices {
		if !contains(IpsProtectedServices, s) || svc[s] {
			return invalid("unknown or repeated protected service")
		}
		svc[s] = true
	}
	return nil
}

// IpsScenarioState is the state of a scenario in the result.
type IpsScenarioState struct {
	ID      string `json:"id"`
	Enabled bool   `json:"enabled"`
}

// IpsConfigSetResult is the result of ips.config.set.
type IpsConfigSetResult struct {
	Engine          string             `json:"engine"`
	Version         string             `json:"version"`
	Applied         bool               `json:"applied"`
	Scenarios       []IpsScenarioState `json:"scenarios"`
	ConsoleEnrolled bool               `json:"consoleEnrolled"`
}

// IpsDecisionsListArgs are the arguments of ips.decisions.list.
type IpsDecisionsListArgs struct {
	Active bool    `json:"active"`
	Origin *string `json:"origin,omitempty"`
	Limit  int     `json:"limit"`
	Cursor *string `json:"cursor,omitempty"`
}

// Validate checks limit, origin and cursor.
func (a IpsDecisionsListArgs) Validate() error {
	if a.Limit < 1 || a.Limit > MaxIpsDecisionPage {
		return invalid("limit must be 1-%d", MaxIpsDecisionPage)
	}
	if a.Origin != nil && !contains(IpsOrigins, *a.Origin) {
		return invalid("origin must be engine, manual or community")
	}
	if a.Cursor != nil && !ipsCursor.MatchString(*a.Cursor) {
		return invalid("invalid cursor")
	}
	return nil
}

// IpsDecision is a ban.
type IpsDecision struct {
	ID        string `json:"id"`
	Target    string `json:"target"`
	Origin    string `json:"origin"`
	Scenario  string `json:"scenario"`
	CreatedAt string `json:"createdAt"`
	ExpiresAt string `json:"expiresAt"`
}

// IpsDecisionsListResult is the result of ips.decisions.list.
type IpsDecisionsListResult struct {
	Decisions []IpsDecision `json:"decisions"`
	Cursor    *string       `json:"cursor"`
}

// IpsBanArgs are the arguments of ips.ban.
type IpsBanArgs struct {
	Target          string `json:"target"`
	DurationSeconds int    `json:"durationSeconds"`
	Reason          string `json:"reason"`
}

// Validate checks target (IP or CIDR), duration and reason.
func (a IpsBanArgs) Validate() error {
	if _, err := ParseTarget(a.Target); err != nil {
		return err
	}
	if a.DurationSeconds < MinBanSeconds || a.DurationSeconds > MaxBanSeconds {
		return invalid("durationSeconds must be %d-%d", MinBanSeconds, MaxBanSeconds)
	}
	if !ipsReason.MatchString(a.Reason) {
		return invalid("reason must match ^[A-Za-z0-9 ._,:-]{1,200}$")
	}
	return nil
}

// IpsBanResult is the result of ips.ban.
type IpsBanResult struct {
	DecisionID string `json:"decisionId"`
	ExpiresAt  string `json:"expiresAt"`
}

// IpsUnbanArgs are the arguments of ips.unban.
type IpsUnbanArgs struct {
	DecisionID string `json:"decisionId"`
}

// Validate checks the decision id.
func (a IpsUnbanArgs) Validate() error {
	if !ipsDecisionID.MatchString(a.DecisionID) {
		return invalid("invalid decisionId")
	}
	return nil
}

// ProtectedTarget reports whether a ban target must never be banned: loopback,
// private, link-local, unspecified and multicast ranges, and anything that
// overlaps one of the given prefixes (allowlist, operator and control plane addresses).
func ProtectedTarget(t netip.Prefix, also ...netip.Prefix) bool {
	a := t.Addr()
	if a.IsLoopback() || a.IsPrivate() || a.IsLinkLocalUnicast() || a.IsLinkLocalMulticast() || a.IsUnspecified() || a.IsMulticast() {
		return true
	}
	for _, p := range also {
		if p.Overlaps(t) {
			return true
		}
	}
	return false
}

func init() {
	def[IpsConfigSetArgs]("ips.config.set", Spec{Resource: resNode})
	def[IpsDecisionsListArgs]("ips.decisions.list", Spec{Resource: resNode})
	def[IpsBanArgs]("ips.ban", Spec{Resource: resNode})
	def[IpsUnbanArgs]("ips.unban", Spec{Resource: func(a any) (string, string) { return "decision", a.(IpsUnbanArgs).DecisionID }})
}
