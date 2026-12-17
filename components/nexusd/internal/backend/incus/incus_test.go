package incus

import (
	"context"
	"encoding/json"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/netip"
	"os"
	"strconv"
	"strings"
	"sync"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/hostexec"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

const (
	cellA = "c-01h00000000000000000000001"
	cellB = "c-01h00000000000000000000002"
	svcA  = "s-01h00000000000000000000001"
)

var lim = ops.Limits{CPU: 2, MemoryMB: 1024, DiskGB: 8}

type digest = struct {
	Digest string `json:"digest"`
}

var dg = digest{Digest: "sha256:" + strings.Repeat("a", 64)}
var edgeArgs = ops.PlatformCellEnsureArgs{Role: "edge", Version: "1.0.0", Image: dg}

func nftFake(b *Backend) *hostexec.Fake { return b.Exec.(*hostexec.Fake) }

func createCell(t *testing.T, b *Backend, name string) {
	t.Helper()
	if _, err := b.CellCreate(context.Background(), ops.CellCreateArgs{Name: name, Label: "Shop", Isolation: "standard", Limits: lim}); err != nil {
		t.Fatal(err)
	}
}

func TestCellCreateRequestShape(t *testing.T) {
	m, b := newMock(t)
	ctx := context.Background()
	createCell(t, b, cellA)
	createCell(t, b, cellB)

	if m.imagePost != 1 {
		t.Fatalf("the image must be imported once and then reused from the pin, got %d imports", m.imagePost)
	}
	pin, _ := os.ReadFile(b.pinPath())
	if !strings.Contains(string(pin), "fp-debian13-0123456789abcdef") || !strings.Contains(string(pin), "debian/13") {
		t.Fatalf("pin not recorded: %s", pin)
	}
	body := m.posts[0]
	if body["type"] != "container" || body["name"] != cellA {
		t.Fatalf("body: %v", body)
	}
	if src := body["source"].(map[string]any); src["type"] != "image" || src["fingerprint"] != "fp-debian13-0123456789abcdef" || src["alias"] != nil {
		t.Fatalf("cells must start from the pinned fingerprint, not the alias: %v", src)
	}
	cfg := body["config"].(map[string]any)
	for k, want := range map[string]string{"limits.cpu": "2", "limits.memory": "1024MiB", "security.idmap.isolated": "true",
		keyIP: "10.77.0.10", keyIsol: "standard", keyCellName: "Shop"} {
		if cfg[k] != want {
			t.Errorf("config %s = %v, want %s", k, cfg[k], want)
		}
	}
	dev := body["devices"].(map[string]any)
	root, nic := dev["root"].(map[string]any), dev["eth0"].(map[string]any)
	if root["size"] != "8GiB" || root["pool"] != "default" {
		t.Errorf("root device: %v", root)
	}
	if nic["network"] != "nexusbr0" || nic["ipv4.address"] != "10.77.0.10" || nic["security.port_isolation"] != "true" {
		t.Errorf("nic: %v", nic)
	}
	if m.posts[1]["config"].(map[string]any)[keyIP] != "10.77.0.11" {
		t.Errorf("second cell must get the next address")
	}
	// firewall was applied before the first start; both addresses are in the final table
	f := nftFake(b)
	if len(f.Calls) < 2 || f.Calls[0] != hostexec.Nft+" -c -f -" || f.Calls[1] != hostexec.Nft+" -f -" {
		t.Fatalf("nft calls: %v", f.Calls)
	}
	last := string(f.Stdin[len(f.Stdin)-1])
	for _, want := range []string{"10.77.0.10", "10.77.0.11", "tcp dport 25 ip saddr != @mail_cells drop", `iifname "nexusbr0" drop`} {
		if !strings.Contains(last, want) {
			t.Errorf("ruleset lacks %q:\n%s", want, last)
		}
	}
	list, _ := b.CellList(ctx, ops.NoArgs{})
	if len(list.Cells) != 2 || list.Cells[0].State != "running" || list.Cells[0].Limits != lim {
		t.Fatalf("list: %+v", list)
	}
	if _, err := b.CellCreate(ctx, ops.CellCreateArgs{Name: cellA, Isolation: "standard", Limits: lim}); err == nil {
		t.Fatal("duplicate create must fail")
	}
}

func TestEgressSetRuleset(t *testing.T) {
	_, b := newMock(t)
	ctx := context.Background()
	createCell(t, b, cellA)
	res, err := b.CellEgressSet(ctx, ops.CellEgressSetArgs{Name: cellA, Mode: "strict",
		Allow: []string{"api.example.com:443", "198.51.100.0/24:8000-8100", "unknown.example.org:443", "[2001:db8::1]:443", "x.example.com:20-30"}})
	if err != nil {
		t.Fatal(err)
	}
	if res.Mode != "strict" || len(res.Allow) != 5 {
		t.Fatalf("%+v", res)
	}
	f := nftFake(b)
	rs := string(f.Stdin[len(f.Stdin)-1])
	for _, want := range []string{
		"ip saddr 10.77.0.10 ip daddr { 203.0.113.7/32 } tcp dport { 443 } accept",
		"ip saddr 10.77.0.10 ip daddr { 198.51.100.0/24 } tcp dport { 8000-8100 } accept",
	} {
		if !strings.Contains(rs, want) {
			t.Errorf("missing %q in\n%s", want, rs)
		}
	}
	for _, bad := range []string{"unknown.example.org", "2001:db8", "20-30", "{ 80, 443 }"} {
		if strings.Contains(rs, bad) {
			t.Errorf("unexpected %q (unresolvable, IPv6, port-25 range and strict mode must not produce rules):\n%s", bad, rs)
		}
	}
	// persisted in the instance: read back through cell.list
	l, _ := b.CellList(ctx, ops.NoArgs{})
	if l.Cells[0].Egress.Mode != "strict" || len(l.Cells[0].Egress.Allow) != 5 {
		t.Fatalf("egress not persisted: %+v", l.Cells[0].Egress)
	}
}

func TestRulesetMailCell(t *testing.T) {
	rs := buildRuleset("nexusbr0", []nftCell{{IP: mustAddr("10.77.0.4"), Mode: "default", Mail: true}, {IP: mustAddr("10.77.0.10"), Mode: "default"}}, []nftPlatform{{IP: mustAddr("10.77.0.2")}, {IP: mustAddr("10.77.0.3"), Ports: "22"}}, netip.MustParsePrefix("10.77.0.0/24"))
	for _, want := range []string{"ip saddr 10.77.0.3 ip daddr 10.77.0.0/24 tcp dport 22 accept", "elements = { 10.77.0.4 }", "ip saddr 10.77.0.4 tcp dport 25 accept", "ip saddr 10.77.0.4 ip daddr != { 10.0.0.0/8, 172.16.0.0/12, 192.168.0.0/16, 169.254.0.0/16, 100.64.0.0/10, 127.0.0.0/8 } tcp dport { 465, 587, 2525 } accept", "ip saddr 10.77.0.10 drop", "ip saddr 10.77.0.2 ip daddr 10.77.0.0/24 accept"} {
		if !strings.Contains(rs, want) {
			t.Errorf("missing %q in\n%s", want, rs)
		}
	}
	if strings.Contains(rs, "ip saddr 10.77.0.10 ip daddr 10.77.0.0/24 accept") {
		t.Error("project cells must not reach each other")
	}
	if strings.Index(rs, "ip saddr 10.77.0.2 ip daddr 10.77.0.0/24 accept") > strings.Index(rs, "ct state new drop") {
		t.Error("the platform accept must come before the drops")
	}
	if strings.Contains(rs, "ip saddr 10.77.0.10 tcp dport 25 accept") {
		t.Error("only mail cells may send on port 25")
	}
}

func TestPlatformEdgeEnsure(t *testing.T) {
	m, b := newMock(t)
	ctx := context.Background()
	ready := false
	m.exec = func(argv []string) (int, string) {
		if len(argv) == 3 && argv[0] == "/usr/bin/test" && argv[2] == edgeReadyMk {
			if ready {
				return 0, ""
			}
			return 1, ""
		}
		if argv[0] == "/usr/bin/sha256sum" { // the signed Caddy is installed: no upgrade
			return 0, b.CaddyEntry.SHA256 + "  " + argv[2] + "\n"
		}
		return 0, ""
	}
	// the Caddy admin API answers once the edge is provisioned
	startCaddy(t, b, nil)
	res, err := b.PlatformCellEnsure(ctx, edgeArgs)
	if err != nil {
		t.Fatal(err)
	}
	if res.Cell != "p-edge" || !res.Changed || res.Version != "1.0.0" {
		t.Fatalf("%+v", res)
	}
	body := m.posts[0]
	nic := body["devices"].(map[string]any)["eth0"].(map[string]any)
	if nic["security.port_isolation"] != nil || nic["ipv4.address"] != "10.77.0.2" {
		t.Errorf("edge must not be port isolated and has a fixed address: %v", nic)
	}
	adm := body["devices"].(map[string]any)["admin"].(map[string]any)
	if adm["type"] != "proxy" || adm["listen"] != "unix:"+b.AdminSocket || adm["connect"] != "tcp:127.0.0.1:2019" || adm["bind"] != "host" {
		t.Errorf("admin proxy: %v", adm)
	}
	if body["config"].(map[string]any)[keyRole] != "edge" || body["config"].(map[string]any)[keyIsol] != nil {
		t.Errorf("edge is a platform cell (role, no isolation marker): %v", body["config"])
	}
	if m.saw("--no-install-recommends caddy") {
		t.Errorf("Debian's Caddy must never be installed: %v", m.execLog())
	}
	if got := string(m.files["p-edge\x00"+edgeCaddyCfg]); !strings.Contains(got, `"listen": "127.0.0.1:2019"`) || !strings.Contains(got, `"nexus"`) {
		t.Errorf("caddy config: %s", got)
	}
	if got := string(m.files["p-edge\x00"+edgeUnit]); !strings.Contains(got, "--resume") {
		t.Errorf("unit: %s", got)
	}
	// platform cells are not project cells
	if l, _ := b.CellList(ctx, ops.NoArgs{}); len(l.Cells) != 0 {
		t.Errorf("cell.list must not show platform cells: %+v", l)
	}
	// idempotent: second call provisions nothing
	ready = true
	n := len(m.execs)
	res, err = b.PlatformCellEnsure(ctx, edgeArgs)
	if err != nil || res.Changed || len(m.execs) != n+2 { // exactly the marker test and the Caddy hash check
		t.Fatalf("not idempotent: %+v %v (%d new execs)", res, err, len(m.execs)-n)
	}
	if res, err := b.PlatformCellEnsure(ctx, ops.PlatformCellEnsureArgs{Role: "ssh", Version: "1", Image: dg}); err != nil {
		t.Fatal("ssh platform cell:", err)
	} else if res.Cell != "p-ssh" || res.Role != "ssh" {
		t.Fatalf("ssh cell: %+v", res)
	}
	// the mail role only creates the cell and puts it into the port-25 set
	if _, err := b.PlatformCellEnsure(ctx, ops.PlatformCellEnsureArgs{Role: "mail", Version: "1", Image: dg}); err != nil {
		t.Fatal(err)
	}
	f := nftFake(b)
	if !strings.Contains(string(f.Stdin[len(f.Stdin)-1]), "elements = { 10.77.0.4 }") {
		t.Error("mail cell must be in mail_cells")
	}
}

// startCaddy serves a minimal Caddy admin API on the edge socket.
func startCaddy(t *testing.T, b *Backend, got *[]string) { startCaddyMock(t, b, got) }

// caddyMock is the state of the Caddy admin API mock: the route list and the other config values by path.
type caddyMock struct {
	mu     sync.Mutex
	routes []json.RawMessage
	cfg    map[string]json.RawMessage
	// failPath makes writes to the path fail with 400 (Caddy refuses a configuration it cannot load)
	failPath string
	// down: Caddy did not start (systemctl is-active caddy: failed); the admin API does not answer
	down bool
}

func (c *caddyMock) Routes() []json.RawMessage {
	c.mu.Lock()
	defer c.mu.Unlock()
	return append([]json.RawMessage{}, c.routes...)
}

// indexOf is the position of the route with that @id (the caller holds the lock), -1 if there is none.
func (c *caddyMock) indexOf(id string) int {
	for i, r := range c.routes {
		var v struct {
			ID string `json:"@id"`
		}
		if json.Unmarshal(r, &v) == nil && v.ID == id {
			return i
		}
	}
	return -1
}

func (c *caddyMock) Config(path string) string {
	c.mu.Lock()
	defer c.mu.Unlock()
	return string(c.cfg[path])
}

func startCaddyMock(t *testing.T, b *Backend, got *[]string) *caddyMock {
	t.Helper()
	os.Remove(b.AdminSocket)
	ln, err := net.Listen("unix", b.AdminSocket)
	if err != nil {
		t.Fatal(err)
	}
	const routesPath = "/config/apps/http/servers/nexus/routes"
	m := &caddyMock{routes: []json.RawMessage{}, cfg: map[string]json.RawMessage{}}
	srv := &http.Server{Handler: http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		body, _ := io.ReadAll(r.Body)
		m.mu.Lock()
		defer m.mu.Unlock()
		if got != nil {
			*got = append(*got, r.Method+" "+r.URL.Path+" host="+r.Host+" "+string(body))
		}
		if m.down {
			http.Error(w, "caddy is not running", 502)
			return
		}
		if r.Method != "GET" && m.failPath != "" && r.URL.Path == m.failPath {
			http.Error(w, "loading new config: invalid directive", 400)
			return
		}
		switch {
		case r.Method == "GET" && strings.HasPrefix(r.URL.Path, "/config/apps/tls"):
			if v, ok := m.cfg[r.URL.Path]; ok {
				w.Write(v)
				return
			}
			http.Error(w, "unknown path", 404)
		case r.Method == "GET":
			json.NewEncoder(w).Encode(m.routes)
		case r.Method == "PATCH" && r.URL.Path == routesPath:
			var rs []json.RawMessage
			if json.Unmarshal(body, &rs) != nil {
				http.Error(w, "not a list", 400)
				return
			}
			m.routes = rs
		case r.Method == "PATCH" && strings.HasPrefix(r.URL.Path, "/id/"): // replaces the route with that @id in place
			if i := m.indexOf(strings.TrimPrefix(r.URL.Path, "/id/")); i >= 0 {
				m.routes[i] = body
				return
			}
			http.Error(w, "unknown id", 404)
		case r.Method == "PATCH" && strings.HasPrefix(r.URL.Path, "/config/"): // replaces an existing key only (real Caddy)
			if _, ok := m.cfg[r.URL.Path]; !ok {
				http.Error(w, "["+r.URL.Path+"] key does not exist", 404)
				return
			}
			m.cfg[r.URL.Path] = body
		case r.Method == "PATCH":
			http.Error(w, "unknown id", 404)
		case r.Method == "PUT" && strings.HasPrefix(r.URL.Path, "/config/") && !strings.Contains(r.URL.Path, "/routes/"): // creates only
			if _, ok := m.cfg[r.URL.Path]; ok {
				http.Error(w, "["+r.URL.Path+"] key already exists: "+r.URL.Path[strings.LastIndex(r.URL.Path, "/")+1:], 500)
				return
			}
			m.cfg[r.URL.Path] = body
		case r.Method == "DELETE" && strings.HasPrefix(r.URL.Path, "/id/"):
			i := m.indexOf(strings.TrimPrefix(r.URL.Path, "/id/"))
			if i < 0 {
				http.Error(w, "unknown id", 404)
				return
			}
			m.routes = append(m.routes[:i:i], m.routes[i+1:]...)
		case r.Method == "POST" && r.URL.Path == routesPath:
			m.routes = append(m.routes, body)
		case r.Method == "POST":
			m.cfg[r.URL.Path] = body
		case r.Method == "DELETE" && strings.HasPrefix(r.URL.Path, "/config/"):
			delete(m.cfg, r.URL.Path)
		case r.Method == "PUT" && strings.Contains(r.URL.Path, "/routes/"): // inserts at the index, as Caddy does
			idx, convErr := strconv.Atoi(r.URL.Path[strings.LastIndex(r.URL.Path, "/")+1:])
			if convErr != nil || idx < 0 || idx > len(m.routes) || len(m.routes) == 0 { // real Caddy 2.6 refuses an index into an empty array
				http.Error(w, "["+r.URL.Path+"] array index out of bounds", 500)
				return
			}
			m.routes = append(m.routes[:idx:idx], append([]json.RawMessage{body}, m.routes[idx:]...)...)
		}
	})}
	go srv.Serve(ln)
	t.Cleanup(func() { srv.Close() })
	return m
}

