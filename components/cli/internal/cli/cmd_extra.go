package cli

import (
	"encoding/json"
	"fmt"
	"net/http"
	"net/url"
	"os"
	"strconv"
	"strings"
)

// obj is a loosely typed API object; the newer command groups only need a few
// fields, so they read them by name instead of declaring a struct per schema.
type obj = map[string]any

// getAlias lists the groups where "get" is accepted as a synonym of "show".
var getAlias = map[string]bool{
	"customers": true, "subscriptions": true, "projects": true, "envs": true,
	"environments": true, "services": true, "domains": true, "jobs": true,
	"store": true, "php": true,
}

// gs reads a (nested) field as text.
func gs(m obj, keys ...string) string {
	var cur any = m
	for _, k := range keys {
		mm, ok := cur.(obj)
		if !ok {
			return ""
		}
		cur = mm[k]
	}
	return formatValue(cur)
}

// printIDs prints the "id" of each raw object (--quiet).
func (a *App) printIDs(raws []json.RawMessage) {
	for _, r := range raws {
		var o struct {
			ID string `json:"id"`
		}
		if json.Unmarshal(r, &o) == nil && o.ID != "" {
			fmt.Fprintln(a.Stdout, o.ID)
		}
	}
}

// done reports a finished action without a job (e.g. 204).
func (a *App) done(raw []byte) {
	switch {
	case a.opts.json:
		if len(raw) > 0 {
			a.emitJSON(raw)
		} else {
			fmt.Fprintln(a.Stdout, "{}")
		}
	case a.opts.quiet:
	default:
		fmt.Fprintln(a.Stdout, a.T("done"))
	}
}

// created prints a freshly created object: JSON, its ID (--quiet) or a line.
func (a *App) created(raw []byte, labelKeys ...string) {
	var o obj
	_ = json.Unmarshal(raw, &o)
	switch {
	case a.opts.json:
		a.emitJSON(raw)
	case a.opts.quiet:
		fmt.Fprintln(a.Stdout, gs(o, "id"))
	default:
		label := ""
		for _, k := range labelKeys {
			if label = gs(o, k); label != "" {
				break
			}
		}
		fmt.Fprintln(a.Stdout, a.T("created", "name", clean(label), "id", clean(gs(o, "id"))))
	}
}

// asResult dispatches a mutation response: 202 job, 204 done, else created.
func (a *App) asResult(raw []byte, status int, labelKeys ...string) error {
	if status == http.StatusAccepted {
		return a.afterJob(raw)
	}
	if status == http.StatusNoContent || len(strings.TrimSpace(string(raw))) == 0 {
		a.done(nil)
		return nil
	}
	a.created(raw, labelKeys...)
	return nil
}

// parseKV turns key=value arguments into a JSON object. Values are JSON
// literals when they parse (true, 42, null, [..], {..}); everything else is a
// string. Dotted keys build nested objects (opcache.enabled=true).
func parseKV(args []string) (obj, error) {
	out := obj{}
	for _, kv := range args {
		k, v, ok := strings.Cut(kv, "=")
		if !ok || k == "" {
			return nil, usageErr("expected key=value, got " + strconv.Quote(kv))
		}
		var val any = v
		var j any
		if json.Unmarshal([]byte(v), &j) == nil {
			val = j
		}
		parts := strings.Split(k, ".")
		cur := out
		for _, p := range parts[:len(parts)-1] {
			n, ok := cur[p].(obj)
			if !ok {
				n = obj{}
				cur[p] = n
			}
			cur = n
		}
		cur[parts[len(parts)-1]] = val
	}
	return out, nil
}

func (a *App) needEnv() (Environment, error) {
	if a.opts.env == "" {
		return Environment{}, usageErr(a.T("err.env_required"))
	}
	return a.resolveEnv(a.opts.env)
}

func pickObj(a *App, kind, ref string, items []obj, nameKey string) (obj, error) {
	return pick(a, kind, ref, items, func(o obj) string { return gs(o, "id") },
		func(o obj) []string { return []string{gs(o, nameKey)} }, a.T("hint.scope_flags"))
}

