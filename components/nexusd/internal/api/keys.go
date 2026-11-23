package api

import (
	"bytes"
	"context"
	"crypto/ed25519"
	"crypto/x509"
	"encoding/json"
	"encoding/pem"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"unicode"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// ParseKeys reads one or more PEM SPKI Ed25519 public keys.
func ParseKeys(data []byte) ([]ed25519.PublicKey, error) {
	var keys []ed25519.PublicKey
	for {
		var blk *pem.Block
		blk, data = pem.Decode(data)
		if blk == nil {
			break
		}
		if blk.Type != "PUBLIC KEY" {
			return nil, fmt.Errorf("unexpected PEM block %q", blk.Type)
		}
		pub, err := x509.ParsePKIXPublicKey(blk.Bytes)
		if err != nil {
			return nil, err
		}
		k, ok := pub.(ed25519.PublicKey)
		if !ok {
			return nil, errors.New("trusted key is not Ed25519")
		}
		keys = append(keys, k)
	}
	if len(keys) == 0 {
		return nil, errors.New("no public keys found")
	}
	return keys, nil
}

// EncodeKeys writes keys as PEM SPKI blocks.
func EncodeKeys(keys []ed25519.PublicKey) ([]byte, error) {
	var out []byte
	for _, k := range keys {
		der, err := x509.MarshalPKIXPublicKey(k)
		if err != nil {
			return nil, err
		}
		out = append(out, pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: der})...)
	}
	return out, nil
}

func writeFile(path string, data []byte, mode os.FileMode) error {
	tmp, err := os.CreateTemp(filepath.Dir(path), ".tmp-*")
	if err != nil {
		return err
	}
	defer os.Remove(tmp.Name())
	if err := tmp.Chmod(mode); err != nil {
		tmp.Close()
		return err
	}
	if _, err := tmp.Write(data); err != nil {
		tmp.Close()
		return err
	}
	if err := tmp.Sync(); err != nil {
		tmp.Close()
		return err
	}
	if err := tmp.Close(); err != nil {
		return err
	}
	return os.Rename(tmp.Name(), path)
}

// rotateKeys is host.keys.rotate: add and remove trusted control-plane
// keys. At least one key must remain. Second signature and rate limit are
// enforced before this runs.
func (h *Handler) rotateKeys(_ context.Context, a ops.HostKeysRotateArgs) (ops.KeysRotateResult, error) {
	parse := func(list []string) ([]ed25519.PublicKey, error) {
		var out []ed25519.PublicKey
		for _, p := range list {
			k, err := ParseKeys([]byte(p))
			if err != nil || len(k) != 1 {
				return nil, ops.Errorf(ops.CodeArgsInvalid, "keys must be single Ed25519 SPKI PEM blocks")
			}
			out = append(out, k[0])
		}
		return out, nil
	}
	add, err := parse(a.Add)
	if err != nil {
		return ops.KeysRotateResult{}, err
	}
	rem, err := parse(a.Remove)
	if err != nil {
		return ops.KeysRotateResult{}, err
	}
	h.keysMu.Lock()
	defer h.keysMu.Unlock()
	next := append([]ed25519.PublicKey{}, h.keys...)
	for _, k := range add {
		if !containsKey(next, k) {
			next = append(next, k)
		}
	}
	var kept []ed25519.PublicKey
	for _, k := range next {
		if !containsKey(rem, k) {
			kept = append(kept, k)
		}
	}
	if len(kept) == 0 {
		return ops.KeysRotateResult{}, ops.Errorf(ops.CodeArgsInvalid, "at least one trusted key must remain")
	}
	if h.opt.TrustedKeysPath != "" {
		data, err := EncodeKeys(kept)
		if err != nil {
			return ops.KeysRotateResult{}, err
		}
		if err := writeFile(h.opt.TrustedKeysPath, data, 0o644); err != nil {
			return ops.KeysRotateResult{}, err
		}
	}
	h.keys = kept
	return ops.KeysRotateResult{TrustedKeys: len(kept)}, nil
}

