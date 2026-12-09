package main

import (
	"bytes"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"testing"
)

func TestKeygenSignVerify(t *testing.T) {
	dir := t.TempDir()
	key, pub, msg, sig := filepath.Join(dir, "k.pem"), filepath.Join(dir, "p.pem"), filepath.Join(dir, "m"), filepath.Join(dir, "s")
	var out bytes.Buffer
	if err := run([]string{"keygen", key}, &out); err != nil {
		t.Fatal(err)
	}
	if fi, _ := os.Stat(key); fi.Mode().Perm() != 0o600 {
		t.Fatalf("key mode %v", fi.Mode())
	}
	if err := run([]string{"keygen", key}, &out); err == nil {
		t.Fatal("keygen overwrote a key")
	}
	os.WriteFile(pub, out.Bytes(), 0o644)
	os.WriteFile(msg, []byte("SHA256SUMS content\n"), 0o644)
	if err := run([]string{"sign", key, msg, sig}, &out); err != nil {
		t.Fatal(err)
	}
	if err := run([]string{"verify", pub, msg, sig}, &out); err != nil {
		t.Fatalf("verify: %v", err)
	}
	os.WriteFile(msg, []byte("SHA256SUMS changed\n"), 0o644)
	if err := run([]string{"verify", pub, msg, sig}, &out); err == nil {
		t.Fatal("changed file verified")
	}
	var b64 bytes.Buffer
	if err := run([]string{"pub-b64", key}, &b64); err != nil || !strings.HasPrefix(b64.String(), "MIIHsjALBglghkgBZQMEAxIDggehA") || len(strings.TrimSpace(b64.String())) != 2632 {
		t.Fatalf("pub-b64: %v %q", err, b64.String()[:40])
	}
	// openssl (>= 3.5) verifies what this tool signs: the host side of install.sh
	if _, err := exec.LookPath("openssl"); err == nil {
		os.WriteFile(msg, []byte("SHA256SUMS content\n"), 0o644)
		if o, err := exec.Command("openssl", "pkeyutl", "-verify", "-pubin", "-inkey", pub, "-rawin", "-in", msg, "-sigfile", sig).CombinedOutput(); err != nil && !strings.Contains(string(o), "unsupported") {
			t.Fatalf("openssl rejects: %s", o)
		}
	}
	if err := run([]string{"sign", key}, &out); err == nil {
		t.Fatal("usage error not reported")
	}
}
