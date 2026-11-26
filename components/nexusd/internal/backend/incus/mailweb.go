package incus

import (
	"context"
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/fsutil"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Webmail, calendar and contacts in p-mail (ADR-0020, contracts/nexusd-ops.md "Mail"): Roundcube (Debian package,
// php-fpm, nginx on the cell address), the plugins managesieve and nexus_sso, Radicale for CalDAV/CardDAV with the
// login checked against Dovecot. nexusd keeps only the settings (<NodeDir>/mail/webmail.json); the master password of
// the SSO login is generated here, written into two files of the cell and never stored, logged or returned.
//
// Not run on a real host yet: tested against the Incus mock only.

type mailWebState struct {
	Enabled     bool     `json:"enabled"`
	Hostname    *string  `json:"hostname"`
	Hostnames   []string `json:"hostnames,omitempty"`
	Calendar    bool     `json:"calendar"`
	Contacts    bool     `json:"contacts"`
	ProductName string   `json:"productName"`
	LogoURL     *string  `json:"logoUrl"`
	ManageSieve bool     `json:"manageSieve"`
	Routes      []string `json:"routes,omitempty"` // host names routed on the edge
}

func (b *Backend) webLoad() *mailWebState {
	w := &mailWebState{}
	if raw, err := os.ReadFile(filepath.Join(b.mailDir(), "webmail.json")); err == nil {
		_ = json.Unmarshal(raw, w)
	}
	return w
}

func (b *Backend) webSave(w *mailWebState) error {
	if err := os.MkdirAll(b.mailDir(), 0o700); err != nil {
		return ops.Errorf(ops.CodeBackend, "cannot create the mail state directory")
	}
	raw, _ := json.Marshal(w)
	if err := fsutil.WriteAtomic(filepath.Join(b.mailDir(), "webmail.json"), raw, 0o600); err != nil {
		return ops.Errorf(ops.CodeBackend, "cannot store the webmail state")
	}
	return nil
}

func (b *Backend) webTry(ctx context.Context, argv ...string) bool {
	_, ok := b.mailTry(ctx, argv...)
	return ok
}

func (b *Backend) webInstall(ctx context.Context) error {
	if b.webTry(ctx, "/usr/bin/test", "-f", webReadyMk) {
		return nil
	}
	if err := b.waitNetwork(ctx, mailCellName); err != nil {
		return err
	}
	// no database set-up by the package (dbconfig-common): nexusd creates the SQLite file itself
	preseed := "roundcube-core roundcube/dbconfig-install boolean false\nroundcube-core roundcube/dbconfig-upgrade boolean false\n"
	if err := b.mailPut(ctx, "/var/lib/opennexus/roundcube.preseed", preseed, "0600"); err != nil {
		return err
	}
	env := execOpts{Env: map[string]string{"DEBIAN_FRONTEND": "noninteractive"}}
	for _, argv := range [][]string{
		{"/usr/bin/debconf-set-selections", "/var/lib/opennexus/roundcube.preseed"},
		{"/usr/bin/apt-get", "-o", "DPkg::Lock::Timeout=300", "update", "-q"},
		// nginx first: it satisfies the web server dependency of roundcube-core, so apache2 stays out
		{"/usr/bin/apt-get", "-o", "DPkg::Lock::Timeout=300", "install", "-y", "-q", "--no-install-recommends",
			"nginx", "php-fpm", "php-cli", "roundcube-core", "roundcube-sqlite3", "roundcube-plugins",
			"dovecot-managesieved", "radicale", "python3"},
	} {
		if _, err := b.run(ctx, mailCellName, argv, env); err != nil {
			return err
		}
	}
	return nil
}

// webSecrets creates the master password and the Roundcube key once; both files of a pair are written together.
func (b *Backend) webSecrets(ctx context.Context) error {
	if b.webTry(ctx, "/usr/bin/test", "-f", webSSOSecret) && b.webTry(ctx, "/usr/bin/test", "-f", webMasterUsers) &&
		b.webTry(ctx, "/usr/bin/test", "-f", webDESKey) {
		return nil
	}
	secret := randHex(24)
	if err := b.putFile(ctx, mailCellName, webSSOSecret, []byte(secret+"\n"), "0640", 0, webWWWUID); err != nil {
		return err
	}
	if err := b.mailPut(ctx, webMasterUsers, renderMasterUsers(secret), "0640"); err != nil {
		return err
	}
	if _, err := b.mailRun(ctx, "/usr/bin/chown", "root:dovecot", webMasterUsers); err != nil {
		return err
	}
	return b.putFile(ctx, mailCellName, webDESKey, []byte(randHex(12)+"\n"), "0640", 0, webWWWUID)
}

// webDovecot installs the Dovecot include with the master passdb, trying the variants until doveconf accepts one.
// It returns whether managesieve is on; without a master passdb the SSO login cannot work and the call fails.
func (b *Backend) webDovecot(ctx context.Context) (manageSieve bool, err error) {
	for _, v := range []struct {
		key   string
		sieve bool
	}{{"master", true}, {"auth_master", true}, {"master", false}, {"auth_master", false}} {
		if err := b.mailPut(ctx, webDovecotConf, renderDovecotWeb(v.key, v.sieve), "0644"); err != nil {
			return false, err
		}
		if b.webTry(ctx, "/usr/bin/doveconf", "-n") {
			return v.sieve, nil
		}
	}
	_, _ = b.exec(ctx, mailCellName, []string{"/usr/bin/rm", "-f", webDovecotConf}, execOpts{})
	return false, ops.Errorf(ops.CodeBackend, "this Dovecot did not accept the master user configuration; webmail sign-in is not possible")
}

// MailWebmailSet switches Roundcube (and Radicale) in p-mail on or off and applies branding and hostname.
func (b *Backend) MailWebmailSet(ctx context.Context, a ops.MailWebmailSetArgs) (ops.MailWebmailSetResult, error) {
	if err := b.mailReady(ctx); err != nil {
		return ops.MailWebmailSetResult{}, err
	}
	mailMu.Lock()
	defer mailMu.Unlock()
	prev := b.webLoad()
	if !a.Enabled {
		return b.webDisable(ctx, prev, a)
	}
	in, err := b.instance(ctx, mailCellName)
	if err != nil {
		return ops.MailWebmailSetResult{}, err
	}
	ip := in.Config[keyIP]
	if ip == "" {
		return ops.MailWebmailSetResult{}, ops.Errorf(ops.CodeBackend, "the mail cell has no address")
	}
	st := b.mailLoad()
	if err := b.webInstall(ctx); err != nil {
		return ops.MailWebmailSetResult{}, err
	}
	if _, err := b.mailRun(ctx, "/usr/bin/install", "-d", "-o", "www-data", "-g", "www-data", "-m", "0700", webSSODir, webTokenDir); err != nil {
		return ops.MailWebmailSetResult{}, err
	}
	if _, err := b.mailRun(ctx, "/usr/bin/install", "-d", "-o", "www-data", "-g", "www-data", "-m", "0750",
		"/var/lib/roundcube/db", "/var/lib/roundcube/temp", "/var/log/roundcube"); err != nil {
		return ops.MailWebmailSetResult{}, err
	}
	if err := b.webSecrets(ctx); err != nil {
		return ops.MailWebmailSetResult{}, err
	}
	sieve, err := b.webDovecot(ctx)
	if err != nil {
		return ops.MailWebmailSetResult{}, err
	}
	dav := a.Calendar || a.Contacts
	davHost := ""
	if dav && st.Hostname != "" && (a.Hostname == nil || *a.Hostname != st.Hostname) {
		davHost = st.Hostname
	}
	files := []struct{ path, content, mode string }{
		{"/etc/roundcube/config.inc.php", renderRoundcubeConfig(a.ProductName, a.LogoURL, sieve), "0640"},
		{"/usr/share/roundcube/plugins/nexus_sso/nexus_sso.php", nexusSSOPlugin, "0644"},
		// Debian's Roundcube loads plugins from /var/lib/roundcube/plugins (found on the first real host: "Failed to load
		// plugin file /var/lib/roundcube/plugins/nexus_sso/nexus_sso.php", the login page appeared instead of the mailbox)
		{"/var/lib/roundcube/plugins/nexus_sso/nexus_sso.php", nexusSSOPlugin, "0644"},
		{webNginxConf, renderNginxWeb(ip, dav, davHost), "0644"},
		{"/etc/radicale/config", radicaleConfig, "0644"},
		{"/usr/lib/python3/dist-packages/nexus_imap_auth/__init__.py", radicaleAuthModule, "0644"},
	}
	for _, d := range []string{"/usr/share/roundcube/plugins/nexus_sso", "/var/lib/roundcube/plugins/nexus_sso", "/usr/lib/python3/dist-packages/nexus_imap_auth"} {
		if _, err := b.mailRun(ctx, "/usr/bin/install", "-d", "-m", "0755", d); err != nil {
			return ops.MailWebmailSetResult{}, err
		}
	}
	for _, f := range files {
		if err := b.putFile(ctx, mailCellName, f.path, []byte(f.content), f.mode, 0, 0); err != nil {
			return ops.MailWebmailSetResult{}, err
		}
	}
	for _, argv := range [][]string{
		{"/usr/bin/chown", "root:www-data", "/etc/roundcube/config.inc.php"},
		{"/usr/bin/rm", "-f", "/etc/nginx/sites-enabled/default"},
	} {
		if _, err := b.mailRun(ctx, argv...); err != nil {
			return ops.MailWebmailSetResult{}, err
		}
	}
	if !b.webTry(ctx, "/usr/bin/test", "-f", webReadyMk) {
		// Debian 13 ships no bin/initdb.sh (only updatedb.sh): the schema file is read by the sqlite3 CLI (package roundcube-sqlite3).
		// No marker means no finished set-up, so a half-written file of an earlier run is removed first.
		for _, argv := range [][]string{
			{"/usr/bin/rm", "-f", webRoundcubeDB},
			{"/usr/sbin/runuser", "-u", "www-data", "--", "/usr/bin/sqlite3", webRoundcubeDB, ".read /usr/share/roundcube/SQL/sqlite.initial.sql"},
		} {
			if _, err := b.mailRun(ctx, argv...); err != nil {
				return ops.MailWebmailSetResult{}, err
			}
		}
		if _, err := b.mailRun(ctx, "/usr/bin/touch", webReadyMk); err != nil {
			return ops.MailWebmailSetResult{}, err
		}
	}
	if _, err := b.mailRun(ctx, "/usr/sbin/nginx", "-t"); err != nil {
		return ops.MailWebmailSetResult{}, err
	}
	services := []string{"nginx", webPHPService}
	if dav {
		// Debian's radicale runs as user radicale, the package leaves /var/lib/radicale/collections owned by root (found on
		// the first real host: "Permission denied: /var/lib/radicale/collections/collection-root", start limit hit);
		// reset-failed so a unit that hit the start limit earlier can start again.
		for _, argv := range [][]string{
			{"/usr/bin/install", "-d", "-o", "radicale", "-g", "radicale", "-m", "0750", "/var/lib/radicale/collections"},
			{"/usr/bin/chown", "-R", "radicale:radicale", "/var/lib/radicale/collections"},
			{"/usr/bin/systemctl", "reset-failed", "radicale"},
		} {
			if _, err := b.mailRun(ctx, argv...); err != nil {
				return ops.MailWebmailSetResult{}, err
			}
		}
		services = append(services, "radicale")
	} else {
		_, _ = b.exec(ctx, mailCellName, []string{"/usr/bin/systemctl", "disable", "--now", "radicale"}, execOpts{})
	}
	for _, s := range services {
		for _, act := range []string{"enable", "restart"} {
			if _, err := b.mailRun(ctx, "/usr/bin/systemctl", act, s); err != nil {
				return ops.MailWebmailSetResult{}, err
			}
		}
	}
	// the new Dovecot include (master user, managesieve) takes effect with a restart
	if _, err := b.mailRun(ctx, "/usr/bin/systemctl", "restart", "dovecot"); err != nil {
		return ops.MailWebmailSetResult{}, err
	}
	hosts := []string{}
	seen := map[string]bool{}
	addHost := func(h string) {
		if h != "" && !seen[h] {
			seen[h] = true
			hosts = append(hosts, h)
		}
	}
	if a.Hostname != nil {
		addHost(*a.Hostname)
	}
	for _, h := range a.Hostnames {
		addHost(h)
	}
	addHost(davHost)
	b.webRoutes(ctx, ip, prev.Routes, hosts)
	w := &mailWebState{Enabled: true, Hostname: a.Hostname, Hostnames: a.Hostnames, Calendar: a.Calendar, Contacts: a.Contacts,
		ProductName: a.ProductName, LogoURL: a.LogoURL, ManageSieve: sieve, Routes: hosts}
	if err := b.webSave(w); err != nil {
		return ops.MailWebmailSetResult{}, err
	}
	return ops.MailWebmailSetResult{State: "online", Version: b.webVersion(ctx), Hostname: a.Hostname, Hostnames: a.Hostnames}, nil
}

// webVersion reports the installed Roundcube package version (the pinned version if the cell does not tell).
func (b *Backend) webVersion(ctx context.Context) string {
	if r, ok := b.mailTry(ctx, "/usr/bin/dpkg-query", "-W", "-f", "${Version}", "roundcube-core"); ok {
		if v := strings.TrimSpace(string(r.Stdout)); v != "" && len(v) <= 40 && !strings.ContainsAny(v, " \n\"\\") {
			return v
		}
	}
	return ops.MailWebmailVersion
}

// webDisable stops the web services, removes the routes, the master passdb and open tokens. Installed packages and
// the mail data stay.
func (b *Backend) webDisable(ctx context.Context, prev *mailWebState, a ops.MailWebmailSetArgs) (ops.MailWebmailSetResult, error) {
	for _, s := range []string{"nginx", webPHPService, "radicale"} {
		_, _ = b.exec(ctx, mailCellName, []string{"/usr/bin/systemctl", "disable", "--now", s}, execOpts{})
	}
	_, _ = b.exec(ctx, mailCellName, []string{"/usr/bin/find", webTokenDir, "-type", "f", "-delete"}, execOpts{})
	if b.webTry(ctx, "/usr/bin/test", "-f", webDovecotConf) {
		_, _ = b.exec(ctx, mailCellName, []string{"/usr/bin/rm", "-f", webDovecotConf}, execOpts{})
		_, _ = b.exec(ctx, mailCellName, []string{"/usr/bin/systemctl", "restart", "dovecot"}, execOpts{})
	}
	b.webRoutes(ctx, "", prev.Routes, nil)
	w := &mailWebState{Calendar: a.Calendar, Contacts: a.Contacts, ProductName: a.ProductName, LogoURL: a.LogoURL}
	if err := b.webSave(w); err != nil {
		return ops.MailWebmailSetResult{}, err
	}
	return ops.MailWebmailSetResult{State: "off", Version: ops.MailWebmailVersion}, nil
}

// webRoutes keeps the edge in line with the settings (best effort, no edge in development): the fallback route
// /webmail/* plus a host route per name, old host routes are removed. ip == "" removes everything.
func (b *Backend) webRoutes(ctx context.Context, ip string, old, hosts []string) {
	if !b.edgeRunning(ctx) {
		return
	}
	keep := map[string]bool{}
	for _, h := range hosts {
		keep[h] = true
	}
	for _, h := range old {
		if !keep[h] {
			_ = b.caddy.Delete(ctx, h)
		}
	}
	if ip == "" {
		b.edgeSessionDelete(ctx, "webmail", mailCellName, "webmail")
		return
	}
	if err := b.caddy.EnsureDenyFrom(ctx, []string{b.Subnet.Masked().String()}); err != nil {
		return
	}
	// the fallback address works on every host (panel host, server domains)
	_ = b.caddy.SetPrefixSession(ctx, "webmail", mailCellName, "webmail", fmt.Sprintf("%s:%d", ip, webPort))
	for _, h := range hosts {
		_, _ = b.caddy.Set(ctx, ops.RouteSetArgs{Host: h, Cell: mailCellName, Service: "webmail", Port: webPort}, fmt.Sprintf("%s:%d", ip, webPort), b.tlsState())
		b.autoCert(ctx, h)
	}
}

// MailWebmailLoginSet stores the SHA-256 of a one-time token for the nexus_sso plugin: one file per hash in the token
// directory of the cell (0600, owner www-data) with the mailbox and the expiry. The plugin renames the file when it
// redeems the token, so it works once. Old files are removed on every call.
func (b *Backend) MailWebmailLoginSet(ctx context.Context, a ops.MailWebmailLoginSetArgs) (ops.Empty, error) {
	if err := b.mailReady(ctx); err != nil {
		return ops.Empty{}, err
	}
	mailMu.Lock()
	defer mailMu.Unlock()
	st := b.mailLoad()
	m, ok := st.Mailboxes[a.Address]
	_, domain, _ := strings.Cut(a.Address, "@")
	if d := st.Domains[domain]; !ok || m.Pending || d == nil || d.Pending {
		return ops.Empty{}, ops.Errorf(ops.CodeMailMailboxNotFound, "mailbox '%s' not found", a.Address)
	}
	if w := b.webLoad(); !w.Enabled {
		return ops.Empty{}, ops.Errorf(ops.CodeBackend, "webmail is not enabled: run mail.webmail.set first")
	}
	_, _ = b.exec(ctx, mailCellName, []string{"/usr/bin/find", webTokenDir, "-type", "f", "-mmin", "+10", "-delete"}, execOpts{})
	body, _ := json.Marshal(map[string]any{"address": a.Address, "expires": time.Now().Unix() + int64(a.ExpiresInSeconds)})
	if err := b.putFile(ctx, mailCellName, webTokenDir+"/"+a.TokenHash, body, "0600", webWWWUID, webWWWUID); err != nil {
		return ops.Empty{}, err
	}
	return ops.Empty{}, nil
}
