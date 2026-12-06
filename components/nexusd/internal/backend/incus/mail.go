package incus

import (
	"context"
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"sync"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/fsutil"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// p-mail: Postfix + Dovecot + Rspamd (ClamAV through the Rspamd antivirus module, Redis for Rspamd) from the Debian
// packages, ADR-0014. nexusd keeps the desired state of domains, mailboxes and aliases itself
// (<NodeDir>/mail/state.json, 0600) and renders the whole configuration of the cell from it (mailconf.go); the
// cell holds the private DKIM keys. Every command is a fixed argv, values are validated by the op arguments.
// Webmail (Roundcube, Radicale) and replication are the next step; they answer backend.error here.

const (
	mailCellName = "p-mail"
	mailReadyMk  = "/var/lib/opennexus/mail-ready"
)

var mailMu sync.Mutex

func (b *Backend) mailDir() string { return filepath.Join(b.NodeDir, "mail") }

func (b *Backend) mailLoad() *mailState {
	st := newMailState()
	if raw, err := os.ReadFile(filepath.Join(b.mailDir(), "state.json")); err == nil {
		_ = json.Unmarshal(raw, st)
	}
	if st.Domains == nil {
		st.Domains = map[string]*mailDomain{}
	}
	if st.Mailboxes == nil {
		st.Mailboxes = map[string]*mailMailbox{}
	}
	if st.Aliases == nil {
		st.Aliases = map[string]*mailAlias{}
	}
	if st.Keys == nil {
		st.Keys = map[string]ops.MailDKIM{}
	}
	return st
}

func (b *Backend) mailSave(st *mailState) error {
	if err := os.MkdirAll(b.mailDir(), 0o700); err != nil {
		return ops.Errorf(ops.CodeBackend, "cannot create the mail state directory")
	}
	raw, _ := json.Marshal(st)
	if err := fsutil.WriteAtomic(filepath.Join(b.mailDir(), "state.json"), raw, 0o600); err != nil {
		return ops.Errorf(ops.CodeBackend, "cannot store the mail state")
	}
	return nil
}

// mailReady fails unless p-mail runs.
func (b *Backend) mailReady(ctx context.Context) error {
	in, err := b.instance(ctx, mailCellName)
	if err != nil || in.Status != "Running" {
		return ops.Errorf(ops.CodeBackend, "the mail cell is not running: run platform.cell.ensure {role: mail} first")
	}
	return nil
}

func (b *Backend) mailRun(ctx context.Context, argv ...string) (execResult, error) {
	return b.run(ctx, mailCellName, argv, execOpts{})
}

// mailTry runs argv and reports whether it exited with 0 (a failing check is not an error).
func (b *Backend) mailTry(ctx context.Context, argv ...string) (execResult, bool) {
	r, err := b.exec(ctx, mailCellName, argv, execOpts{})
	return r, err == nil && r.Code == 0
}

func (b *Backend) mailPut(ctx context.Context, path string, content string, mode string) error {
	return b.putFile(ctx, mailCellName, path, []byte(content), mode, 0, 0)
}

// provisionMail installs the mail stack in p-mail (first run) and writes the configuration from the stored state.
// Re-running it changes nothing that is already in place.
func (b *Backend) provisionMail(ctx context.Context) (changed bool, err error) {
	mailMu.Lock()
	defer mailMu.Unlock()
	ready := false
	if _, ok := b.mailTry(ctx, "/usr/bin/test", "-f", mailReadyMk); ok {
		ready = true
	}
	if !ready {
		if err := b.waitNetwork(ctx, mailCellName); err != nil {
			return false, err
		}
		env := execOpts{Env: map[string]string{"DEBIAN_FRONTEND": "noninteractive"}}
		for _, argv := range [][]string{
			{"/usr/bin/apt-get", "-o", "DPkg::Lock::Timeout=300", "update", "-q"},
			{"/usr/bin/apt-get", "-o", "DPkg::Lock::Timeout=300", "install", "-y", "-q", "--no-install-recommends",
				"postfix", "dovecot-core", "dovecot-imapd", "dovecot-lmtpd", "dovecot-sieve", "rspamd", "redis-server",
				"clamav-daemon", "clamav-freshclam", "openssl", "netcat-openbsd", "iproute2", "ca-certificates"},
		} {
			if _, err := b.run(ctx, mailCellName, argv, env); err != nil {
				return false, err
			}
		}
		// the packages start their daemons with the Debian defaults; the generated configuration replaces them below
		_, _ = b.exec(ctx, mailCellName, []string{"/usr/sbin/groupadd", "-g", "5000", "vmail"}, execOpts{})
		_, _ = b.exec(ctx, mailCellName, []string{"/usr/sbin/useradd", "-u", "5000", "-g", "vmail", "-d", mailVmailDir, "-M", "-s", "/usr/sbin/nologin", "vmail"}, execOpts{})
		for _, argv := range [][]string{
			{"/usr/bin/install", "-d", "-o", "vmail", "-g", "vmail", "-m", "0700", mailVmailDir, mailTrashDir},
			{"/usr/bin/install", "-d", "-m", "0755", mailTLSDir, "/etc/dovecot/sieve", filepath.Dir(mailReadyMk)},
			{"/usr/bin/install", "-d", "-o", "_rspamd", "-g", "_rspamd", "-m", "0750", mailDKIMDir},
		} {
			if _, err := b.run(ctx, mailCellName, argv, execOpts{}); err != nil {
				return false, err
			}
		}
	}
	st := b.mailLoad()
	if err := b.mailEnsureCert(ctx, st); err != nil {
		return false, err
	}
	if err := b.mailApply(ctx, st, !ready); err != nil {
		return false, err
	}
	if !ready {
		// clamd cannot start before freshclam has downloaded the signatures; that needs egress and time, so it is
		// started best effort and reported by mail.selftest
		for _, argv := range [][]string{
			{"/usr/bin/systemctl", "enable", "--now", "redis-server"},
			{"/usr/bin/systemctl", "enable", "--now", "clamav-freshclam"},
			{"/usr/bin/systemctl", "enable", "--now", "clamav-daemon"},
		} {
			_, _ = b.exec(ctx, mailCellName, argv, execOpts{})
		}
		if _, err := b.mailRun(ctx, "/usr/bin/touch", mailReadyMk); err != nil {
			return false, err
		}
	}
	return !ready, nil
}

// mailEnsureCert creates the self-signed certificate of the mail host name if there is none for it. A certificate
// from the edge (ACME) replaces it with mail.cert.sync (next step); until then clients see a self-signed one.
func (b *Backend) mailEnsureCert(ctx context.Context, st *mailState) error {
	want := st.host()
	if _, ok := b.mailTry(ctx, "/usr/bin/test", "-f", mailTLSCert); ok {
		if r, ok := b.mailTry(ctx, "/usr/bin/openssl", "x509", "-in", mailTLSCert, "-noout", "-subject"); ok && strings.Contains(string(r.Stdout), want) {
			return nil
		}
	}
	if _, err := b.mailRun(ctx, "/usr/bin/openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "3650",
		"-keyout", mailTLSKey, "-out", mailTLSCert, "-subj", "/CN="+want, "-addext", "subjectAltName=DNS:"+want); err != nil {
		return err
	}
	if _, err := b.mailRun(ctx, "/usr/bin/chmod", "0600", mailTLSKey); err != nil {
		return err
	}
	st.SelfSigned = true
	return b.mailSave(st)
}

// mailApply renders every global file of the cell from the state, checks it and reloads the services.
// first=true starts them (the Debian defaults ran until now).
func (b *Backend) mailApply(ctx context.Context, st *mailState, first bool) error {
	files := []struct{ path, content, mode string }{
		{"/etc/postfix/main.cf", renderPostfixMain(st), "0644"},
		{"/etc/postfix/master.cf", renderPostfixMaster(), "0644"},
		{"/etc/postfix/vdomains", renderVDomains(st), "0644"},
		{"/etc/postfix/vmailbox", renderVMailbox(st), "0644"},
		{"/etc/postfix/virtual", renderVirtual(st), "0644"},
		{"/etc/postfix/sender_login", renderSenderLogin(st), "0644"},
		{"/etc/postfix/relay_passwd", renderRelayPasswd(st), "0600"},
		{"/etc/dovecot/dovecot.conf", renderDovecot(), "0644"},
		{"/etc/dovecot/users", renderDovecotUsers(st), "0640"},
		{"/etc/rspamd/local.d/settings.conf", renderRspamdSettings(st), "0644"},
		{"/etc/rspamd/local.d/dkim_signing.conf", renderRspamdDKIM(st), "0644"},
		{"/etc/rspamd/local.d/antivirus.conf", renderRspamdAntivirus(st), "0644"},
		{"/etc/rspamd/local.d/greylist.conf", renderRspamdGreylist(st), "0644"},
		{"/etc/rspamd/local.d/ratelimit.conf", renderRspamdRatelimit(st), "0644"},
		{"/etc/rspamd/local.d/redis.conf", rspamdRedis, "0644"},
		{"/etc/rspamd/local.d/worker-controller.inc", rspamdController, "0644"},
		{"/etc/rspamd/local.d/worker-proxy.inc", rspamdProxy, "0644"},
		{"/etc/rspamd/local.d/milter_headers.conf", rspamdMilterHeaders, "0644"},
	}
	for _, f := range files {
		if err := b.mailPut(ctx, f.path, f.content, f.mode); err != nil {
			return err
		}
	}
	if _, err := b.mailRun(ctx, "/usr/bin/chown", "root:dovecot", "/etc/dovecot/users"); err != nil {
		return err
	}
	for _, m := range []string{"vdomains", "vmailbox", "virtual", "sender_login", "relay_passwd"} {
		if _, err := b.mailRun(ctx, "/usr/sbin/postmap", "/etc/postfix/"+m); err != nil {
			return err
		}
	}
	if _, err := b.mailRun(ctx, "/usr/sbin/postfix", "check"); err != nil {
		return err
	}
	// Dovecot: the base file must load; the optional sieve file is dropped if this Dovecot does not accept it
	_, _ = b.exec(ctx, mailCellName, []string{"/usr/bin/rm", "-f", "/etc/dovecot/nexus-sieve.conf"}, execOpts{})
	if _, err := b.mailRun(ctx, "/usr/bin/doveconf", "-n"); err != nil {
		return err
	}
	before := renderSieveBefore(st)
	if err := b.mailPut(ctx, "/etc/dovecot/sieve/before.sieve", before, "0644"); err != nil {
		return err
	}
	if err := b.mailPut(ctx, "/etc/dovecot/nexus-sieve.conf", renderDovecotSieve(before != ""), "0644"); err != nil {
		return err
	}
	if _, ok := b.mailTry(ctx, "/usr/bin/doveconf", "-n"); !ok {
		_, _ = b.exec(ctx, mailCellName, []string{"/usr/bin/rm", "-f", "/etc/dovecot/nexus-sieve.conf"}, execOpts{})
		st.SieveError = "this Dovecot did not accept the sieve configuration; forwarding, vacation replies and the junk folder rule are off"
	} else {
		st.SieveError = ""
	}
	if _, err := b.mailRun(ctx, "/usr/bin/rspamadm", "configtest"); err != nil {
		return err
	}
	act := "reload"
	if first {
		act = "restart"
		for _, s := range []string{"postfix", "dovecot", "rspamd"} {
			if _, err := b.mailRun(ctx, "/usr/bin/systemctl", "enable", s); err != nil {
				return err
			}
		}
	}
	for _, s := range []string{"postfix", "dovecot", "rspamd"} {
		if _, err := b.mailRun(ctx, "/usr/bin/systemctl", act, s); err != nil {
			return err
		}
	}
	return b.mailSave(st)
}

// mailDKIMKey makes sure the private key of domain/selector exists in the cell and returns the public record.
// The private key is generated in the cell by rspamadm and never read out.
func (b *Backend) mailDKIMKey(ctx context.Context, st *mailState, domain, selector string) (ops.MailDKIM, error) {
	path := mailKeyPath(domain, selector)
	if _, ok := b.mailTry(ctx, "/usr/bin/test", "-f", path); !ok {
		if _, err := b.mailRun(ctx, "/usr/bin/rspamadm", "dkim_keygen", "-s", selector, "-d", domain, "-b", "2048", "-k", path); err != nil {
			return ops.MailDKIM{}, err
		}
		if _, err := b.mailRun(ctx, "/usr/bin/chown", "_rspamd:_rspamd", path); err != nil {
			return ops.MailDKIM{}, err
		}
		if _, err := b.mailRun(ctx, "/usr/bin/chmod", "0600", path); err != nil {
			return ops.MailDKIM{}, err
		}
		delete(st.Keys, domain+"/"+selector)
	}
	if k, ok := st.Keys[domain+"/"+selector]; ok && k.PublicKey != "" {
		return k, nil
	}
	r, err := b.mailRun(ctx, "/usr/bin/openssl", "rsa", "-in", path, "-pubout")
	if err != nil {
		return ops.MailDKIM{}, err
	}
	pub := pemBody(string(r.Stdout))
	if pub == "" {
		return ops.MailDKIM{}, ops.Errorf(ops.CodeBackend, "no public key for %s._domainkey.%s", selector, domain)
	}
	k := ops.MailDKIM{Selector: selector, PublicKey: pub, DNSName: ops.MailDKIMNames(domain, selector), DNSValue: "v=DKIM1; k=rsa; p=" + pub}
	st.Keys[domain+"/"+selector] = k
	return k, nil
}

// pemBody returns the base64 body of a PEM block without line breaks.
func pemBody(pem string) string {
	var b strings.Builder
	for _, l := range strings.Split(pem, "\n") {
		l = strings.TrimSpace(l)
		if l == "" || strings.HasPrefix(l, "-----") {
			continue
		}
		b.WriteString(l)
	}
	return b.String()
}

func mailNotFoundDomain(d string) error {
	return ops.Errorf(ops.CodeMailDomainNotFound, "mail domain '%s' not found", d)
}

// MailDomainSet creates or updates a domain (and the global mail settings the control plane sends with it).
func (b *Backend) MailDomainSet(ctx context.Context, a ops.MailDomainSetArgs) (ops.MailDomainSetResult, error) {
	if err := b.mailReady(ctx); err != nil {
		return ops.MailDomainSetResult{}, err
	}
	mailMu.Lock()
	defer mailMu.Unlock()
	st := b.mailLoad()
	if d, ok := st.Domains[a.Domain]; ok && d.Pending {
		return ops.MailDomainSetResult{}, ops.Errorf(ops.CodeBackend, "mail domain '%s' is pending deletion", a.Domain)
	}
	key, err := b.mailDKIMKey(ctx, st, a.Domain, a.DKIM.Selector)
	if err != nil {
		return ops.MailDomainSetResult{}, err
	}
	st.Relay, st.Antivirus, st.Greylisting = a.Relay, a.Antivirus, a.Greylisting
	st.MaxMessageMB, st.RetentionDays = a.MaxMessageMB, a.QuarantineRetentionDays
	if a.SendLimitPerHour != nil {
		st.SendLimit = *a.SendLimitPerHour
	}
	d := &mailDomain{Selector: a.DKIM.Selector, Spam: a.Spam}
	if a.CatchAll != nil {
		d.CatchAll = *a.CatchAll
	}
	st.Domains[a.Domain] = d
	if err := b.mailApply(ctx, st, false); err != nil {
		return ops.MailDomainSetResult{}, err
	}
	return ops.MailDomainSetResult{Domain: a.Domain, DKIM: key}, nil
}

func mailRFC(t time.Time) string { return t.UTC().Format(time.RFC3339) }

// mailTrashMove moves a data directory into the trash and records it. A missing directory (no mail yet) is not an error.
func (b *Backend) mailTrashMove(ctx context.Context, st *mailState, domain, local, src string, purgeAfter time.Time) error {
	dst := fmt.Sprintf("%s/%s/%s.%d", mailTrashDir, domain, domain, time.Now().Unix())
	if local != "" {
		dst = fmt.Sprintf("%s/%s/%s.%d", mailTrashDir, domain, local, time.Now().Unix())
	}
	if _, ok := b.mailTry(ctx, "/usr/bin/test", "-d", src); ok {
		if _, err := b.mailRun(ctx, "/usr/bin/install", "-d", "-o", "vmail", "-g", "vmail", "-m", "0700", mailTrashDir+"/"+domain); err != nil {
			return err
		}
		if _, err := b.mailRun(ctx, "/usr/bin/mv", "--", src, dst); err != nil {
			return err
		}
		st.Trash = append(st.Trash, mailTrash{Domain: domain, Local: local, Path: dst, PurgeAfter: mailRFC(purgeAfter)})
	}
	return nil
}

// MailDomainDelete stops mail for the domain; the mailboxes go to the trash until mail.purge.
func (b *Backend) MailDomainDelete(ctx context.Context, a ops.MailDomainRef) (ops.MailDeletionResult, error) {
	if err := b.mailReady(ctx); err != nil {
		return ops.MailDeletionResult{}, err
	}
	mailMu.Lock()
	defer mailMu.Unlock()
	st := b.mailLoad()
	d, ok := st.Domains[a.Domain]
	if !ok {
		return ops.MailDeletionResult{}, mailNotFoundDomain(a.Domain)
	}
	if d.Pending {
		return ops.MailDeletionResult{State: "pending_deletion", PurgeAfter: d.PurgeAfter}, nil
	}
	after := time.Now().Add(ops.MailPurgeGrace)
	d.Pending, d.PurgeAfter = true, mailRFC(after)
	for _, m := range st.Mailboxes {
		if m.Domain == a.Domain && !m.Pending {
			m.Pending, m.PurgeAfter = true, d.PurgeAfter
		}
	}
	// mail stops first; the directory moves after the configuration no longer accepts the domain
	if err := b.mailApply(ctx, st, false); err != nil {
		return ops.MailDeletionResult{}, err
	}
	if err := b.mailTrashMove(ctx, st, a.Domain, "", mailVmailDir+"/"+a.Domain, after); err != nil {
		return ops.MailDeletionResult{}, err
	}
	if err := b.mailSave(st); err != nil {
		return ops.MailDeletionResult{}, err
	}
	return ops.MailDeletionResult{State: "pending_deletion", PurgeAfter: d.PurgeAfter}, nil
}

var duSize = regexp.MustCompile(`^(\d+)`)

func (b *Backend) mailUsedMB(ctx context.Context, domain, local string) int {
	r, ok := b.mailTry(ctx, "/usr/bin/du", "-sm", "--", mailMaildir(domain, local))
	if !ok {
		return 0
	}
	var n int
	if m := duSize.FindStringSubmatch(strings.TrimSpace(string(r.Stdout))); m != nil {
		fmt.Sscanf(m[1], "%d", &n)
	}
	return n
}

// MailMailboxSet creates or updates a mailbox; without passwordHash the password stays as it is.
func (b *Backend) MailMailboxSet(ctx context.Context, a ops.MailMailboxSetArgs) (ops.MailMailboxResult, error) {
	if err := b.mailReady(ctx); err != nil {
		return ops.MailMailboxResult{}, err
	}
	mailMu.Lock()
	defer mailMu.Unlock()
	st := b.mailLoad()
	if d, ok := st.Domains[a.Domain]; !ok || d.Pending {
		return ops.MailMailboxResult{}, mailNotFoundDomain(a.Domain)
	}
	addr := a.LocalPart + "@" + a.Domain
	m := st.Mailboxes[addr]
	if m == nil || m.Pending {
		m = &mailMailbox{Domain: a.Domain, Local: a.LocalPart}
	}
	if a.PasswordHash != nil {
		m.Hash = *a.PasswordHash
	}
	m.QuotaMB, m.Enabled, m.SendLimit, m.DisplayName = a.QuotaMB, a.Enabled, a.SendLimitPerHour, a.DisplayName
	m.Forward, m.KeepCopy, m.Auto = a.Forward, a.ForwardKeepCopy, a.Autoresponder
	st.Mailboxes[addr] = m
	if err := b.mailApply(ctx, st, false); err != nil {
		return ops.MailMailboxResult{}, err
	}
	if err := b.mailWriteSieve(ctx, m); err != nil {
		return ops.MailMailboxResult{}, err
	}
	state := "active"
	if !m.Enabled {
		state = "disabled"
	}
	return ops.MailMailboxResult{Address: addr, UsedMB: b.mailUsedMB(ctx, a.Domain, a.LocalPart), State: state}, nil
}

// mailWriteSieve writes (or removes) the personal sieve script of a mailbox: forwarding and vacation reply.
func (b *Backend) mailWriteSieve(ctx context.Context, m *mailMailbox) error {
	dir := mailMaildir(m.Domain, m.Local)
	script := renderMailboxSieve(m)
	if script == "" {
		_, _ = b.exec(ctx, mailCellName, []string{"/usr/bin/rm", "-f", dir + "/.dovecot.sieve"}, execOpts{})
		return nil
	}
	if _, err := b.mailRun(ctx, "/usr/bin/install", "-d", "-o", "vmail", "-g", "vmail", "-m", "0700", mailVmailDir+"/"+m.Domain, dir); err != nil {
		return err
	}
	return b.putFile(ctx, mailCellName, dir+"/.dovecot.sieve", []byte(script), "0600", mailVmailUID, mailVmailUID)
}

// MailMailboxDelete moves the maildir to the trash (mail.purge removes it after the grace period).
func (b *Backend) MailMailboxDelete(ctx context.Context, a ops.MailMailboxRef) (ops.MailDeletionResult, error) {
	if err := b.mailReady(ctx); err != nil {
		return ops.MailDeletionResult{}, err
	}
	mailMu.Lock()
	defer mailMu.Unlock()
	st := b.mailLoad()
	addr := a.LocalPart + "@" + a.Domain
	m, ok := st.Mailboxes[addr]
	if !ok {
		return ops.MailDeletionResult{}, ops.Errorf(ops.CodeMailMailboxNotFound, "mailbox '%s' not found", addr)
	}
	if m.Pending {
		return ops.MailDeletionResult{State: "pending_deletion", PurgeAfter: m.PurgeAfter}, nil
	}
	after := time.Now().Add(ops.MailPurgeGrace)
	m.Pending, m.PurgeAfter = true, mailRFC(after)
	if err := b.mailApply(ctx, st, false); err != nil {
		return ops.MailDeletionResult{}, err
	}
	if err := b.mailTrashMove(ctx, st, a.Domain, a.LocalPart, mailMaildir(a.Domain, a.LocalPart), after); err != nil {
		return ops.MailDeletionResult{}, err
	}
	if err := b.mailSave(st); err != nil {
		return ops.MailDeletionResult{}, err
	}
	return ops.MailDeletionResult{State: "pending_deletion", PurgeAfter: m.PurgeAfter}, nil
}

// MailPurge removes the trash of a domain or a mailbox for good, after the grace period.
func (b *Backend) MailPurge(ctx context.Context, a ops.MailPurgeArgs) (ops.MailPurgeResult, error) {
	if err := b.mailReady(ctx); err != nil {
		return ops.MailPurgeResult{}, err
	}
	mailMu.Lock()
	defer mailMu.Unlock()
	st := b.mailLoad()
	local := ""
	if a.LocalPart != nil {
		local = *a.LocalPart
		if _, ok := st.Mailboxes[local+"@"+a.Domain]; !ok {
			return ops.MailPurgeResult{}, ops.Errorf(ops.CodeMailMailboxNotFound, "mailbox '%s@%s' not found", local, a.Domain)
		}
	} else if _, ok := st.Domains[a.Domain]; !ok {
		return ops.MailPurgeResult{}, mailNotFoundDomain(a.Domain)
	}
	now := time.Now()
	var keep, drop []mailTrash
	for _, t := range st.Trash {
		if t.Domain == a.Domain && (local == "" || t.Local == local) {
			drop = append(drop, t)
		} else {
			keep = append(keep, t)
		}
	}
	// the deletion state of the entity itself also needs its grace period
	var entityAfter string
	if local != "" {
		entityAfter = st.Mailboxes[local+"@"+a.Domain].PurgeAfter
	} else {
		entityAfter = st.Domains[a.Domain].PurgeAfter
	}
	for _, after := range append([]string{entityAfter}, trashAfters(drop)...) {
		if after == "" {
			continue
		}
		if t, err := time.Parse(time.RFC3339, after); err == nil && now.Before(t) && !ops.GraceWaived(ctx) {
			return ops.MailPurgeResult{}, ops.Errorf(ops.CodeMailGracePeriodActive, "the trash is kept until %s", after)
		}
	}
	if entityAfter == "" && len(drop) == 0 {
		return ops.MailPurgeResult{Purged: false}, nil
	}
	for _, t := range drop {
		if !strings.HasPrefix(t.Path, mailTrashDir+"/") || strings.Contains(t.Path, "..") {
			return ops.MailPurgeResult{}, ops.Errorf(ops.CodeBackend, "refusing to purge a path outside the trash")
		}
		if _, err := b.mailRun(ctx, "/usr/bin/rm", "-rf", "--", t.Path); err != nil {
			return ops.MailPurgeResult{}, err
		}
	}
	st.Trash = keep
	if local != "" {
		if m := st.Mailboxes[local+"@"+a.Domain]; m != nil && m.Pending {
			delete(st.Mailboxes, local+"@"+a.Domain)
		}
	} else if st.Domains[a.Domain].Pending {
		for k, m := range st.Mailboxes {
			if m.Domain == a.Domain {
				delete(st.Mailboxes, k)
			}
		}
		for k, al := range st.Aliases {
			if al.Domain == a.Domain {
				delete(st.Aliases, k)
			}
		}
		for k := range st.Keys {
			if strings.HasPrefix(k, a.Domain+"/") {
				_, _ = b.exec(ctx, mailCellName, []string{"/usr/bin/rm", "-f", mailKeyPath(a.Domain, strings.TrimPrefix(k, a.Domain+"/"))}, execOpts{})
				delete(st.Keys, k)
			}
		}
		delete(st.Domains, a.Domain)
	} else {
		for k, m := range st.Mailboxes {
			if m.Domain == a.Domain && m.Pending {
				delete(st.Mailboxes, k)
			}
		}
	}
	if err := b.mailApply(ctx, st, false); err != nil {
		return ops.MailPurgeResult{}, err
	}
	return ops.MailPurgeResult{Purged: true}, nil
}

func trashAfters(t []mailTrash) []string {
	out := make([]string, len(t))
	for i, x := range t {
		out[i] = x.PurgeAfter
	}
	return out
}

// MailAliasSet creates or replaces an alias (source "*" is the catch-all of the domain).
func (b *Backend) MailAliasSet(ctx context.Context, a ops.MailAliasSetArgs) (ops.MailAliasResult, error) {
	if err := b.mailReady(ctx); err != nil {
		return ops.MailAliasResult{}, err
	}
	mailMu.Lock()
	defer mailMu.Unlock()
	st := b.mailLoad()
	if d, ok := st.Domains[a.Domain]; !ok || d.Pending {
		return ops.MailAliasResult{}, mailNotFoundDomain(a.Domain)
	}
	addr := a.Source + "@" + a.Domain
	st.Aliases[addr] = &mailAlias{Domain: a.Domain, Source: a.Source, Dest: a.Destinations, KeepCopy: a.KeepCopy}
	if err := b.mailApply(ctx, st, false); err != nil {
		return ops.MailAliasResult{}, err
	}
	return ops.MailAliasResult{Address: addr}, nil
}

// MailAliasDelete removes an alias; a missing alias is not an error.
func (b *Backend) MailAliasDelete(ctx context.Context, a ops.MailAliasDeleteArgs) (ops.Empty, error) {
	if err := b.mailReady(ctx); err != nil {
		return ops.Empty{}, err
	}
	mailMu.Lock()
	defer mailMu.Unlock()
	st := b.mailLoad()
	if _, ok := st.Domains[a.Domain]; !ok {
		return ops.Empty{}, mailNotFoundDomain(a.Domain)
	}
	delete(st.Aliases, a.Source+"@"+a.Domain)
	return ops.Empty{}, b.mailApply(ctx, st, false)
}

// MailDKIMRotate generates a key for the new selector; the old one stays active until mail.domain.set switches.
func (b *Backend) MailDKIMRotate(ctx context.Context, a ops.MailDKIMRotateArgs) (ops.MailDKIM, error) {
	if err := b.mailReady(ctx); err != nil {
		return ops.MailDKIM{}, err
	}
	mailMu.Lock()
	defer mailMu.Unlock()
	st := b.mailLoad()
	if d, ok := st.Domains[a.Domain]; !ok || d.Pending {
		return ops.MailDKIM{}, mailNotFoundDomain(a.Domain)
	}
	k, err := b.mailDKIMKey(ctx, st, a.Domain, a.Selector)
	if err != nil {
		return ops.MailDKIM{}, err
	}
	return k, b.mailSave(st)
}

// MailReplicationSet: replication (Dovecot dsync; transport between nodes: ADR-0029 phase 3) is the next step.
func (b *Backend) MailReplicationSet(_ context.Context, a ops.MailReplicationSetArgs) (ops.MailReplicationSetResult, error) {
	if a.Role == "none" {
		return ops.MailReplicationSetResult{Role: "none", Status: "off"}, nil
	}
	return ops.MailReplicationSetResult{}, ops.Errorf(ops.CodeBackend, "mail replication is not implemented on this backend yet")
}