func fetchObjs(a *App, path string, q url.Values) ([]obj, error) {
	items, _, err := fetchAll[obj](a, path, q)
	return items, err
}

func esc(s string) string { return url.PathEscape(s) }

// listCmd runs a parameterless list sub command.
func (a *App) listCmd(name, path string, q url.Values, args []string, header []string, row func(obj) []string) error {
	fs, g := a.newFlags(name)
	lf := addListFlags(fs)
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 0, 0, name); err != nil {
		return err
	}
	return runList(a, path, q, lf, header, row)
}

// ---- customers / subscriptions / environments: create, delete ----

func customersCreate(a *App, args []string) error {
	fs, g := a.newFlags("customers create")
	kind := fs.String("kind", "company", "")
	email := fs.String("email", "", "")
	locale := fs.String("locale", "", "")
	owner := fs.String("owner", "", "")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 1, 1, "customers create <name> --email E [--kind company|individual] [--locale de] [--owner E]"); err != nil {
		return err
	}
	if *email == "" {
		return usageErr(a.T("err.email_required"))
	}
	body := obj{"name": pos[0], "kind": *kind, "contactEmail": *email}
	if *locale != "" {
		body["locale"] = *locale
	}
	if *owner != "" {
		body["owner"] = obj{"email": *owner}
	}
	raw, st, err := a.call(http.MethodPost, "/customers", body, nil)
	if err != nil {
		return err
	}
	return a.asResult(raw, st, "name")
}

func customersDelete(a *App, args []string) error {
	fs, g := a.newFlags("customers delete")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 1, 1, "customers delete <customer>"); err != nil {
		return err
	}
	c, err := a.resolveCustomer(pos[0])
	if err != nil {
		return err
	}
	return a.planned(http.MethodDelete, "/customers/"+esc(c.ID), nil, planOpts{})
}

func subscriptionsCreate(a *App, args []string) error {
	fs, g := a.newFlags("subscriptions create")
	customer := fs.String("customer", "", "")
	plan := fs.String("plan", "", "")
	iso := fs.String("isolation", "", "")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 1, 1, "subscriptions create <name> --customer C --plan P [--isolation standard|hardened|dedicated]"); err != nil {
		return err
	}
	if *customer == "" || *plan == "" {
		return usageErr(a.T("err.customer_plan_required"))
	}
	c, err := a.resolveCustomer(*customer)
	if err != nil {
		return err
	}
	plans, err := fetchObjs(a, "/plans", nil)
	if err != nil {
		return err
	}
	pl, err := pickObj(a, a.T("kind.plan"), *plan, plans, "name")
	if err != nil {
		return err
	}
	body := obj{"name": pos[0], "customerId": c.ID, "planId": gs(pl, "id")}
	if *iso != "" {
		body["isolation"] = *iso
	}
	raw, st, err := a.call(http.MethodPost, "/subscriptions", body, nil)
	if err != nil {
		return err
	}
	return a.asResult(raw, st, "name")
}

func subscriptionsDelete(a *App, args []string) error {
	fs, g := a.newFlags("subscriptions delete")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 1, 1, "subscriptions delete <subscription>"); err != nil {
		return err
	}
	s, err := a.resolveSubscription(pos[0])
	if err != nil {
		return err
	}
	return a.planned(http.MethodDelete, "/subscriptions/"+esc(s.ID), nil, planOpts{})
}

func envsDelete(a *App, args []string) error {
	fs, g := a.newFlags("envs delete")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 1, 1, "envs delete <environment>"); err != nil {
		return err
	}
	e, err := a.resolveEnv(pos[0])
	if err != nil {
		return err
	}
	return a.planned(http.MethodDelete, "/environments/"+esc(e.ID), nil, planOpts{})
}

// ---- domains: show, rename, temporary address ----

