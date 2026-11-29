package api

import (
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ratelimit"
)

// Batch approval (ADR-0017 addendum): one signature over the whole set of
// cells, accepted once per listed cell.
func TestApprovalBatch(t *testing.T) {
	a := newApprovalEnv(t, false)
	for _, c := range []string{"@cellB", "@cellC"} {
		a.must("cell.create", `{"name":"`+c+`","isolation":"standard","limits":{"cpu":1,"memoryMB":512,"diskGB":5}}`)
	}
	for _, c := range []string{"@cellA", "@cellB", "@cellC"} {
		a.must("cell.delete", `{"name":"`+c+`"}`) // purge_now acts on cells that are pending deletion
	}
	cell := func(c string) string { return names.Replace(c) }
	na := a.now.Add(5 * time.Minute)
	set := []string{cell("@cellB"), cell("@cellA")} // order must not matter
	batch := a.key.assertion(asrt{op: "cell.purge_now", targets: set, notAfter: na, nonce: "batch-nonce-0123456789ab"})
	purge := func(c, env string) reply { return a.callA("cell.purge_now", `{"name":"`+c+`"}`, env) }

	// a cell that is not in the signed list is refused
	if r := purge("@cellC", batch); r.Status != 403 || r.Error.Code != "approval.invalid" || r.Event.Result != "denied" {
		t.Fatalf("cell not in list: %+v", r)
	}
	// another operation is refused
	if r := a.callA("cell.purge", `{"name":"@cellA"}`, batch); r.Error.Code != "approval.invalid" {
		t.Fatalf("other op: %+v", r)
	}
	// the list in the envelope must be the one that was signed
	forged := strings.Replace(batch, `"targets":["`+set[0]+`","`+set[1]+`"]`, `"targets":["`+set[0]+`","`+set[1]+`","`+cell("@cellC")+`"]`, 1)
	if forged == batch {
		t.Fatalf("test setup: %s", batch)
	}
	if r := purge("@cellC", forged); r.Error.Code != "approval.invalid" {
		t.Fatalf("extended list: %+v", r)
	}
	// every listed cell once, with the very same assertion
	if r := purge("@cellA", batch); !r.OK {
		t.Fatalf("first cell: %+v", r)
	}
	if r := purge("@cellB", batch); !r.OK {
		t.Fatalf("second cell: %+v", r)
	}
	// no reuse: neither for a cell that was done nor for the one outside
	if r := purge("@cellA", batch); r.Error.Code != "approval.invalid" {
		t.Fatalf("reuse for a done cell: %+v", r)
	}
	if r := purge("@cellC", batch); r.Error.Code != "approval.invalid" {
		t.Fatalf("reuse for another cell: %+v", r)
	}
	// the used batch survives a restart
	n := a.env.restart()
	if r := n.callA("cell.purge_now", `{"name":"@cellB"}`, batch); r.Error.Code != "approval.invalid" {
		t.Fatalf("reuse after restart: %+v", r)
	}
}

func TestApprovalBatchExpiredAndMalformed(t *testing.T) {
	a := newApprovalEnv(t, false)
	a.must("cell.create", `{"name":"@cellB","isolation":"standard","limits":{"cpu":1,"memoryMB":512,"diskGB":5}}`)
	a.must("cell.delete", `{"name":"@cellA"}`)
	a.must("cell.delete", `{"name":"@cellB"}`)
	cA, cB := names.Replace("@cellA"), names.Replace("@cellB")
	single := a.key.assertion(asrt{op: "cell.purge_now", target: cA, notAfter: a.now.Add(time.Minute)})
	for name, e := range map[string]string{
		"expired":    a.key.assertion(asrt{op: "cell.purge_now", targets: []string{cA, cB}, notAfter: a.now.Add(-time.Second)}),
		"duplicates": a.key.assertion(asrt{op: "cell.purge_now", targets: []string{cA, cA}, notAfter: a.now.Add(time.Minute)}),
		"comma":      a.key.assertion(asrt{op: "cell.purge_now", targets: []string{cA + ",x", cB}, notAfter: a.now.Add(time.Minute)}),
		// a classic approval for one cell with a batch list added afterwards does not verify
		"list added": strings.Replace(single, `"nonce"`, `"targets":["`+cA+`","`+cB+`"],"nonce"`, 1),
	} {
		if r := a.callA("cell.purge_now", `{"name":"@cellA"}`, e); r.Status != 403 || r.Error.Code != "approval.invalid" {
			t.Errorf("%s: %+v", name, r)
		}
	}
	// the classic single approval still works for one cell
	if r := a.callA("cell.purge_now", `{"name":"@cellA"}`, a.valid("cell.purge_now", cA)); !r.OK {
		t.Fatalf("classic per-cell approval: %+v", r)
	}
}

// Checkpoint 2 (ST-07): a list of targets is only for deleting cells. A correctly signed batch for any other operation with a second
// signature is refused, so "for all of these" can never be attached to the node, the host shell or snapshots.
func TestApprovalBatchOnlyForCellPurge(t *testing.T) {
	a := newApprovalEnv(t, false)
	na := a.now.Add(5 * time.Minute)
	signed := a.key.assertion(asrt{op: "node.decommission", targets: []string{"node"}, notAfter: na, nonce: "batch-nonce-node-0123456789"})
	r := a.callA("node.decommission", `{}`, signed)
	if r.Status != 403 || r.Error.Code != "approval.invalid" {
		t.Fatalf("batch approval for node.decommission: %+v", r)
	}
	// the single approval for the same operation still works
	single := a.key.assertion(asrt{op: "node.decommission", target: "node", notAfter: na, nonce: "single-nonce-node-0123456789"})
	if r := a.callA("node.decommission", `{}`, single); !r.OK {
		t.Fatalf("single approval: %+v", r)
	}
}

// Real host: an owner's purge-now of several cells hit destructive.rate_limited. Operations signed by an approver are
// bounded by the human signature and do not count against the limit for a control plane acting alone.
func TestSignedDestructiveOpsDoNotCountAgainstTheLimit(t *testing.T) {
	a := newApprovalEnv(t, false)
	a.must("cell.create", `{"name":"@cellB","isolation":"standard","limits":{"cpu":1,"memoryMB":512,"diskGB":5}}`)
	for _, c := range []string{"@cellA", "@cellB"} {
		a.must("cell.delete", `{"name":"`+c+`"}`)
	}
	rl, err := ratelimit.New(filepath.Join(t.TempDir(), "rl.json"), 1, func() time.Time { return a.now })
	if err != nil {
		t.Fatal(err)
	}
	a.h.rl = rl
	if ok, _ := rl.Allow(); !ok { // use up the single unsigned slot
		t.Fatal("first slot")
	}
	set := []string{names.Replace("@cellA"), names.Replace("@cellB")}
	batch := a.key.assertion(asrt{op: "cell.purge_now", targets: set, notAfter: a.now.Add(5 * time.Minute), nonce: "batch-nonce-limit-0123456"})
	for _, c := range []string{"@cellA", "@cellB"} {
		if r := a.callA("cell.purge_now", `{"name":"`+c+`"}`, batch); !r.OK {
			t.Fatalf("%s signed purge must not be rate limited: %+v", c, r)
		}
	}
	// unsigned destructive operations are still limited
	a.must("cell.create", `{"name":"@cellC","isolation":"standard","limits":{"cpu":1,"memoryMB":512,"diskGB":5}}`)
	if r := a.call("cell.delete", `{"name":"@cellC"}`); r.OK || r.Error.Code != "destructive.rate_limited" {
		t.Fatalf("unsigned delete must stay limited: %+v", r)
	}
}
