package ops

import (
	"fmt"
	"regexp"
	"strings"
	"time"
)

// Mail in p-mail (contracts/nexusd-ops.md, "Mail", ADR-0014): Postfix, Dovecot and Rspamd (ClamAV through the
// Rspamd antivirus module). The control plane holds the desired state; nexusd renders the configuration of the
// cell from these typed values. Validation lives here once, so the fake and the Incus backend accept and reject
// the same input. mail.webmail.* is in mailweb.go.

// Error codes of the mail ops.
const (
	CodeMailDomainNotFound     = "mail.domain_not_found"
	CodeMailMailboxNotFound    = "mail.mailbox_not_found"
	CodeMailQuarantineNotFound = "mail.quarantine_not_found"
	CodeMailPasswordInvalid    = "mail.password_hash_invalid"
	CodeMailGracePeriodActive  = "mail.grace_period_active"
)

// mailStatus maps the mail error codes to HTTP statuses (Error.Status consults it).
var mailStatus = map[string]int{CodeMailPasswordInvalid: 400, CodeMailGracePeriodActive: 409}

// Limits of the mail ops.
const (
	MaxMailQuotaMB      = 1048576
	MaxMailDestinations = 20
	MaxMailList         = 500
	MaxMailQueueLimit   = 200
	MaxMailQueueIDs     = 100
	MaxMailMessageMB    = 1024
	// MailPurgeGrace is the time a deleted domain or mailbox stays in the trash when the control plane gives no other date.
	MailPurgeGrace = 30 * 24 * time.Hour
)

var (
	mailLocalPart = regexp.MustCompile(`^[a-z0-9]([a-z0-9._+-]{0,62}[a-z0-9])?$`)
	mailSelector  = regexp.MustCompile(`^[a-z0-9]([a-z0-9-]{0,30}[a-z0-9])?$`)
	mailQueueID   = regexp.MustCompile(`^[A-Za-z0-9]{6,30}$`)
	mailListEntry = regexp.MustCompile(`(?i)^(@?[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?|[a-z0-9._+-]{1,64}@[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?)$`)
	// the dovecot hash formats the control plane may send (never a plaintext password)
	mailPasswordHash = regexp.MustCompile(`^\{(ARGON2ID|ARGON2I|BLF-CRYPT|SHA512-CRYPT)\}\$[A-Za-z0-9$./+=,-]{16,400}$`)
	mailUntil        = regexp.MustCompile(`^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2}))?$`)
	mailRelayUser    = regexp.MustCompile(`^[A-Za-z0-9._@+-]{0,200}$`)
	mailSmarthost    = regexp.MustCompile(`^[A-Za-z0-9]([A-Za-z0-9.-]{0,251}[A-Za-z0-9])?$`)
)

func mailDomainName(s string) error {
	if len(s) > 253 || !webmailHostname.MatchString(s) {
		return invalid("domain must be a lowercase ASCII (punycode) domain name")
	}
	return nil
}

func mailLocal(s string) error {
	if !mailLocalPart.MatchString(s) {
		return invalid("localPart must be a lowercase local part")
	}
	return nil
}

func mailAddr(s string) error {
	if len(s) > 254 || !mailAddress.MatchString(s) {
		return invalid("address must be a lowercase mail address")
	}
	return nil
}

// plainLine checks single-line text without control characters.
func plainLine(field, s string, max int) error {
	if len([]rune(s)) > max {
		return invalid("%s must be at most %d characters", field, max)
	}
	for _, r := range s {
		if r < 0x20 || r == 0x7f {
			return invalid("%s must be a single line without control characters", field)
		}
	}
	return nil
}

// ---- domains ----

// MailDKIMArgs selects the signing key of a domain.
type MailDKIMArgs struct {
	Selector string `json:"selector"`
	Generate bool   `json:"generate"`
}

// MailRelay is the outbound route: direct delivery or a smarthost.
type MailRelay struct {
	Mode     string `json:"mode"` // direct | smarthost
	Host     string `json:"host,omitempty"`
	Port     int    `json:"port,omitempty"`
	Username string `json:"username,omitempty"`
	Password string `json:"password,omitempty"`
}

