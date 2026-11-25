package incus

import (
	"crypto/sha256"
	"encoding/hex"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

func dbAdminStartArgs(cell, svc, token string) ops.DbAdminStartArgs {
	return ops.DbAdminStartArgs{
		Cell: cell, Service: svc, Tool: "phpmyadmin", SessionToken: token,
		TTLSeconds: 600, IdleSeconds: 120, CredentialRef: "cell-secret:" + svc + "/DB_PASSWORD",
	}
}

func dbAdminExecMock() func(argv []string) (int, string) {
	base := dbExecMock()
	return func(argv []string) (int, string) {
		if argv[0] == "/usr/bin/systemctl" && len(argv) >= 2 && argv[1] == "show" {
			return 0, "ActiveState=active\nNRestarts=0\nActiveEnterTimestamp=x\n"
		}
		return base(argv)
	}
}

func TestDbAdminStartRequiresDatabase(t *testing.T) {
	_, b, ctx := testBackend(t)
	cell := createRunningCell(t, b, ctx)
	_, err := b.DbAdminStart(ctx, ops.DbAdminStartArgs{
		Cell: cell, Service: "s-missing", Tool: "phpmyadmin",
		SessionToken: strings.Repeat("a", 43), TTLSeconds: 600, IdleSeconds: 120,
		CredentialRef: "cell-secret:s-missing/DB_PASSWORD",
	})
	if err == nil {
		t.Fatal("expected database.not_found")
	}
	if oe, ok := err.(*ops.Error); !ok || oe.Code != ops.CodeDatabaseNotFound {
		t.Fatalf("got %v", err)
	}
}

func TestDbAdminStartPhpMyAdmin(t *testing.T) {
	m, b, ctx := testBackend(t)
	cell := createRunningCell(t, b, ctx)
	m.exec = dbAdminExecMock()
	token := strings.Repeat("a", 43)
	created, err := b.DatabaseCreate(ctx, ops.DatabaseCreateArgs{
		Cell: cell, Service: svcDB, Engine: "mariadb", Version: "11", Database: "app",
	})
	if err != nil {
		t.Fatal(err)
	}
	res, err := b.DbAdminStart(ctx, dbAdminStartArgs(cell, svcDB, token))
	if err != nil {
		t.Fatal(err)
	}
	if res.ListenPort == 0 || res.StartedAt == "" {
		t.Fatalf("%+v", res)
	}
	sum := sha256.Sum256([]byte(token))
	wantHash := hex.EncodeToString(sum[:])
	prefix := cell + "\x00/var/lib/opennexus/dbadmin/" + svcDB + "/"
	// the signon reads the stored database password from the session directory (Host-E2E 2026-11-25)
	if got := strings.TrimSpace(string(m.files[prefix+"session-db.secret"])); got != created.Password {
		t.Errorf("session-db.secret: %q", got)
	}
	for k, v := range m.files {
		if !strings.HasPrefix(k, prefix) {
			continue
		}
		if strings.Contains(string(v), token) {
			t.Errorf("raw token in %s", k)
		}
		if strings.Contains(k, "token.sha256") && strings.TrimSpace(string(v)) != wantHash {
			t.Errorf("token hash file: got %q", v)
		}
	}
	if !m.saw("phpmyadmin") {
		t.Errorf("exec: %v", m.execLog())
	}
	unitKey := cell + "\x00/etc/systemd/system/opennexus-dbadmin-" + svcDB + ".service"
	unit := string(m.files[unitKey])
	if !strings.Contains(unit, "/usr/bin/php") || !strings.Contains(unit, "-S") || !strings.Contains(unit, "10.77.0.10") {
		t.Errorf("unit file: %q", unit)
	}
	if strings.Contains(strings.Join(m.execLog(), " "), token) {
		t.Error("token on command line")
	}
	// the signon session must be writable inside open_basedir, else phpMyAdmin never sees it and loops back to signon.php
	if !strings.Contains(unit, "-d session.save_path=/var/lib/opennexus/dbadmin/"+svcDB+" ") {
		t.Errorf("unit without session.save_path: %q", unit)
	}
	// Host-E2E 2026-11-25: phpMyAdmin ignored the signon config (it only came in through the router) and showed its login form
	if !strings.Contains(unit, "Environment=NEXUS_DBADMIN_DIR=/var/lib/opennexus/dbadmin/"+svcDB) {
		t.Errorf("unit without NEXUS_DBADMIN_DIR: %q", unit)
	}
	hook := string(m.files[cell+"\x00"+pmaConfHook])
	if !strings.Contains(hook, "NEXUS_DBADMIN_DIR") || !strings.Contains(hook, "config.user.inc.php") {
		t.Errorf("conf.d hook: %q", hook)
	}
}

func TestDbAdminStopIdempotent(t *testing.T) {
	m, b, ctx := testBackend(t)
	cell := createRunningCell(t, b, ctx)
	m.exec = dbAdminExecMock()
	token := strings.Repeat("b", 43)
	if _, err := b.DatabaseCreate(ctx, ops.DatabaseCreateArgs{
		Cell: cell, Service: svcDB, Engine: "mariadb", Version: "11", Database: "app",
	}); err != nil {
		t.Fatal(err)
	}
	if _, err := b.DbAdminStart(ctx, dbAdminStartArgs(cell, svcDB, token)); err != nil {
		t.Fatal(err)
	}
	if _, err := b.DbAdminStop(ctx, ops.ServiceRef{Cell: cell, Service: svcDB}); err != nil {
		t.Fatal(err)
	}
	if _, err := b.DbAdminStop(ctx, ops.ServiceRef{Cell: cell, Service: svcDB}); err != nil {
		t.Fatalf("second stop: %v", err)
	}
}

func TestDbAdminStartReplacesSession(t *testing.T) {
	m, b, ctx := testBackend(t)
	cell := createRunningCell(t, b, ctx)
	m.exec = dbAdminExecMock()
	if _, err := b.DatabaseCreate(ctx, ops.DatabaseCreateArgs{
		Cell: cell, Service: svcDB, Engine: "mariadb", Version: "11", Database: "app",
	}); err != nil {
		t.Fatal(err)
	}
	if _, err := b.DbAdminStart(ctx, dbAdminStartArgs(cell, svcDB, strings.Repeat("a", 43))); err != nil {
		t.Fatal(err)
	}
	before := len(m.execs)
	if _, err := b.DbAdminStart(ctx, dbAdminStartArgs(cell, svcDB, strings.Repeat("c", 43))); err != nil {
		t.Fatal(err)
	}
	if !m.saw("systemctl stop") || len(m.execs) <= before {
		t.Error("expected stop before second start")
	}
}

func TestDbAdminIdleWiring(t *testing.T) {
	m, b, ctx := testBackend(t)
	cell := createRunningCell(t, b, ctx)
	m.exec = dbAdminExecMock()
	if _, err := b.DatabaseCreate(ctx, ops.DatabaseCreateArgs{
		Cell: cell, Service: svcDB, Engine: "mariadb", Version: "11", Database: "app",
	}); err != nil {
		t.Fatal(err)
	}
	if _, err := b.DbAdminStart(ctx, dbAdminStartArgs(cell, svcDB, strings.Repeat("d", 43))); err != nil {
		t.Fatal(err)
	}
	prefix := cell + "\x00/var/lib/opennexus/dbadmin/" + svcDB + "/"
	router := string(m.files[prefix+"router.php"])
	if !strings.Contains(router, "last_access") {
		t.Error("router must touch last_access on each authorized request")
	}
	if _, ok := m.files[prefix+"last_access"]; !ok {
		t.Error("missing last_access on session start")
	}
	if !strings.Contains(string(m.files[prefix+"idle.json"]), `"idleSeconds":120`) {
		t.Errorf("idle.json: %q", m.files[prefix+"idle.json"])
	}
}

func TestDbAdminReadOnlyCreatesSelectUser(t *testing.T) {
	m, b, ctx := testBackend(t)
	cell := createRunningCell(t, b, ctx)
	m.exec = dbAdminExecMock()
	if _, err := b.DatabaseCreate(ctx, ops.DatabaseCreateArgs{
		Cell: cell, Service: svcDB, Engine: "mariadb", Version: "11", Database: "app",
	}); err != nil {
		t.Fatal(err)
	}
	args := dbAdminStartArgs(cell, svcDB, strings.Repeat("e", 43))
	args.ReadOnly = true
	if _, err := b.DbAdminStart(ctx, args); err != nil {
		t.Fatal(err)
	}
	if !m.saw("mysql") || !m.saw("mariadb-ro-") {
		t.Errorf("expected read-only user bootstrap, exec log: %v", m.execLog())
	}
	roSQL := ""
	for k, v := range m.files {
		if strings.Contains(k, "mariadb-ro-") && strings.HasSuffix(k, ".sql") {
			roSQL = string(v)
			break
		}
	}
	if !strings.Contains(roSQL, "GRANT SELECT") {
		t.Errorf("bootstrap SQL: %q", roSQL)
	}
	prefix := cell + "\x00/var/lib/opennexus/dbadmin/" + svcDB + "/"
	conn := string(m.files[prefix+"conn.json"])
	if !strings.Contains(conn, "_ro") || !strings.Contains(conn, "dropUser") {
		t.Errorf("conn.json: %q", conn)
	}
	if _, ok := m.files[prefix+"session-db.secret"]; !ok {
		t.Error("missing session-db.secret for read-only session")
	}
}

func TestDbAdminAdminerLoginPlugin(t *testing.T) {
	m, b, ctx := testBackend(t)
	cell := createRunningCell(t, b, ctx)
	m.exec = dbAdminExecMock()
	if _, err := b.DatabaseCreate(ctx, ops.DatabaseCreateArgs{
		Cell: cell, Service: svcDB, Engine: "postgres", Version: "16", Database: "app",
	}); err != nil {
		t.Fatal(err)
	}
	args := dbAdminStartArgs(cell, svcDB, strings.Repeat("f", 43))
	args.Tool = "adminer"
	if _, err := b.DbAdminStart(ctx, args); err != nil {
		t.Fatal(err)
	}
	if !m.saw("adminer") {
		t.Errorf("exec: %v", m.execLog())
	}
	prefix := cell + "\x00/var/lib/opennexus/dbadmin/" + svcDB + "/"
	login := string(m.files[prefix+"adminer-login.php"])
	if !strings.Contains(login, "AdminerNexusLogin") || !strings.Contains(login, "nexus_adminer_login") {
		t.Errorf("adminer-login.php: %q", login)
	}
	idx := string(m.files[prefix+"adminer-index.php"])
	if !strings.Contains(idx, "adminer_object") || !strings.Contains(idx, "/usr/share/adminer/adminer.php") {
		t.Errorf("adminer-index.php: %q", idx)
	}
	// Host-E2E 2026-11-25: Adminer 5 lives in the namespace Adminer (a plain `extends Adminer` was a fatal error: HTTP 500), and
	// the first request signs in with the stored password (POST auth)
	if !strings.Contains(login, "Adminer\\\\Adminer") || strings.Contains(login, "extends Adminer ") {
		t.Errorf("adminer-login.php must extend the namespaced class: %q", login)
	}
	if !strings.Contains(idx, "$_POST['auth']") || !strings.Contains(idx, "session-db.secret") {
		t.Errorf("adminer-index.php does not sign in: %q", idx)
	}
}
