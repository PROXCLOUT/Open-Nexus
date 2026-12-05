package incus

import (
	"bytes"
	"context"
	"errors"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/hostexec"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// failPorts fails the load of the port table (DNAT) only; the cell firewall and everything else loads.
type failPorts struct {
	hostexec.Runner
	fail bool
}

func (f *failPorts) Run(ctx context.Context, bin string, args []string, stdin []byte) ([]byte, error) {
	if f.fail && bin == hostexec.Nft && bytes.Contains(stdin, []byte("dnat ip to")) {
		return nil, errors.New("nft: cannot load the port table")
	}
	return f.Runner.Run(ctx, bin, args, stdin)
}

func publishedDeploy() ops.DeployArgs {
	a := imgDeploy()
	a.Ports = append(a.Ports, ops.ImagePort{Name: "game", Proto: "udp", ContainerPort: 25565, Public: true, PublicPort: 25565})
	return a
}

// BC-25: a DNAT that cannot follow the new instance aborts the update like a route does: the old instance stays, the record names it.
func TestUpdateKeepsTheOldInstanceWhenTheDNATCannotMove(t *testing.T) {
	m, b, _ := ociEnv(t)
	ctx := context.Background()
	a := publishedDeploy()
	deployOK(t, b, a)
	oldName, oldCfg := onlyService(t, m)
	if _, err := b.PortSet(ctx, svcPort(cellA, svcImg, "udp", 25565, 25565)); err != nil {
		t.Fatal(err)
	}
	fp := &failPorts{Runner: freshFake(b)}
	b.Exec = fp
	fp.fail = true
	a.Image.Digest = "sha256:" + strings.Repeat("d", 64)
	if res, err := b.WorkloadDeploy(ctx, a); err == nil {
		t.Fatalf("the update must fail when the published ports cannot follow: %+v", res)
	}
	name, cfg := onlyService(t, m)
	if name != oldName || cfg[keyIP] != oldCfg[keyIP] || m.instances[oldName]["status"] != "Running" {
		t.Fatalf("the old instance must stay and run: %s %v", name, m.instances[oldName]["status"])
	}
	rec := m.instances[cellA]["config"].(map[string]string)[svcKey(svcImg)]
	if !strings.Contains(rec, oldName) || strings.Contains(rec, "dddddd") {
		t.Errorf("the record must name the old instance again: %s", rec)
	}
}

// BC-25: after a successful update the flows of every published port end (a UDP flow would stay mapped to the old address).
func TestUpdateEndsTheFlowsOfThePublishedPorts(t *testing.T) {
	_, b, _ := ociEnv(t)
	ctx := context.Background()
	a := publishedDeploy()
	deployOK(t, b, a)
	if _, err := b.PortSet(ctx, svcPort(cellA, svcImg, "udp", 25565, 25565)); err != nil {
		t.Fatal(err)
	}
	f := freshFake(b)
	a.Image.Digest = "sha256:" + strings.Repeat("d", 64)
	deployOK(t, b, a)
	found := false
	for _, c := range f.Calls {
		if c == "/usr/sbin/conntrack -D -p udp --orig-port-dst 25565 --mark 0x6f6e" {
			found = true
		}
	}
	if !found {
		t.Errorf("no conntrack flush for the published port: %v", f.Calls)
	}
}
