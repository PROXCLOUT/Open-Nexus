// Package stackapprove is the node-local approval of operator compose stacks (ADR-0030 section 2.4), the trust anchor of stacks
// in the same class as approved-images (BC-04).
//
// The list is a plain file (default /etc/opennexus/approved-stacks), one stack per line, in exactly this order:
//
//	stack <stackId> repo ssh://git@github.com/<owner>/<repo>.git ref <ref-rule> key SHA256:<fingerprint> [signers /etc/opennexus/stack-signers/<stackId>]  # comment
//
// It is written ONLY by the operator on the host (`sudo nexusd stacks approve ...`, cmd/nexusd) and READ by nexusd. This package
// has no write function on purpose: no operation and nothing the control plane can reach adds a line. Unlike approved-images,
// the parse is strict: one malformed line, an unknown word or a stack id twice makes the WHOLE list unusable (state insecure,
// nothing approved), because a line here carries more than one fact (repository, ref, key) and a half-understood line must not
// approve anything.
package stackapprove

import (
	"bufio"
	"bytes"
	"errors"
	"fmt"
	"path"
	"regexp"
	"sort"
	"strings"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/rootfile"
)

// Paths on a real host (host-setup.sh creates the list empty).
const (
	DefaultPath       = "/etc/opennexus/approved-stacks"
	DefaultSignersDir = "/etc/opennexus/stack-signers"
)

// States, the same as approved-images.
const (
	StateOK       = rootfile.StateOK
	StateMissing  = rootfile.StateMissing
	StateInsecure = rootfile.StateInsecure
)

// MaxBytes bounds the file: nexusd reads it on every check.
var MaxBytes = int64(1 << 20)

// Policy says who must own the list (root on a host; the test's own uid in tests).
type Policy struct {
	UID int
	// SignersDir is where signer files must live (DefaultSignersDir when empty).
	SignersDir string
}

// RootPolicy is the policy of a real host.
var RootPolicy = Policy{UID: 0}

func (p Policy) signersDir() string {
	if p.SignersDir == "" {
		return DefaultSignersDir
	}
	return p.SignersDir
}

// Ref rule kinds.
const (
	RefBranch = "branch" // refs/heads/<name>: follows the branch
	RefTag    = "tag"    // refs/tags/<pattern>: '*' matches within one path component
	RefCommit = "commit" // a fixed 40-hex commit
)

// Entry is one approved stack.
type Entry struct {
	StackID string
	Repo    string // canonical ssh://git@github.com/<owner>/<repo>.git
	Ref     string // the rule as written
	RefKind string
	Key     string // SHA256:<43 base64>, fingerprint of the server's deploy key
	Signers string // path of the allowed_signers file, "" = signatures not required
	Comment string
}

// List is what was read from the file. State is never "ok" together with an error.
type List struct {
	Path    string
	State   string
	Err     error
	Entries []Entry
	byID    map[string]int
}

var (
	ghOwnerRe    = regexp.MustCompile(`^[A-Za-z0-9](?:[A-Za-z0-9-]{0,38})$`)
	ghRepoRe     = regexp.MustCompile(`^[A-Za-z0-9._-]{1,100}$`)
	fingerprint  = regexp.MustCompile(`^SHA256:[A-Za-z0-9+/]{43}$`)
	commitRe     = regexp.MustCompile(`^[0-9a-f]{40}$`)
	refComponent = regexp.MustCompile(`^[A-Za-z0-9_+-][A-Za-z0-9._+-]*$`)
	tagComponent = regexp.MustCompile(`^[A-Za-z0-9_+*-][A-Za-z0-9._+*-]*$`)
)

// NormalizeRepo accepts ssh://git@github.com/<owner>/<repo>[.git] and git@github.com:<owner>/<repo>[.git] and returns the
// canonical ssh:// form. Other hosts are refused (ADR-0030 2.2, operator decision 6: one pinned host key per host).
func NormalizeRepo(s string) (string, error) {
	s = strings.TrimSpace(s)
	var rest string
	switch {
	case strings.HasPrefix(s, "ssh://git@github.com/"):
		rest = strings.TrimPrefix(s, "ssh://git@github.com/")
	case strings.HasPrefix(s, "git@github.com:"):
		rest = strings.TrimPrefix(s, "git@github.com:")
	default:
		return "", errors.New("repository must be ssh://git@github.com/<owner>/<repo>.git (or git@github.com:<owner>/<repo>.git)")
	}
	rest = strings.TrimSuffix(rest, ".git")
	owner, repo, ok := strings.Cut(rest, "/")
	if !ok || !ghOwnerRe.MatchString(owner) || !ghRepoRe.MatchString(repo) || repo == "." || repo == ".." || strings.HasSuffix(repo, ".git") {
		return "", errors.New("repository must be <owner>/<repo> on github.com")
	}
	return "ssh://git@github.com/" + owner + "/" + repo + ".git", nil
}

