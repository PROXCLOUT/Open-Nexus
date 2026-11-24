package ops

import (
	"encoding/base64"
	"net/netip"
	"regexp"
	"strconv"
	"strings"
)

// DNS (contracts/nexusd-ops.md, "DNS (PowerDNS in p-dns)"): zones and RRsets
// are the desired state of the control plane; nexusd writes them to the
// PowerDNS HTTP API of the cell p-dns. Validation lives here, once, so that
// the fake and the incus backend accept and reject exactly the same input.

// Error codes of the DNS ops.
const (
	CodeDNSZoneNotFound  = "dns.zone_not_found"
	CodeDNSZoneExists    = "dns.zone_exists"
	CodeDNSRecordInvalid = "dns.record_invalid"
)

// Limits of the DNS ops.
const (
	MaxDNSRRsets        = 100
	MaxDNSRecords       = 50
	MaxDNSNameservers   = 8
	MaxDNSAddresses     = 16
	MinDNSTTL           = 30
	MaxDNSTTL           = 86400
	MaxDNSTXTPart       = 255
	MaxDNSTXTRecordSize = 4096
)

var (
	zoneLabel    = regexp.MustCompile(`^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$`)
	dnsNameLabel = regexp.MustCompile(`^_?[a-z0-9]([a-z0-9_-]{0,61}[a-z0-9])?$`)
	dnsKeyName   = regexp.MustCompile(`^[a-z0-9][a-z0-9_-]{0,62}$`)
	dnsTXTPart   = regexp.MustCompile(`^"(?:[^"\\\x00-\x1f\x7f]|\\["\\])*"$`)
	dnsCAA       = regexp.MustCompile(`^(0|128) (issue|issuewild|iodef) "[^"\\\x00-\x1f\x7f]{0,255}"$`)
	dnsNumber    = regexp.MustCompile(`^(0|[1-9][0-9]{0,4})$`)

	// dnsStatus maps the DNS error codes to HTTP statuses (Error.Status consults it).
	dnsStatus = map[string]int{CodeDNSZoneNotFound: 404, CodeDNSZoneExists: 409, CodeDNSRecordInvalid: 400}
)

// DNSRRTypes are the record types of dns.record.set; delete additionally names SOA to refuse it.
var DNSRRTypes = map[string]bool{"A": true, "AAAA": true, "CNAME": true, "MX": true, "TXT": true, "SRV": true, "CAA": true, "NS": true}

func recordInvalid(i int, format string, a ...any) error {
	e := Errorf(CodeDNSRecordInvalid, format, a...)
	e.Params = map[string]any{"rrset": i}
	return e
}

// dnsHost checks a lowercase host name with at least two labels (zones, name servers, targets); no trailing dot.
func dnsHost(s string) bool {
	if len(s) == 0 || len(s) > 253 || !strings.Contains(s, ".") {
		return false
	}
	for _, l := range strings.Split(s, ".") {
		if !zoneLabel.MatchString(l) {
			return false
		}
	}
	return true
}

// dnsTarget accepts a target with or without the trailing dot and returns it without.
func dnsTarget(s string) (string, bool) {
	s = strings.TrimSuffix(s, ".")
	return s, dnsHost(s)
}

// dnsName checks the owner name of an RRset: the zone itself or a name below it; `*` only as the first label; `_` labels allowed.
func dnsName(zone, name string) bool {
	if name == zone {
		return true
	}
	if !strings.HasSuffix(name, "."+zone) || len(name) > 253 {
		return false
	}
	rel := strings.TrimSuffix(name, "."+zone)
	for i, l := range strings.Split(rel, ".") {
		if l == "*" && i == 0 {
			continue
		}
		if !dnsNameLabel.MatchString(l) {
			return false
		}
	}
	return true
}

func dnsIP(s string, v4only bool) bool {
	a, err := netip.ParseAddr(s)
	return err == nil && a.String() == s && !a.Is4In6() && (!v4only || a.Is4()) && !a.IsUnspecified()
}

