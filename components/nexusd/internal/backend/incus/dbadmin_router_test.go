package incus

import (
	"os"
	"path/filepath"
	"testing"
)

// dbAdminRouterGolden is the generated phpMyAdmin router with the document root `__PMA_ROOT__`. The control plane runs it in the
// real PHP built-in server (tests/Nexusd/DbAdminRouterTest.php; nexusd itself never starts a process, see internal/nosh).
// Regenerate after a change: UPDATE_GOLDEN=1 go test ./internal/backend/incus/ -run DbAdminRouterGolden
var dbAdminRouterGolden = filepath.Join("..", "..", "..", "testdata", "dbadmin-router.php")

func TestDbAdminRouterGoldenIsCurrent(t *testing.T) {
	got := dbAdminRouterPHP("phpmyadmin", "__PMA_ROOT__")
	if os.Getenv("UPDATE_GOLDEN") == "1" {
		if err := os.WriteFile(dbAdminRouterGolden, []byte(got), 0o644); err != nil {
			t.Fatal(err)
		}
	}
	want, err := os.ReadFile(dbAdminRouterGolden)
	if err != nil || string(want) != got {
		t.Fatalf("%s is out of date: UPDATE_GOLDEN=1 go test ./internal/backend/incus/ -run DbAdminRouterGolden", dbAdminRouterGolden)
	}
}
