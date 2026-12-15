package ops

import (
	"regexp"
	"strings"
)

// Operator compose stacks (ADR-0030, contracts/nexusd-ops.md "Eigene Compose-Stacks"): error codes, identifiers and the shapes of
// the stack.* operations. The operations are registered together with their Incus implementation (after the phase-0 spike);
// these definitions are the contract the parser (internal/compose), the approval list (internal/stackapprove) and the console
// command already use.

// Error codes of stacks.
const (
	CodeStackOperatorOnly     = "stack.operator_only"     // 403: only operator roles (control plane; nexusd never sees customers)
	CodeStackNotApproved      = "stack.not_approved"      // 403: not in /etc/opennexus/approved-stacks, or repo/key differ
	CodeStackRefNotAllowed    = "stack.ref_not_allowed"   // 403: the ref is not the approved ref rule, or the commit is not reachable
	CodeStackCommitUnsigned   = "stack.commit_unsigned"   // 403: signers required, no valid SSH signature
	CodeStackHostKeyMismatch  = "stack.host_key_mismatch" // 502: github.com did not present the pinned host key
	CodeStackFetchFailed      = "stack.fetch_failed"      // 502: fetch failed (key not added in GitHub, repo gone, network)
	CodeStackFetchTooLarge    = "stack.fetch_too_large"   // 413: the revision is larger than the fetch limit
	CodeStackKeyMissing       = "stack.key_missing"       // 409: no deploy key for this stack on this node (stack.key.create first)
	CodeStackVariablesMissing = "stack.variables_missing" // 422: a ${NAME} without default is not in the variable store of the stack (params.variables "service.NAME,…")
	CodeStackNotFound         = "stack.not_found"         // 404

	// Builds of a stack (ADR-0030 4.2; build.queue_full is in ops.go). A failed build changes nothing on the node.
	CodeBuildTimeout = "build.timeout" // 504: the build ran longer than its limit (the build instance is gone)
	CodeBuildOOM     = "build.oom"     // 422: the build ran out of memory
	CodeBuildFailed  = "build.failed"  // 422: the builder reported an error (params.service)
)

func init() {
	for _, c := range []string{CodeStackOperatorOnly, CodeStackNotApproved, CodeStackRefNotAllowed, CodeStackCommitUnsigned} {
		securityStatus[c] = 403
	}
	securityStatus[CodeStackHostKeyMismatch] = 502
	securityStatus[CodeStackFetchFailed] = 502
	securityStatus[CodeStackFetchTooLarge] = 413
	securityStatus[CodeStackKeyMissing] = 409
	securityStatus[CodeStackVariablesMissing] = 422
	securityStatus[CodeStackNotFound] = 404
	securityStatus[CodeBuildTimeout] = 504
	securityStatus[CodeBuildOOM] = 422
	securityStatus[CodeBuildFailed] = 422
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

// StackInspectArgs are the arguments of stack.inspect: fetch the ref in a throw-away build instance, resolve it to a commit and
// check the compose file there. Nothing changes on the node that outlives the call.
type StackInspectArgs struct {
	Cell    string `json:"cell"`
	StackID string `json:"stackId"`
	Repo    string `json:"repo"`
	Ref     string `json:"ref"` // a concrete ref (refs/heads/<branch>, refs/tags/<tag>) or a 40 hex commit
}

// Validate checks the shapes; the approval of the stack is the backend's check.
func (a StackInspectArgs) Validate() error {
	if err := ValidName(a.Cell); err != nil {
		return err
	}
	if err := ValidStackID(a.StackID); err != nil {
		return err
	}
	if err := validGit(a.Repo); err != nil {
		return err
	}
	if err := validRef(a.Ref); err != nil {
		return err
	}
	if !commitSHA.MatchString(a.Ref) && !strings.HasPrefix(a.Ref, "refs/heads/") && !strings.HasPrefix(a.Ref, "refs/tags/") {
		return invalid("ref must be refs/heads/<branch>, refs/tags/<tag> or a 40 hex commit")
	}
	return nil
}

// StackInspectImage is a pulled image of the file with the digest the tag resolved to and whether this node approved it.
type StackInspectImage struct {
	Service  string `json:"service"`
	Ref      string `json:"ref"`
	Digest   string `json:"digest"`
	Approved bool   `json:"approved"`
}

// StackInspectBuild is a service that is built from the repository.
type StackInspectBuild struct {
	Service    string `json:"service"`
	Context    string `json:"context"`
	Dockerfile string `json:"dockerfile"`
}

// Warnings of stack.inspect (stable ids, shown by the panel).
const (
	StackWarnEnvFileInRepo = "env_file_in_repo" // a file named by env_file exists in the repository: it is NEVER read
	StackWarnDotenvInRepo  = "dotenv_in_repo"   // a .env file exists in the repository root: it is NEVER read
	StackWarnIgnoredKeys   = "ignored_keys"     // keys that were read and dropped (labels, container_name, ...)
)

// StackInspectResult is the answer of stack.inspect.
type StackInspectResult struct {
	Commit        string              `json:"commit"`
	ComposeSHA256 string              `json:"composeSha256"`
	Compose       any                 `json:"compose"` // the normalised model (internal/compose.Stack); nil when the file has violations
	Violations    []Violation         `json:"violations"`
	Images        []StackInspectImage `json:"images"`
	Builds        []StackInspectBuild `json:"builds"`
	Warnings      []string            `json:"warnings"`
}
