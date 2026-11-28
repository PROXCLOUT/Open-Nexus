package fake

import (
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

func runtimeArgs(cell, kind, version string, s ops.RuntimeSettings) ops.RuntimeInstallArgs {
	return ops.RuntimeInstallArgs{Cell: cell, Service: svcWeb, Kind: kind, Version: version, Settings: s}
}

// runtime.install works before the first deploy of the service, is idempotent and refuses what the node store does not offer.
func TestRuntimeInstall(t *testing.T) {
	b := newBackend(t)
	if _, err := b.RuntimeInstall(ctx, runtimeArgs(cellB, "php", "8.4", ops.RuntimeSettings{Engine: "php-fpm"})); code(err) != ops.CodeCellNotFound {
		t.Fatalf("no cell: %v", err)
	}
	for i := 0; i < 2; i++ { // idempotent
		res, err := b.RuntimeInstall(ctx, runtimeArgs(cellA, "php", "8.4", ops.RuntimeSettings{Engine: "php-fpm"}))
		if err != nil || res.Kind != "php" || res.Version != "8.4" || res.Restarted {
			t.Fatalf("%+v %v", res, err)
		}
	}
	if v, ok := b.Runtime(cellA, "php"); !ok || v != "8.4" {
		t.Fatalf("runtime = %q %v", v, ok)
	}
	res, err := b.RuntimeInstall(ctx, runtimeArgs(cellA, "node", "22", ops.RuntimeSettings{PackageManager: "npm"}))
	if err != nil || !strings.HasPrefix(res.StoreDigest, "sha256:") {
		t.Fatalf("%+v %v", res, err)
	}
	if _, err := b.RuntimeInstall(ctx, runtimeArgs(cellA, "node", "18", ops.RuntimeSettings{PackageManager: "npm"})); code(err) != ops.CodeRuntimeVersionUnavailable {
		t.Fatalf("node 18: %v", err)
	}
	if _, err := b.RuntimeInstall(ctx, runtimeArgs(cellA, "php", "8.9", ops.RuntimeSettings{Engine: "php-fpm"})); code(err) != ops.CodeRuntimeVersionUnavailable {
		t.Fatalf("php 8.9: %v", err)
	}
}