// ParseRef checks a ref rule and returns its kind: refs/heads/<branch>, refs/tags/<pattern> (with '*'), or a 40-hex commit.
func ParseRef(s string) (string, error) {
	if commitRe.MatchString(s) {
		return RefCommit, nil
	}
	kind, name := "", ""
	switch {
	case strings.HasPrefix(s, "refs/heads/"):
		kind, name = RefBranch, strings.TrimPrefix(s, "refs/heads/")
	case strings.HasPrefix(s, "refs/tags/"):
		kind, name = RefTag, strings.TrimPrefix(s, "refs/tags/")
	default:
		return "", errors.New("ref must be refs/heads/<branch>, refs/tags/<pattern> or a 40-character commit")
	}
	if name == "" || len(s) > 200 || strings.Contains(name, "..") || strings.Contains(name, "@{") || strings.HasSuffix(name, ".lock") {
		return "", errors.New("invalid ref name")
	}
	comp := refComponent
	if kind == RefTag {
		comp = tagComponent
	}
	for _, c := range strings.Split(name, "/") {
		if !comp.MatchString(c) || strings.HasSuffix(c, ".") {
			return "", errors.New("invalid ref name")
		}
	}
	return kind, nil
}

// ValidFingerprint checks SHA256:<43 base64> (OpenSSH format).
func ValidFingerprint(s string) bool { return fingerprint.MatchString(s) }

// SignersPath is the only allowed signers file of a stack.
func (p Policy) SignersPath(stackID string) string { return path.Join(p.signersDir(), stackID) }

// Line is the canonical text of an entry (without comment), as the console writes it and the set hash covers it.
func (e Entry) Line() string {
	l := "stack " + e.StackID + " repo " + e.Repo + " ref " + e.Ref + " key " + e.Key
	if e.Signers != "" {
		l += " signers " + e.Signers
	}
	return l
}

// ParseLine reads one line body (without comment) strictly.
func ParseLine(body string, pol Policy) (Entry, error) {
	f := strings.Fields(body)
	if len(f) != 8 && len(f) != 10 {
		return Entry{}, errors.New("expected: stack <id> repo <url> ref <rule> key <fingerprint> [signers <path>]")
	}
	if f[0] != "stack" || f[2] != "repo" || f[4] != "ref" || f[6] != "key" || len(f) == 10 && f[8] != "signers" {
		return Entry{}, errors.New("expected the words stack, repo, ref, key [, signers] in this order")
	}
	e := Entry{StackID: f[1], Ref: f[5], Key: f[7]}
	if err := ops.ValidStackID(e.StackID); err != nil {
		return Entry{}, errors.New("stack id must be st-<ulid>")
	}
	repo, err := NormalizeRepo(f[3])
	if err != nil {
		return Entry{}, err
	}
	if repo != f[3] {
		return Entry{}, errors.New("repository is not in canonical form " + repo)
	}
	e.Repo = repo
	if e.RefKind, err = ParseRef(e.Ref); err != nil {
		return Entry{}, err
	}
	if !ValidFingerprint(e.Key) {
		return Entry{}, errors.New("key must be SHA256:<fingerprint>")
	}
	if len(f) == 10 {
		if f[9] != pol.SignersPath(e.StackID) {
			return Entry{}, fmt.Errorf("signers must be %s", pol.SignersPath(e.StackID))
		}
		e.Signers = f[9]
	}
	return e, nil
}

// Parse reads the whole list strictly: any malformed line, a NUL byte, an over-long line or a stack id twice is an error.
func Parse(data []byte, pol Policy) ([]Entry, error) {
	if bytes.IndexByte(data, 0) >= 0 {
		return nil, errors.New("the list contains a NUL byte")
	}
	var out []Entry
	seen := map[string]bool{}
	sc := bufio.NewScanner(bytes.NewReader(data))
	sc.Buffer(make([]byte, 0, 4096), 64<<10)
	no := 0
	for sc.Scan() {
		no++
		body, comment, _ := strings.Cut(sc.Text(), "#")
		if strings.TrimSpace(body) == "" {
			continue
		}
		e, err := ParseLine(body, pol)
		if err != nil {
			return nil, fmt.Errorf("line %d: %v", no, err)
		}
		if seen[e.StackID] {
			return nil, fmt.Errorf("line %d: stack %s is listed twice", no, e.StackID)
		}
		seen[e.StackID] = true
		e.Comment = strings.TrimSpace(comment)
		out = append(out, e)
	}
	if err := sc.Err(); err != nil {
		return nil, err
	}
	sort.Slice(out, func(i, j int) bool { return out[i].StackID < out[j].StackID })
	return out, nil
}