func dnsAnyIP(s string) bool { return dnsIP(s, false) }

func atoi(s string) int { n, _ := strconv.Atoi(s); return n }

// DNSRecordContent validates one record of an RRset of the given type and returns the canonical content
// (targets with trailing dot), the form PowerDNS stores. ok is false if the content is invalid.
func DNSRecordContent(typ, c string) (string, bool) {
	switch typ {
	case "A":
		return c, dnsIP(c, true)
	case "AAAA":
		a, err := netip.ParseAddr(strings.ToLower(c))
		return a.String(), err == nil && a.Is6() && !a.Is4In6() && !a.IsUnspecified()
	case "CNAME", "NS":
		h, ok := dnsTarget(c)
		return h + ".", ok
	case "MX":
		f := strings.Split(c, " ")
		if len(f) != 2 || !dnsNumber.MatchString(f[0]) || atoi(f[0]) > 65535 {
			return "", false
		}
		h, ok := dnsTarget(f[1])
		return f[0] + " " + h + ".", ok
	case "SRV":
		f := strings.Split(c, " ")
		if len(f) != 4 || !dnsNumber.MatchString(f[0]) || !dnsNumber.MatchString(f[1]) || !dnsNumber.MatchString(f[2]) ||
			atoi(f[0]) > 65535 || atoi(f[1]) > 65535 || atoi(f[2]) > 65535 {
			return "", false
		}
		if f[3] == "." {
			return strings.Join(f, " "), atoi(f[2]) == 0 // port 0 = "service not available"
		}
		h, ok := dnsTarget(f[3])
		return strings.Join(f[:3], " ") + " " + h + ".", ok && atoi(f[2]) >= 1
	case "CAA":
		return c, dnsCAA.MatchString(c)
	case "TXT":
		return dnsTXT(c)
	}
	return "", false
}

// dnsTXT accepts one or more quoted parts separated by single spaces, each at most 255 bytes of content.
func dnsTXT(c string) (string, bool) {
	if len(c) < 2 || len(c) > MaxDNSTXTRecordSize {
		return "", false
	}
	// split between a closing and an opening quote: `" "`, not escaped quotes
	var parts []string
	start := 0
	for i := 0; i+2 < len(c); i++ {
		if c[i] == '"' && c[i+1] == ' ' && c[i+2] == '"' && !dnsEscaped(c, i) {
			parts = append(parts, c[start:i+1])
			start = i + 2
		}
	}
	parts = append(parts, c[start:])
	for _, p := range parts {
		if !dnsTXTPart.MatchString(p) {
			return "", false
		}
		n := 0
		for i := 1; i < len(p)-1; i++ {
			if p[i] == '\\' {
				i++
			}
			n++
		}
		if n > MaxDNSTXTPart {
			return "", false
		}
	}
	return c, true
}

// dnsEscaped reports whether the byte at i is preceded by an odd number of backslashes.
func dnsEscaped(s string, i int) bool {
	n := 0
	for j := i - 1; j >= 0 && s[j] == '\\'; j-- {
		n++
	}
	return n%2 == 1
}

// DNSRRset is a record set of dns.record.set.
type DNSRRset struct {
	Name    string   `json:"name"`
	Type    string   `json:"type"`
	TTL     int      `json:"ttl"`
	Records []string `json:"records"`
}

// DNSRRsetRef names a record set of dns.record.delete.
type DNSRRsetRef struct {
	Name string `json:"name"`
	Type string `json:"type"`
}

// DNSDSRecord is a DS record of a DNSSEC zone.
type DNSDSRecord struct {
	KeyTag     int    `json:"keyTag"`
	Algorithm  int    `json:"algorithm"`
	DigestType int    `json:"digestType"`
	Digest     string `json:"digest"`
}

// DNSSECState is the DNSSEC state of a zone.
type DNSSECState struct {
	Status    string        `json:"status"` // off | active
	DSRecords []DNSDSRecord `json:"dsRecords"`
}

