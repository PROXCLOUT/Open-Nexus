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
	if _, err := b.DatabaseCreate(ctx, ops.DatabaseCreateArgs{
		Cell: cell, Service: svcDB, Engine: "mariadb", Version: "11", Database: "app",
	}); err != nil {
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