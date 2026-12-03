package incus

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"net/url"
	"strconv"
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

	connUser := m.Username
	var dropUser string
	var sessionPW string
	if a.ReadOnly {
		roUser := m.Username
		if len(roUser) > 28 {
			roUser = roUser[:28]
		}
		roUser += "_ro"
		roPw := dbRandToken(24)
		if err := b.dbAdminCreateReadOnlyUser(ctx, cell, m, roUser, roPw); err != nil {
			return ops.DbAdminStartResult{}, err
		}
		connUser = roUser
		dropUser = roUser
		sessionPW = roPw
	}
	connFields := map[string]any{
		"host": a.Service, "port": m.Port, "user": connUser, "database": m.Database, "engine": m.Engine,
	}
	if dropUser != "" {
		connFields["dropUser"] = dropUser
	}
	if sessionPW == "" {
		raw, err := b.readFile(ctx, cell, dbSecretPath(a.Service))
		if err != nil || strings.TrimSpace(string(raw)) == "" {
			return ops.DbAdminStartResult{}, ops.Errorf(ops.CodeBackend, "no stored password for '%s': rotate the database password once", a.Service)
		}
		sessionPW = strings.TrimSpace(string(raw))
	}
	conn, _ := json.Marshal(connFields)
	nowUnix := time.Now().Unix()
	if err := b.dbAdminWrite(ctx, cell, a, dir, tokenHash, string(conn), svc, key, sessionPW, nowUnix); err != nil {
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
	if err := b.edgeSessionSet(ctx, "dbadmin", cell, a.Service, a.SessionToken, ip, port); err != nil {
		_ = b.dbAdminTeardown(ctx, cell, a.Service)
		return ops.DbAdminStartResult{}, err
	}
	now := time.Now().UTC().Format(time.RFC3339)
	stop := func() { _ = b.dbAdminTeardown(context.Background(), cell, a.Service) }
	b.armDbAdminSessionTimers(cell, a.Service, a.TTLSeconds, a.IdleSeconds, stop)
	return ops.DbAdminStartResult{ListenPort: port, StartedAt: now}, nil
}

func (b *Backend) dbAdminCreateReadOnlyUser(ctx context.Context, cell string, m dbMeta, roUser, roPw string) error {
	bootstrap := dbBootstrapDir + "/" + m.Engine + "-ro-" + roUser + ".sql"
	var sql string
	switch m.Engine {
	case "postgres":
		sql = fmt.Sprintf(`CREATE USER %q WITH ENCRYPTED PASSWORD '%s';
GRANT CONNECT ON DATABASE %q TO %q;
GRANT USAGE ON SCHEMA public TO %q;
GRANT SELECT ON ALL TABLES IN SCHEMA public TO %q;
ALTER DEFAULT PRIVILEGES IN SCHEMA public GRANT SELECT ON TABLES TO %q;
`, roUser, sqlLit(roPw), m.Database, roUser, roUser, roUser, roUser)
	case "mariadb", "mysql":
		sql = fmt.Sprintf("CREATE USER IF NOT EXISTS '%s'@'%%' IDENTIFIED BY '%s';\nGRANT SELECT ON `%s`.* TO '%s'@'%%';\nFLUSH PRIVILEGES;\n",
			roUser, sqlLit(roPw), m.Database, roUser)
	default:
		return dbEngineReject(m.Engine)
	}
	if err := b.putDbBootstrap(ctx, cell, bootstrap, []byte(sql), m.Engine); err != nil {
		return err
	}
	if m.Engine == "postgres" {
		_, err := b.run(ctx, cell, []string{"/usr/sbin/runuser", "-u", "postgres", "--", "/usr/bin/psql", "-v", "ON_ERROR_STOP=1", "-f", bootstrap}, execOpts{})
		return err
	}
	_, err := b.run(ctx, cell, []string{"/usr/bin/mysql", "-e", "source " + bootstrap}, execOpts{})
	return err
}