// DNSZoneSetArgs are the arguments of dns.zone.set.
type DNSZoneSetArgs struct {
	Zone        string   `json:"zone"`
	Kind        string   `json:"kind"`
	Nameservers []string `json:"nameservers"`
	SOAContact  string   `json:"soaContact"`
	DefaultTTL  int      `json:"defaultTtl"`
	DNSSEC      bool     `json:"dnssec"`
	Masters     []string `json:"masters,omitempty"`
	Notify      []string `json:"notify,omitempty"`
	TSIGKey     string   `json:"tsigKey,omitempty"`
}

func dnsIPList(name string, l []string, max int) error {
	if len(l) > max {
		return invalid("%s: at most %d addresses", name, max)
	}
	seen := map[string]bool{}
	for _, ip := range l {
		if !dnsAnyIP(ip) || seen[ip] {
			return invalid("%s must be distinct, canonical IP addresses", name)
		}
		seen[ip] = true
	}
	return nil
}

// Validate checks zone, kind, name servers, contact, TTL and the secondary/notify settings.
func (a DNSZoneSetArgs) Validate() error {
	if !dnsHost(a.Zone) {
		return invalid("zone must be a lowercase host name without trailing dot")
	}
	if a.Kind != "primary" && a.Kind != "secondary" {
		return invalid("kind must be primary or secondary")
	}
	if n := len(a.Nameservers); n < 1 || n > MaxDNSNameservers {
		return invalid("nameservers: 1-%d host names", MaxDNSNameservers)
	}
	seen := map[string]bool{}
	for _, ns := range a.Nameservers {
		if !dnsHost(ns) || seen[ns] {
			return invalid("nameservers must be distinct lowercase host names without trailing dot")
		}
		seen[ns] = true
	}
	if !dnsHost(a.SOAContact) {
		return invalid("soaContact must be a host name (the mailbox with a dot instead of @)")
	}
	if a.DefaultTTL < MinDNSTTL || a.DefaultTTL > MaxDNSTTL {
		return invalid("defaultTtl must be %d-%d", MinDNSTTL, MaxDNSTTL)
	}
	if err := dnsIPList("masters", a.Masters, MaxDNSAddresses); err != nil {
		return err
	}
	if err := dnsIPList("notify", a.Notify, MaxDNSAddresses); err != nil {
		return err
	}
	if a.TSIGKey != "" && !dnsKeyName.MatchString(a.TSIGKey) {
		return invalid("tsigKey is not a valid key name")
	}
	if a.Kind == "secondary" {
		if len(a.Masters) == 0 || a.TSIGKey == "" {
			return invalid("a secondary zone needs masters and a tsigKey (transfers only with TSIG)")
		}
		if len(a.Notify) > 0 {
			return invalid("a secondary zone does not notify")
		}
		if a.DNSSEC {
			return invalid("dnssec of a secondary zone comes from the primary")
		}
	} else if len(a.Masters) > 0 {
		return invalid("masters belong to secondary zones")
	}
	return nil
}

// DNSZoneSetResult is the result of dns.zone.set.
type DNSZoneSetResult struct {
	Zone   string      `json:"zone"`
	Serial int64       `json:"serial"`
	DNSSEC DNSSECState `json:"dnssec"`
}

// DNSZoneRef is the argument of dns.zone.delete.
type DNSZoneRef struct {
	Zone string `json:"zone"`
}

// Validate checks the zone name.
func (a DNSZoneRef) Validate() error {
	if !dnsHost(a.Zone) {
		return invalid("zone must be a lowercase host name without trailing dot")
	}
	return nil
}

// DNSZoneStatusArgs are the arguments of dns.zone.status.
type DNSZoneStatusArgs struct {
	Zone string `json:"zone,omitempty"`
}

