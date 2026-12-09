// Package admitted is the list of worker nodes the main server trusts (ADR-0029, MN-20). admitted-nodes.json is the ONLY source from which
// nexus-relay takes connection targets and pinned keys: nexusd writes it, and only after a second signature (node.admit) or on revocation
// (node.revoke). joining-nodes.json holds the short-lived first-contact targets (node.join.expect): no key, no trust, just "this address may be
// asked for the join proof until <time>".
//
// Both files are public information (addresses and public keys) and live in a directory the relay user can read; they are written atomically
// by root. The package also renders the nftables table that confines the relay user's outgoing connections to exactly these addresses.
package admitted

import (
	"encoding/json"
	"errors"
	"fmt"
	"net/netip"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strings"
	"sync"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/fsutil"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/node"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pubkey"
)

// File names inside the shared directory.
const (
	AdmittedFile = "admitted-nodes.json"
	JoiningFile  = "joining-nodes.json"
	// DefaultDir is read by the relay (root-owned, world-readable: nothing in it is secret).
	DefaultDir = "/etc/opennexus/relay"

	maxNodes   = 256
	maxJoining = 64
	// MinJoinTTL and MaxJoinTTL bound a first-contact window (the join token lives 5 to 60 minutes).
	MinJoinTTL = 60 * time.Second
	MaxJoinTTL = 3600 * time.Second
)

var nodeIDRe = regexp.MustCompile(`^[A-Za-z0-9_-]{3,64}$`)

// ValidNodeID reports whether s is acceptable as a node id in these files.
func ValidNodeID(s string) bool { return nodeIDRe.MatchString(s) }

// Node is one admitted worker.
type Node struct {
	NodeID      string   `json:"nodeId"`
	Address     string   `json:"address"`     // <IP>:7701
	Fingerprint string   `json:"fingerprint"` // 64 hex, set fingerprint of Keys
	Keys        []string `json:"keys"`        // SPKI PEM, the pinned identity key set of the worker
	AdmittedAt  string   `json:"admittedAt"`
}

// Joining is a first-contact target: the relay may ask this address for the join proof until ExpiresAt.
type Joining struct {
	NodeID    string `json:"nodeId"`
	Address   string `json:"address"`
	ExpiresAt string `json:"expiresAt"`
}

type admittedDoc struct {
	V     int    `json:"v"`
	Nodes []Node `json:"nodes"`
}

type joiningDoc struct {
	V       int       `json:"v"`
	Joining []Joining `json:"joining"`
}

// ParseKeys checks the PEM keys of an entry strictly (one parser, internal/pubkey) and returns them with their set fingerprint.
func ParseKeys(pems []string) ([]pubkey.Key, [32]byte, error) {
	if n := len(pems); n == 0 || n > 8 {
		return nil, [32]byte{}, errors.New("keys: 1 to 8 keys")
	}
	var keys []pubkey.Key
	for _, p := range pems {
		k, err := pubkey.ParseOne([]byte(p), pubkey.Ed25519, pubkey.MLDSA65) // MN-40: {Ed25519, ML-DSA-65}
		if err != nil {
			return nil, [32]byte{}, err
		}
		for _, o := range keys {
			if o.Equal(k) {
				return nil, [32]byte{}, errors.New("keys: a key is listed twice")
			}
		}
		keys = append(keys, k)
	}
	if !hasEd25519(keys) {
		return nil, [32]byte{}, errors.New("keys: at least one Ed25519 key (the TLS pin)")
	}
	return keys, pubkey.SetFingerprint(keys), nil
}

func hasEd25519(keys []pubkey.Key) bool {
	for _, k := range keys {
		if k.Algorithm == pubkey.Ed25519 {
			return true
		}
	}
	return false
}

// Validate checks an entry as read from disk or built by node.admit: the id, the address (IP:7701, outside the bridge), the keys, and that the
// fingerprint belongs to the keys.
func (n Node) Validate(bridge netip.Prefix) error { return n.validate(workerAddr(bridge)) }

// addrCheck validates a worker address. workerAddr is the real rule; devAddr (loopback test workers of the development stack) only checks that
// it is an IP:port.
type addrCheck func(string) error

func workerAddr(bridge netip.Prefix) addrCheck {
	return func(a string) error { _, err := node.ParseWorkerAddress(a, bridge); return err }
}

func devAddr(a string) error {
	if _, err := netip.ParseAddrPort(a); err != nil {
		return errors.New("address must be <IP>:<port>")
	}
	return nil
}

func (n Node) validate(check addrCheck) error {
	if !ValidNodeID(n.NodeID) {
		return errors.New("nodeId is malformed")
	}
	if err := check(n.Address); err != nil {
		return err
	}
	_, fp, err := ParseKeys(n.Keys)
	if err != nil {
		return err
	}
	if n.Fingerprint != pubkey.Hex(fp) {
		return errors.New("fingerprint does not match the keys")
	}
	if _, err := time.Parse(time.RFC3339, n.AdmittedAt); err != nil {
		return errors.New("admittedAt is malformed")
	}
	return nil
}

