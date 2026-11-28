package incus

import (
	"context"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

func phpDeployArgs() ops.DeployArgs {
	return deploy(ops.DeployArgs{Kind: "website", Runtime: "php",
		HealthCheck: &ops.HealthCheck{Path: "/", ObserveSeconds: 1},
		Php: &ops.PhpDeploy{Version: "8.4", Engine: "php-fpm",
			Settings: ops.PhpDeploySettings{MemoryLimit: "512M", UploadMaxFilesize: "128M", PostMaxSize: "130M", MaxExecutionTime: 60, MaxInputVars: 2000,
				Opcache: ops.PhpOpcache{Enabled: true, ValidateTimestamps: false}},
			Extensions: []string{"intl", "redis", "pdo_pgsql"}}})
}

func phpExec(version string) func([]string) (int, string) {
	return func(argv []string) (int, string) {
		switch {
		case argv[0] == "/usr/bin/test": // nothing provisioned yet
			return 1, ""
		case argv[0] == "/usr/bin/readlink", argv[0] == "/usr/bin/getent" && argv[1] == "passwd":
			return 1, ""
		case argv[0] == "/usr/bin/find":
			return 0, version + "\n"
		case len(argv) == 2 && argv[1] == "-m": // `php -m` and `php-fpm<ver> -m`: every module of the extension allowlist is there
			return 0, "[PHP Modules]\nbcmath\nimagick\napcu\npgsql\npdo_pgsql\nredis\n"
		}
		return 0, ""
	}
}

// auf echtem Host ungetestet: pool values and packages as the mock sees them.
func TestDeployPhpAppliesPoolSettings(t *testing.T) {
	m, b := newMock(t)
	ctx := context.Background()
	createCell(t, b, cellA)
	status := 200
	b.healthURL = healthServer(t, &status)
	m.exec = phpExec("8.4")
	res, err := b.WorkloadDeploy(ctx, phpDeployArgs())
	if err != nil || res.Outcome != "switched" {
		t.Fatalf("%+v %v", res, err)
	}
	pool := string(m.files[cellA+"\x00/etc/php/8.4/fpm/pool.d/opennexus.conf"])
	for _, want := range []string{
		"php_admin_value[memory_limit] = 512M", "php_admin_value[upload_max_filesize] = 128M", "php_admin_value[post_max_size] = 130M",
		"php_admin_value[max_execution_time] = 60", "php_admin_value[max_input_vars] = 2000",
		"php_admin_value[opcache.enable] = 1", "php_admin_value[opcache.validate_timestamps] = 0",
	} {
		if !strings.Contains(pool, want) {
			t.Errorf("pool lacks %q:\n%s", want, pool)
		}
	}
	// extensions outside the base set are installed as Debian packages, once, without a shell
	if !m.saw("apt-get -o DPkg::Lock::Timeout=300 install -y -q --no-install-recommends php-pgsql php-redis") {
		t.Errorf("extension packages: %v", m.execLog())
	}
	for _, e := range m.execs {
		if strings.HasSuffix(e[1], "/sh") || strings.HasSuffix(e[1], "/bash") {
			t.Errorf("shell exec: %v", e)
		}
	}
	// the settings survive an env replacement (the pool is rewritten)
	if _, err := b.WorkloadRestart(ctx, ops.RestartArgs{Cell: cellA, Service: svcA, Env: &ops.Env{Flat: map[string]string{"A": "1"}}}); err != nil {
		t.Fatal(err)
	}
	pool = string(m.files[cellA+"\x00/etc/php/8.4/fpm/pool.d/opennexus.conf"])
	if !strings.Contains(pool, "php_admin_value[memory_limit] = 512M") || !strings.Contains(pool, `env[A] = "1"`) {
		t.Errorf("pool after restart:\n%s", pool)
	}
}

func TestDeployPhpWithoutBlockKeepsThePoolPlain(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	status := 200
	b.healthURL = healthServer(t, &status)
	m.exec = phpExec("8.4")
	a := phpDeployArgs()
	a.Php = nil
	if _, err := b.WorkloadDeploy(context.Background(), a); err != nil {
		t.Fatal(err)
	}
	if pool := string(m.files[cellA+"\x00/etc/php/8.4/fpm/pool.d/opennexus.conf"]); strings.Contains(pool, "php_admin_value") {
		t.Errorf("no php block, no admin values:\n%s", pool)
	}
}

func TestDeployPhpVersionNotInStoreAndWorkerMode(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	status := 200
	b.healthURL = healthServer(t, &status)
	m.exec = phpExec("8.4")
	a := phpDeployArgs()
	a.Php.Version = "8.2"
	_, err := b.WorkloadDeploy(context.Background(), a)
	if e, ok := err.(*ops.Error); !ok || e.Code != ops.CodeRuntimeVersionUnavailable {
		t.Errorf("a version the cell does not have: %v", err)
	}
	a = phpDeployArgs()
	a.Php.Engine, a.Php.WorkerMode = "frankenphp", true
	if _, err := b.WorkloadDeploy(context.Background(), a); err == nil {
		t.Error("worker mode is not available without FrankenPHP")
	}
}
