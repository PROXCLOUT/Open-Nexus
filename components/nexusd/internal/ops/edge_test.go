package ops

import (
	"testing"
)

func decodeOK(t *testing.T, op, raw string) {
	t.Helper()
	if _, e := Specs[op].Decode([]byte(raw)); e != nil {
		t.Errorf("%s %s: %v", op, raw, e)
	}
}

func decodeBad(t *testing.T, op, raw string) {
	t.Helper()
	if _, e := Specs[op].Decode([]byte(raw)); e == nil {
		t.Errorf("%s %s: accepted", op, raw)
	}
}

func TestEdgeRouteSetArguments(t *testing.T) {
	route := func(host, cell, svc string, port int, tls string) string {
		return `{"host":"` + host + `","cell":"` + cell + `","service":"` + svc + `","port":` + itoa(port) + `,"tls":` + tls + `}`
	}
	wild := `{"issuer":"letsencrypt","challenge":"dns-01","wildcard":true}`
	plain := `{"issuer":"letsencrypt","challenge":null,"wildcard":false}`
	decodeOK(t, "edge.route.set", route("*.apps.example.com", "p-edge", "-", 0, wild))
	decodeOK(t, "edge.route.set", route("*.apps.example.com", "p-edge", "-", 0, `{"issuer":"letsencrypt-staging","challenge":null,"wildcard":true}`))
	decodeOK(t, "edge.route.set", route("shop.example.com", testCell, testSvc, 80, plain))
	decodeOK(t, "edge.route.set", route("shop.example.com", testCell, testSvc, 80, `{"issuer":"none","challenge":null,"wildcard":false}`))
	decodeOK(t, "edge.route.set", route("tmp.apps.example.com", "p-edge", "-", 0, plain)) // a name below a wildcard: certificate only
	for name, raw := range map[string]string{
		"wildcard without the star":     route("apps.example.com", "p-edge", "-", 0, wild),
		"star without wildcard":         route("*.apps.example.com", "p-edge", "-", 0, plain),
		"wildcard with http-01":         route("*.apps.example.com", "p-edge", "-", 0, `{"issuer":"letsencrypt","challenge":"http-01","wildcard":true}`),
		"wildcard with a custom cert":   route("*.apps.example.com", "p-edge", "-", 0, `{"issuer":"custom","challenge":null,"wildcard":true}`),
		"two labels at least":           route("*.com", "p-edge", "-", 0, wild),
		"star in the middle":            route("a.*.example.com", "p-edge", "-", 0, plain),
		"wildcard route to a service":   route("*.apps.example.com", testCell, testSvc, 80, wild),
		"certificate only for a cell":   route("tmp.example.com", testCell, "-", 0, plain),
		"certificate only without cert": route("tmp.example.com", "p-edge", "-", 0, `{"issuer":"none","challenge":null,"wildcard":false}`),
		"challenge for no issuer":       route("shop.example.com", testCell, testSvc, 80, `{"issuer":"none","challenge":"dns-01","wildcard":false}`),
		"unknown issuer":                route("shop.example.com", testCell, testSvc, 80, `{"issuer":"zerossl","challenge":null,"wildcard":false}`),
		"unknown challenge":             route("shop.example.com", testCell, testSvc, 80, `{"issuer":"letsencrypt","challenge":"tls-alpn-01","wildcard":false}`),
		"port 0 for a service":          route("shop.example.com", testCell, testSvc, 0, plain),
		"unknown field":                 `{"host":"a.example.com","cell":"` + testCell + `","service":"` + testSvc + `","port":80,"tls":` + plain + `,"x":1}`,
	} {
		if _, e := Specs["edge.route.set"].Decode([]byte(raw)); e == nil {
			t.Errorf("%s accepted: %s", name, raw)
		}
	}
}

