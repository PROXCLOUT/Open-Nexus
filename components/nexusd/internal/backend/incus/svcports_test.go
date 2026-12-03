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
	want := `meta nfproto ipv4 fib daddr type local iifname != "nexusbr0" iifname != "lo" tcp dport 25565 ct mark set 0x6f6e dnat ip to ` + in.Config[keyIP] + `:25565`
	if rs := string(f.Stdin[1]); !strings.Contains(rs, want) {
		t.Errorf("missing %q in\n%s", want, rs)
	}
	// the same call again: no nft call
	if _, err := b.PortSet(ctx, svcPort(cellA, spSvc, "tcp", 25565, 25565)); err != nil || len(f.Calls) != 2 {
		t.Errorf("idempotent: %v %v", err, f.Calls)
	}
	// the same port with another target replaces it
	if _, err := b.PortSet(ctx, svcPort(cellA, spSvc, "tcp", 25565, 25566)); err != nil || len(f.Calls) != 5 { // dry check, load, conntrack flush of the old target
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
	// and the other way round (M3): a collision never fails node.ports.set; the platform forward wins and the
	// service port that it covers is dropped (the other protocol's port stays)
	if _, err := b.NodePortsSet(ctx, ops.NodePortsSetArgs{Forwards: []ops.PortForward{portForward("ssh", "tcp", 25565, 22)}}); err != nil {
		t.Fatalf("a collision must not fail the whole list: %v", err)
	}
	if rs := lastNft(f); strings.Count(rs, "tcp dport 25565") != 1 || !strings.Contains(rs, ":22\n") || strings.Contains(rs, "ct original proto-dst 25565 ct mark 0x6f6e ct state new add @cc_tcp") {
		t.Errorf("the platform forward must win and the service rule go:\n%s", rs)
	}
	if l, _ := b.PortList(ctx, ops.PortListArgs{}); len(l.Ports) != 1 || l.Ports[0].Proto != "udp" {
		t.Errorf("the covered service port is dropped: %+v", l)
	}
	// node.ports.set keeps the other service ports
	if _, err := b.NodePortsSet(ctx, ops.NodePortsSetArgs{Forwards: []ops.PortForward{}}); err != nil {
		t.Fatal(err)
	}
	if rs := lastNft(f); !strings.Contains(rs, "udp dport 25565") {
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
	if l, _ := b.PortList(ctx, ops.PortListArgs{}); len(l.Ports) != 1 {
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
	if rs := lastNft(f); strings.Contains(rs, "dnat") {
		t.Errorf("closed:\n%s", rs)
	}
	// L2: the tracked flows of the port end with it (only the allowlisted, marked conntrack call)
	if got := f.Calls[len(f.Calls)-1]; got != "/usr/sbin/conntrack -D -p udp --orig-port-dst 19132 --mark 0x6f6e" {
		t.Errorf("conntrack flush after the delete: %q", got)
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

// L3: an invalid stored entry is skipped, the valid ones still load (no all-or-nothing restore).
func TestRestoreSkipsADamagedServiceEntry(t *testing.T) {
	_, b := newMock(t)
	f := freshFake(b)
	createCell(t, b, cellA)
	f = freshFake(b)
	sp := func(pub, target int) string {
		return `{"cell":"` + cellA + `","service":"` + spSvc + `","proto":"tcp","publicPort":` + itoa(pub) + `,"targetPort":` + itoa(target) + `}`
	}
	// 22: reserved public port; 30001->40001: platform target; 30002->25565: fine; 30002 again: duplicate
	body := `{"forwards":[],"servicePorts":[` + sp(22, 22) + `,` + sp(30001, 40001) + `,` + sp(30002, 25565) + `,` + sp(30002, 25566) + `]}`
	if err := os.WriteFile(b.portsPath(portsFile), []byte(body), 0o600); err != nil {
		t.Fatal(err)
	}
	if err := b.RestorePorts(context.Background()); err != nil {
		t.Fatalf("one bad entry must not fail the restore: %v", err)
	}
	rs := lastNft(f)
	if !strings.Contains(rs, "tcp dport 30002") || strings.Contains(rs, "dport 22 ") || strings.Contains(rs, "dport 30001") || strings.Count(rs, "tcp dport 30002") < 1 {
		t.Errorf("only the valid entry may be loaded:\n%s", rs)
	}
	if strings.Contains(rs, ":25566") {
		t.Errorf("the duplicate must be skipped:\n%s", rs)
	}
}

// M2: a service port may never lead to a listener of the platform inside the cell.
func TestPortSetRefusesPlatformTargets(t *testing.T) {
	_, b := newMock(t)
	freshFake(b)
	ctx := context.Background()
	createCell(t, b, cellA)
	// the web port of a service of the cell (the edge routes it with TLS and WAF)
	if err := b.saveMeta(ctx, cellA, spSvc, svcMeta{Kind: "app", Runtime: "node", Port: 3000}); err != nil {
		t.Fatal(err)
	}
	for _, c := range []struct {
		proto  string
		target int
	}{
		{"tcp", 22}, {"tcp", 80}, {"tcp", 443}, {"tcp", 3306}, {"tcp", 5432}, {"tcp", 6379},
		{"tcp", 19000}, {"tcp", 19999}, {"tcp", 40000}, {"tcp", 59999}, {"tcp", 3000}, {"udp", 22},
	} {
		_, err := b.PortSet(ctx, svcPort(cellA, spSvc2, c.proto, 30000, c.target))
		if err == nil || err.(*ops.Error).Code != ops.CodePortTargetForbidden {
			t.Errorf("%s target %d must be port.target_forbidden, got %v", c.proto, c.target, err)
		}
	}
	// the Bedrock port lies in the (TCP only) range of the database admin tool and stays possible over UDP
	for _, c := range []struct {
		proto  string
		target int
	}{{"udp", 19132}, {"udp", 40000}, {"tcp", 25565}, {"tcp", 60000}} {
		if _, err := b.PortSet(ctx, svcPort(cellA, spSvc2, c.proto, 30000+c.target%1000, c.target)); err != nil {
			t.Errorf("%s target %d must be allowed: %v", c.proto, c.target, err)
		}
	}
}

// M3: ports nexusd learns from its configuration are reserved on top of the static list.
func TestPortSetRefusesConfiguredPorts(t *testing.T) {
	_, b := newMock(t)
	freshFake(b)
	ctx := context.Background()
	createCell(t, b, cellA)
	b.ApprovalPort = 8443
	b.ExpectedPorts = []int{9100}
	b.Listen = []string{"10.8.0.1:7701", "unix:/run/nexusd/nexusd.sock", "10.8.0.1:30555"}
	for _, p := range []int{8443, 9100, 30555} {
		if _, err := b.PortSet(ctx, svcPort(cellA, spSvc, "tcp", p, 25565)); err == nil || err.(*ops.Error).Code != ops.CodePortsForbidden {
			t.Errorf("port %d must be ports.forbidden: %v", p, err)
		}
	}
	if _, err := b.PortSet(ctx, svcPort(cellA, spSvc, "tcp", 30556, 25565)); err != nil {
		t.Errorf("an unrelated port stays possible: %v", err)
	}
	// a stored entry on a configured port is skipped at start-up
	body := `{"forwards":[],"servicePorts":[{"cell":"` + cellA + `","service":"` + spSvc + `","proto":"tcp","publicPort":8443,"targetPort":25565},{"cell":"` + cellA + `","service":"` + spSvc + `","proto":"tcp","publicPort":30556,"targetPort":25565}]}`
	if err := os.WriteFile(b.portsPath(portsFile), []byte(body), 0o600); err != nil {
		t.Fatal(err)
	}
	f := freshFake(b)
	if err := b.RestorePorts(ctx); err != nil || strings.Contains(string(f.Stdin[1]), "dport 8443") || !strings.Contains(string(f.Stdin[1]), "dport 30556") {
		t.Errorf("restore: %v\n%s", err, f.Stdin)
	}
}

// M6 and L1: flood limits per source for service ports only, IPv4 and local destination only.
func TestServicePortRulesLimitFloodsAndAreIPv4Local(t *testing.T) {
	_, b := newMock(t)
	f := freshFake(b)
	ctx := context.Background()
	createCell(t, b, cellA)
	f = freshFake(b)
	if _, err := b.PortSet(ctx, svcPort(cellA, spSvc, "udp", 30000, 25565)); err != nil {
		t.Fatal(err)
	}
	rs := lastNft(f)
	for _, want := range []string{
		"set cc_udp_30000 {", "set rl_udp_30000 {", "flags dynamic",
		"type filter hook forward priority filter; policy accept;",
		"meta l4proto udp ct original proto-dst 30000 ct mark 0x6f6e ct state new add @cc_udp_30000 { ip saddr ct count over 64 } counter drop",
		"add @rl_udp_30000 { ip saddr limit rate over 30/second burst 60 packets } counter drop",
		"meta nfproto ipv4 fib daddr type local iifname",
	} {
		if !strings.Contains(rs, want) {
			t.Errorf("missing %q in\n%s", want, rs)
		}
	}
	// platform forwards are not limited
	if _, err := b.NodePortsSet(ctx, ops.NodePortsSetArgs{Forwards: []ops.PortForward{portForward("edge", "tcp", 443, 443)}}); err != nil {
		t.Fatal(err)
	}
	if rs := lastNft(f); strings.Contains(rs, "cc_tcp_443") {
		t.Errorf("the edge forward must not be limited:\n%s", rs)
	}
}

// L4: a service port whose cell is gone is dropped when the cell table is rewritten (address reuse).
func TestApplyNftDropsPortsOfVanishedCells(t *testing.T) {
	m, b := newMock(t)
	freshFake(b)
	ctx := context.Background()
	createCell(t, b, cellA)
	createCell(t, b, cellB)
	f := freshFake(b)
	if _, err := b.PortSet(ctx, svcPort(cellA, spSvc, "tcp", 25565, 25565)); err != nil {
		t.Fatal(err)
	}
	if _, err := b.PortSet(ctx, svcPort(cellB, spSvc2, "tcp", 25566, 25565)); err != nil {
		t.Fatal(err)
	}
	delete(m.instances, cellA) // removed behind nexusd's back
	if err := b.applyNft(ctx); err != nil {
		t.Fatal(err)
	}
	l, _ := b.PortList(ctx, ops.PortListArgs{})
	if len(l.Ports) != 1 || l.Ports[0].Cell != cellB {
		t.Errorf("the port of the vanished cell must be gone: %+v", l)
	}
	if rs := lastNft(f); strings.Contains(rs, "dport 25565 ") || !strings.Contains(rs, "dport 25566 ") {
		t.Errorf("rules after the refresh:\n%s", rs)
	}
	// a cell created under the same name later does not inherit anything
	createCell(t, b, cellA)
	if l, _ := b.PortList(ctx, ops.PortListArgs{}); len(l.Ports) != 1 {
		t.Errorf("%+v", l)
	}
}
