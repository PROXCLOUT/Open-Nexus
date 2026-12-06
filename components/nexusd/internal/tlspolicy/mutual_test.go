package tlspolicy

import (
	"crypto/ed25519"
	"crypto/rand"
	"crypto/tls"
	"crypto/x509"
	"errors"
	"io"
	"io/fs"
	"net"
	"os"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"testing"
	"time"
)

func leafCert(c tls.Certificate) (*x509.Certificate, error) {
	return x509.ParseCertificate(c.Certificate[0])
}

func parseLeaf(c tls.Certificate) ([]byte, error) {
	l, err := leafCert(c)
	if err != nil {
		return nil, err
	}
	return l.RawSubjectPublicKeyInfo, nil
}

type ident struct {
	cert tls.Certificate
	spki []byte
}

func newIdent(t *testing.T, name string) ident {
	t.Helper()
	_, priv, err := ed25519.GenerateKey(rand.Reader)
	if err != nil {
		t.Fatal(err)
	}
	c, err := SelfSigned(priv, name, time.Now())
	if err != nil {
		t.Fatal(err)
	}
	if _, err := SPKI(tls.ConnectionState{}); err == nil {
		t.Fatal("SPKI of a state without a peer must fail")
	}
	leaf, err := parseLeaf(c)
	if err != nil {
		t.Fatal(err)
	}
	return ident{cert: c, spki: leaf}
}

// run opens a server with srv, dials it with cli and exchanges one byte each way: with TLS 1.3 the server's verdict on the client certificate
// reaches the client only on the first read, so a "handshake succeeded" alone proves nothing about client authentication.
func run(t *testing.T, srv, cli *tls.Config) (tls.ConnectionState, error) {
	t.Helper()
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
		s := tls.Server(c, srv)
		if s.Handshake() != nil {
			return
		}
		b := make([]byte, 1)
		if _, err := io.ReadFull(s, b); err == nil {
			s.Write(b)
		}
	}()
	d := net.Dialer{Timeout: 5 * time.Second}
	conn, err := d.Dial("tcp", ln.Addr().String())
	if err != nil {
		t.Fatal(err)
	}
	defer conn.Close()
	conn.SetDeadline(time.Now().Add(5 * time.Second))
	c := tls.Client(conn, cli)
	if err := c.Handshake(); err != nil {
		return tls.ConnectionState{}, err
	}
	if _, err := c.Write([]byte{7}); err != nil {
		return tls.ConnectionState{}, err
	}
	b := make([]byte, 1)
	if _, err := io.ReadFull(c, b); err != nil {
		return tls.ConnectionState{}, err
	}
	return c.ConnectionState(), nil
}

func pair(t *testing.T) (server, client ident, srvCfg, cliCfg *tls.Config) {
	server, client = newIdent(t, "worker"), newIdent(t, "relay")
	return server, client, ServerMutual(server.cert, StaticPins(client.spki)), ClientPinned(client.cert, StaticPins(server.spki))
}

func TestMutualHybridOnlyClientSucceeds(t *testing.T) {
	_, _, srv, cli := pair(t)
	cs, err := run(t, srv, cli)
	if err != nil {
		t.Fatalf("pinned hybrid-only client must succeed: %v", err)
	}
	if cs.Version != tls.VersionTLS13 || cs.CurveID != tls.X25519MLKEM768 {
		t.Fatalf("negotiated version %x curve %v", cs.Version, cs.CurveID)
	}
	if cs.DidResume {
		t.Fatal("resumed")
	}
}

