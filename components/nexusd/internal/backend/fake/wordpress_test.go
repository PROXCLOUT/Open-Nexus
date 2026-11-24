package fake

import (
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

func wpBackend(t *testing.T) *Backend {
	t.Helper()
	b := newBackend(t)
	if _, err := b.WorkloadDeploy(ctx, ops.DeployArgs{Cell: cellA, Service: svcWeb, Kind: "app", Runtime: "compose", Catalog: &ops.Catalog{ID: "wordpress"}}); err != nil {
		t.Fatal(err)
	}
	return b
}

func wpBase() ops.WpBase { return ops.WpBase{Cell: cellA, Service: svcWeb, Path: WpDefaultPath} }

func TestWpInventoryOfACatalogWordpress(t *testing.T) {
	b := wpBackend(t)
	res, err := b.WpInventory(ctx, ops.WpInventoryArgs{Cell: cellA, Service: svcWeb})
	if err != nil || len(res.Installs) != 1 {
		t.Fatalf("%+v %v", res, err)
	}
	in := res.Installs[0]
	if in.Path != WpDefaultPath || in.Version != "6.4.2" || in.Core.UpdateVersion == nil || in.Core.UpdateType != "major" || len(in.Plugins) != 4 || len(in.Hardening) != len(ops.WpHardeningChecks) {
		t.Fatalf("%+v", in)
	}
	if _, err := b.WpInventory(ctx, ops.WpInventoryArgs{Cell: cellA, Service: svcNope}); code(err) != ops.CodeServiceNotFound {
		t.Errorf("unknown service: %v", err)
	}
	if _, err := b.WpMaintenance(ctx, ops.WpMaintenanceArgs{WpBase: ops.WpBase{Cell: cellA, Service: svcWeb, Path: "/srv/nowhere"}, Enabled: true}); code(err) != ops.CodeWpInstallNotFound {
		t.Errorf("no WordPress there: %v", err)
	}
}

func TestWpUpdateDryRunChangesNothing(t *testing.T) {
	b := wpBackend(t)
	r, err := b.WpUpdate(ctx, ops.WpUpdateArgs{WpBase: wpBase(), Mode: ops.WpModePlugins, Plugins: []string{"*"}, DryRun: true})
	if err != nil || len(r.Updated) != 3 {
		t.Fatalf("%+v %v", r, err)
	}
	in, _ := b.WpInventory(ctx, ops.WpInventoryArgs{Cell: cellA, Service: svcWeb})
	if in.Installs[0].Plugins[0].UpdateVersion == nil {
		t.Fatal("a dry run must not install anything")
	}
}

func TestWpUpdateCorePluginsAndFailures(t *testing.T) {
	b := wpBackend(t)
	b.FailWpUpdate("plugin:woocommerce")
	r, err := b.WpUpdate(ctx, ops.WpUpdateArgs{WpBase: wpBase(), Mode: ops.WpModePlugins, Plugins: []string{"*"}})
	if err != nil || len(r.Updated) != 2 || len(r.Failed) != 1 || r.Failed[0].Slug != "woocommerce" {
		t.Fatalf("%+v %v", r, err)
	}
	c, err := b.WpUpdate(ctx, ops.WpUpdateArgs{WpBase: wpBase(), Mode: ops.WpModeCore})
	if err != nil || len(c.Updated) != 1 || !c.DbUpdated || c.Updated[0].To != "6.7.1" {
		t.Fatalf("%+v %v", c, err)
	}
	in, _ := b.WpInventory(ctx, ops.WpInventoryArgs{Cell: cellA, Service: svcWeb})
	if in.Installs[0].Version != "6.7.1" || in.Installs[0].Core.UpdateVersion != nil {
		t.Fatalf("%+v", in.Installs[0])
	}
	if _, err := b.WpUpdate(ctx, ops.WpUpdateArgs{WpBase: wpBase(), Mode: ops.WpModePluginState, State: &ops.WpPluginState{Slug: "akismet", Active: false}}); err != nil {
		t.Fatal(err)
	}
	in, _ = b.WpInventory(ctx, ops.WpInventoryArgs{Cell: cellA, Service: svcWeb})
	if in.Installs[0].Plugins[0].Slug != "akismet" || in.Installs[0].Plugins[0].Active {
		t.Errorf("plugin must be inactive: %+v", in.Installs[0].Plugins[0])
	}
}

func TestWpHardeningAndMaintenanceAndSearchReplace(t *testing.T) {
	b := wpBackend(t)
	r, err := b.WpHardening(ctx, ops.WpHardeningArgs{WpBase: wpBase(), Checks: []string{"disallow_file_edit"}, Mode: "apply"})
	if err != nil || len(r.Results) != 1 || !r.Results[0].Changed || r.Results[0].Undo == "" {
		t.Fatalf("%+v %v", r, err)
	}
	again, _ := b.WpHardening(ctx, ops.WpHardeningArgs{WpBase: wpBase(), Checks: []string{"disallow_file_edit"}, Mode: "apply"})
	if again.Results[0].Changed {
		t.Error("a check that is fine is not changed again")
	}
	if m, err := b.WpMaintenance(ctx, ops.WpMaintenanceArgs{WpBase: wpBase(), Enabled: true}); err != nil || !m.Enabled {
		t.Fatalf("%+v %v", m, err)
	}
	dry, err := b.WpSearchReplace(ctx, ops.WpSearchReplaceArgs{WpBase: wpBase(), Search: "example.test", Replace: "shop.example.com", Tables: "prefix", DryRun: true})
	if err != nil || dry.Replacements != 19 {
		t.Fatalf("%+v %v", dry, err)
	}
	real, _ := b.WpSearchReplace(ctx, ops.WpSearchReplaceArgs{WpBase: wpBase(), Search: "example.test", Replace: "shop.example.com", Tables: "prefix"})
	none, _ := b.WpSearchReplace(ctx, ops.WpSearchReplaceArgs{WpBase: wpBase(), Search: "example.test", Replace: "shop.example.com", Tables: "prefix"})
	if real.Replacements != 19 || none.Replacements != 0 {
		t.Errorf("%+v %+v", real, none)
	}
}

func TestWpResetPasswordIsInTheResultOnly(t *testing.T) {
	b := wpBackend(t)
	r, err := b.WpResetPassword(ctx, ops.WpResetPasswordArgs{WpBase: wpBase()})
	if err != nil || r.UserLogin != "admin" || len(r.Password) < 16 {
		t.Fatalf("%+v %v", r, err)
	}
	if _, err := b.WpResetPassword(ctx, ops.WpResetPasswordArgs{WpBase: wpBase(), UserLogin: "nobody"}); code(err) != ops.CodeWpCliFailed {
		t.Errorf("unknown login: %v", err)
	}
}
