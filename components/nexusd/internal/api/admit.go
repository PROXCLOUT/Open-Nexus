package api

import (
	"context"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/admitted"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/eventlog"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Node admission on the main server (ADR-0029, MN-20). The list is written here and nowhere else; the relay reads it. The second signature of
// node.admit is verified by the pipeline before this runs (approval target node/<nodeId>/<fingerprint>/<address>).

func (h *Handler) admittedStore() (*admitted.Store, *ops.Error) {
	if h.opt.Worker {
		return nil, ops.Errorf(ops.CodeNodeRoleForbidden, "node admission exists on the main server only")
	}
	if h.opt.Admitted == nil {
		return nil, ops.Errorf(ops.CodeBackend, "node admission is not configured on this node")
	}
	return h.opt.Admitted, nil
}

// applyFirewall reloads the relay's nftables table after a change of the lists. A failure is logged and recorded; the lists themselves are
// already written, so the relay's own decision (it reads the files) is never behind the firewall in the permissive direction: a missing
// firewall update after node.revoke is reported to the caller as backend.error so that the operator sees it.
func (h *Handler) applyFirewall(ctx context.Context) error {
	if h.opt.AdmittedChanged == nil {
		return nil
	}
	if err := h.opt.AdmittedChanged(ctx); err != nil {
		h.log.Error("relay firewall update failed", "err", err)
		return ops.Errorf(ops.CodeBackend, "the list was written but the relay firewall could not be updated")
	}
	return nil
}

// nodeAdmit is node.admit: strict key parse, the fingerprint must be the one of the keys (it is what the approver signed), the address must
// be a worker address outside the cell bridge.
func (h *Handler) nodeAdmit(ctx context.Context, a ops.NodeAdmitArgs) (ops.NodeAdmitResult, error) {
	st, oe := h.admittedStore()
	if oe != nil {
		return ops.NodeAdmitResult{}, oe
	}
	n := admitted.Node{NodeID: a.NodeID, Address: a.Address, Fingerprint: a.Fingerprint, Keys: a.Keys, AdmittedAt: h.now().UTC().Format(time.RFC3339)}
	if err := n.Validate(st.Bridge); err != nil {
		return ops.NodeAdmitResult{}, ops.Errorf(ops.CodeArgsInvalid, "admission refused: %v", err)
	}
	if err := st.Admit(n); err != nil {
		return ops.NodeAdmitResult{}, ops.Errorf(ops.CodeArgsInvalid, "admission refused: %v", err)
	}
	if err := h.applyFirewall(ctx); err != nil {
		return ops.NodeAdmitResult{}, err
	}
	h.sysEvent("info", "security", "nexusd.node.admitted", "success", "node", a.NodeID, map[string]any{"fingerprint": a.Fingerprint})
	return ops.NodeAdmitResult{NodeID: a.NodeID, Fingerprint: a.Fingerprint, AdmittedAt: n.AdmittedAt}, nil
}

// nodeRevoke is node.revoke: no second signature (revoking is the safe direction and must be fast). The entry is gone from the file before
// anything else; the relay reads the file on every request, so the next call to this node fails with node.not_admitted.
func (h *Handler) nodeRevoke(ctx context.Context, a ops.NodeRevokeArgs) (ops.NodeRevokeResult, error) {
	st, oe := h.admittedStore()
	if oe != nil {
		return ops.NodeRevokeResult{}, oe
	}
	if _, err := st.Revoke(a.NodeID); err != nil {
		return ops.NodeRevokeResult{}, ops.Errorf(ops.CodeBackend, "revocation could not be written: %v", err)
	}
	if err := h.applyFirewall(ctx); err != nil {
		return ops.NodeRevokeResult{}, err
	}
	h.sysEvent("warning", "security", "nexusd.node.revoked", "success", "node", a.NodeID, nil)
	return ops.NodeRevokeResult{NodeID: a.NodeID, RevokedAt: h.now().UTC().Format(time.RFC3339)}, nil
}

func (h *Handler) nodeAdmittedList(_ context.Context, _ ops.NoArgs) (ops.NodeAdmittedListResult, error) {
	st, oe := h.admittedStore()
	if oe != nil {
		return ops.NodeAdmittedListResult{}, oe
	}
	list, err := st.Admitted()
	if err != nil {
		return ops.NodeAdmittedListResult{}, ops.Errorf(ops.CodeBackend, "the list of admitted nodes is unreadable")
	}
	out := ops.NodeAdmittedListResult{Nodes: []ops.AdmittedNode{}}
	for _, n := range list {
		out.Nodes = append(out.Nodes, ops.AdmittedNode{NodeID: n.NodeID, Address: n.Address, Fingerprint: n.Fingerprint, AdmittedAt: n.AdmittedAt})
	}
	return out, nil
}

// nodeJoinExpect is node.join.expect: the first-contact target of a node that is joining (no key, no trust; see package admitted).
func (h *Handler) nodeJoinExpect(ctx context.Context, a ops.NodeJoinExpectArgs) (ops.NodeJoinExpectResult, error) {
	st, oe := h.admittedStore()
	if oe != nil {
		return ops.NodeJoinExpectResult{}, oe
	}
	exp, err := st.Expect(a.NodeID, a.Address, time.Duration(a.TTLSeconds)*time.Second)
	if err != nil {
		return ops.NodeJoinExpectResult{}, ops.Errorf(ops.CodeNodeAddressInvalid, "%v", err)
	}
	if err := h.applyFirewall(ctx); err != nil {
		return ops.NodeJoinExpectResult{}, err
	}
	return ops.NodeJoinExpectResult{NodeID: a.NodeID, ExpiresAt: exp.Format(time.RFC3339)}, nil
}

// sysEvent records a system event of nexusd itself (joined, activated, join proof, admission). Metadata holds identifiers and numbers only:
// never the token, the check value or a key.
func (h *Handler) sysEvent(severity, category, action, result, resType, resID string, meta map[string]any) {
	ev := eventlog.Event{
		Severity: severity, Category: category, Action: action, Result: result,
		Actor:    eventlog.Actor{Type: "system", ID: "nexusd"},
		Metadata: meta,
	}
	if resType != "" {
		ev.Resource = &eventlog.Resource{Type: resType, ID: resID}
	}
	if _, err := h.events.Append(ev); err != nil {
		h.log.Error("event log write failed", "err", err, "action", action)
	}
}