// Validate checks the optional zone name.
func (a DNSZoneStatusArgs) Validate() error {
	if a.Zone != "" && !dnsHost(a.Zone) {
		return invalid("zone must be a lowercase host name without trailing dot")
	}
	return nil
}

// DNSZoneState is one zone of dns.zone.status.
type DNSZoneState struct {
	Zone           string  `json:"zone"`
	Kind           string  `json:"kind"`
	Serial         int64   `json:"serial"`
	DNSSEC         string  `json:"dnssec"` // off | active
	LastNotifyAt   *string `json:"lastNotifyAt"`
	LastTransferAt *string `json:"lastTransferAt"`
	LagSeconds     *int64  `json:"lagSeconds"`
}

// DNSZoneStatusResult is the result of dns.zone.status.
type DNSZoneStatusResult struct {
	Zones []DNSZoneState `json:"zones"`
}

// DNSRecordSetArgs are the arguments of dns.record.set.
type DNSRecordSetArgs struct {
	Zone   string     `json:"zone"`
	RRsets []DNSRRset `json:"rrsets"`
}

// Validate checks every RRset: name inside the zone, type, TTL, content per type.
func (a DNSRecordSetArgs) Validate() error {
	if !dnsHost(a.Zone) {
		return invalid("zone must be a lowercase host name without trailing dot")
	}
	if n := len(a.RRsets); n < 1 || n > MaxDNSRRsets {
		return invalid("rrsets: 1-%d entries", MaxDNSRRsets)
	}
	seen := map[string]bool{}
	for i, r := range a.RRsets {
		if !DNSRRTypes[r.Type] {
			return recordInvalid(i, "type must be one of A, AAAA, CNAME, MX, TXT, SRV, CAA, NS")
		}
		if !dnsName(a.Zone, r.Name) {
			return recordInvalid(i, "name must be the zone or a name below it (lowercase, no trailing dot)")
		}
		if seen[r.Name+"/"+r.Type] {
			return recordInvalid(i, "the same name and type twice in one call")
		}
		seen[r.Name+"/"+r.Type] = true
		if r.TTL < MinDNSTTL || r.TTL > MaxDNSTTL {
			return recordInvalid(i, "ttl must be %d-%d", MinDNSTTL, MaxDNSTTL)
		}
		if n := len(r.Records); n < 1 || n > MaxDNSRecords {
			return recordInvalid(i, "records: 1-%d entries (use dns.record.delete to remove a set)", MaxDNSRecords)
		}
		if r.Type == "CNAME" && (len(r.Records) != 1 || r.Name == a.Zone) {
			return recordInvalid(i, "a CNAME is a single record and never at the zone apex")
		}
		dup := map[string]bool{}
		for _, c := range r.Records {
			canon, ok := DNSRecordContent(r.Type, c)
			if !ok || dup[canon] {
				return recordInvalid(i, "invalid or duplicate %s record", r.Type)
			}
			dup[canon] = true
		}
	}
	return nil
}

// DNSRecordDeleteArgs are the arguments of dns.record.delete.
type DNSRecordDeleteArgs struct {
	Zone   string        `json:"zone"`
	RRsets []DNSRRsetRef `json:"rrsets"`
}

// Validate checks the names; SOA and the NS set at the apex cannot be deleted.
func (a DNSRecordDeleteArgs) Validate() error {
	if !dnsHost(a.Zone) {
		return invalid("zone must be a lowercase host name without trailing dot")
	}
	if n := len(a.RRsets); n < 1 || n > MaxDNSRRsets {
		return invalid("rrsets: 1-%d entries", MaxDNSRRsets)
	}
	seen := map[string]bool{}
	for i, r := range a.RRsets {
		if !DNSRRTypes[r.Type] && r.Type != "SOA" {
			return recordInvalid(i, "type must be one of A, AAAA, CNAME, MX, TXT, SRV, CAA, NS")
		}
		if !dnsName(a.Zone, r.Name) {
			return recordInvalid(i, "name must be the zone or a name below it (lowercase, no trailing dot)")
		}
		if r.Type == "SOA" || (r.Type == "NS" && r.Name == a.Zone) {
			return recordInvalid(i, "the SOA and the NS set at the apex cannot be deleted")
		}
		if seen[r.Name+"/"+r.Type] {
			return recordInvalid(i, "the same name and type twice in one call")
		}
		seen[r.Name+"/"+r.Type] = true
	}
	return nil
}

