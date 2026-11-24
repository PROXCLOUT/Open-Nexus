package fake

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

func TestStoreScriptRunFake(t *testing.T) {
	b, err := New(t.TempDir())
	if err != nil {
		t.Fatal(err)
	}
	ctx := context.Background()
	cell := "c-01h00000000000000000000001"
	if _, err := b.CellCreate(ctx, ops.CellCreateArgs{Name: cell, Isolation: "standard", Limits: ops.Limits{CPU: 1, MemoryMB: 256, DiskGB: 1}}); err != nil {
		t.Fatal(err)
	}
	run := func(script string) (ops.StoreScriptResult, error) {
		sum := sha256.Sum256([]byte(script))
		return b.StoreScriptRun(ctx, ops.StoreScriptRunArgs{FilesBase: ops.FilesBase{Cell: cell}, ItemID: "local.demo", Version: "1.0.0", Phase: "install",
			Script: script, ScriptSha256: hex.EncodeToString(sum[:]), Env: map[string]string{"PW": "topsecret", "NAME": "x"}, SecretKeys: []string{"PW"}, TimeoutSeconds: 30})
	}
	r, err := run("echo ok\n")
	if err != nil || r.ExitCode != 0 || strings.Contains(r.Stdout, "topsecret") || !strings.Contains(r.Stdout, "PW=***") || !strings.Contains(r.Stdout, "NAME=x") {
		t.Fatalf("%+v %v", r, err)
	}
	if r, _ = run("echo no\nexit 1\n"); r.ExitCode != 1 || r.Stderr == "" {
		t.Fatalf("exit 1 must fail: %+v", r)
	}
	runs := b.ScriptRuns()
	if len(runs) != 2 || runs[0].Path != "/opt/opennexus/store/local.demo/1.0.0/install.sh" || strings.Join(runs[0].EnvNames, ",") != "NAME,PW" {
		t.Fatalf("%+v", runs)
	}
	if _, err := b.StoreScriptRun(ctx, ops.StoreScriptRunArgs{FilesBase: ops.FilesBase{Cell: "c-01h00000000000000000000009"}}); err == nil {
		t.Fatal("unknown cell must fail")
	}
}
