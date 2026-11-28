package ops

import "regexp"

// Credentials that tools in a cell echo into error messages (git prints the
// remote URL, curl the header, a registry client the token). nexusd logs
// such errors to the host journal; Scrub removes the secret part first
// (B-24). It is a safety net on top of "never put secrets into errors", not
// a replacement.
var scrubRes = []struct {
	re   *regexp.Regexp
	with string
}{
	// scheme://user:secret@host  ->  scheme://***@host
	{regexp.MustCompile(`(?i)([a-z][a-z0-9+.-]*://)[^/\s@]+@`), "${1}***@"},
	// Authorization: Bearer xyz / Basic xyz / token xyz
	{regexp.MustCompile(`(?i)\b(authorization:\s*|bearer\s+|basic\s+)[A-Za-z0-9._~+/=-]{8,}`), "${1}***"},
	// token=..., password=..., secret=..., key=... (query strings, env dumps, flags)
	{regexp.MustCompile(`(?i)\b((?:access[_-]?)?token|password|passwd|secret|api[_-]?key|private[_-]?token)(=|:\s*)[^\s&"']+`), "${1}${2}***"},
	// well-known token shapes
	{regexp.MustCompile(`\b(?:gh[pousr]_[A-Za-z0-9]{20,}|glpat-[A-Za-z0-9_-]{16,}|xox[abprs]-[A-Za-z0-9-]{10,})\b`), "***"},
}

// Scrub returns s without URL credentials, bearer tokens and well-known
// token shapes.
func Scrub(s string) string {
	for _, r := range scrubRes {
		s = r.re.ReplaceAllString(s, r.with)
	}
	return s
}

// ScrubTransport removes only what never belongs into an output a person reads: credentials in URLs and Authorization headers. Unlike Scrub
// it leaves "password: ..." lines alone, which an installation script may print on purpose (a generated first password for the customer).
func ScrubTransport(s string) string {
	for _, r := range scrubRes[:2] {
		s = r.re.ReplaceAllString(s, r.with)
	}
	return s
}