func TestRouteSetThroughEdge(t *testing.T) {
	m, b := newMock(t)
	ctx := context.Background()
	var calls []string
	startCaddy(t, b, &calls)
	m.exec = func(argv []string) (int, string) { return 0, "" }
	createCell(t, b, cellA)
	if _, err := b.RouteSet(ctx, ops.RouteSetArgs{Host: "a.example.com", Cell: cellA, Service: svcA, Port: 80}); err == nil {
		t.Fatal("route for an unknown service must fail (service.not_found)")
	} else if oe, ok := err.(*ops.Error); !ok || oe.Code != ops.CodeServiceNotFound {
		t.Fatalf("want service.not_found, got %v", err)
	}
	m.instances[cellA]["config"].(map[string]string)[svcKey(svcA)] = `{"kind":"website","port":80,"units":["caddy.service"]}`
	if _, err := b.RouteSet(ctx, ops.RouteSetArgs{Host: "a.example.com", Cell: cellA, Service: svcA, Port: 80}); err == nil {
		t.Fatal("without an edge cell there is nothing to route through")
	}
	if _, err := b.PlatformCellEnsure(ctx, edgeArgs); err != nil {
		t.Fatal(err)
	}
	calls = nil
	route, err := b.RouteSet(ctx, ops.RouteSetArgs{Host: "a.example.com", Cell: cellA, Service: svcA, Port: 80})
	if err != nil {
		t.Fatal(err)
	}
	if route.TLS != "pending" {
		t.Errorf("tls = %s without a tunnel", route.TLS)
	}
	joined := strings.Join(calls, "\n")
	if !strings.Contains(joined, `"dial":"10.77.0.10:80"`) || !strings.Contains(joined, "host=localhost:2019") {
		t.Errorf("caddy calls:\n%s", joined)
	}
}

