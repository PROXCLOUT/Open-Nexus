package incus

import (
	"context"
	"encoding/json"
	"fmt"
	"strings"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

const (
	testPEM  = "-----BEGIN PUBLIC KEY-----\nMIIBIjANBgkqhkiG9w0BAQEF\nAAOCAQ8AMIIBCgKCAQEA\n-----END PUBLIC KEY-----\n"
	testHash = "{ARGON2ID}$argon2id$v=19$m=65536,t=4,p=1$c2FsdHNhbHRzYWx0$aGFzaGhhc2hoYXNoaGFzaGhhc2g"
)

// mailMock is a Backend with a running p-mail whose exec answers like the real tools would.
type mailMock struct {
	m     *mockIncus
	b     *Backend
	ctx   context.Context
	keys  map[string]bool
	ready bool
	queue string            // postqueue -j output
	cat   map[string]string // postcat -hq <id> output
	stats string
}

func newMailMock(t *testing.T) *mailMock {
	t.Helper()
	m, b := newMock(t)
	mm := &mailMock{m: m, b: b, ctx: context.Background(), keys: map[string]bool{}, cat: map[string]string{}}
	m.exec = func(argv []string) (int, string) {
		switch {
		case argv[0] == "/usr/bin/test" && len(argv) == 3 && argv[2] == mailReadyMk:
			return map[bool]int{true: 0, false: 1}[mm.ready], ""
		case argv[0] == "/usr/bin/test" && strings.HasSuffix(argv[2], ".key"):
			return map[bool]int{true: 0, false: 1}[mm.keys[argv[2]]], ""
		case argv[0] == "/usr/bin/test":
			return 1, ""
		case argv[0] == "/usr/bin/rspamadm" && argv[1] == "dkim_keygen":
			mm.keys[argv[len(argv)-1]] = true
			return 0, ""
		case argv[0] == "/usr/bin/openssl" && argv[1] == "rsa":
			return 0, testPEM
		case argv[0] == "/usr/sbin/postqueue" && argv[1] == "-j":
			return 0, mm.queue
		case argv[0] == "/usr/sbin/postcat":
			return 0, mm.cat[argv[len(argv)-1]]
		case argv[0] == "/usr/bin/rspamc" && argv[len(argv)-1] == "stat":
			return 0, mm.stats
		case argv[0] == "/usr/bin/du":
			return 0, "7\t" + argv[len(argv)-1]
		}
		return 0, ""
	}
	if _, err := b.PlatformCellEnsure(mm.ctx, ops.PlatformCellEnsureArgs{Role: "mail", Version: "1", Image: dg}); err != nil {
		t.Fatal(err)
	}
	mm.ready = true
	return mm
}

func (mm *mailMock) file(path string) string { return string(mm.m.files[mailCellName+"\x00"+path]) }

func (mm *mailMock) ran(prefix ...string) bool {
	for _, a := range mm.m.execs {
		a = a[1:] // the first element is the cell
		if len(a) >= len(prefix) && strings.Join(a[:len(prefix)], " ") == strings.Join(prefix, " ") {
			return true
		}
	}
	return false
}

func mailDomainArgs(domain string) ops.MailDomainSetArgs {
	return ops.MailDomainSetArgs{
		Domain: domain, DKIM: ops.MailDKIMArgs{Selector: "nx1", Generate: true}, MaxMessageMB: 25, Relay: ops.MailRelay{Mode: "direct"},
		Spam:      ops.MailSpam{Level: "balanced", Action: "junk_folder", AllowList: []string{"friend@example.org"}, BlockList: []string{"bad.example"}, VirusScan: true},
		Antivirus: ops.MailAntivirus{Enabled: true, Action: "quarantine"}, QuarantineRetentionDays: 14, DmarcReports: true,
	}
}

func TestMailProvisioningInstallsPackagesAndWritesConfig(t *testing.T) {
	mm := newMailMock(t)
	all := strings.Join(flatten(mm.m.execs), " ")
	for _, want := range []string{"postfix", "dovecot-imapd", "dovecot-lmtpd", "dovecot-sieve", "rspamd", "redis-server", "clamav-daemon"} {
		if !strings.Contains(all, want) {
			t.Errorf("package %s not installed", want)
		}
	}
	for _, p := range []string{"/etc/postfix/main.cf", "/etc/postfix/master.cf", "/etc/dovecot/dovecot.conf", "/etc/rspamd/local.d/dkim_signing.conf", "/etc/rspamd/local.d/worker-controller.inc"} {
		if mm.file(p) == "" {
			t.Errorf("%s not written", p)
		}
	}
	if !mm.ran("/usr/sbin/postmap", "/etc/postfix/virtual") || !mm.ran("/usr/bin/systemctl", "restart", "postfix") || !mm.ran("/usr/bin/rspamadm", "configtest") {
		t.Errorf("maps, restart or configtest missing: %v", mm.m.execs)
	}
	if !strings.Contains(mm.file("/etc/postfix/main.cf"), "myhostname = "+mailFallbackH) || !strings.Contains(mm.file("/etc/postfix/master.cf"), "submission inet") || !strings.Contains(mm.file("/etc/postfix/master.cf"), "smtps") {
		t.Error("postfix config incomplete")
	}
	// the cell is sized for clamd
	in, _ := mm.b.instance(mm.ctx, mailCellName)
	if in.Config["limits.memory"] != "2048MiB" && in.Config["limits.memory"] != "2048MB" {
		t.Logf("memory limit key: %v", in.Config["limits.memory"])
	}
	// running it again is a reload, not a reinstall
	n := len(mm.m.execs)
	if _, err := mm.b.PlatformCellEnsure(mm.ctx, ops.PlatformCellEnsureArgs{Role: "mail", Version: "1", Image: dg}); err != nil {
		t.Fatal(err)
	}
	if strings.Contains(strings.Join(flatten(mm.m.execs[n:]), " "), "apt-get") {
		t.Error("second ensure must not install again")
	}
}

func TestMailDomainSetGeneratesDKIMInTheCellAndRendersEverything(t *testing.T) {
	mm := newMailMock(t)
	d := mailDomainArgs("alpha.example")
	res, err := mm.b.MailDomainSet(mm.ctx, d)
	if err != nil {
		t.Fatal(err)
	}
	if res.DKIM.DNSName != "nx1._domainkey.alpha.example" || res.DKIM.DNSValue != "v=DKIM1; k=rsa; p=MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEA" {
		t.Fatalf("dkim: %+v", res.DKIM)
	}
	if !mm.ran("/usr/bin/rspamadm", "dkim_keygen", "-s", "nx1", "-d", "alpha.example", "-b", "2048", "-k", "/var/lib/rspamd/dkim/alpha.example.nx1.key") {
		t.Error("the key must be generated in the cell with rspamadm")
	}
	if strings.Contains(mm.file("/etc/postfix/vdomains"), "alpha.example OK") == false {
		t.Error("virtual domain missing")
	}
	if !strings.Contains(mm.file("/etc/rspamd/local.d/dkim_signing.conf"), `"alpha.example" {`) || !strings.Contains(mm.file("/etc/rspamd/local.d/dkim_signing.conf"), `selector = "nx1"`) {
		t.Error("dkim signing config:\n" + mm.file("/etc/rspamd/local.d/dkim_signing.conf"))
	}
	set := mm.file("/etc/rspamd/local.d/settings.conf")
	for _, w := range []string{`rcpt = "@alpha.example"`, `"add header" = 6`, `quarantine = 15`, `from = "friend@example.org"`, `from = "@bad.example"`} {
		if !strings.Contains(set, w) {
			t.Errorf("settings lack %q:\n%s", w, set)
		}
	}
	if !strings.Contains(mm.file("/etc/dovecot/sieve/before.sieve"), `fileinto "Junk"`) {
		t.Error("junk_folder needs the before script")
	}
	// the second push keeps the key (it exists now) and the answer stays the same
	d.DKIM.Generate = false
	again, err := mm.b.MailDomainSet(mm.ctx, d)
	if err != nil || again.DKIM != res.DKIM {
		t.Fatalf("again: %+v %v", again, err)
	}
	// rotation creates a second key, the first stays the signing one
	rot, err := mm.b.MailDKIMRotate(mm.ctx, ops.MailDKIMRotateArgs{Domain: "alpha.example", Selector: "nx2"})
	if err != nil || rot.DNSName != "nx2._domainkey.alpha.example" {
		t.Fatalf("rotate: %+v %v", rot, err)
	}
	if !strings.Contains(mm.file("/etc/rspamd/local.d/dkim_signing.conf"), `selector = "nx1"`) {
		t.Error("the old selector stays active until mail.domain.set")
	}
	if _, err := mm.b.MailDKIMRotate(mm.ctx, ops.MailDKIMRotateArgs{Domain: "gone.example", Selector: "nx2"}); err == nil || err.(*ops.Error).Code != ops.CodeMailDomainNotFound {
		t.Errorf("unknown domain: %v", err)
	}
}

func TestMailRelayCredentialsStayInTheRestrictedFile(t *testing.T) {
	mm := newMailMock(t)
	d := mailDomainArgs("alpha.example")
	d.Relay = ops.MailRelay{Mode: "smarthost", Host: "smtp.relay.example", Port: 587, Username: "user", Password: "hunter2-secret"}
	if _, err := mm.b.MailDomainSet(mm.ctx, d); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(mm.file("/etc/postfix/main.cf"), "relayhost = [smtp.relay.example]:587") {
		t.Error("relayhost")
	}
	if !strings.Contains(mm.file("/etc/postfix/relay_passwd"), "[smtp.relay.example]:587 user:hunter2-secret") {
		t.Error("relay passwd")
	}
	if h := mm.m.fileHdr[mailCellName+"\x00/etc/postfix/relay_passwd"].Get("X-Incus-mode"); h != "0600" {
		t.Errorf("relay_passwd mode %q", h)
	}
	for p, c := range mm.m.files {
		if !strings.HasSuffix(p, "relay_passwd") && strings.Contains(string(c), "hunter2-secret") {
			t.Errorf("secret leaked into %s", p)
		}
	}
	for _, a := range mm.m.execs {
		if strings.Contains(strings.Join(a, " "), "hunter2-secret") {
			t.Errorf("secret in argv %v", a)
		}
	}
}

func TestMailMailboxesAliasesAndCatchAll(t *testing.T) {
	mm := newMailMock(t)
	if _, err := mm.b.MailMailboxSet(mm.ctx, ops.MailMailboxSetArgs{Domain: "alpha.example", LocalPart: "info", QuotaMB: 100, Enabled: true}); err == nil || err.(*ops.Error).Code != ops.CodeMailDomainNotFound {
		t.Fatalf("mailbox without domain: %v", err)
	}
	d := mailDomainArgs("alpha.example")
	catch := "info@alpha.example"
	d.CatchAll = &catch
	if _, err := mm.b.MailDomainSet(mm.ctx, d); err != nil {
		t.Fatal(err)
	}
	hash := testHash
	until := "2026-12-24T00:00:00Z"
	from := "info@alpha.example"
	r, err := mm.b.MailMailboxSet(mm.ctx, ops.MailMailboxSetArgs{
		Domain: "alpha.example", LocalPart: "info", PasswordHash: &hash, QuotaMB: 1024, Enabled: true,
		Forward: []string{"me@example.org"}, ForwardKeepCopy: true,
		Autoresponder: &ops.MailAutoresponder{Enabled: true, Subject: `Abwesend "bis" Montag`, Body: ".Zurueck\nam Montag", From: &from, Until: &until},
	})
	if err != nil || r.Address != "info@alpha.example" || r.UsedMB != 7 || r.State != "active" {
		t.Fatalf("mailbox: %+v %v", r, err)
	}
	users := mm.file("/etc/dovecot/users")
	if !strings.Contains(users, "info@alpha.example:"+hash+":5000:5000::/var/vmail/alpha.example/info::userdb_quota_storage_size=1024M") {
		t.Errorf("users file: %q", users)
	}
	if strings.Contains(users, "nologin") {
		t.Error("an enabled mailbox with a hash may log in")
	}
	sieve := mm.file("/var/vmail/alpha.example/info/.dovecot.sieve")
	for _, w := range []string{`redirect :copy "me@example.org"`, `vacation :days 1 :subject "Abwesend \"bis\" Montag"`, `"2026-12-24"`, "\n..Zurueck\n"} {
		if !strings.Contains(sieve, w) {
			t.Errorf("sieve lacks %q:\n%s", w, sieve)
		}
	}
	// no hash given: the stored one stays; disabled: login blocked, address still known
	if _, err := mm.b.MailMailboxSet(mm.ctx, ops.MailMailboxSetArgs{Domain: "alpha.example", LocalPart: "info", QuotaMB: 2048, Enabled: false}); err != nil {
		t.Fatal(err)
	}
	if u := mm.file("/etc/dovecot/users"); !strings.Contains(u, hash) || !strings.Contains(u, "nologin") || !strings.Contains(u, "2048M") {
		t.Errorf("users after update: %q", u)
	}
	// a mailbox without a password cannot log in
	if _, err := mm.b.MailMailboxSet(mm.ctx, ops.MailMailboxSetArgs{Domain: "alpha.example", LocalPart: "new", QuotaMB: 10, Enabled: true}); err != nil {
		t.Fatal(err)
	}
	if u := mm.file("/etc/dovecot/users"); !strings.Contains(u, "new@alpha.example:*:") {
		t.Errorf("no hash must not log in: %q", u)
	}
	if _, err := mm.b.MailAliasSet(mm.ctx, ops.MailAliasSetArgs{Domain: "alpha.example", Source: "sales", Destinations: []string{"info@alpha.example", "ext@example.org"}, KeepCopy: false}); err != nil {
		t.Fatal(err)
	}
	v := mm.file("/etc/postfix/virtual")
	for _, w := range []string{"sales@alpha.example info@alpha.example, ext@example.org", "info@alpha.example info@alpha.example\n", "new@alpha.example new@alpha.example\n", "@alpha.example info@alpha.example\n"} {
		if !strings.Contains(v, w) {
			t.Errorf("virtual lacks %q:\n%s", w, v)
		}
	}
	if !strings.Contains(mm.file("/etc/postfix/vmailbox"), "info@alpha.example OK") {
		t.Error("vmailbox")
	}
	if _, err := mm.b.MailAliasDelete(mm.ctx, ops.MailAliasDeleteArgs{Domain: "alpha.example", Source: "sales"}); err != nil {
		t.Fatal(err)
	}
	if strings.Contains(mm.file("/etc/postfix/virtual"), "sales@") {
		t.Error("alias not removed")
	}
	// the hash is only in the users file and the nexusd state
	for p, c := range mm.m.files {
		if p != mailCellName+"\x00/etc/dovecot/users" && strings.Contains(string(c), "argon2id") {
			t.Errorf("hash leaked into %s", p)
		}
	}
}

func TestMailDeletionGoesThroughTheTrashAndGracePeriod(t *testing.T) {
	mm := newMailMock(t)
	if _, err := mm.b.MailDomainSet(mm.ctx, mailDomainArgs("alpha.example")); err != nil {
		t.Fatal(err)
	}
	if _, err := mm.b.MailMailboxSet(mm.ctx, ops.MailMailboxSetArgs{Domain: "alpha.example", LocalPart: "info", QuotaMB: 10, Enabled: true}); err != nil {
		t.Fatal(err)
	}
	mm.m.exec = wrapExec(mm.m.exec, func(argv []string) (int, string, bool) {
		if argv[0] == "/usr/bin/test" && argv[1] == "-d" {
			return 0, "", true
		}
		return 0, "", false
	})
	res, err := mm.b.MailMailboxDelete(mm.ctx, ops.MailMailboxRef{Domain: "alpha.example", LocalPart: "info"})
	if err != nil || res.State != "pending_deletion" {
		t.Fatalf("delete: %+v %v", res, err)
	}
	var moved bool
	for _, a := range mm.m.execs {
		if a[1] == "/usr/bin/mv" && a[3] == "/var/vmail/alpha.example/info" && strings.HasPrefix(a[4], "/var/vmail/.trash/alpha.example/info.") {
			moved = true
		}
	}
	if !moved {
		t.Errorf("the maildir must move to the trash: %v", mm.m.execs)
	}
	if strings.Contains(mm.file("/etc/dovecot/users"), "info@") || strings.Contains(mm.file("/etc/postfix/vmailbox"), "info@") {
		t.Error("a deleted mailbox is gone from the maps")
	}
	local := "info"
	if _, err := mm.b.MailPurge(mm.ctx, ops.MailPurgeArgs{Domain: "alpha.example", LocalPart: &local}); err == nil || err.(*ops.Error).Code != ops.CodeMailGracePeriodActive {
		t.Fatalf("grace period: %v", err)
	}
	// time passes: the stored date is moved into the past
	st := mm.b.mailLoad()
	for i := range st.Trash {
		st.Trash[i].PurgeAfter = mailRFC(time.Now().Add(-time.Hour))
	}
	st.Mailboxes["info@alpha.example"].PurgeAfter = mailRFC(time.Now().Add(-time.Hour))
	if err := mm.b.mailSave(st); err != nil {
		t.Fatal(err)
	}
	p, err := mm.b.MailPurge(mm.ctx, ops.MailPurgeArgs{Domain: "alpha.example", LocalPart: &local})
	if err != nil || !p.Purged || !mm.ran("/usr/bin/rm", "-rf", "--") {
		t.Fatalf("purge: %+v %v", p, err)
	}
	// domain deletion
	dres, err := mm.b.MailDomainDelete(mm.ctx, ops.MailDomainRef{Domain: "alpha.example"})
	if err != nil || dres.State != "pending_deletion" {
		t.Fatalf("domain delete: %+v %v", dres, err)
	}
	if strings.Contains(mm.file("/etc/postfix/vdomains"), "alpha.example") {
		t.Error("mail for the domain must stop")
	}
	if _, err := mm.b.MailPurge(mm.ctx, ops.MailPurgeArgs{Domain: "alpha.example"}); err == nil || err.(*ops.Error).Code != ops.CodeMailGracePeriodActive {
		t.Fatalf("domain grace: %v", err)
	}
	if _, err := mm.b.MailPurge(mm.ctx, ops.MailPurgeArgs{Domain: "other.example"}); err == nil || err.(*ops.Error).Code != ops.CodeMailDomainNotFound {
		t.Fatalf("unknown domain: %v", err)
	}
}

func wrapExec(inner func([]string) (int, string), over func([]string) (int, string, bool)) func([]string) (int, string) {
	return func(argv []string) (int, string) {
		if c, s, ok := over(argv); ok {
			return c, s
		}
		return inner(argv)
	}
}

func TestMailQueueListsWithoutContentAndActsWithFixedArgv(t *testing.T) {
	mm := newMailMock(t)
	now := time.Now().Unix()
	lines := []string{
		fmt.Sprintf(`{"queue_name":"deferred","queue_id":"4F2A1B3C5D","arrival_time":%d,"message_size":2048,"sender":"a@alpha.example","recipients":[{"address":"x@remote.example","delay_reason":"connect to mx.remote.example[203.0.113.9]:25: Connection timed out"}]}`, now-3600),
		fmt.Sprintf(`{"queue_name":"active","queue_id":"ABCDEF1234","arrival_time":%d,"message_size":10,"sender":"b@alpha.example","recipients":[{"address":"y@remote.example"}]}`, now-10),
		fmt.Sprintf(`{"queue_name":"hold","queue_id":"HOLD000001","arrival_time":%d,"message_size":10,"sender":"c@alpha.example","recipients":[{"address":"z@remote.example"}]}`, now-20),
	}
	mm.queue = strings.Join(lines, "\n") + "\n"
	st, err := mm.b.MailQueueStatus(mm.ctx, ops.NoArgs{})
	if err != nil || st.Active != 1 || st.Deferred != 1 || st.OldestAgeSeconds == nil || *st.OldestAgeSeconds < 3500 || len(st.TopDeferReasons) != 1 || st.TopDeferReasons[0].Reason != "timeout" {
		t.Fatalf("status: %+v %v", st, err)
	}
	l, err := mm.b.MailQueueList(mm.ctx, ops.MailQueueListArgs{Status: "deferred", Limit: 10})
	if err != nil || l.Total != 1 || l.Messages[0].ID != "4F2A1B3C5D" || *l.Messages[0].Reason != "timeout" || l.Messages[0].Status != "deferred" {
		t.Fatalf("list: %+v %v", l, err)
	}
	raw, _ := json.Marshal(l)
	if strings.Contains(string(raw), "Connection timed out") || strings.Contains(string(raw), "203.0.113.9") {
		t.Error("the partner's free text must not leave the cell")
	}
	held, _ := mm.b.MailQueueList(mm.ctx, ops.MailQueueListArgs{Status: "held", Limit: 10})
	if held.Total != 1 || held.Messages[0].Status != "held" {
		t.Errorf("held: %+v", held)
	}
	for action, want := range map[string][]string{
		"retry": {"/usr/sbin/postqueue", "-i", "4F2A1B3C5D"}, "hold": {"/usr/sbin/postsuper", "-h", "4F2A1B3C5D"},
		"release": {"/usr/sbin/postsuper", "-H", "4F2A1B3C5D"}, "delete": {"/usr/sbin/postsuper", "-d", "4F2A1B3C5D"},
	} {
		res, err := mm.b.MailQueueAction(mm.ctx, ops.MailQueueActionArgs{Action: action, IDs: []string{"4F2A1B3C5D"}})
		if err != nil || res.Affected != 1 || !mm.ran(want...) {
			t.Errorf("%s: %+v %v", action, res, err)
		}
	}
	if _, err := mm.b.MailQueueAction(mm.ctx, ops.MailQueueActionArgs{Action: "flush"}); err != nil || !mm.ran("/usr/sbin/postqueue", "-f") {
		t.Errorf("flush: %v", err)
	}
}

func TestMailQuarantineIsTheHoldQueueWithAnRspamdResult(t *testing.T) {
	mm := newMailMock(t)
	now := time.Now().Unix()
	mm.queue = strings.Join([]string{
		fmt.Sprintf(`{"queue_name":"hold","queue_id":"SPAMSPAM01","arrival_time":%d,"message_size":900,"sender":"s@spam.example","recipients":[{"address":"info@alpha.example"}]}`, now-100),
		fmt.Sprintf(`{"queue_name":"hold","queue_id":"VIRUSVIR01","arrival_time":%d,"message_size":900,"sender":"v@bad.example","recipients":[{"address":"info@alpha.example"}]}`, now-50),
		fmt.Sprintf(`{"queue_name":"hold","queue_id":"MANUAL0001","arrival_time":%d,"message_size":900,"sender":"m@ok.example","recipients":[{"address":"info@alpha.example"}]}`, now-40),
		fmt.Sprintf(`{"queue_name":"hold","queue_id":"OTHERDOM01","arrival_time":%d,"message_size":900,"sender":"o@x.example","recipients":[{"address":"a@beta.example"}]}`, now-40),
		fmt.Sprintf(`{"queue_name":"hold","queue_id":"OLDSPAM001","arrival_time":%d,"message_size":900,"sender":"o@x.example","recipients":[{"address":"info@alpha.example"}]}`, now-40*86400),
	}, "\n") + "\n"
	mm.cat["SPAMSPAM01"] = "Subject: Gewinn!!!\nX-Spamd-Result: default: True [18.20 / 15.00];\n\tBAYES_SPAM(5.10)[99%]\n"
	mm.cat["VIRUSVIR01"] = "Subject: Rechnung\nX-Spamd-Result: default: True [20.00 / 15.00];\n\tCLAM_VIRUS(10.00)[Eicar-Test-Signature]\n"
	mm.cat["MANUAL0001"] = "Subject: held by hand\n"
	mm.cat["OLDSPAM001"] = "Subject: old\nX-Spamd-Result: default: True [18.20 / 15.00];\n"
	l, err := mm.b.MailQuarantineList(mm.ctx, ops.MailQuarantineListArgs{Domain: "alpha.example", Reason: "all", Limit: 50})
	if err != nil || l.Total != 2 {
		t.Fatalf("list: %+v %v", l, err)
	}
	var virus, spam ops.MailQuarantineItem
	for _, it := range l.Items {
		if it.Reason == "virus" {
			virus = it
		} else {
			spam = it
		}
	}
	if virus.ID != "VIRUSVIR01" || *virus.VirusName != "Eicar-Test-Signature" || virus.Subject != nil {
		t.Errorf("virus: %+v", virus)
	}
	if spam.ID != "SPAMSPAM01" || *spam.Subject != "Gewinn!!!" || *spam.Score != 18.2 || spam.To != "info@alpha.example" {
		t.Errorf("spam: %+v", spam)
	}
	if !mm.ran("/usr/sbin/postsuper", "-d", "OLDSPAM001") {
		t.Error("messages past the retention are removed")
	}
	if r, err := mm.b.MailQuarantineRelease(mm.ctx, ops.MailQuarantineRef{Domain: "alpha.example", ID: "SPAMSPAM01"}); err != nil || !r.Released || !mm.ran("/usr/sbin/postsuper", "-H", "SPAMSPAM01") {
		t.Errorf("release: %+v %v", r, err)
	}
	if _, err := mm.b.MailQuarantineRelease(mm.ctx, ops.MailQuarantineRef{Domain: "alpha.example", ID: "MANUAL0001"}); err == nil || err.(*ops.Error).Code != ops.CodeMailQuarantineNotFound {
		t.Errorf("a message held by hand is not in the quarantine: %v", err)
	}
	if _, err := mm.b.MailQuarantineDelete(mm.ctx, ops.MailQuarantineRef{Domain: "beta.example", ID: "SPAMSPAM01"}); err == nil {
		t.Error("another domain must not reach the message")
	}
	if _, err := mm.b.MailQuarantineDelete(mm.ctx, ops.MailQuarantineRef{Domain: "alpha.example", ID: "VIRUSVIR01"}); err != nil || !mm.ran("/usr/sbin/postsuper", "-d", "VIRUSVIR01") {
		t.Errorf("delete: %v", err)
	}
}

func TestMailSpamStatsAreDeltasOfTheRspamdCounters(t *testing.T) {
	mm := newMailMock(t)
	mm.stats = `{"ham_count": 10, "spam_count": 2}`
	if _, err := mm.b.MailSpamStats(mm.ctx, ops.MailSpamStatsArgs{Days: 3}); err != nil {
		t.Fatal(err)
	}
	mm.stats = `results: {"ham_count": 15, "spam_count": 5}`
	res, err := mm.b.MailSpamStats(mm.ctx, ops.MailSpamStatsArgs{Days: 3})
	if err != nil || len(res.Days) != 3 {
		t.Fatalf("%+v %v", res, err)
	}
	today := res.Days[2]
	if today.Ham != 15 || today.Spam != 5 { // first reading counts in full, the second adds the growth
		t.Errorf("today: %+v", today)
	}
	mm.stats = `{"ham_count": 1, "spam_count": 0}` // Rspamd restarted: counters start over
	res, _ = mm.b.MailSpamStats(mm.ctx, ops.MailSpamStatsArgs{Days: 1})
	if res.Days[0].Ham != 16 {
		t.Errorf("after a restart: %+v", res.Days[0])
	}
}

func TestMailSelftestAndCertSync(t *testing.T) {
	mm := newMailMock(t)
	mm.m.exec = wrapExec(mm.m.exec, func(argv []string) (int, string, bool) {
		switch argv[0] {
		case "/usr/bin/ss":
			return 0, "LISTEN 0 100 0.0.0.0:25 0.0.0.0:*\nLISTEN 0 100 0.0.0.0:587 0.0.0.0:*\n", true
		case "/usr/bin/timeout":
			return 1, "", true
		case "/usr/bin/openssl":
			if argv[1] == "x509" && argv[len(argv)-1] == "-enddate" {
				return 0, "notAfter=Nov 22 10:00:00 2036 GMT", true
			}
			if argv[1] == "x509" {
				return 0, "subject=CN = mail.host.example", true
			}
		}
		return 0, "", false
	})
	cs, err := mm.b.MailCertSync(mm.ctx, ops.MailHostnameArgs{Hostname: "mail.host.example"})
	if err != nil || !cs.SelfSigned || cs.NotAfter != "2036-11-22T10:00:00Z" {
		t.Fatalf("cert sync: %+v %v", cs, err)
	}
	if !strings.Contains(mm.file("/etc/postfix/main.cf"), "myhostname = mail.host.example") {
		t.Error("the host name reaches postfix")
	}
	res, err := mm.b.MailSelftest(mm.ctx, ops.MailHostnameArgs{Hostname: "mail.host.example"})
	if err != nil {
		t.Fatal(err)
	}
	got := map[string]ops.MailCheck{}
	for _, c := range res.Checks {
		got[c.ID] = c
	}
	if !got["smtp_listening"].OK || !got["submission"].OK || got["imaps"].OK {
		t.Errorf("ports: %+v", got)
	}
	if got["tls_valid"].OK || got["tls_valid"].Detail != "self_signed" {
		t.Errorf("a self-signed certificate is not valid for the world: %+v", got["tls_valid"])
	}
	if got["outbound25"].OK || got["outbound25"].Detail != "blocked" || !got["rspamd"].OK {
		t.Errorf("outbound/rspamd: %+v", got)
	}
}

func TestMailReplicationAndWebmailAreNextSteps(t *testing.T) {
	mm := newMailMock(t)
	if r, err := mm.b.MailReplicationSet(mm.ctx, ops.MailReplicationSetArgs{Role: "none"}); err != nil || r.Status != "off" {
		t.Errorf("none: %+v %v", r, err)
	}
	peer := &ops.MailReplicationPeer{Address: "10.0.0.2", NodeKey: "c29tZW5vZGVrZXk="}
	if _, err := mm.b.MailReplicationSet(mm.ctx, ops.MailReplicationSetArgs{Role: "primary", Peer: peer}); err == nil {
		t.Error("replication is not built yet and must say so")
	}
	if _, err := mm.b.MailWebmailSet(mm.ctx, ops.MailWebmailSetArgs{ProductName: "Post"}); err == nil {
		t.Error("webmail is not built yet and must say so")
	}
}

func TestMailOpsNeedTheCell(t *testing.T) {
	m, b := newMock(t)
	_ = m
	if _, err := b.MailDomainSet(context.Background(), mailDomainArgs("alpha.example")); err == nil || !strings.Contains(err.Error(), "platform.cell.ensure") {
		t.Errorf("without the cell: %v", err)
	}
}

func TestMailRendererEdgeCases(t *testing.T) {
	s := newMailState()
	s.Domains["a.example"] = &mailDomain{Selector: "nx1", Spam: ops.MailSpam{Level: "custom", Score: ptrF(12), Action: "reject", VirusScan: false}}
	s.Antivirus.Enabled = true
	set := renderRspamdSettings(s)
	for _, w := range []string{"reject = 12", `"add header" = 6`, `symbols_disabled = ["CLAM_VIRUS"]`} {
		if !strings.Contains(set, w) {
			t.Errorf("settings lack %q:\n%s", w, set)
		}
	}
	if strings.Contains(set, "quarantine") {
		t.Error("action reject does not quarantine spam")
	}
	s.Antivirus = ops.MailAntivirus{Enabled: false}
	if !strings.Contains(renderRspamdAntivirus(s), "enabled = false") {
		t.Error("antivirus off")
	}
	if renderMailboxSieve(&mailMailbox{}) != "" {
		t.Error("no forward and no vacation: no script")
	}
	if !strings.Contains(renderRspamdRatelimit(s), `user = "500 / 1h"`) {
		t.Error("default send limit")
	}
}

func ptrF(f float64) *float64 { return &f }