func domainsShow(a *App, args []string) error {
	fs, g := a.newFlags("domains show")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 1, 1, "domains show <domain>"); err != nil {
		return err
	}
	d, err := a.resolveDomain(pos[0])
	if err != nil {
		return err
	}
	return showObject(a, "/domains/"+esc(d.ID), func(d Domain) [][2]string {
		return [][2]string{{"id", d.ID}, {"hostname", d.Hostname}, {"verification", d.Verification.Status},
			{"certificate", d.Certificate}, {"target", d.DNSTarget.Type + " " + d.DNSTarget.Value}}
	})
}

func domainsRename(a *App, args []string) error {
	fs, g := a.newFlags("domains rename")
	redirect := fs.Int("redirect-days", -1, "")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 2, 2, "domains rename <domain> <new-hostname> [--redirect-days N]"); err != nil {
		return err
	}
	d, err := a.resolveDomain(pos[0])
	if err != nil {
		return err
	}
	body := obj{"hostname": pos[1]}
	if *redirect >= 0 {
		body["redirectDays"] = *redirect
	}
	return a.planned(http.MethodPost, "/domains/"+esc(d.ID)+"/rename", body, planOpts{})
}

func domainsTemp(a *App, args []string) error {
	fs, g := a.newFlags("domains temp")
	label := fs.String("label", "", "")
	expires := fs.String("expires", "", "")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 1, 1, "domains temp <service> [--label NAME] [--expires RFC3339]"); err != nil {
		return err
	}
	s, err := a.resolveService(pos[0])
	if err != nil {
		return err
	}
	body := obj{}
	if *label != "" {
		body["label"] = *label
	}
	if *expires != "" {
		body["expiresAt"] = *expires
	}
	raw, st, err := a.call(http.MethodPost, "/services/"+esc(s.ID)+"/temporary-addresses", body, nil)
	if err != nil {
		return err
	}
	if !a.opts.json && !a.opts.quiet && st < 300 {
		var o obj
		_ = json.Unmarshal(raw, &o)
		fmt.Fprintln(a.Stdout, a.T("domain.added", "hostname", clean(gs(o, "hostname")), "id", gs(o, "id")))
		return nil
	}
	return a.asResult(raw, st, "hostname")
}

// ---- dns ----

func (a *App) resolveZone(ref string) (obj, error) {
	zones, err := fetchObjs(a, "/dns/zones", nil)
	if err != nil {
		return nil, err
	}
	return pick(a, a.T("kind.zone"), ref, zones, func(o obj) string { return gs(o, "id") },
		func(o obj) []string { return []string{gs(o, "domain")} }, "")
}

func cmdDNS(a *App, args []string) error {
	s, rest := sub(args)
	switch s {
	case "zones", "":
		return a.listCmd("dns zones", "/dns/zones", nil, rest, []string{"id", "domain", "provider", "records", "sync"},
			func(o obj) []string {
				return []string{gs(o, "id"), gs(o, "domain"), gs(o, "providerType"), gs(o, "recordCount"), gs(o, "sync", "status")}
			})
	case "records":
		s2, rest2 := sub(rest)
		switch s2 {
		case "list", "":
			fs, g := a.newFlags("dns records list")
			lf := addListFlags(fs)
			pos, err := a.parse(fs, g, rest2)
			if err != nil {
				return err
			}
			if err := a.need(pos, 1, 1, "dns records list <zone>"); err != nil {
				return err
			}
			z, err := a.resolveZone(pos[0])
			if err != nil {
				return err
			}
			return runList(a, "/dns/zones/"+esc(gs(z, "id"))+"/records", nil, lf, []string{"id", "name", "type", "value", "ttl"},
				func(o obj) []string {
					return []string{gs(o, "id"), gs(o, "name"), gs(o, "type"), gs(o, "value"), gs(o, "ttl")}
				})
		case "add":
			fs, g := a.newFlags("dns records add")
			ttl := fs.Int("ttl", 0, "")
			prio := fs.Int("priority", -1, "")
			comment := fs.String("comment", "", "")
			pos, err := a.parse(fs, g, rest2)
			if err != nil {
				return err
			}
			if err := a.need(pos, 4, 4, "dns records add <zone> <name> <type> <value> [--ttl N] [--priority N]"); err != nil {
				return err
			}
			z, err := a.resolveZone(pos[0])
			if err != nil {
				return err
			}
			body := obj{"name": pos[1], "type": strings.ToUpper(pos[2]), "value": pos[3]}
			if *ttl > 0 {
				body["ttl"] = *ttl
			}
			if *prio >= 0 {
				body["priority"] = *prio
			}
			if *comment != "" {
				body["comment"] = *comment
			}
			raw, st, err := a.call(http.MethodPost, "/dns/zones/"+esc(gs(z, "id"))+"/records", body, nil)
			if err != nil {
				return err
			}
			return a.asResult(raw, st, "name")
		case "delete":
			fs, g := a.newFlags("dns records delete")
			pos, err := a.parse(fs, g, rest2)
			if err != nil {
				return err
			}
			if err := a.need(pos, 2, 2, "dns records delete <zone> <recordId>"); err != nil {
				return err
			}
			z, err := a.resolveZone(pos[0])
			if err != nil {
				return err
			}
			return a.planned(http.MethodDelete, "/dns/zones/"+esc(gs(z, "id"))+"/records/"+esc(pos[1]), nil, planOpts{})
		}
	}
	return usageErr("usage: nexus dns zones | dns records list|add|delete")
}

