package incus

import (
	"context"
	"crypto/ecdsa"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/x509"
	"crypto/x509/pkix"
	"encoding/json"
	"encoding/pem"
	"math/big"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

const cfToken = "cfut_0123456789abcdefghijklmnopqrstuvwxyz0123456789"

const edgeModules = "http.handlers.waf\ndns.providers.cloudflare\ntls.issuance.acme\n"

// edgeEnv is a running edge with the mocked Caddy admin API; exec answers list-modules and the journal.
type edgeEnv struct {
	m       *mockIncus
	b       *Backend
	cm      *caddyMock
	calls   []string
	journal string
	modules string
}

func newEdge(t *testing.T) *edgeEnv {
	t.Helper()
	m, b := newMock(t)
	e := &edgeEnv{m: m, b: b, modules: edgeModules}
	e.cm = startCaddyMock(t, b, &e.calls)
	m.exec = func(argv []string) (int, string) {
		switch {
		case len(argv) > 1 && argv[1] == "list-modules":
			return 0, e.modules
		case argv[0] == "/usr/bin/journalctl":
			return 0, e.journal
		}
		return 0, ""
	}
	if _, err := b.PlatformCellEnsure(context.Background(), edgeArgs); err != nil {
		t.Fatal(err)
	}
	e.calls = nil
	return e
}

func (e *edgeEnv) acme(t *testing.T, staging bool) {
	t.Helper()
	_, err := e.b.EdgeAcmeSet(context.Background(), ops.EdgeAcmeSetArgs{Email: "ops@example.com", Staging: staging, RenewBeforeDays: 30,
		DNS01: &ops.EdgeDNS01{Provider: ptr("cloudflare"), APIToken: cfToken}})
	if err != nil {
		t.Fatal(err)
	}
}

func (e *edgeEnv) putCert(host string, staging bool, notBefore, notAfter time.Time) {
	key, _ := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	tpl := &x509.Certificate{SerialNumber: big.NewInt(1), Subject: pkix.Name{CommonName: host}, NotBefore: notBefore, NotAfter: notAfter, DNSNames: []string{host}}
	der, _ := x509.CreateCertificate(rand.Reader, tpl, tpl, &key.PublicKey, key)
	e.m.mu.Lock()
	e.m.files[edgeName+"\x00"+certPath(host, staging)] = pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: der})
	e.m.mu.Unlock()
}

func TestAcmeSetKeepsTheSecretsOutOfCaddyAndLogs(t *testing.T) {
	e := newEdge(t)
	ctx := context.Background()
	res, err := e.b.EdgeAcmeSet(ctx, ops.EdgeAcmeSetArgs{Email: "ops@example.com", RenewBeforeDays: 30, DNS01: &ops.EdgeDNS01{Provider: ptr("cloudflare"), APIToken: cfToken}})
	if err != nil {
		t.Fatal(err)
	}
	// no imported key: Caddy registers its own account; nexusd hands it no key (Caddy 2.6.2 would only look it up)
	if res.AccountKeyFingerprint != "" {
		t.Errorf("fingerprint without an imported key: %q", res.AccountKeyFingerprint)
	}
	// the state file with the token: 0600, only there and in the environment file of the cell
	st := filepath.Join(e.b.NodeDir, acmeFile)
	if fi, err := os.Stat(st); err != nil || fi.Mode().Perm() != 0o600 {
		t.Fatalf("state file mode: %v %v", fi, err)
	}
	envKey := edgeName + "\x00" + edgeEnvFile
	if got := string(e.m.files[envKey]); !strings.Contains(got, `NEXUS_CLOUDFLARE_API_TOKEN="`+cfToken+`"`) || strings.Contains(got, "NEXUS_ACME_ACCOUNT_KEY=") {
		t.Errorf("environment file of the edge: %q", got)
	}
	if e.m.fileHdr[envKey].Get("X-Incus-mode") != "0600" {
		t.Errorf("environment file mode %q", e.m.fileHdr[envKey].Get("X-Incus-mode"))
	}
	// Caddy got a restart (the environment is read at start) and nothing with the secret
	restarted := false
	for _, x := range e.m.execs {
		if strings.Join(x[1:], " ") == "/usr/bin/systemctl restart caddy" {
			restarted = true
		}
		if strings.Contains(strings.Join(x, " "), cfToken) {
			t.Errorf("token in an exec argv: %v", x)
		}
	}
	if !restarted {
		t.Error("a changed environment file must restart Caddy")
	}
	for _, c := range e.calls {
		if strings.Contains(c, cfToken) || strings.Contains(c, "BEGIN") {
			t.Errorf("secret in an admin API call: %s", c)
		}
	}
	// a second call without a token keeps the stored one; the account key stays
	res2, err := e.b.EdgeAcmeSet(ctx, ops.EdgeAcmeSetArgs{Email: "ops@example.com", RenewBeforeDays: 20, DNS01: &ops.EdgeDNS01{Provider: ptr("cloudflare")}})
	if err != nil || res2.AccountKeyFingerprint != res.AccountKeyFingerprint {
		t.Fatalf("second set: %v %+v", err, res2)
	}
	if s, _ := e.b.loadAcme(); s.CloudflareToken != cfToken || s.RenewBeforeDays != 20 {
		t.Error("the stored token must survive an update without a token")
	}
}

