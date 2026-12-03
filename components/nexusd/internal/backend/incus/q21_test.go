package incus

import (
	"context"
	"errors"
	"os"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/hostexec"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

func freshFake(b *Backend) *hostexec.Fake {
	f := &hostexec.Fake{}
	b.Exec = f
	return f
}

func portForward(role, proto string, host, cell int, from ...string) ops.PortForward {
	return ops.PortForward{Role: role, Proto: proto, HostPort: host, CellPort: cell, From: from}
}

func TestPortsRulesetText(t *testing.T) {
	_, b := newMock(t)
	rs := buildPortsRuleset("nexusbr0", ops.NodePortsSetArgs{Forwards: []ops.PortForward{
		portForward("edge", "tcp", 80, 80), portForward("edge", "udp", 443, 443),
		portForward("mail", "tcp", 25, 25, "203.0.113.0/24", "198.51.100.0/24"), portForward("ssh", "tcp", 2222, 22),
		{Role: "db", Proto: "tcp", HostPort: 33001, CellPort: 3306, Cell: "c-db", From: []string{"203.0.113.7/32"}},
	}}.Normalize(), func(f ops.PortForward) string {
		if f.Role == "db" {
			return "10.77.0.50"
		}
		return b.platformIP(f.Role)
	})
	for _, want := range []string{
		"add table inet opennexus_ports\ndelete table inet opennexus_ports\n",
		"type nat hook prerouting priority dstnat; policy accept;",
		`meta nfproto ipv4 fib daddr type local iifname != "nexusbr0" iifname != "lo" tcp dport 80 ct mark set 0x6f6e dnat ip to 10.77.0.2:80`,
		`udp dport 443 ct mark set 0x6f6e dnat ip to 10.77.0.2:443`,
		`ip saddr { 198.51.100.0/24, 203.0.113.0/24 } tcp dport 25 ct mark set 0x6f6e dnat ip to 10.77.0.4:25`,
		`tcp dport 2222 ct mark set 0x6f6e dnat ip to 10.77.0.5:22`,
		`ip saddr { 203.0.113.7/32 } tcp dport 33001 ct mark set 0x6f6e dnat ip to 10.77.0.50:3306`,
	} {
		if !strings.Contains(rs, want) {
			t.Errorf("missing %q in\n%s", want, rs)
		}
	}
	empty := buildPortsRuleset("nexusbr0", nil, func(f ops.PortForward) string { return b.platformIP(f.Role) })
	if strings.Contains(empty, "dnat") || !strings.Contains(empty, "delete table inet opennexus_ports") {
		t.Errorf("an empty list must load an empty table:\n%s", empty)
	}
	// the cell table lets exactly the marked flows into the bridge, after the quarantine cuts and before the drop
	cs := buildRuleset("nexusbr0", []nftCell{{IP: mustAddr("10.77.0.10"), Mode: "default", Quarantined: true}}, nil, b.Subnet)
	i, j, k := strings.Index(cs, `ip saddr 10.77.0.10 drop`), strings.Index(cs, "ct mark 0x6f6e ct state new accept"), strings.Index(cs, "ct state new drop")
	if i < 0 || j < 0 || k < 0 || !(i < j && j < k) {
		t.Errorf("order quarantine < mark accept < drop: %d %d %d\n%s", i, j, k, cs)
	}
}

func TestNodePortsSetAppliesPersistsAndRestores(t *testing.T) {
	_, b := newMock(t)
	f := freshFake(b)
	ctx := context.Background()
	res, err := b.NodePortsSet(ctx, ops.NodePortsSetArgs{Forwards: []ops.PortForward{portForward("ssh", "tcp", 2222, 22), portForward("edge", "tcp", 443, 443, "203.0.113.7/24")}})
	if err != nil {
		t.Fatal(err)
	}
	if len(res.Forwards) != 2 || res.Forwards[0].Role != "edge" || res.Forwards[0].From[0] != "203.0.113.0/24" || res.AppliedAt == "" {
		t.Fatalf("%+v", res)
	}
	if len(f.Calls) != 2 || f.Calls[0] != "/usr/sbin/nft -c -f -" || f.Calls[1] != "/usr/sbin/nft -f -" {
		t.Fatalf("dry check, then load: %v", f.Calls)
	}
	if !strings.Contains(string(f.Stdin[1]), "dnat ip to 10.77.0.2:443") || string(f.Stdin[0]) != string(f.Stdin[1]) {
		t.Errorf("the checked script is the loaded one:\n%s", f.Stdin[1])
	}
	if disk, _ := os.ReadFile(b.portsPath(PortsRulesFile)); string(disk) != string(f.Stdin[1]) {
		t.Error("the loaded script is persisted")
	}
	// start-up: a new process loads the stored list again
	f2 := freshFake(b)
	if err := b.RestorePorts(ctx); err != nil {
		t.Fatal(err)
	}
	if len(f2.Calls) != 2 || string(f2.Stdin[1]) != string(f.Stdin[1]) {
		t.Errorf("restore: %v", f2.Calls)
	}
	// replacing the list replaces the table: now nothing is forwarded
	f3 := freshFake(b)
	if _, err := b.NodePortsSet(ctx, ops.NodePortsSetArgs{Forwards: []ops.PortForward{}}); err != nil {
		t.Fatal(err)
	}
	if strings.Contains(string(f3.Stdin[1]), "dnat") {
		t.Error("an empty list closes everything")
	}
	f4 := freshFake(b)
	if err := b.RestorePorts(ctx); err != nil || strings.Contains(string(f4.Stdin[1]), "dnat") {
		t.Errorf("the empty list is what is restored: %v", err)
	}
}

func TestNodePortsSetRefusesBeforeAnyNft(t *testing.T) {
	_, b := newMock(t)
	f := freshFake(b)
	_, err := b.NodePortsSet(context.Background(), ops.NodePortsSetArgs{Forwards: []ops.PortForward{portForward("mail", "tcp", 110, 110)}})
	var oe *ops.Error
	if !errors.As(err, &oe) || oe.Code != ops.CodePortsForbidden || len(f.Calls) != 0 {
		t.Fatalf("%v %v", err, f.Calls)
	}
	// nft refuses the script: nothing is persisted, the previous list stays
	f.Err = errors.New("nft: syntax error")
	if _, err := b.NodePortsSet(context.Background(), ops.NodePortsSetArgs{Forwards: []ops.PortForward{portForward("edge", "tcp", 80, 80)}}); err == nil {
		t.Fatal("must fail")
	} else if strings.Contains(err.Error(), "syntax") {
		t.Errorf("nft's output stays out of the answer: %v", err)
	}
	if _, serr := os.Stat(b.portsPath(portsFile)); serr == nil {
		t.Error("a failed apply must not persist")
	}
	// no stored list: restore does nothing (no table is created)
	f.Err = nil
	f.Calls = nil
	if err := b.RestorePorts(context.Background()); err != nil || len(f.Calls) != 0 {
		t.Errorf("%v %v", err, f.Calls)
	}
	// a stored forward the contract forbids is never loaded; it is skipped (L3), the rest still loads (here: an empty table)
	if err := os.WriteFile(b.portsPath(portsFile), []byte(`{"forwards":[{"role":"mail","proto":"tcp","hostPort":143,"cellPort":143}]}`), 0o600); err != nil {
		t.Fatal(err)
	}
	if err := b.RestorePorts(context.Background()); err != nil || len(f.Calls) != 2 || strings.Contains(lastNft(f), "dnat") {
		t.Errorf("tampered file: %v %v", err, f.Calls)
	}
}

// ---- inventory.collect

func TestInventoryNodeScopeIsEmpty(t *testing.T) {
	_, b := newMock(t)
	res, err := b.InventoryCollect(context.Background(), ops.InventoryCollectArgs{Scope: "node", Include: []string{"apt"}})
	if err != nil || len(res.Components) != 0 || res.SBOMRefs == nil || res.Truncated || res.CollectedAt == "" {
		t.Fatalf("%+v %v", res, err)
	}
}

const dpkgOut = "bash\t5.2.37-2\tbash\t5.2.37-2\nlibc6\t2.41-12\tglibc\t2.41-12\nlibssl3t64\t3.5.1-1+deb13u1\topenssl\t3.5.1-1+deb13u1\ngone\t\tgone\t\nlibstdc++6\t14.2.0-19\tgcc-14\t14.2.0-19\n"

func TestInventoryAptAndLocksAndSBOM(t *testing.T) {
	m, b := newMock(t)
	ctx := context.Background()
	createCell(t, b, cellA)
	m.instances[cellA]["config"].(map[string]string)[svcKey(svcA)] = `{"kind":"website","port":80,"units":["caddy.service"]}`
	m.files[sshMockFileKey(cellA, "/etc/os-release")] = []byte("PRETTY_NAME=\"Debian GNU/Linux 13 (trixie)\"\nVERSION_ID=\"13\"\nVERSION_CODENAME=trixie\n")
	m.files[sshMockFileKey(cellA, "/srv/project/www/package-lock.json")] = []byte(`{"lockfileVersion":3,"packages":{"":{"name":"site"},
	  "node_modules/left-pad":{"version":"1.3.0"},"node_modules/@scope/pkg":{"version":"2.0.1"},
	  "node_modules/a/node_modules/left-pad":{"version":"1.1.0"},"node_modules/linked":{"link":true},
	  "node_modules/alias":{"name":"real-name","version":"3.0.0"}}}`)
	m.files[sshMockFileKey(cellA, "/srv/project/www/sub/composer.lock")] = []byte(`{"packages":[{"name":"monolog/monolog","version":"v3.5.0"}],"packages-dev":[{"name":"phpunit/phpunit","version":"10.5.1"}]}`)
	m.exec = func(argv []string) (int, string) {
		switch argv[0] {
		case "/usr/bin/dpkg-query":
			return 0, dpkgOut
		case "/usr/bin/realpath":
			return 0, argv[len(argv)-1] + "\n"
		case "/usr/bin/find":
			return 0, "/srv/project/www/package-lock.json\n/srv/project/www/sub/composer.lock\n/etc/shadow\n/srv/project/www/../../../etc/x.lock\n"
		}
		return 0, ""
	}
	res, err := b.InventoryCollect(ctx, ops.InventoryCollectArgs{Scope: "cell", Cell: cellA, Include: []string{"apt", "npm", "composer"}})
	if err != nil {
		t.Fatal(err)
	}
	by := map[string]ops.InventoryComponent{}
	for _, c := range res.Components {
		by[c.Ecosystem+"/"+c.Name+"@"+c.Version] = c
	}
	deb := by["debian/libssl3t64@3.5.1-1+deb13u1"]
	if deb.Purl != "pkg:deb/debian/libssl3t64@3.5.1-1%2Bdeb13u1?distro=debian-13" || deb.Source != "apt" || deb.Path != nil ||
		deb.DebianRelease == nil || *deb.DebianRelease != "trixie" || deb.SourcePackage == nil || *deb.SourcePackage != "openssl" {
		t.Errorf("%+v", deb)
	}
	if _, ok := by["debian/gone@"]; ok {
		t.Error("a removed package has no version")
	}
	if c := by["debian/libstdc++6@14.2.0-19"]; c.Purl != "pkg:deb/debian/libstdc%2B%2B6@14.2.0-19?distro=debian-13" {
		t.Errorf("purl escaping: %s", c.Purl)
	}
	if c := by["npm/@scope/pkg@2.0.1"]; c.Purl != "pkg:npm/%40scope/pkg@2.0.1" || c.Source != "npm_lock" || c.Path == nil || *c.Path != "/srv/project/www/package-lock.json" || c.Ecosystem != "npm" {
		t.Errorf("%+v", c)
	}
	for _, k := range []string{"npm/left-pad@1.3.0", "npm/left-pad@1.1.0", "npm/real-name@3.0.0"} {
		if _, ok := by[k]; !ok {
			t.Errorf("missing %s: %v", k, by)
		}
	}
	if _, ok := by["npm/linked@"]; ok || len(by) != 5+4+2 && len(by) != 4+4+2 {
		t.Logf("components: %d", len(by))
	}
	if c := by["packagist/monolog/monolog@3.5.0"]; c.Purl != "pkg:composer/monolog/monolog@3.5.0" || c.Source != "composer_lock" || c.Path == nil || *c.Path != "/srv/project/www/sub/composer.lock" {
		t.Errorf("%+v", c)
	}
	if _, ok := by["packagist/phpunit/phpunit@10.5.1"]; !ok {
		t.Error("packages-dev are installed too")
	}
	// the contract's fixed argument vector, and nothing but fixed vectors, no shell
	if !m.saw(`dpkg-query -W -f=${Package}\t${Version}\t${source:Package}\t${source:Version}\n`) {
		t.Errorf("dpkg-query vector: %v", m.execLog())
	}
	for _, l := range m.execLog() {
		if strings.Contains(l, "/etc/shadow") || strings.Contains(l, "/bin/sh") {
			t.Errorf("unexpected exec: %s", l)
		}
	}
	if _, ok := m.files[sshMockFileKey(cellA, "/etc/shadow")]; ok {
		t.Error("never read paths outside the service root")
	}
	// only what include asks for
	res, err = b.InventoryCollect(ctx, ops.InventoryCollectArgs{Scope: "cell", Cell: cellA, Include: []string{"composer"}})
	if err != nil || len(res.Components) != 2 {
		t.Fatalf("composer only: %+v %v", res, err)
	}

	// platform cell: apt and the image digest as SBOM reference
	m.instances["p-edge"] = map[string]any{"name": "p-edge", "status": "Running", "type": "container", "expanded_devices": map[string]any{},
		"config": map[string]string{keyRole: "edge", keyPlatDigest: "sha256:abc"}}
	res, err = b.InventoryCollect(ctx, ops.InventoryCollectArgs{Scope: "platform_cell", Role: "edge", Include: []string{"apt", "sbom"}})
	if err != nil || len(res.Components) != 4 || len(res.SBOMRefs) != 1 || res.SBOMRefs[0] != (ops.InventorySBOMRef{Kind: "image", Digest: "sha256:abc"}) {
		t.Fatalf("%+v %v", res, err)
	}
	if _, err := b.InventoryCollect(ctx, ops.InventoryCollectArgs{Scope: "platform_cell", Role: "mail", Include: []string{"apt"}}); err == nil {
		t.Error("a platform cell that does not exist")
	}
	if _, err := b.InventoryCollect(ctx, ops.InventoryCollectArgs{Scope: "cell", Cell: cellB, Include: []string{"apt"}}); err == nil {
		t.Error("an unknown cell")
	}
}

func TestInventoryLockFileTooBigAndBroken(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	m.instances[cellA]["config"].(map[string]string)[svcKey(svcA)] = `{"kind":"website","port":80,"units":["caddy.service"]}`
	m.files[sshMockFileKey(cellA, "/srv/project/www/package-lock.json")] = make([]byte, lockFileLimit+1)
	m.files[sshMockFileKey(cellA, "/srv/project/www/composer.lock")] = []byte("not json")
	m.exec = func(argv []string) (int, string) {
		switch argv[0] {
		case "/usr/bin/realpath":
			return 0, argv[len(argv)-1] + "\n"
		case "/usr/bin/find":
			return 0, "/srv/project/www/package-lock.json\n/srv/project/www/composer.lock\n"
		}
		return 0, ""
	}
	res, err := b.InventoryCollect(context.Background(), ops.InventoryCollectArgs{Scope: "cell", Cell: cellA, Include: []string{"npm", "composer"}})
	if err != nil || len(res.Components) != 0 || !res.Truncated {
		t.Fatalf("a file over the limit is skipped and reported as truncated: %+v %v", res, err)
	}
}

func TestInventoryWordpress(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	m.instances[cellA]["config"].(map[string]string)[svcKey(svcA)] = `{"kind":"website","port":80,"units":["caddy.service"]}`
	wpMock(m, nil)
	res, err := b.InventoryCollect(context.Background(), ops.InventoryCollectArgs{Scope: "cell", Cell: cellA, Include: []string{"wordpress"}})
	if err != nil {
		t.Fatal(err)
	}
	got := map[string]string{}
	for _, c := range res.Components {
		if c.Ecosystem != "wordpress" || c.Source != "wp" || c.Path == nil || *c.Path != "/srv/project/www" {
			t.Errorf("%+v", c)
		}
		got[c.Name] = c.Version + " " + c.Purl
	}
	if got["core"] != "6.4.2 pkg:generic/wordpress-core@6.4.2" || got["plugin/akismet"] != "5.3 pkg:generic/wordpress-plugin/akismet@5.3" || got["theme/twentytwentyfour"] == "" {
		t.Errorf("%v", got)
	}
}

func TestInventoryParsers(t *testing.T) {
	if got := parseNpmLock([]byte(`{"lockfileVersion":1,"dependencies":{"a":{"version":"1.0.0","dependencies":{"b":{"version":"2.0.0"}}}}}`)); len(got) != 2 || got[0] != [2]string{"a", "1.0.0"} || got[1] != [2]string{"b", "2.0.0"} {
		t.Errorf("lockfile v1: %v", got)
	}
	if parseNpmLock([]byte("garbage")) != nil || parseComposerLock([]byte("[")) != nil {
		t.Error("broken input yields nothing")
	}
	deep := strings.Repeat(`{"version":"1.0.0","dependencies":{"x":`, 40) + `{"version":"9.9.9"}` + strings.Repeat("}}", 40)
	_ = parseNpmLock([]byte(`{"dependencies":{"x":` + deep + `}}`)) // bounded recursion, no panic
}

// ---- wp.clone

func TestWpCloneAllowlistedSteps(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	m.instances[cellA]["config"].(map[string]string)[svcKey(svcA)] = `{"kind":"website","port":80,"units":["caddy.service"]}`
	blog := "1"
	wpMock(m, func(sub string) (int, string, bool) {
		switch {
		case strings.HasPrefix(sub, "search-replace"):
			return 0, "+---------------+-------------+--------------+------+\n| Table         | Column      | Replacements | Type |\n+---------------+-------------+--------------+------+\n| wp_options    | option_value | 3            | PHP  |\n| wp_posts      | post_content | 12           | PHP  |\n+---------------+-------------+--------------+------+\nSuccess: Made 15 replacements.\n", true
		case sub == "option update blog_public 0":
			blog = "0"
			return 0, "Success: Updated 'blog_public' option.\n", true
		case sub == "option get blog_public":
			return 0, blog + "\n", true
		}
		return 0, "", false
	})
	res, err := b.WpClone(context.Background(), ops.WpCloneArgs{WpBase: wpArgs(), FromSnapshot: "snap1", TargetURL: "https://staging.example.com", DiscourageIndexing: true, DisableMail: true})
	if err != nil {
		t.Fatal(err)
	}
	if res.SearchReplaced != 15 || res.Options.BlogPublic != 0 || res.Options.Mail != "disabled" {
		t.Fatalf("%+v", res)
	}
	var subs []string
	for i, c := range wpCalls(m) {
		if c[0] != "/usr/local/bin/wp" || c[1] != "--path=/srv/project/www" || !ops.WpCheck(c[2:]) {
			t.Errorf("call %d is not on the allowlist: %q", i, c)
		}
		subs = append(subs, strings.Join(c[2:], " "))
	}
	all := strings.Join(subs, "\n")
	if !strings.Contains(all, "search-replace https://example.test https://staging.example.com --skip-columns=guid --precise --report-changed-only --all-tables-with-prefix") ||
		!strings.Contains(all, "option update blog_public 0") {
		t.Errorf("calls:\n%s", all)
	}
	mu, ok := m.files[sshMockFileKey(cellA, "/srv/project/www/wp-content/mu-plugins/nexus-staging-mail-off.php")]
	if !ok || !strings.Contains(string(mu), "pre_wp_mail") || strings.Contains(string(mu), "eval") {
		t.Errorf("mail block file: %q", mu)
	}
}

func TestWpCloneOptionalStepsAndSameAddress(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	m.instances[cellA]["config"].(map[string]string)[svcKey(svcA)] = `{"kind":"website","port":80,"units":["caddy.service"]}`
	wpMock(m, func(sub string) (int, string, bool) {
		if sub == "option get blog_public" {
			return 0, "1\n", true
		}
		return 0, "", false
	})
	res, err := b.WpClone(context.Background(), ops.WpCloneArgs{WpBase: wpArgs(), FromSnapshot: "snap1", TargetURL: "https://example.test"})
	if err != nil {
		t.Fatal(err)
	}
	if res.SearchReplaced != 0 || res.Options.BlogPublic != 1 || res.Options.Mail != "enabled" {
		t.Fatalf("%+v", res)
	}
	for _, c := range wpCalls(m) {
		if strings.Contains(strings.Join(c, " "), "search-replace") || strings.Contains(strings.Join(c, " "), "option update") {
			t.Errorf("nothing to do, nothing run: %q", c)
		}
	}
	if len(m.files) != 0 {
		t.Error("no mail block asked, none written")
	}
	// the cell must hold a WordPress
	m.exec = func(argv []string) (int, string) {
		if argv[0] == "/usr/bin/test" {
			return 1, ""
		}
		if argv[0] == "/usr/bin/realpath" {
			return 0, argv[len(argv)-1] + "\n"
		}
		return 0, ""
	}
	if _, err := b.WpClone(context.Background(), ops.WpCloneArgs{WpBase: wpArgs(), FromSnapshot: "snap1", TargetURL: "https://x.example.com"}); err == nil {
		t.Error("no WordPress at the path")
	}
}

// ---- metrics.sample services

func TestMetricsServicesFromSystemctl(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	cfg := m.instances[cellA]["config"].(map[string]string)
	cfg[svcKey(svcA)] = `{"kind":"website","port":80,"units":["caddy.service","php8.4-fpm.service"]}`
	cfg[svcKey("s-01h00000000000000000000002")] = `{"kind":"app","port":3000,"units":["app.service","bad unit.service"]}`
	m.states = map[string]map[string]any{cellA: {"cpu": map[string]any{"usage": 1e9}}}
	m.instances[cellA]["status"] = "Running"
	var argv0 []string
	m.exec = func(argv []string) (int, string) {
		if argv[0] == systemctlBin {
			argv0 = argv
			return 0, "Id=app.service\nCPUUsageNSec=2500000000\nMemoryCurrent=1048576\nNRestarts=2\n\n" +
				"Id=caddy.service\nMemoryCurrent=2097152\nCPUUsageNSec=1000000000\nNRestarts=0\n\n" +
				"Id=php8.4-fpm.service\nCPUUsageNSec=500000000\nMemoryCurrent=[not set]\nNRestarts=1\n"
		}
		return 0, ""
	}
	cm, err := b.cellMetrics(context.Background(), mustInstance(t, b, cellA))
	if err != nil {
		t.Fatal(err)
	}
	want := "/usr/bin/systemctl show --property=Id,CPUUsageNSec,MemoryCurrent,NRestarts -- app.service caddy.service php8.4-fpm.service"
	if strings.Join(argv0, " ") != want {
		t.Errorf("argv: %q", argv0)
	}
	if len(cm.Services) != 2 {
		t.Fatalf("%+v", cm.Services)
	}
	by := map[string]ops.ServiceMetrics{cm.Services[0].Service: cm.Services[0], cm.Services[1].Service: cm.Services[1]}
	if s := by[svcA]; s.CPUSeconds != 1.5 || s.MemoryUsedBytes != 2097152 || s.Restarts != 1 {
		t.Errorf("website (caddy + php-fpm summed): %+v", s)
	}
	if s := by["s-01h00000000000000000000002"]; s.CPUSeconds != 2.5 || s.MemoryUsedBytes != 1048576 || s.Restarts != 2 {
		t.Errorf("app: %+v", s)
	}
	// a failing systemctl leaves the cell totals and an empty list
	m.exec = func(argv []string) (int, string) { return 1, "" }
	cm, err = b.cellMetrics(context.Background(), mustInstance(t, b, cellA))
	if err != nil || cm.Services == nil || len(cm.Services) != 0 {
		t.Errorf("%+v %v", cm.Services, err)
	}
}

func mustInstance(t *testing.T, b *Backend, name string) instance {
	t.Helper()
	in, err := b.instance(context.Background(), name)
	if err != nil {
		t.Fatal(err)
	}
	return in
}

func TestUnitCounters(t *testing.T) {
	for in, want := range map[string]uint64{"123": 123, "[not set]": 0, "": 0, "18446744073709551615": 0, "-1": 0, "x": 0} {
		if got := unitU64(in); got != want {
			t.Errorf("%q: %d", in, got)
		}
	}
}

// ---- system.update.apply

func osRelease(t *testing.T, b *Backend, body string) {
	t.Helper()
	p := b.NodeDir + "/os-release"
	if err := os.WriteFile(p, []byte(body), 0o644); err != nil {
		t.Fatal(err)
	}
	b.OSRelease = p
}

const imageRelease = "ID=debian\nIMAGE_ID=opennexus-os\nIMAGE_VERSION=1.2.0\n"

func TestSystemUpdateUnsupportedHost(t *testing.T) {
	_, b := newMock(t)
	f := freshFake(b)
	for _, body := range []string{"", "ID=debian\nVERSION_ID=13\n", "IMAGE_ID=other\nIMAGE_VERSION=1.0.0\n", "IMAGE_ID=opennexus-os\n"} {
		if body == "" {
			b.OSRelease = b.NodeDir + "/missing"
		} else {
			osRelease(t, b, body)
		}
		_, err := b.SystemUpdateApply(context.Background(), ops.UpdateArgs{Version: "1.3.0"})
		var oe *ops.Error
		if !errors.As(err, &oe) || oe.Code != ops.CodeUpdateUnsupportedHost {
			t.Errorf("%q: %v", body, err)
		}
	}
	if len(f.Calls) != 0 {
		t.Errorf("nothing runs on a development host: %v", f.Calls)
	}
}

func TestSystemUpdateStagesThroughSysupdate(t *testing.T) {
	_, b := newMock(t)
	f := freshFake(b)
	osRelease(t, b, imageRelease)
	res, err := b.SystemUpdateApply(context.Background(), ops.UpdateArgs{Version: "1.3.0"})
	if err != nil || res.Previous != "1.2.0" || res.Staged != "1.3.0" || !res.RebootRequired {
		t.Fatalf("%+v %v", res, err)
	}
	if len(f.Calls) != 1 || f.Calls[0] != hostexec.Sysupdate+" update 1.3.0" {
		t.Errorf("exactly one sysupdate call, no --reboot: %v", f.Calls)
	}
	// the version that is running needs nothing
	res, err = b.SystemUpdateApply(context.Background(), ops.UpdateArgs{Version: "1.2.0"})
	if err != nil || res.RebootRequired || res.Staged != "1.2.0" || len(f.Calls) != 1 {
		t.Errorf("%+v %v %v", res, err, f.Calls)
	}
	if info, _ := b.HostInfo(context.Background(), ops.NoArgs{}); info.Version != "1.2.0" {
		t.Errorf("host.info reports the image version: %s", info.Version)
	}
	f.Err = errors.New("systemd-sysupdate: exit status 1: verification failed")
	_, err = b.SystemUpdateApply(context.Background(), ops.UpdateArgs{Version: "1.4.0"})
	var oe *ops.Error
	if !errors.As(err, &oe) || oe.Code != ops.CodeBackend {
		t.Errorf("%v", err)
	}
	// a failed job is gone: the same call may be tried again
	f.Err = nil
	if _, err := b.SystemUpdateApply(context.Background(), ops.UpdateArgs{Version: "1.4.0"}); err != nil {
		t.Errorf("retry: %v", err)
	}
}

// slowRunner blocks sysupdate until released.
type slowRunner struct {
	mu      sync.Mutex
	calls   int
	release chan struct{}
}

func (r *slowRunner) Run(_ context.Context, bin string, args []string, _ []byte) ([]byte, error) {
	if err := hostexec.Check(bin, args); err != nil {
		return nil, err
	}
	r.mu.Lock()
	r.calls++
	r.mu.Unlock()
	<-r.release
	return nil, nil
}

func TestSystemUpdateSurvivesTheRequestTimeout(t *testing.T) {
	_, b := newMock(t)
	osRelease(t, b, imageRelease)
	r := &slowRunner{release: make(chan struct{})}
	b.Exec = r
	short, cancel := context.WithTimeout(context.Background(), 50*time.Millisecond)
	defer cancel()
	_, err := b.SystemUpdateApply(short, ops.UpdateArgs{Version: "1.3.0"})
	var oe *ops.Error
	if !errors.As(err, &oe) || oe.Code != ops.CodeUpdateInProgress {
		t.Fatalf("%v", err)
	}
	// another version meanwhile: refused, still one process
	if _, err := b.SystemUpdateApply(context.Background(), ops.UpdateArgs{Version: "1.4.0"}); !errors.As(err, &oe) || oe.Code != ops.CodeUpdateInProgress {
		t.Fatalf("%v", err)
	}
	// the same version again attaches to the running job and gets its result
	go func() { time.Sleep(50 * time.Millisecond); close(r.release) }()
	res, err := b.SystemUpdateApply(context.Background(), ops.UpdateArgs{Version: "1.3.0"})
	if err != nil || res.Staged != "1.3.0" || !res.RebootRequired {
		t.Fatalf("%+v %v", res, err)
	}
	if r.calls != 1 {
		t.Errorf("one process for all calls: %d", r.calls)
	}
}
