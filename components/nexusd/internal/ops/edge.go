package ops

import (
	"encoding/pem"
	"regexp"
	"strings"
)

// Edge certificates and ACME (contracts/nexusd-ops.md, "Edge (Caddy in p-edge)"): edge.route.set, edge.cert.status,
// edge.cert.renew, edge.cert.delete, edge.acme.set, edge.acme.dns01.set. edge.cert.custom.set is not implemented by any backend yet.
// The Cloudflare API token and the ACME account key are secrets: they are only ever decoded here and written by the
// backend into a 0600 file; no event, error or result repeats them.

// Limits and error codes of the edge certificate operations.
const (
	MaxRenewBeforeDays       = 60
	CodeACMENotConfigured    = "acme.not_configured"
	CodeACMERateLimited      = "acme.rate_limited"
	CodeChallengeUnavailable = "route.challenge_unavailable"
	CodeImageUnverified      = "platform.image_unverified"
)

// ACME error classes of edge.cert.status (`lastError.code`).
var ACMEErrorCodes = []string{
	"acme.dns_not_pointing", "acme.rate_limited", "acme.caa_forbids", "acme.dns01_failed", "acme.unauthorized", "acme.unreachable", "acme.other",
}

var (
	edgeAcmeEmail = regexp.MustCompile(`^[A-Za-z0-9._%+-]{1,64}@[A-Za-z0-9.-]{1,190}\.[A-Za-z]{2,24}$`)
	edgeCFToken   = regexp.MustCompile(`^[A-Za-z0-9_-]{20,256}$`)
)

// EdgeTLS is the certificate wish of edge.route.set.
type EdgeTLS struct {
	Issuer    string  `json:"issuer"` // letsencrypt | letsencrypt-staging | custom | cloudflare-origin | none
	Challenge *string `json:"challenge"`
	Wildcard  bool    `json:"wildcard"`
}

// EdgeRouteSetArgs are the arguments of edge.route.set. `service:"-"` with `port:0` (cell `p-edge`) reserves only a
// certificate (server domains, ADR-0019); every other combination is a route as with route.set.
type EdgeRouteSetArgs struct {
	Host    string  `json:"host"`
	Cell    string  `json:"cell"`
	Service string  `json:"service"`
	Port    int     `json:"port"`
	TLS     EdgeTLS `json:"tls"`
}

// CertOnly reports whether the call reserves a certificate without a route.
func (a EdgeRouteSetArgs) CertOnly() bool { return a.Service == "-" && a.Port == 0 }

// ValidCertHost checks a certificate name: a host name or `*.<host>` (one level, at least two labels behind the star).
func ValidCertHost(s string) error {
	if rest, ok := strings.CutPrefix(s, "*."); ok {
		if strings.Count(rest, ".") < 1 {
			return invalid("a wildcard needs a domain with at least two labels")
		}
		return ValidHost(rest)
	}
	return ValidHost(s)
}

// Validate checks host, target and certificate wish.
func (a EdgeRouteSetArgs) Validate() error {
	if err := ValidCertHost(a.Host); err != nil {
		return err
	}
	wild := strings.HasPrefix(a.Host, "*.")
	if a.CertOnly() {
		if a.Cell != "p-edge" {
			return invalid("a certificate-only entry names the cell p-edge")
		}
		if a.TLS.Issuer == "none" {
			return invalid("a certificate-only entry needs an issuer")
		}
	} else {
		if wild {
			return invalid("a wildcard host only reserves a certificate (service \"-\", port 0)")
		}
		if err := (RouteSetArgs{Host: a.Host, Cell: a.Cell, Service: a.Service, Port: a.Port}).Validate(); err != nil {
			return err
		}
	}
	switch a.TLS.Issuer {
	case "letsencrypt", "letsencrypt-staging", "custom", "cloudflare-origin", "none":
	default:
		return invalid("tls.issuer must be letsencrypt, letsencrypt-staging, custom, cloudflare-origin or none")
	}
	if a.TLS.Challenge != nil && *a.TLS.Challenge != "http-01" && *a.TLS.Challenge != "dns-01" {
		return invalid("tls.challenge must be http-01, dns-01 or null")
	}
	if a.TLS.Wildcard != wild {
		return invalid("tls.wildcard must be true exactly for a *.<domain> host")
	}
	acme := a.TLS.Issuer == "letsencrypt" || a.TLS.Issuer == "letsencrypt-staging"
	if !acme && a.TLS.Challenge != nil {
		return invalid("tls.challenge is only for the issuers letsencrypt and letsencrypt-staging")
	}
	if wild && (!acme || (a.TLS.Challenge != nil && *a.TLS.Challenge != "dns-01")) {
		return invalid("a wildcard certificate needs an ACME issuer and the challenge dns-01")
	}
	return nil
}