func deploy(a ops.DeployArgs) ops.DeployArgs {
	if a.Cell == "" {
		a.Cell = cellA
	}
	a.Service = svcA
	return a
}

func TestDeployWebsiteStaticAndRollback(t *testing.T) {
	m, b := newMock(t)
	ctx := context.Background()
	createCell(t, b, cellA)
	status := 200
	b.healthURL = healthServer(t, &status)
	m.exec = func(argv []string) (int, string) {
		switch {
		case argv[0] == "/usr/bin/test" && argv[1] == "-f": // markers: nothing provisioned yet
			return 1, ""
		case argv[0] == "/usr/bin/test": // -d www: does not exist
			return 1, ""
		case argv[0] == "/usr/bin/readlink", argv[0] == "/usr/bin/getent" && argv[1] == "passwd":
			return 1, ""
		}
		return 0, ""
	}
	hc := &ops.HealthCheck{Path: "/", ObserveSeconds: 2}
	res, err := b.WorkloadDeploy(ctx, deploy(ops.DeployArgs{Kind: "website", Runtime: "static", HealthCheck: hc}))
	if err != nil {
		t.Fatal(err)
	}
	if res.Outcome != "switched" || !res.Verified || res.ObservedFor != 2 || res.Revision == "" {
		t.Fatalf("%+v", res)
	}
	for _, want := range []string{"apt-get -o DPkg::Lock::Timeout=300 install -y -q --no-install-recommends caddy", "useradd -m -u 1000", "systemctl restart caddy.service"} {
		if !m.saw(want) {
			t.Errorf("missing exec %q in %v", want, m.execLog())
		}
	}
	if !strings.Contains(string(m.files[cellA+"\x00/etc/caddy/Caddyfile"]), "root * /srv/project/www") {
		t.Errorf("Caddyfile: %s", m.files[cellA+"\x00/etc/caddy/Caddyfile"])
	}
	// no placeholder index.html any more: the empty-site default page is shown by the Caddyfile fallback
	if _, ok := m.files[cellA+"\x00/srv/project/www/index.html"]; ok {
		t.Error("an empty website must not get a placeholder index.html")
	}
	cf := string(m.files[cellA+"\x00/etc/caddy/Caddyfile"])
	for _, want := range []string{"try_files {path}index.html {path}index.htm {path}index.php", "rewrite * /empty-site.{nx_lang}.html"} {
		if !strings.Contains(cf, want) {
			t.Errorf("Caddyfile lacks %q: %s", want, cf)
		}
	}
	for _, lang := range []string{"de", "en", "fr", "es"} {
		k := cellA + "\x00/usr/share/opennexus/default-pages/empty-site." + lang + ".html"
		if h := m.fileHdr[k]; h.Get("X-Incus-uid") != "0" || !strings.Contains(string(m.files[k]), "{{.Req.Host | html}}") {
			t.Errorf("empty-site.%s: root-owned page with host template expected, got %v", lang, h)
		}
	}
	// no exec ever runs through a shell
	for _, e := range m.execs {
		if strings.HasSuffix(e[1], "/sh") || strings.HasSuffix(e[1], "/bash") {
			t.Errorf("shell exec: %v", e)
		}
	}
	// status and logs
	m.exec = func(argv []string) (int, string) {
		if argv[0] == "/usr/bin/systemctl" && argv[1] == "show" {
			return 0, "ActiveState=active\nNRestarts=1\nActiveEnterTimestamp=x\n"
		}
		if argv[0] == "/usr/bin/journalctl" {
			return 0, `{"__REALTIME_TIMESTAMP":"1700000000000000","MESSAGE":"hello","PRIORITY":"6"}` + "\n" +
				`{"__REALTIME_TIMESTAMP":"1700000001000000","MESSAGE":"boom","PRIORITY":"3"}` + "\n"
		}
		return 0, ""
	}
	st, err := b.WorkloadStatus(ctx, ops.ServiceRef{Cell: cellA, Service: svcA})
	if err != nil || st.State != "running" || st.Health != "healthy" || st.Restarts != 1 {
		t.Fatalf("%+v %v", st, err)
	}
	logs, err := b.WorkloadLogs(ctx, ops.LogsArgs{Cell: cellA, Service: svcA, Lines: 50})
	if err != nil || len(logs.Lines) != 2 || logs.Lines[1].Stream != "stderr" || logs.Lines[0].Text != "hello" {
		t.Fatalf("%+v %v", logs, err)
	}
	if !m.saw("/usr/bin/journalctl -u caddy.service -n 50 -o json --no-pager") {
		t.Errorf("journal argv: %v", m.execLog())
	}

	// a deploy from a source whose new revision is broken: rolled back, old stays
	status = 500
	m.exec = func(argv []string) (int, string) {
		if argv[0] == "/usr/bin/readlink" {
			return 0, "/srv/project/.releases/old\n"
		}
		return 0, ""
	}
	res, err = b.WorkloadDeploy(ctx, deploy(ops.DeployArgs{Kind: "website", Runtime: "static", HealthCheck: hc,
		Source: &ops.Source{Git: "https://h.example/x.git", Ref: "main"}}))
	if err != nil {
		t.Fatal(err)
	}
	if res.Outcome != "rolled_back" || res.Verified {
		t.Fatalf("%+v", res)
	}
	if !m.saw("/usr/bin/ln -sfn /srv/project/.releases/old /srv/project/www.new") {
		t.Errorf("the previous document root must be restored: %v", m.execLog())
	}
	if !m.saw("/usr/bin/git -C /srv/project/.releases/"+svcA+"/") || !m.saw("fetch -q --depth 1 -- https://h.example/x.git main") {
		t.Errorf("git argv: %v", m.execLog())
	}
	if _, err := b.WorkloadDeploy(ctx, deploy(ops.DeployArgs{Kind: "website", Runtime: "php-legacy"})); err == nil {
		t.Error("php-legacy must say not implemented")
	}
}