// MailSpam is the spam policy of a domain.
type MailSpam struct {
	Level     string   `json:"level"` // relaxed | balanced | strict | custom
	Score     *float64 `json:"score,omitempty"`
	Action    string   `json:"action"` // mark | junk_folder | reject
	AllowList []string `json:"allowList"`
	BlockList []string `json:"blockList"`
	VirusScan bool     `json:"virusScan"`
}

// MailAntivirus is the global virus policy.
type MailAntivirus struct {
	Enabled bool   `json:"enabled"`
	Action  string `json:"action"` // reject | quarantine | tag
}

// MailDomainSetArgs are the arguments of mail.domain.set.
type MailDomainSetArgs struct {
	Domain                  string        `json:"domain"`
	DKIM                    MailDKIMArgs  `json:"dkim"`
	CatchAll                *string       `json:"catchAll"`
	MaxMessageMB            int           `json:"maxMessageMB"`
	Relay                   MailRelay     `json:"relay"`
	Spam                    MailSpam      `json:"spam"`
	SendLimitPerHour        *int          `json:"sendLimitPerHour"`
	DmarcReports            bool          `json:"dmarcReports"`
	Greylisting             bool          `json:"greylisting"`
	Antivirus               MailAntivirus `json:"antivirus"`
	QuarantineRetentionDays int           `json:"quarantineRetentionDays"`
}

// Validate checks every field against a fixed pattern.
func (a MailDomainSetArgs) Validate() error {
	if err := mailDomainName(a.Domain); err != nil {
		return err
	}
	if !mailSelector.MatchString(a.DKIM.Selector) {
		return invalid("dkim.selector must be a lowercase selector")
	}
	if a.CatchAll != nil {
		if err := mailAddr(*a.CatchAll); err != nil {
			return err
		}
	}
	if a.MaxMessageMB < 1 || a.MaxMessageMB > MaxMailMessageMB {
		return invalid("maxMessageMB must be 1-%d", MaxMailMessageMB)
	}
	switch a.Relay.Mode {
	case "direct":
		if a.Relay.Host != "" || a.Relay.Port != 0 || a.Relay.Username != "" || a.Relay.Password != "" {
			return invalid("relay.mode direct takes no host, port or credentials")
		}
	case "smarthost":
		if len(a.Relay.Host) > 253 || !mailSmarthost.MatchString(a.Relay.Host) {
			return invalid("relay.host must be a host name or address")
		}
		if a.Relay.Port < 1 || a.Relay.Port > 65535 {
			return invalid("relay.port must be 1-65535")
		}
		if !mailRelayUser.MatchString(a.Relay.Username) {
			return invalid("relay.username must be at most 200 characters of A-Z a-z 0-9 . _ @ + -")
		}
		if err := plainLine("relay.password", a.Relay.Password, 512); err != nil {
			return err
		}
		if strings.ContainsAny(a.Relay.Username+a.Relay.Password, " \t") {
			return invalid("relay credentials must not contain whitespace")
		}
	default:
		return invalid("relay.mode must be direct or smarthost")
	}
	switch a.Spam.Level {
	case "relaxed", "balanced", "strict":
		if a.Spam.Score != nil {
			return invalid("spam.score is only for level custom")
		}
	case "custom":
		if a.Spam.Score == nil || *a.Spam.Score < 5 || *a.Spam.Score > 50 {
			return invalid("spam.score must be 5-50 for level custom")
		}
	default:
		return invalid("spam.level must be relaxed, balanced, strict or custom")
	}
	switch a.Spam.Action {
	case "mark", "junk_folder", "reject":
	default:
		return invalid("spam.action must be mark, junk_folder or reject")
	}
	for _, l := range [][]string{a.Spam.AllowList, a.Spam.BlockList} {
		if len(l) > MaxMailList {
			return invalid("spam lists hold at most %d entries", MaxMailList)
		}
		for _, e := range l {
			if len(e) > 254 || !mailListEntry.MatchString(e) {
				return invalid("spam list entries must be an address, a domain or @domain")
			}
		}
	}
	if a.SendLimitPerHour != nil && (*a.SendLimitPerHour < 1 || *a.SendLimitPerHour > 1000000) {
		return invalid("sendLimitPerHour must be 1-1000000 or null")
	}
	switch a.Antivirus.Action {
	case "reject", "quarantine", "tag":
	default:
		return invalid("antivirus.action must be reject, quarantine or tag")
	}
	if a.QuarantineRetentionDays < 1 || a.QuarantineRetentionDays > 365 {
		return invalid("quarantineRetentionDays must be 1-365")
	}
	return nil
}

