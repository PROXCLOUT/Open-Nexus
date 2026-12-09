package node

import (
	"crypto/ed25519"
	"encoding/json"
	"errors"
	"fmt"
	"net/netip"
	"os"
	"path/filepath"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/fsutil"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pqsig"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pubkey"
)

// Key change of a worker (ADR-0029, MN-31, `opennexus node rekey` at the console, root). The node gets a new identity and is then UNKNOWN to the
// main server: the relay refuses it (node.pin_mismatch) until a human admits the new key set again with the second signature. There is no token
// this time; the proof is a signature of the OLD (admitted) identity over the TLS exporter of the asking connection and the new key set, so a
// server that only took over the address cannot answer it. The old private key is kept (0600) only until the new identity is activated.
const (
	PrevKeyFile = "node.key.previous" // the admitted identity before the rekey; removed by node.activate
	RekeyFile   = "rekey.json"        // fingerprint of the previous set, validity, answer counter (0600)

	// RekeyLifetime is how long the worker answers the rekey proof (the operator goes from the console to the panel).
	RekeyLifetime = 24 * time.Hour
	// RekeyExporterLabel binds the rekey proof to the channel.
	RekeyExporterLabel = "EXPORTER-opennexus-rekey-v1"
	// rekeyPurpose is the prefix of the signature (ADR-0029: own signatures of the identity key always carry opennexus-node-v1:<purpose>\n).
	rekeyPurpose = "opennexus-node-v1:rekey\n"
)

type rekeyState struct {
	PreviousFingerprint string `json:"previousFingerprint"`
	ExpiresAt           string `json:"expiresAt"`
	Answers             int    `json:"answers"`
}

// RekeyResult is what `nexusd node rekey` reports.
type RekeyResult struct {
	NodeID              string
	PreviousFingerprint string
	Fingerprint         string
}

// Rekey replaces the identity of a joined node: the current private key becomes node.key.previous (unless a rekey is already waiting for its
// admission: then the admitted key stays the previous one), a new key pair and certificate are created, the node is no longer active.
func Rekey(dir string, now time.Time) (*RekeyResult, error) {
	j, err := LoadJoined(dir)
	if err != nil {
		return nil, err
	}
	if j == nil {
		return nil, errors.New("this server has not joined a main server: nothing to rekey")
	}
	cur, err := EnsureIdentity(dir)
	if err != nil {
		return nil, err
	}
	prevFP := cur.Fingerprint()
	prev := filepath.Join(dir, PrevKeyFile)
	if _, err := os.Stat(prev); errors.Is(err, os.ErrNotExist) {
		raw, err := os.ReadFile(filepath.Join(dir, KeyFile))
		if err != nil {
			return nil, err
		}
		if err := fsutil.WriteAtomic(prev, raw, 0o600); err != nil {
			return nil, err
		}
		// the ML-DSA-65 half of the admitted identity signs the proof too (MN-41: hybrid once the set has one)
		if raw, err := os.ReadFile(filepath.Join(dir, PQKeyFile)); err == nil {
			if err := fsutil.WriteAtomic(filepath.Join(dir, PrevPQKeyFile), raw, 0o600); err != nil {
				return nil, err
			}
		} else if !errors.Is(err, os.ErrNotExist) {
			return nil, err
		}
	} else if err != nil {
		return nil, err
	} else if st, err := loadRekey(dir); err == nil {
		prevFP = st.PreviousFingerprint // a second rekey before the admission: the admitted identity is still the one that proves
	}
	for _, f := range []string{KeyFile, PubFile, CertFile, PQKeyFile} {
		if err := os.Remove(filepath.Join(dir, f)); err != nil && !errors.Is(err, os.ErrNotExist) {
			return nil, err
		}
	}
	next, err := EnsureIdentity(dir)
	if err != nil {
		return nil, err
	}
	if _, err := Certificate(dir, now); err != nil {
		return nil, err
	}
	st, _ := json.MarshalIndent(rekeyState{PreviousFingerprint: prevFP, ExpiresAt: now.Add(RekeyLifetime).UTC().Format(time.RFC3339)}, "", "  ")
	if err := fsutil.WriteAtomic(filepath.Join(dir, RekeyFile), st, 0o600); err != nil {
		return nil, err
	}
	j.Active, j.ActivatedAt = false, ""
	data, _ := json.MarshalIndent(j, "", "  ")
	if err := fsutil.WriteAtomic(filepath.Join(dir, JoinedFile), data, 0o640); err != nil {
		return nil, err
	}
	return &RekeyResult{NodeID: j.NodeID, PreviousFingerprint: prevFP, Fingerprint: next.Fingerprint()}, nil
}

func loadRekey(dir string) (rekeyState, error) {
	var st rekeyState
	raw, err := os.ReadFile(filepath.Join(dir, RekeyFile))
	if err != nil {
		return st, err
	}
	return st, json.Unmarshal(raw, &st)
}

// RekeyMessage is what the old identity signs: purpose prefix, node id, exporter of the connection, fingerprint of the NEW key set.
func RekeyMessage(nodeID string, exporter []byte, newSetFP [32]byte) []byte {
	m := []byte(rekeyPurpose + nodeID + "\n")
	m = append(m, exporter...)
	return append(m, newSetFP[:]...)
}

