package incus

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

const (
	dbAdminRoot      = "/var/lib/opennexus/dbadmin"
	markerPhpMyAdmin = "/var/lib/opennexus/rt-phpmyadmin"
	markerAdminer    = "/var/lib/opennexus/rt-adminer"
	dbAdminPortBase  = 19000
)

func dbAdminKey(cell, service string) string { return cell + "/" + service }

func dbAdminPort(service string) int {
	sum := sha256.Sum256([]byte(service))
	return dbAdminPortBase + int(sum[0])%1000
}

func dbAdminUnit(service string) string { return "opennexus-dbadmin-" + service + ".service" }

func parseCellSecret(ref string) (svc, key string, err error) {
	if !strings.HasPrefix(ref, "cell-secret:") {
		return "", "", ops.Errorf(ops.CodeOpInvalid, "credentialRef must be cell-secret:<service>/<name>")
	}
	parts := strings.SplitN(strings.TrimPrefix(ref, "cell-secret:"), "/", 2)
	if len(parts) != 2 || parts[0] == "" || parts[1] == "" {
		return "", "", ops.Errorf(ops.CodeOpInvalid, "credentialRef must be cell-secret:<service>/<name>")
	}
	return parts[0], parts[1], nil
}

func dbAdminToolEngine(tool, engine string) error {
	switch tool {
	case "phpmyadmin":
		if engine != "mariadb" && engine != "mysql" {
			return ops.Errorf(ops.CodeOpInvalid, "phpmyadmin requires mariadb or mysql")
		}
	case "adminer":
		if engine != "postgres" {
			return ops.Errorf(ops.CodeOpInvalid, "adminer requires postgres")
		}
	default:
		return ops.Errorf(ops.CodeOpInvalid, "unknown tool %q", tool)
	}
	return nil
}

func dbAdminPackages(tool string) []string {
	switch tool {
	case "phpmyadmin":
		return []string{"phpmyadmin", "php-cli", "php-mysql", "php-mbstring"}
	case "adminer":
		return []string{"adminer", "php-cli", "php-pgsql"}
	default:
		return nil
	}
}

func dbAdminMarker(tool string) string {
	if tool == "adminer" {
		return markerAdminer
	}
	return markerPhpMyAdmin
}

func dbAdminDocRoot(tool string) string {
	if tool == "adminer" {
		return "/usr/share/adminer"
	}
	return "/usr/share/phpmyadmin"
}

// DbAdminStart runs phpMyAdmin or Adminer in the cell for a short-lived session.
func (b *Backend) DbAdminStart(ctx context.Context, a ops.DbAdminStartArgs) (ops.DbAdminStartResult, error) {
	in, m, err := b.database(ctx, a.Cell, a.Service)
	if err != nil {
		return ops.DbAdminStartResult{}, err
	}
	if err := dbAdminToolEngine(a.Tool, m.Engine); err != nil {
		return ops.DbAdminStartResult{}, err
	}
	if b.show(ctx, a.Cell, m.Units[0])["ActiveState"] != "active" {
		return ops.DbAdminStartResult{}, ops.Errorf(ops.CodeDatabaseNotFound, "database '%s' is not running in cell '%s'", a.Service, a.Cell)
	}
	svc, key, err := parseCellSecret(a.CredentialRef)
	if err != nil {
		return ops.DbAdminStartResult{}, err
	}
	if svc != a.Service {
		return ops.DbAdminStartResult{}, ops.Errorf(ops.CodeOpInvalid, "credentialRef service must match service")
	}
	cell := a.Cell
	if err := b.ensureBase(ctx, cell); err != nil {
		return ops.DbAdminStartResult{}, err
	}
	_ = b.dbAdminTeardown(ctx, cell, a.Service)

	if err := b.apt(ctx, cell, dbAdminMarker(a.Tool), dbAdminPackages(a.Tool)...); err != nil {
		return ops.DbAdminStartResult{}, err
	}
	port := dbAdminPort(a.Service)
	ip := in.Config[keyIP]
	if ip == "" {
		return ops.DbAdminStartResult{}, ops.Errorf(ops.CodeBackend, "cell '%s' has no address", cell)
	}
	dir := dbAdminRoot + "/" + a.Service
	sum := sha256.Sum256([]byte(a.SessionToken))
	tokenHash := hex.EncodeToString(sum[:])
	conn, _ := json.Marshal(map[string]any{
		"host": a.Service, "port": m.Port, "user": m.Username, "database": m.Database, "engine": m.Engine,
	})
	if err := b.dbAdminWrite(ctx, cell, a, dir, tokenHash, string(conn), svc, key); err != nil {
		return ops.DbAdminStartResult{}, err
	}
	unit := dbAdminUnit(a.Service)
	unitBody := dbAdminUnitFile(a.Service, ip, port, a.Tool, dir)
	if err := b.putFile(ctx, cell, "/etc/systemd/system/"+unit, []byte(unitBody), "0644", 0, 0); err != nil {
		return ops.DbAdminStartResult{}, err
	}
	for _, argv := range [][]string{
		{"/usr/bin/systemctl", "daemon-reload"},
		{"/usr/bin/systemctl", "enable", unit},
		{"/usr/bin/systemctl", "start", unit},
	} {
		if _, err := b.run(ctx, cell, argv, execOpts{}); err != nil {
			return ops.DbAdminStartResult{}, err
		}
	}
	now := time.Now().UTC().Format(time.RFC3339)
	stop := func() { _ = b.dbAdminTeardown(context.Background(), cell, a.Service) }
	b.armDbAdminTimer(cell, a.Service, a.TTLSeconds, stop)
	return ops.DbAdminStartResult{ListenPort: port, StartedAt: now}, nil
}

