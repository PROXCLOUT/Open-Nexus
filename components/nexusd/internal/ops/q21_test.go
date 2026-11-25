package ops

import (
	"errors"
	"strings"
	"testing"
)

func decodePorts(t *testing.T, body string) (NodePortsSetArgs, *Error) {
	t.Helper()
	a, e := Specs["node.ports.set"].Decode([]byte(body))
	if e != nil {
		return NodePortsSetArgs{}, e
	}
	return a.(NodePortsSetArgs), nil
}

func fw(role, proto string, host, cell int) string {
	return `{"role":"` + role + `","proto":"` + proto + `","hostPort":` + itoa(host) + `,"cellPort":` + itoa(cell) + `}`
}

func TestPortsSetAllowedTable(t *testing.T) {
	for _, f := range []string{
		fw("edge", "tcp", 80, 80), fw("edge", "tcp", 443, 443), fw("edge", "udp", 443, 443),
		fw("dns", "tcp", 53, 53), fw("dns", "udp", 53, 53),
		fw("mail", "tcp", 25, 25), fw("mail", "tcp", 465, 465), fw("mail", "tcp", 587, 587), fw("mail", "tcp", 993, 993),
		fw("ssh", "tcp", 2222, 22), fw("ssh", "tcp", 40022, 22),
	} {
		if _, e := decodePorts(t, `{"forwards":[`+f+`]}`); e != nil {
			t.Errorf("%s must be allowed: %v", f, e)
		}
	}
	if _, e := decodePorts(t, `{"forwards":[]}`); e != nil {
		t.Errorf("an empty list closes everything: %v", e)
	}
	for _, f := range []string{
		fw("edge", "tcp", 8080, 80),   // host port may only differ for ssh
		fw("edge", "tcp", 22, 22),     // not a platform pair
		fw("edge", "udp", 80, 80),     // proto not in the table
		fw("mail", "tcp", 110, 110),   // POP3 never
		fw("mail", "tcp", 143, 143),   // IMAP cleartext never
		fw("mail", "udp", 25, 25),     // 25 is tcp
		fw("dns", "tcp", 5353, 53),    // fixed host port
		fw("ssh", "tcp", 22, 22),      // host sshd's port
		fw("ssh", "tcp", 2222, 2222),  // cell port is 22
		fw("ssh", "tcp", 80, 22),      // privileged host port
		fw("ssh", "tcp", 7710, 22),    // nexusd
		fw("ssh", "tcp", 18080, 22),   // tunnel origin range
		fw("db", "tcp", 3306, 3306),   // not a platform role
		fw("scan", "tcp", 3310, 3310), // p-scan is internal
		fw("p-edge", "tcp", 80, 80),   // roles are names, not cells
		fw("", "tcp", 80, 80),         // no role
		fw("edge", "tcp", 443, 444),   // pair mismatch
		fw("edge", "tcp", 80, 443),    // pair mismatch
		fw("mail", "tcp", 25, 587),    // 25 forwarded to the submission port
		fw("dns", "udp", 53, 5353),    // other cell port
		fw("mail", "tcp", 25, 26),     // cell port not in the table
	} {
		_, e := decodePorts(t, `{"forwards":[`+f+`]}`)
		if e == nil || e.Code != CodePortsForbidden {
			t.Errorf("%s must be ports.forbidden, got %v", f, e)
		}
	}
	if st, ok := securityStatus[CodePortsForbidden]; !ok || st != 400 {
		t.Errorf("ports.forbidden must answer 400, got %d", st)
	}
}

func TestPortsSetShape(t *testing.T) {
	bad := []string{
		`{}`, `{"forwards":null}`, // the whole list is required
		`{"forwards":[{"role":"edge","proto":"tcp","hostPort":80,"cellPort":80,"extra":1}]}`,
		`{"forwards":[` + fw("edge", "sctp", 80, 80) + `]}`,
		`{"forwards":[` + fw("edge", "tcp", 0, 80) + `]}`,
		`{"forwards":[` + fw("edge", "tcp", 80, 70000) + `]}`,
		`{"forwards":[` + fw("edge", "tcp", 80, 80) + `,` + fw("edge", "tcp", 80, 80) + `]}`, // twice
		`{"forwards":[{"role":"edge","proto":"tcp","hostPort":80,"cellPort":80,"from":["::/0"]}]}`,
		`{"forwards":[{"role":"edge","proto":"tcp","hostPort":80,"cellPort":80,"from":["10.0.0.1/33"]}]}`,
		`{"forwards":[{"role":"edge","proto":"tcp","hostPort":80,"cellPort":80,"from":["any"]}]}`,
		`{"forwards":[{"role":"edge","proto":"tcp","hostPort":80,"cellPort":80,"from":["1.2.3.4/32; drop"]}]}`,
	}
	for _, b := range bad {
		if _, e := decodePorts(t, b); e == nil {
			t.Errorf("must be refused: %s", b)
		}
	}
	// the same host port on tcp and udp is two forwards
	if _, e := decodePorts(t, `{"forwards":[`+fw("edge", "tcp", 443, 443)+`,`+fw("edge", "udp", 443, 443)+`]}`); e != nil {
		t.Errorf("tcp and udp 443: %v", e)
	}
	var many []string
	for i := 0; i <= MaxPortForwards; i++ {
		many = append(many, fw("ssh", "tcp", 30000+i, 22))
	}
	if _, e := decodePorts(t, `{"forwards":[`+strings.Join(many, ",")+`]}`); e == nil {
		t.Error("too many forwards")
	}
}

