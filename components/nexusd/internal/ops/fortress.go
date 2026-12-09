package ops

import (
	"crypto/rand"
	"crypto/sha256"
	"encoding/hex"
	"encoding/pem"
	"io"
	"net/netip"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"time"
)

// NewULID returns a lowercase Crockford-base32 ULID (26 characters) for t,
// reading randomness from r (crypto/rand if nil).
func NewULID(t time.Time, r io.Reader) string {
	if r == nil {
		r = rand.Reader
	}
	var b [16]byte
	ms := uint64(t.UnixMilli())
	for i := 0; i < 6; i++ {
		b[i] = byte(ms >> (8 * (5 - i)))
	}
	if _, err := io.ReadFull(r, b[6:]); err != nil {
		panic(err) // the OS random source failing is unrecoverable
	}
	const alphabet = "0123456789abcdefghjkmnpqrstvwxyz"
	out := make([]byte, 26)
	// 128 bits, left-padded with two zero bits to 130 = 26 * 5.
	var acc uint
	var bits int
	idx := 25
	for i := 15; i >= 0; i-- {
		acc |= uint(b[i]) << bits
		bits += 8
		for bits >= 5 {
			out[idx] = alphabet[acc&31]
			idx--
			acc >>= 5
			bits -= 5
		}
	}
	if bits > 0 {
		out[idx] = alphabet[acc&31]
	}
	return string(out)
}

// NewCellName returns "c-<ulid>"; NewServiceName returns "s-<ulid>".
func NewCellName(t time.Time) string    { return "c-" + NewULID(t, nil) }
func NewServiceName(t time.Time) string { return "s-" + NewULID(t, nil) }

// Evidence selects what cell.quarantine and node.isolate preserve.
type Evidence struct {
	Memory bool `json:"memory"`
}

// CellCloneArgs are the arguments of cell.clone.
type CellCloneArgs struct {
	Name  string `json:"name"`
	Label string `json:"label"`
	From  struct {
		Cell       string `json:"cell"`
		SnapshotID string `json:"snapshotId"`
	} `json:"from"`
	Limits   *Limits `json:"limits"`
	CopyData bool    `json:"copyData"`
}

// Validate checks names, snapshot id and optional limits.
func (a CellCloneArgs) Validate() error {
	if err := ValidName(a.Name); err != nil {
		return err
	}
	if err := ValidLabel(a.Label); err != nil {
		return err
	}
	if err := (SnapshotRef{Cell: a.From.Cell, ID: a.From.SnapshotID}).Validate(); err != nil {
		return err
	}
	if a.Limits != nil {
		return a.Limits.Validate()
	}
	return nil
}

// CellUpdateLimitsArgs are the arguments of cell.update_limits.
type CellUpdateLimitsArgs struct {
	Name   string `json:"name"`
	Limits Limits `json:"limits"`
}

// Validate checks name and limits.
func (a CellUpdateLimitsArgs) Validate() error {
	if err := ValidName(a.Name); err != nil {
		return err
	}
	return a.Limits.Validate()
}

// CellLimitsResult is the result of cell.update_limits.
type CellLimitsResult struct {
	Cell
	Restarted bool `json:"restarted"`
}

// CellDeleteResult is the result of cell.delete (marks only).
type CellDeleteResult struct {
	State      string `json:"state"`
	PurgeAfter string `json:"purgeAfter"`
}

// CellEgressSetArgs are the arguments of cell.egress.set.
type CellEgressSetArgs struct {
	Name  string   `json:"name"`
	Mode  string   `json:"mode"`
	Allow []string `json:"allow"`
}

// Validate checks name, mode and the allow list. Port 25 is rejected with
// egress.port25_forbidden regardless of what the control plane checked.
func (a CellEgressSetArgs) Validate() error {
	if err := ValidName(a.Name); err != nil {
		return err
	}
	if a.Mode != "default" && a.Mode != "strict" {
		return Errorf(CodeEgressInvalid, "mode must be default or strict")
	}
	return ValidateEgressAllow(a.Allow)
}

