package fake

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"net/url"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// SecHooks are test and dev hooks of the security fakes (embedded in Backend).
type SecHooks struct {
	// NoScanCell: the platform cell p-scan does not exist (malware ops answer malware.scanner_unavailable).
	NoScanCell bool
	// FailWafApply: loading the WAF configuration fails (waf.apply_failed, the previous one stays active).
	FailWafApply bool
	// IpsEngineStopFails: the running engine cannot be stopped for an engine switch (ips.engine_conflict).
	IpsEngineStopFails bool
	// IpsEngineUnhealthy: the health check of the named engine fails (ips.engine_conflict).
	IpsEngineUnhealthy map[string]bool
}

const wafCoreVersion = "coraza 3.3.2"

// wafActive is the configuration that is loaded (memory only, like dbadmin).
type wafActive struct {
	Config     ops.WafConfigSetArgs
	Hash       string
	ReloadedAt string
}

// WafActiveConfig returns the active WAF configuration (canonical form: sorted,
// expired exclusions dropped, no validateOnly/dryRun), its hash and whether one
// has been applied at all.
func (b *Backend) WafActiveConfig() (ops.WafConfigSetArgs, string, bool) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if b.sec.waf == nil {
		return ops.WafConfigSetArgs{}, "", false
	}
	return b.sec.waf.Config, b.sec.waf.Hash, true
}

