package fake

import (
	"context"
	"fmt"
	"net/netip"
	"sort"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Intrusion prevention (CrowdSec | Fail2Ban): one engine per node, decisions
// with expiry. Memory only. The clock is b.now.

var engineVersions = map[string]string{"crowdsec": "1.6.8", "fail2ban": "1.1.0"}

// defaultOperatorAddrs are the operator and control plane addresses of the
// fake node: the allowlist must cover at least one of them, none may be banned.
var defaultOperatorAddrs = []netip.Prefix{
	netip.MustParsePrefix("127.0.0.1/32"), netip.MustParsePrefix("::1/128"), netip.MustParsePrefix("10.0.0.1/32"),
}

// secState is the state of the security fakes.
type secState struct {
	waf      *wafActive
	ips      *ipsState
	mal      *malState
	operator []netip.Prefix // nil: defaultOperatorAddrs
}

type ipsState struct {
	cfg      ops.IpsConfigSetArgs // console enrollment key is never kept
	enrolled bool
	seq      int
	dec      []ops.IpsDecision // creation order; expired ones stay until listed with active=false
}

// SetOperatorAddrs replaces the operator and control plane addresses (tests).
func (b *Backend) SetOperatorAddrs(p ...netip.Prefix) {
	b.mu.Lock()
	b.sec.operator = append([]netip.Prefix(nil), p...)
	b.mu.Unlock()
}

func (b *Backend) operatorAddrs() []netip.Prefix {
	if b.sec.operator != nil {
		return b.sec.operator
	}
	return defaultOperatorAddrs
}

func (b *Backend) ipsReady() (*ipsState, error) {
	if b.sec.ips == nil {
		return nil, ops.Errorf(ops.CodeIpsNotConfigured, "intrusion prevention has no configuration yet")
	}
	return b.sec.ips, nil
}

// IpsConfigSet replaces the configuration. A different engine replaces the
// running one (stopped first, the new one must be healthy, else
// ips.engine_conflict and the old one keeps running). New allowlist entries
// remove existing decisions of their addresses.
func (b *Backend) IpsConfigSet(_ context.Context, a ops.IpsConfigSetArgs) (ops.IpsConfigSetResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	var allow []netip.Prefix
	for _, c := range a.Allowlist {
		p, err := ops.ParseTarget(c)
		if err != nil {
			return ops.IpsConfigSetResult{}, err
		}
		allow = append(allow, p)
	}
	covered := false
	for _, p := range allow {
		for _, o := range b.operatorAddrs() {
			covered = covered || p.Contains(o.Addr())
		}
	}
	if !covered {
		return ops.IpsConfigSetResult{}, ops.Errorf(ops.CodeIpsAllowlistRequired, "the allowlist must contain an operator or control plane address")
	}
	st := b.sec.ips
	if st != nil && st.cfg.Engine != a.Engine && (b.IpsEngineStopFails || b.IpsEngineUnhealthy[a.Engine]) {
		return ops.IpsConfigSetResult{}, ops.Errorf(ops.CodeIpsEngineConflict, "engine %s could not replace %s; the old engine keeps running", a.Engine, st.cfg.Engine)
	}
	if st == nil && b.IpsEngineUnhealthy[a.Engine] {
		return ops.IpsConfigSetResult{}, ops.Errorf(ops.CodeIpsEngineConflict, "engine %s is not healthy", a.Engine)
	}
	enrolled := st != nil && st.enrolled && st.cfg.Engine == a.Engine
	if a.Console != nil && a.Console.Enabled {
		switch {
		case a.Console.EnrollmentKey != nil:
			enrolled = true
		case !enrolled:
			return ops.IpsConfigSetResult{}, ops.Errorf(ops.CodeArgsInvalid, "console needs an enrollment key the first time")
		}
	} else if a.Console != nil {
		enrolled = false
	}
	if st == nil {
		st = &ipsState{}
		b.sec.ips = st
	}
	cfg := a
	if cfg.Console != nil {
		c := *cfg.Console
		c.EnrollmentKey = nil
		cfg.Console = &c
	}
	st.cfg, st.enrolled = cfg, enrolled
	// an allowlisted address is never banned: drop decisions inside the entries
	kept := st.dec[:0]
	for _, d := range st.dec {
		t, _ := netip.ParsePrefix(d.Target)
		drop := false
		for _, p := range allow {
			drop = drop || p.Overlaps(t)
		}
		if !drop {
			kept = append(kept, d)
		}
	}
	st.dec = kept
	res := ops.IpsConfigSetResult{Engine: a.Engine, Version: engineVersions[a.Engine], Applied: true, ConsoleEnrolled: enrolled, Scenarios: []ops.IpsScenarioState{}}
	for _, s := range a.Scenarios {
		res.Scenarios = append(res.Scenarios, ops.IpsScenarioState{ID: s.ID, Enabled: s.Enabled})
	}
	return res, nil
}

func (st *ipsState) add(target netip.Prefix, origin, scenario string, now time.Time, d time.Duration) ops.IpsDecision {
	st.seq++
	dec := ops.IpsDecision{
		ID: fmt.Sprintf("dec-%06d", st.seq), Target: target.String(), Origin: origin, Scenario: scenario,
		CreatedAt: now.Format(time.RFC3339), ExpiresAt: now.Add(d).Format(time.RFC3339),
	}
	st.dec = append(st.dec, dec)
	return dec
}

// IpsBan bans an address or range. The allowlist, loopback, private and
// operator/control plane addresses are never banned. A new ban of the same
// target replaces the older manual one.
func (b *Backend) IpsBan(_ context.Context, a ops.IpsBanArgs) (ops.IpsBanResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	st, err := b.ipsReady()
	if err != nil {
		return ops.IpsBanResult{}, err
	}
	t, err := ops.ParseTarget(a.Target)
	if err != nil {
		return ops.IpsBanResult{}, err
	}
	protected := append([]netip.Prefix(nil), b.operatorAddrs()...)
	for _, c := range st.cfg.Allowlist {
		if p, perr := ops.ParseTarget(c); perr == nil {
			protected = append(protected, p)
		}
	}
	if ops.ProtectedTarget(t, protected...) {
		return ops.IpsBanResult{}, ops.Errorf(ops.CodeIpsTargetProtected, "target is on the allowlist or an operator, control plane, loopback or private address")
	}
	kept := st.dec[:0]
	for _, d := range st.dec {
		if !(d.Target == t.String() && d.Origin == "manual") {
			kept = append(kept, d)
		}
	}
	st.dec = kept
	d := st.add(t, "manual", "manual", b.now().UTC(), time.Duration(a.DurationSeconds)*time.Second)
	return ops.IpsBanResult{DecisionID: d.ID, ExpiresAt: d.ExpiresAt}, nil
}

// IpsUnban removes a decision (also an expired one that is still listed).
func (b *Backend) IpsUnban(_ context.Context, a ops.IpsUnbanArgs) (ops.Empty, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	st, err := b.ipsReady()
	if err != nil {
		return ops.Empty{}, err
	}
	for i, d := range st.dec {
		if d.ID == a.DecisionID {
			st.dec = append(st.dec[:i], st.dec[i+1:]...)
			return ops.Empty{}, nil
		}
	}
	return ops.Empty{}, ops.Errorf(ops.CodeIpsDecisionNotFound, "decision not found")
}

// IpsDecisionsList lists decisions in creation order. active=true leaves out
// expired ones; the cursor is the id of the last decision of the previous page.
func (b *Backend) IpsDecisionsList(_ context.Context, a ops.IpsDecisionsListArgs) (ops.IpsDecisionsListResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	st, err := b.ipsReady()
	if err != nil {
		return ops.IpsDecisionsListResult{}, err
	}
	now := b.now().UTC()
	var match []ops.IpsDecision
	for _, d := range st.dec {
		exp, _ := time.Parse(time.RFC3339, d.ExpiresAt)
		if (a.Active && !exp.After(now)) || (a.Origin != nil && d.Origin != *a.Origin) || (a.Cursor != nil && d.ID <= *a.Cursor) {
			continue
		}
		match = append(match, d)
	}
	sort.Slice(match, func(i, j int) bool { return match[i].ID < match[j].ID })
	res := ops.IpsDecisionsListResult{Decisions: []ops.IpsDecision{}}
	if len(match) > a.Limit {
		match = match[:a.Limit]
		last := match[len(match)-1].ID
		res.Cursor = &last
	}
	res.Decisions = append(res.Decisions, match...)
	return res, nil
}

// IpsInject adds a decision the engine itself made (tests and dev): origin
// "engine" or "community".
func (b *Backend) IpsInject(target, origin, scenario string, d time.Duration) (string, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	st, err := b.ipsReady()
	if err != nil {
		return "", err
	}
	t, err := ops.ParseTarget(target)
	if err != nil {
		return "", err
	}
	return st.add(t, origin, scenario, b.now().UTC(), d).ID, nil
}