func TestAcmeSetRefusals(t *testing.T) {
	e := newEdge(t)
	ctx := context.Background()
	if _, err := e.b.EdgeAcmeSet(ctx, ops.EdgeAcmeSetArgs{Email: "ops@example.com", RenewBeforeDays: 30, DNS01: &ops.EdgeDNS01{Provider: ptr("cloudflare")}}); err == nil || err.(*ops.Error).Code != ops.CodeArgsInvalid {
		t.Errorf("no token the first time: %v", err)
	}
	if _, err := e.b.EdgeAcmeSet(ctx, ops.EdgeAcmeSetArgs{Email: "ops@example.com", RenewBeforeDays: 30, DNS01: &ops.EdgeDNS01{Provider: ptr("pdns")}}); err == nil || err.(*ops.Error).Code != ops.CodeBackend {
		t.Errorf("pdns has no module in this edge: %v", err)
	}
	e.modules = "tls.issuance.acme\n" // Debian's Caddy
	e.b.forgetModules()
	if _, err := e.b.EdgeAcmeSet(ctx, ops.EdgeAcmeSetArgs{Email: "ops@example.com", RenewBeforeDays: 30, DNS01: &ops.EdgeDNS01{Provider: ptr("cloudflare"), APIToken: cfToken}}); err == nil || !strings.Contains(err.Error(), "no Cloudflare DNS module") {
		t.Errorf("an edge without the module: %v", err)
	}
	if _, err := os.Stat(filepath.Join(e.b.NodeDir, acmeFile)); err == nil {
		t.Error("a refused call must not store anything")
	}
}

