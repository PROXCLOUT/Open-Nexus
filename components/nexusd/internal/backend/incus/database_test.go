package incus

import (
	"context"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

const svcDB = "s-db01h000000000000000000001"

func testBackend(t *testing.T) (*mockIncus, *Backend, context.Context) {
	t.Helper()
	m, b := newMock(t)
	return m, b, context.Background()
}

func createRunningCell(t *testing.T, b *Backend, ctx context.Context) string {
	t.Helper()
	createCell(t, b, cellA)
	return cellA
}

func dbExecMock() func(argv []string) (int, string) {
	return func(argv []string) (int, string) {
		switch {
		case argv[0] == "/usr/bin/test" && len(argv) >= 2 && argv[1] == "-f":
			return 1, ""
		case argv[0] == "/usr/bin/test":
			return 0, ""
		case argv[0] == "/usr/bin/getent" && len(argv) >= 3 && argv[2] == "project":
			return 0, ""
		case argv[0] == "/usr/bin/systemctl":
			return 0, ""
		}
		return 0, ""
	}
}

func TestDatabaseCreateMariaDB(t *testing.T) {
	m, b, ctx := testBackend(t)
	cell := createRunningCell(t, b, ctx)
	m.exec = dbExecMock()
	res, err := b.DatabaseCreate(ctx, ops.DatabaseCreateArgs{
		Cell: cell, Service: svcDB, Engine: "mariadb", Version: "11", Database: "app",
	})
	if err != nil {
		t.Fatal(err)
	}
	if res.Host != svcDB || res.Port != 3306 || res.Password == "" || res.Database != "app" || res.Username != "app" {
		t.Fatalf("got %+v", res)
	}
	if _, err := b.DatabaseCreate(ctx, ops.DatabaseCreateArgs{
		Cell: cell, Service: svcDB, Engine: "mariadb", Version: "11", Database: "app",
	}); err == nil {
		t.Fatal("expected database.exists")
	} else if oe, ok := err.(*ops.Error); !ok || oe.Code != ops.CodeDatabaseExists {
		t.Fatalf("got %v", err)
	}
	raw := m.instances[cell]["config"].(map[string]string)[svcKey(svcDB)]
	if strings.Contains(raw, res.Password) {
		t.Error("password stored in meta")
	}
	if strings.Contains(strings.Join(m.execLog(), " "), res.Password) {
		t.Error("password on command line")
	}
	if !m.saw("mariadb-server") || !m.saw("systemctl restart mariadb.service") {
		t.Errorf("exec: %v", m.execLog())
	}
}

func TestDatabaseRotateAndDeleteMariaDB(t *testing.T) {
	m, b, ctx := testBackend(t)
	cell := createRunningCell(t, b, ctx)
	m.exec = dbExecMock()
	res, err := b.DatabaseCreate(ctx, ops.DatabaseCreateArgs{
		Cell: cell, Service: svcDB, Engine: "mariadb", Version: "11", Database: "app",
	})
	if err != nil {
		t.Fatal(err)
	}
	rot, err := b.DatabaseRotatePassword(ctx, ops.ServiceRef{Cell: cell, Service: svcDB})
	if err != nil || rot.Password == "" || rot.Password == res.Password || rot.RotatedAt == "" {
		t.Fatalf("%+v %v", rot, err)
	}
	if strings.Contains(strings.Join(m.execLog(), " "), rot.Password) {
		t.Error("rotated password on command line")
	}
	if _, err := b.DatabaseDelete(ctx, ops.ServiceRef{Cell: cell, Service: svcDB}); err != nil {
		t.Fatal(err)
	}
	if cfg := m.instances[cell]["config"].(map[string]string)[svcKey(svcDB)]; cfg != "" {
		t.Fatalf("meta not cleared: %q", cfg)
	}
	if !m.saw("systemctl disable --now mariadb.service") || !m.saw("rm -rf") {
		t.Errorf("delete exec: %v", m.execLog())
	}
}

func TestDatabaseCreateRejectsUnknownEngine(t *testing.T) {
	m, b, ctx := testBackend(t)
	cell := createRunningCell(t, b, ctx)
	m.exec = dbExecMock()
	_, err := b.DatabaseCreate(ctx, ops.DatabaseCreateArgs{
		Cell: cell, Service: svcDB, Engine: "sqlite", Version: "11", Database: "app",
	})
	if err == nil {
		t.Fatal("expected error")
	}
	if oe, ok := err.(*ops.Error); !ok || oe.Code != ops.CodeOpInvalid {
		t.Fatalf("got %v", err)
	}
	if m.saw("mariadb-server") || m.saw("postgresql") {
		t.Error("must not install packages for unknown engine")
	}
}

func TestDatabaseCreatePostgres(t *testing.T) {
	m, b, ctx := testBackend(t)
	cell := createRunningCell(t, b, ctx)
	m.exec = dbExecMock()
	res, err := b.DatabaseCreate(ctx, ops.DatabaseCreateArgs{
		Cell: cell, Service: svcDB, Engine: "postgres", Version: "16", Database: "app",
	})
	if err != nil {
		t.Fatal(err)
	}
	if res.Host != svcDB || res.Port != 5432 || res.Password == "" || res.Database != "app" || res.Username != "app" {
		t.Fatalf("got %+v", res)
	}
	if _, err := b.DatabaseCreate(ctx, ops.DatabaseCreateArgs{
		Cell: cell, Service: svcDB, Engine: "postgres", Version: "16", Database: "app",
	}); err == nil {
		t.Fatal("expected database.exists")
	} else if oe, ok := err.(*ops.Error); !ok || oe.Code != ops.CodeDatabaseExists {
		t.Fatalf("got %v", err)
	}
	raw := m.instances[cell]["config"].(map[string]string)[svcKey(svcDB)]
	if strings.Contains(raw, res.Password) {
		t.Error("password stored in meta")
	}
	if strings.Contains(strings.Join(m.execLog(), " "), res.Password) {
		t.Error("password on command line")
	}
	if !m.saw("postgresql") || !m.saw("systemctl restart postgresql.service") || !m.saw("runuser") || !m.saw("/usr/bin/psql") {
		t.Errorf("exec: %v", m.execLog())
	}
}

func TestDatabaseRotateAndDeletePostgres(t *testing.T) {
	m, b, ctx := testBackend(t)
	cell := createRunningCell(t, b, ctx)
	m.exec = dbExecMock()
	res, err := b.DatabaseCreate(ctx, ops.DatabaseCreateArgs{
		Cell: cell, Service: svcDB, Engine: "postgres", Version: "16", Database: "app",
	})
	if err != nil {
		t.Fatal(err)
	}
	rot, err := b.DatabaseRotatePassword(ctx, ops.ServiceRef{Cell: cell, Service: svcDB})
	if err != nil || rot.Password == "" || rot.Password == res.Password || rot.RotatedAt == "" {
		t.Fatalf("%+v %v", rot, err)
	}
	if strings.Contains(strings.Join(m.execLog(), " "), rot.Password) {
		t.Error("rotated password on command line")
	}
	if _, err := b.DatabaseDelete(ctx, ops.ServiceRef{Cell: cell, Service: svcDB}); err != nil {
		t.Fatal(err)
	}
	if cfg := m.instances[cell]["config"].(map[string]string)[svcKey(svcDB)]; cfg != "" {
		t.Fatalf("meta not cleared: %q", cfg)
	}
	if !m.saw("systemctl disable --now postgresql.service") || !m.saw("rm -rf") {
		t.Errorf("delete exec: %v", m.execLog())
	}
}

// Real Incus: a file push into /run/opennexus fails with 404 while the directory is missing (Host-E2E 2026-11-25).
func TestDatabaseBootstrapCreatesRunDir(t *testing.T) {
	m, b, ctx := testBackend(t)
	cell := createRunningCell(t, b, ctx)
	m.exec = dbExecMock()
	m.strictDirs = map[string]bool{}
	for _, eng := range []string{"mariadb", "postgres"} {
		svc := svcDB
		if eng == "postgres" {
			svc = "s-db02h000000000000000000002"
		}
		if _, err := b.DatabaseCreate(ctx, ops.DatabaseCreateArgs{Cell: cell, Service: svc, Engine: eng, Version: "16", Database: "app"}); err != nil {
			t.Fatalf("%s: %v", eng, err)
		}
	}
}

// Debian ships runuser in /usr/sbin and psql runs as the postgres user, which must be able to read the script (Host-E2E 2026-11-25).
func TestDatabasePostgresBootstrapUsesRunuserAndOwnsScript(t *testing.T) {
	m, b, ctx := testBackend(t)
	cell := createRunningCell(t, b, ctx)
	m.exec = dbExecMock()
	if _, err := b.DatabaseCreate(ctx, ops.DatabaseCreateArgs{Cell: cell, Service: svcDB, Engine: "postgres", Version: "16", Database: "app"}); err != nil {
		t.Fatal(err)
	}
	var runuser, chown bool
	for _, e := range m.execs {
		runuser = runuser || e[1] == "/usr/sbin/runuser"
		chown = chown || (e[1] == "/usr/bin/chown" && e[2] == "postgres:postgres")
		if e[1] == "/usr/bin/runuser" {
			t.Fatal("runuser lives in /usr/sbin on Debian")
		}
	}
	if !runuser || !chown {
		t.Fatalf("runuser=%v chown=%v", runuser, chown)
	}
}
