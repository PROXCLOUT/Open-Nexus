package ops

import (
	"encoding/json"
	"strings"
	"testing"
)

func decodeDNS(t *testing.T, op, raw string) *Error {
	t.Helper()
	_, e := Specs[op].Decode([]byte(raw))
	return e
}

func rrsetArgs(name, typ string, ttl int, records ...string) string {
	b, _ := json.Marshal(map[string]any{"zone": "example.com", "rrsets": []DNSRRset{{Name: name, Type: typ, TTL: ttl, Records: records}}})
	return string(b)
}

func TestDNSRecordContent(t *testing.T) {
	ok := []struct{ typ, in, canon string }{
		{"A", "192.0.2.1", "192.0.2.1"},
		{"AAAA", "2001:DB8::1", "2001:db8::1"},
		{"CNAME", "www.example.com", "www.example.com."},
		{"CNAME", "www.example.com.", "www.example.com."},
		{"NS", "ns1.example.net.", "ns1.example.net."},
		{"MX", "10 mail.example.com.", "10 mail.example.com."},
		{"MX", "0 mail.example.com", "0 mail.example.com."},
		{"SRV", "10 5 5060 sip.example.com", "10 5 5060 sip.example.com."},
		{"SRV", "0 0 0 .", "0 0 0 ."},
		{"CAA", `0 issue "letsencrypt.org"`, `0 issue "letsencrypt.org"`},
		{"CAA", `128 iodef "mailto:a@example.com"`, `128 iodef "mailto:a@example.com"`},
		{"TXT", `"v=spf1 mx -all"`, `"v=spf1 mx -all"`},
		{"TXT", `"` + strings.Repeat("a", 255) + `" "` + strings.Repeat("b", 255) + `"`, `"` + strings.Repeat("a", 255) + `" "` + strings.Repeat("b", 255) + `"`},
		{"TXT", `"a \" quote \\ slash"`, `"a \" quote \\ slash"`},
	}
	for _, c := range ok {
		got, valid := DNSRecordContent(c.typ, c.in)
		if !valid || got != c.canon {
			t.Errorf("%s %q: got %q valid=%v", c.typ, c.in, got, valid)
		}
	}
	bad := []struct{ typ, in string }{
		{"A", "2001:db8::1"}, {"A", "0.0.0.0"}, {"A", "192.0.2.01"}, {"A", " 192.0.2.1"},
		{"AAAA", "192.0.2.1"}, {"AAAA", "::ffff:192.0.2.1"}, {"AAAA", "::"},
		{"CNAME", "Www.example.com"}, {"CNAME", "localhost"}, {"CNAME", "a b.example.com"},
		{"MX", "mail.example.com"}, {"MX", "70000 mail.example.com"}, {"MX", "10  mail.example.com"}, {"MX", "-1 mail.example.com"},
		{"SRV", "10 5 0 sip.example.com"}, {"SRV", "10 5 5060 ."}, {"SRV", "10 5 5060"}, {"SRV", "1 2 3 4 x.example.com"},
		{"CAA", `1 issue "x"`}, {"CAA", `0 issue x`}, {"CAA", `0 foo "x"`}, {"CAA", `0 issue "a"b"`},
		{"TXT", `v=spf1`}, {"TXT", `""x""`}, {"TXT", `"` + strings.Repeat("a", 256) + `"`}, {"TXT", `"a" "b`}, {"TXT", `"a\"`}, {"TXT", "\"a\nb\""}, {"TXT", `"a"  "b"`},
		{"SOA", "ns1.example.com. h.example.com. 1 2 3 4 5"}, {"PTR", "x.example.com."},
	}
	for _, c := range bad {
		if got, valid := DNSRecordContent(c.typ, c.in); valid {
			t.Errorf("%s %q accepted as %q", c.typ, c.in, got)
		}
	}
}