// ---- backup targets and policies ----

func backupsTargets(a *App, args []string) error {
	return a.listCmd("backups targets", "/system/backup-targets", nil, args, []string{"id", "name", "type", "status"},
		func(o obj) []string { return []string{gs(o, "id"), gs(o, "name"), gs(o, "type"), gs(o, "status")} })
}

func (a *App) resolvePolicy(ref string) (obj, error) {
	items, err := fetchObjs(a, "/backup-policies", nil)
	if err != nil {
		return nil, err
	}
	return pickObj(a, a.T("kind.policy"), ref, items, "name")
}

func backupsPolicies(a *App, args []string) error {
	s, rest := sub(args)
	switch s {
	case "list", "":
		return a.listCmd("backups policies list", "/backup-policies", nil, rest, []string{"id", "name", "scope", "schedule", "enabled"},
			func(o obj) []string {
				return []string{gs(o, "id"), gs(o, "name"), gs(o, "scope", "type") + " " + gs(o, "scope", "id"), gs(o, "schedule", "cron"), gs(o, "enabled")}
			})
	case "run", "delete":
		fs, g := a.newFlags("backups policies " + s)
		pos, err := a.parse(fs, g, rest)
		if err != nil {
			return err
		}
		if err := a.need(pos, 1, 1, "backups policies "+s+" <policy>"); err != nil {
			return err
		}
		p, err := a.resolvePolicy(pos[0])
		if err != nil {
			return err
		}
		if s == "delete" {
			return a.planned(http.MethodDelete, "/backup-policies/"+esc(gs(p, "id")), nil, planOpts{})
		}
		raw, _, err := a.call(http.MethodPost, "/backup-policies/"+esc(gs(p, "id"))+"/run", nil, nil)
		if err != nil {
			return err
		}
		return a.afterJob(raw)
	case "create":
		fs, g := a.newFlags("backups policies create")
		scope := fs.String("scope", "", "")
		cron := fs.String("cron", "", "")
		freq := fs.String("frequency", "", "")
		at := fs.String("at", "", "")
		targets := fs.String("targets", "", "")
		daily := fs.Int("keep-daily", 7, "")
		pos, err := a.parse(fs, g, rest)
		if err != nil {
			return err
		}
		if err := a.need(pos, 1, 1, "backups policies create <name> --scope environment:ID|project:ID|subscription:ID|system (--cron C | --frequency daily --at 03:00) --targets T1,T2 [--keep-daily N]"); err != nil {
			return err
		}
		if *scope == "" || *targets == "" || (*cron == "") == (*freq == "") {
			return usageErr(a.T("err.policy_flags"))
		}
		st, sid, _ := strings.Cut(*scope, ":")
		sc := obj{"type": st}
		if sid != "" {
			sc["id"] = sid
		}
		sched := obj{}
		if *cron != "" {
			sched["cron"] = *cron
		} else {
			sched["frequency"] = *freq
			if *at != "" {
				sched["at"] = *at
			}
		}
		tids, err := a.resolveTargets(strings.Split(*targets, ","))
		if err != nil {
			return err
		}
		body := obj{"name": pos[0], "scope": sc, "schedule": sched, "retention": obj{"daily": *daily}, "targetIds": tids}
		raw, code, err := a.call(http.MethodPost, "/backup-policies", body, nil)
		if err != nil {
			return err
		}
		return a.asResult(raw, code, "name")
	}
	return usageErr("usage: nexus backups policies list|create|run|delete")
}