// MailDKIM is a signing key as the DNS needs it. The private key never leaves the cell.
type MailDKIM struct {
	Selector  string `json:"selector"`
	PublicKey string `json:"publicKey"`
	DNSName   string `json:"dnsName"`
	DNSValue  string `json:"dnsValue"`
}

// MailDomainSetResult is the result of mail.domain.set.
type MailDomainSetResult struct {
	Domain string   `json:"domain"`
	DKIM   MailDKIM `json:"dkim"`
}

// MailDomainRef names a domain (mail.domain.delete).
type MailDomainRef struct {
	Domain string `json:"domain"`
}

// Validate checks the domain name.
func (a MailDomainRef) Validate() error { return mailDomainName(a.Domain) }

// MailDeletionResult is the result of the deleting ops.
type MailDeletionResult struct {
	State      string `json:"state"`
	PurgeAfter string `json:"purgeAfter"`
}

// MailDKIMRotateArgs are the arguments of mail.dkim.rotate.
type MailDKIMRotateArgs struct {
	Domain   string `json:"domain"`
	Selector string `json:"selector"`
}

// Validate checks domain and selector.
func (a MailDKIMRotateArgs) Validate() error {
	if err := mailDomainName(a.Domain); err != nil {
		return err
	}
	if !mailSelector.MatchString(a.Selector) {
		return invalid("selector must be a lowercase selector")
	}
	return nil
}

// ---- mailboxes ----

// MailAutoresponder is the vacation reply of a mailbox.
type MailAutoresponder struct {
	Enabled bool    `json:"enabled"`
	Subject string  `json:"subject"`
	Body    string  `json:"body"`
	From    *string `json:"from,omitempty"`
	Until   *string `json:"until,omitempty"`
}

// MailMailboxSetArgs are the arguments of mail.mailbox.set.
type MailMailboxSetArgs struct {
	Domain           string             `json:"domain"`
	LocalPart        string             `json:"localPart"`
	PasswordHash     *string            `json:"passwordHash,omitempty"`
	QuotaMB          int                `json:"quotaMB"`
	Enabled          bool               `json:"enabled"`
	SendLimitPerHour *int               `json:"sendLimitPerHour"`
	DisplayName      string             `json:"displayName,omitempty"`
	Forward          []string           `json:"forward,omitempty"`
	ForwardKeepCopy  bool               `json:"forwardKeepCopy,omitempty"`
	Autoresponder    *MailAutoresponder `json:"autoresponder,omitempty"`
}