func TestDeployNodeApp(t *testing.T) {
	m, b := newMock(t)
	ctx := context.Background()
	createCell(t, b, cellA)
	status := 200
	b.healthURL = healthServer(t, &status)
	m.exec = func(argv []string) (int, string) {
		if argv[0] == "/usr/bin/test" && argv[1] == "-f" && strings.HasSuffix(argv[2], "-ready") || argv[0] == "/usr/bin/test" && strings.Contains(argv[2], "/var/lib/opennexus/rt-") {
			return 0, "" // base and runtime already provisioned
		}
		if argv[0] == "/usr/bin/readlink" {
			return 1, ""
		}
		return 0, ""
	}
	port := 3000
	env := ops.Env{Flat: map[string]string{"SECRET": `a"b\c`, "MODE": "x"}}
	a := deploy(ops.DeployArgs{Kind: "app", Runtime: "auto", Port: &port, Env: env,
		Source:      &ops.Source{Git: "https://h.example/app.git", Ref: "main"},
		HealthCheck: &ops.HealthCheck{Path: "/health", ObserveSeconds: 1}})
	res, err := b.WorkloadDeploy(ctx, a)
	if err != nil || res.Outcome != "switched" || !res.Verified {
		t.Fatalf("%+v %v", res, err)
	}
	if !m.saw("npm ci --ignore-scripts") && !m.saw("npm install --ignore-scripts") {
		t.Errorf("npm must run without install scripts: %v", m.execLog())
	}
	unit := string(m.files[cellA+"\x00/etc/systemd/system/"+svcA+".service"])
	for _, want := range []string{"User=project", "WorkingDirectory=/srv/project/.releases/" + svcA + "/current", "Environment=PORT=3000", "ExecStart=/usr/bin/npm start --silent", "NoNewPrivileges=true"} {
		if !strings.Contains(unit, want) {
			t.Errorf("unit lacks %q:\n%s", want, unit)
		}
	}
	envf := string(m.files[cellA+"\x00"+envDir+"/"+svcA+".env"])
	if envf != "MODE=\"x\"\nSECRET=\"a\\\"b\\\\c\"\n" {
		t.Errorf("env file: %q", envf)
	}
	if h := m.fileHdr[cellA+"\x00"+envDir+"/"+svcA+".env"]; h.Get("X-Incus-mode") != "0600" || h.Get("X-Incus-uid") != "0" {
		t.Errorf("env file must be root-only: %v", h)
	}
	// the candidate ran on another port and was removed again
	if !m.saw("systemctl start "+svcA+"-cand.service") || !m.saw("rm -f -- /etc/systemd/system/"+svcA+"-cand.service") {
		t.Errorf("candidate flow: %v", m.execLog())
	}
	// broken revision: candidate fails, nothing was switched
	status = 503
	m.execs = nil
	res, err = b.WorkloadDeploy(ctx, a)
	if err != nil || res.Outcome != "rolled_back" || res.Verified {
		t.Fatalf("%+v %v", res, err)
	}
	if m.saw("systemctl restart "+svcA+".service") || m.saw("ln -sfn") && m.saw(svcA+"/current.new") {
		t.Errorf("the live revision must stay untouched when the candidate fails: %v", m.execLog())
	}
	// env replacement without a new revision
	status = 200
	if _, err := b.WorkloadRestart(ctx, ops.RestartArgs{Cell: cellA, Service: svcA, Env: &ops.Env{Flat: map[string]string{"A": "1"}}}); err != nil {
		t.Fatal(err)
	}
	if got := string(m.files[cellA+"\x00"+envDir+"/"+svcA+".env"]); got != "A=\"1\"\n" {
		t.Errorf("env replaced completely: %q", got)
	}
}

