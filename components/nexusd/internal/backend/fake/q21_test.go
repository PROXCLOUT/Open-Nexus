package fake

import (
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

func TestFakeNodePortsSetReplacesTheList(t *testing.T) {
	b := newBackend(t)
	if _, err := b.NodePortsSet(ctx, ops.NodePortsSetArgs{Forwards: []ops.PortForward{{Role: "ssh", Proto: "tcp", HostPort: 2222, CellPort: 22}, {Role: "edge", Proto: "tcp", HostPort: 80, CellPort: 80}}}); err != nil {
		t.Fatal(err)
	}
	res, err := b.NodePortsSet(ctx, ops.NodePortsSetArgs{Forwards: []ops.PortForward{{Role: "edge", Proto: "tcp", HostPort: 443, CellPort: 443}}})
	if err != nil || len(res.Forwards) != 1 || res.AppliedAt == "" || len(b.PortForwards()) != 1 || b.PortForwards()[0].HostPort != 443 {
		t.Fatalf("%+v %v", res, err)
	}
}

func TestFakeInventoryAndClone(t *testing.T) {
	b := wpBackend(t)
	if res, err := b.InventoryCollect(ctx, ops.InventoryCollectArgs{Scope: "node", Include: []string{"apt"}}); err != nil || len(res.Components) != 0 {
		t.Fatalf("%+v %v", res, err)
	}
	if _, err := b.InventoryCollect(ctx, ops.InventoryCollectArgs{Scope: "cell", Cell: "c-01h00000000000000000000009", Include: []string{"apt"}}); code(err) != ops.CodeCellNotFound {
		t.Errorf("unknown cell: %v", err)
	}
	if _, err := b.WpInventory(ctx, ops.WpInventoryArgs{Cell: cellA, Service: svcWeb}); err != nil { // seeds the default site
		t.Fatal(err)
	}
	res, err := b.InventoryCollect(ctx, ops.InventoryCollectArgs{Scope: "cell", Cell: cellA, Include: []string{"apt", "wordpress"}})
	if err != nil || len(res.Components) < 5 {
		t.Fatalf("%+v %v", res, err)
	}
	var core bool
	for _, c := range res.Components {
		core = core || (c.Ecosystem == "wordpress" && c.Name == "core" && c.Path != nil)
	}
	if !core {
		t.Error("wordpress core is listed")
	}
	a := ops.WpCloneArgs{WpBase: wpBase(), FromSnapshot: "s1", TargetURL: "https://staging.example.com", DiscourageIndexing: true, DisableMail: true}
	cr, err := b.WpClone(ctx, a)
	if err != nil || cr.SearchReplaced == 0 || cr.Options.BlogPublic != 0 || cr.Options.Mail != "disabled" {
		t.Fatalf("%+v %v", cr, err)
	}
	if again, _ := b.WpClone(ctx, a); again.SearchReplaced != 0 || again.Options.Mail != "disabled" {
		t.Errorf("idempotent: %+v", again)
	}
}
