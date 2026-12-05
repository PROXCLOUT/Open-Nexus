package incus

import (
	"context"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

func coolFile(b *Backend) string { return filepath.Join(b.NodeDir, ipCooldownFile) }

// BC-26a: the mark of a released address is on disk BEFORE the instance is deleted.
func TestCooldownIsWrittenBeforeTheDelete(t *testing.T) {
	m, b, _ := ociEnv(t)
	deployOK(t, b, imgDeploy())
	name, cfg := onlyService(t, m)
	ip := cfg[keyIP]
	var atDelete string
	m.onDelete = func(n string) {
		if n == name {
			data, _ := os.ReadFile(coolFile(b))
			atDelete = string(data)
		}
	}
	if _, err := b.WorkloadDelete(context.Background(), ops.WorkloadDeleteArgs{Cell: cellA, Service: svcImg}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(atDelete, ip) {
		t.Errorf("at the delete the mark was not on disk: %q", atDelete)
	}
}

// BC-26b: a mark that cannot be written fails the operation and nothing is deleted.
func TestCooldownWriteErrorFailsTheOperation(t *testing.T) {
	m, b, _ := ociEnv(t)
	deployOK(t, b, imgDeploy())
	name, _ := onlyService(t, m)
	if err := os.Mkdir(coolFile(b), 0o700); err != nil { // a directory where the file belongs: the rename cannot succeed
		t.Fatal(err)
	}
	if _, err := b.WorkloadDelete(context.Background(), ops.WorkloadDeleteArgs{Cell: cellA, Service: svcImg}); err == nil {
		t.Fatal("the delete must fail when the address mark cannot be written")
	}
	if _, ok := m.instances[name]; !ok {
		t.Error("the instance must still exist")
	}
}

// BC-26c: "null" and garbage in the file are no panic and no lost marks from then on.
func TestCooldownFileNullAndGarbage(t *testing.T) {
	for _, content := range []string{"null", "{garbage", "[]"} {
		m, b, _ := ociEnv(t)
		deployOK(t, b, imgDeploy())
		_, cfg := onlyService(t, m)
		if err := os.WriteFile(coolFile(b), []byte(content), 0o600); err != nil {
			t.Fatal(err)
		}
		if _, err := b.WorkloadDelete(context.Background(), ops.WorkloadDeleteArgs{Cell: cellA, Service: svcImg}); err != nil {
			t.Fatalf("%q: %v", content, err)
		}
		if !b.coolingIPs()[cfg[keyIP]] {
			t.Errorf("%q: the address must be cooling", content)
		}
		b2 := &Backend{NodeDir: b.NodeDir} // a restart: the mark comes from the file
		if !b2.coolingIPs()[cfg[keyIP]] {
			t.Errorf("%q: the mark did not survive a restart", content)
		}
	}
}

// BC-26e: the address of a purged cell rests too.
func TestPurgedCellAddressRests(t *testing.T) {
	m, b, _ := ociEnv(t)
	ctx := context.Background()
	ip := m.instances[cellA]["config"].(map[string]string)[keyIP]
	if _, err := b.CellDelete(ctx, ops.CellRef{Name: cellA}); err != nil {
		t.Fatal(err)
	}
	m.instances[cellA]["config"].(map[string]string)[keyPurge] = time.Now().Add(-time.Hour).UTC().Format(time.RFC3339)
	if _, err := b.CellPurge(ctx, ops.CellRef{Name: cellA}); err != nil {
		t.Fatal(err)
	}
	createCell(t, b, cellB)
	if got := m.instances[cellB]["config"].(map[string]string)[keyIP]; got == ip {
		t.Errorf("the address of the purged cell was handed out again at once: %s", got)
	}
}