// Store reads and writes the two files. All changes are serialised and atomic.
type Store struct {
	Dir    string
	Bridge netip.Prefix // cell bridge of this node; entries inside it are refused
	Now    func() time.Time

	mu sync.Mutex
}

func (s *Store) now() time.Time {
	if s.Now != nil {
		return s.Now()
	}
	return time.Now()
}

func (s *Store) path(f string) string { return filepath.Join(s.Dir, f) }

// Admitted returns the admitted nodes, sorted by id. A missing file is an empty list; a damaged file is an error (fail closed: the relay
// reads the same file and trusts nobody then).
func (s *Store) Admitted() ([]Node, error) {
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.loadAdmitted()
}

func (s *Store) loadAdmitted() ([]Node, error) {
	raw, err := os.ReadFile(s.path(AdmittedFile))
	if errors.Is(err, os.ErrNotExist) {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}
	doc, err := DecodeAdmitted(raw, s.Bridge)
	if err != nil {
		return nil, fmt.Errorf("%s: %w", AdmittedFile, err)
	}
	return doc, nil
}

// DecodeAdmitted parses and validates the content of admitted-nodes.json (strict: unknown fields, trailing data, bad entries, double ids).
func DecodeAdmitted(raw []byte, bridge netip.Prefix) ([]Node, error) {
	return decodeAdmitted(raw, workerAddr(bridge))
}

// DecodeAdmittedDev is DecodeAdmitted for the development stack and tests, where workers are fake listeners on loopback ports: any IP:port is
// accepted. Never used by a production relay (nexus-relay without --dev-plain-loopback).
func DecodeAdmittedDev(raw []byte) ([]Node, error) { return decodeAdmitted(raw, devAddr) }

func decodeAdmitted(raw []byte, check addrCheck) ([]Node, error) {
	var d admittedDoc
	if len(raw) > 1<<20 {
		return nil, errors.New("file too large")
	}
	if err := strictJSON(raw, &d); err != nil {
		return nil, err
	}
	if d.V != 1 || len(d.Nodes) > maxNodes {
		return nil, errors.New("unsupported version or too many entries")
	}
	seen := map[string]bool{}
	for _, n := range d.Nodes {
		if err := n.validate(check); err != nil {
			return nil, fmt.Errorf("node %q: %w", n.NodeID, err)
		}
		if seen[n.NodeID] {
			return nil, fmt.Errorf("node %q is listed twice", n.NodeID)
		}
		seen[n.NodeID] = true
	}
	return d.Nodes, nil
}

func strictJSON(raw []byte, v any) error {
	dec := json.NewDecoder(strings.NewReader(string(raw)))
	dec.DisallowUnknownFields()
	if err := dec.Decode(v); err != nil {
		return err
	}
	if dec.More() {
		return errors.New("trailing data")
	}
	return nil
}

func (s *Store) saveAdmitted(list []Node) error {
	sort.Slice(list, func(i, j int) bool { return list[i].NodeID < list[j].NodeID })
	if list == nil {
		list = []Node{}
	}
	raw, err := json.MarshalIndent(admittedDoc{V: 1, Nodes: list}, "", "  ")
	if err != nil {
		return err
	}
	if err := os.MkdirAll(s.Dir, 0o755); err != nil {
		return err
	}
	return fsutil.WriteAtomic(s.path(AdmittedFile), raw, 0o644)
}

// Admit adds an entry, or replaces the one with the same id (a re-admission: the second signature was given for exactly these keys). The
// address of another admitted node is refused.
func (s *Store) Admit(n Node) error {
	s.mu.Lock()
	defer s.mu.Unlock()
	if err := n.Validate(s.Bridge); err != nil {
		return err
	}
	list, err := s.loadAdmitted()
	if err != nil {
		return err
	}
	for _, o := range list {
		if o.NodeID != n.NodeID && o.Address == n.Address {
			return errors.New("address is already used by another admitted node")
		}
	}
	out := list[:0:0]
	for _, o := range list {
		if o.NodeID != n.NodeID {
			out = append(out, o)
		}
	}
	if len(out) >= maxNodes {
		return errors.New("too many admitted nodes")
	}
	out = append(out, n)
	if err := s.saveAdmitted(out); err != nil {
		return err
	}
	return s.dropJoiningLocked(n.NodeID)
}

// Revoke removes the entry and any first-contact target of the node. It reports whether an admitted entry existed.
func (s *Store) Revoke(nodeID string) (bool, error) {
	s.mu.Lock()
	defer s.mu.Unlock()
	list, err := s.loadAdmitted()
	if err != nil {
		return false, err
	}
	found := false
	out := list[:0:0]
	for _, o := range list {
		if o.NodeID == nodeID {
			found = true
			continue
		}
		out = append(out, o)
	}
	if found {
		if err := s.saveAdmitted(out); err != nil {
			return false, err
		}
	}
	return found, s.dropJoiningLocked(nodeID)
}