func TestEdgeCertAndAcmeArguments(t *testing.T) {
	decodeOK(t, "edge.cert.status", `{}`)
	decodeOK(t, "edge.cert.status", `{"host":"*.apps.example.com"}`)
	decodeBad(t, "edge.cert.status", `{"host":"*.com"}`)
	decodeBad(t, "edge.cert.status", `{"host":"a b.example.com"}`)
	decodeOK(t, "edge.cert.renew", `{"host":"shop.example.com"}`)
	decodeBad(t, "edge.cert.renew", `{}`)
	decodeOK(t, "edge.cert.delete", `{"host":"*.apps.example.com"}`)
	if !ReadOnly("edge.cert.status") || ReadOnly("edge.cert.renew") || ReadOnly("edge.acme.set") || ReadOnly("edge.route.set") {
		t.Error("only edge.cert.status changes nothing")
	}
	tok := `"cfut_0123456789abcdefghijklmnopqrstuvwxyz"`
	acme := func(extra, dns string) string {
		return `{"email":"ops@example.com","staging":false,` + extra + `"dns01":` + dns + `,"renewBeforeDays":30}`
	}
	decodeOK(t, "edge.acme.set", acme("", `{"provider":"cloudflare","apiToken":`+tok+`}`))
	decodeOK(t, "edge.acme.set", acme("", `{"provider":"cloudflare"}`)) // keep the stored token
	decodeOK(t, "edge.acme.set", acme("", `{"provider":"pdns"}`))
	decodeOK(t, "edge.acme.set", acme("", `{"provider":null}`))
	decodeBad(t, "edge.acme.set", acme("", `{"provider":null,"apiToken":`+tok+`}`))
	decodeBad(t, "edge.acme.set", acme("", `{"provider":"pdns","apiToken":`+tok+`}`))
	decodeBad(t, "edge.acme.set", acme("", `{"provider":"route53"}`))
	decodeBad(t, "edge.acme.set", acme("", `{"provider":"cloudflare","apiToken":"short"}`))
	decodeBad(t, "edge.acme.set", acme("", `{"provider":"cloudflare","apiToken":"cfut_0123456789abcdefghij\"; X=1"}`))
	decodeBad(t, "edge.acme.set", `{"email":"not an address","staging":false,"dns01":{"provider":null},"renewBeforeDays":30}`)
	decodeBad(t, "edge.acme.set", `{"email":"ops@example.com","staging":false,"dns01":{"provider":null},"renewBeforeDays":0}`)
	decodeBad(t, "edge.acme.set", `{"email":"ops@example.com","staging":false,"dns01":{"provider":null},"renewBeforeDays":61}`)
	// omitted dns01 keeps the stored provider; an explicit null removes it
	decodeOK(t, "edge.acme.set", `{"email":"ops@example.com","staging":false,"renewBeforeDays":30}`)
	// edge.acme.dns01.set: only the provider of the existing ACME state
	decodeOK(t, "edge.acme.dns01.set", `{"provider":"cloudflare","apiToken":`+tok+`}`)
	decodeOK(t, "edge.acme.dns01.set", `{"provider":"cloudflare"}`)
	decodeOK(t, "edge.acme.dns01.set", `{"provider":null}`)
	decodeBad(t, "edge.acme.dns01.set", `{"provider":"pdns"}`)
	decodeBad(t, "edge.acme.dns01.set", `{"provider":"route53"}`)
	decodeBad(t, "edge.acme.dns01.set", `{"provider":null,"apiToken":`+tok+`}`)
	decodeBad(t, "edge.acme.dns01.set", `{"provider":"cloudflare","apiToken":"short"}`)
	decodeBad(t, "edge.acme.dns01.set", `{"provider":"cloudflare","apiToken":"cfut_0123456789abcdefghij\"; X=1"}`)
	if ReadOnly("edge.acme.dns01.set") {
		t.Error("edge.acme.dns01.set changes state")
	}
	// the account key goes into a quoted line of an environment file: only the canonical PEM passes
	good := `-----BEGIN PRIVATE KEY-----\nMIGHAgEAMBMGByqGSM49AgEGCCqGSM49AwEHBG0wawIBAQQg\n-----END PRIVATE KEY-----\n`
	decodeOK(t, "edge.acme.set", acme(`"accountKeyPem":"`+good+`",`, `{"provider":null}`))
	for name, key := range map[string]string{
		"text before":   `x=1\n` + good,
		"header":        `-----BEGIN PRIVATE KEY-----\nX-Y: \"; A=B\nMIGHAgEAMBMGByqGSM49AgEGCCqGSM49AwEHBG0wawIBAQQg\n-----END PRIVATE KEY-----\n`,
		"text after":    good + `NEXUS_X=1\n`,
		"a certificate": `-----BEGIN CERTIFICATE-----\nMIGHAgEAMBMGByqGSM49AgEGCCqGSM49AwEHBG0wawIBAQQg\n-----END CERTIFICATE-----\n`,
		"two blocks":    good + good,
	} {
		if _, e := Specs["edge.acme.set"].Decode([]byte(acme(`"accountKeyPem":"`+key+`",`, `{"provider":null}`))); e == nil {
			t.Errorf("key with %s accepted", name)
		}
	}
}
