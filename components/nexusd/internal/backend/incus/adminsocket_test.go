package incus

import (
	"context"
	"os"
	"testing"
)

// systemd empties nexusd's RuntimeDirectory on restart: the Caddy admin socket must come back by re-creating the
// proxy device (found on the first real host run, "edge Caddy admin API does not answer").
func TestAdminSocketIsRecreatedWhenMissing(t *testing.T) {
	m, b := newMock(t)
	ctx := context.Background()
	startCaddy(t, b, nil)
	if _, err := b.PlatformCellEnsure(ctx, edgeArgs); err != nil {
		t.Fatal(err)
	}
	os.Remove(b.AdminSocket)
	before := len(m.puts)
	if err := b.ensureAdminSocket(ctx); err != nil {
		t.Fatal(err)
	}
	if len(m.puts) != before+2 {
		t.Fatalf("expected the admin device to be removed and added again, puts %d -> %d", before, len(m.puts))
	}
	adm, _ := m.puts[len(m.puts)-1]["devices"].(map[string]any)["admin"].(map[string]any)
	if adm == nil || adm["listen"] != "unix:"+b.AdminSocket {
		t.Fatalf("admin device not restored: %v", adm)
	}
	if _, has := m.puts[len(m.puts)-2]["devices"].(map[string]any)["admin"]; has {
		t.Fatal("the first PUT must drop the stale device")
	}
	// socket present: nothing to do
	startCaddy(t, b, nil)
	before = len(m.puts)
	if err := b.ensureAdminSocket(ctx); err != nil || len(m.puts) != before {
		t.Fatalf("no change expected when the socket exists: %v, puts %d -> %d", err, before, len(m.puts))
	}
}