// Load reads the list. It never returns an error: a list that cannot be trusted is a List with State missing/insecure and no
// entries, so every check against it says "not approved" (fail closed). Nothing is cached: every check reads the file again.
func Load(p string, pol Policy) *List {
	l := &List{Path: p, State: StateMissing, byID: map[string]int{}}
	data, state, err := rootfile.Read(p, rootfile.Options{UID: pol.UID, Max: MaxBytes})
	if state != StateOK {
		l.State, l.Err = state, err
		return l
	}
	entries, err := Parse(data, pol)
	if err != nil {
		l.State, l.Err = StateInsecure, err
		return l
	}
	l.State, l.Entries = StateOK, entries
	for i, e := range entries {
		l.byID[e.StackID] = i
	}
	return l
}

// Lookup returns the entry of a stack (nil when absent or the list is not usable).
func (l *List) Lookup(stackID string) *Entry {
	if l == nil || l.State != StateOK {
		return nil
	}
	if i, ok := l.byID[stackID]; ok {
		return &l.Entries[i]
	}
	return nil
}

func notApproved(stackID, reason string, l *List) error {
	e := ops.Errorf(ops.CodeStackNotApproved, "stack %s is not approved on this node (%s)", stackID, reason)
	e.Params = map[string]any{"stackId": stackID, "reason": reason}
	if l != nil && l.State != StateOK {
		e.Params["list"] = l.State
	}
	return e
}

// Authorize checks a fetch or deploy request against the list: the stack must be listed with exactly this repository and key
// fingerprint (stack.not_approved), and ref must be allowed by the rule (stack.ref_not_allowed): for a branch rule the same
// refs/heads/<name>, for a tag rule a refs/tags/<name> matching the pattern, for a commit rule the commit itself. Whether the
// commit is reachable from the ref and signed is checked where git runs (the build instance), not here.
func (l *List) Authorize(stackID, repo, key, ref string) (*Entry, error) {
	e := l.Lookup(stackID)
	if e == nil {
		reason := "not_listed"
		if l == nil {
			reason = "list_missing"
		} else if l.State != StateOK {
			reason = "list_" + l.State
		}
		return nil, notApproved(stackID, reason, l)
	}
	if canon, err := NormalizeRepo(repo); err != nil || canon != e.Repo {
		return nil, notApproved(stackID, "repo_mismatch", l)
	}
	if key != e.Key {
		return nil, notApproved(stackID, "key_mismatch", l)
	}
	if !e.AllowsRef(ref) {
		err := ops.Errorf(ops.CodeStackRefNotAllowed, "ref %s is not allowed by the approved rule %s", ref, e.Ref)
		err.Params = map[string]any{"stackId": stackID, "ref": ref, "rule": e.Ref}
		return nil, err
	}
	return e, nil
}

// AllowsRef applies the ref rule to a concrete ref (see Authorize).
func (e Entry) AllowsRef(ref string) bool {
	switch e.RefKind {
	case RefCommit:
		return ref == e.Ref
	case RefBranch:
		return ref == e.Ref
	case RefTag:
		if kind, err := ParseRef(ref); err != nil || kind != RefTag || strings.Contains(ref, "*") {
			return false
		}
		ok, err := path.Match(e.Ref, ref)
		return err == nil && ok
	}
	return false
}

// Result is the answer of stack.approvals.list.
func (l *List) Result() ops.StackApprovalsResult {
	res := ops.StackApprovalsResult{Path: l.Path, State: l.State, Entries: []ops.StackApproval{}}
	for _, e := range l.Entries {
		res.Entries = append(res.Entries, ops.StackApproval{StackID: e.StackID, Repo: e.Repo, Ref: e.Ref, Key: e.Key, Signers: e.Signers, Comment: e.Comment})
	}
	return res
}

// Source gives the current list (read again on every call).
type Source func() *List

// FromFile is the Source of a file.
func FromFile(p string, pol Policy) Source {
	return func() *List { return Load(p, pol) }
}