// DNSRecordResult is the result of dns.record.set and dns.record.delete.
type DNSRecordResult struct {
	Zone   string `json:"zone"`
	Serial int64  `json:"serial"`
}

// DNSSecondarySetArgs are the arguments of dns.secondary.set.
type DNSSecondarySetArgs struct {
	TSIGKeyName   string   `json:"tsigKeyName"`
	TSIGSecret    string   `json:"tsigSecret"`
	Algorithm     string   `json:"algorithm"`
	AllowAxfrFrom []string `json:"allowAxfrFrom"`
	NotifyTo      []string `json:"notifyTo"`
}

// Validate checks key name, base64 secret (16-128 bytes), algorithm, the CIDRs (no wildcard prefixes) and the notify addresses.
func (a DNSSecondarySetArgs) Validate() error {
	if !dnsKeyName.MatchString(a.TSIGKeyName) {
		return invalid("tsigKeyName is not a valid key name")
	}
	raw, err := base64.StdEncoding.DecodeString(a.TSIGSecret)
	if err != nil || len(raw) < 16 || len(raw) > 128 {
		return invalid("tsigSecret must be Base64 of 16-128 bytes")
	}
	if a.Algorithm != "hmac-sha256" {
		return invalid("algorithm must be hmac-sha256")
	}
	if n := len(a.AllowAxfrFrom); n < 1 || n > MaxDNSAddresses {
		return invalid("allowAxfrFrom: 1-%d CIDRs", MaxDNSAddresses)
	}
	for _, c := range a.AllowAxfrFrom {
		p, err := netip.ParsePrefix(c)
		if err != nil || p.String() != c || p != p.Masked() || p.Addr().Is4In6() || (p.Addr().Is4() && p.Bits() < 16) || (p.Addr().Is6() && p.Bits() < 48) {
			return invalid("allowAxfrFrom: canonical CIDRs, at least /16 (IPv4) or /48 (IPv6)")
		}
	}
	return dnsIPList("notifyTo", a.NotifyTo, MaxDNSAddresses)
}

// DNSSecondarySetResult is the result of dns.secondary.set.
type DNSSecondarySetResult struct {
	TSIGKeyName string `json:"tsigKeyName"`
	AppliedAt   string `json:"appliedAt"`
}

func init() {
	zoneRes := func(z func(any) string) func(any) (string, string) {
		return func(a any) (string, string) { return "dns_zone", z(a) }
	}
	def[DNSZoneSetArgs]("dns.zone.set", Spec{Resource: zoneRes(func(a any) string { return a.(DNSZoneSetArgs).Zone })})
	def[DNSZoneRef]("dns.zone.delete", Spec{Resource: zoneRes(func(a any) string { return a.(DNSZoneRef).Zone }), Destructive: func(any) bool { return true }})
	def[DNSZoneStatusArgs]("dns.zone.status", Spec{Resource: zoneRes(func(a any) string { return a.(DNSZoneStatusArgs).Zone })})
	def[DNSRecordSetArgs]("dns.record.set", Spec{Resource: zoneRes(func(a any) string { return a.(DNSRecordSetArgs).Zone })})
	def[DNSRecordDeleteArgs]("dns.record.delete", Spec{Resource: zoneRes(func(a any) string { return a.(DNSRecordDeleteArgs).Zone }), Destructive: func(any) bool { return true }})
	def[DNSSecondarySetArgs]("dns.secondary.set", Spec{Resource: func(any) (string, string) { return "cell", "p-dns" }})
	readOnly["dns.zone.status"] = true
}
