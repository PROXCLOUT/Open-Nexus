package fake

import (
	"context"
	"crypto/ed25519"
	"crypto/rand"
	"crypto/x509"
	"encoding/json"
	"encoding/pem"
	"os"
	"path/filepath"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/node"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// MN-15: a worker has transport.hybrid_only and a keys.pinned that includes the relay keys; a standalone node has neither change.
func TestWorkerBaselineChecks(t *testing.T) {
	dir := t.TempDir()
	b, err := New(dir)
	if err != nil {
		t.Fatal(err)
	}
	ctx := context.Background()
	if r, _ := b.NodeBaseline(ctx, ops.NoArgs{}); !r.OK || len(r.Checks) != len(ops.BaselineIDs) {
		t.Fatalf("standalone: %+v", r)
	}
	b.Mode = "worker"
	r, _ := b.NodeBaseline(ctx, ops.NoArgs{})
	if r.OK {
		t.Fatalf("a worker that never joined must be red: %+v", r)
	}
	pub, _, _ := ed25519.GenerateKey(rand.Reader)
	der, _ := x509.MarshalPKIXPublicKey(pub)
	j, _ := json.Marshal(node.Joined{NodeID: "node_x", Name: "w", Roles: []string{"web"}, Address: "203.0.113.7:7701"})
	os.WriteFile(filepath.Join(dir, node.JoinedFile), j, 0o640)
	os.WriteFile(filepath.Join(dir, node.PeerTLSFile), pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: der}), 0o644)
	r, _ = b.NodeBaseline(ctx, ops.NoArgs{})
	if !r.OK || len(r.Checks) != len(ops.BaselineIDs)+len(ops.BaselineWorkerIDs) || r.Checks[len(r.Checks)-1].ID != "transport.hybrid_only" {
		t.Fatalf("%+v", r)
	}
	b.BaselineFail = map[string]string{"transport.hybrid_only": "listener is not hybrid only"}
	if r, _ = b.NodeBaseline(ctx, ops.NoArgs{}); r.OK {
		t.Fatal("a red transport check must make the baseline red")
	}
	b.BaselineFail = nil
	os.WriteFile(filepath.Join(dir, node.PeerTLSFile), []byte("junk"), 0o644)
	r, _ = b.NodeBaseline(ctx, ops.NoArgs{})
	red := map[string]bool{}
	for _, c := range r.Checks {
		red[c.ID] = !c.OK
	}
	if r.OK || !red["keys.pinned"] || !red["transport.hybrid_only"] {
		t.Fatalf("a damaged pin file: %+v", r)
	}
}