func (a *App) resolveTargets(refs []string) ([]string, error) {
	items, err := fetchObjs(a, "/backup-policies/available-targets", nil)
	if err != nil {
		return nil, err
	}
	out := make([]string, 0, len(refs))
	for _, r := range refs {
		t, err := pickObj(a, a.T("kind.target"), strings.TrimSpace(r), items, "name")
		if err != nil {
			return nil, err
		}
		out = append(out, gs(t, "id"))
	}
	return out, nil
}

// ---- cron ----

func cmdCron(a *App, args []string) error {
	s, rest := sub(args)
	switch s {
	case "list", "":
		fs, g := a.newFlags("cron list")
		lf := addListFlags(fs)
		pos, err := a.parse(fs, g, rest)
		if err != nil {
			return err
		}
		if err := a.need(pos, 0, 0, "cron list --env E"); err != nil {
			return err
		}
		e, err := a.needEnv()
		if err != nil {
			return err
		}
		return runList(a, "/environments/"+esc(e.ID)+"/cron-jobs", nil, lf, []string{"id", "name", "schedule", "command", "enabled", "last_exit"},
			func(o obj) []string {
				return []string{gs(o, "id"), gs(o, "name"), gs(o, "schedule"), gs(o, "command"), gs(o, "enabled"), gs(o, "lastExitCode")}
			})
	case "add":
		fs, g := a.newFlags("cron add")
		schedule := fs.String("schedule", "", "")
		command := fs.String("command", "", "")
		svc := fs.String("service", "", "")
		tz := fs.String("timezone", "", "")
		timeout := fs.Int("timeout", 0, "")
		notify := fs.Bool("notify-on-failure", false, "")
		pos, err := a.parse(fs, g, rest)
		if err != nil {
			return err
		}
		if err := a.need(pos, 1, 1, "cron add <name> --env E --schedule \"0 3 * * *\" --command CMD [--service S]"); err != nil {
			return err
		}
		if *schedule == "" || *command == "" {
			return usageErr(a.T("err.cron_flags"))
		}
		e, err := a.needEnv()
		if err != nil {
			return err
		}
		body := obj{"name": pos[0], "schedule": *schedule, "command": *command, "notifyOnFailure": *notify}
		if *tz != "" {
			body["timezone"] = *tz
		}
		if *timeout > 0 {
			body["timeoutSeconds"] = *timeout
		}
		if *svc != "" {
			sv, err := a.resolveService(*svc)
			if err != nil {
				return err
			}
			body["serviceId"] = sv.ID
		}
		raw, st, err := a.call(http.MethodPost, "/environments/"+esc(e.ID)+"/cron-jobs", body, nil)
		if err != nil {
			return err
		}
		return a.asResult(raw, st, "name")
	case "delete", "run":
		fs, g := a.newFlags("cron " + s)
		pos, err := a.parse(fs, g, rest)
		if err != nil {
			return err
		}
		if err := a.need(pos, 1, 1, "cron "+s+" <job> --env E"); err != nil {
			return err
		}
		e, err := a.needEnv()
		if err != nil {
			return err
		}
		items, err := fetchObjs(a, "/environments/"+esc(e.ID)+"/cron-jobs", nil)
		if err != nil {
			return err
		}
		j, err := pickObj(a, a.T("kind.cron"), pos[0], items, "name")
		if err != nil {
			return err
		}
		base := "/environments/" + esc(e.ID) + "/cron-jobs/" + esc(gs(j, "id"))
		if s == "delete" {
			return a.planned(http.MethodDelete, base, nil, planOpts{})
		}
		raw, _, err := a.call(http.MethodPost, base+"/run", nil, nil)
		if err != nil {
			return err
		}
		var run obj
		_ = json.Unmarshal(raw, &run)
		if a.opts.json {
			a.emitJSON(raw)
		} else if !a.opts.quiet {
			fmt.Fprintln(a.Stdout, a.T("cron.ran", "status", clean(gs(run, "status")), "exit", gs(run, "exitCode")))
			if out := gs(run, "output"); out != "" {
				fmt.Fprintln(a.Stdout, clean(out))
			}
		}
		return nil
	}
	return usageErr("usage: nexus cron list|add|delete|run")
}

