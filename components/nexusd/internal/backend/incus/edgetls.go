package incus

import (
	"context"
	"crypto"
	"crypto/sha256"
	"crypto/x509"
	"encoding/hex"
	"encoding/json"
	"encoding/pem"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"sort"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/backend/caddy"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/fsutil"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Certificates and ACME of the edge (edge.route.set, edge.cert.*, edge.acme.set).
//
// State, all in NodeDir with mode 0600:
//
//	edge-acme.json   the ACME account (e-mail, staging, account key) and the DNS-01 provider with its token. The ONLY copy of
//	                 the Cloudflare token outside the edge cell; it is never returned, logged or put into an event or error.
//	edge-certs.json  the certificate names the edge keeps (host, issuer, challenge); no secret.
//
// The token and the account key reach Caddy through an environment file in the cell (/etc/opennexus/caddy.env, 0600,
// root): the Caddy JSON only holds the placeholders {env.NEXUS_...}, so neither admin API traffic nor Caddy's autosaved
// configuration contains them. A changed file restarts Caddy (the environment is read at process start; the routes
// survive because Caddy resumes from its autosave).
//
// Renewal is Caddy's own (certmagic renews when the remaining lifetime falls below renewBeforeDays, checked every
// ten minutes); edge.cert.renew only asks Caddy to take up names that have no certificate yet.
//
// UNTESTED on a real host (auf echtem Host ungetestet): the Caddy JSON follows the module sources and is checked against an
// admin API mock; no certificate was ever issued by this code.

const (
	edgeEnvFile  = "/etc/opennexus/caddy.env"
	caddyDataDir = "/var/lib/caddy/caddy" // XDG_DATA_HOME=/var/lib/caddy in the unit; certmagic adds "caddy"
	acmeFile     = "edge-acme.json"
	certsFile    = "edge-certs.json"
	caDirProd    = "acme-v02.api.letsencrypt.org-directory"
	caDirStaging = "acme-staging-v02.api.letsencrypt.org-directory"
	maxErrDetail = 240
)

type acmeState struct {
	Email         string `json:"email"`
	Staging       bool   `json:"staging"`
	AccountKeyPEM string `json:"accountKeyPem"`
	// KeyImported: the key belongs to an existing ACME account (accountKeyPem of edge.acme.set). Only such a key goes to
	// Caddy: with a given key Caddy only looks the account up and never registers it (real VPS 2026-12-03, Caddy 2.6.2:
	// "accountDoesNotExist - No account exists with the provided key"). Without it Caddy registers its own account.
	KeyImported     bool   `json:"keyImported"`
	Provider        string `json:"provider"` // cloudflare | ""
	CloudflareToken string `json:"cloudflareToken"`
	RenewBeforeDays int    `json:"renewBeforeDays"`
	EnvHash         string `json:"envHash"` // hash of the environment file the edge runs with
}

type certEntry struct {
	Issuer    string `json:"issuer"`    // letsencrypt | letsencrypt-staging | none
	Challenge string `json:"challenge"` // http-01 | dns-01 | ""
	Wildcard  bool   `json:"wildcard"`
}

type certRegistry struct {
	Certs map[string]certEntry `json:"certs"`
}

func (b *Backend) readState(name string, v any) (bool, error) {
	if b.NodeDir == "" {
		return false, nil
	}
	raw, err := os.ReadFile(filepath.Join(b.NodeDir, name))
	if os.IsNotExist(err) {
		return false, nil
	}
	if err != nil {
		return false, err
	}
	return true, json.Unmarshal(raw, v)
}

func (b *Backend) writeState(name string, v any) error {
	if b.NodeDir == "" {
		return ops.Errorf(ops.CodeBackend, "edge certificates need a node directory")
	}
	raw, err := json.Marshal(v)
	if err != nil {
		return err
	}
	return fsutil.WriteAtomic(filepath.Join(b.NodeDir, name), raw, 0o600)
}

func (b *Backend) loadAcme() (acmeState, bool) {
	var s acmeState
	ok, err := b.readState(acmeFile, &s)
	return s, ok && err == nil
}

func (b *Backend) loadCerts() certRegistry {
	r := certRegistry{Certs: map[string]certEntry{}}
	_, _ = b.readState(certsFile, &r)
	if r.Certs == nil {
		r.Certs = map[string]certEntry{}
	}
	return r
}

func isACME(issuer string) bool { return issuer == "letsencrypt" || issuer == "letsencrypt-staging" }

func (e certEntry) staging(a acmeState) bool { return e.Issuer == "letsencrypt-staging" || a.Staging }

func caURL(staging bool) string {
	if staging {
		return caddy.CAStaging
	}
	return caddy.CAProduction
}

func caDir(staging bool) string {
	if staging {
		return caDirStaging
	}
	return caDirProd
}

// covers reports whether the wildcard name `*.<domain>` covers host (exactly one label in front of the domain).
func covers(wildcard, host string) bool {
	d, ok := strings.CutPrefix(wildcard, "*.")
	if !ok || strings.HasPrefix(host, "*.") {
		return false
	}
	l, ok := strings.CutSuffix(host, "."+d)
	return ok && l != "" && !strings.Contains(l, ".")
}

// coveringWildcard returns the registered wildcard that covers host.
func (r certRegistry) coveringWildcard(host string) (string, bool) {
	for h, e := range r.Certs {
		if e.Wildcard && isACME(e.Issuer) && covers(h, host) {
			return h, true
		}
	}
	return "", false
}

func fingerprint(pubDER []byte) string {
	sum := sha256.Sum256(pubDER)
	return hex.EncodeToString(sum[:])
}

// parseAccountKey returns the public-key fingerprint of a PEM private key.
func parseAccountKey(p string) (string, error) {
	block, _ := pem.Decode([]byte(p))
	if block == nil {
		return "", errors.New("not PEM")
	}
	var pub any
	type publicer interface{ Public() crypto.PublicKey }
	if k, err := x509.ParsePKCS8PrivateKey(block.Bytes); err == nil {
		if s, ok := k.(publicer); ok {
			pub = s.Public()
		}
	} else if k, err := x509.ParseECPrivateKey(block.Bytes); err == nil {
		pub = k.Public()
	} else if k, err := x509.ParsePKCS1PrivateKey(block.Bytes); err == nil {
		pub = k.Public()
	}
	if pub == nil {
		return "", errors.New("unsupported key")
	}
	der, err := x509.MarshalPKIXPublicKey(pub)
	if err != nil {
		return "", err
	}
	return fingerprint(der), nil
}

// envFileBody renders the environment file of the edge Caddy. Values are in double quotes; the PEM keeps its real line
// breaks: systemd keeps "\n" literally (a broken key), but a newline inside double quotes is part of the value. PEM and
// token characters (base64, A-Z a-z 0-9 _ -) need no escaping.
func envFileBody(a acmeState) string {
	var b strings.Builder
	if a.Provider == "cloudflare" && a.CloudflareToken != "" {
		fmt.Fprintf(&b, "%s=\"%s\"\n", caddy.EnvCloudflareToken, a.CloudflareToken)
	}
	if a.KeyImported && a.AccountKeyPEM != "" {
		fmt.Fprintf(&b, "%s=\"%s\"\n", caddy.EnvACMEAccountKey, strings.TrimSpace(a.AccountKeyPEM))
	}
	return b.String()
}

// applyEnv writes the environment file and restarts Caddy when its content changed. Only when the edge runs.
func (b *Backend) applyEnv(ctx context.Context, a acmeState) (acmeState, error) {
	// an edge provisioned by an older nexusd may run Caddy without the environment file: fix that first (restarts Caddy)
	if err := b.refreshEdgeDropIn(ctx); err != nil {
		return a, err
	}
	body := envFileBody(a)
	sum := sha256.Sum256([]byte(body))
	h := hex.EncodeToString(sum[:])
	if h == a.EnvHash {
		return a, nil
	}
	if _, err := b.run(ctx, edgeName, []string{"/usr/bin/mkdir", "-p", filepath.Dir(edgeEnvFile)}, execOpts{}); err != nil {
		return a, err
	}
	if err := b.putFile(ctx, edgeName, edgeEnvFile, []byte(body), "0600", 0, 0); err != nil {
		return a, err
	}
	if _, err := b.run(ctx, edgeName, []string{"/usr/bin/systemctl", "restart", "caddy"}, execOpts{}); err != nil {
		return a, err
	}
	if !waitFor(ctx, 30*time.Second, time.Second, func() bool { _, err := b.caddy.List(ctx, "pending"); return err == nil }) {
		return a, ops.Errorf(ops.CodeBackend, "edge Caddy admin API does not answer after the restart")
	}
	a.EnvHash = h
	return a, nil
}

// edgeModule reports whether the edge Caddy carries a module (`caddy list-modules`, cached until the next provisioning).
func (b *Backend) edgeModule(ctx context.Context, name string) bool {
	b.modMu.Lock()
	defer b.modMu.Unlock()
	if b.modules == nil {
		mods := map[string]bool{}
		for _, bin := range []string{edgeCaddyBin, "/usr/bin/caddy"} {
			r, err := b.exec(ctx, edgeName, []string{bin, "list-modules"}, execOpts{})
			if err != nil || r.Code != 0 {
				continue
			}
			for _, l := range strings.Split(string(r.Stdout), "\n") {
				if f := strings.Fields(l); len(f) > 0 {
					mods[f[0]] = true
				}
			}
			break
		}
		b.modules = mods
	}
	return b.modules[name]
}

func (b *Backend) forgetModules() {
	b.modMu.Lock()
	b.modules = nil
	b.modMu.Unlock()
}

// EdgeAcmeSet stores the ACME account and the DNS-01 provider and applies them to a running edge.
func (b *Backend) EdgeAcmeSet(ctx context.Context, a ops.EdgeAcmeSetArgs) (ops.EdgeAcmeSetResult, error) {
	prev, _ := b.loadAcme()
	next := acmeState{Email: a.Email, Staging: a.Staging, RenewBeforeDays: a.RenewBeforeDays, EnvHash: prev.EnvHash}
	if prev.KeyImported { // a key generated by an older nexusd was never registered: dropped
		next.AccountKeyPEM, next.KeyImported = prev.AccountKeyPEM, true
	}
	switch {
	case a.DNS01 == nil: // omitted: keep the stored provider and token
		next.Provider, next.CloudflareToken = prev.Provider, prev.CloudflareToken
	case a.DNS01.Provider != nil:
		if *a.DNS01.Provider == "pdns" {
			return ops.EdgeAcmeSetResult{}, ops.Errorf(ops.CodeBackend, "the edge Caddy has no PowerDNS module: DNS-01 is available with the provider cloudflare")
		}
		next.Provider = "cloudflare"
		next.CloudflareToken = prev.CloudflareToken
		if a.DNS01.APIToken != "" {
			next.CloudflareToken = a.DNS01.APIToken
		}
		if next.CloudflareToken == "" {
			return ops.EdgeAcmeSetResult{}, ops.Errorf(ops.CodeArgsInvalid, "dns01.apiToken is required the first time")
		}
	}
	if a.AccountKeyPEM != "" {
		next.AccountKeyPEM, next.KeyImported = a.AccountKeyPEM, true
	}
	fp := "" // no imported key: Caddy registers and keeps its own account (its key never leaves p-edge)
	if next.KeyImported {
		var err error
		if fp, err = parseAccountKey(next.AccountKeyPEM); err != nil {
			return ops.EdgeAcmeSetResult{}, ops.Errorf(ops.CodeArgsInvalid, "invalid accountKeyPem")
		}
	}
	if b.edgeRunning(ctx) {
		if err := b.upgradeEdgeForModules(ctx); err != nil {
			return ops.EdgeAcmeSetResult{}, err
		}
		if next.Provider == "cloudflare" && !b.edgeModule(ctx, "dns.providers.cloudflare") {
			return ops.EdgeAcmeSetResult{}, ops.Errorf(ops.CodeBackend, "this edge Caddy has no Cloudflare DNS module (build components/edge-caddy and start nexusd with --edge-caddy-binary)")
		}
		if _, err := b.switchAcme(ctx, prev, next); err != nil {
			return ops.EdgeAcmeSetResult{}, err
		}
		return ops.EdgeAcmeSetResult{AccountKeyFingerprint: fp}, nil
	}
	if err := b.writeState(acmeFile, next); err != nil {
		return ops.EdgeAcmeSetResult{}, ops.Errorf(ops.CodeBackend, "store acme settings: %v", err)
	}
	return ops.EdgeAcmeSetResult{AccountKeyFingerprint: fp}, nil
}

// EdgeAcmeDNS01Set changes only the DNS-01 provider and token of the existing ACME state (account, key, e-mail and renewal
// settings stay). The token is never echoed. The same provider and token is a no-op: Caddy is not restarted.
func (b *Backend) EdgeAcmeDNS01Set(ctx context.Context, a ops.EdgeAcmeDNS01SetArgs) (ops.Empty, error) {
	prev, ok := b.loadAcme()
	if !ok {
		return ops.Empty{}, ops.Errorf(ops.CodeACMENotConfigured, "set the ACME account first (edge.acme.set)")
	}
	next := prev
	if a.Provider == nil {
		next.Provider, next.CloudflareToken = "", ""
	} else {
		next.Provider = "cloudflare"
		if a.APIToken != "" {
			next.CloudflareToken = a.APIToken
		}
		if next.CloudflareToken == "" {
			return ops.Empty{}, ops.Errorf(ops.CodeArgsInvalid, "apiToken is required the first time")
		}
	}
	if next.Provider == prev.Provider && next.CloudflareToken == prev.CloudflareToken {
		return ops.Empty{}, nil
	}
	if b.edgeRunning(ctx) {
		if err := b.upgradeEdgeForModules(ctx); err != nil {
			return ops.Empty{}, err
		}
		if next.Provider == "cloudflare" && !b.edgeModule(ctx, "dns.providers.cloudflare") {
			return ops.Empty{}, ops.Errorf(ops.CodeBackend, "this edge Caddy has no Cloudflare DNS module (build components/edge-caddy and start nexusd with --edge-caddy-binary)")
		}
		if _, err := b.switchAcme(ctx, prev, next); err != nil {
			return ops.Empty{}, err
		}
		return ops.Empty{}, nil
	}
	if err := b.writeState(acmeFile, next); err != nil {
		return ops.Empty{}, ops.Errorf(ops.CodeBackend, "store acme settings: %v", err)
	}
	return ops.Empty{}, nil
}

// upgradeEdgeForModules brings the signed edge Caddy into an edge that still runs an older one before a module is
// checked: otherwise the check would refuse what the upgrade provides (DNS-01, WAF).
func (b *Backend) upgradeEdgeForModules(ctx context.Context) error {
	if b.CaddyBinary == "" {
		return nil
	}
	return b.refreshEdgeDropIn(ctx)
}

// envUnion carries the secrets of both states: the environment for the moment between them (switchAcme).
func envUnion(prev, next acmeState) acmeState {
	u := next
	if (u.Provider != "cloudflare" || u.CloudflareToken == "") && prev.Provider == "cloudflare" && prev.CloudflareToken != "" {
		u.Provider, u.CloudflareToken = "cloudflare", prev.CloudflareToken
	}
	if (!u.KeyImported || u.AccountKeyPEM == "") && prev.AccountKeyPEM != "" {
		u.AccountKeyPEM, u.KeyImported = prev.AccountKeyPEM, true
	}
	return u
}

// switchAcme moves a running edge from prev to next. Caddy restarts from its saved configuration, which names the
// environment variables of the TLS app: a variable must never leave the environment before the TLS app stops naming it,
// or Caddy does not start again (real VPS 2026-12-03, after the account key was dropped). So: environment with the
// secrets of both, then state and TLS app of next, then the environment of next. Without a removal the last step changes
// nothing (no second restart).
func (b *Backend) switchAcme(ctx context.Context, prev, next acmeState) (acmeState, error) {
	u := envUnion(prev, next)
	u.EnvHash = prev.EnvHash
	u, err := b.applyEnv(ctx, u)
	if err != nil {
		return next, err
	}
	next.EnvHash = u.EnvHash
	if err := b.writeState(acmeFile, next); err != nil {
		return next, ops.Errorf(ops.CodeBackend, "store acme settings: %v", err)
	}
	if err := b.applyTLS(ctx); err != nil {
		return next, err
	}
	if next, err = b.applyEnv(ctx, next); err != nil {
		return next, err
	}
	if err := b.writeState(acmeFile, next); err != nil {
		return next, ops.Errorf(ops.CodeBackend, "store acme settings: %v", err)
	}
	return next, nil
}

// applyTLS writes the whole tls app from the stored wish. Without an edge nothing is to do (applied at provisioning).
func (b *Backend) applyTLS(ctx context.Context) error {
	if !b.edgeRunning(ctx) {
		return nil
	}
	acme, haveAcme := b.loadAcme()
	reg := b.loadCerts()
	cfg := caddy.TLSConfig{Email: acme.Email, DNSProvider: acme.Provider, AccountKey: acme.KeyImported && acme.AccountKeyPEM != "", CellNets: []string{b.Subnet.Masked().String()}, PublicListen: b.tlsState() != "active"}
	if acme.RenewBeforeDays > 0 {
		r := float64(acme.RenewBeforeDays) / 90
		cfg.RenewRatio = min(max(r, 0.02), 0.5)
	}
	if cfg.PublicListen {
		routes, err := b.caddy.List(ctx, "pending")
		if err != nil {
			return ops.Errorf(ops.CodeBackend, "edge routes were not read: %s", redact(err.Error(), acme))
		}
		for _, r := range routes {
			if r.Cell == ops.PanelCell && r.Service == ops.PanelService {
				cfg.PanelHosts = append(cfg.PanelHosts, r.Host)
			}
		}
		sort.Strings(cfg.PanelHosts)
	}
	hosts := make([]string, 0, len(reg.Certs))
	for h := range reg.Certs {
		hosts = append(hosts, h)
	}
	sort.Strings(hosts)
	for _, h := range hosts {
		e := reg.Certs[h]
		if !isACME(e.Issuer) || !haveAcme {
			continue
		}
		cfg.Names = append(cfg.Names, caddy.TLSName{Host: h, Challenge: e.Challenge, CA: caURL(e.staging(acme))})
	}
	if err := b.caddy.SetTLS(ctx, cfg); err != nil {
		return ops.Errorf(ops.CodeBackend, "edge TLS configuration was not loaded: %s", redact(err.Error(), acme))
	}
	return nil
}

// redact removes secrets and bounds the text of an error before it leaves nexusd.
func redact(s string, a acmeState) string {
	for _, secret := range []string{a.CloudflareToken, a.AccountKeyPEM} {
		if len(secret) > 8 {
			s = strings.ReplaceAll(s, secret, "[redacted]")
		}
	}
	s = ops.Scrub(s)
	var out strings.Builder
	for _, r := range s {
		if r >= ' ' && r != 0x7f {
			out.WriteRune(r)
		} else {
			out.WriteRune(' ')
		}
		if out.Len() >= maxErrDetail {
			break
		}
	}
	return strings.TrimSpace(out.String())
}

// EdgeRouteSet is route.set with a certificate wish; `service:"-"` reserves only a certificate.
func (b *Backend) EdgeRouteSet(ctx context.Context, a ops.EdgeRouteSetArgs) (ops.Route, error) {
	if a.TLS.Issuer == "custom" || a.TLS.Issuer == "cloudflare-origin" {
		return ops.Route{}, ops.Errorf(ops.CodeBackend, "edge.cert.custom.set is not implemented in this backend")
	}
	if _, err := b.edgeReady(ctx); err != nil {
		return ops.Route{}, err
	}
	var route ops.Route
	if a.CertOnly() {
		route = ops.Route{Host: a.Host, Cell: a.Cell, Service: a.Service, Port: 0}
	} else {
		r, err := b.RouteSet(ctx, ops.RouteSetArgs{Host: a.Host, Cell: a.Cell, Service: a.Service, Port: a.Port})
		if err != nil {
			return ops.Route{}, err
		}
		route = r
	}
	if a.TLS.Issuer == "none" {
		if err := b.certForget(ctx, a.Host); err != nil {
			return ops.Route{}, err
		}
		route.TLS = "active"
		return route, nil
	}
	acme, ok := b.loadAcme()
	if !ok {
		return ops.Route{}, ops.Errorf(ops.CodeACMENotConfigured, "set the ACME account first (edge.acme.set)")
	}
	tunnel := b.tlsState() == "active"
	challenge := ""
	if a.TLS.Challenge != nil {
		challenge = *a.TLS.Challenge
	}
	switch {
	case a.TLS.Wildcard:
		challenge = "dns-01"
	case challenge == "" && tunnel:
		challenge = "dns-01"
	case challenge == "":
		challenge = "http-01"
	}
	if challenge == "http-01" && tunnel {
		return ops.Route{}, ops.Errorf(ops.CodeChallengeUnavailable, "HTTP-01 needs a public port 80; behind the tunnel use DNS-01")
	}
	if challenge == "dns-01" {
		if err := b.upgradeEdgeForModules(ctx); err != nil {
			return ops.Route{}, err
		}
		if acme.Provider == "" {
			return ops.Route{}, ops.Errorf(ops.CodeArgsInvalid, "DNS-01 needs a DNS provider (edge.acme.set dns01.provider)")
		}
		if !b.edgeModule(ctx, "dns.providers.cloudflare") {
			return ops.Route{}, ops.Errorf(ops.CodeBackend, "this edge Caddy has no Cloudflare DNS module (build components/edge-caddy and start nexusd with --edge-caddy-binary)")
		}
	}
	reg := b.loadCerts()
	if w, covered := reg.coveringWildcard(a.Host); covered && a.TLS.Challenge == nil && !a.TLS.Wildcard {
		// the wildcard certificate serves this name: no certificate of its own
		route.TLS = b.certTLS(ctx, w, reg.Certs[w], acme)
		return route, nil
	}
	old, had := reg.Certs[a.Host]
	reg.Certs[a.Host] = certEntry{Issuer: a.TLS.Issuer, Challenge: challenge, Wildcard: a.TLS.Wildcard}
	if err := b.writeState(certsFile, reg); err != nil {
		return ops.Route{}, ops.Errorf(ops.CodeBackend, "store certificates: %v", err)
	}
	if err := b.applyTLS(ctx); err != nil {
		if had {
			reg.Certs[a.Host] = old
		} else {
			delete(reg.Certs, a.Host)
		}
		_ = b.writeState(certsFile, reg)
		return ops.Route{}, err
	}
	route.TLS = b.certTLS(ctx, a.Host, reg.Certs[a.Host], acme)
	return route, nil
}

// certForget drops a registered name (idempotent) and reloads the TLS wish.
func (b *Backend) certForget(ctx context.Context, host string) error {
	reg := b.loadCerts()
	if _, ok := reg.Certs[host]; !ok {
		return nil
	}
	delete(reg.Certs, host)
	if err := b.writeState(certsFile, reg); err != nil {
		return ops.Errorf(ops.CodeBackend, "store certificates: %v", err)
	}
	return b.applyTLS(ctx)
}

// autoCert asks for a certificate for a route that route.set created in direct mode (route.set equals edge.route.set with
// letsencrypt and an automatic challenge). Best effort: a route must not fail because ACME is not ready.
func (b *Backend) autoCert(ctx context.Context, host string) {
	acme, ok := b.loadAcme()
	if !ok || b.tlsState() == "active" {
		return
	}
	reg := b.loadCerts()
	if _, covered := reg.coveringWildcard(host); covered {
		return
	}
	if _, have := reg.Certs[host]; have {
		return
	}
	reg.Certs[host] = certEntry{Issuer: "letsencrypt", Challenge: "http-01"}
	if b.writeState(certsFile, reg) == nil {
		_ = b.applyTLS(ctx)
	}
	_ = acme
}

// certTLS maps the state of a certificate to Route.tls.
func (b *Backend) certTLS(ctx context.Context, host string, e certEntry, acme acmeState) string {
	if !isACME(e.Issuer) {
		return "active"
	}
	switch c := b.certState(ctx, host, e, acme, nil); c.Status {
	case "issued", "renewing":
		return "active"
	case "failed", "expired":
		return "failed"
	}
	return "pending"
}

// routeTLS returns the Route.tls of a host for RouteList: the state of its certificate if the edge manages one,
// else the tunnel rule.
func (b *Backend) routeTLS(ctx context.Context) func(host string) string {
	reg := b.loadCerts()
	acme, _ := b.loadAcme()
	base := b.tlsState()
	cache := map[string]string{}
	return func(host string) string {
		key := host
		if w, ok := reg.coveringWildcard(host); ok {
			if _, own := reg.Certs[host]; !own {
				key = w
			}
		}
		e, ok := reg.Certs[key]
		if !ok || !isACME(e.Issuer) {
			return base
		}
		if v, ok := cache[key]; ok {
			return v
		}
		v := b.certTLS(ctx, key, e, acme)
		cache[key] = v
		return v
	}
}

// ---- status ----

func certDirName(host string) string { return strings.Replace(host, "*", "wildcard_", 1) }

func certPath(host string, staging bool) string {
	d := certDirName(host)
	return caddyDataDir + "/certificates/" + caDir(staging) + "/" + d + "/" + d + ".crt"
}

// certState reads the certificate file of the edge and the Caddy log for the last error. journal may be shared between calls.
func (b *Backend) certState(ctx context.Context, host string, e certEntry, acme acmeState, journal *[]string) ops.EdgeCert {
	c := ops.EdgeCert{Host: host, Issuer: e.Issuer}
	if e.Challenge != "" {
		ch := e.Challenge
		c.Challenge = &ch
	}
	if !isACME(e.Issuer) {
		c.Status = "issued"
		return c
	}
	c.Status = "pending"
	raw, err := b.readFile(ctx, edgeName, certPath(host, e.staging(acme)))
	if err == nil {
		if block, _ := pem.Decode(raw); block != nil {
			if cert, perr := x509.ParseCertificate(block.Bytes); perr == nil {
				nb, na := cert.NotBefore.UTC().Format(time.RFC3339), cert.NotAfter.UTC().Format(time.RFC3339)
				c.NotBefore, c.NotAfter = &nb, &na
				now := time.Now()
				before := time.Duration(acme.RenewBeforeDays) * 24 * time.Hour
				switch {
				case now.After(cert.NotAfter):
					c.Status = "expired"
				case acme.RenewBeforeDays > 0 && now.After(cert.NotAfter.Add(-before)):
					c.Status = "renewing"
				default:
					c.Status = "issued"
				}
			}
		}
	}
	if c.Status != "issued" {
		if journal == nil {
			j := b.caddyJournal(ctx)
			journal = &j
		}
		if le := lastACMEError(*journal, host, acme); le != nil {
			c.LastError = le
			if c.Status == "pending" {
				c.Status = "failed"
			}
		}
	}
	return c
}

// caddyJournal returns the last lines of Caddy's log (bounded).
func (b *Backend) caddyJournal(ctx context.Context) []string {
	r, err := b.exec(ctx, edgeName, []string{"/usr/bin/journalctl", "-u", "caddy", "--no-pager", "-n", "400", "-o", "cat"}, execOpts{})
	if err != nil || r.Code != 0 {
		return nil
	}
	out := r.Stdout
	if len(out) > 256<<10 {
		out = out[len(out)-256<<10:]
	}
	return strings.Split(string(out), "\n")
}

// lastACMEError finds the newest error line of Caddy's JSON log that names host and classifies it.
func lastACMEError(lines []string, host string, acme acmeState) *ops.EdgeCertError {
	for i := len(lines) - 1; i >= 0; i-- {
		l := lines[i]
		if !strings.Contains(l, host) && !strings.Contains(l, strings.TrimPrefix(host, "*.")) {
			continue
		}
		var rec map[string]any
		if json.Unmarshal([]byte(l), &rec) != nil {
			continue
		}
		lvl, _ := rec["level"].(string)
		if lvl != "error" && lvl != "warn" {
			continue
		}
		msg, _ := rec["msg"].(string)
		errText, _ := rec["error"].(string)
		text := strings.TrimSpace(msg + " " + errText)
		if text == "" || !relevantACME(text) {
			continue
		}
		return &ops.EdgeCertError{Code: ClassifyACMEError(text), Detail: redact(text, acme)}
	}
	return nil
}

func relevantACME(t string) bool {
	t = strings.ToLower(t)
	for _, k := range []string{"acme", "certificate", "challenge", "obtain", "dns", "renew"} {
		if strings.Contains(t, k) {
			return true
		}
	}
	return false
}

// ClassifyACMEError maps the text of a failed issuance to one of the codes of edge.cert.status.
func ClassifyACMEError(t string) string {
	l := strings.ToLower(t)
	has := func(k ...string) bool {
		for _, s := range k {
			if strings.Contains(l, s) {
				return true
			}
		}
		return false
	}
	switch {
	case has("ratelimited", "rate limit", "too many certificates", "too many failed"):
		return "acme.rate_limited"
	case has("caa record", "caa:", "urn:ietf:params:acme:error:caa"):
		return "acme.caa_forbids"
	case has("_acme-challenge", "dns-01", "dns01", "cloudflare", "libdns", "presenting for challenge", "cleaning up challenge", "txt record"):
		return "acme.dns01_failed"
	case has("nxdomain", "no valid a records", "no valid aaaa", "no valid ip addresses", "dns problem"):
		return "acme.dns_not_pointing"
	case has("timeout during connect", "connection refused", "connection reset", "no route to host", "i/o timeout", "firewall"):
		return "acme.unreachable"
	case has("unauthorized", "incorrect validation", "invalid response from"):
		return "acme.unauthorized"
	}
	return "acme.other"
}

// EdgeCertStatus lists the certificates of the edge (read only).
func (b *Backend) EdgeCertStatus(ctx context.Context, a ops.EdgeCertStatusArgs) (ops.EdgeCertStatusResult, error) {
	res := ops.EdgeCertStatusResult{Certs: []ops.EdgeCert{}}
	reg := b.loadCerts()
	acme, _ := b.loadAcme()
	if !b.edgeRunning(ctx) {
		if a.Host != nil {
			return res, nil
		}
		return res, nil
	}
	hosts := []string{}
	switch {
	case a.Host == nil:
		for h := range reg.Certs {
			hosts = append(hosts, h)
		}
	default:
		h := *a.Host
		if _, ok := reg.Certs[h]; ok {
			hosts = append(hosts, h)
		} else if w, ok := reg.coveringWildcard(h); ok {
			hosts = append(hosts, w)
		}
	}
	sort.Strings(hosts)
	var journal []string
	haveJournal := false
	for _, h := range hosts {
		e := reg.Certs[h]
		if isACME(e.Issuer) && !haveJournal {
			journal, haveJournal = b.caddyJournal(ctx), true
		}
		res.Certs = append(res.Certs, b.certState(ctx, h, e, acme, &journal))
	}
	return res, nil
}

// EdgeCertRenew asks Caddy to take up a name that has no valid certificate yet. A rate limit that the issuer reported
// is respected: nothing is sent while the last error says so.
func (b *Backend) EdgeCertRenew(ctx context.Context, a ops.EdgeCertRenewArgs) (ops.EdgeCertRenewResult, error) {
	if _, err := b.edgeReady(ctx); err != nil {
		return ops.EdgeCertRenewResult{}, err
	}
	reg := b.loadCerts()
	e, ok := reg.Certs[a.Host]
	if !ok || !isACME(e.Issuer) {
		return ops.EdgeCertRenewResult{}, ops.Errorf(ops.CodeRouteNotFound, "certificate '%s' not found", a.Host)
	}
	acme, _ := b.loadAcme()
	cur := b.certState(ctx, a.Host, e, acme, nil)
	if cur.LastError != nil && cur.LastError.Code == "acme.rate_limited" {
		return ops.EdgeCertRenewResult{}, ops.Errorf(ops.CodeACMERateLimited, "the issuer limits requests for this name; try again later")
	}
	if err := b.applyTLS(ctx); err != nil {
		return ops.EdgeCertRenewResult{}, err
	}
	return ops.EdgeCertRenewResult{Status: b.certState(ctx, a.Host, e, acme, nil).Status}, nil
}

// EdgeCertDelete removes a certificate name and its files (idempotent).
func (b *Backend) EdgeCertDelete(ctx context.Context, a ops.EdgeCertDeleteArgs) (ops.Empty, error) {
	if _, err := b.edgeReady(ctx); err != nil {
		return ops.Empty{}, err
	}
	reg := b.loadCerts()
	e, ok := reg.Certs[a.Host]
	if !ok {
		return ops.Empty{}, nil
	}
	acme, _ := b.loadAcme()
	if err := b.certForget(ctx, a.Host); err != nil {
		return ops.Empty{}, err
	}
	if isACME(e.Issuer) {
		dir := caddyDataDir + "/certificates/" + caDir(e.staging(acme)) + "/" + certDirName(a.Host)
		_, _ = b.exec(ctx, edgeName, []string{"/usr/bin/rm", "-rf", "--", dir}, execOpts{})
	}
	return ops.Empty{}, nil
}

// migrateGeneratedAccountKey: an older nexusd generated an account key itself and handed it to Caddy, which only looks
// such a key up and never registers it, so no certificate was ever issued (real VPS 2026-12-03). At start the key is
// dropped and the environment and the TLS app are written again: Caddy then registers its own account.
func (b *Backend) migrateGeneratedAccountKey(ctx context.Context) error {
	st, ok := b.loadAcme()
	if !ok || st.KeyImported || st.AccountKeyPEM == "" {
		return nil
	}
	prev := st
	prev.EnvHash = "" // the file may not match the stored hash (v0.1.13 dropped the key first and Caddy did not start)
	next := st
	next.AccountKeyPEM = ""
	_, err := b.switchAcme(ctx, prev, next)
	return err
}