func TestWildcardCertificateForAServerDomain(t *testing.T) {
	e := newEdge(t)
	ctx := context.Background()
	// without an ACME account there is nothing to ask for
	wild := ops.EdgeRouteSetArgs{Host: "*.apps.example.com", Cell: "p-edge", Service: "-", Port: 0, TLS: ops.EdgeTLS{Issuer: "letsencrypt", Challenge: ptr("dns-01"), Wildcard: true}}
	if _, err := e.b.EdgeRouteSet(ctx, wild); err == nil || err.(*ops.Error).Code != ops.CodeACMENotConfigured {
		t.Fatalf("without edge.acme.set: %v", err)
	}
	e.acme(t, false)
	e.calls = nil
	route, err := e.b.EdgeRouteSet(ctx, wild)
	if err != nil {
		t.Fatal(err)
	}
	if route.TLS != "pending" || route.Service != "-" || route.Port != 0 {
		t.Errorf("route %+v", route)
	}
	if n := len(e.cm.Routes()); n != 1 { // only the cell network block: a wildcard certificate is no route
		t.Errorf("a certificate-only entry created routes: %d", n)
	}
	tls := e.cm.Config("/config/apps/tls")
	for _, want := range []string{`"subjects":["*.apps.example.com"]`, `"automate":["*.apps.example.com"]`, `"module":"acme"`, `"ca":"https://acme-v02.api.letsencrypt.org/directory"`,
		`"name":"cloudflare"`, `"api_token":"{env.NEXUS_CLOUDFLARE_API_TOKEN}"`, `"email":"ops@example.com"`, `"renewal_window_ratio":0.3333`} {
		if !strings.Contains(tls, want) {
			t.Errorf("tls app lacks %s:\n%s", want, tls)
		}
	}
	if strings.Contains(tls, "account_key") {
		t.Errorf("a generated account key must not go to Caddy (it would only look the account up):\n%s", tls)
	}
	if strings.Contains(tls, cfToken) {
		t.Error("the token is in the Caddy configuration")
	}
	if srv := e.cm.Config("/config/apps/http/servers/nexus-tls"); !strings.Contains(srv, `":443"`) || !strings.Contains(srv, `"tls_connection_policies"`) || !strings.Contains(srv, "nexus-tls-deny-cells") {
		t.Errorf("direct mode needs the HTTPS listener behind the cell block: %s", srv)
	}
	// status: no file yet -> pending; the certificate appears -> issued with its dates
	st, err := e.b.EdgeCertStatus(ctx, ops.EdgeCertStatusArgs{Host: ptr("*.apps.example.com")})
	if err != nil || len(st.Certs) != 1 || st.Certs[0].Status != "pending" || st.Certs[0].Issuer != "letsencrypt" || *st.Certs[0].Challenge != "dns-01" {
		t.Fatalf("pending status: %v %+v", err, st)
	}
	now := time.Now()
	e.putCert("*.apps.example.com", false, now.Add(-24*time.Hour), now.Add(80*24*time.Hour))
	st, _ = e.b.EdgeCertStatus(ctx, ops.EdgeCertStatusArgs{Host: ptr("*.apps.example.com")})
	if st.Certs[0].Status != "issued" || st.Certs[0].NotAfter == nil || st.Certs[0].LastError != nil {
		t.Errorf("issued status: %+v", st.Certs[0])
	}
	// a name one level below is served by the wildcard: no certificate of its own, status of the wildcard
	e.calls = nil
	if _, err := e.b.EdgeRouteSet(ctx, ops.EdgeRouteSetArgs{Host: "tmp-1.apps.example.com", Cell: "p-edge", Service: "-", Port: 0, TLS: ops.EdgeTLS{Issuer: "letsencrypt"}}); err != nil {
		t.Fatal(err)
	}
	if strings.Contains(e.cm.Config("/config/apps/tls"), "tmp-1.apps") {
		t.Error("a name covered by the wildcard got its own certificate")
	}
	st, _ = e.b.EdgeCertStatus(ctx, ops.EdgeCertStatusArgs{Host: ptr("tmp-1.apps.example.com")})
	if len(st.Certs) != 1 || st.Certs[0].Host != "*.apps.example.com" {
		t.Errorf("status of a covered name: %+v", st)
	}
	// two levels are not covered
	if _, ok := (certRegistry{Certs: map[string]certEntry{"*.apps.example.com": {Issuer: "letsencrypt", Wildcard: true}}}).coveringWildcard("a.b.apps.example.com"); ok {
		t.Error("a wildcard covers one level only")
	}
	// delete: the name leaves the TLS app, the files go
	if _, err := e.b.EdgeCertDelete(ctx, ops.EdgeCertDeleteArgs{Host: "*.apps.example.com"}); err != nil {
		t.Fatal(err)
	}
	if strings.Contains(e.cm.Config("/config/apps/tls"), "apps.example.com") {
		t.Error("deleted certificate still configured")
	}
	removed := false
	for _, x := range e.m.execs {
		if len(x) > 3 && x[1] == "/usr/bin/rm" && strings.HasSuffix(x[len(x)-1], "/wildcard_.apps.example.com") {
			removed = true
		}
	}
	if !removed {
		t.Error("the certificate files were not removed")
	}
}

