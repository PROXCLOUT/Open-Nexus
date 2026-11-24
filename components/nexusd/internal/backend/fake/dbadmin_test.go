package fake

import (
	"strings"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

func dbadminArgs(token string) ops.DbAdminStartArgs {
	return ops.DbAdminStartArgs{Cell: cellA, Service: svcDB, Tool: "phpmyadmin", SessionToken: token, TTLSeconds: 600, IdleSeconds: 120, CredentialRef: "cell-secret:" + svcDB + "/DB_PASSWORD"}
}

func TestDbAdminSessionLifecycle(t *testing.T) {
	b := newBackend(t)
	if _, err := b.DbAdminStart(ctx, dbadminArgs(strings.Repeat("a", 43))); err == nil {
		t.Fatal("no database yet: must fail")
	}
	b.DatabaseCreate(ctx, ops.DatabaseCreateArgs{Cell: cellA, Service: svcDB, Engine: "mariadb", Version: "11", Database: "shop"})
	res, err := b.DbAdminStart(ctx, dbadminArgs(strings.Repeat("a", 43)))
	if err != nil || res.ListenPort == 0 || res.StartedAt == "" {
		t.Fatalf("%+v %v", res, err)
	}
	if tool, ok := b.DbAdminRunning(cellA, svcDB); !ok || tool != "phpmyadmin" {
		t.Fatal("session not running")
	}
	if got := b.dbadmin[cellA+"/"+svcDB].TokenHash; got == strings.Repeat("a", 43) || len(got) != 64 {
		t.Fatalf("only the hash may be kept, got %q", got)
	}
	// a new start replaces the old session
	a := dbadminArgs(strings.Repeat("b", 43))
	a.Tool = "adminer"
	b.DbAdminStart(ctx, a)
	if tool, _ := b.DbAdminRunning(cellA, svcDB); tool != "adminer" || len(b.dbadmin) != 1 {
		t.Fatal("replace failed")
	}
	// the session ends by itself after ttlSeconds
	now := time.Now()
	b.now = func() time.Time { return now.Add(11 * time.Minute) }
	if _, ok := b.DbAdminRunning(cellA, svcDB); ok {
		t.Fatal("session survived its ttl")
	}
	b.now = time.Now
	b.DbAdminStart(ctx, a)
	if _, err := b.DbAdminStop(ctx, ref(svcDB)); err != nil {
		t.Fatal(err)
	}
	if _, ok := b.DbAdminRunning(cellA, svcDB); ok {
		t.Fatal("stop did not end the session")
	}
	if _, err := b.DbAdminStop(ctx, ref(svcDB)); err != nil {
		t.Fatalf("stopping twice must be fine: %v", err)
	}
}
