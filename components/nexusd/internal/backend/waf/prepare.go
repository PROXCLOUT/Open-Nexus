// Package waf holds what every backend does with waf.config.set before it loads anything: the canonical form of the
// configuration, its hash and the check of the custom SecLang. The fake backend and the Incus backend (Coraza in the
// edge Caddy, render.go) both start here, so they accept and refuse exactly the same input.
package waf

import (
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"sort"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Canonical builds the configuration that would be loaded: whole state, sorted, exclusions with a past expiresAt never
// written, no validateOnly/dryRun.
func Canonical(a ops.WafConfigSetArgs, now time.Time) ops.WafConfigSetArgs {
	c := ops.WafConfigSetArgs{CrsVersion: a.CrsVersion, AnomalyThreshold: a.AnomalyThreshold, BodyLimits: a.BodyLimits}
	c.Sites = []ops.WafSite{}
	for _, s := range a.Sites {
		n := ops.WafSite{Host: s.Host, Mode: s.Mode, Paranoia: s.Paranoia, Exclusions: []ops.WafExclusion{}}
		for _, e := range s.Exclusions {
			if t, err := time.Parse(time.RFC3339, e.ExpiresAt); err == nil && t.After(now) {
				n.Exclusions = append(n.Exclusions, e)
			}
		}
		c.Sites = append(c.Sites, n)
	}
	sort.Slice(c.Sites, func(i, j int) bool { return c.Sites[i].Host < c.Sites[j].Host })
	c.CustomRules = append([]ops.WafCustomRule{}, a.CustomRules...)
	sort.Slice(c.CustomRules, func(i, j int) bool { return c.CustomRules[i].ID < c.CustomRules[j].ID })
	return c
}

// Hash is the SHA-256 (hex) of the canonical configuration.
func Hash(c ops.WafConfigSetArgs) string {
	raw, _ := json.Marshal(c)
	sum := sha256.Sum256(raw)
	return hex.EncodeToString(sum[:])
}

// Prepared is the checked configuration.
type Prepared struct {
	Config   ops.WafConfigSetArgs // canonical form
	Hash     string               // of Config
	Parsed   []ops.SecLangResult  // per Config.CustomRules, same order
	Dry      *ops.SecLangResult   // the dry-run SecLang, if one was sent
	Errors   []ops.WafIssue       // syntax problems (rule ids attached)
	Warnings []ops.WafIssue
}

// Prepare canonicalises and checks. A non-nil *ops.Error is a policy violation (waf.directive_forbidden,
// waf.rule_id_conflict, args.invalid); syntax problems end up in Prepared.Errors.
func Prepare(a ops.WafConfigSetArgs, now time.Time) (Prepared, *ops.Error) {
	cfg := Canonical(a, now)
	p := Prepared{Config: cfg, Hash: Hash(cfg), Errors: []ops.WafIssue{}, Warnings: []ops.WafIssue{}}
	for _, r := range cfg.CustomRules {
		sl, perr := ops.ParseSecLang(r.SecLang)
		if perr != nil {
			return p, perr
		}
		id := r.ID
		for _, e := range sl.Errors {
			e.RuleID = &id
			p.Errors = append(p.Errors, e)
		}
		for _, w := range sl.Warnings {
			if w.RuleID == nil {
				w.RuleID = &id
			}
			p.Warnings = append(p.Warnings, w)
		}
		p.Parsed = append(p.Parsed, sl)
	}
	if a.DryRun != nil {
		dry, perr := ops.ParseSecLang(a.DryRun.SecLang)
		if perr != nil {
			return p, perr
		}
		p.Dry = &dry
		p.Errors = append(p.Errors, dry.Errors...)
		p.Warnings = append(p.Warnings, dry.Warnings...)
	}
	return p, nil
}
