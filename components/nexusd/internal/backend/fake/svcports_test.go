package fake

import (
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

func TestFakePortSetDeleteList(t *testing.T) {
	b := newBackend(t) // creates cellA
	svc2 := "s-01h00000000000000000000002"
	a := ops.PortSetArgs{Cell: cellA, Service: svcWeb, Proto: "tcp", PublicPort: 25565, TargetPort: 25565}
	if _, err := b.PortSet(ctx, ops.PortSetArgs{Cell: "c-01h00000000000000000000009", Service: svcWeb, Proto: "tcp", PublicPort: 25565, TargetPort: 25565}); code(err) != ops.CodeCellNotFound {
		t.Fatalf("an unknown cell gets no port: %v", err)
	}
	for i := 0; i < 2; i++ { // idempotent
		if _, err := b.PortSet(ctx, a); err != nil {
			t.Fatal(err)
		}
	}
	other := a
	other.Service = svc2
	if _, err := b.PortSet(ctx, other); code(err) != ops.CodePortInUse {
		t.Errorf("%v", err)
	}
	if l, _ := b.PortList(ctx, ops.PortListArgs{Service: svc2}); len(l.Ports) != 0 {
		t.Errorf("%+v", l)
	}
	if l, _ := b.PortList(ctx, ops.PortListArgs{}); len(l.Ports) != 1 {
		t.Errorf("%+v", l)
	}
	if _, err := b.PortDelete(ctx, ops.PortDeleteArgs{Cell: cellA, Service: svc2, Proto: "tcp", PublicPort: 25565}); code(err) != ops.CodePortInUse {
		t.Errorf("a neighbour cannot delete it: %v", err)
	}
	d := ops.PortDeleteArgs{Cell: cellA, Service: svcWeb, Proto: "tcp", PublicPort: 25565}
	for i := 0; i < 2; i++ {
		if _, err := b.PortDelete(ctx, d); err != nil {
			t.Fatal(err)
		}
	}
	if l, _ := b.PortList(ctx, ops.PortListArgs{}); len(l.Ports) != 0 {
		t.Errorf("%+v", l)
	}
}