// EgressResult is the result of cell.egress.set.
type EgressResult struct {
	Name      string   `json:"name"`
	Mode      string   `json:"mode"`
	Allow     []string `json:"allow"`
	AppliedAt string   `json:"appliedAt"`
}

var (
	digits    = regexp.MustCompile(`^[0-9]{1,5}$`)
	portRange = regexp.MustCompile(`^[0-9]{1,5}-[0-9]{1,5}$`)
)

// portSpec parses "443", "8000-8100" or "*" into lo..hi.
func portSpec(s string) (lo, hi int, ok bool) {
	switch {
	case s == "*":
		return 1, 65535, true
	case digits.MatchString(s):
		n, _ := strconv.Atoi(s)
		return n, n, n >= 1 && n <= 65535
	case portRange.MatchString(s):
		a, b, _ := strings.Cut(s, "-")
		l, _ := strconv.Atoi(a)
		h, _ := strconv.Atoi(b)
		return l, h, l >= 1 && h <= 65535 && l <= h
	}
	return 0, 0, false
}

func splitHostPort(e string) (host, port string, ok bool) {
	i := strings.LastIndexByte(e, ':')
	if i <= 0 || i == len(e)-1 {
		return "", "", false
	}
	return e[:i], e[i+1:], true
}

// ValidateEgressAllow checks the allow list of cell.egress.set (max 100
// entries "host:port"). Every entry whose port is 25, a range containing 25
// or the wildcard is rejected first with egress.port25_forbidden.
func ValidateEgressAllow(allow []string) error {
	if len(allow) > 100 {
		return Errorf(CodeEgressInvalid, "allow has too many entries (max 100)")
	}
	for _, e := range allow {
		if _, p, ok := splitHostPort(e); ok {
			if lo, hi, ok := portSpec(p); ok && lo <= 25 && 25 <= hi {
				return Errorf(CodePort25Forbidden, "port 25 is never allowed (entry %q)", e)
			}
		}
	}
	for _, e := range allow {
		h, p, ok := splitHostPort(e)
		if !ok || len(e) > 300 {
			return Errorf(CodeEgressInvalid, "entry must be host:port")
		}
		if _, _, ok := portSpec(p); !ok || p == "*" {
			return Errorf(CodeEgressInvalid, "invalid port in entry")
		}
		if !validEgressHost(h) {
			return Errorf(CodeEgressInvalid, "invalid host in entry")
		}
		if ForbiddenEgressHost(h) {
			return Errorf(CodeEgressInvalid, "destination %q is a private, loopback, link-local, multicast or wildcard range and can never be allowed", h)
		}
	}
	return nil
}

// forbiddenDst lists the destinations no allow entry may touch (B-06): the
// management and neighbour networks, loopback, link-local (cloud metadata),
// CGNAT, multicast, reserved space, "this network" and their IPv6 equivalents.
// An entry is rejected when its prefix overlaps any of them, so a wildcard
// such as 0.0.0.0/0 or 8.0.0.0/5 is rejected as well. Exceptions can only come
// from the node configuration, never from an operation.
var forbiddenDst = mustPrefixes(
	"0.0.0.0/8", "10.0.0.0/8", "100.64.0.0/10", "127.0.0.0/8", "169.254.0.0/16", "172.16.0.0/12",
	"192.0.0.0/24", "192.168.0.0/16", "198.18.0.0/15", "224.0.0.0/3",
	"::/128", "::1/128", "::ffff:0:0/96", "64:ff9b::/96", "100::/64", "fc00::/7", "fe80::/10", "ff00::/8",
)

func mustPrefixes(s ...string) []netip.Prefix {
	out := make([]netip.Prefix, len(s))
	for i, p := range s {
		out[i] = netip.MustParsePrefix(p)
	}
	return out
}

