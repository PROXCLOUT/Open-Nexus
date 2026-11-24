package incus

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

func storeArgs(phase, script string) ops.StoreScriptRunArgs {
	sum := sha256.Sum256([]byte(script))
	return ops.StoreScriptRunArgs{
		FilesBase: ops.FilesBase{Cell: cellA}, ItemID: "local.demo", Version: "1.0.0", Phase: phase, Script: script,
		ScriptSha256: hex.EncodeToString(sum[:]), Env: map[string]string{"TOKEN": "hunter2-secret"}, SecretKeys: []string{"TOKEN"}, TimeoutSeconds: 90,
	}
}

// Not run against a real Incus; the mock only proves the shape of the calls: fixed argv, project uid, script root-owned 0755.
func TestStoreScriptRunShape(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	m.exec = func(argv []string) (int, string) {
		switch argv[0] {
		case "/usr/bin/timeout":
			return 3, "token is hunter2-secret\n"
		}
		return 0, ""
	}
	r, err := b.StoreScriptRun(context.Background(), storeArgs("install", "echo $TOKEN\n"))
	if err != nil {
		t.Fatal(err)
	}
	if r.ExitCode != 3 || strings.Contains(r.Stdout, "hunter2-secret") || !strings.Contains(r.Stdout, "***") {
		t.Fatalf("redaction / exit code: %+v", r)
	}
	path := "/opt/opennexus/store/local.demo/1.0.0/install.sh"
	if string(m.files[cellA+"\x00"+path]) != "echo $TOKEN\n" || m.fileHdr[cellA+"\x00"+path].Get("X-Incus-mode") != "0755" || m.fileHdr[cellA+"\x00"+path].Get("X-Incus-uid") != "0" {
		t.Fatalf("script not written root-owned 0755: %v", m.fileHdr)
	}
	var last []string
	var lastOpts map[string]any
	for i, e := range m.execs {
		if e[1] == "/usr/bin/timeout" {
			last, lastOpts = e[1:], m.execOpts[i]
		}
	}
	want := []string{"/usr/bin/timeout", "-k", "10", "90", "/bin/sh", "-eu", path}
	if strings.Join(last, "\x00") != strings.Join(want, "\x00") {
		t.Fatalf("argv %v", last)
	}
	if int(lastOpts["user"].(float64)) != projectUID || projectUID == 0 || lastOpts["environment"].(map[string]any)["TOKEN"] != "hunter2-secret" {
		t.Fatalf("must run as the project user with the env: %v", lastOpts)
	}
}
