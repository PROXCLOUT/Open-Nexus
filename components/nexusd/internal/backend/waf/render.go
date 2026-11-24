package waf

import (
	"fmt"
	"strconv"
	"strings"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Coraza directives for the edge Caddy (coraza-caddy, handler "waf"). One site = one or two handler instances:
//
//	Main    the CRS (loaded from the ruleset compiled into the binary, `load_owasp_crs`), our settings, the exclusions and the
//	        custom rules in mode "block". Engine On (site mode block) or DetectionOnly (site mode detect).
//	Detect  only the custom rules in mode "detect", engine DetectionOnly: a rule written for detection never interrupts,
//	        even if its SecLang says `deny`. Empty if the site has none (or the site itself only detects: then they are in Main).
//
// Everything is generated from the typed fields; the only free text is the custom SecLang, which Prepare has already
// run through ops.ParseSecLang (forbidden directives, rule id range).

// Our own rule ids: below the custom range (9000000-9999999), above the CRS (900000-999999).
const (
	idSettings   = 8000001
	idExclusions = 8000100
)

// Options of Render.
type Options struct {
	AuditLog   string // path of the JSON audit log in the edge cell
	CRSVersion string // the CRS version compiled into the Caddy ("" = unknown, no comparison)
}

// SiteDirectives are the directives of one host.
type SiteDirectives struct {
	Host   string
	Mode   string // detect | block
	Main   string
	Detect string
}

// Rendered is the result of Render.
type Rendered struct {
	Sites    []SiteDirectives // sorted by host, sites in mode off left out
	Warnings []ops.WafIssue
}

func base(engine string, o Options, bodyReq, bodyUpload int) string {
	var b strings.Builder
	fmt.Fprintf(&b, "SecRuleEngine %s\n", engine)
	b.WriteString("SecRequestBodyAccess On\n")
	fmt.Fprintf(&b, "SecRequestBodyLimit %d\n", bodyUpload)
	fmt.Fprintf(&b, "SecRequestBodyNoFilesLimit %d\n", bodyReq)
	b.WriteString("SecRequestBodyLimitAction Reject\n")
	b.WriteString("SecResponseBodyAccess Off\n")
	// the audit log carries the transaction, the matched rules and the headers, never a request body (no part C/I/J)
	b.WriteString("SecAuditEngine RelevantOnly\nSecAuditLogFormat JSON\nSecAuditLogType Serial\nSecAuditLogParts ABKZ\n")
	if o.AuditLog != "" {
		fmt.Fprintf(&b, "SecAuditLog %s\n", o.AuditLog)
	}
	return b.String()
}

// Render builds the directives of every site of a prepared configuration.
func Render(p Prepared, o Options) Rendered {
	cfg := p.Config
	out := Rendered{}
	if o.CRSVersion != "" && cfg.CrsVersion != o.CRSVersion {
		out.Warnings = append(out.Warnings, ops.WafIssue{Line: 0, Code: "waf.crs_version_pinned"})
	}
	// the body limits: the request limit must not exceed the overall limit
	bodyReq := cfg.BodyLimits.RequestKb << 10
	bodyUpload := cfg.BodyLimits.UploadMb << 20
	if bodyUpload < bodyReq {
		bodyUpload = bodyReq
	}
	for _, s := range cfg.Sites {
		if s.Mode == "off" {
			continue
		}
		sd := SiteDirectives{Host: s.Host, Mode: s.Mode}
		engine := "On"
		if s.Mode == "detect" {
			engine = "DetectionOnly"
		}
		var m strings.Builder
		m.WriteString("Include @coraza.conf-recommended\nInclude @crs-setup.conf.example\n")
		m.WriteString(base(engine, o, bodyReq, bodyUpload))
		fmt.Fprintf(&m, "SecAction \"id:%d,phase:1,pass,nolog,t:none,setvar:tx.blocking_paranoia_level=%d,setvar:tx.detection_paranoia_level=%d,setvar:tx.inbound_anomaly_score_threshold=%d,setvar:tx.outbound_anomaly_score_threshold=%d\"\n",
			idSettings, s.Paranoia, s.Paranoia, cfg.AnomalyThreshold.Inbound, cfg.AnomalyThreshold.Outbound)
		// the exclusions come before the CRS rules: ctl:... only acts on rules that run later
		for i, e := range s.Exclusions {
			line, ok := exclusion(idExclusions+i, e)
			if !ok {
				out.Warnings = append(out.Warnings, ops.WafIssue{Line: 0, Code: "waf.exclusion_unsupported"})
				continue
			}
			m.WriteString(line)
		}
		m.WriteString("Include @owasp_crs/*.conf\n")
		var d strings.Builder
		for _, r := range cfg.CustomRules {
			if r.Scope.Host != nil && *r.Scope.Host != s.Host {
				continue
			}
			text := strings.TrimRight(r.SecLang, "\n") + "\n"
			if r.Mode == "detect" && s.Mode == "block" {
				d.WriteString(text)
			} else {
				m.WriteString(text)
			}
		}
		sd.Main = m.String()
		if d.Len() > 0 {
			sd.Detect = base("DetectionOnly", o, bodyReq, bodyUpload) + d.String()
		}
		out.Sites = append(out.Sites, sd)
	}
	return out
}

// exclusion renders one exclusion as a rule that removes rules (or targets) for the matching requests.
func exclusion(id int, e ops.WafExclusion) (string, bool) {
	target := ""
	switch {
	case e.Target.Variable != nil && e.Target.Name != nil:
		target = *e.Target.Variable + ":" + *e.Target.Name
	case e.Target.Variable != nil:
		target = *e.Target.Variable
	case e.Target.Name != nil:
		target = "ARGS:" + *e.Target.Name
	}
	var ctl string
	switch {
	case e.RuleID != nil && target == "":
		ctl = "ctl:ruleRemoveById=" + strconv.Itoa(*e.RuleID)
	case e.RuleID != nil:
		ctl = "ctl:ruleRemoveTargetById=" + strconv.Itoa(*e.RuleID) + ";" + target
	case e.RuleIDRange != nil && target == "":
		ctl = "ctl:ruleRemoveById=" + *e.RuleIDRange
	case e.RuleTag != nil && target == "":
		ctl = "ctl:ruleRemoveByTag=" + *e.RuleTag
	case e.RuleTag != nil:
		ctl = "ctl:ruleRemoveTargetByTag=" + *e.RuleTag + ";" + target
	default:
		return "", false // a rule range restricted to a target: Coraza has no such action; the stricter behaviour (no exclusion) applies
	}
	if p := e.Target.PathPrefix; p != nil {
		return fmt.Sprintf("SecRule REQUEST_URI \"@beginsWith %s\" \"id:%d,phase:1,pass,nolog,t:none,%s\"\n", *p, id, ctl), true
	}
	return fmt.Sprintf("SecAction \"id:%d,phase:1,pass,nolog,t:none,%s\"\n", id, ctl), true
}