// ForbiddenEgressPrefix reports whether p overlaps a forbidden destination.
func ForbiddenEgressPrefix(p netip.Prefix) bool {
	p = p.Masked()
	for _, f := range forbiddenDst {
		if f.Overlaps(p) {
			return true
		}
	}
	return false
}

// ForbiddenEgressAddr reports whether a resolved address is forbidden.
func ForbiddenEgressAddr(a netip.Addr) bool {
	return ForbiddenEgressPrefix(netip.PrefixFrom(a.Unmap(), a.Unmap().BitLen()))
}

// ForbiddenEgressHost reports whether a validated host part of an entry is
// an IP address or prefix in a forbidden range. DNS names are checked by
// nexusd after resolution (names cannot be judged here).
func ForbiddenEgressHost(h string) bool {
	if strings.HasPrefix(h, "[") && strings.HasSuffix(h, "]") {
		h = h[1 : len(h)-1]
	}
	if p, err := netip.ParsePrefix(h); err == nil {
		return ForbiddenEgressPrefix(p)
	}
	if a, err := netip.ParseAddr(h); err == nil {
		return ForbiddenEgressAddr(a)
	}
	return false
}

func validEgressHost(h string) bool {
	if strings.HasPrefix(h, "[") && strings.HasSuffix(h, "]") {
		inner := h[1 : len(h)-1]
		if _, err := netip.ParsePrefix(inner); err == nil {
			return true
		}
		a, err := netip.ParseAddr(inner)
		return err == nil && a.Is6()
	}
	if _, err := netip.ParsePrefix(h); err == nil {
		return !strings.Contains(h, ":")
	}
	if a, err := netip.ParseAddr(h); err == nil {
		return a.Is4()
	}
	h = strings.TrimPrefix(h, "*.")
	if i := strings.LastIndexByte(h, '.'); strings.Trim(h[i+1:], "0123456789") == "" {
		return false // numeric last label: a malformed IP address, not a name
	}
	return ValidHost(h) == nil
}

// CellQuarantineArgs are the arguments of cell.quarantine.
type CellQuarantineArgs struct {
	Name     string   `json:"name"`
	Evidence Evidence `json:"evidence"`
}

// Validate checks the cell name.
func (a CellQuarantineArgs) Validate() error { return ValidName(a.Name) }

// QuarantineResult is the result of cell.quarantine.
type QuarantineResult struct {
	SnapshotID    string  `json:"snapshotId"`
	MemoryDumpRef *string `json:"memoryDumpRef"`
	QuarantinedAt string  `json:"quarantinedAt"`
}

// CellCompareArgs are the arguments of cell.compare.
type CellCompareArgs struct {
	Name  string `json:"name"`
	Other string `json:"other"`
}

// Validate checks both names.
func (a CellCompareArgs) Validate() error {
	if err := ValidName(a.Name); err != nil {
		return err
	}
	return ValidName(a.Other)
}

// PathChange is one entry of cell.compare.
type PathChange struct {
	Path   string `json:"path"`
	Change string `json:"change"` // added | removed | modified
}

// CompareResult is the result of cell.compare (metadata only, never contents).
type CompareResult struct {
	Added     int          `json:"added"`
	Removed   int          `json:"removed"`
	Modified  int          `json:"modified"`
	Truncated bool         `json:"truncated"`
	Paths     []PathChange `json:"paths"`
}

// MaxComparePaths bounds cell.compare.
const MaxComparePaths = 1000

// CellReleaseArgs are the arguments of cell.release.
type CellReleaseArgs struct {
	Name        string `json:"name"`
	Replacement string `json:"replacement"`
}

// Validate checks names.
func (a CellReleaseArgs) Validate() error {
	if err := ValidName(a.Name); err != nil {
		return err
	}
	if a.Replacement != "" {
		if err := ValidName(a.Replacement); err != nil {
			return err
		}
		if a.Replacement == a.Name {
			return invalid("replacement must differ from name")
		}
	}
	return nil
}

// ReleaseResult is the result of cell.release.
type ReleaseResult struct {
	Cell    Cell    `json:"cell"`
	Retired *string `json:"retired"`
}