// ---- joining ---------------------------------------------------------------

func (s *Store) loadJoining() ([]Joining, error) {
	raw, err := os.ReadFile(s.path(JoiningFile))
	if errors.Is(err, os.ErrNotExist) {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}
	return DecodeJoining(raw, s.Bridge)
}

// DecodeJoining parses joining-nodes.json strictly. Expired entries are returned as they are; the caller filters with the clock.
func DecodeJoining(raw []byte, bridge netip.Prefix) ([]Joining, error) {
	return decodeJoining(raw, workerAddr(bridge))
}

// DecodeJoiningDev is DecodeJoining with the relaxed address rule of DecodeAdmittedDev.
func DecodeJoiningDev(raw []byte) ([]Joining, error) { return decodeJoining(raw, devAddr) }

func decodeJoining(raw []byte, check addrCheck) ([]Joining, error) {
	var d joiningDoc
	if len(raw) > 1<<18 {
		return nil, errors.New("file too large")
	}
	if err := strictJSON(raw, &d); err != nil {
		return nil, err
	}
	if d.V != 1 || len(d.Joining) > maxJoining {
		return nil, errors.New("unsupported version or too many entries")
	}
	for _, j := range d.Joining {
		if !ValidNodeID(j.NodeID) {
			return nil, errors.New("nodeId is malformed")
		}
		if err := check(j.Address); err != nil {
			return nil, err
		}
		if _, err := time.Parse(time.RFC3339, j.ExpiresAt); err != nil {
			return nil, errors.New("expiresAt is malformed")
		}
	}
	return d.Joining, nil
}

func (s *Store) saveJoining(list []Joining) error {
	if list == nil {
		list = []Joining{}
	}
	sort.Slice(list, func(i, j int) bool { return list[i].NodeID < list[j].NodeID })
	raw, err := json.MarshalIndent(joiningDoc{V: 1, Joining: list}, "", "  ")
	if err != nil {
		return err
	}
	if err := os.MkdirAll(s.Dir, 0o755); err != nil {
		return err
	}
	return fsutil.WriteAtomic(s.path(JoiningFile), raw, 0o644)
}

func (s *Store) dropJoiningLocked(nodeID string) error {
	list, err := s.loadJoining()
	if err != nil {
		return nil // a damaged joining file is never trusted by the relay either; do not block an admission or a revocation
	}
	out := list[:0:0]
	for _, j := range list {
		if j.NodeID != nodeID {
			out = append(out, j)
		}
	}
	if len(out) == len(list) {
		return nil
	}
	return s.saveJoining(out)
}

// Expect registers the first-contact target of a node that is joining. The address must be IP:7701 outside the bridge, the window 1 to 60
// minutes. An already admitted node cannot be put back into the joining state (it must be revoked first).
func (s *Store) Expect(nodeID, address string, ttl time.Duration) (time.Time, error) {
	if !ValidNodeID(nodeID) {
		return time.Time{}, errors.New("nodeId is malformed")
	}
	if _, err := node.ParseWorkerAddress(address, s.Bridge); err != nil {
		return time.Time{}, err
	}
	if ttl < MinJoinTTL || ttl > MaxJoinTTL {
		return time.Time{}, errors.New("ttlSeconds: 60 to 3600")
	}
	s.mu.Lock()
	defer s.mu.Unlock()
	adm, err := s.loadAdmitted()
	if err != nil {
		return time.Time{}, err
	}
	for _, a := range adm {
		if a.NodeID == nodeID {
			return time.Time{}, errors.New("node is already admitted")
		}
	}
	list, err := s.loadJoining()
	if err != nil {
		list = nil // damaged: start over, nothing was trusted from it
	}
	now := s.now()
	exp := now.Add(ttl).UTC()
	var out []Joining
	for _, j := range list {
		t, _ := time.Parse(time.RFC3339, j.ExpiresAt)
		if j.NodeID != nodeID && t.After(now) {
			out = append(out, j)
		}
	}
	if len(out) >= maxJoining {
		return time.Time{}, errors.New("too many nodes joining")
	}
	out = append(out, Joining{NodeID: nodeID, Address: address, ExpiresAt: exp.Format(time.RFC3339)})
	return exp, s.saveJoining(out)
}

// Active returns the first-contact targets that have not expired.
func (s *Store) Active() ([]Joining, error) {
	s.mu.Lock()
	defer s.mu.Unlock()
	list, err := s.loadJoining()
	if err != nil {
		return nil, err
	}
	now := s.now()
	var out []Joining
	for _, j := range list {
		if t, _ := time.Parse(time.RFC3339, j.ExpiresAt); t.After(now) {
			out = append(out, j)
		}
	}
	return out, nil
}

// Snapshot returns both lists (for the firewall render).
func (s *Store) Snapshot() ([]Node, []Joining, error) {
	adm, err := s.Admitted()
	if err != nil {
		return nil, nil, err
	}
	j, err := s.Active()
	if err != nil {
		return nil, nil, err
	}
	return adm, j, nil
}
