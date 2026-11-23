package ops

import (
	"reflect"
	"strings"
	"testing"
)

func rules(t *testing.T, spec string, exceptions ...string) []string {
	t.Helper()
	res, err := CheckCompose(spec, exceptions)
	if err != nil {
		t.Fatalf("%v\n%s", err, spec)
	}
	if res.OK != (len(res.Violations) == 0) {
		t.Fatalf("ok flag inconsistent: %+v", res)
	}
	out := []string{}
	for _, v := range res.Violations {
		out = append(out, v.Rule+"@"+v.Service)
	}
	return out
}

func TestComposeCleanSpec(t *testing.T) {
	spec := `
# a normal app
services:
  web:
    image: nginx:1.27
    ports:
      - "8080:80"
      - "127.0.0.1:8081:81/tcp"
    volumes:
      - ./html:/usr/share/nginx/html:ro
      - ./:/app
      - cache:/var/cache
      - /var/lib/anonymous
    environment:
      A: "1"
    cap_drop: [ALL]
  db:
    image: mariadb:11
    expose: ["3306"]
    volumes:
      - dbdata:/var/lib/mysql
volumes:
  cache: {}
  dbdata:
`
	if r := rules(t, spec); len(r) != 0 {
		t.Fatalf("clean spec flagged: %v", r)
	}
}

func TestComposeViolations(t *testing.T) {
	cases := map[string]struct {
		spec string
		want []string
	}{
		"privileged":                {"services:\n  a:\n    image: x\n    privileged: true\n", []string{RuleNoPrivileged + "@a"}},
		"privileged yes":            {"services:\n  a:\n    privileged: \"yes\"\n", []string{RuleNoPrivileged + "@a"}},
		"privileged false":          {"services:\n  a:\n    privileged: false\n", []string{}},
		"host network":              {"services:\n  a:\n    network_mode: host\n", []string{RuleNoHostNetwork + "@a"}},
		"host network quoted":       {"services:\n  a:\n    network_mode: \"host\"\n", []string{RuleNoHostNetwork + "@a"}},
		"bridge ok":                 {"services:\n  a:\n    network_mode: bridge\n", []string{}},
		"cap_add":                   {"services:\n  a:\n    cap_add:\n      - NET_ADMIN\n", []string{RuleNoAddedCaps + "@a"}},
		"cap_add flow":              {"services:\n  a:\n    cap_add: [SYS_ADMIN]\n", []string{RuleNoAddedCaps + "@a"}},
		"cap_add empty":             {"services:\n  a:\n    cap_add: []\n", []string{}},
		"docker socket":             {"services:\n  a:\n    volumes:\n      - /var/run/docker.sock:/var/run/docker.sock\n", []string{RuleNoHostMounts + "@a"}},
		"host path":                 {"services:\n  a:\n    volumes:\n      - /etc:/host-etc:ro\n", []string{RuleNoHostMounts + "@a"}},
		"home path":                 {"services:\n  a:\n    volumes:\n      - ~/data:/data\n", []string{RuleNoHostMounts + "@a"}},
		"escape":                    {"services:\n  a:\n    volumes:\n      - ../other:/data\n", []string{RuleNoHostMounts + "@a"}},
		"escape deep":               {"services:\n  a:\n    volumes:\n      - ./a/../../x:/data\n", []string{RuleNoHostMounts + "@a"}},
		"variable":                  {"services:\n  a:\n    volumes:\n      - ${HOST_DIR}:/data\n", []string{RuleNoHostMounts + "@a"}},
		"long bind":                 {"services:\n  a:\n    volumes:\n      - type: bind\n        source: /srv\n        target: /data\n", []string{RuleNoHostMounts + "@a"}},
		"long bind inside":          {"services:\n  a:\n    volumes:\n      - type: bind\n        source: ./data\n        target: /data\n", []string{}},
		"long volume":               {"services:\n  a:\n    volumes:\n      - type: volume\n        source: v\n        target: /data\n", []string{}},
		"device":                    {"services:\n  a:\n    devices:\n      - /dev/sda:/dev/sda\n", []string{RuleNoHostMounts + "@a"}},
		"disguised bind volume":     {"services:\n  a:\n    image: x\nvolumes:\n  v:\n    driver_opts:\n      type: none\n      o: bind\n      device: /etc\n", []string{RuleNoHostMounts + "@"}},
		"mysql port":                {"services:\n  a:\n    ports:\n      - \"3306:3306\"\n", []string{RuleNoPublicDB + "@a"}},
		"pg bound ip":               {"services:\n  a:\n    ports:\n      - \"127.0.0.1:5432:5432\"\n", []string{RuleNoPublicDB + "@a"}},
		"random host port":          {"services:\n  a:\n    ports:\n      - \"6379\"\n", []string{RuleNoPublicDB + "@a"}},
		"mapped to other host port": {"services:\n  a:\n    ports:\n      - \"13306:3306/tcp\"\n", []string{RuleNoPublicDB + "@a"}},
		"range":                     {"services:\n  a:\n    ports:\n      - \"3300-3310:3300-3310\"\n", []string{RuleNoPublicDB + "@a"}},
		"long port":                 {"services:\n  a:\n    ports:\n      - target: 27017\n        published: 27017\n", []string{RuleNoPublicDB + "@a"}},
		"web port ok":               {"services:\n  a:\n    ports:\n      - \"80:80\"\n      - \"8443:443\"\n", []string{}},
	}
	for name, c := range cases {
		if got := rules(t, c.spec); !reflect.DeepEqual(got, c.want) {
			t.Errorf("%s: got %v, want %v", name, got, c.want)
		}
	}
}