// SnapshotDiffResult is the result of snapshot.diff (impact of a restore, N2).
type SnapshotDiffResult struct {
	Since        string         `json:"since"`
	ChangedFiles int            `json:"changedFiles"`
	NewFiles     int            `json:"newFiles"`
	RemovedFiles int            `json:"removedFiles"`
	Databases    []DatabaseDiff `json:"databases"`
}

// DatabaseDiff reports rows written since a snapshot (nil: unknown).
type DatabaseDiff struct {
	Service string `json:"service"`
	NewRows *int64 `json:"newRows"`
}

// RestoreResult is the result of snapshot.restore.
type RestoreResult struct {
	PreRestoreSnapshotID string `json:"preRestoreSnapshotId"`
}

// BuildLimits are the hard limits of a build cell.
type BuildLimits struct {
	CPU            int `json:"cpu"`
	MemoryMB       int `json:"memoryMB"`
	DiskGB         int `json:"diskGB"`
	TimeoutSeconds int `json:"timeoutSeconds"`
}

var dockerfilePath = regexp.MustCompile(`^[A-Za-z0-9._/-]{1,200}$`)

// BuildRunArgs are the arguments of build.run (N8).
type BuildRunArgs struct {
	BuildID    string      `json:"buildId"`
	Cell       string      `json:"cell"`
	Source     Source      `json:"source"`
	Dockerfile string      `json:"dockerfile"`
	Limits     BuildLimits `json:"limits"`
}

// BuildCell is the throw-away cell of the build (b-<ulid>).
func (a BuildRunArgs) BuildCell() string {
	m := buildName.FindStringSubmatch(a.BuildID)
	if m == nil {
		return ""
	}
	return "b-" + m[2]
}

// Validate checks ids, source and limits.
func (a BuildRunArgs) Validate() error {
	if !buildName.MatchString(a.BuildID) {
		return invalid("buildId must be b-<ulid>")
	}
	if err := ValidName(a.Cell); err != nil {
		return err
	}
	if err := validGit(a.Source.Git); err != nil {
		return err
	}
	if err := validRef(a.Source.Ref); err != nil {
		return err
	}
	if d := a.Dockerfile; d != "" && (!dockerfilePath.MatchString(d) || d[0] == '/' || d[0] == '-' || strings.Contains(d, "..")) {
		return invalid("invalid dockerfile path")
	}
	l := a.Limits
	if err := (Limits{CPU: l.CPU, MemoryMB: l.MemoryMB, DiskGB: l.DiskGB}).Validate(); err != nil {
		return err
	}
	if l.TimeoutSeconds < 1 || l.TimeoutSeconds > 7200 {
		return invalid("limits.timeoutSeconds must be 1-7200")
	}
	return nil
}

// BuildResult is the result of build.run.
type BuildResult struct {
	BuildID         string  `json:"buildId"`
	Outcome         string  `json:"outcome"` // succeeded | failed | timeout | oom
	ImageDigest     *string `json:"imageDigest"`
	SBOMRef         *string `json:"sbomRef"`
	DurationSeconds int     `json:"durationSeconds"`
}

// BaselineCheck is one entry of node.baseline.
type BaselineCheck struct {
	ID     string `json:"id"`
	OK     bool   `json:"ok"`
	Detail string `json:"detail"`
}

// BaselineResult is the result of node.baseline.
type BaselineResult struct {
	OK        bool            `json:"ok"`
	CheckedAt string          `json:"checkedAt"`
	Checks    []BaselineCheck `json:"checks"`
}

// BaselineIDs are the check ids of node.baseline.
// BaselineWorkerIDs are the checks only a worker has (ADR-0029).
var BaselineWorkerIDs = []string{"transport.hybrid_only"}

var BaselineIDs = []string{"ports.expected", "image.verified", "ssh.absent", "egress.default_deny", "management.isolated", "time.synced", "keys.pinned"}

// NodeIsolateArgs are the arguments of node.isolate.
type NodeIsolateArgs struct {
	Evidence Evidence `json:"evidence"`
}