// RekeyAnswer is the worker's reply to the rekey proof.
type RekeyAnswer struct {
	Keys        []string `json:"keys"`
	Fingerprint string   `json:"fingerprint"`
	Signature   []byte   `json:"signature"`             // Ed25519 of the previous identity over RekeyMessage
	SignaturePQ []byte   `json:"signaturePQ,omitempty"` // ML-DSA-65 of the previous identity (MN-41), when it had one
}

// AnswerRekeyProof signs the rekey proof with the previous key (counted before it is given; at most MaxProofAnswers, only within the lifetime).
func AnswerRekeyProof(dir string, now time.Time, exporter []byte) (*RekeyAnswer, error) {
	proofMu.Lock()
	defer proofMu.Unlock()
	st, err := loadRekey(dir)
	if err != nil {
		return nil, fmt.Errorf("%w: no rekey in progress", ErrProofRefused)
	}
	exp, err := time.Parse(time.RFC3339, st.ExpiresAt)
	if err != nil || !now.Before(exp) {
		return nil, ErrProofExpired
	}
	if st.Answers >= MaxProofAnswers {
		return nil, ErrProofExhausted
	}
	prev, err := loadPrivate(filepath.Join(dir, PrevKeyFile))
	if err != nil {
		return nil, fmt.Errorf("%w: previous key unavailable", ErrProofRefused)
	}
	j, err := LoadJoined(dir)
	if err != nil || j == nil {
		return nil, fmt.Errorf("%w: not joined", ErrProofRefused)
	}
	id, err := EnsureIdentity(dir)
	if err != nil {
		return nil, err
	}
	st.Answers++
	out, _ := json.MarshalIndent(st, "", "  ")
	if err := fsutil.WriteAtomic(filepath.Join(dir, RekeyFile), out, 0o600); err != nil {
		return nil, err
	}
	keys := make([]string, len(id.Keys))
	for i, k := range id.Keys {
		keys[i] = string(k.PEM())
	}
	msg := RekeyMessage(j.NodeID, exporter, id.SetFP)
	ans := &RekeyAnswer{Keys: keys, Fingerprint: id.Fingerprint(), Signature: ed25519.Sign(prev, msg)}
	prevPQ, err := loadPQ(filepath.Join(dir, PrevPQKeyFile))
	if err != nil {
		return nil, fmt.Errorf("%w: previous ML-DSA-65 key unreadable", ErrProofRefused)
	}
	if prevPQ != nil {
		if ans.SignaturePQ, err = pqsig.Sign(prevPQ, msg); err != nil {
			return nil, err
		}
	}
	return ans, nil
}

// VerifyRekeyProof checks the proof with the ADMITTED (old) key set, hybrid (pqsig): an Ed25519 signature always, and an ML-DSA-65 signature as
// soon as the old set holds an ML-DSA-65 key. The new set must differ, and it must not drop the ML-DSA-65 half the old set had (no downgrade).
func VerifyRekeyProof(old, next []pubkey.Key, nodeID string, exporter []byte, sig, sigPQ []byte) bool {
	newSetFP := pubkey.SetFingerprint(next)
	if pubkey.SetFingerprint(old) == newSetFP || (hasPQ(old) && !hasPQ(next)) {
		return false
	}
	v, err := pqsig.NewVerifier(old)
	if err != nil {
		return false
	}
	return v.Verify(RekeyMessage(nodeID, exporter, newSetFP), sig, sigPQ) == nil
}

func hasPQ(keys []pubkey.Key) bool {
	for _, k := range keys {
		if k.Algorithm == pubkey.MLDSA65 {
			return true
		}
	}
	return false
}

// clearRekey removes the previous key and the rekey state (node.activate: the new identity has been admitted).
func clearRekey(dir string) error {
	for _, f := range []string{PrevKeyFile, PrevPQKeyFile, RekeyFile} {
		if err := os.Remove(filepath.Join(dir, f)); err != nil && !errors.Is(err, os.ErrNotExist) {
			return err
		}
	}
	return nil
}

// SetPanelAddresses replaces the addresses of the main server in node.json (`opennexus node panel-address`, ADR-0029 "Adresse des Hauptservers
// ändert sich"; root at the console, no remote way). Same rules as the join file: IP literals, no loopback, link-local, multicast, not the
// worker's own address; 1 to 8.
func SetPanelAddresses(dir string, list []string) (*Joined, error) {
	j, err := LoadJoined(dir)
	if err != nil {
		return nil, err
	}
	if j == nil {
		return nil, errors.New("this server has not joined a main server")
	}
	if n := len(list); n == 0 || n > 8 {
		return nil, errors.New("1 to 8 addresses of the main server")
	}
	own, _ := netip.ParseAddrPort(j.Address)
	seen := map[string]bool{}
	var out []string
	for _, a := range list {
		a = strings.TrimSpace(a)
		ip, err := netip.ParseAddr(a)
		if err != nil || ip.Zone() != "" || ip.Unmap() != ip || ip.IsLoopback() || ip.IsUnspecified() || ip.IsMulticast() || ip.IsLinkLocalUnicast() {
			return nil, fmt.Errorf("%q is not a usable IP address of the main server", a)
		}
		if ip == own.Addr() {
			return nil, errors.New("the address of this worker cannot be the address of the main server")
		}
		if !seen[ip.String()] {
			seen[ip.String()] = true
			out = append(out, ip.String())
		}
	}
	j.PanelAddresses = out
	data, _ := json.MarshalIndent(j, "", "  ")
	if err := fsutil.WriteAtomic(filepath.Join(dir, JoinedFile), data, 0o640); err != nil {
		return nil, err
	}
	return j, nil
}
