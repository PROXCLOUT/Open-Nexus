package ops

import (
	"regexp"
	"strconv"
	"strings"
)

// WAF (Edge, Coraza; contracts/nexusd-ops.md, "WAF"). waf.config.set replaces
// the whole configuration. SecLang of custom rules is checked here, in the
// argument decoder, independent of the control plane: forbidden directives and
// rule ids outside 9000000-9999999 never reach a backend.

// Error codes of the WAF.
const (
	CodeWafApplyFailed        = "waf.apply_failed"
	CodeWafDirectiveForbidden = "waf.directive_forbidden"
	CodeWafRuleIDConflict     = "waf.rule_id_conflict"
)

// Limits of waf.config.set.
const (
	MaxWafSites       = 500
	MaxWafExclusions  = 100
	MaxWafCustomRules = 100
	MaxWafSecLang     = 16 << 10
	MaxWafSamples     = 50
	MaxWafSampleBody  = 8 << 10
	WafCustomIDMin    = 9000000
	WafCustomIDMax    = 9999999
)

var (
	wafCRSVersion = regexp.MustCompile(`^[0-9]{1,2}\.[0-9]{1,2}\.[0-9]{1,3}$`)
	wafRange      = regexp.MustCompile(`^([0-9]{1,9})-([0-9]{1,9})$`)
	wafTag        = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9/_.-]{0,99}$`)
	wafPathPrefix = regexp.MustCompile(`^/[A-Za-z0-9._~/%@+=,-]{0,255}$`)
	wafVariable   = regexp.MustCompile(`^[A-Z][A-Z_]{0,39}$`)
	wafTargetName = regexp.MustCompile(`^[A-Za-z0-9_.-]{1,100}$`)
	wafMethod     = regexp.MustCompile(`^[A-Z]{3,10}$`)
	wafSamplePath = regexp.MustCompile(`^/[A-Za-z0-9._~:/?@!*+,=%\[\]-]*$`)
	wafHeaderName = regexp.MustCompile(`^[A-Za-z0-9-]{1,64}$`)
)

// WafTarget narrows an exclusion to a path, variable and name.
type WafTarget struct {
	PathPrefix *string `json:"pathPrefix,omitempty"`
	Variable   *string `json:"variable,omitempty"`
	Name       *string `json:"name,omitempty"`
}

// WafExclusion switches rules off for a target until ExpiresAt (exactly one of the three selectors).
type WafExclusion struct {
	RuleID      *int      `json:"ruleId,omitempty"`
	RuleIDRange *string   `json:"ruleIdRange,omitempty"`
	RuleTag     *string   `json:"ruleTag,omitempty"`
	Target      WafTarget `json:"target"`
	ExpiresAt   string    `json:"expiresAt"`
}

// WafSite is the WAF setting of one host.
type WafSite struct {
	Host       string         `json:"host"`
	Mode       string         `json:"mode"` // off | detect | block
	Paranoia   int            `json:"paranoia"`
	Exclusions []WafExclusion `json:"exclusions"`
}

// WafThreshold are the anomaly thresholds of the CRS.
type WafThreshold struct {
	Inbound  int `json:"inbound"`
	Outbound int `json:"outbound"`
}

// WafBodyLimits are the body limits.
type WafBodyLimits struct {
	RequestKb int `json:"requestKb"`
	UploadMb  int `json:"uploadMb"`
}

// WafScope limits a custom rule to a host (null = all hosts).
type WafScope struct {
	Host *string `json:"host"`
}

// WafCustomRule is an own rule (SecLang, admins only).
type WafCustomRule struct {
	ID      int      `json:"id"`
	Mode    string   `json:"mode"` // detect | block
	SecLang string   `json:"secLang"`
	Scope   WafScope `json:"scope"`
}

// WafSample is an artificial request of a dry run.
type WafSample struct {
	Method  string            `json:"method"`
	Path    string            `json:"path"` // may carry a query; percent-encoded
	Headers map[string]string `json:"headers"`
	Body    string            `json:"body"`
}

// WafDryRun asks to evaluate SecLang and samples in a separate instance.
type WafDryRun struct {
	SecLang    string      `json:"secLang"`
	Paranoia   int         `json:"paranoia"`
	IncludeCrs bool        `json:"includeCrs"`
	Samples    []WafSample `json:"samples"`
}

// WafConfigSetArgs are the arguments of waf.config.set.
type WafConfigSetArgs struct {
	Sites            []WafSite       `json:"sites"`
	CrsVersion       string          `json:"crsVersion"`
	AnomalyThreshold WafThreshold    `json:"anomalyThreshold"`
	BodyLimits       WafBodyLimits   `json:"bodyLimits"`
	CustomRules      []WafCustomRule `json:"customRules"`
	ValidateOnly     bool            `json:"validateOnly"`
	DryRun           *WafDryRun      `json:"dryRun"`
}

func (e WafExclusion) validate() error {
	n := 0
	if e.RuleID != nil {
		n++
		if *e.RuleID < 1 || *e.RuleID > 99999999 {
			return invalid("exclusion ruleId out of range")
		}
	}
	if e.RuleIDRange != nil {
		n++
		m := wafRange.FindStringSubmatch(*e.RuleIDRange)
		if m == nil {
			return invalid("exclusion ruleIdRange must look like 942000-942999")
		}
		lo, _ := strconv.Atoi(m[1])
		hi, _ := strconv.Atoi(m[2])
		if lo < 1 || lo > hi {
			return invalid("exclusion ruleIdRange is empty")
		}
	}
	if e.RuleTag != nil {
		n++
		if !wafTag.MatchString(*e.RuleTag) {
			return invalid("invalid exclusion ruleTag")
		}
	}
	if n != 1 {
		return invalid("an exclusion needs exactly one of ruleId, ruleIdRange, ruleTag")
	}
	if p := e.Target.PathPrefix; p != nil && !wafPathPrefix.MatchString(*p) {
		return invalid("invalid exclusion pathPrefix")
	}
	if v := e.Target.Variable; v != nil && !wafVariable.MatchString(*v) {
		return invalid("invalid exclusion variable")
	}
	if v := e.Target.Name; v != nil && !wafTargetName.MatchString(*v) {
		return invalid("invalid exclusion name")
	}
	return validTime(e.ExpiresAt)
}

func validParanoia(p int) error {
	if p < 1 || p > 4 {
		return invalid("paranoia must be 1-4")
	}
	return nil
}

// Validate checks every field, SecLang included (forbidden directives and rule ids).
func (a WafConfigSetArgs) Validate() error {
	if len(a.Sites) > MaxWafSites {
		return invalid("at most %d sites", MaxWafSites)
	}
	seen := map[string]bool{}
	for _, s := range a.Sites {
		if len(s.Host) > 253 || !wafHostRe.MatchString(s.Host) || seen[s.Host] {
			return invalid("site host must be a unique lower-case host name")
		}
		seen[s.Host] = true
		if s.Mode != "off" && s.Mode != "detect" && s.Mode != "block" {
			return invalid("site mode must be off, detect or block")
		}
		if err := validParanoia(s.Paranoia); err != nil {
			return err
		}
		if len(s.Exclusions) > MaxWafExclusions {
			return invalid("at most %d exclusions per site", MaxWafExclusions)
		}
		for _, e := range s.Exclusions {
			if err := e.validate(); err != nil {
				return err
			}
		}
	}
	if !wafCRSVersion.MatchString(a.CrsVersion) {
		return invalid("crsVersion must look like 4.8.0")
	}
	if a.AnomalyThreshold.Inbound < 1 || a.AnomalyThreshold.Inbound > 100 || a.AnomalyThreshold.Outbound < 1 || a.AnomalyThreshold.Outbound > 100 {
		return invalid("anomaly thresholds must be 1-100")
	}
	if a.BodyLimits.RequestKb < 1 || a.BodyLimits.RequestKb > 1<<20 || a.BodyLimits.UploadMb < 1 || a.BodyLimits.UploadMb > 4096 {
		return invalid("bodyLimits out of range")
	}
	if len(a.CustomRules) > MaxWafCustomRules {
		return invalid("at most %d custom rules", MaxWafCustomRules)
	}
	ids := map[int]int{} // rule id -> index of the custom rule that owns it
	for i, r := range a.CustomRules {
		if r.ID < WafCustomIDMin || r.ID > WafCustomIDMax {
			return Errorf(CodeWafRuleIDConflict, "custom rule id must be %d-%d", WafCustomIDMin, WafCustomIDMax)
		}
		if _, dup := ids[r.ID]; dup {
			return Errorf(CodeWafRuleIDConflict, "rule id used twice")
		}
		ids[r.ID] = i
		if r.Mode != "detect" && r.Mode != "block" {
			return invalid("custom rule mode must be detect or block")
		}
		if r.Scope.Host != nil && (len(*r.Scope.Host) > 253 || !wafHostRe.MatchString(*r.Scope.Host)) {
			return invalid("invalid custom rule scope host")
		}
	}
	for i, r := range a.CustomRules {
		sl, err := ParseSecLang(r.SecLang)
		if err != nil {
			return err
		}
		for _, ru := range sl.Rules {
			if ru.Child {
				continue
			}
			if owner, dup := ids[ru.ID]; dup && owner != i && ru.ID != r.ID {
				return Errorf(CodeWafRuleIDConflict, "rule id used twice")
			}
			if ru.ID != r.ID {
				if _, dup := ids[ru.ID]; dup {
					return Errorf(CodeWafRuleIDConflict, "rule id used twice")
				}
				ids[ru.ID] = i
			}
		}
	}
	if d := a.DryRun; d != nil {
		if err := validParanoia(d.Paranoia); err != nil {
			return err
		}
		sl, err := ParseSecLang(d.SecLang)
		if err != nil {
			return err
		}
		for _, ru := range sl.Rules {
			if _, dup := ids[ru.ID]; dup && !ru.Child {
				return Errorf(CodeWafRuleIDConflict, "rule id used twice")
			}
		}
		if len(d.Samples) > MaxWafSamples {
			return invalid("at most %d samples", MaxWafSamples)
		}
		for _, s := range d.Samples {
			if !wafMethod.MatchString(s.Method) || len(s.Path) > 2000 || !wafSamplePath.MatchString(s.Path) {
				return invalid("invalid sample method or path")
			}
			if len(s.Headers) > 40 {
				return invalid("at most 40 sample headers")
			}
			for k, v := range s.Headers {
				if !wafHeaderName.MatchString(k) || !cleanText(v, 2048, false) {
					return invalid("invalid sample header")
				}
			}
			if !cleanText(s.Body, MaxWafSampleBody, true) {
				return invalid("sample body too large or not text")
			}
		}
	}
	return nil
}

// WafIssue is an error or warning of the configuration. It never carries request content.
type WafIssue struct {
	RuleID *int   `json:"ruleId"`
	Line   int    `json:"line"`
	Code   string `json:"code"`
}

// WafRuleHit is a rule that matched a sample (message key and id only).
type WafRuleHit struct {
	RuleID     int    `json:"ruleId"`
	MessageKey string `json:"messageKey"`
	Source     string `json:"source"` // crs | custom
}

// WafSampleResult is the dry-run outcome of one sample.
type WafSampleResult struct {
	Index        int          `json:"index"`
	Action       string       `json:"action"` // allow | detect | block
	Status       int          `json:"status"`
	AnomalyScore int          `json:"anomalyScore"`
	Rules        []WafRuleHit `json:"rules"`
}

// WafConfigSetResult is the result of waf.config.set.
type WafConfigSetResult struct {
	Applied     bool              `json:"applied"`
	Hash        string            `json:"hash"`
	Errors      []WafIssue        `json:"errors"`
	Warnings    []WafIssue        `json:"warnings"`
	Results     []WafSampleResult `json:"results"`
	CoreVersion string            `json:"coreVersion"`
	ReloadedAt  *string           `json:"reloadedAt"`
}

// ---- SecLang ----

// SecRule is one parsed SecRule/SecAction. Child rules belong to the chain
// of the rule before them (they carry the id of the head rule).
type SecRule struct {
	ID      int
	Line    int
	Vars    []SecVar
	Op      string // lower case operator name without @
	Arg     string
	Negate  bool
	Phase   int
	Disrupt string // deny | drop | block | pass | allow | redirect | ""
	Status  int
	Chain   bool // another rule follows in the chain
	Child   bool
	Lower   bool // t:lowercase
	Re      *regexp.Regexp
	Action  bool // SecAction
}

// SecVar is a variable with optional selector; Exclude marks "!VAR:key", Count "&VAR".
type SecVar struct {
	Name, Key      string
	Exclude, Count bool
}

// SecLangResult is the outcome of ParseSecLang.
type SecLangResult struct {
	Rules    []SecRule
	Removed  [][2]int // SecRuleRemoveById in the custom range
	Errors   []WafIssue
	Warnings []WafIssue
}

var (
	secForbiddenDirectives = map[string]bool{
		"include": true, "includeoptional": true, "secremoterules": true, "secauditlogdir": true, "secdatadir": true,
		"sectmpdir": true, "secruleengine": true,
	}
	secForbiddenOps = map[string]bool{"inspectfile": true, "pmfromfile": true, "pmf": true, "ipmatchfromfile": true, "ipmatchf": true}
	secOps          = map[string]bool{
		"rx": true, "contains": true, "streq": true, "beginswith": true, "endswith": true, "eq": true, "ge": true, "gt": true,
		"le": true, "lt": true, "within": true, "pm": true, "ipmatch": true, "detectsqli": true, "detectxss": true,
		"unconditionalmatch": true, "nomatch": true, "containsword": true, "validatebyterange": true, "strmatch": true, "rsub": true,
	}
	secVars = map[string]bool{
		"REQUEST_URI": true, "REQUEST_URI_RAW": true, "REQUEST_FILENAME": true, "REQUEST_BASENAME": true, "REQUEST_LINE": true,
		"REQUEST_METHOD": true, "REQUEST_PROTOCOL": true, "QUERY_STRING": true, "ARGS": true, "ARGS_NAMES": true, "ARGS_GET": true,
		"ARGS_POST": true, "REQUEST_HEADERS": true, "REQUEST_HEADERS_NAMES": true, "REQUEST_COOKIES": true,
		"REQUEST_COOKIES_NAMES": true, "REQUEST_BODY": true, "REMOTE_ADDR": true, "FILES": true, "FILES_NAMES": true,
		"RESPONSE_STATUS": true, "RESPONSE_HEADERS": true, "RESPONSE_BODY": true, "TX": true, "MATCHED_VAR": true, "XML": true,
	}
	secActions = map[string]bool{
		"id": true, "phase": true, "msg": true, "tag": true, "severity": true, "log": true, "nolog": true, "auditlog": true,
		"noauditlog": true, "pass": true, "deny": true, "drop": true, "block": true, "allow": true, "status": true, "redirect": true,
		"chain": true, "t": true, "setvar": true, "ctl": true, "capture": true, "logdata": true, "rev": true, "ver": true,
		"maturity": true, "accuracy": true, "skip": true, "skipafter": true, "multimatch": true, "exec": true,
	}
	nestedQuantifier = regexp.MustCompile(`\([^()]*[+*][^()]*\)[+*{]`)
	pcreOnly         = regexp.MustCompile(`\(\?(?:=|!|<=|<!|>|[a-z]*\+)|\\[1-9]|\(\?<[A-Za-z]|[+*?}]\+`)
	rsubShape        = regexp.MustCompile(`^s([/|#,!]).*[/|#,!].*[/|#,!][gimsx]*$`)
	markerName       = regexp.MustCompile(`^[A-Za-z0-9_.-]{1,64}$`)
)

func wafForbidden(line int, what string) *Error {
	e := Errorf(CodeWafDirectiveForbidden, "%s is not allowed (line %d)", what, line)
	e.Params = map[string]any{"line": line}
	return e
}

func idConflict(line int) *Error {
	e := Errorf(CodeWafRuleIDConflict, "rule id must be %d-%d and unique (line %d)", WafCustomIDMin, WafCustomIDMax, line)
	e.Params = map[string]any{"line": line}
	return e
}

func inCustomRange(n int) bool { return n >= WafCustomIDMin && n <= WafCustomIDMax }

// ParseSecLang checks and parses custom rules. A non-nil *Error is a policy
// violation (waf.directive_forbidden, waf.rule_id_conflict); syntax problems
// are collected in Errors. Error text never repeats the rule content.
func ParseSecLang(src string) (SecLangResult, *Error) {
	var res SecLangResult
	if !cleanText(src, MaxWafSecLang, true) {
		return res, Errorf(CodeArgsInvalid, "secLang must be text of at most %d bytes", MaxWafSecLang)
	}
	// join continuation lines
	type srcLine struct {
		n int
		s string
	}
	var lines []srcLine
	var cur strings.Builder
	start := 0
	for i, l := range strings.Split(strings.ReplaceAll(src, "\r\n", "\n"), "\n") {
		if cur.Len() == 0 {
			start = i + 1
		}
		if strings.HasSuffix(l, "\\") {
			cur.WriteString(strings.TrimSuffix(l, "\\"))
			cur.WriteByte(' ')
			continue
		}
		cur.WriteString(l)
		lines = append(lines, srcLine{start, strings.TrimSpace(cur.String())})
		cur.Reset()
	}
	if cur.Len() > 0 {
		lines = append(lines, srcLine{start, strings.TrimSpace(cur.String())})
	}
	seenIDs := map[int]bool{}
	chainPending := false
	lastHead := 0
	fail := func(line int, id *int, code string) {
		res.Errors = append(res.Errors, WafIssue{RuleID: id, Line: line, Code: code})
	}
	for _, ln := range lines {
		if ln.s == "" || strings.HasPrefix(ln.s, "#") {
			continue
		}
		tok, ok := secTokens(ln.s)
		if !ok || len(tok) == 0 {
			fail(ln.n, nil, "waf.syntax")
			continue
		}
		dir := strings.ToLower(tok[0])
		switch {
		case secForbiddenDirectives[dir]:
			return res, wafForbidden(ln.n, "directive "+tok[0])
		case dir == "secruleremovebyid":
			for _, a := range tok[1:] {
				lo, hi, ok := secIDRange(a)
				if !ok {
					fail(ln.n, nil, "waf.syntax")
					continue
				}
				if !inCustomRange(lo) || !inCustomRange(hi) {
					return res, wafForbidden(ln.n, "SecRuleRemoveById for rules that are not custom rules")
				}
				res.Removed = append(res.Removed, [2]int{lo, hi})
			}
		case dir == "secmarker":
			if len(tok) != 2 || !markerName.MatchString(tok[1]) {
				fail(ln.n, nil, "waf.syntax")
			}
		case dir == "secrule" || dir == "secaction":
			r := SecRule{Line: ln.n, Action: dir == "secaction", Child: chainPending}
			var op, actions string
			hasActions := false
			if dir == "secrule" {
				if len(tok) < 3 || len(tok) > 4 {
					fail(ln.n, nil, "waf.syntax")
					chainPending = false
					continue
				}
				vars, okv := parseSecVars(tok[1])
				if !okv {
					fail(ln.n, nil, "waf.variable_unknown")
					chainPending = false
					continue
				}
				r.Vars, op = vars, tok[2]
				if len(tok) == 4 {
					actions, hasActions = tok[3], true
				}
			} else {
				if len(tok) != 2 {
					fail(ln.n, nil, "waf.syntax")
					continue
				}
				actions, hasActions = tok[1], true
			}
			if dir == "secrule" {
				if bad := secParseOp(&r, op, &res); bad != nil {
					return res, wafForbidden(ln.n, *bad)
				}
			}
			if hasActions {
				if fatal := secParseActions(&r, actions, &res); fatal != nil {
					return res, fatal
				}
			}
			if r.Child {
				r.ID = lastHead
			} else {
				if !hasActions || r.ID == 0 {
					fail(ln.n, nil, "waf.rule_id_missing")
					chainPending = r.Chain
					continue
				}
				if !inCustomRange(r.ID) || seenIDs[r.ID] {
					return res, idConflict(ln.n)
				}
				seenIDs[r.ID] = true
				lastHead = r.ID
			}
			if r.Re != nil && nestedQuantifier.MatchString(r.Arg) {
				id := r.ID
				res.Warnings = append(res.Warnings, WafIssue{RuleID: &id, Line: ln.n, Code: "waf.regex_risky"})
			}
			chainPending = r.Chain
			res.Rules = append(res.Rules, r)
		default:
			if strings.HasPrefix(dir, "sec") {
				return res, wafForbidden(ln.n, "directive "+tok[0])
			}
			fail(ln.n, nil, "waf.directive_unknown")
		}
	}
	if chainPending {
		fail(len(lines), nil, "waf.chain_incomplete")
	}
	return res, nil
}

func secIDRange(a string) (int, int, bool) {
	if m := wafRange.FindStringSubmatch(a); m != nil {
		lo, _ := strconv.Atoi(m[1])
		hi, _ := strconv.Atoi(m[2])
		return lo, hi, lo <= hi
	}
	n, err := strconv.Atoi(a)
	if err != nil || n < 0 || len(a) > 9 {
		return 0, 0, false
	}
	return n, n, true
}

// secTokens splits a directive line at white space, honouring double quotes with backslash escapes.
func secTokens(s string) ([]string, bool) {
	var out []string
	var cur strings.Builder
	inQ, have := false, false
	for i := 0; i < len(s); i++ {
		c := s[i]
		switch {
		case inQ && c == '\\' && i+1 < len(s) && (s[i+1] == '"' || s[i+1] == '\\'):
			cur.WriteByte(s[i+1])
			i++
		case c == '"':
			inQ, have = !inQ, true
		case !inQ && (c == ' ' || c == '\t'):
			if have || cur.Len() > 0 {
				out = append(out, cur.String())
				cur.Reset()
				have = false
			}
		default:
			cur.WriteByte(c)
		}
	}
	if inQ {
		return nil, false
	}
	if have || cur.Len() > 0 {
		out = append(out, cur.String())
	}
	return out, true
}

func parseSecVars(s string) ([]SecVar, bool) {
	var out []SecVar
	for _, p := range strings.Split(s, "|") {
		v := SecVar{}
		for len(p) > 0 && (p[0] == '!' || p[0] == '&') {
			if p[0] == '!' {
				v.Exclude = true
			} else {
				v.Count = true
			}
			p = p[1:]
		}
		name, key, _ := strings.Cut(p, ":")
		v.Name, v.Key = strings.ToUpper(name), key
		if !secVars[v.Name] || len(key) > 100 {
			return nil, false
		}
		out = append(out, v)
	}
	return out, len(out) > 0
}

// secParseOp parses the operator; a non-nil result is the description of a forbidden operator.
func secParseOp(r *SecRule, op string, res *SecLangResult) *string {
	if strings.HasPrefix(op, "!") {
		r.Negate, op = true, op[1:]
	}
	name, arg := "rx", op
	if strings.HasPrefix(op, "@") {
		n, a, _ := strings.Cut(op[1:], " ")
		name, arg = strings.ToLower(n), strings.TrimSpace(a)
	}
	if secForbiddenOps[name] {
		s := "operator @" + name
		return &s
	}
	if name == "rsub" && (!rsubShape.MatchString(arg) || strings.Contains(arg, "..") || strings.Contains(strings.ToLower(arg), "file")) {
		s := "file access in @rsub"
		return &s
	}
	if !secOps[name] {
		res.Errors = append(res.Errors, WafIssue{Line: r.Line, Code: "waf.operator_unknown"})
		return nil
	}
	r.Op, r.Arg = name, arg
	if len(arg) > 4096 {
		res.Errors = append(res.Errors, WafIssue{Line: r.Line, Code: "waf.syntax"})
		return nil
	}
	if name == "rx" {
		re, err := regexp.Compile(arg)
		switch {
		case err == nil:
			r.Re = re
		case pcreOnly.MatchString(arg):
			res.Warnings = append(res.Warnings, WafIssue{Line: r.Line, Code: "waf.regex_pcre_only"})
		default:
			res.Errors = append(res.Errors, WafIssue{Line: r.Line, Code: "waf.regex_invalid"})
		}
	}
	return nil
}

// secParseActions parses the action list; a non-nil result is a policy violation.
func secParseActions(r *SecRule, s string, res *SecLangResult) *Error {
	for _, item := range splitActions(s) {
		item = strings.TrimSpace(item)
		if item == "" {
			continue
		}
		name, val, _ := strings.Cut(item, ":")
		name = strings.ToLower(strings.TrimSpace(name))
		val = strings.Trim(strings.TrimSpace(val), "'")
		if !secActions[name] {
			res.Errors = append(res.Errors, WafIssue{Line: r.Line, Code: "waf.action_unknown"})
			continue
		}
		switch name {
		case "exec":
			return wafForbidden(r.Line, "action exec")
		case "id":
			n, err := strconv.Atoi(val)
			if err != nil || !inCustomRange(n) {
				return idConflict(r.Line)
			}
			r.ID = n
		case "phase":
			p := map[string]int{"request": 2, "response": 4, "logging": 5}[strings.ToLower(val)]
			if n, err := strconv.Atoi(val); err == nil {
				p = n
			}
			if p < 1 || p > 5 {
				res.Errors = append(res.Errors, WafIssue{Line: r.Line, Code: "waf.phase_invalid"})
			}
			r.Phase = p
		case "status":
			n, err := strconv.Atoi(val)
			if err != nil || n < 100 || n > 599 {
				res.Errors = append(res.Errors, WafIssue{Line: r.Line, Code: "waf.status_invalid"})
			}
			r.Status = n
		case "deny", "drop", "block", "pass", "allow", "redirect":
			r.Disrupt = name
		case "chain":
			r.Chain = true
		case "t":
			if strings.EqualFold(val, "lowercase") {
				r.Lower = true
			}
		case "ctl":
			k, v, _ := strings.Cut(val, "=")
			if !strings.EqualFold(k, "ruleRemoveById") {
				return wafForbidden(r.Line, "action ctl:"+k)
			}
			lo, hi, ok := secIDRange(v)
			if !ok || !inCustomRange(lo) || !inCustomRange(hi) {
				return wafForbidden(r.Line, "ctl:ruleRemoveById for rules that are not custom rules")
			}
		}
	}
	return nil
}

func splitActions(s string) []string {
	var out []string
	inQ, from := false, 0
	for i := 0; i < len(s); i++ {
		switch {
		case s[i] == '\'':
			inQ = !inQ
		case s[i] == ',' && !inQ:
			out = append(out, s[from:i])
			from = i + 1
		}
	}
	return append(out, s[from:])
}

func init() {
	def[WafConfigSetArgs]("waf.config.set", Spec{Resource: resNode})
}