func TestDNSRecordSetValidation(t *testing.T) {
	if e := decodeDNS(t, "dns.record.set", rrsetArgs("www.example.com", "A", 300, "192.0.2.1")); e != nil {
		t.Fatal(e)
	}
	for name, raw := range map[string]string{
		"outside the zone":       rrsetArgs("www.example.org", "A", 300, "192.0.2.1"),
		"suffix trick":           rrsetArgs("wwwexample.com", "A", 300, "192.0.2.1"),
		"trailing dot":           rrsetArgs("www.example.com.", "A", 300, "192.0.2.1"),
		"upper case":             rrsetArgs("WWW.example.com", "A", 300, "192.0.2.1"),
		"wildcard not first":     rrsetArgs("a.*.example.com", "A", 300, "192.0.2.1"),
		"ttl too low":            rrsetArgs("www.example.com", "A", 5, "192.0.2.1"),
		"ttl too high":           rrsetArgs("www.example.com", "A", 90000, "192.0.2.1"),
		"empty records":          rrsetArgs("www.example.com", "A", 300),
		"duplicate record":       rrsetArgs("www.example.com", "A", 300, "192.0.2.1", "192.0.2.1"),
		"cname apex":             rrsetArgs("example.com", "CNAME", 300, "x.example.net"),
		"cname two":              rrsetArgs("a.example.com", "CNAME", 300, "x.example.net", "y.example.net"),
		"soa":                    rrsetArgs("example.com", "SOA", 300, "x"),
		"bad content":            rrsetArgs("www.example.com", "A", 300, "nope"),
		"shell":                  rrsetArgs("$(id).example.com", "A", 300, "192.0.2.1"),
		"txt without quotes":     rrsetArgs("example.com", "TXT", 300, "v=spf1"),
		"zone with trailing dot": strings.Replace(rrsetArgs("www.example.com", "A", 300, "192.0.2.1"), `"zone":"example.com"`, `"zone":"example.com."`, 1),
	} {
		if e := decodeDNS(t, "dns.record.set", raw); e == nil {
			t.Errorf("%s: accepted", name)
		}
	}
	// errors name the rrset
	e := decodeDNS(t, "dns.record.set", `{"zone":"example.com","rrsets":[{"name":"a.example.com","type":"A","ttl":300,"records":["192.0.2.1"]},{"name":"b.example.com","type":"A","ttl":300,"records":["x"]}]}`)
	if e == nil || e.Code != CodeDNSRecordInvalid || e.Params["rrset"] != 1 || e.Status() != 400 {
		t.Errorf("want dns.record_invalid for rrset 1, got %+v", e)
	}
	// at most 100 RRsets
	var l []DNSRRset
	for i := 0; i < 101; i++ {
		l = append(l, DNSRRset{Name: "h" + string(rune('a'+i%26)) + strings.Repeat("x", i/26) + ".example.com", Type: "A", TTL: 300, Records: []string{"192.0.2.1"}})
	}
	b, _ := json.Marshal(DNSRecordSetArgs{Zone: "example.com", RRsets: l})
	if e := decodeDNS(t, "dns.record.set", string(b)); e == nil {
		t.Error("101 rrsets accepted")
	}
	b, _ = json.Marshal(DNSRecordSetArgs{Zone: "example.com", RRsets: l[:100]})
	if e := decodeDNS(t, "dns.record.set", string(b)); e != nil {
		t.Errorf("100 rrsets: %v", e)
	}
}

func TestDNSRecordDeleteProtectsApex(t *testing.T) {
	for _, tc := range []struct {
		raw string
		ok  bool
	}{
		{`{"zone":"example.com","rrsets":[{"name":"www.example.com","type":"A"}]}`, true},
		{`{"zone":"example.com","rrsets":[{"name":"sub.example.com","type":"NS"}]}`, true},
		{`{"zone":"example.com","rrsets":[{"name":"example.com","type":"TXT"}]}`, true},
		{`{"zone":"example.com","rrsets":[{"name":"example.com","type":"NS"}]}`, false},
		{`{"zone":"example.com","rrsets":[{"name":"example.com","type":"SOA"}]}`, false},
		{`{"zone":"example.com","rrsets":[{"name":"www.example.com","type":"SOA"}]}`, false},
		{`{"zone":"example.com","rrsets":[]}`, false},
	} {
		e := decodeDNS(t, "dns.record.delete", tc.raw)
		if (e == nil) != tc.ok {
			t.Errorf("%s: %v", tc.raw, e)
		}
		if e != nil && tc.raw != `{"zone":"example.com","rrsets":[]}` && e.Code != CodeDNSRecordInvalid {
			t.Errorf("%s: code %s", tc.raw, e.Code)
		}
	}
}