func TestComposeMultipleAndPaths(t *testing.T) {
	spec := "services:\n  b:\n    privileged: true\n    network_mode: host\n  a:\n    cap_add: [X]\n    ports: [\"3306:3306\"]\n    volumes: [\"/x:/y\"]\n"
	res, err := CheckCompose(spec, nil)
	if err != nil || res.OK || len(res.Violations) != 5 {
		t.Fatalf("%+v %v", res, err)
	}
	if res.Violations[0].Service != "a" { // sorted by service
		t.Fatalf("%+v", res.Violations)
	}
	var paths []string
	for _, v := range res.Violations {
		paths = append(paths, v.Path)
	}
	for _, p := range []string{"services.b.privileged", "services.b.network_mode", "services.a.cap_add", "services.a.ports[0]", "services.a.volumes[0]"} {
		if !strings.Contains(strings.Join(paths, " "), p) {
			t.Errorf("missing path %s in %v", p, paths)
		}
	}
}

func TestComposeExceptions(t *testing.T) {
	spec := "services:\n  a:\n    privileged: true\n    cap_add: [X]\n"
	if got := rules(t, spec, RuleNoPrivileged); !reflect.DeepEqual(got, []string{RuleNoAddedCaps + "@a"}) {
		t.Fatalf("%v", got)
	}
	if got := rules(t, spec, RuleNoPrivileged, RuleNoAddedCaps); len(got) != 0 {
		t.Fatalf("%v", got)
	}
	if ValidRuleIDs([]string{"compose.nonsense"}) == nil {
		t.Fatal("unknown rule id must be rejected")
	}
}

func TestComposeRefusesWhatItCannotRead(t *testing.T) {
	for name, spec := range map[string]string{
		"anchor":     "x-base: &base\n  privileged: true\nservices:\n  a:\n    <<: *base\n",
		"merge":      "services:\n  a:\n    <<: {privileged: true}\n",
		"alias":      "services:\n  a:\n    privileged: *p\n",
		"tabs":       "services:\n\ta:\n\t\tprivileged: true\n",
		"duplicate":  "services:\n  a:\n    privileged: false\n    privileged: true\n",
		"two docs":   "services: {}\n---\nservices: {}\n",
		"not a map":  "- a\n- b\n",
		"bad flow":   "services:\n  a:\n    cap_add: [X\n",
		"bad indent": "services:\n  a:\n    image: x\n   privileged: true\n",
	} {
		if _, err := CheckCompose(spec, nil); err == nil {
			t.Errorf("%s: must be refused (fail closed)", name)
		}
	}
	if (ComposeCheckArgs{Spec: strings.Repeat("a", MaxComposeSpec+1)}).Validate() == nil {
		t.Fatal("spec size limit")
	}
}
