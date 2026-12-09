package ops

import "regexp"

// Operator compose stacks (ADR-0030, contracts/nexusd-ops.md "Eigene Compose-Stacks"): error codes, identifiers and the shapes of
// the stack.* operations. The operations are registered together with their Incus implementation (after the phase-0 spike);
// these definitions are the contract the parser (internal/compose), the approval list (internal/stackapprove) and the console
// command already use.

// Error codes of stacks.
const (
	CodeStackOperatorOnly    = "stack.operator_only"     // 403: only operator roles (control plane; nexusd never sees customers)
	CodeStackNotApproved     = "stack.not_approved"      // 403: not in /etc/opennexus/approved-stacks, or repo/key differ
	CodeStackRefNotAllowed   = "stack.ref_not_allowed"   // 403: the ref is not the approved ref rule, or the commit is not reachable
	CodeStackCommitUnsigned  = "stack.commit_unsigned"   // 403: signers required, no valid SSH signature
	CodeStackHostKeyMismatch = "stack.host_key_mismatch" // 502: github.com did not present the pinned host key
	CodeStackFetchFailed     = "stack.fetch_failed"      // 502: fetch failed (key not added in GitHub, repo gone, network)
	CodeStackFetchTooLarge   = "stack.fetch_too_large"   // 413: the revision is larger than the fetch limit
	CodeStackKeyMissing      = "stack.key_missing"       // 409: no deploy key for this stack on this node (stack.key.create first)
	CodeStackNotFound        = "stack.not_found"         // 404
)

func init() {
	for _, c := range []string{CodeStackOperatorOnly, CodeStackNotApproved, CodeStackRefNotAllowed, CodeStackCommitUnsigned} {
		securityStatus[c] = 403
	}
	securityStatus[CodeStackHostKeyMismatch] = 502
	securityStatus[CodeStackFetchFailed] = 502
	securityStatus[CodeStackFetchTooLarge] = 413
	securityStatus[CodeStackKeyMissing] = 409
	securityStatus[CodeStackNotFound] = 404
}

// StackIDPattern: a stack is addressed by st-<ULID of the control plane's stack>, lower case (N14: never a display name).
var StackIDPattern = regexp.MustCompile(`^st-[0-9a-hjkmnp-tv-z]{26}$`)

// ValidStackID checks a stack id.
func ValidStackID(id string) error {
	if !StackIDPattern.MatchString(id) {
		return invalid("stackId must match ^st-<ulid>$")
	}
	return nil
}

// StackKeyArgs are the arguments of stack.key.create|rotate|delete.
type StackKeyArgs struct {
	StackID string `json:"stackId"`
}

// Validate checks the stack id.
func (a StackKeyArgs) Validate() error { return ValidStackID(a.StackID) }

// StackKeyResult is the answer of stack.key.create|rotate: only the public half ever leaves the node.
type StackKeyResult struct {
	PublicKey   string `json:"publicKey"`   // "ssh-ed25519 AAAA... opennexus-<stackId>"
	Fingerprint string `json:"fingerprint"` // "SHA256:<43 base64>"
	Pending     bool   `json:"pending,omitempty"`
}

// StackApproval is one line of approved-stacks as stack.approvals.list returns it.
type StackApproval struct {
	StackID string `json:"stackId"`
	Repo    string `json:"repo"`
	Ref     string `json:"ref"`
	Key     string `json:"key"`
	Signers string `json:"signers,omitempty"`
	Comment string `json:"comment,omitempty"`
}

// StackApprovalsResult is the answer of stack.approvals.list (read only).
type StackApprovalsResult struct {
	Path    string          `json:"path"`
	State   string          `json:"state"`
	Entries []StackApproval `json:"entries"`
}