func (b *Backend) dbAdminWrite(ctx context.Context, cell string, a ops.DbAdminStartArgs, dir, tokenHash, conn, credSvc, credKey string) error {
	root := dbAdminDocRoot(a.Tool)
	router := dbAdminRouterPHP(root)
	signon := ""
	if a.Tool == "phpmyadmin" {
		signon = dbAdminSignonPHP(credSvc, credKey)
	}
	files := map[string]struct {
		body string
		mode string
		uid  int
	}{
		dir + "/token.sha256":        {tokenHash + "\n", "0600", projectUID},
		dir + "/conn.json":           {conn, "0600", projectUID},
		dir + "/router.php":          {router, "0600", projectUID},
		dir + "/config.user.inc.php": {dbAdminPmaConfig(dir), "0600", projectUID},
	}
	if signon != "" {
		files[dir+"/signon.php"] = struct {
			body string
			mode string
			uid  int
		}{signon, "0600", projectUID}
	}
	for _, argv := range [][]string{
		{"/usr/bin/install", "-d", "-o", "project", "-g", "project", "-m", "0700", dir},
	} {
		if _, err := b.run(ctx, cell, argv, execOpts{}); err != nil {
			return err
		}
	}
	for path, f := range files {
		if err := b.putFile(ctx, cell, path, []byte(f.body), f.mode, f.uid, f.uid); err != nil {
			return err
		}
	}
	return nil
}

func dbAdminPmaConfig(dir string) string {
	return fmt.Sprintf(`<?php
$cfg['Servers'][1]['auth_type'] = 'signon';
$cfg['Servers'][1]['SignonSession'] = 'nexusdbadmin';
$cfg['Servers'][1]['SignonURL'] = 'signon.php';
$cfg['Servers'][1]['LogoutURL'] = 'signon.php?logout=1';
$cfg['blowfish_secret'] = '%s';
`, func() string {
		h := sha256.Sum256([]byte(dir))
		return hex.EncodeToString(h[:])[:32]
	}())
}

func dbAdminSignonPHP(credSvc, credKey string) string {
	return fmt.Sprintf(`<?php
session_name('nexusdbadmin');
$conn = json_decode(file_get_contents(__DIR__.'/conn.json'), true);
$envFile = %q;
$key = %q;
$pw = null;
foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
    if ($line[0] === '#' || strpos($line, '=') === false) continue;
    [$k, $v] = explode('=', $line, 2);
    if (trim($k) === $key) { $pw = trim($v, " \t\"'"); break; }
}
if ($pw === null) { http_response_code(503); exit; }
session_start();
$_SESSION['PMA_single_signon_user'] = $conn['user'];
$_SESSION['PMA_single_signon_password'] = $pw;
$_SESSION['PMA_single_signon_host'] = $conn['host'];
header('Location: index.php');
`, envDir+"/"+credSvc+".env", credKey)
}