func TestDNSZoneSetValidation(t *testing.T) {
	base := `{"zone":"example.com","kind":"primary","nameservers":["ns1.example.net"],"soaContact":"hostmaster.example.com","defaultTtl":3600,"dnssec":false`
	if e := decodeDNS(t, "dns.zone.set", base+`}`); e != nil {
		t.Fatal(e)
	}
	for name, raw := range map[string]string{
		"secondary without tsig":   strings.Replace(base, `"primary"`, `"secondary"`, 1) + `,"masters":["10.0.0.1"]}`,
		"secondary without master": strings.Replace(base, `"primary"`, `"secondary"`, 1) + `,"tsigKey":"k"}`,
		"secondary notify":         strings.Replace(base, `"primary"`, `"secondary"`, 1) + `,"masters":["10.0.0.1"],"tsigKey":"k","notify":["10.0.0.2"]}`,
		"secondary dnssec":         strings.Replace(strings.Replace(base, `"primary"`, `"secondary"`, 1), `"dnssec":false`, `"dnssec":true`, 1) + `,"masters":["10.0.0.1"],"tsigKey":"k"}`,
		"primary with masters":     base + `,"masters":["10.0.0.1"]}`,
		"bad kind":                 strings.Replace(base, `"primary"`, `"hidden"`, 1) + `}`,
		"no nameserver":            strings.Replace(base, `["ns1.example.net"]`, `[]`, 1) + `}`,
		"nameserver dot":           strings.Replace(base, `ns1.example.net`, `ns1.example.net.`, 1) + `}`,
		"duplicate nameserver":     strings.Replace(base, `["ns1.example.net"]`, `["ns1.example.net","ns1.example.net"]`, 1) + `}`,
		"ttl":                      strings.Replace(base, `3600`, `10`, 1) + `}`,
		"bad notify":               base + `,"notify":["not-an-ip"]}`,
		"bad contact":              strings.Replace(base, `hostmaster.example.com`, `admin@example.com`, 1) + `}`,
		"single label zone":        strings.Replace(base, `"example.com"`, `"com"`, 1) + `}`,
		"unknown field":            base + `,"x":1}`,
	} {
		if e := decodeDNS(t, "dns.zone.set", raw); e == nil {
			t.Errorf("%s: accepted", name)
		}
	}
}

func TestDNSSecondarySetValidation(t *testing.T) {
	secret := strings.Repeat("QUJD", 10)
	ok := `{"tsigKeyName":"axfr-main","tsigSecret":"` + secret + `","algorithm":"hmac-sha256","allowAxfrFrom":["10.9.0.0/24"],"notifyTo":[]}`
	if e := decodeDNS(t, "dns.secondary.set", ok); e != nil {
		t.Fatal(e)
	}
	for name, raw := range map[string]string{
		"short secret":   strings.Replace(ok, secret, "QUJD", 1),
		"not base64":     strings.Replace(ok, secret, "!!!!", 1),
		"algorithm":      strings.Replace(ok, "hmac-sha256", "hmac-md5", 1),
		"any address":    strings.Replace(ok, "10.9.0.0/24", "0.0.0.0/0", 1),
		"wide v4":        strings.Replace(ok, "10.9.0.0/24", "10.0.0.0/8", 1),
		"host bits":      strings.Replace(ok, "10.9.0.0/24", "10.9.0.1/24", 1),
		"no cidr":        strings.Replace(ok, `["10.9.0.0/24"]`, `[]`, 1),
		"key name":       strings.Replace(ok, "axfr-main", "Axfr Main", 1),
		"notify garbage": strings.Replace(ok, `"notifyTo":[]`, `"notifyTo":["x"]`, 1),
	} {
		if e := decodeDNS(t, "dns.secondary.set", raw); e == nil {
			t.Errorf("%s: accepted", name)
		}
	}
}

func TestDNSSpecs(t *testing.T) {
	for _, n := range []string{"dns.zone.delete", "dns.record.delete"} {
		if Specs[n].Destructive == nil {
			t.Errorf("%s must count towards the rate limit", n)
		}
		if Specs[n].Target != nil {
			t.Errorf("%s needs no second signature (contract)", n)
		}
	}
	if !ReadOnly("dns.zone.status") || ReadOnly("dns.zone.set") {
		t.Error("only dns.zone.status is read only")
	}
	for code, st := range map[string]int{CodeDNSZoneNotFound: 404, CodeDNSZoneExists: 409, CodeDNSRecordInvalid: 400} {
		if (&Error{Code: code}).Status() != st {
			t.Errorf("%s: status", code)
		}
	}
}