// Validate checks the hash scheme (a plaintext password is refused), addresses and the reply texts.
func (a MailMailboxSetArgs) Validate() error {
	if err := mailDomainName(a.Domain); err != nil {
		return err
	}
	if err := mailLocal(a.LocalPart); err != nil {
		return err
	}
	if a.PasswordHash != nil && !mailPasswordHash.MatchString(*a.PasswordHash) {
		return Errorf(CodeMailPasswordInvalid, "passwordHash must be a dovecot hash ({ARGON2ID}, {ARGON2I}, {BLF-CRYPT} or {SHA512-CRYPT})")
	}
	if a.QuotaMB < 1 || a.QuotaMB > MaxMailQuotaMB {
		return invalid("quotaMB must be 1-%d", MaxMailQuotaMB)
	}
	if a.SendLimitPerHour != nil && (*a.SendLimitPerHour < 1 || *a.SendLimitPerHour > 1000000) {
		return invalid("sendLimitPerHour must be 1-1000000 or null")
	}
	if err := plainLine("displayName", a.DisplayName, 100); err != nil {
		return err
	}
	if len(a.Forward) > MaxMailDestinations {
		return invalid("forward holds at most %d addresses", MaxMailDestinations)
	}
	for _, f := range a.Forward {
		if err := mailAddr(f); err != nil {
			return err
		}
	}
	if r := a.Autoresponder; r != nil {
		if err := plainLine("autoresponder.subject", r.Subject, 200); err != nil {
			return err
		}
		if len(r.Body) > 4000 {
			return invalid("autoresponder.body must be at most 4000 bytes")
		}
		for _, c := range r.Body {
			if (c < 0x20 && c != '\n' && c != '\t' && c != '\r') || c == 0x7f {
				return invalid("autoresponder.body must be plain text")
			}
		}
		if r.From != nil {
			if err := mailAddr(*r.From); err != nil {
				return err
			}
		}
		if r.Until != nil && !mailUntil.MatchString(*r.Until) {
			return invalid("autoresponder.until must be a date or RFC 3339 time")
		}
	}
	return nil
}

// MailMailboxResult is the result of mail.mailbox.set.
type MailMailboxResult struct {
	Address string `json:"address"`
	UsedMB  int    `json:"usedMB"`
	State   string `json:"state"`
}

// MailMailboxRef names a mailbox (mail.mailbox.delete).
type MailMailboxRef struct {
	Domain    string `json:"domain"`
	LocalPart string `json:"localPart"`
}

// Validate checks domain and local part.
func (a MailMailboxRef) Validate() error {
	if err := mailDomainName(a.Domain); err != nil {
		return err
	}
	return mailLocal(a.LocalPart)
}

// MailPurgeArgs are the arguments of mail.purge (2nd signature).
type MailPurgeArgs struct {
	Domain    string  `json:"domain"`
	LocalPart *string `json:"localPart,omitempty"`
}

// Validate checks domain and optional local part.
func (a MailPurgeArgs) Validate() error {
	if err := mailDomainName(a.Domain); err != nil {
		return err
	}
	if a.LocalPart != nil {
		return mailLocal(*a.LocalPart)
	}
	return nil
}

// MailPurgeTarget is the approval target "p-mail/<domain>[/<localPart>]".
func (a MailPurgeArgs) MailPurgeTarget() string {
	if a.LocalPart != nil {
		return "p-mail/" + a.Domain + "/" + *a.LocalPart
	}
	return "p-mail/" + a.Domain
}

// MailPurgeResult is the result of mail.purge.
type MailPurgeResult struct {
	Purged bool `json:"purged"`
}

// ---- aliases ----

// MailAliasSetArgs are the arguments of mail.alias.set.
type MailAliasSetArgs struct {
	Domain       string   `json:"domain"`
	Source       string   `json:"source"` // local part or "*"
	Destinations []string `json:"destinations"`
	KeepCopy     bool     `json:"keepCopy"`
}

// Validate checks the source and 1..20 destination addresses.
func (a MailAliasSetArgs) Validate() error {
	if err := mailDomainName(a.Domain); err != nil {
		return err
	}
	if a.Source != "*" {
		if err := mailLocal(a.Source); err != nil {
			return err
		}
	}
	if len(a.Destinations) < 1 || len(a.Destinations) > MaxMailDestinations {
		return invalid("destinations holds 1-%d addresses", MaxMailDestinations)
	}
	for _, d := range a.Destinations {
		if err := mailAddr(d); err != nil {
			return err
		}
	}
	return nil
}

// MailAliasResult is the result of mail.alias.set.
type MailAliasResult struct {
	Address string `json:"address"`
}

// MailAliasDeleteArgs are the arguments of mail.alias.delete.
type MailAliasDeleteArgs struct {
	Domain string `json:"domain"`
	Source string `json:"source"`
}

