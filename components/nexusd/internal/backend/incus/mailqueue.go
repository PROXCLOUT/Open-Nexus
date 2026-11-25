package incus

import (
	"bufio"
	"bytes"
	"context"
	"encoding/json"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Queue, quarantine, statistics and self test of p-mail. The queue comes from `postqueue -j`; a quarantined
// message is a message Rspamd had Postfix put on HOLD (milter quarantine) whose headers carry the Rspamd result.
// Nothing here reads message bodies; the subject of a quarantined spam message is the one exception, cut to 120
// characters, and viruses show none.

type postqueueEntry struct {
	QueueName   string `json:"queue_name"`
	QueueID     string `json:"queue_id"`
	ArrivalTime int64  `json:"arrival_time"`
	MessageSize int64  `json:"message_size"`
	Sender      string `json:"sender"`
	Recipients  []struct {
		Address     string `json:"address"`
		DelayReason string `json:"delay_reason"`
	} `json:"recipients"`
}

func (b *Backend) mailQueue(ctx context.Context) ([]postqueueEntry, error) {
	r, err := b.mailRun(ctx, "/usr/sbin/postqueue", "-j")
	if err != nil {
		return nil, err
	}
	var out []postqueueEntry
	sc := bufio.NewScanner(bytes.NewReader(r.Stdout))
	sc.Buffer(make([]byte, 1<<20), 1<<22)
	for sc.Scan() {
		var e postqueueEntry
		if json.Unmarshal(sc.Bytes(), &e) == nil && e.QueueID != "" {
			out = append(out, e)
		}
	}
	return out, nil
}

// queueStatus maps postfix queue names to the contract (active|deferred|held).
func queueStatus(name string) string {
	switch name {
	case "hold":
		return "held"
	case "deferred":
		return "deferred"
	}
	return "active"
}

// reasonCode reduces the free text of the partner server to a short code.
func reasonCode(text string) *string {
	if text == "" {
		return nil
	}
	t := strings.ToLower(text)
	code := "other"
	switch {
	case strings.Contains(t, "timed out"):
		code = "timeout"
	case strings.Contains(t, "connection refused"):
		code = "connection_refused"
	case strings.Contains(t, "host or domain name not found"), strings.Contains(t, "name service error"), strings.Contains(t, "nxdomain"):
		code = "dns"
	case strings.Contains(t, "quota"), strings.Contains(t, "mailbox full"), strings.Contains(t, "over quota"):
		code = "mailbox_full"
	case strings.Contains(t, "tls"), strings.Contains(t, "certificate"):
		code = "tls"
	case strings.Contains(t, "greylist"), strings.Contains(t, "try again later"), strings.Contains(t, "rate limit"), strings.Contains(t, "too many"):
		code = "throttled"
	case strings.Contains(t, "spam"), strings.Contains(t, "blocked"), strings.Contains(t, "blacklist"), strings.Contains(t, "rejected"), strings.Contains(t, "denied"):
		code = "rejected_by_remote"
	}
	return &code
}

func (e postqueueEntry) firstReason() string {
	for _, r := range e.Recipients {
		if r.DelayReason != "" {
			return r.DelayReason
		}
	}
	return ""
}

// MailQueueStatus counts the queue (numbers and short codes only) and samples the Rspamd counters.
func (b *Backend) MailQueueStatus(ctx context.Context, _ ops.NoArgs) (ops.MailQueueStatusResult, error) {
	if err := b.mailReady(ctx); err != nil {
		return ops.MailQueueStatusResult{}, err
	}
	q, err := b.mailQueue(ctx)
	if err != nil {
		return ops.MailQueueStatusResult{}, err
	}
	res := ops.MailQueueStatusResult{TopDeferReasons: []ops.MailDeferCount{}, Replication: ops.MailReplication{Role: "none", Status: "off"}}
	counts := map[string]int{}
	oldest := int64(0)
	now := time.Now().Unix()
	for _, e := range q {
		switch queueStatus(e.QueueName) {
		case "active":
			res.Active++
		case "deferred":
			res.Deferred++
			if r := reasonCode(e.firstReason()); r != nil {
				counts[*r]++
			}
		}
		if age := now - e.ArrivalTime; age > oldest && queueStatus(e.QueueName) != "held" {
			oldest = age
		}
	}
	if res.Active+res.Deferred > 0 {
		o := int(oldest)
		res.OldestAgeSeconds = &o
	}
	for r, n := range counts {
		res.TopDeferReasons = append(res.TopDeferReasons, ops.MailDeferCount{Reason: r, Count: n})
	}
	sort.Slice(res.TopDeferReasons, func(i, j int) bool {
		if res.TopDeferReasons[i].Count != res.TopDeferReasons[j].Count {
			return res.TopDeferReasons[i].Count > res.TopDeferReasons[j].Count
		}
		return res.TopDeferReasons[i].Reason < res.TopDeferReasons[j].Reason
	})
	if len(res.TopDeferReasons) > 5 {
		res.TopDeferReasons = res.TopDeferReasons[:5]
	}
	b.mailSampleStats(ctx) // keeps the daily counters moving even if nobody looks at the statistics page
	return res, nil
}

// MailQueueList lists queue entries without subject or content, newest first.
func (b *Backend) MailQueueList(ctx context.Context, a ops.MailQueueListArgs) (ops.MailQueueListResult, error) {
	if err := b.mailReady(ctx); err != nil {
		return ops.MailQueueListResult{}, err
	}
	q, err := b.mailQueue(ctx)
	if err != nil {
		return ops.MailQueueListResult{}, err
	}
	var rows []postqueueEntry
	for _, e := range q {
		if a.Status == "all" || queueStatus(e.QueueName) == a.Status {
			rows = append(rows, e)
		}
	}
	sort.Slice(rows, func(i, j int) bool { return rows[i].ArrivalTime > rows[j].ArrivalTime })
	res := ops.MailQueueListResult{Total: len(rows), Messages: []ops.MailQueueMessage{}}
	for i := a.Offset; i < len(rows) && i < a.Offset+a.Limit; i++ {
		e := rows[i]
		to := make([]string, 0, len(e.Recipients))
		for _, r := range e.Recipients {
			to = append(to, r.Address)
		}
		res.Messages = append(res.Messages, ops.MailQueueMessage{
			ID: e.QueueID, From: e.Sender, To: to, SizeBytes: e.MessageSize, QueuedAt: mailRFC(time.Unix(e.ArrivalTime, 0)),
			Status: queueStatus(e.QueueName), Reason: reasonCode(e.firstReason()), Attempts: 0, // postqueue -j does not report attempts
		})
	}
	return res, nil
}

var postsuperCount = regexp.MustCompile(`:\s*([0-9]+) messages?`)

// MailQueueAction runs the action once per queue id (fixed argv, the id is validated) and counts the successes.
func (b *Backend) MailQueueAction(ctx context.Context, a ops.MailQueueActionArgs) (ops.MailQueueActionResult, error) {
	if err := b.mailReady(ctx); err != nil {
		return ops.MailQueueActionResult{}, err
	}
	if a.Action == "flush" {
		if _, err := b.mailRun(ctx, "/usr/sbin/postqueue", "-f"); err != nil {
			return ops.MailQueueActionResult{}, err
		}
		q, _ := b.mailQueue(ctx)
		n := 0
		for _, e := range q {
			if queueStatus(e.QueueName) == "deferred" {
				n++
			}
		}
		return ops.MailQueueActionResult{Affected: n}, nil
	}
	n := 0
	for _, id := range a.IDs {
		var argv []string
		switch a.Action {
		case "retry":
			argv = []string{"/usr/sbin/postqueue", "-i", id}
		case "hold":
			argv = []string{"/usr/sbin/postsuper", "-h", id}
		case "release":
			argv = []string{"/usr/sbin/postsuper", "-H", id}
		case "delete":
			argv = []string{"/usr/sbin/postsuper", "-d", id}
		}
		r, ok := b.mailTry(ctx, argv...)
		if !ok {
			continue
		}
		if m := postsuperCount.FindSubmatch(r.Stderr); m != nil && a.Action != "retry" {
			if c, _ := strconv.Atoi(string(m[1])); c == 0 {
				continue
			}
		}
		n++
	}
	return ops.MailQueueActionResult{Affected: n}, nil
}

// ---- quarantine ----

var (
	quarantineVirus = regexp.MustCompile(`CLAM_VIRUS[^\n]*?\[([^\]\n]{1,100})\]`)
	quarantineScore = regexp.MustCompile(`\[\s*(-?[0-9]+(?:\.[0-9]+)?)\s*/\s*(-?[0-9]+(?:\.[0-9]+)?)\]`)
)

type quarantined struct {
	e       postqueueEntry
	to      string
	reason  string
	score   *float64
	virus   *string
	subject *string
}

// parseQuarantine reads the headers `postcat -hq` printed. A held message without an Rspamd result was held by an
// operator, not quarantined, and is not listed.
func parseQuarantine(e postqueueEntry, domain string, headers string) (quarantined, bool) {
	q := quarantined{e: e}
	for _, r := range e.Recipients {
		if strings.HasSuffix(strings.ToLower(r.Address), "@"+domain) {
			q.to = strings.ToLower(r.Address)
			break
		}
	}
	if q.to == "" {
		return q, false
	}
	// unfold header continuation lines
	text := strings.ReplaceAll(strings.ReplaceAll(headers, "\r\n", "\n"), "\n ", " ")
	text = strings.ReplaceAll(text, "\n\t", " ")
	var result string
	for _, line := range strings.Split(text, "\n") {
		low := strings.ToLower(line)
		switch {
		case strings.HasPrefix(low, "x-spamd-result:"):
			result = line
		case strings.HasPrefix(low, "subject:") && q.subject == nil:
			s := strings.TrimSpace(line[len("subject:"):])
			if r := []rune(s); len(r) > 120 {
				s = string(r[:120])
			}
			q.subject = &s
		}
	}
	if result == "" {
		return q, false
	}
	if m := quarantineVirus.FindStringSubmatch(result); m != nil {
		v := m[1]
		q.reason, q.virus, q.subject = "virus", &v, nil
		return q, true
	}
	q.reason = "spam"
	if m := quarantineScore.FindStringSubmatch(result); m != nil {
		if f, err := strconv.ParseFloat(m[1], 64); err == nil {
			q.score = &f
		}
	}
	return q, true
}

// quarantineItems returns the quarantined messages of a domain, newest first, after dropping what is past the retention.
func (b *Backend) quarantineItems(ctx context.Context, domain string) ([]quarantined, error) {
	q, err := b.mailQueue(ctx)
	if err != nil {
		return nil, err
	}
	days := b.mailLoad().RetentionDays
	if days < 1 {
		days = 14
	}
	cutoff := time.Now().Add(-time.Duration(days) * 24 * time.Hour).Unix()
	var out []quarantined
	checked := 0
	for _, e := range q {
		if queueStatus(e.QueueName) != "held" || checked >= 500 {
			continue
		}
		hit := false
		for _, r := range e.Recipients {
			if strings.HasSuffix(strings.ToLower(r.Address), "@"+domain) {
				hit = true
			}
		}
		if !hit {
			continue
		}
		checked++
		r, ok := b.mailTry(ctx, "/usr/sbin/postcat", "-hq", e.QueueID)
		if !ok {
			continue
		}
		item, ok := parseQuarantine(e, domain, string(r.Stdout))
		if !ok {
			continue
		}
		if e.ArrivalTime < cutoff {
			_, _ = b.mailTry(ctx, "/usr/sbin/postsuper", "-d", e.QueueID) // past the retention
			continue
		}
		out = append(out, item)
	}
	sort.Slice(out, func(i, j int) bool { return out[i].e.ArrivalTime > out[j].e.ArrivalTime })
	return out, nil
}

// MailQuarantineList lists the quarantine of a domain.
func (b *Backend) MailQuarantineList(ctx context.Context, a ops.MailQuarantineListArgs) (ops.MailQuarantineListResult, error) {
	if err := b.mailReady(ctx); err != nil {
		return ops.MailQuarantineListResult{}, err
	}
	items, err := b.quarantineItems(ctx, a.Domain)
	if err != nil {
		return ops.MailQuarantineListResult{}, err
	}
	var rows []quarantined
	for _, it := range items {
		if a.Reason == "all" || a.Reason == it.reason {
			rows = append(rows, it)
		}
	}
	res := ops.MailQuarantineListResult{Total: len(rows), RetentionDays: b.mailLoad().RetentionDays, Items: []ops.MailQuarantineItem{}}
	for i := a.Offset; i < len(rows) && i < a.Offset+a.Limit; i++ {
		it := rows[i]
		res.Items = append(res.Items, ops.MailQuarantineItem{
			ID: it.e.QueueID, From: it.e.Sender, To: it.to, Subject: it.subject, Reason: it.reason, Score: it.score, VirusName: it.virus,
			ReceivedAt: mailRFC(time.Unix(it.e.ArrivalTime, 0)),
		})
	}
	return res, nil
}

func (b *Backend) findQuarantined(ctx context.Context, domain, id string) error {
	items, err := b.quarantineItems(ctx, domain)
	if err != nil {
		return err
	}
	for _, it := range items {
		if it.e.QueueID == id {
			return nil
		}
	}
	return ops.Errorf(ops.CodeMailQuarantineNotFound, "no quarantined message '%s' for %s", id, domain)
}

// MailQuarantineRelease delivers the message without scanning it again: it leaves the hold queue and is queued for delivery.
func (b *Backend) MailQuarantineRelease(ctx context.Context, a ops.MailQuarantineRef) (ops.MailQuarantineReleaseResult, error) {
	if err := b.mailReady(ctx); err != nil {
		return ops.MailQuarantineReleaseResult{}, err
	}
	if err := b.findQuarantined(ctx, a.Domain, a.ID); err != nil {
		return ops.MailQuarantineReleaseResult{}, err
	}
	if _, err := b.mailRun(ctx, "/usr/sbin/postsuper", "-H", a.ID); err != nil {
		return ops.MailQuarantineReleaseResult{}, err
	}
	_, _ = b.mailTry(ctx, "/usr/sbin/postqueue", "-i", a.ID)
	return ops.MailQuarantineReleaseResult{Released: true}, nil
}

// MailQuarantineDelete removes one quarantined message.
func (b *Backend) MailQuarantineDelete(ctx context.Context, a ops.MailQuarantineRef) (ops.Empty, error) {
	if err := b.mailReady(ctx); err != nil {
		return ops.Empty{}, err
	}
	if err := b.findQuarantined(ctx, a.Domain, a.ID); err != nil {
		return ops.Empty{}, err
	}
	_, err := b.mailRun(ctx, "/usr/sbin/postsuper", "-d", a.ID)
	return ops.Empty{}, err
}

// ---- statistics ----

// mailReadCounters reads the cumulative Rspamd counters through the controller (loopback in the cell).
func (b *Backend) mailReadCounters(ctx context.Context) (mailCounters, bool) {
	r, ok := b.mailTry(ctx, "/usr/bin/rspamc", "-h", mailRspamdAPI, "-j", "stat")
	if !ok {
		return mailCounters{}, false
	}
	var stat struct {
		Ham  float64 `json:"ham_count"`
		Spam float64 `json:"spam_count"`
	}
	if json.Unmarshal(jsonObject(r.Stdout), &stat) != nil {
		return mailCounters{}, false
	}
	c := mailCounters{Ham: int(stat.Ham), Spam: int(stat.Spam)}
	if r, ok := b.mailTry(ctx, "/usr/bin/rspamc", "-h", mailRspamdAPI, "-j", "counters"); ok {
		var list []struct {
			Symbol string  `json:"symbol"`
			Hits   float64 `json:"hits"`
		}
		if json.Unmarshal(jsonArray(r.Stdout), &list) == nil {
			for _, s := range list {
				if s.Symbol == "CLAM_VIRUS" {
					c.Virus = int(s.Hits)
				}
			}
		}
	}
	return c, true
}

func jsonObject(raw []byte) []byte { return jsonFrom(raw, '{') }
func jsonArray(raw []byte) []byte  { return jsonFrom(raw, '[') }
func jsonFrom(raw []byte, open byte) []byte {
	if i := bytes.IndexByte(raw, open); i >= 0 {
		return raw[i:]
	}
	return raw
}

// mailSampleStats turns the growth of the cumulative counters since the last reading into today's counters.
// Days without any call to this op are not recorded (a restart of Rspamd resets the counters: the new reading counts in full).
func (b *Backend) mailSampleStats(ctx context.Context) {
	mailMu.Lock()
	defer mailMu.Unlock()
	cur, ok := b.mailReadCounters(ctx)
	if !ok {
		return
	}
	st := b.mailLoad()
	delta := func(now, last int) int {
		if now < last {
			return now
		}
		return now - last
	}
	today := time.Now().UTC().Format("2006-01-02")
	if st.Days == nil {
		st.Days = map[string]ops.MailSpamDay{}
	}
	d := st.Days[today]
	d.Date = today
	d.Ham += delta(cur.Ham, st.Counters.Ham)
	d.Spam += delta(cur.Spam, st.Counters.Spam)
	d.Virus += delta(cur.Virus, st.Counters.Virus)
	st.Days[today] = d
	st.Counters = cur
	cut := time.Now().UTC().AddDate(0, 0, -91).Format("2006-01-02")
	for k := range st.Days {
		if k < cut {
			delete(st.Days, k)
		}
	}
	_ = b.mailSave(st)
}

// MailSpamStats returns the daily counters of the last N days. Rspamd counts per cell, not per domain: the
// domain filter returns the counters of the whole cell (per-domain split is the next step).
func (b *Backend) MailSpamStats(ctx context.Context, a ops.MailSpamStatsArgs) (ops.MailSpamStatsResult, error) {
	if err := b.mailReady(ctx); err != nil {
		return ops.MailSpamStatsResult{}, err
	}
	b.mailSampleStats(ctx)
	st := b.mailLoad()
	res := ops.MailSpamStatsResult{Days: []ops.MailSpamDay{}}
	now := time.Now().UTC()
	for i := a.Days - 1; i >= 0; i-- {
		date := now.AddDate(0, 0, -i).Format("2006-01-02")
		d, ok := st.Days[date]
		if !ok {
			d = ops.MailSpamDay{Date: date}
		}
		res.Days = append(res.Days, d)
	}
	return res, nil
}

// ---- self test and certificate ----

// mailTestMX is the fixed list of public MX hosts the outbound port 25 test connects to.
var mailTestMX = []string{"gmail-smtp-in.l.google.com", "mx-aol.mail.gm0.yahoodns.net", "outlook-com.olc.protection.outlook.com"}

var opensslEnd = regexp.MustCompile(`notAfter=(.+)`)

// MailSelftest checks the services of the cell. The outbound test connects only to the fixed MX list above.
func (b *Backend) MailSelftest(ctx context.Context, a ops.MailHostnameArgs) (ops.MailSelftestResult, error) {
	if err := b.mailReady(ctx); err != nil {
		return ops.MailSelftestResult{}, err
	}
	var checks []ops.MailCheck
	add := func(id string, ok bool, detail string) {
		checks = append(checks, ops.MailCheck{ID: id, OK: ok, Detail: detail})
	}
	listening := map[string]bool{}
	if r, ok := b.mailTry(ctx, "/usr/bin/ss", "-H", "-ltn"); ok {
		for _, l := range strings.Split(string(r.Stdout), "\n") {
			f := strings.Fields(l)
			if len(f) >= 4 {
				listening[f[3][strings.LastIndex(f[3], ":")+1:]] = true
			}
		}
	}
	port := func(p string) (bool, string) {
		if listening[p] {
			return true, "port " + p
		}
		return false, "port " + p + " closed"
	}
	ok, d := port("25")
	add("smtp_listening", ok, d)
	ok, d = port("587")
	add("submission", ok, d)
	ok, d = port("993")
	add("imaps", ok, d)
	tlsOK, tlsDetail := false, "no certificate"
	if r, ok := b.mailTry(ctx, "/usr/bin/openssl", "x509", "-in", mailTLSCert, "-noout", "-checkend", "0", "-subject", "-issuer"); ok {
		tlsOK, tlsDetail = true, "valid"
		if st := b.mailLoad(); st.SelfSigned {
			tlsOK, tlsDetail = false, "self_signed"
		}
		_ = r
	}
	add("tls_valid", tlsOK, tlsDetail)
	_, rspamdOK := b.mailTry(ctx, "/usr/bin/rspamadm", "configtest")
	add("rspamd", rspamdOK, map[bool]string{true: "ok", false: "config_invalid"}[rspamdOK])
	out := false
	for _, mx := range mailTestMX {
		if _, ok := b.mailTry(ctx, "/usr/bin/timeout", "6", "/usr/bin/nc", "-z", "-w", "5", mx, "25"); ok {
			out = true
			break
		}
	}
	add("outbound25", out, map[bool]string{true: "ok", false: "blocked"}[out])
	if st := b.mailLoad(); st.SieveError != "" {
		add("dovecot_sieve", false, "sieve_off")
	}
	_, clam := b.mailTry(ctx, "/usr/bin/systemctl", "is-active", "--quiet", "clamav-daemon")
	add("clamd", clam, map[bool]string{true: "ok", false: "not_running"}[clam])
	return ops.MailSelftestResult{Checks: checks}, nil
}

// MailCertSync names the mail host and gives the cell a certificate for it. Copying the ACME certificate from the
// Caddy storage of p-edge is the next step; until then the cell serves a self-signed certificate and says so.
func (b *Backend) MailCertSync(ctx context.Context, a ops.MailHostnameArgs) (ops.MailCertSyncResult, error) {
	if err := b.mailReady(ctx); err != nil {
		return ops.MailCertSyncResult{}, err
	}
	mailMu.Lock()
	defer mailMu.Unlock()
	st := b.mailLoad()
	st.Hostname = a.Hostname
	if err := b.mailEnsureCert(ctx, st); err != nil {
		return ops.MailCertSyncResult{}, err
	}
	if err := b.mailApply(ctx, st, false); err != nil {
		return ops.MailCertSyncResult{}, err
	}
	notAfter := mailRFC(time.Now().AddDate(10, 0, 0))
	if r, ok := b.mailTry(ctx, "/usr/bin/openssl", "x509", "-in", mailTLSCert, "-noout", "-enddate"); ok {
		if m := opensslEnd.FindSubmatch(r.Stdout); m != nil {
			if t, err := time.Parse("Jan _2 15:04:05 2006 MST", strings.TrimSpace(string(m[1]))); err == nil {
				notAfter = mailRFC(t)
			}
		}
	}
	return ops.MailCertSyncResult{NotAfter: notAfter, SelfSigned: st.SelfSigned}, nil
}
