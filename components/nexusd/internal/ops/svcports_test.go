package ops

import "testing"

const (
	spCell = "c-01h00000000000000000000001"
	spSvc  = "s-01h00000000000000000000001"
)

func portBody(proto string, pub, target int, extra string) string {
	return `{"cell":"` + spCell + `","service":"` + spSvc + `","proto":"` + proto + `","publicPort":` + itoa(pub) + `,"targetPort":` + itoa(target) + extra + `}`
}

func TestPortSetAcceptsGamePorts(t *testing.T) {
	for _, b := range []string{
		portBody("tcp", 25565, 25565, ""),
		portBody("udp", 19132, 19132, ""),
		portBody("tcp", 20001, 25565, `,"from":["203.0.113.7/24"]`),
	} {
		if _, e := Specs["port.set"].Decode([]byte(b)); e != nil {
			t.Errorf("%s must be accepted: %v", b, e)
		}
	}
}

func TestPortSetRefusesWhatMustStayClosed(t *testing.T) {
	forbidden := []string{
		portBody("tcp", 22, 22, ""),       // system ports
		portBody("tcp", 80, 8080, ""),     // edge
		portBody("tcp", 443, 8443, ""),    // edge
		portBody("udp", 53, 53, ""),       // DNS
		portBody("tcp", 1023, 25565, ""),  // still a system port
		portBody("tcp", 7710, 25565, ""),  // nexusd and dev stack
		portBody("tcp", 18080, 25565, ""), // tunnel origins
		portBody("tcp", 2222, 25565, ""),  // SSH gateway default
		portBody("tcp", 3306, 3306, ""),   // database forwards
		portBody("tcp", 5432, 5432, ""),   // database forwards
		portBody("tcp", 20241, 25565, ""), // cloudflared metrics
	}
	for _, b := range forbidden {
		_, e := Specs["port.set"].Decode([]byte(b))
		if e == nil || e.Code != CodePortsForbidden {
			t.Errorf("%s must be ports.forbidden, got %v", b, e)
		}
	}
	invalidArgs := []string{
		portBody("sctp", 25565, 25565, ""),
		portBody("TCP", 25565, 25565, ""),
		portBody("tcp", 0, 25565, ""),
		portBody("tcp", 65536, 25565, ""),
		portBody("tcp", 25565, 0, ""),
		portBody("tcp", 25565, 70000, ""),
		portBody("tcp", 25565, 25565, `,"from":["2001:db8::/32"]`),
		portBody("tcp", 25565, 25565, `,"from":["not-a-cidr"]`),
		portBody("tcp", 25565, 25565, `,"from":["0.0.0.0"]`), // an address is not a prefix
		`{"cell":"c-x","service":"` + spSvc + `","proto":"tcp","publicPort":25565,"targetPort":25565}`,
		`{"cell":"` + spCell + `","service":"x","proto":"tcp","publicPort":25565,"targetPort":25565}`,
		`{"cell":"` + spCell + `","service":"` + spSvc + `","proto":"tcp","publicPort":"25565","targetPort":25565}`,
		`{"cell":"` + spCell + `","service":"` + spSvc + `","proto":"tcp","publicPort":25565,"targetPort":25565,"host":"0.0.0.0"}`, // unknown field
		`{"cell":"` + spCell + `","service":"` + spSvc + `","proto":"tcp","publicPort":25565,"targetPort":25565,"listen":"0.0.0.0:25565-25570"}`,
	}
	for _, b := range invalidArgs {
		if _, e := Specs["port.set"].Decode([]byte(b)); e == nil {
			t.Errorf("%s must be refused", b)
		}
	}
}

// M2: targets that belong to the platform inside the cell are refused with their own code.
func TestPortSetRefusesPlatformTargetPorts(t *testing.T) {
	for _, b := range []string{
		portBody("tcp", 25565, 22, ""), portBody("tcp", 25565, 80, ""), portBody("tcp", 25565, 3306, ""),
		portBody("tcp", 25565, 6379, ""), portBody("tcp", 25565, 19500, ""), portBody("tcp", 25565, 40000, ""),
		portBody("tcp", 25565, 59999, ""), portBody("udp", 25565, 5432, ""),
	} {
		_, e := Specs["port.set"].Decode([]byte(b))
		if e == nil || e.Code != CodePortTargetForbidden {
			t.Errorf("%s must be port.target_forbidden, got %v", b, e)
		}
	}
	for _, b := range []string{portBody("udp", 19132, 19132, ""), portBody("tcp", 25565, 25565, ""), portBody("tcp", 25565, 60000, ""), portBody("tcp", 25565, 39999, "")} {
		if _, e := Specs["port.set"].Decode([]byte(b)); e != nil {
			t.Errorf("%s must be accepted: %v", b, e)
		}
	}
}

func TestPortDeleteAndListArgs(t *testing.T) {
	if _, e := Specs["port.delete"].Decode([]byte(`{"cell":"` + spCell + `","service":"` + spSvc + `","proto":"udp","publicPort":19132}`)); e != nil {
		t.Errorf("%v", e)
	}
	for _, b := range []string{
		`{"cell":"` + spCell + `","service":"` + spSvc + `","proto":"icmp","publicPort":19132}`,
		`{"cell":"` + spCell + `","service":"` + spSvc + `","proto":"udp","publicPort":0}`,
		`{"cell":"` + spCell + `","service":"` + spSvc + `","proto":"udp"}`,
	} {
		if _, e := Specs["port.delete"].Decode([]byte(b)); e == nil {
			t.Errorf("%s must be refused", b)
		}
	}
	for _, b := range []string{``, `{}`, `{"service":"` + spSvc + `"}`} {
		if _, e := Specs["port.list"].Decode([]byte(b)); e != nil {
			t.Errorf("%q: %v", b, e)
		}
	}
	if _, e := Specs["port.list"].Decode([]byte(`{"service":"nope"}`)); e == nil {
		t.Error("a bad service name must be refused")
	}
	if !ReadOnly("port.list") || ReadOnly("port.set") || ReadOnly("port.delete") {
		t.Error("only port.list is read-only")
	}
}

func TestPortInUseIs409(t *testing.T) {
	if s := Errorf(CodePortInUse, "x").Status(); s != 409 {
		t.Errorf("status %d", s)
	}
}

func TestServicePortNormalized(t *testing.T) {
	p := ServicePort{From: []string{"203.0.113.7/24", "198.51.100.0/24", "203.0.113.0/24"}}.Normalized()
	if len(p.From) != 2 || p.From[0] != "198.51.100.0/24" || p.From[1] != "203.0.113.0/24" {
		t.Errorf("%v", p.From)
	}
}