func TestParseJournalBinaryMessage(t *testing.T) {
	l := parseJournal([]byte(`{"__REALTIME_TIMESTAMP":"1","MESSAGE":[104,105]}` + "\nnot json\n"))
	if len(l) != 1 || l[0].Text != "hi" {
		t.Fatalf("%+v", l)
	}
}

func mustAddr(s string) netip.Addr { return netip.MustParseAddr(s) }

// B-06: even if an entry got past the validation (stored by an older nexusd),
// and for names resolving to private addresses, no rule is generated.
func TestParseAllowDropsPrivateDestinations(t *testing.T) {
	lookup := func(_ context.Context, host string) ([]netip.Addr, error) {
		switch host {
		case "meta.example.com":
			return []netip.Addr{mustAddr("169.254.169.254"), mustAddr("10.1.2.3")}, nil
		case "mixed.example.com":
			return []netip.Addr{mustAddr("127.0.0.1"), mustAddr("203.0.113.9")}, nil
		}
		return nil, fmt.Errorf("no such host")
	}
	for _, e := range []string{"10.0.0.0/8:22", "169.254.169.254:80", "0.0.0.0/0:26-65535", "127.0.0.1:7710", "meta.example.com:80", "192.168.0.0/16:1024-2000"} {
		if a, ok := parseAllow(context.Background(), e, lookup); ok {
			t.Errorf("%q must not produce a rule: %+v", e, a)
		}
	}
	a, ok := parseAllow(context.Background(), "mixed.example.com:443", lookup)
	if !ok || len(a.Dst) != 1 || a.Dst[0].String() != "203.0.113.9/32" {
		t.Errorf("only the public address may stay: %+v", a)
	}
}