// ---- ssh users ----

func cmdSSH(a *App, args []string) error {
	s, rest := sub(args)
	switch s {
	case "list", "":
		fs, g := a.newFlags("ssh list")
		lf := addListFlags(fs)
		pos, err := a.parse(fs, g, rest)
		if err != nil {
			return err
		}
		if err := a.need(pos, 0, 0, "ssh list --env E"); err != nil {
			return err
		}
		e, err := a.needEnv()
		if err != nil {
			return err
		}
		return runList(a, "/environments/"+esc(e.ID)+"/ssh-users", nil, lf, []string{"id", "username", "shell", "status"},
			func(o obj) []string { return []string{gs(o, "id"), gs(o, "username"), gs(o, "shell"), gs(o, "status")} })
	case "add":
		fs, g := a.newFlags("ssh add")
		keyFile := fs.String("key-file", "", "")
		shell := fs.Bool("shell", false, "")
		pw := fs.Bool("password-auth", false, "")
		svc := fs.String("service", "", "")
		pos, err := a.parse(fs, g, rest)
		if err != nil {
			return err
		}
		if err := a.need(pos, 1, 1, "ssh add <username> --env E (--key-file ~/.ssh/id_ed25519.pub | --password-auth) [--shell] [--service S]"); err != nil {
			return err
		}
		e, err := a.needEnv()
		if err != nil {
			return err
		}
		body := obj{"username": pos[0], "shell": *shell, "passwordAuth": *pw}
		if *keyFile != "" {
			b, err := os.ReadFile(*keyFile)
			if err != nil {
				return err
			}
			body["publicKeys"] = []obj{{"key": strings.TrimSpace(string(b)), "name": pos[0]}}
		} else if !*pw {
			return usageErr(a.T("err.ssh_flags"))
		}
		if *svc != "" {
			sv, err := a.resolveService(*svc)
			if err != nil {
				return err
			}
			body["serviceId"] = sv.ID
		}
		raw, st, err := a.call(http.MethodPost, "/environments/"+esc(e.ID)+"/ssh-users", body, nil)
		if err != nil {
			return err
		}
		if st < 300 && !a.opts.json && !a.opts.quiet {
			var o obj
			_ = json.Unmarshal(raw, &o)
			if p := gs(o, "password"); p != "" {
				fmt.Fprintln(a.Stdout, a.T("created", "name", clean(gs(o, "username")), "id", gs(o, "id")))
				fmt.Fprintln(a.Stdout, a.T("job.secrets_once"))
				fmt.Fprintf(a.Stdout, "  password=%s\n", clean(p))
				return nil
			}
		}
		return a.asResult(raw, st, "username")
	case "delete":
		fs, g := a.newFlags("ssh delete")
		pos, err := a.parse(fs, g, rest)
		if err != nil {
			return err
		}
		if err := a.need(pos, 1, 1, "ssh delete <username> --env E"); err != nil {
			return err
		}
		e, err := a.needEnv()
		if err != nil {
			return err
		}
		items, err := fetchObjs(a, "/environments/"+esc(e.ID)+"/ssh-users", nil)
		if err != nil {
			return err
		}
		u, err := pickObj(a, a.T("kind.ssh_user"), pos[0], items, "username")
		if err != nil {
			return err
		}
		return a.planned(http.MethodDelete, "/environments/"+esc(e.ID)+"/ssh-users/"+esc(gs(u, "id")), nil, planOpts{})
	}
	return usageErr("usage: nexus ssh list|add|delete")
}