// EdgeCertStatusArgs are the arguments of edge.cert.status (host: a single certificate name).
type EdgeCertStatusArgs struct {
	Host *string `json:"host,omitempty"`
}

// Validate checks the host.
func (a EdgeCertStatusArgs) Validate() error {
	if a.Host != nil {
		return ValidCertHost(*a.Host)
	}
	return nil
}

// EdgeCertError is the last error of a certificate; Detail is a short text without secrets and without request data.
type EdgeCertError struct {
	Code   string `json:"code"`
	Detail string `json:"detail"`
}

// EdgeCert is the state of one certificate.
type EdgeCert struct {
	Host      string         `json:"host"`
	Issuer    string         `json:"issuer"`
	Challenge *string        `json:"challenge"`
	Status    string         `json:"status"` // pending | issued | renewing | failed | expired
	NotBefore *string        `json:"notBefore"`
	NotAfter  *string        `json:"notAfter"`
	LastError *EdgeCertError `json:"lastError"`
}

// EdgeCertStatusResult is the result of edge.cert.status.
type EdgeCertStatusResult struct {
	Certs []EdgeCert `json:"certs"`
}

// EdgeCertRenewArgs are the arguments of edge.cert.renew.
type EdgeCertRenewArgs struct {
	Host string `json:"host"`
}

// Validate checks the host.
func (a EdgeCertRenewArgs) Validate() error { return ValidCertHost(a.Host) }

// EdgeCertRenewResult is the result of edge.cert.renew.
type EdgeCertRenewResult struct {
	Status string `json:"status"`
}

// EdgeCertDeleteArgs are the arguments of edge.cert.delete.
type EdgeCertDeleteArgs struct {
	Host string `json:"host"`
}

// Validate checks the host.
func (a EdgeCertDeleteArgs) Validate() error { return ValidCertHost(a.Host) }

// EdgeDNS01 names the DNS-01 provider. Provider null switches DNS-01 off.
type EdgeDNS01 struct {
	Provider *string `json:"provider"` // cloudflare | pdns | null
	APIToken string  `json:"apiToken,omitempty"`
}

// EdgeAcmeSetArgs are the arguments of edge.acme.set.
type EdgeAcmeSetArgs struct {
	Email           string     `json:"email"`
	Staging         bool       `json:"staging"`
	AccountKeyPEM   string     `json:"accountKeyPem,omitempty"`
	DNS01           *EdgeDNS01 `json:"dns01,omitempty"` // omitted: the stored provider and token stay; {provider:null} removes them
	RenewBeforeDays int        `json:"renewBeforeDays"`
}

// Validate checks the account and the provider; secrets are checked for shape, never echoed.
func (a EdgeAcmeSetArgs) Validate() error {
	if !edgeAcmeEmail.MatchString(a.Email) {
		return invalid("invalid email")
	}
	if a.RenewBeforeDays < 1 || a.RenewBeforeDays > MaxRenewBeforeDays {
		return invalid("renewBeforeDays must be 1-%d", MaxRenewBeforeDays)
	}
	if a.AccountKeyPEM != "" && !validKeyPEM(a.AccountKeyPEM) {
		return invalid("accountKeyPem must be a PEM private key")
	}
	if a.DNS01 != nil {
		return a.DNS01.validate("dns01.")
	}
	return nil
}