// Real VPS 2026-12-03: Debian's Caddy in p-edge did not read the environment file, the TLS app failed with
// "{env.NEXUS_ACME_ACCOUNT_KEY} is empty", and --environ would have printed the key into the journal. An edge provisioned
// by an older nexusd gets the new drop-in at the next ensure, and Caddy restarts with it.
// Without a signed edge Caddy a new edge is refused (no Debian fallback); an edge provisioned earlier keeps running and its old
// drop-in is still brought up to date.
func TestPlatformEdgeRefusesWithoutSignedCaddyAndKeepsOldEdges(t *testing.T) {
	m, b := newMock(t)
	ctx := context.Background()
	b.CaddyBinary, b.CaddyEntry = "", nil
	ready := false
	m.exec = func(argv []string) (int, string) {
		if len(argv) == 3 && argv[0] == "/usr/bin/test" && argv[2] == edgeReadyMk && !ready {
			return 1, ""
		}
		return 0, ""
	}
	startCaddy(t, b, nil)
	if _, err := b.PlatformCellEnsure(ctx, edgeArgs); err == nil || !strings.Contains(err.Error(), "signed edge Caddy required") {
		t.Fatalf("a new edge without the signed Caddy must be refused: %v", err)
	}
	ready = true
	m.files["p-edge\x00"+edgeDropIn] = []byte("[Service]\nExecStart=\nExecStart=/usr/bin/caddy run --environ --resume --config /etc/caddy/nexus.json\nExecReload=\n")
	n := len(m.execs)
	if _, err := b.PlatformCellEnsure(ctx, edgeArgs); err != nil {
		t.Fatal(err)
	}
	if string(m.files["p-edge\x00"+edgeDropIn]) != edgeDropInBody {
		t.Errorf("old drop-in not replaced: %s", m.files["p-edge\x00"+edgeDropIn])
	}
	if !strings.Contains(strings.Join(flatten(m.execs[n:]), " "), "/usr/bin/systemctl restart caddy") {
		t.Errorf("caddy must restart with the new drop-in: %v", m.execs[n:])
	}
	n = len(m.execs)
	if _, err := b.PlatformCellEnsure(ctx, edgeArgs); err != nil {
		t.Fatal(err)
	}
	if strings.Contains(strings.Join(flatten(m.execs[n:]), " "), "restart caddy") {
		t.Error("an up-to-date drop-in must not restart Caddy")
	}
	// the installer skips platform.cell.ensure for an existing edge: edge.acme.set must fix the drop-in itself
	m.files["p-edge\x00"+edgeDropIn] = []byte("[Service]\nExecStart=\nExecStart=/usr/bin/caddy run --environ --resume --config /etc/caddy/nexus.json\nExecReload=\n")
	if _, err := b.EdgeAcmeSet(ctx, ops.EdgeAcmeSetArgs{Email: "ops@example.com", Staging: true, RenewBeforeDays: 30}); err != nil {
		t.Fatal(err)
	}
	if string(m.files["p-edge\x00"+edgeDropIn]) != edgeDropInBody {
		t.Errorf("edge.acme.set must bring the drop-in up to date: %s", m.files["p-edge\x00"+edgeDropIn])
	}
}

// systemd keeps "\n" in a double-quoted value literally (checked with systemd-run): the PEM keeps its real line breaks.
func TestEdgeEnvFileKeepsThePEMLines(t *testing.T) {
	pemKey := "-----BEGIN PRIVATE KEY-----\nMIGHAgEAMBM\n-----END PRIVATE KEY-----"
	got := envFileBody(acmeState{AccountKeyPEM: pemKey + "\n", KeyImported: true, Provider: "cloudflare", CloudflareToken: "tok_abc-123"})
	want := "NEXUS_CLOUDFLARE_API_TOKEN=\"tok_abc-123\"\nNEXUS_ACME_ACCOUNT_KEY=\"" + pemKey + "\"\n"
	if got != want {
		t.Errorf("env file:\n%s\nwant:\n%s", got, want)
	}
}
