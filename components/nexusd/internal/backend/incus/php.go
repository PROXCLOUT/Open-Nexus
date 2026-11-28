package incus

import (
	"context"
	"fmt"
	"regexp"
	"sort"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// php.config.set: writes the pool file of the service inside the cell from the typed values of ops.PhpConfigSetArgs
// (fixed template, every value validated against the allowlist by the decoder, no free text), checks it with the fixed
// `php-fpm<ver> -t` and only on success reloads `php<ver>-fpm.service` (graceful). A failed check puts the previous pool
// file back. The `env[...]` lines of the pool (the service's variables) are kept. `disable_functions` is the list given
// (the control plane adds the platform base list); php-cgi is never installed.

var phpPatchRe = regexp.MustCompile(`^[0-9]+:?([0-9]+\.[0-9]+\.[0-9]+)`)

// PhpConfigSet applies the configuration of a PHP website.
func (b *Backend) PhpConfigSet(ctx context.Context, a ops.PhpConfigSetArgs) (ops.PhpConfigSetResult, error) {
	in, err := b.runningCell(ctx, a.Cell)
	if err != nil {
		return ops.PhpConfigSetResult{}, err
	}
	m, ok := b.meta(in, a.Service)
	if !ok {
		return ops.PhpConfigSetResult{}, ops.Errorf(ops.CodeServiceNotFound, "service '%s' not found", a.Service)
	}
	if m.Kind != "website" || (m.Runtime != "php" && m.Runtime != "php-legacy") {
		return ops.PhpConfigSetResult{}, ops.Errorf(ops.CodeOpInvalid, "'%s' is not a php website", a.Service)
	}
	ver, err := b.phpInstalledVersion(ctx, a.Cell)
	if err != nil {
		return ops.PhpConfigSetResult{}, err
	}
	if phpMinor(a.Version) != ver {
		return ops.PhpConfigSetResult{}, ops.Errorf(ops.CodeRuntimeVersionUnavailable, "PHP %s is not available in this cell (Debian ships %s)", a.Version, ver)
	}
	if extra := phpExtraPackages(a.Extensions); len(extra) > 0 {
		if err := b.apt(ctx, a.Cell, "/var/lib/opennexus/rt-php-ext-"+strings.Join(extra, "+"), extra...); err != nil {
			return ops.PhpConfigSetResult{}, err
		}
	}
	if err := b.phpAssertLoaded(ctx, a.Cell, ver, a.Extensions); err != nil {
		return ops.PhpConfigSetResult{}, err
	}
	poolPath := "/etc/php/" + ver + "/fpm/pool.d/opennexus.conf"
	old, err := b.readFile(ctx, a.Cell, poolPath)
	if err != nil {
		return ops.PhpConfigSetResult{}, err
	}
	if err := b.putFile(ctx, a.Cell, poolPath, []byte(phpConfigPool(a, string(old))), "0600", 0, 0); err != nil {
		return ops.PhpConfigSetResult{}, err
	}
	if _, err := b.run(ctx, a.Cell, []string{"/usr/sbin/php-fpm" + ver, "-t"}, execOpts{}); err != nil {
		_ = b.putFile(context.WithoutCancel(ctx), a.Cell, poolPath, old, "0600", 0, 0) // the previous configuration stays active
		return ops.PhpConfigSetResult{}, ops.Errorf(ops.CodeArgsInvalid, "php-fpm rejected the configuration: %v", err)
	}
	if _, err := b.run(ctx, a.Cell, []string{"/usr/bin/systemctl", "reload", "php" + ver + "-fpm.service"}, execOpts{}); err != nil {
		return ops.PhpConfigSetResult{}, err
	}
	patch := ver
	if r, err := b.exec(ctx, a.Cell, []string{"/usr/bin/dpkg-query", "-W", "-f=${Version}", "php" + ver + "-fpm"}, execOpts{}); err == nil && r.Code == 0 {
		if mm := phpPatchRe.FindStringSubmatch(strings.TrimSpace(string(r.Stdout))); mm != nil {
			patch = mm[1]
		}
	}
	conf := a
	m.PhpConf = &conf
	if err := b.saveMeta(ctx, a.Cell, a.Service, m); err != nil {
		return ops.PhpConfigSetResult{}, err
	}
	return ops.PhpConfigSetResult{Version: patch, Handler: "php-fpm", Validated: true, Reload: "graceful", AppliedAt: time.Now().UTC().Format(time.RFC3339)}, nil
}

// phpConfigPool is the pool file: the fixed head, the pm settings, the allowlisted ini keys as admin values, the
// disabled functions, and the env lines of the previous file.
func phpConfigPool(a ops.PhpConfigSetArgs, old string) string {
	var sb strings.Builder
	sb.WriteString("[opennexus]\nuser = project\ngroup = project\nlisten = /run/php/opennexus.sock\nlisten.owner = caddy\nlisten.group = caddy\nlisten.mode = 0660\n")
	n := a.Fpm.MaxChildren
	fmt.Fprintf(&sb, "pm = %s\npm.max_children = %d\n", a.Fpm.Pm, n)
	if a.Fpm.MaxRequests > 0 {
		fmt.Fprintf(&sb, "pm.max_requests = %d\n", a.Fpm.MaxRequests)
	}
	if a.Fpm.Pm == "dynamic" {
		fmt.Fprintf(&sb, "pm.start_servers = %d\npm.min_spare_servers = 1\npm.max_spare_servers = %d\n", max(1, min(2, n)), max(1, min(3, n)))
	}
	sb.WriteString("clear_env = yes\n")
	keys := make([]string, 0, len(a.Ini))
	for k := range a.Ini {
		keys = append(keys, k)
	}
	sort.Strings(keys)
	for _, k := range keys {
		fmt.Fprintf(&sb, "php_admin_value[%s] = %s\n", k, a.Ini[k])
	}
	if len(a.DisableFunctions) > 0 {
		fmt.Fprintf(&sb, "php_admin_value[disable_functions] = %s\n", strings.Join(a.DisableFunctions, ","))
	}
	for _, line := range strings.Split(old, "\n") {
		if strings.HasPrefix(line, "env[") {
			sb.WriteString(line + "\n")
		}
	}
	return sb.String()
}

// phpModules maps the extensions that need an extra Debian package to the module name `php -m` prints (lower case).
var phpModules = map[string]string{"bcmath": "bcmath", "pgsql": "pgsql", "pdo_pgsql": "pdo_pgsql", "redis": "redis", "imagick": "imagick", "apcu": "apcu"}

// phpAssertLoaded checks that every requested extension that came from an extra package is really loaded by the CLI (`php -m`, cron and
// build scripts) and by FPM (`php-fpm<ver> -m`, the website): Debian enables a module for all SAPIs when its package is installed, a
// missing line means the package did not install or the module is disabled. A broken extension is reported instead of a site that
// only fails at the first image.
func (b *Backend) phpAssertLoaded(ctx context.Context, cell, ver string, exts []string) error {
	var want []string
	for _, e := range exts {
		if m, ok := phpModules[e]; ok {
			want = append(want, m)
		}
	}
	if len(want) == 0 {
		return nil
	}
	for _, sapi := range []struct {
		name string
		argv []string
	}{{"php-cli", []string{"/usr/bin/php", "-m"}}, {"php-fpm", []string{"/usr/sbin/php-fpm" + ver, "-m"}}} {
		r, err := b.exec(ctx, cell, sapi.argv, execOpts{})
		if err != nil {
			return err
		}
		if r.Code != 0 {
			return ops.Errorf(ops.CodeBackend, "%s -m failed (exit %d)", sapi.name, r.Code)
		}
		loaded := map[string]bool{}
		for _, line := range strings.Split(string(r.Stdout), "\n") {
			loaded[strings.ToLower(strings.TrimSpace(line))] = true
		}
		for _, m := range want {
			if !loaded[m] {
				return ops.Errorf(ops.CodeBackend, "php extension %s is installed but not loaded by %s", m, sapi.name)
			}
		}
	}
	return nil
}
