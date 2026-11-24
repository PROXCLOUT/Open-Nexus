package fake

import (
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

func phpArgs(version string) ops.PhpConfigSetArgs {
	return ops.PhpConfigSetArgs{
		Cell: cellA, Service: svcWeb, Version: version, Ini: map[string]string{"memory_limit": "512M", "display_errors": "0"},
		Fpm: ops.PhpFpm{Pm: "dynamic", MaxChildren: 8, MaxRequests: 500}, Extensions: []string{"intl"}, DisableFunctions: []string{"exec"},
	}
}

func TestPhpConfigSetNeedsAPhpWebsite(t *testing.T) {
	b := newBackend(t)
	if _, err := b.PhpConfigSet(ctx, phpArgs("8.3")); code(err) != ops.CodeServiceNotFound {
		t.Fatalf("no service: %v", err)
	}
	b.WorkloadDeploy(ctx, site(svcWeb)) // static website
	if _, err := b.PhpConfigSet(ctx, phpArgs("8.3")); code(err) != ops.CodeOpInvalid {
		t.Fatalf("static website: %v", err)
	}
}

func TestPhpConfigSetAppliesAndReloadsGracefully(t *testing.T) {
	b := newBackend(t)
	d := site(svcWeb)
	d.Runtime = "php"
	if _, err := b.WorkloadDeploy(ctx, d); err != nil {
		t.Fatal(err)
	}
	res, err := b.PhpConfigSet(ctx, phpArgs("8.3"))
	if err != nil || res.Version != "8.3.28" || res.Handler != "php-fpm" || res.Reload != "graceful" || !res.Validated {
		t.Fatalf("%+v %v", res, err)
	}
	got, reloads, ok := b.PhpConfig(cellA, svcWeb)
	if !ok || reloads != 1 || got.Ini["memory_limit"] != "512M" || got.Fpm.MaxChildren != 8 {
		t.Fatalf("not stored: %+v %d", got, reloads)
	}
	if st, _ := b.WorkloadStatus(ctx, ref(svcWeb)); st.Restarts != 0 {
		t.Fatalf("a graceful reload must not restart the service: %+v", st)
	}
	if _, err := b.PhpConfigSet(ctx, phpArgs("8.4")); err != nil {
		t.Fatal(err)
	}
	if _, reloads, _ = b.PhpConfig(cellA, svcWeb); reloads != 2 {
		t.Fatalf("reloads %d", reloads)
	}
	logs, _ := b.WorkloadLogs(ctx, ops.LogsArgs{Cell: cellA, Service: svcWeb, Lines: 100})
	for _, l := range logs.Lines {
		if strings.Contains(l.Text, "512M") {
			t.Fatalf("values must not be logged: %q", l.Text)
		}
	}
}

func TestPhpConfigValidation(t *testing.T) {
	good := phpArgs("8.3")
	if err := good.Validate(); err != nil {
		t.Fatal(err)
	}
	bad := func(name string, mut func(a *ops.PhpConfigSetArgs)) {
		t.Helper()
		a := phpArgs("8.3")
		mut(&a)
		if err := a.Validate(); err == nil {
			t.Errorf("%s: must be refused", name)
		}
	}
	bad("old version", func(a *ops.PhpConfigSetArgs) { a.Version = "5.6" })
	bad("open_basedir is fixed", func(a *ops.PhpConfigSetArgs) { a.Ini["open_basedir"] = "/" })
	bad("disable_functions is a list, not an ini value", func(a *ops.PhpConfigSetArgs) { a.Ini["disable_functions"] = "" })
	bad("auto_prepend_file is no directive", func(a *ops.PhpConfigSetArgs) { a.Ini["auto_prepend_file"] = "/tmp/x.php" })
	bad("newline injection", func(a *ops.PhpConfigSetArgs) { a.Ini["memory_limit"] = "256M\nauto_prepend_file=/x" })
	bad("size out of format", func(a *ops.PhpConfigSetArgs) { a.Ini["memory_limit"] = "-1" })
	bad("timeout too long", func(a *ops.PhpConfigSetArgs) { a.Ini["max_execution_time"] = "9999" })
	bad("pm unknown", func(a *ops.PhpConfigSetArgs) { a.Fpm.Pm = "cgi" })
	bad("too many children", func(a *ops.PhpConfigSetArgs) { a.Fpm.MaxChildren = 1000 })
	bad("extension injection", func(a *ops.PhpConfigSetArgs) { a.Extensions = []string{"intl;rm"} })
	bad("function injection", func(a *ops.PhpConfigSetArgs) { a.DisableFunctions = []string{"exec,system"} })
}