// Validate has nothing to check.
func (NodeIsolateArgs) Validate() error { return nil }

// IsolatedCell is one entry of the node.isolate result.
type IsolatedCell struct {
	Name          string  `json:"name"`
	SnapshotID    string  `json:"snapshotId"`
	MemoryDumpRef *string `json:"memoryDumpRef"`
}

// IsolateResult is the result of node.isolate.
type IsolateResult struct {
	Cells      []IsolatedCell `json:"cells"`
	IsolatedAt string         `json:"isolatedAt"`
}

// NodeReleaseResult is the result of node.release.
type NodeReleaseResult struct {
	ReleasedAt string `json:"releasedAt"`
}

// HostKeysRotateArgs are the arguments of host.keys.rotate.
type HostKeysRotateArgs struct {
	// Kind is "signing" (default: the control plane keys in trusted-keys.pem) or "transport" (the relay keys in peer-tls.pem of a worker,
	// ADR-0029 MN-31).
	Kind   string   `json:"kind,omitempty"`
	Add    []string `json:"add"`
	Remove []string `json:"remove"`
}

// Kinds of host.keys.rotate.
const (
	KeyKindSigning   = "signing"
	KeyKindTransport = "transport"
)

// Validate checks the PEM blocks (SPKI public keys only).
func (a HostKeysRotateArgs) Validate() error {
	if a.Kind != "" && a.Kind != KeyKindSigning && a.Kind != KeyKindTransport {
		return invalid("kind must be signing or transport")
	}
	if len(a.Add)+len(a.Remove) == 0 || len(a.Add) > 16 || len(a.Remove) > 16 {
		return invalid("add/remove: 1 to 16 keys each")
	}
	for _, list := range [][]string{a.Add, a.Remove} {
		for _, p := range list {
			blk, rest := pem.Decode([]byte(p))
			if len(p) > 4096 || blk == nil || blk.Type != "PUBLIC KEY" || len(strings.TrimSpace(string(rest))) != 0 {
				return invalid("keys must be single PEM PUBLIC KEY blocks")
			}
		}
	}
	return nil
}

// KeysRotateResult is the result of host.keys.rotate.
type KeysRotateResult struct {
	TrustedKeys int `json:"trustedKeys"`
}

// validRef checks a git ref (shared with workload.deploy).
func validRef(r string) error {
	if r == "" || len(r) > 255 || r[0] == '-' || strings.Contains(r, "..") ||
		strings.IndexFunc(r, func(c rune) bool { return c <= ' ' || c >= 0x7f }) >= 0 ||
		strings.ContainsAny(r, "\\;&|$`<>\"'(){}!*") {
		return invalid("source.ref must be non-empty, without whitespace, control characters or '..' and not start with '-'")
	}
	return nil
}

// KeyFingerprint is the first 32 hex characters of SHA-256 over the DER of a
// PEM public key ("" if it is not PEM).
func KeyFingerprint(pemKey string) string {
	blk, _ := pem.Decode([]byte(pemKey))
	if blk == nil {
		return ""
	}
	sum := sha256.Sum256(blk.Bytes)
	return hex.EncodeToString(sum[:])[:32]
}

// RotateTarget is the approval target of host.keys.rotate: "node/" plus the
// sorted key fingerprints, so the passkey signature covers exactly these keys.
func (a HostKeysRotateArgs) RotateTarget() string {
	var add, rem []string
	for _, k := range a.Add {
		add = append(add, KeyFingerprint(k))
	}
	for _, k := range a.Remove {
		rem = append(rem, KeyFingerprint(k))
	}
	sort.Strings(add)
	sort.Strings(rem)
	kind := ""
	if a.Kind == KeyKindTransport { // a signing approval can never be replayed as a transport change, or the other way round
		kind = "transport/"
	}
	return "node/" + kind + "add:" + strings.Join(add, ",") + ";remove:" + strings.Join(rem, ",")
}
