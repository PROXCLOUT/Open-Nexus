package fake

import (
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

func imageApp(service string) ops.DeployArgs {
	port := 8080
	return ops.DeployArgs{Cell: cellA, Service: service, Kind: "app", Runtime: "image", Port: &port,
		Image:  &ops.Image{Name: "nginx", Tag: "1", Digest: "sha256:" + strings.Repeat("a", 64)},
		Limits: &ops.Limits{CPU: 1, MemoryMB: 256, DiskGB: 2},
		Ports: []ops.ImagePort{{Name: "web", Proto: "tcp", ContainerPort: 8080},
			{Name: "game", Proto: "tcp", ContainerPort: 25565, Public: true, PublicPort: 25565}}}
}

func TestFakeImageDeployAndPorts(t *testing.T) {
	b := newBackend(t)
	if _, err := b.WorkloadDeploy(ctx, imageApp(svcWeb)); err != nil {
		t.Fatal(err)
	}
	// only declared public ports can be published; the edge port never
	for _, p := range []ops.PortSetArgs{
		{Cell: cellA, Service: svcWeb, Proto: "tcp", PublicPort: 25566, TargetPort: 25566},
		{Cell: cellA, Service: svcWeb, Proto: "tcp", PublicPort: 18080, TargetPort: 8080},
	} {
		if _, err := b.PortSet(ctx, p); err == nil || err.(*ops.Error).Code != ops.CodePortsForbidden {
			t.Errorf("%+v: %v", p, err)
		}
	}
	if _, err := b.PortSet(ctx, ops.PortSetArgs{Cell: cellA, Service: svcWeb, Proto: "tcp", PublicPort: 25565, TargetPort: 25565}); err != nil {
		t.Fatal(err)
	}
	// deleting the service closes its ports
	if _, err := b.WorkloadDelete(ctx, ops.WorkloadDeleteArgs{Cell: cellA, Service: svcWeb}); err != nil {
		t.Fatal(err)
	}
	if l, _ := b.PortList(ctx, ops.PortListArgs{}); len(l.Ports) != 0 {
		t.Errorf("ports: %+v", l.Ports)
	}
}

func TestFakeImageRefusals(t *testing.T) {
	b := newBackend(t)
	a := imageApp(svcWeb)
	a.Image.Digest = ""
	if _, err := b.WorkloadDeploy(ctx, a); err == nil || err.(*ops.Error).Code != ops.CodeImageUnpinned {
		t.Errorf("unpinned: %v", err)
	}
	a = imageApp(svcWeb)
	a.Image.Name = "evil.example.com/x/y"
	if _, err := b.WorkloadDeploy(ctx, a); err == nil || err.(*ops.Error).Code != ops.CodeImageRegistryForbidden {
		t.Errorf("registry: %v", err)
	}
	if _, err := b.CellCreate(ctx, ops.CellCreateArgs{Name: cellB, Isolation: "hardened", Limits: ops.Limits{CPU: 1, MemoryMB: 512, DiskGB: 5}}); err != nil {
		t.Fatal(err)
	}
	a = imageApp(svcWeb)
	a.Cell = cellB
	if _, err := b.WorkloadDeploy(ctx, a); err == nil || err.(*ops.Error).Code != ops.CodeRuntimeUnsupportedTier {
		t.Errorf("tier: %v", err)
	}
	if _, err := b.ImageResolve(ctx, ops.ImageResolveArgs{Name: "nginx", Tag: "1"}); err != nil {
		t.Errorf("resolve: %v", err)
	}
	if _, err := b.ImageResolve(ctx, ops.ImageResolveArgs{Name: "evil.example.com/x", Tag: "1"}); err == nil {
		t.Error("resolve outside the allowlist")
	}
}
