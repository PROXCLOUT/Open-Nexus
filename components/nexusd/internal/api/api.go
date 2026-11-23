// Package api is the HTTP surface of nexusd: signature verification, replay
// protection and dispatch of typed operations.
package api

import (
	"bytes"
	"context"
	"crypto/ed25519"
	"crypto/sha256"
	"encoding/base64"
	"encoding/json"
	"errors"
	"io"
	"log/slog"
	"net/http"
	"strconv"
	"strings"
	"sync"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/backend"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

const (
	maxSkew    = 60 * time.Second
	replayTTL  = 10 * time.Minute
	maxBody    = 1 << 20
	maxReqIDLn = 64
)

type request struct {
	RequestID string          `json:"requestId"`
	Op        string          `json:"op"`
	Args      json.RawMessage `json:"args"`
}

type response struct {
	OK     bool       `json:"ok"`
	Result any        `json:"result,omitempty"`
	Error  *ops.Error `json:"error,omitempty"`
}

type cached struct {
	hash    [sha256.Size]byte // of the raw request body
	status  int
	body    []byte
	expires time.Time
}

// opFunc decodes, validates and runs one operation.
type opFunc func(ctx context.Context, args json.RawMessage) (any, error)

// Handler serves /v1/ops and /v1/health.
type Handler struct {
	b backend.Backend
	// Gate, if set, is consulted before every op except node.info; a non-nil
	// error (node.not_joined) rejects the op. Used by worker mode.
	Gate func() error
	keys []ed25519.PublicKey
	ops  map[string]opFunc
	log  *slog.Logger
	now  func() time.Time
	mux  *http.ServeMux

	mu    sync.Mutex // serialises operations; guards cache
	cache map[string]cached
}

// New builds a Handler that accepts requests signed by any of keys.
func New(b backend.Backend, keys []ed25519.PublicKey, log *slog.Logger) *Handler {
	h := &Handler{b: b, keys: keys, log: log, now: time.Now, cache: map[string]cached{}}
	h.ops = map[string]opFunc{
		"host.info":                op(b.HostInfo),
		"host.health":              op(b.HostHealth),
		"cell.create":              op(b.CellCreate),
		"cell.delete":              op(b.CellDelete),
		"cell.start":               op(b.CellStart),
		"cell.stop":                op(b.CellStop),
		"cell.list":                op(b.CellList),
		"route.set":                op(b.RouteSet),
		"route.delete":             op(b.RouteDelete),
		"route.list":               op(b.RouteList),
		"snapshot.create":          op(b.SnapshotCreate),
		"snapshot.list":            op(b.SnapshotList),
		"snapshot.restore":         op(b.SnapshotRestore),
		"snapshot.delete":          op(b.SnapshotDelete),
		"cell.export":              op(b.CellExport),
		"cell.import":              op(b.CellImport),
		"workload.deploy":          op(b.WorkloadDeploy),
		"workload.logs":            op(b.WorkloadLogs),
		"workload.start":           op(b.WorkloadStart),
		"workload.stop":            op(b.WorkloadStop),
		"workload.restart":         op(b.WorkloadRestart),
		"workload.status":          op(b.WorkloadStatus),
		"workload.delete":          op(b.WorkloadDelete),
		"database.create":          op(b.DatabaseCreate),
		"database.delete":          op(b.DatabaseDelete),
		"database.rotate_password": op(b.DatabaseRotatePassword),
		"node.info":                op(b.NodeInfo),
		"system.update.apply":      op(b.SystemUpdateApply),
	}
	h.mux = http.NewServeMux()
	h.mux.HandleFunc("GET /v1/health", func(w http.ResponseWriter, _ *http.Request) {
		writeJSON(w, 200, []byte(`{"ok":true}`))
	})
	h.mux.HandleFunc("POST /v1/ops", h.handleOps)
	h.mux.HandleFunc("GET /v1/exports/{id}", h.handleExport)
	return h
}

// ServeHTTP implements http.Handler.
func (h *Handler) ServeHTTP(w http.ResponseWriter, r *http.Request) { h.mux.ServeHTTP(w, r) }

// op adapts a typed backend method to an opFunc with strict argument decoding.
func op[A interface{ Validate() error }, R any](f func(context.Context, A) (R, error)) opFunc {
	return func(ctx context.Context, raw json.RawMessage) (any, error) {
		var a A
		if len(raw) == 0 || string(raw) == "null" {
			raw = json.RawMessage("{}")
		}
		if err := decodeStrict(raw, &a); err != nil {
			return nil, err
		}
		if err := a.Validate(); err != nil {
			return nil, err
		}
		return f(ctx, a)
	}
}

// decodeStrict decodes exactly one JSON value, rejecting unknown fields and
// trailing data.
func decodeStrict(raw []byte, v any) *ops.Error {
	dec := json.NewDecoder(bytes.NewReader(raw))
	dec.DisallowUnknownFields()
	if err := dec.Decode(v); err != nil {
		return decodeError(err)
	}
	if _, err := dec.Token(); err != io.EOF {
		return ops.Errorf(ops.CodeOpInvalid, "trailing data after JSON value")
	}
	return nil
}

// decodeError maps unknown fields to op.invalid, everything else to args.invalid.
func decodeError(err error) *ops.Error {
	if strings.HasPrefix(err.Error(), "json: unknown field") {
		return ops.Errorf(ops.CodeOpInvalid, "%v", err)
	}
	return ops.Errorf(ops.CodeArgsInvalid, "malformed args: %v", err)
}

func (h *Handler) handleOps(w http.ResponseWriter, r *http.Request) {
	start := time.Now()
	body, err := io.ReadAll(http.MaxBytesReader(w, r.Body, maxBody))
	if err != nil {
		h.reply(w, 400, ops.Errorf(ops.CodeArgsInvalid, "cannot read body"))
		return
	}
	if aerr := h.verify(r, body); aerr != nil {
		h.log.Warn("request rejected", "code", aerr.Code, "remote", r.RemoteAddr)
		h.reply(w, aerr.Status(), aerr)
		return
	}

	var req request
	if e := decodeStrict(body, &req); e != nil {
		h.reply(w, e.Status(), e)
		return
	}
	if n := len(req.RequestID); n == 0 || n > maxReqIDLn {
		e := ops.Errorf(ops.CodeArgsInvalid, "requestId must be 1-%d characters", maxReqIDLn)
		h.reply(w, e.Status(), e)
		return
	}

	h.mu.Lock()
	defer h.mu.Unlock()
	now := h.now()
	for id, c := range h.cache {
		if now.After(c.expires) {
			delete(h.cache, id)
		}
	}
	hash := sha256.Sum256(body)
	if c, ok := h.cache[req.RequestID]; ok {
		if c.hash != hash {
			e := ops.Errorf(ops.CodeRequestConflict, "requestId already used with a different request")
			h.reply(w, e.Status(), e)
			return
		}
		h.log.Info("replayed response", "requestId", req.RequestID, "op", req.Op)
		writeJSON(w, c.status, c.body)
		return
	}

	status, out := h.execute(r.Context(), req)
	if status < 500 { // transient backend failures must stay retryable
		h.cache[req.RequestID] = cached{hash: hash, status: status, body: out, expires: now.Add(replayTTL)}
	}
	h.log.Info("op", "requestId", req.RequestID, "op", req.Op, "status", status, "ms", time.Since(start).Milliseconds())
	writeJSON(w, status, out)
}

func (h *Handler) execute(ctx context.Context, req request) (int, []byte) {
	fn, ok := h.ops[req.Op]
	if !ok {
		e := ops.Errorf(ops.CodeOpInvalid, "unknown op '%s'", req.Op)
		return e.Status(), marshal(response{Error: e})
	}
	if h.Gate != nil && req.Op != "node.info" {
		if err := h.Gate(); err != nil {
			e := ops.Errorf(ops.CodeNodeNotJoined, "%v", err)
			return e.Status(), marshal(response{Error: e})
		}
	}
	res, err := fn(ctx, req.Args)
	if err == nil {
		return 200, marshal(response{OK: true, Result: res})
	}
	var oe *ops.Error
	if !errors.As(err, &oe) {
		h.log.Error("backend failure", "op", req.Op, "err", err)
		oe = ops.Errorf(ops.CodeBackend, "backend failure")
	}
	return oe.Status(), marshal(response{Error: oe})
}

// handleExport streams an export. It is the only data connection outside
// POST /v1/ops and the only one without a signature: the one-time transfer
// token authorises it.
func (h *Handler) handleExport(w http.ResponseWriter, r *http.Request) {
	data, err := h.b.OpenExport(r.PathValue("id"), r.Header.Get("X-Nexus-Transfer-Token"))
	if err != nil {
		var oe *ops.Error
		if !errors.As(err, &oe) {
			h.log.Error("export failure", "err", err)
			oe = ops.Errorf(ops.CodeBackend, "backend failure")
		}
		h.reply(w, oe.Status(), oe)
		return
	}
	h.log.Info("export streamed", "bytes", len(data))
	w.Header().Set("Content-Type", "application/octet-stream")
	w.Header().Set("Content-Length", strconv.Itoa(len(data)))
	w.Write(data)
}

// verify checks signature first, then timestamp freshness.
func (h *Handler) verify(r *http.Request, body []byte) *ops.Error {
	ts := r.Header.Get("X-Nexus-Timestamp")
	sig, err := base64.StdEncoding.DecodeString(r.Header.Get("X-Nexus-Signature"))
	if err != nil || len(sig) != ed25519.SignatureSize {
		return ops.Errorf(ops.CodeInvalidSignature, "missing or malformed signature")
	}
	msg := append([]byte(ts+"\n"), body...)
	valid := false
	for _, k := range h.keys {
		if ed25519.Verify(k, msg, sig) {
			valid = true
			break
		}
	}
	if !valid {
		return ops.Errorf(ops.CodeInvalidSignature, "signature does not match any trusted key")
	}
	secs, err := strconv.ParseInt(ts, 10, 64)
	if err != nil {
		return ops.Errorf(ops.CodeStaleTimestamp, "timestamp is not a unix time")
	}
	if d := h.now().Sub(time.Unix(secs, 0)); d > maxSkew || d < -maxSkew {
		return ops.Errorf(ops.CodeStaleTimestamp, "timestamp outside +-%s", maxSkew)
	}
	return nil
}

func (h *Handler) reply(w http.ResponseWriter, status int, e *ops.Error) {
	writeJSON(w, status, marshal(response{Error: e}))
}

func marshal(v response) []byte {
	b, err := json.Marshal(v)
	if err != nil { // cannot happen for our own types
		return []byte(`{"ok":false,"error":{"code":"backend.error","message":"encoding failure"}}`)
	}
	return b
}

func writeJSON(w http.ResponseWriter, status int, body []byte) {
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(status)
	w.Write(body)
}