func TestRouteWithACertificateAndTheChallengeRules(t *testing.T) {
	e := newEdge(t)
	ctx := context.Background()
	e.acme(t, true) // staging flag: every letsencrypt certificate comes from the staging CA
	createCell(t, e.b, cellA)
	e.m.instances[cellA]["config"].(map[string]string)[svcKey(svcA)] = `{"kind":"website","port":80,"units":["caddy.service"]}`
	route, err := e.b.EdgeRouteSet(ctx, ops.EdgeRouteSetArgs{Host: "shop.example.com", Cell: cellA, Service: svcA, Port: 80, TLS: ops.EdgeTLS{Issuer: "letsencrypt"}})
	if err != nil {
		t.Fatal(err)
	}
	if route.TLS != "pending" || route.Host != "shop.example.com" {
		t.Errorf("route %+v", route)
	}
	tls := e.cm.Config("/config/apps/tls")
	if !strings.Contains(tls, `"ca":"https://acme-staging-v02.api.letsencrypt.org/directory"`) || !strings.Contains(tls, `"tls-alpn":{"disabled":true}`) || strings.Contains(tls, `"dns"`) {
		t.Errorf("automatic challenge in direct mode is HTTP-01 against the staging CA:\n%s", tls)
	}
	lst, _ := e.b.RouteList(ctx, ops.NoArgs{})
	if len(lst.Routes) != 1 || lst.Routes[0].TLS != "pending" {
		t.Errorf("route list shows the certificate state: %+v", lst)
	}
	e.putCert("shop.example.com", true, time.Now().Add(-time.Hour), time.Now().Add(60*24*time.Hour))
	lst, _ = e.b.RouteList(ctx, ops.NoArgs{})
	if lst.Routes[0].TLS != "active" {
		t.Errorf("an issued certificate makes the route active: %+v", lst.Routes[0])
	}
	// the same name once more with an explicit challenge: replaced, not duplicated
	if _, err := e.b.EdgeRouteSet(ctx, ops.EdgeRouteSetArgs{Host: "shop.example.com", Cell: cellA, Service: svcA, Port: 80, TLS: ops.EdgeTLS{Issuer: "letsencrypt", Challenge: ptr("dns-01")}}); err != nil {
		t.Fatal(err)
	}
	if got := strings.Count(e.cm.Config("/config/apps/tls"), `"shop.example.com"`); got != 2 { // subjects + automate
		t.Errorf("name configured %d times", got)
	}
	// a tunnel means there is no public port 80
	if err := os.MkdirAll(e.b.CloudflaredDir, 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(e.b.tokenPath(), []byte("token"), 0o600); err != nil {
		t.Fatal(err)
	}
	if _, err := e.b.EdgeRouteSet(ctx, ops.EdgeRouteSetArgs{Host: "shop.example.com", Cell: cellA, Service: svcA, Port: 80, TLS: ops.EdgeTLS{Issuer: "letsencrypt", Challenge: ptr("http-01")}}); err == nil || err.(*ops.Error).Code != ops.CodeChallengeUnavailable {
		t.Errorf("http-01 behind the tunnel: %v", err)
	}
	// behind the tunnel the HTTPS listener of the edge is not opened and the automatic challenge is DNS-01
	if _, err := e.b.EdgeRouteSet(ctx, ops.EdgeRouteSetArgs{Host: "blog.example.com", Cell: cellA, Service: svcA, Port: 80, TLS: ops.EdgeTLS{Issuer: "letsencrypt"}}); err != nil {
		t.Fatal(err)
	}
	if e.cm.Config("/config/apps/http/servers/nexus-tls") != "" {
		t.Error("no public HTTPS listener behind the tunnel")
	}
	if !strings.Contains(e.cm.Config("/config/apps/tls"), `"name":"cloudflare"`) {
		t.Error("the automatic challenge behind the tunnel is DNS-01")
	}
	// issuer none: no certificate, route active (TLS ends at Cloudflare)
	r, err := e.b.EdgeRouteSet(ctx, ops.EdgeRouteSetArgs{Host: "blog.example.com", Cell: cellA, Service: svcA, Port: 80, TLS: ops.EdgeTLS{Issuer: "none"}})
	if err != nil || r.TLS != "active" || strings.Contains(e.cm.Config("/config/apps/tls"), "blog.example.com") {
		t.Errorf("issuer none: %v %+v", err, r)
	}
}

func TestRouteSetAsksForACertificateWhenACMEIsConfigured(t *testing.T) {
	e := newEdge(t)
	ctx := context.Background()
	createCell(t, e.b, cellA)
	e.m.instances[cellA]["config"].(map[string]string)[svcKey(svcA)] = `{"kind":"website","port":80,"units":["caddy.service"]}`
	if _, err := e.b.RouteSet(ctx, ops.RouteSetArgs{Host: "plain.example.com", Cell: cellA, Service: svcA, Port: 80}); err != nil {
		t.Fatal(err)
	}
	if e.cm.Config("/config/apps/tls") != "" {
		t.Error("without edge.acme.set route.set behaves as before")
	}
	e.acme(t, false)
	if _, err := e.b.RouteSet(ctx, ops.RouteSetArgs{Host: "auto.example.com", Cell: cellA, Service: svcA, Port: 80}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(e.cm.Config("/config/apps/tls"), `"auto.example.com"`) {
		t.Error("route.set equals edge.route.set with letsencrypt once the account exists")
	}
}

func TestCertStatusReportsTheLastError(t *testing.T) {
	e := newEdge(t)
	ctx := context.Background()
	e.acme(t, false)
	if _, err := e.b.EdgeRouteSet(ctx, ops.EdgeRouteSetArgs{Host: "*.apps.example.com", Cell: "p-edge", Service: "-", Port: 0, TLS: ops.EdgeTLS{Issuer: "letsencrypt", Challenge: ptr("dns-01"), Wildcard: true}}); err != nil {
		t.Fatal(err)
	}
	line := func(level, msg, errText string) string {
		b, _ := json.Marshal(map[string]any{"level": level, "msg": msg, "identifier": "apps.example.com", "error": errText})
		return string(b)
	}
	e.journal = line("info", "serving initial configuration", "") + "\n" +
		line("error", "challenge failed", "solving challenges: presenting for challenge: adding temporary record for zone example.com: cloudflare: authentication error using "+cfToken+" (urn:ietf:params:acme:error:unauthorized)") + "\n"
	st, _ := e.b.EdgeCertStatus(ctx, ops.EdgeCertStatusArgs{})
	c := st.Certs[0]
	if c.Status != "failed" || c.LastError == nil || c.LastError.Code != "acme.dns01_failed" {
		t.Fatalf("status %+v", c)
	}
	if strings.Contains(c.LastError.Detail, cfToken) || len(c.LastError.Detail) > maxErrDetail {
		t.Errorf("detail must be redacted and short: %q", c.LastError.Detail)
	}
	// a rate limit is not retried
	e.journal = line("error", "obtaining certificate failed", "acme: error: 429 :: urn:ietf:params:acme:error:rateLimited :: too many certificates")
	if _, err := e.b.EdgeCertRenew(ctx, ops.EdgeCertRenewArgs{Host: "*.apps.example.com"}); err == nil || err.(*ops.Error).Code != ops.CodeACMERateLimited {
		t.Errorf("renew under a rate limit: %v", err)
	}
	// otherwise renew asks Caddy again and reports the state
	e.journal = ""
	r, err := e.b.EdgeCertRenew(ctx, ops.EdgeCertRenewArgs{Host: "*.apps.example.com"})
	if err != nil || r.Status != "pending" {
		t.Errorf("renew: %v %+v", err, r)
	}
	if _, err := e.b.EdgeCertRenew(ctx, ops.EdgeCertRenewArgs{Host: "unknown.example.com"}); err == nil {
		t.Error("renew of an unknown name")
	}
	// inside the renewal window the status says so
	now := time.Now()
	e.putCert("*.apps.example.com", false, now.Add(-70*24*time.Hour), now.Add(10*24*time.Hour))
	st, _ = e.b.EdgeCertStatus(ctx, ops.EdgeCertStatusArgs{})
	if st.Certs[0].Status != "renewing" {
		t.Errorf("renewing: %+v", st.Certs[0])
	}
	e.putCert("*.apps.example.com", false, now.Add(-100*24*time.Hour), now.Add(-time.Hour))
	st, _ = e.b.EdgeCertStatus(ctx, ops.EdgeCertStatusArgs{})
	if st.Certs[0].Status != "expired" {
		t.Errorf("expired: %+v", st.Certs[0])
	}
}

func TestClassifyACMEError(t *testing.T) {
	for want, texts := range map[string][]string{
		"acme.rate_limited":     {"urn:ietf:params:acme:error:rateLimited", "too many certificates already issued"},
		"acme.caa_forbids":      {"CAA record for example.com prevents issuance"},
		"acme.dns01_failed":     {"presenting for challenge: cloudflare: zone not found", "could not find _acme-challenge TXT record"},
		"acme.dns_not_pointing": {"DNS problem: NXDOMAIN looking up A for example.com", "no valid A records found for example.com"},
		"acme.unreachable":      {"Timeout during connect (likely firewall problem)", "connection refused"},
		"acme.unauthorized":     {"urn:ietf:params:acme:error:unauthorized"},
		"acme.other":            {"something odd", ""},
	} {
		for _, text := range texts {
			if got := ClassifyACMEError(text); got != want {
				t.Errorf("%q: %s, want %s", text, got, want)
			}
		}
	}
	for _, c := range ops.ACMEErrorCodes {
		if !strings.HasPrefix(c, "acme.") {
			t.Errorf("code %q", c)
		}
	}
}

func FuzzClassifyACMEError(f *testing.F) {
	f.Add("urn:ietf:params:acme:error:rateLimited")
	f.Add("")
	f.Fuzz(func(t *testing.T, s string) {
		got := ClassifyACMEError(s)
		ok := false
		for _, c := range ops.ACMEErrorCodes {
			ok = ok || c == got
		}
		if !ok {
			t.Fatalf("unknown class %q", got)
		}
	})
}

func TestRedactBoundsAndCleansText(t *testing.T) {
	a := acmeState{CloudflareToken: cfToken}
	got := redact("bad "+cfToken+"\n\x00 end "+strings.Repeat("x", 1000), a)
	if strings.Contains(got, cfToken) || strings.ContainsAny(got, "\n\x00") || len(got) > maxErrDetail {
		t.Errorf("redact: %q", got)
	}
}

func TestEdgeCertsNeedAnEdgeAndAnIssuerWeSupport(t *testing.T) {
	m, b := newMock(t)
	_ = m
	ctx := context.Background()
	if _, err := b.EdgeCertStatus(ctx, ops.EdgeCertStatusArgs{}); err != nil {
		t.Errorf("status without an edge is empty, not an error: %v", err)
	}
	if _, err := b.EdgeCertRenew(ctx, ops.EdgeCertRenewArgs{Host: "a.example.com"}); err == nil {
		t.Error("renew without an edge")
	}
	if _, err := b.EdgeRouteSet(ctx, ops.EdgeRouteSetArgs{Host: "a.example.com", Cell: cellA, Service: svcA, Port: 80, TLS: ops.EdgeTLS{Issuer: "custom"}}); err == nil || !strings.Contains(err.Error(), "edge.cert.custom.set") {
		t.Errorf("custom certificates: %v", err)
	}
}

// An imported key (an existing ACME account) goes to Caddy through the environment file, with its fingerprint; a later
// edge.acme.set without a key keeps it. A key an older nexusd generated (never registered) is dropped.
func TestAcmeSetPassesOnlyAnImportedAccountKey(t *testing.T) {
	e := newEdge(t)
	ctx := context.Background()
	key, _ := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	der, _ := x509.MarshalPKCS8PrivateKey(key)
	pemKey := string(pem.EncodeToMemory(&pem.Block{Type: "PRIVATE KEY", Bytes: der}))
	res, err := e.b.EdgeAcmeSet(ctx, ops.EdgeAcmeSetArgs{Email: "ops@example.com", RenewBeforeDays: 30, AccountKeyPEM: pemKey})
	if err != nil {
		t.Fatal(err)
	}
	if len(res.AccountKeyFingerprint) != 64 {
		t.Errorf("fingerprint %q", res.AccountKeyFingerprint)
	}
	if _, err := e.b.EdgeAcmeSet(ctx, ops.EdgeAcmeSetArgs{Email: "ops@example.com", RenewBeforeDays: 30}); err != nil {
		t.Fatal(err)
	}
	if env := string(e.m.files[edgeName+"\x00"+edgeEnvFile]); !strings.Contains(env, "NEXUS_ACME_ACCOUNT_KEY=\"-----BEGIN PRIVATE KEY-----\n") {
		t.Errorf("the imported key must stay: %q", env)
	}
	st, _ := e.b.loadAcme()
	st.KeyImported = false // as written by an older nexusd that generated the key itself
	if err := e.b.writeState(acmeFile, st); err != nil {
		t.Fatal(err)
	}
	if _, err := e.b.EdgeAcmeSet(ctx, ops.EdgeAcmeSetArgs{Email: "ops@example.com", RenewBeforeDays: 30}); err != nil {
		t.Fatal(err)
	}
	if env := string(e.m.files[edgeName+"\x00"+edgeEnvFile]); strings.Contains(env, "NEXUS_ACME_ACCOUNT_KEY") {
		t.Errorf("a generated key must be dropped: %q", env)
	}
}

// At start (ReconcileEdge) nexusd repairs the state an older nexusd left: the generated key goes, Caddy gets no account_key.
func TestReconcileDropsAGeneratedAccountKey(t *testing.T) {
	e := newEdge(t)
	ctx := context.Background()
	e.acme(t, false)
	st, _ := e.b.loadAcme()
	st.AccountKeyPEM, st.KeyImported = "-----BEGIN PRIVATE KEY-----\nMIGHAgEAMBM\n-----END PRIVATE KEY-----\n", false
	if err := e.b.writeState(acmeFile, st); err != nil {
		t.Fatal(err)
	}
	if err := e.b.ReconcileEdge(ctx); err != nil {
		t.Fatal(err)
	}
	if got, _ := e.b.loadAcme(); got.AccountKeyPEM != "" {
		t.Error("the generated key must be dropped")
	}
	if strings.Contains(string(e.m.files[edgeName+"\x00"+edgeEnvFile]), "NEXUS_ACME_ACCOUNT_KEY") {
		t.Error("the generated key must leave the environment file")
	}
	if strings.Contains(e.cm.Config("/config/apps/tls"), "account_key") {
		t.Error("Caddy must not get the generated key")
	}
}

// The state v0.1.13 left on the real VPS: the environment file already without the key (stored hash still the old one),
// the saved TLS app still naming {env.NEXUS_ACME_ACCOUNT_KEY}, so Caddy did not start. At every Caddy restart of the
// repair the variables the TLS app names must be set; at the end neither the file nor the TLS app has the key.
func TestReconcileRepairsAnEdgeThatLostTheKeyFirst(t *testing.T) {
	e := newEdge(t)
	ctx := context.Background()
	e.acme(t, false)
	st, _ := e.b.loadAcme()
	st.AccountKeyPEM, st.KeyImported = "-----BEGIN PRIVATE KEY-----\nMIGHAgEAMBM\n-----END PRIVATE KEY-----\n", true
	if err := e.b.writeState(acmeFile, st); err != nil {
		t.Fatal(err)
	}
	if err := e.b.applyTLS(ctx); err != nil { // the TLS app names the key, as v0.1.12 wrote it
		t.Fatal(err)
	}
	st.KeyImported = false
	if err := e.b.writeState(acmeFile, st); err != nil {
		t.Fatal(err)
	}
	e.m.mu.Lock()
	e.m.files[edgeName+"\x00"+edgeEnvFile] = []byte(envFileBody(acmeState{Provider: st.Provider, CloudflareToken: st.CloudflareToken}))
	e.m.mu.Unlock()
	restarts := 0
	e.cm.mu.Lock()
	e.cm.down = true // v0.1.13 restarted Caddy without the key: it did not start, the admin API does not answer
	e.cm.mu.Unlock()
	e.m.exec = func(argv []string) (int, string) {
		if strings.Join(argv, " ") == "/usr/bin/systemctl restart caddy" {
			restarts++
			env := string(e.m.files[edgeName+"\x00"+edgeEnvFile]) // the mock holds its lock while it runs the hook
			cfg := e.cm.Config("/config/apps/tls")
			e.cm.mu.Lock()
			e.cm.down = strings.Contains(cfg, "{env.NEXUS_ACME_ACCOUNT_KEY}") && !strings.Contains(env, "NEXUS_ACME_ACCOUNT_KEY=")
			if e.cm.down {
				t.Errorf("restart %d: the saved TLS app names the key, the environment lacks it (Caddy would not start)", restarts)
			}
			e.cm.mu.Unlock()
		}
		if argv[0] == "/usr/bin/sha256sum" { // the signed Caddy is installed: no upgrade
			return 0, e.b.CaddyEntry.SHA256 + "  " + argv[2] + "\n"
		}
		return 0, ""
	}
	if err := e.b.ReconcileEdge(ctx); err != nil {
		t.Fatal(err)
	}
	if restarts != 2 {
		t.Errorf("restarts %d, want 2 (with both, then without the key)", restarts)
	}
	if strings.Contains(string(e.m.files[edgeName+"\x00"+edgeEnvFile]), "NEXUS_ACME_ACCOUNT_KEY") || strings.Contains(e.cm.Config("/config/apps/tls"), "account_key") {
		t.Error("the key must be gone at the end")
	}
	if got, _ := e.b.loadAcme(); got.AccountKeyPEM != "" {
		t.Error("state still holds the key")
	}
}

// edge.acme.set without dns01 keeps the stored provider and token; an explicit null removes them.
func TestAcmeSetOmittedDNS01KeepsTheToken(t *testing.T) {
	e := newEdge(t)
	ctx := context.Background()
	e.acme(t, false)
	if _, err := e.b.EdgeAcmeSet(ctx, ops.EdgeAcmeSetArgs{Email: "ops@example.com", RenewBeforeDays: 30}); err != nil {
		t.Fatal(err)
	}
	if s, _ := e.b.loadAcme(); s.Provider != "cloudflare" || s.CloudflareToken != cfToken {
		t.Error("an omitted dns01 must keep provider and token")
	}
	if _, err := e.b.EdgeAcmeSet(ctx, ops.EdgeAcmeSetArgs{Email: "ops@example.com", RenewBeforeDays: 30, DNS01: &ops.EdgeDNS01{}}); err != nil {
		t.Fatal(err)
	}
	if s, _ := e.b.loadAcme(); s.Provider != "" || s.CloudflareToken != "" {
		t.Error("dns01 {provider:null} must remove the provider")
	}
}

func TestAcmeDNS01Set(t *testing.T) {
	e := newEdge(t)
	ctx := context.Background()
	if _, err := e.b.EdgeAcmeDNS01Set(ctx, ops.EdgeAcmeDNS01SetArgs{Provider: ptr("cloudflare"), APIToken: cfToken}); err == nil || err.(*ops.Error).Code != ops.CodeACMENotConfigured {
		t.Fatalf("without an ACME account: %v", err)
	}
	if _, err := e.b.EdgeAcmeSet(ctx, ops.EdgeAcmeSetArgs{Email: "ops@example.com", RenewBeforeDays: 25}); err != nil {
		t.Fatal(err)
	}
	if _, err := e.b.EdgeAcmeDNS01Set(ctx, ops.EdgeAcmeDNS01SetArgs{Provider: ptr("cloudflare")}); err == nil || err.(*ops.Error).Code != ops.CodeArgsInvalid {
		t.Errorf("no token the first time: %v", err)
	}
	if _, err := e.b.EdgeAcmeDNS01Set(ctx, ops.EdgeAcmeDNS01SetArgs{Provider: ptr("cloudflare"), APIToken: cfToken}); err != nil {
		t.Fatal(err)
	}
	s, _ := e.b.loadAcme()
	if s.Provider != "cloudflare" || s.CloudflareToken != cfToken || s.Email != "ops@example.com" || s.RenewBeforeDays != 25 {
		t.Errorf("only the provider may change: %+v", s.Provider)
	}
	if env := string(e.m.files[edgeName+"\x00"+edgeEnvFile]); !strings.Contains(env, `NEXUS_CLOUDFLARE_API_TOKEN="`+cfToken+`"`) {
		t.Errorf("environment file of the edge: %q", env)
	}
	// the same provider and token again: no restart of Caddy, no admin API call
	nExec, nCalls := len(e.m.execs), len(e.calls)
	if _, err := e.b.EdgeAcmeDNS01Set(ctx, ops.EdgeAcmeDNS01SetArgs{Provider: ptr("cloudflare"), APIToken: cfToken}); err != nil {
		t.Fatal(err)
	}
	if len(e.m.execs) != nExec || len(e.calls) != nCalls {
		t.Error("an unchanged provider must not touch the edge")
	}
	for _, x := range e.m.execs {
		if strings.Contains(strings.Join(x, " "), cfToken) {
			t.Errorf("token in an exec argv: %v", x)
		}
	}
	if _, err := e.b.EdgeAcmeDNS01Set(ctx, ops.EdgeAcmeDNS01SetArgs{}); err != nil {
		t.Fatal(err)
	}
	if s, _ := e.b.loadAcme(); s.Provider != "" || s.CloudflareToken != "" {
		t.Error("provider null must remove the provider")
	}
	e.modules = "tls.issuance.acme\n"
	e.b.forgetModules()
	if _, err := e.b.EdgeAcmeDNS01Set(ctx, ops.EdgeAcmeDNS01SetArgs{Provider: ptr("cloudflare"), APIToken: cfToken}); err == nil || strings.Contains(err.Error(), cfToken) || !strings.Contains(err.Error(), "no Cloudflare DNS module") {
		t.Errorf("an edge without the module: %v", err)
	}
}
