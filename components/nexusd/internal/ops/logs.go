package ops

import (
	"strings"
	"time"
	"unicode"
	"unicode/utf8"
)

// Bounds of workload.logs for container services (ADR-0028: bytes, lines and line length limited, control sequences removed).
const (
	MaxLogBytes    = 256 << 10
	MaxLogLineRune = 2000
)

// StripControl removes terminal control sequences (CSI, OSC, other ESC sequences) and every control character except tab from
// one line, and replaces invalid UTF-8. Output of an application is untrusted and may be shown in a terminal-like view.
func StripControl(s string) string {
	var b strings.Builder
	rs := []rune(strings.ToValidUTF8(s, "�"))
	for i := 0; i < len(rs); i++ {
		r := rs[i]
		switch {
		case r == 0x1b:
			if i+1 >= len(rs) {
				continue
			}
			switch rs[i+1] {
			case '[': // CSI: parameters 0x30-0x3f, intermediates 0x20-0x2f, final 0x40-0x7e
				i += 2
				for i < len(rs) && rs[i] >= 0x20 && rs[i] <= 0x3f {
					i++
				}
				if i >= len(rs) || rs[i] < 0x40 || rs[i] > 0x7e {
					i-- // not a complete sequence: the character that ended it is text again
				}
			case ']', 'P', '_', '^', 'X': // OSC, DCS, APC, PM, SOS: up to BEL or ST
				i += 2
				for i < len(rs) && rs[i] != 0x07 && !(rs[i] == 0x1b && i+1 < len(rs) && rs[i+1] == '\\') {
					i++
				}
				if i < len(rs) && rs[i] == 0x1b {
					i++
				}
			default: // ESC and one more character
				i++
			}
		case r == '\t' || (r >= 0x20 && r != 0x7f && !(r >= 0x80 && r < 0xa0) && !unicode.Is(unicode.Cf, r) && r != 0x2028 && r != 0x2029):
			b.WriteRune(r)
		}
	}
	return b.String()
}

// The Unicode format characters (category Cf: bidirectional overrides and isolates U+202A-202E and U+2066-2069, the marks U+200E/F
// and U+061C, zero-width characters, the byte order mark) and the line and paragraph separators U+2028/2029 are dropped as well:
// they let a line of the application look like another one in the panel (BC-17).

// SanitizeLog turns raw console output into at most `lines` log lines: the newest ones, each cut to MaxLogLineRune, control
// sequences removed, the whole input bounded to MaxLogBytes (the tail is kept). Truncated reports that anything was cut.
func SanitizeLog(raw []byte, lines int, now time.Time) LogsResult {
	res := LogsResult{Lines: []LogLine{}}
	if len(raw) > MaxLogBytes {
		raw, res.Truncated = raw[len(raw)-MaxLogBytes:], true
		for len(raw) > 0 && !utf8.RuneStart(raw[0]) { // do not start inside a character
			raw = raw[1:]
		}
	}
	var keep []string
	for _, l := range strings.Split(strings.ReplaceAll(string(raw), "\r\n", "\n"), "\n") {
		if l = StripControl(l); l != "" {
			keep = append(keep, l)
		}
	}
	if len(keep) > lines {
		keep, res.Truncated = keep[len(keep)-lines:], true
	}
	ts := now.UTC().Format(time.RFC3339Nano)
	for _, l := range keep {
		if r := []rune(l); len(r) > MaxLogLineRune {
			l, res.Truncated = string(r[:MaxLogLineRune]), true
		}
		res.Lines = append(res.Lines, LogLine{Time: ts, Stream: "stdout", Text: l})
	}
	return res
}