// ---- php ----

func cmdPHP(a *App, args []string) error {
	s, rest := sub(args)
	switch s {
	case "show", "":
		fs, g := a.newFlags("php show")
		pos, err := a.parse(fs, g, rest)
		if err != nil {
			return err
		}
		if err := a.need(pos, 1, 1, "php show <service>"); err != nil {
			return err
		}
		sv, err := a.resolveService(pos[0])
		if err != nil {
			return err
		}
		return showObject(a, "/services/"+esc(sv.ID)+"/php", func(o obj) [][2]string {
			return [][2]string{
				{"version", gs(o, "version")}, {"patch", gs(o, "patchVersion")}, {"eol", gs(o, "eolStatus")},
				{"memory_limit", gs(o, "settings", "memoryLimit")}, {"upload_max", gs(o, "settings", "uploadMaxFilesize")},
				{"max_execution", gs(o, "settings", "maxExecutionTime")},
			}
		})
	case "set":
		fs, g := a.newFlags("php set")
		version := fs.String("version", "", "")
		pos, err := a.parse(fs, g, rest)
		if err != nil {
			return err
		}
		if len(pos) < 1 {
			return usageErr("usage: nexus php set <service> [--version 8.3] [key=value ...]")
		}
		body, err := parseKV(pos[1:])
		if err != nil {
			return err
		}
		if *version != "" {
			body["version"] = *version
		}
		if len(body) == 0 {
			return usageErr(a.T("err.nothing_to_change"))
		}
		sv, err := a.resolveService(pos[0])
		if err != nil {
			return err
		}
		return a.planned(http.MethodPut, "/services/"+esc(sv.ID)+"/php", body, planOpts{})
	}
	return usageErr("usage: nexus php show|set")
}

// ---- store ----

func cmdStore(a *App, args []string) error {
	s, rest := sub(args)
	switch s {
	case "list", "":
		fs, g := a.newFlags("store list")
		lf := addListFlags(fs)
		kind := fs.String("kind", "", "")
		pos, err := a.parse(fs, g, rest)
		if err != nil {
			return err
		}
		if err := a.need(pos, 0, 0, "store list [--kind template|extension]"); err != nil {
			return err
		}
		q := url.Values{}
		if *kind != "" {
			q.Set("kind", *kind)
		}
		return runList(a, "/store", q, lf, []string{"id", "name", "kind", "category", "version"},
			func(o obj) []string {
				return []string{gs(o, "id"), gs(o, "name"), gs(o, "kind"), gs(o, "category"), gs(o, "version")}
			})
	case "show":
		fs, g := a.newFlags("store show")
		pos, err := a.parse(fs, g, rest)
		if err != nil {
			return err
		}
		if err := a.need(pos, 1, 1, "store show <item>"); err != nil {
			return err
		}
		return showObject(a, "/store/"+esc(pos[0]), func(o obj) [][2]string {
			return [][2]string{{"id", gs(o, "id")}, {"name", gs(o, "name")}, {"kind", gs(o, "kind")},
				{"category", gs(o, "category")}, {"version", gs(o, "version")}, {"trust", gs(o, "trust")}}
		})
	case "install":
		return storeInstall(a, rest)
	}
	return usageErr("usage: nexus store list|show|install")
}