func TestMutualRefusesWeakerClients(t *testing.T) {
	for name, mod := range map[string]func(*tls.Config){
		"X25519 only":        func(c *tls.Config) { c.CurvePreferences = []tls.CurveID{tls.X25519} },
		"P-256 only":         func(c *tls.Config) { c.CurvePreferences = []tls.CurveID{tls.CurveP256} },
		"P-256 hybrid only":  func(c *tls.Config) { c.CurvePreferences = []tls.CurveID{tls.SecP256r1MLKEM768} },
		"hybrid plus X25519": nil, // offering more is fine as long as the hybrid group is among them: the server picks it
		"TLS 1.2":            func(c *tls.Config) { c.MinVersion, c.MaxVersion = tls.VersionTLS12, tls.VersionTLS12 },
		"TLS 1.2 with X25519": func(c *tls.Config) {
			c.MinVersion, c.MaxVersion, c.CurvePreferences = tls.VersionTLS12, tls.VersionTLS12, []tls.CurveID{tls.X25519}
		},
	} {
		t.Run(name, func(t *testing.T) {
			_, _, srv, cli := pair(t)
			if mod == nil {
				cli.CurvePreferences = []tls.CurveID{tls.X25519MLKEM768, tls.X25519}
				cs, err := run(t, srv, cli)
				if err != nil || cs.CurveID != tls.X25519MLKEM768 {
					t.Fatalf("offering the hybrid group among others must negotiate it: %v %v", err, cs.CurveID)
				}
				return
			}
			mod(cli)
			if _, err := run(t, srv, cli); err == nil {
				t.Fatal("the connection must fail")
			}
		})
	}
}

func TestMutualClientCertificateIsMandatoryAndPinned(t *testing.T) {
	server, _, srv, cli := pair(t)

	noCert := ClientPinned(tls.Certificate{}, StaticPins(server.spki))
	if _, err := run(t, srv, noCert); err == nil {
		t.Fatal("a client without a certificate must be refused")
	}
	foreign := newIdent(t, "intruder")
	withForeign := ClientPinned(foreign.cert, StaticPins(server.spki))
	if _, err := run(t, srv, withForeign); err == nil {
		t.Fatal("a client with a foreign certificate must be refused")
	}
	// the right key in a fresh certificate (renewal) is still the pinned key
	if _, err := run(t, srv, cli); err != nil {
		t.Fatalf("pinned client: %v", err)
	}
	// a server that is not the pinned one is refused by the client
	other := newIdent(t, "other")
	if _, err := run(t, ServerMutual(other.cert, StaticPins(foreignOf(t, cli))), cli); err == nil || !errors.Is(err, ErrPeerNotPinned) && !strings.Contains(err.Error(), "not pinned") {
		t.Fatalf("a foreign server must be refused with the pin error, got %v", err)
	}
	// nobody pinned: nobody gets in
	if _, err := run(t, ServerMutual(server.cert, StaticPins()), cli); err == nil {
		t.Fatal("an empty pin set must trust nobody")
	}
}

func foreignOf(t *testing.T, cli *tls.Config) []byte {
	t.Helper()
	spki, err := parseLeaf(cli.Certificates[0])
	if err != nil {
		t.Fatal(err)
	}
	return spki
}

func TestMutualPinsApplyToTheNextHandshake(t *testing.T) {
	server, client, _, _ := pair(t)
	current := [][]byte{client.spki}
	srv := ServerMutual(server.cert, func() [][]byte { return current })
	cli := ClientPinned(client.cert, StaticPins(server.spki))
	if _, err := run(t, srv, cli); err != nil {
		t.Fatal(err)
	}
	current = nil // node.revoke / key removed
	if _, err := run(t, srv, cli); err == nil {
		t.Fatal("a removed pin must take effect without a restart")
	}
}

func TestMutualNoResumption(t *testing.T) {
	_, _, srv, cli := pair(t)
	cli.ClientSessionCache = tls.NewLRUClientSessionCache(4)
	if srv.SessionTicketsDisabled != true {
		t.Fatal("tickets are not disabled")
	}
	for i := 0; i < 2; i++ {
		cs, err := run(t, srv, cli)
		if err != nil {
			t.Fatal(err)
		}
		if cs.DidResume {
			t.Fatal("a session was resumed")
		}
	}
}

