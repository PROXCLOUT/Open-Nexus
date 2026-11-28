package incus

import (
	"context"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Real host 2026-11-28: php.config.set was a scaffold, so every PHP website install ended in op.not_implemented.
func TestPhpConfigSetWritesPoolChecksAndReloads(t *testing.T) {
	m, b := newMock(t)
	ctx := context.Background()
	createCell(t, b, cellA)
	status := 200
	b.healthURL = healthServer(t, &status)
	m.exec = phpExec("8.4")
	if _, err := b.WorkloadDeploy(ctx, phpDeployArgs()); err != nil {
		t.Fatal(err)
	}
	if _, err := b.WorkloadRestart(ctx, ops.RestartArgs{Cell: cellA, Service: svcA, Env: &ops.Env{Flat: map[string]string{"A": "1"}}}); err != nil {
		t.Fatal(err)
	}
	a := ops.PhpConfigSetArgs{Cell: cellA, Service: svcA, Version: "8.4", Ini: map[string]string{"memory_limit": "1024M", "date.timezone": "Europe/Berlin"},
		Fpm: ops.PhpFpm{Pm: "dynamic", MaxChildren: 5, MaxRequests: 500}, Extensions: []string{"imagick"}, DisableFunctions: []string{"exec", "system"}}
	res, err := b.PhpConfigSet(ctx, a)
	if err != nil || !res.Validated || res.Reload != "graceful" || res.Handler != "php-fpm" {
		t.Fatalf("%+v %v", res, err)
	}
	pool := string(m.files[cellA+"\x00/etc/php/8.4/fpm/pool.d/opennexus.conf"])
	for _, want := range []string{"pm = dynamic", "pm.max_children = 5", "pm.max_requests = 500", "php_admin_value[memory_limit] = 1024M",
		"php_admin_value[date.timezone] = Europe/Berlin", "php_admin_value[disable_functions] = exec,system", `env[A] = "1"`} {
		if !strings.Contains(pool, want) {
			t.Errorf("pool lacks %q:\n%s", want, pool)
		}
	}
	if strings.Contains(pool, "512M") {
		t.Errorf("deploy settings must not survive:\n%s", pool)
	}
	if !m.saw("/usr/sbin/php-fpm8.4 -t") || !m.saw("systemctl reload php8.4-fpm.service") || !m.saw("php-imagick") {
		t.Errorf("exec log: %v", m.execLog())
	}
	// the settings survive an env change
	if _, err := b.WorkloadRestart(ctx, ops.RestartArgs{Cell: cellA, Service: svcA, Env: &ops.Env{Flat: map[string]string{"B": "2"}}}); err != nil {
		t.Fatal(err)
	}
	pool = string(m.files[cellA+"\x00/etc/php/8.4/fpm/pool.d/opennexus.conf"])
	if !strings.Contains(pool, "php_admin_value[memory_limit] = 1024M") || !strings.Contains(pool, `env[B] = "2"`) || strings.Contains(pool, `env[A]`) {
		t.Errorf("pool after restart:\n%s", pool)
	}
	// another minor version than the cell has
	a.Version = "8.3"
	if _, err := b.PhpConfigSet(ctx, a); err == nil || !strings.Contains(err.Error(), ops.CodeRuntimeVersionUnavailable) && !strings.Contains(err.Error(), "not available") {
		t.Errorf("version: %v", err)
	}
}

func TestPhpConfigSetRestoresThePoolWhenTheCheckFails(t *testing.T) {
	m, b := newMock(t)
	ctx := context.Background()
	createCell(t, b, cellA)
	status := 200
	b.healthURL = healthServer(t, &status)
	m.exec = phpExec("8.4")
	if _, err := b.WorkloadDeploy(ctx, phpDeployArgs()); err != nil {
		t.Fatal(err)
	}
	key := cellA + "\x00/etc/php/8.4/fpm/pool.d/opennexus.conf"
	before := string(m.files[key])
	inner := m.exec
	m.exec = func(argv []string) (int, string) {
		if argv[0] == "/usr/sbin/php-fpm8.4" {
			return 78, "ERROR: bad"
		}
		return inner(argv)
	}
	_, err := b.PhpConfigSet(ctx, ops.PhpConfigSetArgs{Cell: cellA, Service: svcA, Version: "8.4", Ini: map[string]string{"memory_limit": "64M"}, Fpm: ops.PhpFpm{Pm: "ondemand", MaxChildren: 2}})
	if err == nil || string(m.files[key]) != before {
		t.Fatalf("err %v\n%s", err, m.files[key])
	}
	if m.saw("systemctl reload php8.4-fpm.service") {
		t.Error("no reload after a failed check")
	}
}
