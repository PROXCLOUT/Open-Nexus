package ops

import (
	"net/url"
	"strings"
)

// Private git repositories of customer services (ADR-0031, contracts/nexusd-ops.md "Private Git-Repos"): error codes, the strict
// URL rules and the shapes of git.key.create|rotate|delete and git.check. The deploy key belongs to ONE service (cell + service),
// is generated on the node and never leaves it; the fetch runs in a throw-away instance, never in the customer cell.

// Error codes of private git repositories.
const (
	CodeGitAuthFailed      = "git.auth_failed"       // 422: GitHub did not accept the key (params.hint = "add_deploy_key")
	CodeGitHostKeyMismatch = "git.host_key_mismatch" // 502: github.com did not present the pinned host key
	CodeGitFetchFailed     = "git.fetch_failed"      // 502: network, instance, or anything else (params.reason)
	CodeGitTooLarge        = "git.too_large"         // 413: the checkout is larger than the limit
	CodeGitTimeout         = "git.timeout"           // 504: the fetch did not finish in time
	CodeGitKeyMissing      = "git.key_missing"       // 409: no deploy key for this service (git.key.create first)
	CodeGitRefNotFound     = "git.ref_not_found"     // 422: the repository answers, but the ref does not exist
)

func init() {
	securityStatus[CodeGitAuthFailed] = 422
	securityStatus[CodeGitHostKeyMismatch] = 502
	securityStatus[CodeGitFetchFailed] = 502
	securityStatus[CodeGitTooLarge] = 413
	securityStatus[CodeGitTimeout] = 504
	securityStatus[CodeGitKeyMissing] = 409
	securityStatus[CodeGitRefNotFound] = 422
}

// GitHost is the only host private repositories can come from (pinned host key, ADR-0031).
const GitHost = "github.com"

// gitUserinfoOK is the one userinfo a git URL may carry: "git@" of an ssh URL. A password, a token (https://user:token@host/...) or
// any other user name is refused everywhere (ADR-0031): credentials in a URL end up in logs, process lists and error texts.
func gitUserinfoOK(u *url.URL) bool {
	if u.User == nil {
		return true
	}
	if _, has := u.User.Password(); has {
		return false
	}
	return u.Scheme == "ssh" && u.User.Username() == "git"
}

// HasURLCredentials reports whether a git URL carries credentials (user:token@, a password, a user name on https).
func HasURLCredentials(g string) bool {
	u, err := url.Parse(g)
	if err != nil {
		return strings.Contains(g, "@") && !strings.HasPrefix(g, "ssh://git@")
	}
	return !gitUserinfoOK(u)
}

// ValidPrivateGit checks the repository of a private source: exactly ssh://git@github.com/<owner>/<repo>.git (the control plane
// normalises git@github.com:owner/repo.git to this form).
func ValidPrivateGit(g string) error {
	rest, ok := strings.CutPrefix(g, "ssh://git@"+GitHost+"/")
	if !ok || len(g) > 300 {
		return invalid("a private repository must be ssh://git@github.com/<owner>/<repo>.git")
	}
	owner, name, ok := strings.Cut(rest, "/")
	if !ok || !strings.HasSuffix(name, ".git") {
		return invalid("a private repository must be ssh://git@github.com/<owner>/<repo>.git")
	}
	for _, part := range []string{owner, strings.TrimSuffix(name, ".git")} {
		if part == "" || part == "." || part == ".." || strings.Trim(part, "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789._-") != "" {
			return invalid("the repository name has characters that are not allowed")
		}
	}
	return nil
}

// GitKeyArgs are the arguments of git.key.create|rotate|delete: the key of one service.
type GitKeyArgs struct {
	Cell    string `json:"cell"`
	Service string `json:"service"`
}

// Validate checks cell and service names.
func (a GitKeyArgs) Validate() error {
	if err := ValidName(a.Cell); err != nil {
		return err
	}
	return ValidService(a.Service)
}

// GitKeyResult is the answer of git.key.create|rotate: only the public half ever leaves the node.
type GitKeyResult struct {
	PublicKey   string `json:"publicKey"`         // "ssh-ed25519 AAAA... opennexus-<service>"
	Fingerprint string `json:"fingerprint"`       // "SHA256:<43 base64>"
	Created     bool   `json:"created,omitempty"` // true when this call made the key (false: it was there already)
}

// GitCheckArgs are the arguments of git.check: can the key of the service read this ref?
type GitCheckArgs struct {
	Cell    string `json:"cell"`
	Service string `json:"service"`
	Git     string `json:"git"`
	Ref     string `json:"ref"`
}

// Validate checks the shapes.
func (a GitCheckArgs) Validate() error {
	if err := (GitKeyArgs{Cell: a.Cell, Service: a.Service}).Validate(); err != nil {
		return err
	}
	if err := validGit(a.Git); err != nil {
		return err
	}
	if err := ValidPrivateGit(a.Git); err != nil {
		return err
	}
	return validRef(a.Ref)
}

// GitCheckResult is the answer of git.check: the commit the ref points to.
type GitCheckResult struct {
	Commit string `json:"commit,omitempty"`
}