// Validate checks domain and source.
func (a MailAliasDeleteArgs) Validate() error {
	return MailAliasSetArgs{Domain: a.Domain, Source: a.Source, Destinations: []string{"x@example.com"}}.Validate()
}

// ---- queue ----

// MailQueueStatusResult is the result of mail.queue.status.
type MailQueueStatusResult struct {
	Active           int              `json:"active"`
	Deferred         int              `json:"deferred"`
	OldestAgeSeconds *int             `json:"oldestAgeSeconds"`
	TopDeferReasons  []MailDeferCount `json:"topDeferReasons"`
	Replication      MailReplication  `json:"replication"`
}

// MailDeferCount counts the deferred messages of one reason code.
type MailDeferCount struct {
	Reason string `json:"reason"`
	Count  int    `json:"count"`
}

// MailReplication is the replication status in queue.status.
type MailReplication struct {
	Role       string `json:"role"`
	Status     string `json:"status"`
	LagSeconds *int   `json:"lagSeconds"`
}

// MailQueueListArgs are the arguments of mail.queue.list.
type MailQueueListArgs struct {
	Status string `json:"status"` // all | active | deferred | held
	Limit  int    `json:"limit"`
	Offset int    `json:"offset"`
}

// Validate checks the filter and the paging window.
func (a MailQueueListArgs) Validate() error {
	switch a.Status {
	case "all", "active", "deferred", "held":
	default:
		return invalid("status must be all, active, deferred or held")
	}
	if a.Limit < 1 || a.Limit > MaxMailQueueLimit || a.Offset < 0 || a.Offset > 1000000 {
		return invalid("limit must be 1-%d and offset 0 or more", MaxMailQueueLimit)
	}
	return nil
}

// MailQueueMessage is one queue entry: no subject, no content.
type MailQueueMessage struct {
	ID        string   `json:"id"`
	From      string   `json:"from"`
	To        []string `json:"to"`
	SizeBytes int64    `json:"sizeBytes"`
	QueuedAt  string   `json:"queuedAt"`
	Status    string   `json:"status"`
	Reason    *string  `json:"reason"`
	Attempts  int      `json:"attempts"`
}

// MailQueueListResult is the result of mail.queue.list.
type MailQueueListResult struct {
	Total    int                `json:"total"`
	Messages []MailQueueMessage `json:"messages"`
}

// MailQueueActionArgs are the arguments of mail.queue.action.
type MailQueueActionArgs struct {
	Action string   `json:"action"` // retry | hold | release | delete | flush
	IDs    []string `json:"ids"`
}

// Validate checks the action and the ids (flush takes none, the others 1..100).
func (a MailQueueActionArgs) Validate() error {
	switch a.Action {
	case "flush":
		if len(a.IDs) != 0 {
			return invalid("flush takes no ids")
		}
		return nil
	case "retry", "hold", "release", "delete":
	default:
		return invalid("action must be retry, hold, release, delete or flush")
	}
	if len(a.IDs) < 1 || len(a.IDs) > MaxMailQueueIDs {
		return invalid("ids holds 1-%d queue ids", MaxMailQueueIDs)
	}
	for _, id := range a.IDs {
		if !mailQueueID.MatchString(id) {
			return invalid("queue ids must match ^[A-Za-z0-9]{6,30}$")
		}
	}
	return nil
}

// MailQueueActionResult is the result of mail.queue.action.
type MailQueueActionResult struct {
	Affected int `json:"affected"`
}

// ---- quarantine and statistics ----

// MailQuarantineListArgs are the arguments of mail.quarantine.list.
type MailQuarantineListArgs struct {
	Domain string `json:"domain"`
	Reason string `json:"reason"` // all | spam | virus
	Limit  int    `json:"limit"`
	Offset int    `json:"offset"`
}

