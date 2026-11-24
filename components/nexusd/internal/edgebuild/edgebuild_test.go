package edgebuild

import (
	"crypto/ed25519"
	"crypto/rand"
	"crypto/sha256"
	"crypto/x509"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"encoding/pem"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

const buildDir = "../../../edge-caddy"

// The pinned versions file is valid and its source hashes are those of the files next to it (build.sh check does the same in shell).
func TestPinsFileIsValidAndMatchesTheSources(t *testing.T) {
	p, err := LoadPins(filepath.Join(buildDir, "pins.json"))
	if err != nil {
		t.Fatal(err)
	}
	for name, want := range p.Sources {
		raw, err := os.ReadFile(filepath.Join(buildDir, name))
		if err != nil {
			t.Fatal(err)
		}
		sum := sha256.Sum256(raw)
		if hex.EncodeToString(sum[:]) != want {
			t.Errorf("%s changed: pins.json has %s, the file hashes to %x", name, want, sum)
		}
	}
	mod, _ := os.ReadFile(filepath.Join(buildDir, "go.mod"))
	for _, m := range append(mapVals(p.Modules), mapVals(p.Embedded)...) {
		if !strings.Contains(string(mod), m.Path+" "+m.Version) {
			t.Errorf("go.mod does not require %s %s", m.Path, m.Version)
		}
	}
	sum, _ := os.ReadFile(filepath.Join(buildDir, "go.sum"))
	for _, m := range mapVals(p.Modules) {
		if !strings.Contains(string(sum), m.Path+" "+m.Version+" h1:") {
			t.Errorf("go.sum has no hash for %s %s", m.Path, m.Version)
		}
	}
}

func mapVals(m map[string]Module) []Module {
	out := []Module{}
	for _, v := range m {
		out = append(out, v)
	}
	return out
}

func TestPinsRefusesLooseInput(t *testing.T) {
	good, _ := os.ReadFile(filepath.Join(buildDir, "pins.json"))
	for name, edit := range map[string]func(map[string]any){
		"floating version": func(m map[string]any) {
			m["modules"].(map[string]any)["waf"].(map[string]any)["version"] = "latest"
		},
		"extra module": func(m map[string]any) {
			m["modules"].(map[string]any)["extra"] = map[string]any{"path": "example.com/x", "version": "v1.0.0"}
		},
		"no checksum database": func(m map[string]any) { m["toolchain"].(map[string]any)["gosumdb"] = "off" },
		"http proxy":           func(m map[string]any) { m["toolchain"].(map[string]any)["goproxy"] = "http://proxy.example" },
		"cgo":                  func(m map[string]any) { m["toolchain"].(map[string]any)["cgo"] = true },
		"missing hash":         func(m map[string]any) { m["sources"].(map[string]any)["go.sum"] = "abc" },
		"no waf module":        func(m map[string]any) { m["requiredModules"] = []string{"tls.issuance.acme"} },
		"unknown field":        func(m map[string]any) { m["surprise"] = 1 },
	} {
		var m map[string]any
		_ = json.Unmarshal(good, &m)
		edit(m)
		raw, _ := json.Marshal(m)
		if _, err := ParsePins(raw); err == nil {
			t.Errorf("%s: accepted", name)
		}
	}
}

func FuzzParsePins(f *testing.F) {
	good, _ := os.ReadFile(filepath.Join(buildDir, "pins.json"))
	f.Add(good)
	f.Add([]byte(`{}`))
	f.Add([]byte(`{"schema":1,"modules":null}`))
	f.Fuzz(func(t *testing.T, b []byte) { _, _ = ParsePins(b) })
}

func TestEntryIsVerifiedBeforeTheBinaryIsTrusted(t *testing.T) {
	dir := t.TempDir()
	bin := filepath.Join(dir, "caddy")
	if err := os.WriteFile(bin, []byte("not really caddy"), 0o755); err != nil {
		t.Fatal(err)
	}
	sum, size, _ := FileSHA256(bin)
	e := Entry{Schema: 1, Kind: "platform-binary", Name: "opennexus-edge-caddy", Role: "edge", InstallPath: "/usr/local/bin/caddy", GOOS: "linux", GOARCH: "amd64",
		SHA256: sum, Size: size, Caddy: "v2.11.9", WAF: "v2.6.2", DNSCloudflare: "v0.2.4", Coraza: "v3.8.1", CRS: "4.25.0", Toolchain: "1.27.4"}
	raw, _ := json.Marshal(e)
	pub, priv, _ := ed25519.GenerateKey(rand.Reader)
	der, _ := x509.MarshalPKIXPublicKey(pub)
	keyFile := filepath.Join(dir, "pub.pem")
	_ = os.WriteFile(keyFile, pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: der}), 0o644)
	entry := filepath.Join(dir, "caddy.entry.json")
	_ = os.WriteFile(entry, raw, 0o644)
	_ = os.WriteFile(entry+".sig", []byte(base64.StdEncoding.EncodeToString(ed25519.Sign(priv, raw))+"\n"), 0o644)

	got, err := LoadEntry(entry, keyFile)
	if err != nil {
		t.Fatal(err)
	}
	if err := got.VerifyBinary(bin); err != nil {
		t.Fatal(err)
	}
	if got.CoreVersion() != "coraza 3.8.1, crs 4.25.0" {
		t.Errorf("core version %q", got.CoreVersion())
	}
	// a swapped binary
	_ = os.WriteFile(bin, []byte("another binary"), 0o755)
	if err := got.VerifyBinary(bin); err == nil {
		t.Error("a changed binary passed")
	}
	// a changed entry
	_ = os.WriteFile(entry, []byte(strings.Replace(string(raw), "v2.11.9", "v2.11.8", 1)), 0o644)
	if _, err := LoadEntry(entry, keyFile); err == nil {
		t.Error("an entry that does not match its signature passed")
	}
	// a missing signature
	_ = os.Remove(entry + ".sig")
	if _, err := LoadEntry(entry, keyFile); err == nil {
		t.Error("an unsigned entry passed")
	}
}