func dbAdminRouterPHP(docRoot string) string {
	return fmt.Sprintf(`<?php
$expected = trim(@file_get_contents(__DIR__.'/token.sha256') ?: '');
if ($expected === '') { http_response_code(403); exit; }
$ok = false;
if (isset($_COOKIE['nexus_dbadmin']) && hash_equals($expected, $_COOKIE['nexus_dbadmin'])) {
    $ok = true;
}
if (!$ok && preg_match('#^/dbadmin/([A-Za-z0-9_-]{32,128})(/|$)#', $_SERVER['REQUEST_URI'] ?? '', $m)) {
    if (hash_equals($expected, hash('sha256', $m[1]))) {
        setcookie('nexus_dbadmin', $expected, ['httponly' => true, 'samesite' => 'Strict', 'path' => '/']);
        $ok = true;
    }
}
if (!$ok) { http_response_code(403); exit; }
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (str_ends_with($path, 'signon.php') && is_file(__DIR__.'/signon.php')) {
    require __DIR__.'/signon.php';
    return true;
}
if (is_file(%q.$path)) { return false; }
if (is_file(__DIR__.'/config.user.inc.php')) { require __DIR__.'/config.user.inc.php'; }
chdir(%q);
require %q.'/index.php';
`, docRoot, docRoot, docRoot)
}

func dbAdminUnitFile(service, ip string, port int, tool, dir string) string {
	root := dbAdminDocRoot(tool)
	openBase := dir + ":" + root + ":/usr/share/php:/etc/phpmyadmin:/tmp"
	return fmt.Sprintf(`[Unit]
Description=OpenNexus database admin %s
After=network.target

[Service]
Type=simple
User=project
Group=project
WorkingDirectory=%s
ExecStart=/usr/bin/php -d disable_functions=exec,passthru,shell_exec,system,proc_open,popen -d open_basedir=%s -S %s:%d -t %s %s/router.php
Restart=no

[Install]
WantedBy=multi-user.target
`, service, dir, openBase, ip, port, root, dir)
}

func (b *Backend) armDbAdminTimer(cell, service string, ttl int, stop func()) {
	b.dbadminMu.Lock()
	defer b.dbadminMu.Unlock()
	if b.dbadmin == nil {
		b.dbadmin = map[string]context.CancelFunc{}
	}
	key := dbAdminKey(cell, service)
	if old, ok := b.dbadmin[key]; ok {
		old()
	}
	ctx, cancel := context.WithCancel(context.Background())
	b.dbadmin[key] = cancel
	go func() {
		select {
		case <-ctx.Done():
			return
		case <-time.After(time.Duration(ttl) * time.Second):
		}
		stop()
	}()
}

func (b *Backend) clearDbAdminTimer(cell, service string) {
	b.dbadminMu.Lock()
	defer b.dbadminMu.Unlock()
	key := dbAdminKey(cell, service)
	if cancel, ok := b.dbadmin[key]; ok {
		cancel()
		delete(b.dbadmin, key)
	}
}

// DbAdminStop ends the session; no session is not an error.
func (b *Backend) DbAdminStop(ctx context.Context, a ops.ServiceRef) (ops.Empty, error) {
	if _, _, err := b.database(ctx, a.Cell, a.Service); err != nil {
		return ops.Empty{}, err
	}
	return ops.Empty{}, b.dbAdminTeardown(ctx, a.Cell, a.Service)
}

func (b *Backend) dbAdminTeardown(ctx context.Context, cell, service string) error {
	b.clearDbAdminTimer(cell, service)
	unit := dbAdminUnit(service)
	_, _ = b.exec(ctx, cell, []string{"/usr/bin/systemctl", "stop", unit}, execOpts{})
	_, _ = b.exec(ctx, cell, []string{"/usr/bin/systemctl", "disable", unit}, execOpts{})
	_, _ = b.exec(ctx, cell, []string{"/usr/bin/rm", "-rf", "--", dbAdminRoot + "/" + service}, execOpts{})
	_, _ = b.exec(ctx, cell, []string{"/usr/bin/rm", "-f", "--", "/etc/systemd/system/" + unit}, execOpts{})
	_, _ = b.run(ctx, cell, []string{"/usr/bin/systemctl", "daemon-reload"}, execOpts{})
	return nil
}