func TestPortsNormalize(t *testing.T) {
	a, e := decodePorts(t, `{"forwards":[{"role":"ssh","proto":"tcp","hostPort":2222,"cellPort":22},{"role":"edge","proto":"tcp","hostPort":443,"cellPort":443,"from":["203.0.113.9/24","10.0.0.0/8"]},`+fw("edge", "tcp", 80, 80)+`]}`)
	if e != nil {
		t.Fatal(e)
	}
	n := a.Normalize()
	if n[0].HostPort != 80 || n[1].HostPort != 443 || n[2].Role != "ssh" {
		t.Fatalf("order: %+v", n)
	}
	if got := strings.Join(n[1].From, ","); got != "10.0.0.0/8,203.0.113.0/24" {
		t.Errorf("masked and sorted sources: %s", got)
	}
	if n[0].From != nil {
		t.Errorf("no sources stay nil: %+v", n[0])
	}
}

func decodeInv(body string) (InventoryCollectArgs, error) {
	a, e := Specs["inventory.collect"].Decode([]byte(body))
	if e != nil {
		return InventoryCollectArgs{}, errors.New(e.Code)
	}
	return a.(InventoryCollectArgs), nil
}

func TestInventoryCollectArgs(t *testing.T) {
	for _, ok := range []string{
		`{"scope":"node","include":["apt"]}`,
		`{"scope":"cell","cell":"` + testCell + `","include":["apt","npm","composer","sbom","wordpress"]}`,
		`{"scope":"platform_cell","role":"mail","include":["apt"]}`,
	} {
		if _, err := decodeInv(ok); err != nil {
			t.Errorf("%s: %v", ok, err)
		}
	}
	for _, bad := range []string{
		`{}`, `{"scope":"node"}`, `{"scope":"node","include":[]}`, `{"scope":"host","include":["apt"]}`,
		`{"scope":"node","cell":"` + testCell + `","include":["apt"]}`,
		`{"scope":"cell","include":["apt"]}`,
		`{"scope":"cell","cell":"p-edge","include":["apt"]}`,
		`{"scope":"cell","cell":"` + testCell + `","role":"edge","include":["apt"]}`,
		`{"scope":"platform_cell","include":["apt"]}`,
		`{"scope":"platform_cell","role":"db","include":["apt"]}`,
		`{"scope":"platform_cell","role":"edge","cell":"` + testCell + `","include":["apt"]}`,
		`{"scope":"node","include":["apt","apt"]}`,
		`{"scope":"node","include":["pip"]}`,
		`{"scope":"node","include":["apt"],"x":1}`,
	} {
		if _, err := decodeInv(bad); err == nil {
			t.Errorf("must be refused: %s", bad)
		}
	}
	if !ReadOnly("inventory.collect") || ReadOnly("node.ports.set") || ReadOnly("wp.clone") {
		t.Error("only inventory.collect is read only")
	}
}

func TestWpCloneArgs(t *testing.T) {
	base := `{"cell":"` + testCell + `","service":"` + testSvc + `","path":"/srv/project/www","fromSnapshot":"snap1","discourageIndexing":true,"disableMail":false,`
	for _, ok := range []string{`"targetUrl":"https://staging.example.com"}`, `"targetUrl":"http://a.b.c.example.com:8080"}`} {
		if _, e := Specs["wp.clone"].Decode([]byte(base + ok)); e != nil {
			t.Errorf("%s: %v", ok, e)
		}
	}
	for _, bad := range []string{
		`"targetUrl":"https://staging.example.com/"}`, `"targetUrl":"https://staging.example.com/blog"}`, `"targetUrl":"staging.example.com"}`,
		`"targetUrl":"ftp://x.example.com"}`, `"targetUrl":"https://-x.example.com"}`, `"targetUrl":"https://x.example.com --exec=x"}`,
		`"targetUrl":"https://X.example.com"}`, `"targetUrl":""}`, `"targetUrl":"https://a.example.com?x=1"}`,
	} {
		_, e := Specs["wp.clone"].Decode([]byte(base + bad))
		if e == nil || e.Code != CodeWpArgumentInvalid {
			t.Errorf("must be wp.argument_invalid: %s -> %v", bad, e)
		}
	}
	if _, e := Specs["wp.clone"].Decode([]byte(strings.Replace(base, "snap1", "../x", 1) + `"targetUrl":"https://s.example.com"}`)); e == nil {
		t.Error("snapshot id")
	}
}