// canonicalWaf builds the configuration that would be loaded: whole state,
// sorted, exclusions with a past expiresAt never written.
func canonicalWaf(a ops.WafConfigSetArgs, now time.Time) ops.WafConfigSetArgs {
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

func wafHash(c ops.WafConfigSetArgs) string {
	raw, _ := json.Marshal(c)
	sum := sha256.Sum256(raw)
	return hex.EncodeToString(sum[:])
}

// WafConfigSet checks the configuration, optionally evaluates samples, and
// replaces the active configuration as a whole. On any failure the previous
// one stays active.
func (b *Backend) WafConfigSet(_ context.Context, a ops.WafConfigSetArgs) (ops.WafConfigSetResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	now := b.now().UTC()
	cfg := canonicalWaf(a, now)
	res := ops.WafConfigSetResult{Hash: wafHash(cfg), Errors: []ops.WafIssue{}, Warnings: []ops.WafIssue{}, CoreVersion: wafCoreVersion}
	if b.sec.waf != nil {
		t := b.sec.waf.ReloadedAt
		res.ReloadedAt = &t
	}
	var parsed []ops.SecLangResult // same order as cfg.CustomRules
	for _, r := range cfg.CustomRules {
		sl, perr := ops.ParseSecLang(r.SecLang)
		if perr != nil {
			return res, perr
		}
		id := r.ID
		for _, e := range sl.Errors {
			e.RuleID = &id
			res.Errors = append(res.Errors, e)
		}
		for _, w := range sl.Warnings {
			if w.RuleID == nil {
				w.RuleID = &id
			}
			res.Warnings = append(res.Warnings, w)
		}
		parsed = append(parsed, sl)
	}
	var dry ops.SecLangResult
	if a.DryRun != nil {
		var perr *ops.Error
		if dry, perr = ops.ParseSecLang(a.DryRun.SecLang); perr != nil {
			return res, perr
		}
		res.Errors = append(res.Errors, dry.Errors...)
		res.Warnings = append(res.Warnings, dry.Warnings...)
		if len(dry.Errors) == 0 {
			res.Results = []ops.WafSampleResult{}
			var custom []evalRule
			for i, r := range cfg.CustomRules {
				custom = append(custom, evalRule{rules: parsed[i].Rules, mode: r.Mode, host: r.Scope.Host})
			}
			custom = append(custom, evalRule{rules: dry.Rules, mode: "block"})
			for i, s := range a.DryRun.Samples {
				res.Results = append(res.Results, evalSample(i, s, cfg, a.DryRun, custom, now))
			}
		}
	}
	if a.ValidateOnly {
		return res, nil
	}
	if len(res.Errors) > 0 || b.FailWafApply {
		e := ops.Errorf(ops.CodeWafApplyFailed, "the WAF configuration was not loaded; the previous one stays active")
		e.Params = map[string]any{"errors": res.Errors}
		return res, e
	}
	reloaded := now.Format(time.RFC3339)
	b.sec.waf = &wafActive{Config: cfg, Hash: res.Hash, ReloadedAt: reloaded}
	res.Applied, res.ReloadedAt = true, &reloaded
	return res, nil
}

// ---- built-in CRS imitation and rule evaluation ----

type evalRule struct {
	rules []ops.SecRule
	mode  string  // detect | block
	host  *string // scope; nil = all hosts
}

type crsRule struct {
	id, pl, score int
	key, where    string // where: all | ua | headers
	tags          []string
	re            *regexp.Regexp
}

var crsRules = []crsRule{
	{913100, 1, 5, "waf.crs.scanner", "ua", []string{"attack-reputation-scanner"}, regexp.MustCompile(`(?i)(sqlmap|nikto|nessus|acunetix|masscan|wpscan|dirbuster)`)},
	{930100, 1, 5, "waf.crs.path_traversal", "all", []string{"attack-lfi"}, regexp.MustCompile(`\.\.[/\\]|[/\\]\.\.(?:[/\\]|$)`)},
	{941100, 1, 5, "waf.crs.xss", "all", []string{"attack-xss"}, regexp.MustCompile(`(?i)<\s*script`)},
	{941120, 2, 4, "waf.crs.xss_event", "all", []string{"attack-xss"}, regexp.MustCompile(`(?i)\bon(?:error|load|click|mouseover)\s*=`)},
	{942100, 1, 5, "waf.crs.sqli_union", "all", []string{"attack-sqli"}, regexp.MustCompile(`(?i)\bunion\b[\s/*()]+(?:all\b[\s/*()]+)?select\b`)},
	{942130, 1, 5, "waf.crs.sqli_tautology", "all", []string{"attack-sqli"}, regexp.MustCompile(`(?i)['"]\s*\b(?:or|and)\b\s+['"]?\w+['"]?\s*=\s*['"]?\w+`)},
	{942370, 2, 3, "waf.crs.sqli_select_from", "all", []string{"attack-sqli"}, regexp.MustCompile(`(?i)\bselect\b[^;]{1,100}\bfrom\b`)},
	{942360, 3, 3, "waf.crs.sqli_function", "all", []string{"attack-sqli"}, regexp.MustCompile(`(?i)\b(?:concat|group_concat|load_file)\s*\(`)},
	{944150, 1, 5, "waf.crs.log4shell", "headers", []string{"attack-rce"}, regexp.MustCompile(`(?i)\$\{\s*(?:jndi|lower|upper)\s*:`)},
}

// wafReq is a decoded sample.
type wafReq struct {
	method, path, query, host string
	uri                       string // decoded path + query
	args                      []kv   // query and form body
	headers                   map[string]string
	cookies                   []kv
	body                      string
}

type kv struct{ k, v string }

func dec(s string) string {
	if d, err := url.QueryUnescape(s); err == nil {
		return d
	}
	return s
}

func parsePairs(s string) []kv {
	var out []kv
	for _, p := range strings.FieldsFunc(s, func(r rune) bool { return r == '&' }) {
		k, v, _ := strings.Cut(p, "=")
		out = append(out, kv{dec(k), dec(v)})
	}
	return out
}

func buildReq(s ops.WafSample) wafReq {
	r := wafReq{method: s.Method, headers: map[string]string{}, body: s.Body}
	rawPath, rawQ, _ := strings.Cut(s.Path, "?")
	r.path = rawPath
	if d, err := url.PathUnescape(rawPath); err == nil {
		r.path = d
	}
	r.query = dec(rawQ)
	r.uri = r.path
	if r.query != "" {
		r.uri += "?" + r.query
	}
	r.args = parsePairs(rawQ)
	for k, v := range s.Headers {
		r.headers[strings.ToLower(k)] = v
	}
	r.host = strings.ToLower(r.headers["host"])
	if i := strings.IndexByte(r.host, ':'); i >= 0 {
		r.host = r.host[:i]
	}
	if strings.Contains(strings.ToLower(r.headers["content-type"]), "x-www-form-urlencoded") {
		r.args = append(r.args, parsePairs(s.Body)...)
	}
	for _, c := range strings.Split(r.headers["cookie"], ";") {
		k, v, _ := strings.Cut(strings.TrimSpace(c), "=")
		if k != "" {
			r.cookies = append(r.cookies, kv{k, v})
		}
	}
	return r
}

// crsTargets are the strings the CRS imitation inspects (variable, name, value).
type target struct{ variable, name, value string }

func (r wafReq) targets(where string) []target {
	var out []target
	switch where {
	case "ua":
		return []target{{"REQUEST_HEADERS", "user-agent", r.headers["user-agent"]}}
	case "headers":
		for k, v := range r.headers {
			out = append(out, target{"REQUEST_HEADERS", k, v})
		}
		sort.Slice(out, func(i, j int) bool { return out[i].name < out[j].name })
	}
	out = append(out, target{"REQUEST_URI", "", r.uri})
	for _, a := range r.args {
		out = append(out, target{"ARGS", a.k, a.v}, target{"ARGS_NAMES", a.k, a.k})
	}
	for _, c := range r.cookies {
		out = append(out, target{"REQUEST_COOKIES", c.k, c.v})
	}
	return append(out, target{"REQUEST_BODY", "", r.body})
}

func wafExcluded(ex []ops.WafExclusion, id int, tags []string, path string, t target, now time.Time) bool {
	for _, e := range ex {
		if exp, err := time.Parse(time.RFC3339, e.ExpiresAt); err != nil || !exp.After(now) {
			continue
		}
		match := e.RuleID != nil && *e.RuleID == id
		if e.RuleIDRange != nil {
			if m := regexp.MustCompile(`^(\d+)-(\d+)$`).FindStringSubmatch(*e.RuleIDRange); m != nil {
				lo, _ := strconv.Atoi(m[1])
				hi, _ := strconv.Atoi(m[2])
				match = id >= lo && id <= hi
			}
		}
		if e.RuleTag != nil {
			for _, t := range tags {
				match = match || t == *e.RuleTag
			}
		}
		if !match {
			continue
		}
		if p := e.Target.PathPrefix; p != nil && !strings.HasPrefix(path, *p) {
			continue
		}
		if v := e.Target.Variable; v != nil && !strings.EqualFold(*v, t.variable) {
			continue
		}
		if n := e.Target.Name; n != nil && !strings.EqualFold(*n, t.name) {
			continue
		}
		return true
	}
	return false
}

func evalSample(idx int, s ops.WafSample, cfg ops.WafConfigSetArgs, d *ops.WafDryRun, custom []evalRule, now time.Time) ops.WafSampleResult {
	req := buildReq(s)
	out := ops.WafSampleResult{Index: idx, Action: "allow", Status: 200, Rules: []ops.WafRuleHit{}}
	mode, exclusions := "block", []ops.WafExclusion(nil)
	for _, st := range cfg.Sites {
		if st.Host == req.host {
			mode, exclusions = st.Mode, st.Exclusions
		}
	}
	if mode == "off" {
		return out
	}
	hit := map[int]bool{}
	if d.IncludeCrs {
		for _, cr := range crsRules {
			if cr.pl > d.Paranoia || hit[cr.id] {
				continue
			}
			for _, t := range req.targets(cr.where) {
				if !cr.re.MatchString(t.value) || wafExcluded(exclusions, cr.id, cr.tags, req.path, t, now) {
					continue
				}
				hit[cr.id] = true
				out.AnomalyScore += cr.score
				out.Rules = append(out.Rules, ops.WafRuleHit{RuleID: cr.id, MessageKey: cr.key, Source: "crs"})
				break
			}
		}
	}
	blocked, detected, status := false, false, 403
	for _, set := range custom {
		if set.host != nil && *set.host != req.host {
			continue
		}
		for _, rule := range matchCustom(set.rules, req) {
			out.Rules = append(out.Rules, ops.WafRuleHit{RuleID: rule.ID, MessageKey: "waf.custom_rule", Source: "custom"})
			switch rule.Disrupt {
			case "deny", "drop", "block":
				if set.mode == "block" && mode == "block" {
					blocked = true
					if rule.Status != 0 {
						status = rule.Status
					}
				} else {
					detected = true
				}
			default:
				detected = true
			}
		}
	}
	if out.AnomalyScore >= cfg.AnomalyThreshold.Inbound {
		if mode == "block" {
			blocked = true
		} else {
			detected = true
		}
	}
	switch {
	case blocked:
		out.Action, out.Status = "block", status
	case detected:
		out.Action = "detect"
	}
	return out
}

// matchCustom returns the head rules of the chains that match.
func matchCustom(rules []ops.SecRule, r wafReq) []ops.SecRule {
	var out []ops.SecRule
	for i := 0; i < len(rules); i++ {
		head := rules[i]
		ok := evalRule(head, r)
		j := i
		for rules[j].Chain && j+1 < len(rules) {
			j++
			ok = evalRule(rules[j], r) && ok
		}
		i = j
		if ok {
			out = append(out, head)
		}
	}
	return out
}

func varValues(v ops.SecVar, r wafReq) []string {
	var out []string
	key := strings.ToLower(v.Key)
	switch v.Name {
	case "REQUEST_URI", "REQUEST_URI_RAW", "REQUEST_LINE":
		out = []string{r.uri}
	case "REQUEST_FILENAME":
		out = []string{r.path}
	case "REQUEST_BASENAME":
		out = []string{r.path[strings.LastIndexByte(r.path, '/')+1:]}
	case "QUERY_STRING":
		out = []string{r.query}
	case "REQUEST_METHOD":
		out = []string{r.method}
	case "REQUEST_BODY":
		out = []string{r.body}
	case "ARGS", "ARGS_GET", "ARGS_POST":
		for _, a := range r.args {
			if key == "" || strings.ToLower(a.k) == key {
				out = append(out, a.v)
			}
		}
	case "ARGS_NAMES":
		for _, a := range r.args {
			out = append(out, a.k)
		}
	case "REQUEST_HEADERS":
		names := make([]string, 0, len(r.headers))
		for k := range r.headers {
			names = append(names, k)
		}
		sort.Strings(names)
		for _, k := range names {
			if key == "" || k == key {
				out = append(out, r.headers[k])
			}
		}
	case "REQUEST_HEADERS_NAMES":
		for k := range r.headers {
			out = append(out, k)
		}
		sort.Strings(out)
	case "REQUEST_COOKIES":
		for _, c := range r.cookies {
			if key == "" || strings.ToLower(c.k) == key {
				out = append(out, c.v)
			}
		}
	case "REQUEST_COOKIES_NAMES":
		for _, c := range r.cookies {
			out = append(out, c.k)
		}
	}
	return out
}

func evalRule(rule ops.SecRule, r wafReq) bool {
	if rule.Action {
		return true
	}
	var vals []string
	excl := map[string]bool{}
	for _, v := range rule.Vars {
		if v.Exclude {
			excl[v.Name+":"+strings.ToLower(v.Key)] = true
		}
	}
	for _, v := range rule.Vars {
		if v.Exclude {
			continue
		}
		vv := varValues(v, r)
		if v.Count {
			vals = append(vals, strconv.Itoa(len(vv)))
			continue
		}
		if len(excl) > 0 && (v.Name == "ARGS" || v.Name == "REQUEST_HEADERS") {
			vv = filterExcluded(v, vv, r, excl)
		}
		vals = append(vals, vv...)
	}
	for _, v := range vals {
		if rule.Lower {
			v = strings.ToLower(v)
		}
		if opMatch(rule, v) != rule.Negate {
			return true
		}
	}
	return false
}

func filterExcluded(v ops.SecVar, vv []string, r wafReq, excl map[string]bool) []string {
	var out []string
	switch v.Name {
	case "ARGS":
		for _, a := range r.args {
			if !excl["ARGS:"+strings.ToLower(a.k)] && (v.Key == "" || strings.EqualFold(a.k, v.Key)) {
				out = append(out, a.v)
			}
		}
	default:
		for k, val := range r.headers {
			if !excl["REQUEST_HEADERS:"+k] && (v.Key == "" || strings.EqualFold(k, v.Key)) {
				out = append(out, val)
			}
		}
	}
	return out
}

func opMatch(rule ops.SecRule, v string) bool {
	arg := rule.Arg
	switch rule.Op {
	case "rx":
		return rule.Re != nil && rule.Re.MatchString(v)
	case "contains":
		return strings.Contains(v, arg)
	case "streq":
		return v == arg
	case "beginswith":
		return strings.HasPrefix(v, arg)
	case "endswith":
		return strings.HasSuffix(v, arg)
	case "within":
		return v != "" && strings.Contains(arg, v)
	case "pm":
		lv := strings.ToLower(v)
		for _, w := range strings.Fields(strings.ToLower(arg)) {
			if strings.Contains(lv, w) {
				return true
			}
		}
		return false
	case "containsword":
		return regexp.MustCompile(`\b` + regexp.QuoteMeta(arg) + `\b`).MatchString(v)
	case "eq", "ge", "gt", "le", "lt":
		x, e1 := strconv.Atoi(strings.TrimSpace(v))
		y, e2 := strconv.Atoi(strings.TrimSpace(arg))
		if e1 != nil || e2 != nil {
			return false
		}
		return map[string]bool{"eq": x == y, "ge": x >= y, "gt": x > y, "le": x <= y, "lt": x < y}[rule.Op]
	case "detectsqli":
		return crsRules[4].re.MatchString(v) || crsRules[5].re.MatchString(v)
	case "detectxss":
		return crsRules[2].re.MatchString(v)
	case "unconditionalmatch":
		return true
	}
	return false // nomatch, ipmatch, rsub, validatebyterange, strmatch: not simulated
}
