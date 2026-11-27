package fake

import (
	"context"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// mailFake is the in-memory p-mail of the fake backend: domains, mailboxes and aliases are remembered so that the
// not-found and grace-period errors behave like the real cell; queue and quarantine are empty, DKIM keys are fixed fakes.
type mailFake struct {
	domains   map[string]string // domain -> selector
	pending   map[string]string // domain -> purgeAfter
	mailboxes map[string]string // address -> purgeAfter ("" = active)
	aliases   map[string]bool
}

func (m *mailFake) init() {
	if m.domains == nil {
		m.domains, m.pending, m.mailboxes, m.aliases = map[string]string{}, map[string]string{}, map[string]string{}, map[string]bool{}
	}
}

func fakeDKIM(domain, selector string) ops.MailDKIM {
	pub := "MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAfakefakefakefake"
	return ops.MailDKIM{Selector: selector, PublicKey: pub, DNSName: ops.MailDKIMNames(domain, selector), DNSValue: "v=DKIM1; k=rsa; p=" + pub}
}

func (b *Backend) mailDomain(d string) error {
	if _, ok := b.mail.domains[d]; !ok {
		return ops.Errorf(ops.CodeMailDomainNotFound, "mail domain '%s' not found", d)
	}
	return nil
}

// MailDomainSet remembers the domain and answers with a fake DKIM key.
func (b *Backend) MailDomainSet(_ context.Context, a ops.MailDomainSetArgs) (ops.MailDomainSetResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	b.mail.init()
	b.mail.domains[a.Domain] = a.DKIM.Selector
	delete(b.mail.pending, a.Domain)
	return ops.MailDomainSetResult{Domain: a.Domain, DKIM: fakeDKIM(a.Domain, a.DKIM.Selector)}, nil
}

// MailDomainDelete marks the domain; the data stays until mail.purge.
func (b *Backend) MailDomainDelete(_ context.Context, a ops.MailDomainRef) (ops.MailDeletionResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	b.mail.init()
	if err := b.mailDomain(a.Domain); err != nil {
		return ops.MailDeletionResult{}, err
	}
	after := b.now().UTC().Add(ops.MailPurgeGrace).Format(time.RFC3339)
	b.mail.pending[a.Domain] = after
	return ops.MailDeletionResult{State: "pending_deletion", PurgeAfter: after}, nil
}

// MailMailboxSet remembers the mailbox.
func (b *Backend) MailMailboxSet(_ context.Context, a ops.MailMailboxSetArgs) (ops.MailMailboxResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	b.mail.init()
	if err := b.mailDomain(a.Domain); err != nil {
		return ops.MailMailboxResult{}, err
	}
	addr := a.LocalPart + "@" + a.Domain
	b.mail.mailboxes[addr] = ""
	state := "active"
	if !a.Enabled {
		state = "disabled"
	}
	return ops.MailMailboxResult{Address: addr, State: state}, nil
}

// MailMailboxDelete marks the mailbox.
func (b *Backend) MailMailboxDelete(_ context.Context, a ops.MailMailboxRef) (ops.MailDeletionResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	b.mail.init()
	addr := a.LocalPart + "@" + a.Domain
	if _, ok := b.mail.mailboxes[addr]; !ok {
		return ops.MailDeletionResult{}, ops.Errorf(ops.CodeMailMailboxNotFound, "mailbox '%s' not found", addr)
	}
	after := b.now().UTC().Add(ops.MailPurgeGrace).Format(time.RFC3339)
	b.mail.mailboxes[addr] = after
	return ops.MailDeletionResult{State: "pending_deletion", PurgeAfter: after}, nil
}

// MailPurge refuses before purgeAfter, like the real cell.
func (b *Backend) MailPurge(ctx context.Context, a ops.MailPurgeArgs) (ops.MailPurgeResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	b.mail.init()
	var after string
	if a.LocalPart != nil {
		addr := *a.LocalPart + "@" + a.Domain
		v, ok := b.mail.mailboxes[addr]
		if !ok {
			return ops.MailPurgeResult{}, ops.Errorf(ops.CodeMailMailboxNotFound, "mailbox '%s' not found", addr)
		}
		after = v
	} else {
		if err := b.mailDomain(a.Domain); err != nil {
			return ops.MailPurgeResult{}, err
		}
		after = b.mail.pending[a.Domain]
	}
	if after == "" {
		return ops.MailPurgeResult{Purged: false}, nil
	}
	if t, err := time.Parse(time.RFC3339, after); err == nil && b.now().Before(t) && !ops.GraceWaived(ctx) {
		return ops.MailPurgeResult{}, ops.Errorf(ops.CodeMailGracePeriodActive, "the trash is kept until %s", after)
	}
	if a.LocalPart != nil {
		delete(b.mail.mailboxes, *a.LocalPart+"@"+a.Domain)
	} else {
		delete(b.mail.domains, a.Domain)
		delete(b.mail.pending, a.Domain)
	}
	return ops.MailPurgeResult{Purged: true}, nil
}

// MailAliasSet remembers the alias.
func (b *Backend) MailAliasSet(_ context.Context, a ops.MailAliasSetArgs) (ops.MailAliasResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	b.mail.init()
	if err := b.mailDomain(a.Domain); err != nil {
		return ops.MailAliasResult{}, err
	}
	addr := a.Source + "@" + a.Domain
	b.mail.aliases[addr] = true
	return ops.MailAliasResult{Address: addr}, nil
}

// MailAliasDelete forgets the alias.
func (b *Backend) MailAliasDelete(_ context.Context, a ops.MailAliasDeleteArgs) (ops.Empty, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	b.mail.init()
	if err := b.mailDomain(a.Domain); err != nil {
		return ops.Empty{}, err
	}
	delete(b.mail.aliases, a.Source+"@"+a.Domain)
	return ops.Empty{}, nil
}

// MailDKIMRotate answers with a fake key for the new selector.
func (b *Backend) MailDKIMRotate(_ context.Context, a ops.MailDKIMRotateArgs) (ops.MailDKIM, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	b.mail.init()
	if err := b.mailDomain(a.Domain); err != nil {
		return ops.MailDKIM{}, err
	}
	return fakeDKIM(a.Domain, a.Selector), nil
}

// MailQueueStatus: the fake queue is always empty.
func (b *Backend) MailQueueStatus(context.Context, ops.NoArgs) (ops.MailQueueStatusResult, error) {
	return ops.MailQueueStatusResult{TopDeferReasons: []ops.MailDeferCount{}, Replication: ops.MailReplication{Role: "none", Status: "off"}}, nil
}

// MailQueueList: empty.
func (b *Backend) MailQueueList(context.Context, ops.MailQueueListArgs) (ops.MailQueueListResult, error) {
	return ops.MailQueueListResult{Messages: []ops.MailQueueMessage{}}, nil
}

// MailQueueAction: nothing to act on.
func (b *Backend) MailQueueAction(context.Context, ops.MailQueueActionArgs) (ops.MailQueueActionResult, error) {
	return ops.MailQueueActionResult{}, nil
}

// MailQuarantineList: empty.
func (b *Backend) MailQuarantineList(context.Context, ops.MailQuarantineListArgs) (ops.MailQuarantineListResult, error) {
	return ops.MailQuarantineListResult{RetentionDays: 14, Items: []ops.MailQuarantineItem{}}, nil
}

// MailQuarantineRelease: the fake quarantine holds nothing.
func (b *Backend) MailQuarantineRelease(_ context.Context, a ops.MailQuarantineRef) (ops.MailQuarantineReleaseResult, error) {
	return ops.MailQuarantineReleaseResult{}, ops.Errorf(ops.CodeMailQuarantineNotFound, "no quarantined message '%s'", a.ID)
}

// MailQuarantineDelete: the fake quarantine holds nothing.
func (b *Backend) MailQuarantineDelete(_ context.Context, a ops.MailQuarantineRef) (ops.Empty, error) {
	return ops.Empty{}, ops.Errorf(ops.CodeMailQuarantineNotFound, "no quarantined message '%s'", a.ID)
}

// MailSpamStats: zero counters for the requested days.
func (b *Backend) MailSpamStats(_ context.Context, a ops.MailSpamStatsArgs) (ops.MailSpamStatsResult, error) {
	res := ops.MailSpamStatsResult{Days: []ops.MailSpamDay{}}
	now := b.now().UTC()
	for i := a.Days - 1; i >= 0; i-- {
		res.Days = append(res.Days, ops.MailSpamDay{Date: now.AddDate(0, 0, -i).Format("2006-01-02")})
	}
	return res, nil
}

// MailSelftest: everything fine in the simulation.
func (b *Backend) MailSelftest(context.Context, ops.MailHostnameArgs) (ops.MailSelftestResult, error) {
	var c []ops.MailCheck
	for _, id := range []string{"smtp_listening", "submission", "imaps", "tls_valid", "rspamd", "outbound25"} {
		c = append(c, ops.MailCheck{ID: id, OK: true, Detail: "simulated"})
	}
	return ops.MailSelftestResult{Checks: c}, nil
}

// MailCertSync: a simulated certificate.
func (b *Backend) MailCertSync(context.Context, ops.MailHostnameArgs) (ops.MailCertSyncResult, error) {
	return ops.MailCertSyncResult{NotAfter: b.now().UTC().AddDate(0, 3, 0).Format(time.RFC3339), SelfSigned: false}, nil
}

// MailReplicationSet: the simulation accepts any role.
func (b *Backend) MailReplicationSet(_ context.Context, a ops.MailReplicationSetArgs) (ops.MailReplicationSetResult, error) {
	st := "off"
	if a.Role != "none" {
		st = "syncing"
	}
	return ops.MailReplicationSetResult{Role: a.Role, Status: st}, nil
}
