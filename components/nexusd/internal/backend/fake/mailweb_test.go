package fake

import (
	"strings"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

func TestWebmailLoginIsOneTimeAndExpires(t *testing.T) {
	b := newBackend(t)
	hash := strings.Repeat("ab", 32)
	if _, err := b.MailWebmailLoginSet(ctx, ops.MailWebmailLoginSetArgs{TokenHash: hash, Address: "info@alpha.example", ExpiresInSeconds: 120}); err != nil {
		t.Fatal(err)
	}
	if addr, ok := b.WebmailRedeem(hash); !ok || addr != "info@alpha.example" {
		t.Fatalf("first redeem: %q %v", addr, ok)
	}
	if _, ok := b.WebmailRedeem(hash); ok {
		t.Fatal("a sign-in must be redeemable only once")
	}
	other := strings.Repeat("cd", 32)
	if _, err := b.MailWebmailLoginSet(ctx, ops.MailWebmailLoginSetArgs{TokenHash: other, Address: "info@alpha.example", ExpiresInSeconds: 30}); err != nil {
		t.Fatal(err)
	}
	now := time.Now()
	b.now = func() time.Time { return now.Add(31 * time.Second) }
	if _, ok := b.WebmailRedeem(other); ok {
		t.Fatal("an expired sign-in must not work")
	}
	b.now = time.Now
	if _, ok := b.WebmailRedeem(strings.Repeat("ef", 32)); ok {
		t.Fatal("an unknown hash must not work")
	}
}

func TestWebmailSetRecordsConfiguration(t *testing.T) {
	b := newBackend(t)
	host := "webmail.host.example"
	res, err := b.MailWebmailSet(ctx, ops.MailWebmailSetArgs{Enabled: true, Hostname: &host, Calendar: true, Contacts: true, ProductName: "Post"})
	if err != nil {
		t.Fatal(err)
	}
	if res.State != "online" || res.Version != ops.MailWebmailVersion || *res.Hostname != host {
		t.Fatalf("result %+v", res)
	}
	if !b.WebmailConfig().Calendar {
		t.Fatal("configuration not recorded")
	}
	off, _ := b.MailWebmailSet(ctx, ops.MailWebmailSetArgs{ProductName: "Post"})
	if off.State != "off" {
		t.Fatalf("state %q", off.State)
	}
}
