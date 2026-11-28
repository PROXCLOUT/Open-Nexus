package ops

import (
	"strings"
	"unicode"
	"unicode/utf8"
)

// host.shell.open (ADR-0027, contracts/nexusd-ops.md "Break-glass System-Terminal"): a root login shell ON THE HOST.
// It needs the second signature (target `node`), a reason and a hard time limit; the byte stream is the same
// GET /v1/terminal/{ticket} the cell terminal uses.

// Host shell limits.
const (
	HostShellMinTTL = 60
	HostShellMaxTTL = 3600
)

// Codes of the host shell.
const (
	CodeHostShellDisabled = "hostshell.disabled"
	CodeHostShellBusy     = "hostshell.busy"
)

// HostShellOpenArgs are the arguments of host.shell.open.
type HostShellOpenArgs struct {
	Reason     string `json:"reason"`
	TTLSeconds int    `json:"ttlSeconds"`
	Cols       int    `json:"cols"`
	Rows       int    `json:"rows"`
}

// Validate checks reason, lifetime and size.
func (a HostShellOpenArgs) Validate() error {
	r := strings.TrimSpace(a.Reason)
	if n := utf8.RuneCountInString(r); n < 10 || n > 500 || r != a.Reason {
		return invalid("reason must be 10-500 characters without leading or trailing space")
	}
	for _, c := range a.Reason {
		if unicode.IsControl(c) {
			return invalid("reason must not contain control characters")
		}
	}
	if a.TTLSeconds < HostShellMinTTL || a.TTLSeconds > HostShellMaxTTL {
		return invalid("ttlSeconds must be %d-%d", HostShellMinTTL, HostShellMaxTTL)
	}
	if a.Cols < 20 || a.Cols > 500 || a.Rows < 5 || a.Rows > 200 {
		return invalid("cols must be 20-500 and rows 5-200")
	}
	return nil
}

// HostShellOpenResult is the result of host.shell.open.
type HostShellOpenResult struct {
	Ticket    string `json:"ticket"`
	ExpiresAt string `json:"expiresAt"`
	SessionID string `json:"sessionId"`
	EndsAt    string `json:"endsAt"`
}

func init() {
	def[HostShellOpenArgs]("host.shell.open", Spec{
		Resource: resNode,
		Target:   func(any) string { return "node" },
	})
}
