package tlspolicy

import (
	"crypto/ecdsa"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/tls"
	"crypto/x509"
	"crypto/x509/pkix"
	"io/fs"
	"math/big"
	"net"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"testing"
	"time"
)

func TestConfigs(t *testing.T) {
	for _, c := range []*tls.Config{Server(false), Client(false)} {
		if c.MinVersion != tls.VersionTLS13 || c.CurvePreferences[0] != tls.X25519MLKEM768 || len(c.CurvePreferences) != 2 {
			t.Fatalf("bad config %+v", c)
		}
	}
	for _, c := range []*tls.Config{Server(true), Client(true)} {
		if c.MinVersion != tls.VersionTLS13 || len(c.CurvePreferences) != 1 || c.CurvePreferences[0] != tls.X25519MLKEM768 {
			t.Fatalf("bad hybrid-only config %+v", c)
		}
	}
}

func cert(t *testing.T) tls.Certificate {
	k, _ := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	tpl := &x509.Certificate{SerialNumber: big.NewInt(1), Subject: pkix.Name{CommonName: "x"}, NotBefore: time.Now().Add(-time.Hour), NotAfter: time.Now().Add(time.Hour), DNSNames: []string{"localhost"}}
	der, err := x509.CreateCertificate(rand.Reader, tpl, tpl, &k.PublicKey, k)
	if err != nil {
		t.Fatal(err)
	}
	return tls.Certificate{Certificate: [][]byte{der}, PrivateKey: k}
}

// handshake runs a client config against a server config.
func handshake(t *testing.T, srv, cli *tls.Config) (tls.ConnectionState, error) {
	srv.Certificates = []tls.Certificate{cert(t)}
	cli.InsecureSkipVerify = true //nolint:gosec // self-signed test certificate
	ln, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	defer ln.Close()
	go func() {
		c, err := ln.Accept()
		if err != nil {
			return
		}
		defer c.Close()
		_ = tls.Server(c, srv).Handshake()
	}()
	c, err := tls.Dial("tcp", ln.Addr().String(), cli)
	if err != nil {
		return tls.ConnectionState{}, err
	}
	defer c.Close()
	return c.ConnectionState(), nil
}

func TestHandshakes(t *testing.T) {
	_, err := handshake(t, Server(true), &tls.Config{MinVersion: tls.VersionTLS13, CurvePreferences: []tls.CurveID{tls.X25519MLKEM768}})
	if err != nil { // the hybrid-only server offers no other group, so success proves X25519MLKEM768
		t.Fatalf("hybrid-only client must succeed: %v", err)
	}
	if _, err := handshake(t, Server(false), &tls.Config{MaxVersion: tls.VersionTLS12}); err == nil {
		t.Fatal("TLS 1.2 client must fail")
	}
	if _, err := handshake(t, Server(true), &tls.Config{MinVersion: tls.VersionTLS13, CurvePreferences: []tls.CurveID{tls.X25519}}); err == nil {
		t.Fatal("X25519-only client must fail against a hybrid-only server")
	}
	_, err = handshake(t, Server(false), &tls.Config{MinVersion: tls.VersionTLS13, CurvePreferences: []tls.CurveID{tls.X25519}})
	if err != nil {
		t.Fatalf("fallback server accepts X25519: %v", err)
	}
}

// TestNoTLSConfigWithoutMinVersion scans the tree: every tls.Config literal states a MinVersion (or goes through this package).
func TestNoTLSConfigWithoutMinVersion(t *testing.T) {
	re := regexp.MustCompile(`tls\.Config\{[^}]*\}`)
	root := filepath.Join("..", "..")
	allow := map[string]string{"workload.go": "health probe of workloads inside a cell: no secrets, tenant certificates (InsecureSkipVerify), tenant software may speak TLS 1.2 only"}
	n := 0
	_ = filepath.WalkDir(root, func(p string, d fs.DirEntry, err error) error {
		if err != nil || d.IsDir() || !strings.HasSuffix(p, ".go") || strings.HasSuffix(p, "_test.go") || strings.Contains(p, "tlspolicy") {
			return nil
		}
		b, _ := os.ReadFile(p)
		for _, m := range re.FindAll(b, -1) {
			n++
			if _, ok := allow[filepath.Base(p)]; ok {
				continue
			}
			if !strings.Contains(string(m), "MinVersion") {
				t.Errorf("%s: tls.Config without MinVersion: %s", p, m)
			}
		}
		return nil
	})
	if n == 0 {
		t.Fatal("scan found no tls.Config literals; test is broken")
	}
}
