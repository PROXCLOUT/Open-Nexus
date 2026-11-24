package fake

import (
	"context"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// webmailLogin is what the fake remembers of mail.webmail.login.set: the hash, never a token.
type webmailLogin struct {
	Address string
	Expires time.Time
	Used    bool
}

// MailWebmailSet records the webmail configuration of the (simulated) mail cell.
func (b *Backend) MailWebmailSet(_ context.Context, a ops.MailWebmailSetArgs) (ops.MailWebmailSetResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	b.webmail = a
	state := "off"
	if a.Enabled {
		state = "online"
	}
	return ops.MailWebmailSetResult{State: state, Version: ops.MailWebmailVersion, Hostname: a.Hostname}, nil
}

// MailWebmailLoginSet stores the hash of a one-time sign-in and drops the entries that ran out.
func (b *Backend) MailWebmailLoginSet(_ context.Context, a ops.MailWebmailLoginSetArgs) (ops.Empty, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	now := b.now().UTC()
	if b.webmailLogins == nil {
		b.webmailLogins = map[string]webmailLogin{}
	}
	for hash, l := range b.webmailLogins {
		if !now.Before(l.Expires) {
			delete(b.webmailLogins, hash)
		}
	}
	b.webmailLogins[a.TokenHash] = webmailLogin{Address: a.Address, Expires: now.Add(time.Duration(a.ExpiresInSeconds) * time.Second)}
	return ops.Empty{}, nil
}

// WebmailRedeem is what the nexus_sso plugin does in the real cell: a hash is valid once and only until it expires.
// It returns the mailbox address the sign-in belongs to.
func (b *Backend) WebmailRedeem(tokenHash string) (address string, ok bool) {
	b.mu.Lock()
	defer b.mu.Unlock()
	l, found := b.webmailLogins[tokenHash]
	if !found || l.Used || !b.now().Before(l.Expires) {
		return "", false
	}
	l.Used = true
	b.webmailLogins[tokenHash] = l
	return l.Address, true
}

// WebmailConfig reports the last mail.webmail.set (tests).
func (b *Backend) WebmailConfig() ops.MailWebmailSetArgs {
	b.mu.Lock()
	defer b.mu.Unlock()
	return b.webmail
}
