package ops

import (
	"net/netip"
	"regexp"
	"strconv"
	"strings"
	"time"
	"unicode/utf8"
)

// Sicherheits-Betrieb (contracts/nexusd-ops.md, "WAF", "Einbruchsabwehr",
// "Schadsoftware"): codes and helpers shared by waf.go, ips.go and malware.go.

// securityStatus maps the error codes of these ops to their HTTP status
// (Error.Status consults it before the generic rules).
var securityStatus = map[string]int{
	CodeWafApplyFailed: 409, CodeWafDirectiveForbidden: 400, CodeWafRuleIDConflict: 400,
	CodeIpsEngineConflict: 409, CodeIpsAllowlistRequired: 400, CodeIpsTargetProtected: 400, CodeIpsNotConfigured: 409,
	CodeMalwareScannerUnavailable: 409, CodeMalwareHashMismatch: 409, CodeMalwareRestoreTargetExists: 409,
	CodeMalwareSignatureSourceInvalid: 400,
}

var wafHostRe = regexp.MustCompile(`^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{1,62}$`)

// validTime checks an RFC 3339 timestamp.
func validTime(s string) error {
	if len(s) > 40 {
		return invalid("invalid timestamp")
	}
	if _, err := time.Parse(time.RFC3339, s); err != nil {
		return invalid("timestamp must be RFC 3339")
	}
	return nil
}

// ParseTarget parses an IP or CIDR into its prefix: v4 /16-/32, v6 /48-/128,
// no host bits set. Only the canonical text form is accepted, so a validated
// value round-trips unchanged.
func ParseTarget(s string) (netip.Prefix, error) {
	var p netip.Prefix
	if len(s) > 64 {
		return p, invalid("invalid address")
	}
	if strings.Contains(s, "/") {
		var err error
		if p, err = netip.ParsePrefix(s); err != nil {
			return p, invalid("invalid CIDR")
		}
	} else {
		a, err := netip.ParseAddr(s)
		if err != nil || a.Zone() != "" {
			return p, invalid("invalid IP address")
		}
		p = netip.PrefixFrom(a, a.BitLen())
	}
	a := p.Addr()
	if a.Is4In6() || p != p.Masked() {
		return p, invalid("address must have no host bits and no IPv4-mapped form")
	}
	if (a.Is4() && p.Bits() < 16) || (a.Is6() && p.Bits() < 48) {
		return p, invalid("prefix too wide (IPv4 /16-/32, IPv6 /48-/128)")
	}
	if s != p.String() && s != a.String() {
		return p, invalid("address must be in canonical form")
	}
	if !strings.Contains(s, "/") && s != a.String() {
		return p, invalid("address must be in canonical form")
	}
	return p, nil
}

// cleanText checks free text that is stored or evaluated but never executed.
func cleanText(s string, max int, allowNL bool) bool {
	if len(s) > max || !utf8.ValidString(s) {
		return false
	}
	for _, r := range s {
		if r == 0 || r == 0x7f || (r < 0x20 && !(allowNL && (r == '\n' || r == '\r' || r == '\t'))) {
			return false
		}
	}
	return true
}

func itoa(n int) string { return strconv.Itoa(n) }
