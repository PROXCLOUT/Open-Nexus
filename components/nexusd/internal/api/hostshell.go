package api

import (
	"context"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/eventlog"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/hostshell"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Break-glass system terminal (ADR-0027). The approval (second signature) was verified by the pipeline before this runs;
// the flag check came even earlier. The byte stream is GET /v1/terminal/{ticket} (stream.go), served by the same pump as the
// cell terminals.

type approverKey struct{}

func (h *Handler) hostShellOpen(ctx context.Context, a ops.HostShellOpenArgs) (ops.HostShellOpenResult, error) {
	approver, _ := ctx.Value(approverKey{}).(string)
	return h.shell.Open(a, approver)
}

// hostShellClosed writes the closing event of a session into the hash-chained log (the opening event is the op itself).
func (h *Handler) hostShellClosed(i hostshell.Info) {
	sev := "warning"
	if _, err := h.events.Append(eventlog.Event{
		Severity: sev, Category: "security", Action: "nexusd.host.shell.closed", Result: "success",
		Actor:    eventlog.Actor{Type: "system", ID: "nexusd"},
		Resource: &eventlog.Resource{Type: "node", ID: h.opt.NodeID()},
		Metadata: map[string]any{
			"session_id": i.ID, "approver": i.Actor, "reason": i.Reason, "ended": i.Ended,
			"duration_s": int64(i.Duration / time.Second), "bytes_in": i.BytesIn, "bytes_out": i.BytesOut, "recording": i.Recording,
		},
	}); err != nil {
		h.log.Error("event log write failed", "err", err, "op", "host.shell.closed")
	}
}