func containsKey(list []ed25519.PublicKey, k ed25519.PublicKey) bool {
	for _, x := range list {
		if bytes.Equal(x, k) {
			return true
		}
	}
	return false
}

// decommission is node.decommission: the node forgets its trusted keys and
// its WireGuard configuration. Data stays until the hand-over.
func (h *Handler) decommission(_ context.Context, _ ops.NoArgs) (ops.Empty, error) {
	h.keysMu.Lock()
	defer h.keysMu.Unlock()
	if p := h.opt.TrustedKeysPath; p != "" {
		if err := os.Remove(p); err != nil && !errors.Is(err, os.ErrNotExist) {
			return ops.Empty{}, err
		}
	}
	if h.opt.Decommission != nil {
		if err := h.opt.Decommission(); err != nil {
			return ops.Empty{}, err
		}
	}
	h.keys = nil
	return ops.Empty{}, nil
}

// Event metadata holds identifiers and numbers only: never env, passwords,
// tokens or free text. Only these keys are taken over.
var (
	argKeys = map[string]bool{
		"name": true, "cell": true, "service": true, "snapshotId": true, "id": true, "mode": true, "quiesce": true,
		"isolation": true, "kind": true, "runtime": true, "host": true, "port": true, "purgeData": true,
		"copyData": true, "other": true, "replacement": true, "buildId": true, "engine": true, "version": true,
		"exclusiveVolume": true, "policyExceptions": true, "exceptions": true,
	}
	resultKeys = map[string]bool{
		"outcome": true, "verified": true, "restarts": true, "restarted": true, "consistency": true, "state": true,
		"ok": true, "purgeAfter": true, "revision": true, "retired": true, "snapshotId": true,
		"preRestoreSnapshotId": true, "trustedKeys": true, "mode": true,
	}
)

func snake(s string) string {
	var b strings.Builder
	rs := []rune(s)
	for i, r := range rs {
		if unicode.IsUpper(r) {
			if i > 0 && !unicode.IsUpper(rs[i-1]) { // memoryMB -> memory_mb
				b.WriteByte('_')
			}
			r = unicode.ToLower(r)
		}
		b.WriteRune(r)
	}
	return b.String()
}

func toMap(v any) map[string]any {
	if v == nil {
		return nil
	}
	raw, err := json.Marshal(v)
	if err != nil {
		return nil
	}
	var m map[string]any
	if json.Unmarshal(raw, &m) != nil {
		return nil
	}
	return m
}

func scalarOrIDs(v any) (any, bool) {
	switch t := v.(type) {
	case string, bool, float64:
		return t, true
	case []any:
		for _, x := range t {
			if _, ok := x.(string); !ok {
				return nil, false
			}
		}
		return t, true
	}
	return nil, false
}

// argMetadata derives the metadata of an event from the validated args.
func argMetadata(args any) map[string]any {
	out := map[string]any{}
	m := toMap(args)
	for k, v := range m {
		if argKeys[k] {
			if sv, ok := scalarOrIDs(v); ok {
				out[snake(k)] = sv
			}
		}
	}
	if env, ok := m["env"].(map[string]any); ok {
		out["env_entries"] = len(env)
	}
	if ev, ok := m["evidence"].(map[string]any); ok {
		out["evidence_memory"] = ev["memory"]
	}
	if l, ok := m["limits"].(map[string]any); ok {
		for k, v := range l {
			out["limits_"+snake(k)] = v
		}
	}
	if al, ok := m["allow"].([]any); ok {
		out["allow_entries"] = len(al)
	}
	if k, ok := m["add"].([]any); ok {
		out["keys_added"] = len(k)
	}
	if k, ok := m["remove"].([]any); ok {
		out["keys_removed"] = len(k)
	}
	return out
}

// resultMetadata derives metadata from a result (outcomes and counts only).
func resultMetadata(res any) map[string]any {
	out := map[string]any{}
	m := toMap(res)
	for k, v := range m {
		if resultKeys[k] {
			if sv, ok := scalarOrIDs(v); ok {
				out["result_"+snake(k)] = sv
			}
		}
	}
	if v, ok := m["violations"].([]any); ok {
		out["violations"] = len(v)
	}
	return out
}
