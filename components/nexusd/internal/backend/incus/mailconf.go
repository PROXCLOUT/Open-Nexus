package incus

import (
	"fmt"
	"sort"
	"strconv"
	"strings"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Pure renderers of the p-mail configuration (Postfix 3.10, Dovecot 2.4, Rspamd 3.x of Debian 13). Every value
// they write was validated by the typed op arguments (internal/ops/mail.go); there are no free-form strings except
// the autoresponder texts, which are escaped for Sieve, and the relay password, which only reaches a 0600 file.

const (
	mailVmailUID  = 5000
	mailVmailDir  = "/var/vmail"
	mailTrashDir  = "/var/vmail/.trash"
	mailDKIMDir   = "/var/lib/rspamd/dkim"
	mailTLSDir    = "/etc/ssl/nexus-mail"
	mailTLSCert   = mailTLSDir + "/fullchain.pem"
	mailTLSKey    = mailTLSDir + "/privkey.pem"
	mailFallbackH = "p-mail.localdomain" // until mail.cert.sync names the real host name
	mailRspamdAPI = "127.0.0.1:11334"
)

// mailState is everything nexusd owns about the mail cell (<NodeDir>/mail/state.json, 0600). It holds password
// HASHES (never plaintext) and the smarthost password; private DKIM keys stay in the cell.
type mailState struct {
	Hostname      string                     `json:"hostname,omitempty"`
	SelfSigned    bool                       `json:"selfSigned"`
	Relay         ops.MailRelay              `json:"relay"`
	Antivirus     ops.MailAntivirus          `json:"antivirus"`
	Greylisting   bool                       `json:"greylisting"`
	MaxMessageMB  int                        `json:"maxMessageMB"`
	RetentionDays int                        `json:"retentionDays"`
	SendLimit     int                        `json:"sendLimit"`
	Domains       map[string]*mailDomain     `json:"domains"`
	Mailboxes     map[string]*mailMailbox    `json:"mailboxes"`      // address -> mailbox
	Aliases       map[string]*mailAlias      `json:"aliases"`        // source@domain (or *@domain) -> alias
	Keys          map[string]ops.MailDKIM    `json:"keys"`           // domain/selector -> public part
	Trash         []mailTrash                `json:"trash"`          // deleted data waiting for mail.purge
	Counters      mailCounters               `json:"counters"`       // last rspamd counter reading
	Days          map[string]ops.MailSpamDay `json:"days,omitempty"` // date -> derived daily counters
	SieveError    string                     `json:"sieveError,omitempty"`
}

type mailDomain struct {
	Selector   string       `json:"selector"`
	CatchAll   string       `json:"catchAll,omitempty"`
	Spam       ops.MailSpam `json:"spam"`
	Pending    bool         `json:"pending,omitempty"`
	PurgeAfter string       `json:"purgeAfter,omitempty"`
}

type mailMailbox struct {
	Domain      string                 `json:"domain"`
	Local       string                 `json:"local"`
	Hash        string                 `json:"hash,omitempty"`
	QuotaMB     int                    `json:"quotaMB"`
	Enabled     bool                   `json:"enabled"`
	SendLimit   *int                   `json:"sendLimit,omitempty"`
	DisplayName string                 `json:"displayName,omitempty"`
	Forward     []string               `json:"forward,omitempty"`
	KeepCopy    bool                   `json:"keepCopy,omitempty"`
	Auto        *ops.MailAutoresponder `json:"auto,omitempty"`
	Pending     bool                   `json:"pending,omitempty"`
	PurgeAfter  string                 `json:"purgeAfter,omitempty"`
}

type mailAlias struct {
	Domain   string   `json:"domain"`
	Source   string   `json:"source"`
	Dest     []string `json:"dest"`
	KeepCopy bool     `json:"keepCopy"`
}

type mailTrash struct {
	Domain     string `json:"domain"`
	Local      string `json:"local,omitempty"` // empty = the whole domain
	Path       string `json:"path"`
	PurgeAfter string `json:"purgeAfter"`
}

type mailCounters struct {
	Ham, Spam, Virus int
}

func newMailState() *mailState {
	return &mailState{
		Relay: ops.MailRelay{Mode: "direct"}, Antivirus: ops.MailAntivirus{Enabled: true, Action: "quarantine"},
		MaxMessageMB: 25, RetentionDays: 14, SendLimit: 500,
		Domains: map[string]*mailDomain{}, Mailboxes: map[string]*mailMailbox{}, Aliases: map[string]*mailAlias{}, Keys: map[string]ops.MailDKIM{},
	}
}

func (s *mailState) host() string {
	if s.Hostname == "" {
		return mailFallbackH
	}
	return s.Hostname
}

func sortedKeys[V any](m map[string]V) []string {
	k := make([]string, 0, len(m))
	for n := range m {
		k = append(k, n)
	}
	sort.Strings(k)
	return k
}

func (s *mailState) activeDomains() []string {
	var out []string
	for _, d := range sortedKeys(s.Domains) {
		if !s.Domains[d].Pending {
			out = append(out, d)
		}
	}
	return out
}

func (s *mailState) activeMailboxes() []*mailMailbox {
	var out []*mailMailbox
	for _, a := range sortedKeys(s.Mailboxes) {
		m := s.Mailboxes[a]
		if d := s.Domains[m.Domain]; !m.Pending && d != nil && !d.Pending {
			out = append(out, m)
		}
	}
	return out
}

func (s *mailState) activeAliases() []*mailAlias {
	var out []*mailAlias
	for _, a := range sortedKeys(s.Aliases) {
		al := s.Aliases[a]
		if d := s.Domains[al.Domain]; d != nil && !d.Pending {
			out = append(out, al)
		}
	}
	return out
}

func mailMaildir(domain, local string) string { return mailVmailDir + "/" + domain + "/" + local }

// ---- Postfix ----

func renderPostfixMain(s *mailState) string {
	var b strings.Builder
	w := func(f string, a ...any) { fmt.Fprintf(&b, f+"\n", a...) }
	w("# opennexus p-mail - generated by nexusd, do not edit")
	w("compatibility_level = 3.10")
	w("smtpd_banner = $myhostname ESMTP")
	w("biff = no")
	w("append_dot_mydomain = no")
	w("myhostname = %s", s.host())
	w("myorigin = $myhostname")
	w("mydestination = localhost")
	w("mynetworks = 127.0.0.0/8 [::1]/128")
	w("inet_interfaces = all")
	w("inet_protocols = ipv4")
	w("recipient_delimiter = +")
	w("message_size_limit = %d", s.MaxMessageMB*1024*1024)
	w("mailbox_size_limit = 0")
	w("virtual_mailbox_domains = hash:/etc/postfix/vdomains")
	w("virtual_mailbox_maps = hash:/etc/postfix/vmailbox")
	w("virtual_alias_maps = hash:/etc/postfix/virtual")
	w("virtual_transport = lmtp:unix:private/dovecot-lmtp")
	w("smtpd_tls_cert_file = %s", mailTLSCert)
	w("smtpd_tls_key_file = %s", mailTLSKey)
	w("smtpd_tls_security_level = may")
	w("smtpd_tls_protocols = >=TLSv1.2")
	w("smtpd_tls_loglevel = 0")
	w("smtp_tls_security_level = may")
	w("smtp_tls_loglevel = 0")
	w("smtpd_sasl_type = dovecot")
	w("smtpd_sasl_path = private/auth")
	w("smtpd_sasl_auth_enable = no")
	w("smtpd_relay_restrictions = permit_mynetworks, permit_sasl_authenticated, defer_unauth_destination")
	// who may use which sender (checkpoint 2, ST-05): a login sends only with addresses of its own mail domain; enforced on the
	// authenticated services in master.cf (reject_sender_login_mismatch)
	w("smtpd_sender_login_maps = hash:/etc/postfix/sender_login")
	w("smtpd_recipient_restrictions = reject_non_fqdn_recipient, reject_unknown_recipient_domain")
	w("smtpd_milters = inet:127.0.0.1:11332")
	w("non_smtpd_milters = $smtpd_milters")
	w("milter_protocol = 6")
	w("milter_default_action = tempfail")
	w("milter_mail_macros = i {mail_addr} {client_addr} {client_name} {auth_authen}")
	if s.Relay.Mode == "smarthost" {
		w("relayhost = [%s]:%d", s.Relay.Host, s.Relay.Port)
		if s.Relay.Username != "" {
			w("smtp_sasl_auth_enable = yes")
			w("smtp_sasl_password_maps = hash:/etc/postfix/relay_passwd")
			w("smtp_sasl_security_options = noanonymous")
		}
		if s.Relay.Port == 465 {
			w("smtp_tls_wrappermode = yes")
			w("smtp_tls_security_level = encrypt")
		} else {
			w("smtp_tls_security_level = encrypt")
		}
	}
	return b.String()
}

func renderPostfixMaster() string {
	return `# opennexus p-mail - generated by nexusd, do not edit
smtp      inet  n       -       y       -       -       smtpd
submission inet n       -       y       -       -       smtpd
  -o syslog_name=postfix/submission
  -o smtpd_tls_security_level=encrypt
  -o smtpd_sasl_auth_enable=yes
  -o smtpd_tls_auth_only=yes
  -o smtpd_sender_restrictions=reject_sender_login_mismatch
  -o smtpd_relay_restrictions=permit_sasl_authenticated,reject
  -o smtpd_recipient_restrictions=
  -o milter_macro_daemon_name=ORIGINATING
127.0.0.1:10587 inet n  -       y       -       -       smtpd
  -o syslog_name=postfix/webmail
  -o smtpd_tls_security_level=none
  -o smtpd_relay_restrictions=permit_mynetworks,reject
  -o smtpd_recipient_restrictions=
  -o milter_macro_daemon_name=ORIGINATING
smtps     inet  n       -       y       -       -       smtpd
  -o syslog_name=postfix/smtps
  -o smtpd_tls_wrappermode=yes
  -o smtpd_sasl_auth_enable=yes
  -o smtpd_sender_restrictions=reject_sender_login_mismatch
  -o smtpd_relay_restrictions=permit_sasl_authenticated,reject
  -o smtpd_recipient_restrictions=
  -o milter_macro_daemon_name=ORIGINATING
pickup    unix  n       -       y       60      1       pickup
cleanup   unix  n       -       y       -       0       cleanup
qmgr      unix  n       -       n       300     1       qmgr
tlsmgr    unix  -       -       y       1000?   1       tlsmgr
rewrite   unix  -       -       y       -       -       trivial-rewrite
bounce    unix  -       -       y       -       0       bounce
defer     unix  -       -       y       -       0       bounce
trace     unix  -       -       y       -       0       bounce
verify    unix  -       -       y       -       1       verify
flush     unix  n       -       y       1000?   0       flush
proxymap  unix  -       -       n       -       -       proxymap
proxywrite unix -       -       n       -       1       proxymap
smtp      unix  -       -       y       -       -       smtp
relay     unix  -       -       y       -       -       smtp
        -o syslog_name=postfix/$service_name
showq     unix  n       -       y       -       -       showq
error     unix  -       -       y       -       -       error
retry     unix  -       -       y       -       -       error
discard   unix  -       -       y       -       -       discard
local     unix  -       n       n       -       -       local
virtual   unix  -       n       n       -       -       virtual
lmtp      unix  -       -       y       -       -       lmtp
anvil     unix  -       -       y       -       1       anvil
scache    unix  -       -       y       -       1       scache
postlog   unix-dgram n  -       n       -       1       postlogd
`
}

func renderVDomains(s *mailState) string {
	var b strings.Builder
	for _, d := range s.activeDomains() {
		fmt.Fprintf(&b, "%s OK\n", d)
	}
	return b.String()
}

// renderSenderLogin is smtpd_sender_login_maps: every address of a mail domain belongs to the logins (mailboxes) of that very
// domain and to nobody else. Without it any mailbox of any customer could send as an address of another customer's domain on
// this server, and rspamd would put that domain's DKIM signature under it (checkpoint 2, ST-05). A domain without a mailbox
// that can log in has no line: nobody sends in its name.
func renderSenderLogin(s *mailState) string {
	logins := map[string][]string{}
	for _, m := range s.activeMailboxes() {
		if m.Enabled && m.Hash != "" {
			logins[m.Domain] = append(logins[m.Domain], m.Local+"@"+m.Domain)
		}
	}
	var b strings.Builder
	for _, d := range s.activeDomains() {
		if len(logins[d]) > 0 {
			fmt.Fprintf(&b, "@%s %s\n", d, strings.Join(logins[d], ","))
		}
	}
	return b.String()
}

func renderVMailbox(s *mailState) string {
	var b strings.Builder
	for _, m := range s.activeMailboxes() {
		fmt.Fprintf(&b, "%s@%s OK\n", m.Local, m.Domain)
	}
	return b.String()
}

// renderVirtual writes the alias map. A catch-all (@domain) would also swallow the real mailboxes, so each mailbox
// maps to itself first. With keepCopy an alias lists its own mailbox next to the destinations.
func renderVirtual(s *mailState) string {
	var b strings.Builder
	boxes := map[string]bool{}
	for _, m := range s.activeMailboxes() {
		boxes[m.Local+"@"+m.Domain] = true
	}
	wildcard := map[string]string{}
	for _, a := range s.activeAliases() {
		dest := append([]string(nil), a.Dest...)
		if a.Source == "*" {
			wildcard[a.Domain] = strings.Join(dest, ", ")
			continue
		}
		self := a.Source + "@" + a.Domain
		if a.KeepCopy && boxes[self] {
			dest = append([]string{self}, dest...)
		}
		fmt.Fprintf(&b, "%s %s\n", self, strings.Join(dest, ", "))
		delete(boxes, self)
	}
	for _, d := range s.activeDomains() {
		if _, ok := wildcard[d]; !ok && s.Domains[d].CatchAll != "" {
			wildcard[d] = s.Domains[d].CatchAll
		}
	}
	for _, d := range sortedKeys(wildcard) {
		for _, m := range s.activeMailboxes() {
			if m.Domain == d && boxes[m.Local+"@"+d] {
				fmt.Fprintf(&b, "%s@%s %s@%s\n", m.Local, d, m.Local, d)
			}
		}
		fmt.Fprintf(&b, "@%s %s\n", d, wildcard[d])
	}
	return b.String()
}

func renderRelayPasswd(s *mailState) string {
	if s.Relay.Mode != "smarthost" || s.Relay.Username == "" {
		return ""
	}
	return fmt.Sprintf("[%s]:%d %s:%s\n", s.Relay.Host, s.Relay.Port, s.Relay.Username, s.Relay.Password)
}

// ---- Dovecot 2.4 ----

func renderDovecot() string {
	return `# opennexus p-mail - generated by nexusd, do not edit
dovecot_config_version = 2.4.0
dovecot_storage_version = 2.4.0
protocols = imap lmtp
listen = *
mail_driver = maildir
mail_home = /var/vmail/%{user | domain}/%{user | username}
mail_path = ~/Maildir
mail_uid = vmail
mail_gid = vmail
first_valid_uid = 5000
auth_mechanisms = plain login
ssl = required
ssl_server_cert_file = ` + mailTLSCert + `
ssl_server_key_file = ` + mailTLSKey + `

passdb passwd-file {
  passwd_file_path = /etc/dovecot/users
}
userdb passwd-file {
  passwd_file_path = /etc/dovecot/users
}

service imap-login {
  inet_listener imap {
    port = 0
  }
  inet_listener imaps {
    port = 993
    ssl = yes
  }
}
service lmtp {
  unix_listener /var/spool/postfix/private/dovecot-lmtp {
    mode = 0600
    user = postfix
    group = postfix
  }
}
service auth {
  unix_listener /var/spool/postfix/private/auth {
    mode = 0660
    user = postfix
    group = postfix
  }
}

namespace inbox {
  inbox = yes
  mailbox Drafts {
    special_use = \Drafts
    auto = subscribe
  }
  mailbox Junk {
    special_use = \Junk
    auto = subscribe
  }
  mailbox Sent {
    special_use = \Sent
    auto = subscribe
  }
  mailbox Trash {
    special_use = \Trash
    auto = subscribe
  }
}

!include_try /etc/dovecot/nexus-sieve.conf
!include_try /etc/dovecot/nexus-web.conf
`
}

// renderDovecotSieve is a separate file: a Dovecot 2.4 syntax slip in the optional features must not take IMAP down
// (the caller checks `doveconf -n` and drops the file if it does not load).
func renderDovecotSieve(before bool) string {
	var b strings.Builder
	b.WriteString("# opennexus p-mail - generated by nexusd, do not edit\n")
	b.WriteString("protocol lmtp {\n  mail_plugins {\n    sieve = yes\n  }\n}\n")
	b.WriteString("sieve_script personal {\n  driver = file\n  path = ~/sieve\n  active_path = ~/.dovecot.sieve\n}\n")
	if before {
		b.WriteString("sieve_script before {\n  type = before\n  driver = file\n  path = /etc/dovecot/sieve/before.sieve\n}\n")
	}
	return b.String()
}

// renderDovecotUsers is the passwd-file: one line per mailbox, the hash exactly as the control plane sent it.
func renderDovecotUsers(s *mailState) string {
	var b strings.Builder
	for _, m := range s.activeMailboxes() {
		hash := m.Hash
		extra := fmt.Sprintf("userdb_quota_storage_size=%dM", m.QuotaMB)
		if hash == "" {
			hash = "*" // no password: nobody can log in
		}
		if !m.Enabled || m.Hash == "" {
			extra += " nologin"
		}
		fmt.Fprintf(&b, "%s@%s:%s:%d:%d::%s::%s\n", m.Local, m.Domain, hash, mailVmailUID, mailVmailUID, mailMaildir(m.Domain, m.Local), extra)
	}
	return b.String()
}

func sieveString(s string) string {
	return `"` + strings.NewReplacer(`\`, `\\`, `"`, `\"`).Replace(s) + `"`
}

func sieveText(body string) string {
	body = strings.ReplaceAll(body, "\r\n", "\n")
	if !strings.HasSuffix(body, "\n") {
		body += "\n"
	}
	lines := strings.Split(strings.TrimSuffix(body, "\n"), "\n")
	for i, l := range lines {
		if strings.HasPrefix(l, ".") {
			lines[i] = "." + l
		}
	}
	return "text:\n" + strings.Join(lines, "\n") + "\n.\n"
}

// renderMailboxSieve is the user's script for forwarding and vacation reply ("" = nothing to do).
func renderMailboxSieve(m *mailMailbox) string {
	auto := m.Auto != nil && m.Auto.Enabled
	if !auto && len(m.Forward) == 0 {
		return ""
	}
	var b strings.Builder
	b.WriteString(`require ["copy", "redirect", "vacation", "date", "relational"];` + "\n")
	if auto {
		vac := "vacation :days 1 :subject " + sieveString(m.Auto.Subject)
		if m.Auto.From != nil {
			vac += " :from " + sieveString(*m.Auto.From)
		}
		vac += " " + sieveText(m.Auto.Body) + ";\n"
		if m.Auto.Until != nil {
			fmt.Fprintf(&b, "if currentdate :value \"le\" \"date\" %s {\n%s}\n", sieveString((*m.Auto.Until)[:10]), vac)
		} else {
			b.WriteString(vac)
		}
	}
	for _, f := range m.Forward {
		if m.KeepCopy {
			fmt.Fprintf(&b, "redirect :copy %s;\n", sieveString(f))
		} else {
			fmt.Fprintf(&b, "redirect %s;\n", sieveString(f))
		}
	}
	return b.String()
}

// renderSieveBefore files spam into Junk for the domains with spam.action junk_folder.
func renderSieveBefore(s *mailState) string {
	var rules strings.Builder
	for _, d := range s.activeDomains() {
		if s.Domains[d].Spam.Action == "junk_folder" {
			fmt.Fprintf(&rules, "if allof (header :contains \"X-Spam\" \"Yes\", envelope :domain :is \"to\" %s) {\n  fileinto \"Junk\";\n  stop;\n}\n", sieveString(d))
		}
	}
	if rules.Len() == 0 {
		return ""
	}
	return "require [\"fileinto\", \"envelope\"];\n" + rules.String()
}

// ---- Rspamd ----

type spamScores struct{ header, reject float64 }

func spamThresholds(sp ops.MailSpam) spamScores {
	switch sp.Level {
	case "relaxed":
		return spamScores{8, 20}
	case "strict":
		return spamScores{4, 10}
	case "custom":
		if sp.Score != nil {
			return spamScores{*sp.Score / 2, *sp.Score}
		}
	}
	return spamScores{6, 15}
}

func f(v float64) string { return strconv.FormatFloat(v, 'f', -1, 64) }

func rspamdIdent(parts ...string) string {
	return "nx_" + strings.NewReplacer(".", "_", "-", "_", "@", "_", "+", "_").Replace(strings.Join(parts, "_"))
}

// allowBlockRcpt turns a list entry into a settings match: "domain" -> "@domain".
func allowBlockMatch(e string) string {
	e = strings.ToLower(e)
	if strings.Contains(e, "@") {
		return e
	}
	return "@" + e
}

// renderRspamdSettings gives each domain its thresholds and lists. Spam below the reject score is marked
// (add header); at the score it is rejected (action reject) or held in quarantine (mark, junk_folder).
func renderRspamdSettings(s *mailState) string {
	var b strings.Builder
	b.WriteString("# opennexus p-mail - generated by nexusd, do not edit\n")
	for _, d := range s.activeDomains() {
		dom := s.Domains[d]
		sc := spamThresholds(dom.Spam)
		fmt.Fprintf(&b, "%s {\n  priority = 5;\n  rcpt = %q;\n  apply {\n    actions {\n", rspamdIdent(d), "@"+d)
		fmt.Fprintf(&b, "      \"add header\" = %s;\n", f(sc.header))
		if dom.Spam.Action == "reject" {
			fmt.Fprintf(&b, "      reject = %s;\n", f(sc.reject))
		} else {
			fmt.Fprintf(&b, "      quarantine = %s;\n      reject = 1000;\n", f(sc.reject))
		}
		b.WriteString("    }\n")
		if !dom.Spam.VirusScan || !s.Antivirus.Enabled {
			b.WriteString("    symbols_disabled = [\"CLAM_VIRUS\"];\n")
		}
		b.WriteString("  }\n}\n")
		for i, e := range dom.Spam.AllowList {
			fmt.Fprintf(&b, "%s {\n  priority = 20;\n  rcpt = %q;\n  from = %q;\n  apply {\n    actions {\n      reject = 1000;\n      quarantine = 1000;\n      \"add header\" = 1000;\n      greylist = 1000;\n    }\n  }\n}\n", rspamdIdent(d, "allow", strconv.Itoa(i)), "@"+d, allowBlockMatch(e))
		}
		for i, e := range dom.Spam.BlockList {
			fmt.Fprintf(&b, "%s {\n  priority = 30;\n  rcpt = %q;\n  from = %q;\n  apply {\n    actions {\n      reject = 0.0001;\n    }\n  }\n}\n", rspamdIdent(d, "block", strconv.Itoa(i)), "@"+d, allowBlockMatch(e))
		}
	}
	return b.String()
}

// allow_username_mismatch = false: mail of a logged-in mailbox is signed only for the domain of that mailbox (checkpoint 2, ST-05).
func renderRspamdDKIM(s *mailState) string {
	var b strings.Builder
	b.WriteString("# opennexus p-mail - generated by nexusd, do not edit\nenabled = true;\nallow_username_mismatch = false;\nsign_authenticated = true;\nsign_local = true;\nuse_domain = \"header\";\nuse_esld = false;\ndomain {\n")
	for _, d := range s.activeDomains() {
		sel := s.Domains[d].Selector
		fmt.Fprintf(&b, "  %q {\n    selector = %q;\n    path = %q;\n  }\n", d, sel, mailKeyPath(d, sel))
	}
	b.WriteString("}\n")
	return b.String()
}

func mailKeyPath(domain, selector string) string {
	return mailDKIMDir + "/" + domain + "." + selector + ".key"
}

func renderRspamdAntivirus(s *mailState) string {
	if !s.Antivirus.Enabled {
		return "# opennexus p-mail - generated by nexusd\nenabled = false;\n"
	}
	var b strings.Builder
	b.WriteString("# opennexus p-mail - generated by nexusd, do not edit\nclamav {\n  type = \"clamav\";\n  servers = \"/run/clamav/clamd.ctl\";\n  symbol = \"CLAM_VIRUS\";\n  scan_mime_parts = true;\n  log_clean = false;\n")
	switch s.Antivirus.Action {
	case "reject":
		b.WriteString("  action = \"reject\";\n")
	case "quarantine":
		b.WriteString("  action = \"quarantine\";\n")
	}
	b.WriteString("  patterns {\n    # symbol_name = \"pattern\";\n  }\n}\n")
	return b.String()
}

func renderRspamdGreylist(s *mailState) string {
	return fmt.Sprintf("# opennexus p-mail - generated by nexusd\nenabled = %t;\n", s.Greylisting)
}

// renderRspamdRatelimit enforces one outgoing limit per authenticated user. Per-mailbox limits are stored and
// shown by the control plane; the cell uses the highest configured value as the common bucket (next step).
func renderRspamdRatelimit(s *mailState) string {
	max := s.SendLimit
	for _, m := range s.activeMailboxes() {
		if m.SendLimit != nil && *m.SendLimit > max {
			max = *m.SendLimit
		}
	}
	if max < 1 {
		max = 500
	}
	return fmt.Sprintf("# opennexus p-mail - generated by nexusd\nrates {\n  user = \"%d / 1h\";\n}\n", max)
}

const rspamdRedis = "# opennexus p-mail - generated by nexusd\nservers = \"127.0.0.1\";\n"

const rspamdController = "# opennexus p-mail - generated by nexusd\nbind_socket = \"" + mailRspamdAPI + "\";\nsecure_ip = \"127.0.0.1\";\n"

const rspamdProxy = "# opennexus p-mail - generated by nexusd\nmilter = yes;\ntimeout = 120s;\nbind_socket = \"127.0.0.1:11332\";\nupstream \"local\" {\n  default = yes;\n  self_scan = yes;\n}\n"

const rspamdMilterHeaders = "# opennexus p-mail - generated by nexusd\nextended_spam_headers = true;\nuse = [\"x-spamd-result\", \"x-spam-level\", \"x-spam\", \"authentication-results\"];\nauthenticated_headers = [\"authentication-results\"];\n"