// validate checks a provider and token pair; the token is checked for shape, never echoed. field names it in errors.
func (d EdgeDNS01) validate(field string) error {
	switch {
	case d.Provider == nil:
		if d.APIToken != "" {
			return invalid("%sapiToken without a provider", field)
		}
	case *d.Provider == "cloudflare":
		if d.APIToken != "" && !edgeCFToken.MatchString(d.APIToken) {
			return invalid("invalid %sapiToken", field)
		}
	case *d.Provider == "pdns":
		if d.APIToken != "" {
			return invalid("the pdns provider takes no apiToken (it uses the local key of p-dns)")
		}
	default:
		return invalid("%sprovider must be cloudflare, pdns or null", field)
	}
	return nil
}

// EdgeAcmeDNS01SetArgs are the arguments of edge.acme.dns01.set: only the DNS-01 provider of the existing ACME state.
type EdgeAcmeDNS01SetArgs struct {
	Provider *string `json:"provider"` // cloudflare | null
	APIToken string  `json:"apiToken,omitempty"`
}

// Validate refuses pdns (the edge Caddy has no PowerDNS module) and malformed tokens.
func (a EdgeAcmeDNS01SetArgs) Validate() error {
	if a.Provider != nil && *a.Provider == "pdns" {
		return invalid("dns01.provider pdns is not available on this edge")
	}
	return EdgeDNS01(a).validate("")
}

// EdgeAcmeSetResult is the result of edge.acme.set.
type EdgeAcmeSetResult struct {
	AccountKeyFingerprint string `json:"accountKeyFingerprint"`
}

func init() {
	certRes := func(host string) (string, string) { return "edge_cert", host }
	def[EdgeRouteSetArgs]("edge.route.set", Spec{Resource: func(a any) (string, string) { return certRes(a.(EdgeRouteSetArgs).Host) }})
	def[EdgeCertStatusArgs]("edge.cert.status", Spec{Resource: func(a any) (string, string) {
		if h := a.(EdgeCertStatusArgs).Host; h != nil {
			return certRes(*h)
		}
		return certRes("")
	}})
	def[EdgeCertRenewArgs]("edge.cert.renew", Spec{Resource: func(a any) (string, string) { return certRes(a.(EdgeCertRenewArgs).Host) }})
	def[EdgeCertDeleteArgs]("edge.cert.delete", Spec{Resource: func(a any) (string, string) { return certRes(a.(EdgeCertDeleteArgs).Host) }})
	def[EdgeAcmeSetArgs]("edge.acme.set", Spec{Resource: func(any) (string, string) { return "edge_acme", "" }})
	def[EdgeAcmeDNS01SetArgs]("edge.acme.dns01.set", Spec{Resource: func(any) (string, string) { return "edge_acme", "" }})
	readOnly["edge.cert.status"] = true
}

func init() {
	securityStatus[CodeACMENotConfigured] = 409
	securityStatus[CodeACMERateLimited] = 409
	securityStatus[CodeChallengeUnavailable] = 400
	securityStatus[CodeImageUnverified] = 400
}

// validKeyPEM accepts exactly one PEM private key block in canonical form: no text around it, no headers, base64 lines of 64
// characters. The key ends up inside a quoted line of an environment file, so nothing but the canonical encoding may pass.
func validKeyPEM(s string) bool {
	if len(s) > 8<<10 {
		return false
	}
	block, rest := pem.Decode([]byte(s))
	if block == nil || strings.TrimSpace(string(rest)) != "" || len(block.Headers) != 0 || !strings.HasSuffix(block.Type, "PRIVATE KEY") {
		return false
	}
	return strings.TrimSpace(s) == strings.TrimSpace(string(pem.EncodeToMemory(block)))
}
