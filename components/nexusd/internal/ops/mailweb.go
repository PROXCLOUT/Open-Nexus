package ops

import (
	"regexp"
	"strings"
)

// Webmail, Kalender und Kontakte in der Mail-Zelle (contracts/nexusd-ops.md,
// "Mail", ADR-0020): mail.webmail.set configures Roundcube and Radicale in
// p-mail from fixed templates; mail.webmail.login.set hands the cell the
// SHA-256 of a one-time sign-in token for the nexus_sso plugin. The token
// itself and the mailbox password never appear: only the hash is an argument.

// Limits of the webmail ops.
const (
	MinWebmailLoginSeconds = 30
	MaxWebmailLoginSeconds = 300
	MaxProductNameLen      = 40
	MaxLogoURLLen          = 300
	// MailWebmailVersion is the pinned Roundcube version (ADR-0020); the image digest comes with platform.cell.ensure.
	MailWebmailVersion = "1.6.9"
	// MaxWebmailHostnames limits the resolved webmail host names of one mail.webmail.set.
	MaxWebmailHostnames = 50
)

var (
	webmailHostname = regexp.MustCompile(`^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$`)
	webmailTokenSum = regexp.MustCompile(`^[0-9a-f]{64}$`)
	mailAddress     = regexp.MustCompile(`^[a-z0-9]([a-z0-9._+-]{0,62}[a-z0-9])?@[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$`)
	logoURL         = regexp.MustCompile(`^https://[^\s"'<>\\]+$`)
)

// MailWebmailSetArgs are the arguments of mail.webmail.set.
type MailWebmailSetArgs struct {
	Enabled  bool    `json:"enabled"`
	Hostname *string `json:"hostname"`
	// Hostnames are further finished host names (pattern `webmail.<DOMAIN>` resolved by the panel, one per mail domain); additive.
	Hostnames   []string `json:"hostnames,omitempty"`
	Calendar    bool     `json:"calendar"`
	Contacts    bool     `json:"contacts"`
	ProductName string   `json:"productName"`
	LogoURL     *string  `json:"logoUrl"`
}

// Validate checks hostname, product name (plain text) and the https logo address.
func (a MailWebmailSetArgs) Validate() error {
	if a.Hostname != nil && (len(*a.Hostname) > 253 || !webmailHostname.MatchString(*a.Hostname)) {
		return invalid("hostname must be a lowercase hostname or null")
	}
	if len(a.Hostnames) > MaxWebmailHostnames {
		return invalid("hostnames must have at most %d entries", MaxWebmailHostnames)
	}
	for _, h := range a.Hostnames {
		if len(h) > 253 || !webmailHostname.MatchString(h) {
			return invalid("hostnames must be lowercase hostnames")
		}
	}
	if n := len([]rune(a.ProductName)); n < 1 || n > MaxProductNameLen {
		return invalid("productName must be 1-%d characters", MaxProductNameLen)
	}
	for _, r := range a.ProductName {
		if r < 0x20 || r == 0x7f || strings.ContainsRune(`<>"\`, r) {
			return invalid("productName must be plain text")
		}
	}
	if a.LogoURL != nil && (len(*a.LogoURL) > MaxLogoURLLen || !logoURL.MatchString(*a.LogoURL)) {
		return invalid("logoUrl must be an https address of at most %d characters", MaxLogoURLLen)
	}
	return nil
}

// MailWebmailSetResult is the result of mail.webmail.set.
type MailWebmailSetResult struct {
	State     string   `json:"state"` // off | online
	Version   string   `json:"version"`
	Hostname  *string  `json:"hostname"`
	Hostnames []string `json:"hostnames,omitempty"`
}

// MailWebmailLoginSetArgs are the arguments of mail.webmail.login.set.
type MailWebmailLoginSetArgs struct {
	TokenHash        string `json:"tokenHash"`
	Address          string `json:"address"`
	ExpiresInSeconds int    `json:"expiresInSeconds"`
}

// Validate checks the hash (hex SHA-256), the address and the lifetime.
func (a MailWebmailLoginSetArgs) Validate() error {
	if !webmailTokenSum.MatchString(a.TokenHash) {
		return invalid("tokenHash must be the SHA-256 of the token as 64 lowercase hex characters")
	}
	if len(a.Address) > 254 || !mailAddress.MatchString(a.Address) {
		return invalid("address must be a lowercase mailbox address")
	}
	if a.ExpiresInSeconds < MinWebmailLoginSeconds || a.ExpiresInSeconds > MaxWebmailLoginSeconds {
		return invalid("expiresInSeconds must be %d-%d", MinWebmailLoginSeconds, MaxWebmailLoginSeconds)
	}
	return nil
}

func init() {
	mailCell := func(any) (string, string) { return "cell", "p-mail" }
	def[MailWebmailSetArgs]("mail.webmail.set", Spec{Resource: mailCell})
	def[MailWebmailLoginSetArgs]("mail.webmail.login.set", Spec{Resource: mailCell})
}
