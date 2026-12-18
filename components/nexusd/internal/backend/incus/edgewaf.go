package incus

import (
	"bufio"
	"bytes"
	"context"
	"encoding/json"
	"net/netip"
	"strconv"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/backend"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/backend/waf"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// WAF on the edge: waf.config.set becomes Coraza directives (backend/waf.Render) inside the edge Caddy (handler "waf" of
// coraza-caddy, OWASP CRS compiled into the binary). The check of the input (waf.Prepare, ParseSecLang) is the same code
// the fake backend runs, so both accept and refuse the same configurations. The loaded configuration is stored in
// NodeDir/edge-waf.json (0600) and loaded again when the edge is provisioned anew.
//
// Events: Coraza writes a JSON audit log (parts A, B, K, Z: no request or response body) to /var/log/caddy/waf-audit.json in
// the edge cell; WafEvents reads its tail and hands bounded events (backend.WafEvent) to the daemon.
//
// UNTESTED on a real host (auf echtem Host ungetestet): the directives follow the Coraza and CRS documentation, and the
// Caddy JSON the module sources; the tests run against a Caddy admin API mock and a recorded-format audit line.

const (
	wafStateFile  = "edge-waf.json"
	wafAuditLog   = "/var/log/caddy/waf-audit.json"
	wafAuditMax   = 8 << 20
	wafAuditTail  = 256 << 10
	wafEventMax   = 100
	wafSeenMax    = 4096
	wafModuleName = "http.handlers.waf"
)

type wafStored struct {
	Config     ops.WafConfigSetArgs `json:"config"`
	Hash       string               `json:"hash"`
	ReloadedAt string               `json:"reloadedAt"`
}

func (b *Backend) wafCore() string {
	if b.CaddyEntry != nil {
		return b.CaddyEntry.CoreVersion()
	}
	return "coraza (edge Caddy without a signed entry)"
}

func (b *Backend) wafOptions() waf.Options {
	o := waf.Options{AuditLog: wafAuditLog}
	if b.CaddyEntry != nil {
		o.CRSVersion = b.CaddyEntry.CRS
	}
	return o
}

// WafConfigSet checks, renders and loads the WAF configuration as a whole; on any failure the previous one stays active
// (Caddy swaps its configuration atomically and keeps the old one if the new one does not load).
func (b *Backend) WafConfigSet(ctx context.Context, a ops.WafConfigSetArgs) (ops.WafConfigSetResult, error) {
	now := time.Now().UTC()
	prep, perr := waf.Prepare(a, now)
	res := ops.WafConfigSetResult{Hash: prep.Hash, Errors: prep.Errors, Warnings: prep.Warnings, CoreVersion: b.wafCore()}
	var prev wafStored
	if ok, _ := b.readState(wafStateFile, &prev); ok && prev.ReloadedAt != "" {
		t := prev.ReloadedAt
		res.ReloadedAt = &t
	}
	if perr != nil {
		return res, perr
	}
	if a.DryRun != nil && len(a.DryRun.Samples) > 0 {
		// samples need a separate Coraza instance; the edge only loads configurations
		res.Warnings = append(res.Warnings, ops.WafIssue{Line: 0, Code: "waf.dryrun_unavailable"})
	}
	rendered := waf.Render(prep, b.wafOptions())
	res.Warnings = append(res.Warnings, rendered.Warnings...)
	if a.ValidateOnly {
		return res, nil
	}
	fail := func(msg string) (ops.WafConfigSetResult, error) {
		e := ops.Errorf(ops.CodeWafApplyFailed, "%s; the previous configuration stays active", msg)
		e.Params = map[string]any{"errors": res.Errors}
		return res, e
	}
	if len(res.Errors) > 0 {
		return fail("the WAF configuration was not loaded")
	}
	if !b.edgeRunning(ctx) {
		return fail("the edge cell is not running")
	}
	if err := b.upgradeEdgeForModules(ctx); err != nil {
		return fail("the edge Caddy could not be upgraded to the signed build")
	}
	if !b.edgeModule(ctx, wafModuleName) {
		return fail("this edge Caddy has no Coraza module (build components/edge-caddy and start nexusd with --edge-caddy-binary)")
	}
	if err := b.caddy.SetWaf(ctx, rendered.Sites); err != nil {
		acme, _ := b.loadAcme()
		return fail("the WAF configuration was not loaded (" + redact(err.Error(), acme) + ")")
	}
	reloaded := now.Format(time.RFC3339)
	if err := b.writeState(wafStateFile, wafStored{Config: prep.Config, Hash: prep.Hash, ReloadedAt: reloaded}); err != nil {
		return fail("the WAF configuration could not be stored")
	}
	res.Applied, res.ReloadedAt = true, &reloaded
	return res, nil
}

// applyWafStored loads the stored configuration into a (re-)provisioned edge. Nothing to do without one or without the module.
func (b *Backend) applyWafStored(ctx context.Context) error {
	var st wafStored
	if ok, err := b.readState(wafStateFile, &st); err != nil || !ok || !b.edgeModule(ctx, wafModuleName) {
		return nil
	}
	prep, perr := waf.Prepare(st.Config, time.Now().UTC())
	if perr != nil || len(prep.Errors) > 0 {
		return nil // was valid when stored; a changed parser must not stop the edge from starting
	}
	return b.caddy.SetWaf(ctx, waf.Render(prep, b.wafOptions()).Sites)
}

// WafEvents reads the tail of the audit log and returns the flagged requests not seen before.
func (b *Backend) WafEvents(ctx context.Context) []backend.WafEvent {
	if !b.edgeRunning(ctx) {
		return nil
	}
	size := int64(0)
	if r, err := b.exec(ctx, edgeName, []string{"/usr/bin/stat", "-c", "%s", wafAuditLog}, execOpts{}); err != nil || r.Code != 0 {
		return nil
	} else if n, perr := strconv.ParseInt(strings.TrimSpace(string(r.Stdout)), 10, 64); perr == nil {
		size = n
	}
	r, err := b.exec(ctx, edgeName, []string{"/usr/bin/tail", "-c", strconv.Itoa(wafAuditTail), wafAuditLog}, execOpts{})
	if err != nil || r.Code != 0 {
		return nil
	}
	if size > wafAuditMax {
		// bounded disk use: the lines read now are the ones that count; older ones are dropped
		_, _ = b.exec(ctx, edgeName, []string{"/usr/bin/truncate", "-s", "0", wafAuditLog}, execOpts{})
	}
	return b.parseWafAudit(r.Stdout)
}

func (b *Backend) parseWafAudit(data []byte) []backend.WafEvent {
	b.wafMu.Lock()
	defer b.wafMu.Unlock()
	if b.wafSeen == nil || len(b.wafSeen) > wafSeenMax {
		b.wafSeen = map[string]bool{}
	}
	var out []backend.WafEvent
	sc := bufio.NewScanner(bytes.NewReader(data))
	sc.Buffer(make([]byte, 64<<10), 1<<20)
	for sc.Scan() {
		ev, id, ok := ParseWafAuditLine(sc.Bytes())
		if !ok || b.wafSeen[id] {
			continue
		}
		b.wafSeen[id] = true
		out = append(out, ev)
		if len(out) >= wafEventMax {
			break
		}
	}
	return out
}

// ParseWafAuditLine turns one line of Coraza's JSON audit log into an event. It copies only the fields of the event
// (see backend.WafEvent); the matched data, the query string, cookies and the body never leave the line. ok is false for
// a line that is not an audit record or has no matched rule.
func ParseWafAuditLine(line []byte) (ev backend.WafEvent, id string, ok bool) {
	if len(line) == 0 || line[0] != '{' {
		return ev, "", false
	}
	var rec struct {
		Transaction struct {
			ID        string `json:"id"`
			Timestamp string `json:"timestamp"`
			ClientIP  string `json:"client_ip"`
			Request   struct {
				Method  string              `json:"method"`
				URI     string              `json:"uri"`
				Headers map[string][]string `json:"headers"`
			} `json:"request"`
			Response struct {
				Status int `json:"status"`
			} `json:"response"`
			Interrupted bool `json:"is_interrupted"`
		} `json:"transaction"`
		Messages []struct {
			Data struct {
				ID  int    `json:"id"`
				Msg string `json:"msg"`
			} `json:"data"`
		} `json:"messages"`
	}
	if json.Unmarshal(line, &rec) != nil || rec.Transaction.ID == "" || len(rec.Messages) == 0 {
		return ev, "", false
	}
	t := rec.Transaction
	header := func(name string) string {
		for k, v := range t.Request.Headers {
			if strings.EqualFold(k, name) && len(v) > 0 {
				return v[0]
			}
		}
		return ""
	}
	ev.Time = clip(t.Timestamp, 40)
	ev.Host = clip(strings.ToLower(strings.TrimSpace(header("Host"))), 253)
	if i := strings.IndexByte(ev.Host, ':'); i > 0 {
		ev.Host = ev.Host[:i]
	}
	ev.Method = clip(strings.ToUpper(t.Request.Method), 10)
	path := t.Request.URI
	if i := strings.IndexAny(path, "?#"); i >= 0 {
		path = path[:i]
	}
	ev.Path = clip(cleanLine(path), 200)
	ev.ClientIP = clientAddr(t.ClientIP, header("X-Forwarded-For"))
	ev.Status = t.Response.Status
	ev.Action = "detected"
	if t.Interrupted || t.Response.Status == 403 {
		ev.Action = "blocked"
	}
	for _, m := range rec.Messages {
		if m.Data.ID == 0 || len(ev.Rules) >= 8 {
			continue
		}
		ev.Rules = append(ev.Rules, backend.WafRuleHit{ID: m.Data.ID, Msg: clip(cleanLine(m.Data.Msg), 120)})
	}
	if len(ev.Rules) == 0 {
		return ev, "", false
	}
	return ev, t.ID, true
}

// clientAddr is the client of the transaction; behind the TLS listener of the edge (a hop over loopback) it is the first
// X-Forwarded-For entry. Anything that is not an address becomes "".
func clientAddr(remote, xff string) string {
	a, err := netip.ParseAddr(remote)
	if err != nil {
		return ""
	}
	if a.IsLoopback() && xff != "" {
		first, _, _ := strings.Cut(xff, ",")
		if x, err := netip.ParseAddr(strings.TrimSpace(first)); err == nil {
			return x.String()
		}
	}
	return a.String()
}

func clip(s string, n int) string {
	if len(s) > n {
		return s[:n]
	}
	return s
}

// cleanLine replaces control characters (an event is one line of text).
func cleanLine(s string) string {
	return strings.Map(func(r rune) rune {
		if r < ' ' || r == 0x7f {
			return ' '
		}
		return r
	}, s)
}
