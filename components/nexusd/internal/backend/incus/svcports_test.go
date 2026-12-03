package incus

import (
	"context"
	"os"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

const (
	spSvc  = "s-01h00000000000000000000001"
	spSvc2 = "s-01h00000000000000000000002"
)

func svcPort(cell, svc, proto string, pub, target int) ops.PortSetArgs {
	return ops.PortSetArgs{Cell: cell, Service: svc, Proto: proto, PublicPort: pub, TargetPort: target}
}

func TestPortSetPublishesPersistsAndIsIdempotent(t *testing.T) {
	_, b := newMock(t)
	f := freshFake(b)
	ctx := context.Background()
	createCell(t, b, cellA)
	f = freshFake(b)
	in, err := b.instance(ctx, cellA)
	if err != nil {
		t.Fatal(err)
	}
	res, err := b.PortSet(ctx, svcPort(cellA, spSvc, "tcp", 25565, 25565))
	if err != nil || res.Port.PublicPort != 25565 {
		t.Fatalf("%v %+v", err, res)
	}
	if len(f.Calls) != 2 || f.Calls[0] != "/usr/sbin/nft -c -f -" || f.Calls[1] != "/usr/sbin/nft -f -" {
		t.Fatalf("dry check, then load: %v", f.Calls)
	}
	want := `iifname != "nexusbr0" iifname != "lo" tcp dport 25565 ct mark set 0x6f6e dnat ip to ` + in.Config[keyIP] + `:25565`
	if rs := string(f.Stdin[1]); !strings.Contains(rs, want) {
		t.Errorf("missing %q in\n%s", want, rs)
	}
	// the same call again: no nft call
	if _, err := b.PortSet(ctx, svcPort(cellA, spSvc, "tcp", 25565, 25565)); err != nil || len(f.Calls) != 2 {
		t.Errorf("idempotent: %v %v", err, f.Calls)
	}
	// the same port with another target replaces it
	if _, err := b.PortSet(ctx, svcPort(cellA, spSvc, "tcp", 25565, 25566)); err != nil || len(f.Calls) != 4 {
		t.Fatalf("replace: %v %v", err, f.Calls)
	}
	if rs := string(f.Stdin[3]); strings.Count(rs, "dport 25565") != 1 || !strings.Contains(rs, ":25566") {
		t.Errorf("one rule, new target:\n%s", rs)
	}
	list, _ := b.PortList(ctx, ops.PortListArgs{})
	if len(list.Ports) != 1 || list.Ports[0].TargetPort != 25566 {
		t.Errorf("%+v", list)
	}
	// restart: the list is re-applied from ports.json
	f2 := freshFake(b)
	if err := b.RestorePorts(ctx); err != nil || len(f2.Stdin) != 2 || !strings.Contains(string(f2.Stdin[1]), "tcp dport 25565") {
		t.Fatalf("restore: %v %v", err, f2.Calls)
	}
}

func TestPortSetConflictsAndRefusals(t *testing.T) {
	_, b := newMock(t)
	f := freshFake(b)
	ctx := context.Background()
	createCell(t, b, cellA)
	createCell(t, b, cellB)
	f = freshFake(b) // the cell creation loaded the cell table already
	if _, err := b.PortSet(ctx, svcPort(cellA, spSvc, "tcp", 25565, 25565)); err != nil {
		t.Fatal(err)
	}
	// another service (also in another cell) cannot take the port; the other protocol is a different port
	for _, a := range []ops.PortSetArgs{svcPort(cellA, spSvc2, "tcp", 25565, 1), svcPort(cellB, spSvc, "tcp", 25565, 1)} {
		if _, err := b.PortSet(ctx, a); err == nil || err.(*ops.Error).Code != ops.CodePortInUse {
			t.Errorf("%+v: %v", a, err)
		}
	}
	if _, err := b.PortSet(ctx, svcPort(cellB, spSvc2, "udp", 25565, 25565)); err != nil {
		t.Errorf("udp is its own port: %v", err)
	}
	// platform ports are in_use or forbidden
	if _, err := b.NodePortsSet(ctx, ops.NodePortsSetArgs{Forwards: []ops.PortForward{portForward("ssh", "tcp", 40022, 22)}}); err != nil {
		t.Fatal(err)
	}
	if _, err := b.PortSet(ctx, svcPort(cellA, spSvc, "tcp", 40022, 1)); err == nil || err.(*ops.Error).Code != ops.CodePortInUse {
		t.Errorf("platform port: %v", err)
	}
	// and the other way round: node.ports.set may not shadow a service port
	if _, err := b.NodePortsSet(ctx, ops.NodePortsSetArgs{Forwards: []ops.PortForward{portForward("ssh", "tcp", 25565, 22)}}); err == nil || err.(*ops.Error).Code != ops.CodePortInUse {
		t.Errorf("shadowing: %v", err)
	}
	// node.ports.set keeps the service ports
	if _, err := b.NodePortsSet(ctx, ops.NodePortsSetArgs{Forwards: []ops.PortForward{}}); err != nil {
		t.Fatal(err)
	}
	if rs := string(f.Stdin[len(f.Stdin)-1]); !strings.Contains(rs, "tcp dport 25565") {
		t.Errorf("a platform change dropped the service port:\n%s", rs)
	}
	for name, a := range map[string]ops.PortSetArgs{
		"reserved":     svcPort(cellA, spSvc, "tcp", 443, 25565),
		"unknown cell": svcPort("c-01h0000000000000000000000z", spSvc, "tcp", 30000, 1),
	} {
		if _, err := b.PortSet(ctx, a); err == nil {
			t.Errorf("%s must be refused", name)
		}
	}
	// nft refuses: nothing is persisted
	f.Err = os.ErrInvalid
	if _, err := b.PortSet(ctx, svcPort(cellA, spSvc, "tcp", 30000, 1)); err == nil {
		t.Error("nft failure must surface")
	}
	f.Err = nil
	if l, _ := b.PortList(ctx, ops.PortListArgs{}); len(l.Ports) != 2 {
		t.Errorf("failed set must not be stored: %+v", l)
	}
}

func TestPortSetRefusesPlatformAndPendingCells(t *testing.T) {
	_, b := newMock(t)
	freshFake(b)
	ctx := context.Background()
	createCell(t, b, cellA)
	if _, err := b.CellDelete(ctx, ops.CellRef{Name: cellA}); err != nil {
		t.Fatal(err)
	}
	if _, err := b.PortSet(ctx, svcPort(cellA, spSvc, "tcp", 30000, 1)); err == nil {
		t.Error("a cell pending deletion gets no port")
	}
}

func TestPortDeleteIdempotentAndOwned(t *testing.T) {
	_, b := newMock(t)
	f := freshFake(b)
	ctx := context.Background()
	createCell(t, b, cellA)
	f = freshFake(b)
	if _, err := b.PortSet(ctx, svcPort(cellA, spSvc, "udp", 19132, 19132)); err != nil {
		t.Fatal(err)
	}
	// a neighbour cannot close it
	if _, err := b.PortDelete(ctx, ops.PortDeleteArgs{Cell: cellA, Service: spSvc2, Proto: "udp", PublicPort: 19132}); err == nil || err.(*ops.Error).Code != ops.CodePortInUse {
		t.Errorf("%v", err)
	}
	n := len(f.Calls)
	if _, err := b.PortDelete(ctx, ops.PortDeleteArgs{Cell: cellA, Service: spSvc, Proto: "tcp", PublicPort: 19132}); err != nil || len(f.Calls) != n {
		t.Errorf("a missing port is fine and needs no nft call: %v", err)
	}
	if _, err := b.PortDelete(ctx, ops.PortDeleteArgs{Cell: cellA, Service: spSvc, Proto: "udp", PublicPort: 19132}); err != nil {
		t.Fatal(err)
	}
	if rs := string(f.Stdin[len(f.Stdin)-1]); strings.Contains(rs, "dnat") {
		t.Errorf("closed:\n%s", rs)
	}
	if l, _ := b.PortList(ctx, ops.PortListArgs{}); len(l.Ports) != 0 {
		t.Errorf("%+v", l)
	}
}

func TestPurgeClosesTheServicePortsOfTheCell(t *testing.T) {
	_, b := newMock(t)
	f := freshFake(b)
	ctx := context.Background()
	createCell(t, b, cellA)
	createCell(t, b, cellB)
	f = freshFake(b) // the cell creation loaded the cell table already
	_, _ = b.PortSet(ctx, svcPort(cellA, spSvc, "tcp", 25565, 25565))
	_, _ = b.PortSet(ctx, svcPort(cellB, spSvc2, "tcp", 25566, 25565))
	if _, err := b.CellDelete(ctx, ops.CellRef{Name: cellA}); err != nil {
		t.Fatal(err)
	}
	if _, err := b.CellPurge(ops.WithGraceWaived(ctx), ops.CellRef{Name: cellA}); err != nil {
		t.Fatal(err)
	}
	l, _ := b.PortList(ctx, ops.PortListArgs{})
	if len(l.Ports) != 1 || l.Ports[0].Cell != cellB {
		t.Errorf("%+v", l)
	}
	_ = f
}

func TestRestoreRefusesADamagedServiceList(t *testing.T) {
	_, b := newMock(t)
	f := freshFake(b)
	if err := os.WriteFile(b.portsPath(portsFile), []byte(`{"forwards":[],"servicePorts":[{"cell":"`+cellA+`","service":"`+spSvc+`","proto":"tcp","publicPort":22,"targetPort":22}]}`), 0o600); err != nil {
		t.Fatal(err)
	}
	if err := b.RestorePorts(context.Background()); err == nil || len(f.Calls) != 0 {
		t.Errorf("a reserved port in ports.json must not be loaded: %v %v", err, f.Calls)
	}
}
