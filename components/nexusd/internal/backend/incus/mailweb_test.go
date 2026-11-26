package incus

import (
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// auf echtem Host ungetestet: Roundcube, Radicale, nginx and Dovecot are the Debian packages; the mock only shows
// which files and commands nexusd uses.

// webMock gives the mail mock a file system for `test -f` and `touch` so that re-running keeps what exists.
func webMock(t *testing.T) *mailMock {
	t.Helper()
	mm := newMailMock(t)
	inner := mm.m.exec
	mm.m.exec = func(argv []string) (int, string) {
		if argv[0] == "/usr/bin/test" && len(argv) == 3 && argv[1] == "-f" {
			if _, ok := mm.m.files[mailCellName+"\x00"+argv[2]]; ok {
				return 0, ""
			}
		}
		// reality on Debian 13 (real host 2026-11-26): roundcube-core has no bin/initdb.sh
		for _, a := range argv {
			if strings.HasSuffix(a, "/initdb.sh") {
				return 1, "Could not open input file: " + a
			}
		}
		if argv[0] == "/usr/bin/touch" {
			mm.m.files[mailCellName+"\x00"+argv[1]] = []byte{}
		}
		return inner(argv)
	}
	d := mailDomainArgs("alpha.example")
	if _, err := mm.b.MailDomainSet(mm.ctx, d); err != nil {
		t.Fatal(err)
	}
	h := testHash
	if _, err := mm.b.MailMailboxSet(mm.ctx, ops.MailMailboxSetArgs{Domain: "alpha.example", LocalPart: "info", PasswordHash: &h, QuotaMB: 100, Enabled: true}); err != nil {
		t.Fatal(err)
	}
	return mm
}

func webArgs() ops.MailWebmailSetArgs {
	host := "webmail.srv.example"
	return ops.MailWebmailSetArgs{Enabled: true, Hostname: &host, Calendar: true, Contacts: true, ProductName: "Post"}
}

func TestMailWebmailSetInstallsAndConfigures(t *testing.T) {
	mm := webMock(t)
	a := webArgs()
	logo := "https://cdn.example/logo.png"
	a.LogoURL = &logo
	r, err := mm.b.MailWebmailSet(mm.ctx, a)
	if err != nil || r.State != "online" || r.Hostname == nil || *r.Hostname != "webmail.srv.example" || r.Version == "" {
		t.Fatalf("set: %+v %v", r, err)
	}
	all := strings.Join(flatten(mm.m.execs), " ")
	for _, want := range []string{"roundcube-core", "roundcube-sqlite3", "roundcube-plugins", "dovecot-managesieved", "radicale", "nginx", "php-fpm"} {
		if !strings.Contains(all, want) {
			t.Errorf("package %s not installed", want)
		}
	}
	if strings.Contains(all, "apache2") {
		t.Error("no apache")
	}
	cfg := mm.file("/etc/roundcube/config.inc.php")
	for _, want := range []string{"$config['product_name'] = 'Post';", "managesieve", "nexus_sso", "ssl://127.0.0.1:993", "127.0.0.1:10587", "https://cdn.example/logo.png"} {
		if !strings.Contains(cfg, want) {
			t.Errorf("roundcube config lacks %q:\n%s", want, cfg)
		}
	}
	ng := mm.file(webNginxConf)
	for _, want := range []string{"listen 10.", ":8080 default_server", "NX_SSO_TOKEN $nx_tok", "location ^~ /webmail/", "proxy_pass http://127.0.0.1:5232/", "unix:/run/php/php8.4-fpm.sock"} {
		if !strings.Contains(ng, want) {
			t.Errorf("nginx config lacks %q:\n%s", want, ng)
		}
	}
	if strings.Contains(ng, "listen 0.0.0.0") || strings.Contains(ng, "listen 8080") {
		t.Error("nginx must bind to the cell address only")
	}
	if !strings.Contains(mm.file("/etc/radicale/config"), "type = nexus_imap_auth") || !strings.Contains(mm.file("/usr/lib/python3/dist-packages/nexus_imap_auth/__init__.py"), "IMAP4_SSL") {
		t.Error("radicale auth against dovecot")
	}
	for _, p := range []string{"/usr/share/roundcube/plugins/nexus_sso/nexus_sso.php", "/var/lib/roundcube/plugins/nexus_sso/nexus_sso.php"} { // Debian loads from /var/lib (real host)
		if !strings.Contains(mm.file(p), "hash('sha256', $token)") {
			t.Errorf("plugin missing at %s", p)
		}
		if !strings.Contains(mm.file(p), "set_auth_cookie()") {
			t.Errorf("plugin at %s must set the Roundcube auth cookie after the SSO login", p)
		}
	}
	// master password: in the cell only, in both files, 0600/0640, never in an argument vector
	secret := strings.TrimSpace(mm.file(webSSOSecret))
	if len(secret) != 48 || !strings.Contains(mm.file(webMasterUsers), "{PLAIN}"+secret+"::::::allow_nets=127.0.0.0/8") {
		t.Errorf("master secret: %q / %q", secret, mm.file(webMasterUsers))
	}
	if h := mm.m.fileHdr[mailCellName+"\x00"+webSSOSecret]; h.Get("X-Incus-mode") != "0640" || h.Get("X-Incus-gid") != "33" {
		t.Errorf("secret file mode: %v", h)
	}
	if strings.Contains(all, secret) {
		t.Error("the master password appeared in a command")
	}
	for _, p := range []string{webDovecotConf} {
		if !strings.Contains(mm.file(p), "master = yes") || !strings.Contains(mm.file(p), "port = 4190") {
			t.Errorf("dovecot web include: %s", mm.file(p))
		}
	}
	// real host: the Debian package leaves the storage owned by root while radicale runs as user radicale
	if !mm.ran("/usr/bin/chown", "-R", "radicale:radicale", "/var/lib/radicale/collections") || !mm.ran("/usr/bin/systemctl", "reset-failed", "radicale") {
		t.Error("radicale storage must belong to the radicale user and the unit must be reset before the start")
	}
	if !mm.ran("/usr/sbin/nginx", "-t") || !mm.ran("/usr/bin/systemctl", "restart", "radicale") {
		t.Error("nginx check and radicale start")
	}
	// the stored state carries no secret
	raw, _ := json.Marshal(mm.b.webLoad())
	if strings.Contains(string(raw), secret) {
		t.Error("state must not hold the secret")
	}
	// second run keeps the secret
	if _, err := mm.b.MailWebmailSet(mm.ctx, a); err != nil {
		t.Fatal(err)
	}
	if got := strings.TrimSpace(mm.file(webSSOSecret)); got != secret {
		t.Error("the master password must stay stable")
	}
}

func TestMailWebmailDovecotVariantsAndFailure(t *testing.T) {
	mm := webMock(t)
	inner := mm.m.exec
	mm.m.exec = func(argv []string) (int, string) {
		if argv[0] == "/usr/bin/doveconf" && strings.Contains(mm.file(webDovecotConf), "port = 4190") {
			return 1, "" // this Dovecot refuses managesieve
		}
		return inner(argv)
	}
	if _, err := mm.b.MailWebmailSet(mm.ctx, webArgs()); err != nil {
		t.Fatal(err)
	}
	if strings.Contains(mm.file("/etc/roundcube/config.inc.php"), "managesieve") || !mm.b.webLoad().Enabled || mm.b.webLoad().ManageSieve {
		t.Error("without managesieve the plugin is left out")
	}
	mm.m.exec = func(argv []string) (int, string) {
		if argv[0] == "/usr/bin/doveconf" && strings.Contains(mm.file(webDovecotConf), "passdb") {
			return 1, ""
		}
		return inner(argv)
	}
	if _, err := mm.b.MailWebmailSet(mm.ctx, webArgs()); err == nil {
		t.Error("no accepted master passdb: webmail cannot sign in")
	}
}

func TestMailWebmailLoginSetStoresOnlyTheHash(t *testing.T) {
	mm := webMock(t)
	h := sha256.Sum256([]byte("tok"))
	args := ops.MailWebmailLoginSetArgs{TokenHash: hex.EncodeToString(h[:]), Address: "info@alpha.example", ExpiresInSeconds: 120}
	if _, err := mm.b.MailWebmailLoginSet(mm.ctx, args); err == nil || !strings.Contains(err.Error(), "not enabled") {
		t.Errorf("webmail off: %v", err)
	}
	if _, err := mm.b.MailWebmailSet(mm.ctx, webArgs()); err != nil {
		t.Fatal(err)
	}
	if _, err := mm.b.MailWebmailLoginSet(mm.ctx, args); err != nil {
		t.Fatal(err)
	}
	path := mailCellName + "\x00" + webTokenDir + "/" + args.TokenHash
	hd := mm.m.fileHdr[path]
	if hd.Get("X-Incus-mode") != "0600" || hd.Get("X-Incus-uid") != "33" {
		t.Errorf("token file: %v", hd)
	}
	var d struct {
		Address string
		Expires int64
	}
	if err := json.Unmarshal(mm.m.files[path], &d); err != nil || d.Address != "info@alpha.example" || d.Expires == 0 {
		t.Errorf("token body: %s %v", mm.m.files[path], err)
	}
	if !mm.ran("/usr/bin/find", webTokenDir, "-type", "f", "-mmin", "+10", "-delete") {
		t.Error("expired entries are cleaned up")
	}
	args.Address = "nobody@alpha.example"
	if _, err := mm.b.MailWebmailLoginSet(mm.ctx, args); err == nil || err.(*ops.Error).Code != ops.CodeMailMailboxNotFound {
		t.Errorf("unknown mailbox: %v", err)
	}
}

func TestMailWebmailOffStopsServices(t *testing.T) {
	mm := webMock(t)
	if _, err := mm.b.MailWebmailSet(mm.ctx, webArgs()); err != nil {
		t.Fatal(err)
	}
	off := webArgs()
	off.Enabled = false
	r, err := mm.b.MailWebmailSet(mm.ctx, off)
	if err != nil || r.State != "off" {
		t.Fatalf("off: %+v %v", r, err)
	}
	if !mm.ran("/usr/bin/systemctl", "disable", "--now", "nginx") || !mm.ran("/usr/bin/find", webTokenDir, "-type", "f", "-delete") {
		t.Error("services stop, open tokens go")
	}
	if mm.b.webLoad().Enabled {
		t.Error("state must say off")
	}
}

func TestMailWebmailEdgeRoutes(t *testing.T) {
	mm := webMock(t)
	calls := []string{}
	startCaddy(t, mm.b, &calls)
	if _, err := mm.b.PlatformCellEnsure(mm.ctx, edgeArgs); err != nil {
		t.Fatal(err)
	}
	calls = calls[:0]
	if _, err := mm.b.MailWebmailSet(mm.ctx, webArgs()); err != nil {
		t.Fatal(err)
	}
	joined := strings.Join(calls, "\n")
	for _, want := range []string{`"@id":"nexus-session.webmail.p-mail.webmail"`, `"path":["/webmail/*"]`, `"host":["webmail.srv.example"]`, ":8080"} {
		if !strings.Contains(joined, want) {
			t.Errorf("edge lacks %q:\n%s", want, joined)
		}
	}
	calls = calls[:0]
	off := webArgs()
	off.Enabled = false
	if _, err := mm.b.MailWebmailSet(mm.ctx, off); err != nil {
		t.Fatal(err)
	}
	joined = strings.Join(calls, "\n")
	if !strings.Contains(joined, "DELETE /id/nexus-session.webmail.p-mail.webmail") {
		t.Errorf("session route stays: %s", joined)
	}
}

func TestMailWebmailRenderers(t *testing.T) {
	if got := phpQuote(`a'b\c`); got != `'a\'b\\c'` {
		t.Errorf("phpQuote: %s", got)
	}
	ng := renderNginxWeb("10.1.2.3", true, "mail.srv.example")
	if !strings.Contains(ng, "server_name mail.srv.example;") || strings.Count(ng, "location /dav/") != 2 {
		t.Errorf("dav on the mail host:\n%s", ng)
	}
	if strings.Contains(renderNginxWeb("10.1.2.3", false, ""), "/dav/") {
		t.Error("no calendar and no contacts: no DAV")
	}
	if !strings.Contains(renderPostfixMaster(), "127.0.0.1:10587 inet") || !strings.Contains(renderDovecot(), "nexus-web.conf") {
		t.Error("loopback submission and the dovecot include")
	}
}

// The panel resolves the pattern `webmail.<DOMAIN>` per mail domain and sends the finished names: every one becomes an edge route
// (here: stored as route), duplicates collapse, names that are no longer listed drop out.
func TestMailWebmailSetRoutesEveryResolvedHostname(t *testing.T) {
	mm := webMock(t)
	a := webArgs()
	a.Hostname = nil
	a.Hostnames = []string{"webmail.alpha.example", "webmail.beta.example", "webmail.alpha.example"}
	r, err := mm.b.MailWebmailSet(mm.ctx, a)
	if err != nil || len(r.Hostnames) != 3 {
		t.Fatalf("set: %+v %v", r, err)
	}
	if got := mm.b.webLoad().Routes; strings.Join(got, ",") != "webmail.alpha.example,webmail.beta.example" {
		t.Fatalf("routes: %v", got)
	}
	a.Hostnames = []string{"webmail.beta.example"}
	if _, err := mm.b.MailWebmailSet(mm.ctx, a); err != nil {
		t.Fatal(err)
	}
	if got := mm.b.webLoad().Routes; strings.Join(got, ",") != "webmail.beta.example" {
		t.Fatalf("routes after removal: %v", got)
	}
	a.Hostnames = []string{"Not A Host"}
	if err := a.Validate(); err == nil {
		t.Fatal("an invalid hostname must be rejected")
	}
	a.Hostnames = make([]string, ops.MaxWebmailHostnames+1)
	if err := a.Validate(); err == nil {
		t.Fatal("too many hostnames must be rejected")
	}
}

// Real host 2026-11-26: mail.webmail.set failed with "Could not open input file: /usr/share/roundcube/bin/initdb.sh" (Debian 13 ships only
// updatedb.sh). The schema now comes from SQL/sqlite.initial.sql through the sqlite3 CLI, as www-data, and only once.
func TestMailWebmailSetCreatesTheRoundcubeDatabaseWithoutInitdb(t *testing.T) {
	mm := webMock(t)
	if _, err := mm.b.MailWebmailSet(mm.ctx, webArgs()); err != nil {
		t.Fatalf("set must work without initdb.sh: %v", err)
	}
	all := strings.Join(flatten(mm.m.execs), " ")
	if !strings.Contains(all, "/usr/bin/sqlite3 /var/lib/roundcube/db/roundcube.db .read /usr/share/roundcube/SQL/sqlite.initial.sql") || strings.Contains(all, "initdb.sh") {
		t.Fatalf("database set-up: %s", all)
	}
	before := strings.Count(all, "sqlite.initial.sql")
	if _, err := mm.b.MailWebmailSet(mm.ctx, webArgs()); err != nil {
		t.Fatal(err)
	}
	if after := strings.Count(strings.Join(flatten(mm.m.execs), " "), "sqlite.initial.sql"); after != before {
		t.Fatalf("the schema must be read once, not again on every call (%d -> %d)", before, after)
	}
}
