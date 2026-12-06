package api

import (
	"context"
	"encoding/base64"
	"encoding/json"
	"errors"
	"net/http"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/node"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Worker mode (ADR-0029): the handler is reached over the mTLS listener only. Every request needs the node binding (X-Nexus-Node), the state
// of the node (joined, active) decides which operations are answered, and the role decides which are never answered.

// workerGate returns the error for op on a worker, or nil. Standalone handlers have no gate.
func (h *Handler) workerGate(op string) *ops.Error {
	if !h.opt.Worker || op == "node.info" {
		return nil
	}
	j, err := node.LoadJoined(h.opt.StateDir)
	if err != nil || j == nil {
		return ops.Errorf(ops.CodeNodeNotJoined, "node has not joined a control plane")
	}
	if ops.MainOnly(op) {
		return ops.Errorf(ops.CodeNodeRoleForbidden, "operation %s is not available on a worker", op)
	}
	if !j.Active && !ops.AllowedWhileJoined(op) {
		return ops.Errorf(ops.CodeNodeNotActive, "node is joined but not active; run the baseline and node.activate")
	}
	return nil
}

// workerActive reports whether the worker is in the state "active" (GET /v1/events is answered only then).
func (h *Handler) workerActive() *ops.Error {
	if !h.opt.Worker {
		return nil
	}
	j, err := node.LoadJoined(h.opt.StateDir)
	if err != nil || j == nil {
		return ops.Errorf(ops.CodeNodeNotJoined, "node has not joined a control plane")
	}
	if !j.Active {
		return ops.Errorf(ops.CodeNodeNotActive, "node is joined but not active")
	}
	return nil
}

// activate is node.activate: the node runs its own baseline, a red result refuses the activation (ADR-0029 step 7).
func (h *Handler) activate(ctx context.Context, _ ops.NoArgs) (ops.ActivateResult, error) {
	if !h.opt.Worker {
		return ops.ActivateResult{}, ops.Errorf(ops.CodeNodeNotJoined, "node.activate exists on workers only")
	}
	base, err := h.b.NodeBaseline(ctx, ops.NoArgs{})
	if err != nil {
		return ops.ActivateResult{}, err
	}
	if !base.OK {
		e := ops.Errorf(ops.CodeNodeBaselineFailed, "the baseline is not green; the node is not activated")
		e.Params = map[string]any{"failed": failedChecks(base)}
		return ops.ActivateResult{}, e
	}
	j, err := node.Activate(h.opt.StateDir, h.now())
	if err != nil {
		return ops.ActivateResult{}, err
	}
	return ops.ActivateResult{ActivatedAt: j.ActivatedAt, Baseline: base}, nil
}

func failedChecks(b ops.BaselineResult) []string {
	var ids []string
	for _, c := range b.Checks {
		if !c.OK {
			ids = append(ids, c.ID)
		}
	}
	return ids
}

// handleJoinProof serves POST /v1/join-proof: the HMAC over the TLS exporter of THIS connection and the key-set fingerprint (ADR-0029 step 4).
// The listener is mTLS with the pinned relay key, so only the relay can ask; the answer is still bound to the channel.
func (h *Handler) handleJoinProof(w http.ResponseWriter, r *http.Request) {
	if r.TLS == nil {
		h.reply(w, 403, ops.Errorf(ops.CodeActorInvalid, "the join proof is answered over TLS only"))
		return
	}
	exp, err := r.TLS.ExportKeyingMaterial(node.ExporterLabel, nil, 32)
	if err != nil {
		h.reply(w, 500, ops.Errorf(ops.CodeBackend, "tls exporter unavailable"))
		return
	}
	id, err := node.EnsureIdentity(h.opt.StateDir)
	if err != nil {
		h.reply(w, 500, ops.Errorf(ops.CodeBackend, "node identity unavailable"))
		return
	}
	proof, err := node.AnswerJoinProof(h.opt.StateDir, h.now(), exp, id.SetFP)
	if err != nil {
		status := 500
		if errors.Is(err, node.ErrProofRefused) {
			status = 403
		}
		h.logDenied("join_proof")
		h.reply(w, status, ops.Errorf(ops.CodeNodeNotJoined, "join proof refused"))
		return
	}
	out, _ := json.Marshal(map[string]string{"proof": base64.StdEncoding.EncodeToString(proof)})
	writeJSON(w, 200, out)
}
