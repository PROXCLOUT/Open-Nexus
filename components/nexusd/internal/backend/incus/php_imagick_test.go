package incus

import (
	"context"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// debianPackages mirrors what Debian 13 (trixie, PHP 8.4) does with the packages nexusd asks for: `php-imagick` is the metapackage of the
// source package php-imagick and depends on `php8.4-imagick`, whose postinst enables the module for every SAPI (`phpenmod -v ALL -s ALL`),
// so `php -m` (CLI) and `php-fpm8.4 -m` both list it. Debian main has it (3.8.0-2); no third-party repository (Sury) is needed.
var debianPackages = map[string][]string{
	"php-imagick": {"php8.4-imagick"}, "php-redis": {"php8.4-redis"}, "php-apcu": {"php8.4-apcu"}, "php-bcmath": {"php8.4-bcmath"}, "php-pgsql": {"php8.4-pgsql"},
}

var debianModules = map[string][]string{
	"php8.4-imagick": {"imagick"}, "php8.4-redis": {"redis"}, "php8.4-apcu": {"apcu"}, "php8.4-bcmath": {"bcmath"}, "php8.4-pgsql": {"pgsql", "pdo_pgsql"},
}

// debianCell is an exec mock that installs packages and answers `php -m` / `php-fpm8.4 -m` with the base modules plus those of what was installed.
// With broken set, `apt-get install php-imagick` "succeeds" but the module package is not pulled in (a cell where imagick does not work).
func debianCell(broken bool) func([]string) (int, string) {
	base := phpExec("8.4")
	modules := []string{"Core", "ctype", "curl", "date", "dom", "fileinfo", "gd", "intl", "json", "mbstring", "mysqli", "pdo_mysql", "xml", "zip"}
	return func(argv []string) (int, string) {
		if len(argv) > 1 && argv[0] == "/usr/bin/apt-get" {
			for _, p := range argv {
				if broken {
					continue
				}
				for _, dep := range debianPackages[p] {
					modules = append(modules, debianModules[dep]...)
				}
			}
			return 0, ""
		}
		if len(argv) == 2 && argv[1] == "-m" && (argv[0] == "/usr/bin/php" || argv[0] == "/usr/sbin/php-fpm8.4") {
			return 0, "[PHP Modules]\n" + strings.Join(modules, "\n") + "\n\n[Zend Modules]\n"
		}
		return base(argv)
	}
}

func imagickArgs() ops.PhpConfigSetArgs {
	return ops.PhpConfigSetArgs{Cell: cellA, Service: svcA, Version: "8.4", Ini: map[string]string{"memory_limit": "256M"},
		Fpm: ops.PhpFpm{Pm: "dynamic", MaxChildren: 5, MaxRequests: 500}, Extensions: []string{"imagick", "intl"}}
}

func TestPhpConfigSetInstallsImagickForPhp84OnDebian13AndBothSapisListIt(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	status := 200
	b.healthURL = healthServer(t, &status)
	m.exec = debianCell(false)
	if _, err := b.WorkloadDeploy(context.Background(), phpDeployArgs()); err != nil {
		t.Fatal(err)
	}
	if _, err := b.PhpConfigSet(context.Background(), imagickArgs()); err != nil {
		t.Fatal(err)
	}
	if !m.saw("apt-get -o DPkg::Lock::Timeout=300 install -y -q --no-install-recommends php-imagick") {
		t.Errorf("php-imagick (depends on php8.4-imagick) is not installed: %v", m.execLog())
	}
	if !m.saw("/usr/bin/php -m") || !m.saw("/usr/sbin/php-fpm8.4 -m") {
		t.Errorf("the loaded modules of CLI and FPM were not checked: %v", m.execLog())
	}
}

func TestPhpConfigSetReportsAnExtensionThatIsInstalledButNotLoaded(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	status := 200
	b.healthURL = healthServer(t, &status)
	m.exec = debianCell(true)
	if _, err := b.WorkloadDeploy(context.Background(), phpDeployArgs()); err != nil {
		t.Fatal(err)
	}
	_, err := b.PhpConfigSet(context.Background(), imagickArgs())
	if err == nil || !strings.Contains(err.Error(), "imagick is installed but not loaded by php-cli") {
		t.Fatalf("a missing module must be reported, got %v", err)
	}
	if m.saw("systemctl reload") {
		t.Errorf("nothing may be reloaded when the extension is missing: %v", m.execLog())
	}
}
