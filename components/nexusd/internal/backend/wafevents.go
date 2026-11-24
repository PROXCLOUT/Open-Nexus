package backend

import "context"

// WafRuleHit is one rule of a WAF event: id and the static message of the rule, never matched request data.
type WafRuleHit struct {
	ID  int    `json:"id"`
	Msg string `json:"msg"`
}

// WafEvent is a request the WAF flagged. It carries what an operator needs to judge it (host, method, path without query,
// client address, outcome, rules) and nothing from the request body, query string, cookies or headers.
type WafEvent struct {
	Time     string       `json:"time"`
	Host     string       `json:"host"`
	Method   string       `json:"method"`
	Path     string       `json:"path"`
	ClientIP string       `json:"client_ip"`
	Status   int          `json:"status"`
	Action   string       `json:"action"` // blocked | detected
	Rules    []WafRuleHit `json:"rules"`
}

// WafEventSource is implemented by backends that run a real WAF; the daemon polls it and writes the events to the event log.
type WafEventSource interface {
	// WafEvents returns the events since the last call (bounded, each transaction once).
	WafEvents(ctx context.Context) []WafEvent
}
