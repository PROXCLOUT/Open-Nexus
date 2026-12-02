package incus

import (
	"context"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// A clone without data drops the database services of the copy. The copy has just booted: mysql ran before mariadb
// listened ("ERROR 2002 Can't connect to local server through socket") on the real host. The drop now waits for the engine.
func TestCellCloneWaitsForTheDatabaseEngine(t *testing.T) {
	for _, engine := range []string{"mariadb", "postgres"} {
		t.Run(engine, func(t *testing.T) {
			m, b, snap := exportFixture(t)
			src := m.instances[cellA]["config"].(map[string]string)
			src[svcKey("s-db")] = mustJSON(dbMeta{Kind: "database", Engine: engine, Database: "d", Username: "u", Units: []string{engine + ".service"}, DataDir: "/var/lib/nexus-db/s-db"})
			pings := 0
			ready := false
			m.exec = func(argv []string) (int, string) {
				switch {
				case argv[0] == "/usr/bin/mysqladmin" || argv[0] == "/usr/bin/pg_isready":
					if pings++; pings >= 4 {
						ready = true
						return 0, ""
					}
					return 1, ""
				case argv[0] == "/usr/bin/mysql" || argv[0] == "/usr/sbin/runuser":
					if !ready {
						return 1, "ERROR 2002 (HY000): Can't connect to local server through socket '/run/mysqld/mysqld.sock' (2)"
					}
				}
				return 0, ""
			}
			if _, err := b.CellClone(context.Background(), ops.CellCloneArgs{Name: cellB, Label: "Staging", From: struct {
				Cell       string `json:"cell"`
				SnapshotID string `json:"snapshotId"`
			}{cellA, snap.ID}}); err != nil {
				t.Fatalf("the drop must wait for the engine: %v", err)
			}
			if pings != 4 {
				t.Fatalf("polled %d times", pings)
			}
			if m.instances[cellB]["config"].(map[string]string)[svcKey("s-db")] != "" {
				t.Fatal("database service must be dropped")
			}
		})
	}
}
