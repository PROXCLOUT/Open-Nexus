package incus

import (
	"strings"
	"testing"
)

// Checkpoint 2 (ST-05): a mailbox sends only in the name of its own mail domain. Before, any login of any customer could use an
// address of another customer's domain on the same server (no sender ownership in Postfix), rspamd signed for the domain in the
// header whoever was logged in, and the webmail let a user add any address as an identity on a listener without login.
func TestMailSendersAreBoundToTheirOwnDomain(t *testing.T) {
	s := &mailState{
		Domains: map[string]*mailDomain{"alpha.example": {Selector: "nx1"}, "beta.example": {Selector: "nx1"}, "empty.example": {Selector: "nx1"}, "gone.example": {Selector: "nx1", Pending: true}},
		Mailboxes: map[string]*mailMailbox{
			"info@alpha.example":  {Domain: "alpha.example", Local: "info", Hash: "{CRYPT}x", Enabled: true},
			"shop@alpha.example":  {Domain: "alpha.example", Local: "shop", Hash: "{CRYPT}x", Enabled: true},
			"off@alpha.example":   {Domain: "alpha.example", Local: "off", Hash: "{CRYPT}x", Enabled: false},
			"nopw@alpha.example":  {Domain: "alpha.example", Local: "nopw", Enabled: true},
			"ceo@beta.example":    {Domain: "beta.example", Local: "ceo", Hash: "{CRYPT}x", Enabled: true},
			"old@gone.example":    {Domain: "gone.example", Local: "old", Hash: "{CRYPT}x", Enabled: true},
			"later@alpha.example": {Domain: "alpha.example", Local: "later", Hash: "{CRYPT}x", Enabled: true, Pending: true},
		},
	}
	want := "@alpha.example info@alpha.example,shop@alpha.example\n@beta.example ceo@beta.example\n"
	if got := renderSenderLogin(s); got != want {
		t.Fatalf("sender owners:\n%s\nwant:\n%s", got, want)
	}

	if main := renderPostfixMain(s); !strings.Contains(main, "smtpd_sender_login_maps = hash:/etc/postfix/sender_login\n") {
		t.Error("main.cf must name the owners of sender addresses")
	}
	master := renderPostfixMaster()
	for _, service := range []string{"submission inet", "smtps     inet"} {
		i := strings.Index(master, service)
		if i < 0 {
			t.Fatalf("master.cf lacks %s", service)
		}
		lines := strings.Split(master[i:], "\n") // the service line and its options (lines that start with two spaces)
		end := 1
		for end < len(lines) && strings.HasPrefix(lines[end], "  ") {
			end++
		}
		block := strings.Join(lines[:end], "\n")
		if !strings.Contains(block, "-o smtpd_sasl_auth_enable=yes") || !strings.Contains(block, "-o smtpd_sender_restrictions=reject_sender_login_mismatch") {
			t.Errorf("%s must refuse a sender the login does not own:\n%s", service, block)
		}
	}
	// the port for incoming mail has no login and must not get the check (a forwarded message of a hosted sender would bounce)
	if first := strings.SplitN(master, "submission inet", 2)[0]; strings.Contains(first, "reject_sender_login_mismatch") {
		t.Error("port 25 must not check sender ownership")
	}

	dkim := renderRspamdDKIM(s)
	if !strings.Contains(dkim, "allow_username_mismatch = false;") || strings.Contains(dkim, "allow_username_mismatch = true") {
		t.Errorf("rspamd must not sign for a domain the login does not belong to:\n%s", dkim)
	}
	if strings.Contains(dkim, "gone.example") {
		t.Error("no signature for a domain in deletion")
	}

	// the webmail hands mail to a listener without login: the address of an identity is fixed to the mailbox
	if rc := renderRoundcubeConfig("Post", nil, false); !strings.Contains(rc, "$config['identities_level'] = 1;") || !strings.Contains(rc, "127.0.0.1:10587") {
		t.Errorf("roundcube must not let a user choose the sender address:\n%s", rc)
	}
}