// Validate checks domain, reason and paging.
func (a MailQuarantineListArgs) Validate() error {
	if err := mailDomainName(a.Domain); err != nil {
		return err
	}
	switch a.Reason {
	case "all", "spam", "virus":
	default:
		return invalid("reason must be all, spam or virus")
	}
	if a.Limit < 1 || a.Limit > MaxMailQueueLimit || a.Offset < 0 || a.Offset > 1000000 {
		return invalid("limit must be 1-%d and offset 0 or more", MaxMailQueueLimit)
	}
	return nil
}

// MailQuarantineItem is one quarantined message (subject cut to 120 characters, empty for viruses).
type MailQuarantineItem struct {
	ID         string   `json:"id"`
	From       string   `json:"from"`
	To         string   `json:"to"`
	Subject    *string  `json:"subject"`
	Reason     string   `json:"reason"`
	Score      *float64 `json:"score"`
	VirusName  *string  `json:"virusName"`
	ReceivedAt string   `json:"receivedAt"`
}

// MailQuarantineListResult is the result of mail.quarantine.list.
type MailQuarantineListResult struct {
	Total         int                  `json:"total"`
	RetentionDays int                  `json:"retentionDays"`
	Items         []MailQuarantineItem `json:"items"`
}

// MailQuarantineRef names one quarantined message.
type MailQuarantineRef struct {
	Domain string `json:"domain"`
	ID     string `json:"id"`
}

// Validate checks domain and queue id.
func (a MailQuarantineRef) Validate() error {
	if err := mailDomainName(a.Domain); err != nil {
		return err
	}
	if !mailQueueID.MatchString(a.ID) {
		return invalid("id must match ^[A-Za-z0-9]{6,30}$")
	}
	return nil
}

// MailQuarantineReleaseResult is the result of mail.quarantine.release.
type MailQuarantineReleaseResult struct {
	Released bool `json:"released"`
}

// MailSpamStatsArgs are the arguments of mail.spam.stats.
type MailSpamStatsArgs struct {
	Domain *string `json:"domain"`
	Days   int     `json:"days"`
}

// Validate checks the optional domain and 1..90 days.
func (a MailSpamStatsArgs) Validate() error {
	if a.Domain != nil {
		if err := mailDomainName(*a.Domain); err != nil {
			return err
		}
	}
	if a.Days < 1 || a.Days > 90 {
		return invalid("days must be 1-90")
	}
	return nil
}

// MailSpamDay is one day of counters.
type MailSpamDay struct {
	Date  string `json:"date"`
	Ham   int    `json:"ham"`
	Spam  int    `json:"spam"`
	Virus int    `json:"virus"`
}

// MailSpamStatsResult is the result of mail.spam.stats.
type MailSpamStatsResult struct {
	Days []MailSpamDay `json:"days"`
}

// ---- self test, certificate, replication ----

// MailHostnameArgs are the arguments of mail.selftest and mail.cert.sync.
type MailHostnameArgs struct {
	Hostname string `json:"hostname"`
}

// Validate checks the host name.
func (a MailHostnameArgs) Validate() error {
	if len(a.Hostname) > 253 || !webmailHostname.MatchString(a.Hostname) {
		return invalid("hostname must be a lowercase host name")
	}
	return nil
}

// MailCheck is one line of the self test.
type MailCheck struct {
	ID     string `json:"id"`
	OK     bool   `json:"ok"`
	Detail string `json:"detail"`
}

// MailSelftestResult is the result of mail.selftest.
type MailSelftestResult struct {
	Checks []MailCheck `json:"checks"`
}

// MailCertSyncResult is the result of mail.cert.sync. SelfSigned tells that the certificate is not publicly trusted.
type MailCertSyncResult struct {
	NotAfter   string `json:"notAfter"`
	SelfSigned bool   `json:"selfSigned"`
}

// MailReplicationPeer is the partner of a replication.
type MailReplicationPeer struct {
	Address string `json:"address"`
	NodeKey string `json:"nodeKey"`
}

// MailReplicationSetArgs are the arguments of mail.replication.set.
type MailReplicationSetArgs struct {
	Role    string               `json:"role"` // none | primary | standby
	Peer    *MailReplicationPeer `json:"peer"`
	Domains []string             `json:"domains"`
}

