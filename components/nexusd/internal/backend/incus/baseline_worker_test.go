package incus

import (
	"crypto/ed25519"
	"crypto/rand"
	"crypto/x509"
	"encoding/json"
	"encoding/pem"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/node"
)

// workerBaseline is a sound worker: joined, with a pinned relay key and a trusted key file.
func workerBaseline(t *testing.T) (*Backend, func(string)) {
	t.Helper()
	_, b, f := baselineBackend(t)
	dir := t.TempDir()
	pub, _, _ := ed25519.GenerateKey(rand.Reader)
	der, _ := x509.MarshalPKIXPublicKey(pub)
	key := pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: der})
	j, _ := json.Marshal(node.Joined{NodeID: "node_x", Name: "w", Roles: []string{"web"}, Address: "203.0.113.7:7701"})
	os.WriteFile(filepath.Join(dir, node.JoinedFile), j, 0o640)
	os.WriteFile(filepath.Join(dir, node.PeerTLSFile), key, 0o644)
	os.WriteFile(filepath.Join(dir, "trusted-keys.pem"), key, 0o644)
	b.Mode, b.NodeDir, b.TrustedKeysPath = "worker", dir, filepath.Join(dir, "trusted-keys.pem")
	b.Listen = []string{"unix:/run/nexusd/nexusd.sock", "203.0.113.7:7701"}
	return b, func(rules string) { f.Out["/usr/sbin/nft list ruleset"] = rules }
}

func TestWorkerBaselineIsGreenOnASoundWorker(t *testing.T) {
	b, _ := workerBaseline(t)
	c := checks(t, b)
	for _, id := range []string{checkTransport, checkKeys, checkManagement} {
		if x, ok := c[id]; !ok || !x.OK {
			t.Errorf("%s: %+v", id, x)
		}
	}
	if len(c) != 8 {
		t.Errorf("a worker has the six checks plus transport.hybrid_only and keys.pinned: %v", c)
	}
}

func TestWorkerBaselineManagementIsolated(t *testing.T) {
	for name, listen := range map[string][]string{
		"wildcard":         {"0.0.0.0:7701"},
		"wildcard v6":      {"[::]:7701"},
		"cell bridge":      {"10.77.0.1:7701"},
		"another port":     {"203.0.113.7:7710"},
		"a name":           {"worker.example.org:7701"},
		"two public ports": {"203.0.113.7:7701", "203.0.113.7:7702"},
		"plaintext on :80": {"203.0.113.7:80"},
	} {
		t.Run(name, func(t *testing.T) {
			b, _ := workerBaseline(t)
			b.Listen = listen
			if c := checks(t, b)[checkManagement]; c.OK {
				t.Errorf("accepted: %+v", c)
			}
		})
	}
	// the firewall: 7701 open for everybody is red, open for the main server only is green
	b, rules := workerBaseline(t)
	rules(strings.Replace(goodHost, "policy drop;", "policy drop;\n\t\ttcp dport 7701 accept", 1))
	if c := checks(t, b)[checkManagement]; c.OK || !strings.Contains(c.Detail, "everybody") {
		t.Errorf("7701 open to everybody: %+v", c)
	}
	rules(strings.Replace(goodHost, "policy drop;", "policy drop;\n\t\tiifname != \"nexusbr0\" ip saddr { 198.51.100.1 } tcp dport 7701 accept", 1))
	if c := checks(t, b)[checkManagement]; !c.OK {
		t.Errorf("7701 for the main server only: %+v", c)
	}
	// a standalone node never listens on a public address, not even on 7701
	b.Mode = "standalone"
	if c := checks(t, b)[checkManagement]; c.OK {
		t.Errorf("standalone with a public listener: %+v", c)
	}
	if _, ok := checks(t, b)[checkTransport]; ok {
		t.Error("transport.hybrid_only is a worker check")
	}
}

func TestWorkerBaselineKeysAndTransportFailClosed(t *testing.T) {
	for name, content := range map[string]string{"damaged": "junk", "empty": "", "two keys, one damaged": "-----BEGIN PUBLIC KEY-----\nAAAA\n-----END PUBLIC KEY-----\n"} {
		t.Run(name, func(t *testing.T) {
			b, _ := workerBaseline(t)
			os.WriteFile(filepath.Join(b.NodeDir, node.PeerTLSFile), []byte(content), 0o644)
			c := checks(t, b)
			if c[checkKeys].OK || c[checkTransport].OK {
				t.Errorf("accepted: %+v %+v", c[checkKeys], c[checkTransport])
			}
		})
	}
	b, _ := workerBaseline(t)
	os.Remove(filepath.Join(b.NodeDir, node.PeerTLSFile))
	if c := checks(t, b); c[checkKeys].OK || c[checkTransport].OK {
		t.Error("a missing pin file must be red")
	}
	b, _ = workerBaseline(t)
	os.WriteFile(b.TrustedKeysPath, []byte("junk"), 0o644)
	if c := checks(t, b)[checkKeys]; c.OK {
		t.Errorf("damaged trusted keys: %+v", c)
	}
	b, _ = workerBaseline(t)
	t.Setenv("GODEBUG", "tlsmlkem=0")
	if c := checks(t, b)[checkTransport]; c.OK {
		t.Errorf("hybrid group switched off in the environment: %+v", c)
	}
}
