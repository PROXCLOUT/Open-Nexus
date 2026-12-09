package api

import (
	"bytes"
	"context"
	"crypto/ed25519"
	"crypto/x509"
	"encoding/json"
	"encoding/pem"
	"errors"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/fsutil"
	"os"
	"path/filepath"
	"strings"
	"unicode"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/node"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pubkey"
)

// ParseKeys reads one or more PEM SPKI Ed25519 public keys with the strict shared parser (HP-23): a damaged block, a foreign block
// type or trailing data is an error, never a silently dropped key.
func ParseKeys(data []byte) ([]ed25519.PublicKey, error) {
	ks, err := pubkey.ParseMany(data, pubkey.Ed25519)
	if err != nil {
		return nil, err
	}
	keys := make([]ed25519.PublicKey, len(ks))
	for i, k := range ks {
		keys[i], _ = k.Ed25519()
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

// rotateKeys is host.keys.rotate: add and remove trusted control-plane
// keys. At least one key must remain. Second signature and rate limit are
// enforced before this runs.
func (h *Handler) rotateKeys(ctx context.Context, a ops.HostKeysRotateArgs) (ops.KeysRotateResult, error) {
	if a.Kind == ops.KeyKindTransport {
		return h.rotateTransport(a)
	}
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
		if err := fsutil.WriteAtomic(h.opt.TrustedKeysPath, data, 0o644); err != nil {
			return ops.KeysRotateResult{}, err
		}
	}
	h.keys = kept
	return ops.KeysRotateResult{TrustedKeys: len(kept)}, nil
}

// rotateTransport is host.keys.rotate kind "transport" (ADR-0029, MN-31): the pinned transport keys of the relay in peer-tls.pem of a worker.
// The listener reads the file on every handshake, so the change applies to the next connection. The swap of the relay key runs in two calls
// (add the new key, switch the relay, remove the old one): at least one key always remains, so the worker never locks the relay out by itself.
func (h *Handler) rotateTransport(a ops.HostKeysRotateArgs) (ops.KeysRotateResult, error) {
	if !h.opt.Worker {
		return ops.KeysRotateResult{}, ops.Errorf(ops.CodeArgsInvalid, "kind transport exists on workers only (the main server holds the relay key itself)")
	}
	path := h.opt.PeerTLSPath
	if path == "" {
		path = filepath.Join(h.opt.StateDir, node.PeerTLSFile)
	}
	one := func(list []string) ([]pubkey.Key, error) {
		var out []pubkey.Key
		for _, p := range list {
			k, err := pubkey.ParseOne([]byte(p), pubkey.Ed25519)
			if err != nil {
				return nil, ops.Errorf(ops.CodeArgsInvalid, "transport keys must be single Ed25519 SPKI PEM blocks")
			}
			out = append(out, k)
		}
		return out, nil
	}
	add, err := one(a.Add)
	if err != nil {
		return ops.KeysRotateResult{}, err
	}
	rem, err := one(a.Remove)
	if err != nil {
		return ops.KeysRotateResult{}, err
	}
	h.keysMu.Lock()
	defer h.keysMu.Unlock()
	raw, err := os.ReadFile(path)
	if err != nil {
		return ops.KeysRotateResult{}, err
	}
	cur, err := pubkey.ParseMany(raw, pubkey.Ed25519)
	if err != nil {
		return ops.KeysRotateResult{}, err
	}
	has := func(list []pubkey.Key, k pubkey.Key) bool {
		for _, o := range list {
			if o.Equal(k) {
				return true
			}
		}
		return false
	}
	for _, k := range add {
		if !has(cur, k) {
			cur = append(cur, k)
		}
	}
	var kept []pubkey.Key
	var out []byte
	for _, k := range cur {
		if !has(rem, k) {
			kept = append(kept, k)
			out = append(out, k.PEM()...)
		}
	}
	if len(kept) == 0 {
		return ops.KeysRotateResult{}, ops.Errorf(ops.CodeArgsInvalid, "at least one transport key must remain")
	}
	if len(kept) > 8 {
		return ops.KeysRotateResult{}, ops.Errorf(ops.CodeArgsInvalid, "at most 8 transport keys")
	}
	if err := fsutil.WriteAtomic(path, out, 0o644); err != nil {
		return ops.KeysRotateResult{}, err
	}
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
// its join state and the pinned relay key. Data stays until the hand-over.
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
		"exclusiveVolume": true, "documentRoot": true, "policyExceptions": true, "exceptions": true, "itemId": true, "phase": true, "scriptSha256": true,
		"reason": true, "ttlSeconds": true,
	}
	resultKeys = map[string]bool{
		"outcome": true, "verified": true, "restarts": true, "restarted": true, "consistency": true, "state": true,
		"ok": true, "purgeAfter": true, "revision": true, "retired": true, "snapshotId": true,
		"preRestoreSnapshotId": true, "sessionId": true, "endsAt": true, "trustedKeys": true, "mode": true, "exitCode": true, "timedOut": true, "durationMs": true,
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
