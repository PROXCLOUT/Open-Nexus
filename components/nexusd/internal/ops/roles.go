package ops

import "strings"

// Worker gate (ADR-0029). A worker with the role "web" runs cells and routes; the services that belong to the main server alone
// (mail, DNS, AI runtime, the panel, the ingress tunnel) and the admission of other nodes are refused there: a compromised
// worker, or a wrong operation sent to it, must not be able to start them.

// Codes of the worker gate.
const (
	CodeNodeNotActive     = "node.not_active"
	CodeNodeRoleForbidden = "node.role_forbidden"
)

var mainOnlyPrefixes = []string{"mail.", "dns.", "ai.", "panel.", "ingress.", "node.admit", "node.revoke", "node.join."}

// MainOnly reports whether the operation is refused on a worker with the role "web".
func MainOnly(op string) bool {
	for _, p := range mainOnlyPrefixes {
		if strings.HasPrefix(op, p) {
			return true
		}
	}
	return false
}

// ActivateResult is the result of node.activate.
type ActivateResult struct {
	ActivatedAt string         `json:"activatedAt"`
	Baseline    BaselineResult `json:"baseline"`
}

// AllowedWhileJoined are the only operations a worker answers before node.activate (state "joined").
func AllowedWhileJoined(op string) bool {
	switch op {
	case "node.info", "node.baseline", "node.activate":
		return true
	}
	return false
}