func (b *Backend) dbAdminWrite(ctx context.Context, cell string, a ops.DbAdminStartArgs, dir, tokenHash, conn, credSvc, credKey, sessionPW string, startedUnix int64) error {
	root := dbAdminDocRoot(a.Tool)
	router := dbAdminRouterPHP(a.Tool, root)
	signon := ""
	if a.Tool == "phpmyadmin" {
		signon = dbAdminSignonPHP(credSvc, credKey)
	}
	idleMeta, _ := json.Marshal(map[string]int{"idleSeconds": a.IdleSeconds})
	files := map[string]struct {
		body string
		mode string
		uid  int
	}{
		dir + "/token.sha256": {tokenHash + "\n", "0600", projectUID},
		dir + "/conn.json":    {conn, "0600", projectUID},
		dir + "/router.php":   {router, "0600", projectUID},
		dir + "/last_access":  {fmt.Sprintf("%d\n", startedUnix), "0600", projectUID},
		dir + "/idle.json":    {string(idleMeta), "0600", projectUID},
	}
	if a.Tool == "phpmyadmin" {
		files[dir+"/config.user.inc.php"] = struct {
			body string
			mode string
			uid  int
		}{dbAdminPmaConfig(dir), "0600", projectUID}
	}
	if signon != "" {
		files[dir+"/signon.php"] = struct {
			body string
			mode string
			uid  int
		}{signon, "0600", projectUID}
	}
	if a.Tool == "adminer" {
		files[dir+"/adminer-login.php"] = struct {
			body string
			mode string
			uid  int
		}{dbAdminAdminerLoginPHP(credSvc, credKey), "0600", projectUID}
		files[dir+"/adminer-index.php"] = struct {
			body string
			mode string
			uid  int
		}{dbAdminAdminerIndexPHP(), "0600", projectUID}
	}
	if a.Tool == "phpmyadmin" {
		// phpMyAdmin loads its configuration inside Config::load() with its own $cfg, so a file required by the router never
		// reaches it. Debian includes /etc/phpmyadmin/conf.d/*.php there: that hook pulls in the config of the session's
		// directory (NEXUS_DBADMIN_DIR of the unit) and is inert in every other process.
		files[pmaConfHook] = struct {
			body string
			mode string
			uid  int
		}{pmaConfHookPHP, "0644", 0}
	}
	if sessionPW != "" {
		files[dir+"/session-db.secret"] = struct {
			body string
			mode string
			uid  int
		}{sessionPW + "\n", "0600", projectUID}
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

const pmaConfHook = "/etc/phpmyadmin/conf.d/zz-opennexus-session.php"

const pmaConfHookPHP = `<?php
$nexusDir = getenv('NEXUS_DBADMIN_DIR');
if (is_string($nexusDir) && $nexusDir !== '' && is_file($nexusDir.'/config.user.inc.php')) {
    include $nexusDir.'/config.user.inc.php';
}
`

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

func dbAdminPasswordSnippet() string {
	return `$pw = null;
if (is_file(__DIR__.'/session-db.secret')) {
    $pw = trim(file_get_contents(__DIR__.'/session-db.secret'));
}
if ($pw === null) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        if ($line[0] === '#' || strpos($line, '=') === false) continue;
        [$k, $v] = explode('=', $line, 2);
        if (trim($k) === $key) { $pw = trim($v, " \t\"'"); break; }
    }
}`
}

func dbAdminSignonPHP(credSvc, credKey string) string {
	return fmt.Sprintf(`<?php
session_name('nexusdbadmin');
$conn = json_decode(file_get_contents(__DIR__.'/conn.json'), true);
$envFile = %q;
$key = %q;
%s
if ($pw === null) { http_response_code(503); exit; }
session_start();
$_SESSION['PMA_single_signon_user'] = $conn['user'];
$_SESSION['PMA_single_signon_password'] = $pw;
$_SESSION['PMA_single_signon_host'] = '127.0.0.1';
$_SESSION['PMA_single_signon_port'] = (string) ($conn['port'] ?? 3306);
header('Location: index.php');
`, envDir+"/"+credSvc+".env", credKey, dbAdminPasswordSnippet())
}

func dbAdminAdminerLoginPHP(credSvc, credKey string) string {
	return `<?php
function nexus_adminer_login() {
    // Adminer 5 lives in the namespace Adminer, older versions in the global one; adminer_object() runs after the classes exist
    class_alias(class_exists('Adminer\\Adminer') ? 'Adminer\\Adminer' : 'Adminer', 'NexusAdminerBase');
    class AdminerNexusLogin extends NexusAdminerBase {
        function credentials() {
            $conn = json_decode(file_get_contents(__DIR__.'/conn.json'), true);
            $pw = trim(@file_get_contents(__DIR__.'/session-db.secret'));
            if ($pw === '') { return array(); }
            return array('127.0.0.1:'.($conn['port'] ?? 5432), $conn['user'], $pw);
        }
        function login($login, $password) { return true; }
        function database() {
            $conn = json_decode(file_get_contents(__DIR__.'/conn.json'), true);
            return $conn['database'] ?? '';
        }
    }
    return new AdminerNexusLogin();
}
`
}

func dbAdminAdminerIndexPHP() string {
	return `<?php
require_once __DIR__.'/adminer-login.php';
function adminer_object() {
    return nexus_adminer_login();
}
// sign in on the first request: Adminer takes the credentials of POST auth[...] (the password never reaches the browser)
if (!isset($_COOKIE['adminer_sid']) || empty($_COOKIE['adminer_sid'])) {
    $conn = json_decode(file_get_contents(__DIR__.'/conn.json'), true);
    $pw = trim(@file_get_contents(__DIR__.'/session-db.secret'));
    $_POST['auth'] = ['driver' => 'pgsql', 'server' => '127.0.0.1:'.($conn['port'] ?? 5432), 'username' => $conn['user'], 'password' => $pw, 'db' => $conn['database'] ?? ''];
    $_SERVER['REQUEST_METHOD'] = 'POST';
}
chdir('/usr/share/adminer');
require '/usr/share/adminer/adminer.php';
`
}

func dbAdminRouterPHP(tool, docRoot string) string {
	touch := `@touch(__DIR__.'/last_access');`
	signonBranch := `if (str_ends_with($path, 'signon.php') && is_file(__DIR__.'/signon.php')) {
    require __DIR__.'/signon.php';
    return true;
}`
	// The edge forwards `/dbadmin/<token>/…` unchanged, so the path is taken relative to the session prefix. Static files are
	// served here: `return false` would make the built-in server look for the prefixed path below the document root and miss,
	// and before this every stylesheet and script ran phpMyAdmin's index.php (host E2E 2026-12-03: blank page that loaded for minutes).
	tail := fmt.Sprintf(`$root = %q;
$prefix = '';
if (preg_match('#^/dbadmin/[A-Za-z0-9_-]{32,128}#', $path, $pm)) { $prefix = $pm[0]; }
$rel = substr($path, strlen($prefix));
if ($rel === '') { header('Location: '.$prefix.'/'.(isset($_SERVER['QUERY_STRING']) && $_SERVER['QUERY_STRING'] !== '' ? '?'.$_SERVER['QUERY_STRING'] : '')); return true; }
if (str_ends_with($rel, '/')) { $rel .= 'index.php'; }
// no realpath: Debian links phpMyAdmin's libraries to /usr/share/javascript and /usr/share/nodejs (allowed in open_basedir)
$file = $root.$rel;
if (str_contains($rel, '..') || str_contains($rel, "\0") || !is_file($file)) { http_response_code(404); return true; }
if (str_ends_with($file, '.php')) {
    if (is_file(__DIR__.'/config.user.inc.php')) { require __DIR__.'/config.user.inc.php'; }
    $_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = $prefix.substr($file, strlen($root));
    $_SERVER['SCRIPT_FILENAME'] = $file;
    chdir($root);
    require $file;
    return true;
}
$types = ['css' => 'text/css', 'js' => 'text/javascript', 'mjs' => 'text/javascript', 'json' => 'application/json', 'map' => 'application/json',
    'svg' => 'image/svg+xml', 'png' => 'image/png', 'gif' => 'image/gif', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'ico' => 'image/x-icon', 'webp' => 'image/webp',
    'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf', 'eot' => 'application/vnd.ms-fontobject', 'html' => 'text/html; charset=utf-8', 'txt' => 'text/plain; charset=utf-8'];
$ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
if (!isset($types[$ext])) { http_response_code(404); return true; }
header('Content-Type: '.$types[$ext]);
header('Content-Length: '.filesize($file));
header('Cache-Control: private, max-age=3600');
header('X-Content-Type-Options: nosniff');
readfile($file);
return true;
`, docRoot)
	if tool == "adminer" {
		signonBranch = `if (is_file(__DIR__.'/adminer-index.php')) {
    require __DIR__.'/adminer-index.php';
    return true;
}`
		tail = ""
	}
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
%s
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
%s
%s
`, touch, signonBranch, tail)
}

func dbAdminUnitFile(service, ip string, port int, tool, dir string) string {
	root := dbAdminDocRoot(tool)
	openBase := dir + ":" + root + ":/usr/share/php:/usr/share/javascript:/usr/share/nodejs:/etc/phpmyadmin:/tmp"
	if tool == "adminer" {
		openBase = dir + ":" + root + ":/usr/share/php:/tmp"
	}
	return fmt.Sprintf(`[Unit]
Description=OpenNexus database admin %s
After=network.target

[Service]
Type=simple
User=project
Group=project
WorkingDirectory=%s
ExecStart=/usr/bin/php -d disable_functions=exec,passthru,shell_exec,system,proc_open,popen -d open_basedir=%s -d session.save_path=%s -S %s:%d -t %s %s/router.php
Environment=NEXUS_DBADMIN_DIR=%s
# the built-in server answers one request at a time without workers; phpMyAdmin loads dozens of files and AJAX calls in parallel
Environment=PHP_CLI_SERVER_WORKERS=4
Restart=no

[Install]
WantedBy=multi-user.target
`, service, dir, openBase, dir, ip, port, root, dir, dir)
}

func (b *Backend) armDbAdminSessionTimers(cell, service string, ttl, idle int, stop func()) {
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
	poll := idle / 4
	if poll < 10 {
		poll = 10
	}
	if poll > 60 {
		poll = 60
	}
	lastAccess := dbAdminRoot + "/" + service + "/last_access"
	go func() {
		tick := time.Duration(poll) * time.Second
		idleDur := time.Duration(idle) * time.Second
		for {
			select {
			case <-ctx.Done():
				return
			case <-time.After(tick):
			}
			ts, err := b.dbAdminLastAccess(ctx, cell, lastAccess)
			if err != nil {
				continue
			}
			if time.Since(ts) >= idleDur {
				stop()
				return
			}
		}
	}()
}

func (b *Backend) dbAdminLastAccess(ctx context.Context, cell, path string) (time.Time, error) {
	res, err := b.exec(ctx, cell, []string{"/usr/bin/stat", "-c", "%Y", path}, execOpts{User: projectUID, Group: projectUID})
	if err != nil {
		return time.Time{}, err
	}
	if res.Code != 0 {
		return time.Time{}, fmt.Errorf("stat %s: exit %d", path, res.Code)
	}
	sec, err := strconv.ParseInt(strings.TrimSpace(string(res.Stdout)), 10, 64)
	if err != nil {
		return time.Time{}, err
	}
	return time.Unix(sec, 0), nil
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
	b.edgeSessionDelete(ctx, "dbadmin", cell, service)
	unit := dbAdminUnit(service)
	_, _ = b.exec(ctx, cell, []string{"/usr/bin/systemctl", "stop", unit}, execOpts{})
	_, _ = b.exec(ctx, cell, []string{"/usr/bin/systemctl", "disable", unit}, execOpts{})
	b.dbAdminDropSessionUser(ctx, cell, service)
	_, _ = b.exec(ctx, cell, []string{"/usr/bin/rm", "-rf", "--", dbAdminRoot + "/" + service}, execOpts{})
	_, _ = b.exec(ctx, cell, []string{"/usr/bin/rm", "-f", "--", "/etc/systemd/system/" + unit}, execOpts{})
	_, _ = b.run(ctx, cell, []string{"/usr/bin/systemctl", "daemon-reload"}, execOpts{})
	return nil
}

func (b *Backend) dbAdminDropSessionUser(ctx context.Context, cell, service string) {
	connPath := dbAdminRoot + "/" + service + "/conn.json"
	p := "/1.0/instances/" + url.PathEscape(cell) + "/files?path=" + url.QueryEscape(connPath)
	data, err := b.getRaw(ctx, p, 8192)
	if err != nil {
		return
	}
	var conn struct {
		Engine   string `json:"engine"`
		DropUser string `json:"dropUser"`
	}
	if json.Unmarshal(data, &conn) != nil || conn.DropUser == "" {
		return
	}
	bootstrap := dbBootstrapDir + "/dbadmin-drop-" + conn.DropUser + ".sql"
	var sql string
	switch conn.Engine {
	case "postgres":
		sql = fmt.Sprintf("DROP USER IF EXISTS %q;\n", conn.DropUser)
	case "mariadb", "mysql":
		sql = fmt.Sprintf("DROP USER IF EXISTS '%s'@'%%';\nFLUSH PRIVILEGES;\n", conn.DropUser)
	default:
		return
	}
	if err := b.putDbBootstrap(ctx, cell, bootstrap, []byte(sql), conn.Engine); err != nil {
		return
	}
	if conn.Engine == "postgres" {
		_, _ = b.run(ctx, cell, []string{"/usr/sbin/runuser", "-u", "postgres", "--", "/usr/bin/psql", "-v", "ON_ERROR_STOP=1", "-f", bootstrap}, execOpts{})
	} else {
		_, _ = b.run(ctx, cell, []string{"/usr/bin/mysql", "-e", "source " + bootstrap}, execOpts{})
	}
	_, _ = b.exec(ctx, cell, []string{"/usr/bin/rm", "-f", "--", bootstrap}, execOpts{})
}