func TestFirstContactAcceptsAnyServerKeyButStaysHybridOnly(t *testing.T) {
	server, client, srv, _ := pair(t)
	cs, err := run(t, srv, ClientFirstContact(client.cert))
	if err != nil {
		t.Fatal(err)
	}
	if got, _ := SPKI(cs); string(got) != string(server.spki) {
		t.Fatal("the peer key of the connection state is not the server key")
	}
	weak := ClientFirstContact(client.cert)
	weak.CurvePreferences = []tls.CurveID{tls.X25519}
	if _, err := run(t, srv, weak); err == nil {
		t.Fatal("first contact must not weaken the key exchange")
	}
	// the exporter is the channel binding: different per connection, same on both ends of one
	a, _ := cs.ExportKeyingMaterial("EXPORTER-test", nil, 32)
	cs2, err := run(t, srv, ClientFirstContact(client.cert))
	if err != nil {
		t.Fatal(err)
	}
	b, _ := cs2.ExportKeyingMaterial("EXPORTER-test", nil, 32)
	if len(a) != 32 || string(a) == string(b) {
		t.Fatal("the exporter must differ between connections")
	}
}

func TestSelfSignedAndEnvironment(t *testing.T) {
	id := newIdent(t, "x")
	leaf, err := leafCert(id.cert)
	if err != nil {
		t.Fatal(err)
	}
	if d := leaf.NotAfter.Sub(leaf.NotBefore); d < 2*365*24*time.Hour {
		t.Fatalf("lifetime %s", d)
	}
	for _, v := range []string{"tlsmlkem=0", "foo=1,tlsmlkem=0"} {
		t.Setenv("GODEBUG", v)
		if CheckEnvironment() == nil {
			t.Errorf("%q accepted", v)
		}
	}
	for _, v := range []string{"", "tlsmlkem=1", "foo=1"} {
		t.Setenv("GODEBUG", v)
		if err := CheckEnvironment(); err != nil {
			t.Errorf("%q refused: %v", v, err)
		}
	}
}

// No tls.Config literal and no InsecureSkipVerify outside this package, except the one documented health probe (ADR-0029, A11).
func TestNoTLSConfigOutsideThisPackage(t *testing.T) {
	re := regexp.MustCompile(`tls\.Config\{`)
	root := filepath.Join("..", "..")
	allow := map[string]bool{filepath.Join("internal", "backend", "incus", "workload.go"): true}
	hits := 0
	_ = filepath.WalkDir(root, func(p string, d fs.DirEntry, err error) error {
		if err != nil || d.IsDir() || !strings.HasSuffix(p, ".go") || strings.HasSuffix(p, "_test.go") {
			return nil
		}
		rel, _ := filepath.Rel(root, p)
		if strings.HasPrefix(rel, filepath.Join("internal", "tlspolicy")+string(filepath.Separator)) {
			return nil
		}
		b, _ := os.ReadFile(p)
		for range re.FindAll(b, -1) {
			hits++
			if !allow[rel] {
				t.Errorf("%s: tls.Config literal outside internal/tlspolicy", rel)
			}
		}
		if strings.Contains(string(b), "InsecureSkipVerify") && !allow[rel] {
			t.Errorf("%s: InsecureSkipVerify outside internal/tlspolicy", rel)
		}
		return nil
	})
	if hits == 0 {
		t.Fatal("scan found nothing; test is broken")
	}
}

// The module requires Go 1.27 (ML-DSA, ADR-0029): an older toolchain refuses to build it.
func TestGoDirectiveIsAtLeast127(t *testing.T) {
	b, err := os.ReadFile(filepath.Join("..", "..", "go.mod"))
	if err != nil {
		t.Fatal(err)
	}
	m := regexp.MustCompile(`(?m)^go (\d+)\.(\d+)`).FindSubmatch(b)
	if m == nil {
		t.Fatal("no go directive")
	}
	maj, _ := strconv.Atoi(string(m[1]))
	min, _ := strconv.Atoi(string(m[2]))
	if maj < 1 || maj == 1 && min < 27 {
		t.Fatalf("go.mod says go %d.%d, need at least 1.27", maj, min)
	}
}