// storeInstall installs a template as a catalog service, or an extension into
// the project of the environment (plan, then confirm).
func storeInstall(a *App, args []string) error {
	fs, g := a.newFlags("store install")
	name := fs.String("name", "", "")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 1, 1, "store install <item> --env E [--name NAME]"); err != nil {
		return err
	}
	var item obj
	if _, err := a.get("/store/"+esc(pos[0]), &item); err != nil {
		return err
	}
	e, err := a.needEnv()
	if err != nil {
		return err
	}
	if gs(item, "kind") == "extension" {
		perms := []any{}
		if m, ok := item["manifest"].(obj); ok {
			if p, ok := m["permissions"].([]any); ok {
				perms = p
			}
		}
		body := obj{"storeItemId": gs(item, "id"), "acceptPermissions": perms, "environmentId": e.ID}
		return a.planned(http.MethodPost, "/projects/"+esc(e.ProjectID)+"/extensions", body, planOpts{})
	}
	n := *name
	if n == "" {
		n = gs(item, "id")
	}
	body := obj{"name": n, "kind": "catalog", "catalog": obj{"catalogId": gs(item, "id")}}
	raw, _, err := a.call(http.MethodPost, "/environments/"+esc(e.ID)+"/services", body, nil)
	if err != nil {
		return err
	}
	return a.afterJob(raw)
}

// ---- settings ----

func cmdSettings(a *App, args []string) error {
	s, rest := sub(args)
	switch s {
	case "get", "":
		fs, g := a.newFlags("settings get")
		pos, err := a.parse(fs, g, rest)
		if err != nil {
			return err
		}
		if err := a.need(pos, 0, 1, "settings get [section]"); err != nil {
			return err
		}
		path := "/system/settings"
		if len(pos) == 1 {
			path += "/" + esc(pos[0])
		}
		raw, err := a.get(path, nil)
		if err != nil {
			return err
		}
		a.emitJSON(raw) // settings are nested documents: JSON is the readable form
		return nil
	case "set":
		fs, g := a.newFlags("settings set")
		pos, err := a.parse(fs, g, rest)
		if err != nil {
			return err
		}
		if len(pos) < 2 {
			return usageErr("usage: nexus settings set <section> key.path=value ...")
		}
		changes, err := parseKV(pos[1:])
		if err != nil {
			return err
		}
		var cur obj
		if _, err := a.get("/system/settings/"+esc(pos[0]), &cur); err != nil {
			return err
		}
		ver, _ := cur["version"].(float64)
		raw, _, err := a.call(http.MethodPatch, "/system/settings/"+esc(pos[0]), obj{"version": int(ver), "changes": changes}, nil)
		if err != nil {
			return err
		}
		a.done(raw)
		return nil
	}
	return usageErr("usage: nexus settings get|set")
}

// ---- status ----

func cmdStatus(a *App, args []string) error {
	fs, g := a.newFlags("status")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 0, 0, "status"); err != nil {
		return err
	}
	var health obj
	hraw, err := a.get("/health", &health)
	if err != nil {
		return err
	}
	var ov obj
	oraw, oerr := a.get("/overview", &ov)
	if a.opts.json {
		a.emitValue(obj{"health": json.RawMessage(hraw), "overview": rawOrNull(oraw, oerr)})
		return nil
	}
	if a.opts.quiet {
		return nil
	}
	server, _ := a.effective()
	pairs := [][2]string{{"server", server}, {"health", gs(health, "status")}}
	if oerr == nil {
		pairs = append(pairs, [2]string{"role", gs(ov, "role")})
		if n := ov["counts"]; n != nil {
			pairs = append(pairs, [2]string{"counts", formatValue(n)})
		}
	} else {
		pairs = append(pairs, [2]string{"role", a.T("status.not_logged_in")})
	}
	a.kv(pairs...)
	return nil
}

func rawOrNull(raw []byte, err error) json.RawMessage {
	if err != nil || len(raw) == 0 {
		return json.RawMessage("null")
	}
	return raw
}

func notificationsReadAll(a *App) error {
	if _, _, err := a.call(http.MethodPost, "/notifications/read-all", nil, nil); err != nil {
		return err
	}
	a.done(nil)
	return nil
}