// Validate checks role, peer and domains.
func (a MailReplicationSetArgs) Validate() error {
	switch a.Role {
	case "none":
		if a.Peer != nil {
			return invalid("role none takes no peer")
		}
	case "primary", "standby":
		if a.Peer == nil || len(a.Peer.Address) > 253 || !mailSmarthost.MatchString(a.Peer.Address) || len(a.Peer.NodeKey) < 8 || len(a.Peer.NodeKey) > 200 {
			return invalid("peer must name an address and a node key")
		}
		for _, c := range a.Peer.NodeKey {
			if !(c >= 'A' && c <= 'Z' || c >= 'a' && c <= 'z' || c >= '0' && c <= '9' || c == '+' || c == '/' || c == '=' || c == '-' || c == '_') {
				return invalid("peer.nodeKey must be base64")
			}
		}
	default:
		return invalid("role must be none, primary or standby")
	}
	if len(a.Domains) > 1000 {
		return invalid("domains holds at most 1000 entries")
	}
	for _, d := range a.Domains {
		if err := mailDomainName(d); err != nil {
			return err
		}
	}
	return nil
}

// MailReplicationSetResult is the result of mail.replication.set.
type MailReplicationSetResult struct {
	Role   string `json:"role"`
	Status string `json:"status"`
}

func init() {
	mailCell := func(any) (string, string) { return "cell", "p-mail" }
	always := func(any) bool { return true }
	def[MailDomainSetArgs]("mail.domain.set", Spec{Resource: mailCell})
	def[MailDomainRef]("mail.domain.delete", Spec{Resource: mailCell, Destructive: always})
	def[MailMailboxSetArgs]("mail.mailbox.set", Spec{Resource: mailCell})
	def[MailMailboxRef]("mail.mailbox.delete", Spec{Resource: mailCell, Destructive: always})
	def[MailPurgeArgs]("mail.purge", Spec{
		Resource:    mailCell,
		Target:      func(a any) string { return a.(MailPurgeArgs).MailPurgeTarget() },
		Destructive: always,
	})
	def[MailPurgeArgs]("mail.purge_now", Spec{ // like mail.purge without the grace period (own challenge, see cell.purge_now)
		Resource:    mailCell,
		Target:      func(a any) string { return a.(MailPurgeArgs).MailPurgeTarget() },
		Destructive: always,
	})
	def[MailAliasSetArgs]("mail.alias.set", Spec{Resource: mailCell})
	def[MailAliasDeleteArgs]("mail.alias.delete", Spec{Resource: mailCell})
	def[MailDKIMRotateArgs]("mail.dkim.rotate", Spec{Resource: mailCell})
	def[NoArgs]("mail.queue.status", Spec{Resource: mailCell})
	def[MailQueueListArgs]("mail.queue.list", Spec{Resource: mailCell})
	def[MailQueueActionArgs]("mail.queue.action", Spec{
		Resource:    mailCell,
		Destructive: func(a any) bool { x := a.(MailQueueActionArgs).Action; return x == "delete" || x == "flush" },
	})
	def[MailQuarantineListArgs]("mail.quarantine.list", Spec{Resource: mailCell})
	def[MailQuarantineRef]("mail.quarantine.release", Spec{Resource: mailCell})
	def[MailQuarantineRef]("mail.quarantine.delete", Spec{Resource: mailCell, Destructive: always})
	def[MailSpamStatsArgs]("mail.spam.stats", Spec{Resource: mailCell})
	def[MailHostnameArgs]("mail.selftest", Spec{Resource: mailCell})
	def[MailHostnameArgs]("mail.cert.sync", Spec{Resource: mailCell})
	def[MailReplicationSetArgs]("mail.replication.set", Spec{Resource: mailCell})
}

// MailDKIMNames builds the DNS name of a key; used by both backends.
func MailDKIMNames(domain, selector string) string {
	return fmt.Sprintf("%s._domainkey.%s", selector, domain)
}
