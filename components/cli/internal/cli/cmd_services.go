package cli

import (
	"fmt"
	"io"
	"net/http"
	"net/url"
	"regexp"
	"strconv"
	"strings"
	"time"
)

func cmdServices(a *App, args []string) error {
	s, rest := sub(args)
	switch s {
	case "list", "":
		return servicesList(a, rest)
	case "show":
		return servicesShow(a, rest)
	case "create":
		return servicesCreate(a, rest)
	case "deploy":
		return servicesDeploy(a, rest)
	case "rollback":
		return servicesRollback(a, rest)
	case "logs":
		return servicesLogs(a, rest)
	case "restart", "start", "stop":
		return servicesAction(a, s, rest)
	case "delete":
		return servicesDelete(a, rest)
	case "env":
		return servicesEnv(a, rest)
	}
	return usageErr("usage: nexus services list|show|create|deploy|rollback|logs|restart|env")
}

func servicesList(a *App, args []string) error {
	fs, g := a.newFlags("services list")
	lf := addListFlags(fs)
	kind := fs.String("kind", "", "")
	status := fs.String("status", "", "")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 0, 0, "services list [--env E] [--project P] [--kind K] [--status S]"); err != nil {
		return err
	}
	q, err := a.scopeQuery()
	if err != nil {
		return err
	}
	if *kind != "" {
		q.Set("kind", *kind)
	}
	if *status != "" {
		q.Set("status", *status)
	}
	return runList(a, "/services", q, lf, []string{"id", "name", "kind", "status", "health", "url"},
		func(s Service) []string { return []string{s.ID, s.Name, s.Kind, s.Status, s.Health, s.URL} })
}

func servicesShow(a *App, args []string) error {
	fs, g := a.newFlags("services show")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 1, 1, "services show <service>"); err != nil {
		return err
	}
	s, err := a.resolveService(pos[0])
	if err != nil {
		return err
	}
	return showObject(a, "/services/"+url.PathEscape(s.ID), func(s Service) [][2]string {
		return [][2]string{
			{"id", s.ID}, {"name", s.Name}, {"kind", s.Kind}, {"status", s.Status}, {"health", s.Health},
			{"url", s.URL}, {"deployment", s.CurrentDeploymentID}, {"created", when(s.CreatedAt)},
		}
	})
}

func servicesCreate(a *App, args []string) error {
	fs, g := a.newFlags("services create")
	kind := fs.String("kind", "", "")
	runtime := fs.String("runtime", "", "")
	repo := fs.String("git-url", "", "")
	branch := fs.String("branch", "", "")
	image := fs.String("image", "", "")
	tag := fs.String("tag", "", "")
	port := fs.Int("port", 0, "")
	engine := fs.String("engine", "", "")
	version := fs.String("version", "", "")
	catalog := fs.String("catalog", "", "")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 1, 1, "services create <name> --env E --kind website|app|database|catalog [...]"); err != nil {
		return err
	}
	if a.opts.env == "" {
		return usageErr(a.T("err.env_required"))
	}
	body := map[string]any{"name": pos[0], "kind": *kind}
	git := func() map[string]any {
		src := map[string]any{"type": "git", "url": *repo}
		if *branch != "" {
			src["branch"] = *branch
		}
		return src
	}
	switch *kind {
	case "website":
		if *runtime == "" {
			return usageErr(a.T("err.runtime_required"))
		}
		w := map[string]any{"runtime": *runtime}
		if *repo != "" {
			w["source"] = git()
		}
		body["website"] = w
	case "app":
		if *port == 0 || (*repo == "") == (*image == "") {
			return usageErr(a.T("err.app_flags"))
		}
		app := map[string]any{"port": *port}
		if *repo != "" {
			app["source"] = git()
		} else {
			src := map[string]any{"type": "image", "image": *image}
			if *tag != "" {
				src["tag"] = *tag
			}
			app["source"] = src
		}
		body["app"] = app
	case "database":
		if *engine == "" || *version == "" {
			return usageErr(a.T("err.db_flags"))
		}
		body["database"] = map[string]any{"engine": *engine, "version": *version}
	case "catalog":
		if *catalog == "" {
			return usageErr(a.T("err.catalog_flag"))
		}
		body["catalog"] = map[string]any{"catalogId": *catalog}
	default:
		return usageErr(a.T("err.kind_required"))
	}
	e, err := a.resolveEnv(a.opts.env)
	if err != nil {
		return err
	}
	raw, _, err := a.call(http.MethodPost, "/environments/"+url.PathEscape(e.ID)+"/services", body, nil)
	if err != nil {
		return err
	}
	return a.afterJob(raw)
}

func servicesDeploy(a *App, args []string) error {
	fs, g := a.newFlags("services deploy")
	ref := fs.String("ref", "", "")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 1, 1, "services deploy <service> [--ref REF] [--no-wait]"); err != nil {
		return err
	}
	s, err := a.resolveService(pos[0])
	if err != nil {
		return err
	}
	var body any
	if *ref != "" {
		body = map[string]string{"ref": *ref}
	}
	raw, _, err := a.call(http.MethodPost, "/services/"+url.PathEscape(s.ID)+"/deployments", body, nil)
	if err != nil {
		return err
	}
	return a.afterJob(raw)
}

func servicesRollback(a *App, args []string) error {
	fs, g := a.newFlags("services rollback")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 1, 2, "services rollback <service> [deploymentId]"); err != nil {
		return err
	}
	s, err := a.resolveService(pos[0])
	if err != nil {
		return err
	}
	var dep string
	if len(pos) == 2 {
		dep = pos[1]
	} else {
		q := url.Values{"status": {"succeeded"}, "sort": {"-createdAt"}}
		ds, _, err := fetchAll[Deployment](a, "/services/"+url.PathEscape(s.ID)+"/deployments", q)
		if err != nil {
			return err
		}
		for _, d := range ds {
			if d.ID != s.CurrentDeploymentID {
				dep = d.ID
				break
			}
		}
		if dep == "" {
			return fmt.Errorf("%s", a.T("err.no_previous_deployment"))
		}
	}
	return a.planned(http.MethodPost, "/services/"+url.PathEscape(s.ID)+"/rollback", map[string]any{"deploymentId": dep}, planOpts{})
}

func servicesAction(a *App, action string, args []string) error {
	fs, g := a.newFlags("services " + action)
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 1, 1, "services "+action+" <service>"); err != nil {
		return err
	}
	s, err := a.resolveService(pos[0])
	if err != nil {
		return err
	}
	raw, _, err := a.call(http.MethodPost, "/services/"+url.PathEscape(s.ID)+"/"+action, nil, nil)
	if err != nil {
		return err
	}
	return a.afterJob(raw)
}

func servicesDelete(a *App, args []string) error {
	fs, g := a.newFlags("services delete")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 1, 1, "services delete <service>"); err != nil {
		return err
	}
	s, err := a.resolveService(pos[0])
	if err != nil {
		return err
	}
	return a.planned(http.MethodDelete, "/services/"+url.PathEscape(s.ID), nil, planOpts{})
}

// ---- logs ----

var durationRe = regexp.MustCompile(`^(\d+)([smhd])$`)

// parseSince accepts 10m, 2h, 1d or an RFC 3339 timestamp.
func parseSince(v string, now time.Time) (string, bool) {
	if m := durationRe.FindStringSubmatch(v); m != nil {
		n, _ := strconv.Atoi(m[1])
		unit := map[string]time.Duration{"s": time.Second, "m": time.Minute, "h": time.Hour, "d": 24 * time.Hour}[m[2]]
		return now.Add(-time.Duration(n) * unit).UTC().Format(time.RFC3339), true
	}
	if _, err := time.Parse(time.RFC3339, v); err == nil {
		return v, true
	}
	return "", false
}

func servicesLogs(a *App, args []string) error {
	fs, g := a.newFlags("services logs")
	n := fs.Int("n", 200, "")
	follow := fs.Bool("f", false, "")
	since := fs.String("since", "", "")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 1, 1, "services logs <service> [-n 200] [-f] [--since 10m|RFC3339]"); err != nil {
		return err
	}
	if *n < 1 || *n > 1000 {
		return usageErr(a.T("err.lines_range"))
	}
	sinceTS := ""
	if *since != "" {
		var ok bool
		if sinceTS, ok = parseSince(*since, time.Now()); !ok {
			return usageErr(a.T("err.since_invalid", "value", *since))
		}
	}
	svc, err := a.resolveService(pos[0])
	if err != nil {
		return err
	}
	fetch := func() (LogResult, []byte, error) {
		q := url.Values{"lines": {strconv.Itoa(*n)}}
		if sinceTS != "" {
			q.Set("since", sinceTS)
		}
		var res LogResult
		raw, err := a.get(withQuery("/services/"+url.PathEscape(svc.ID)+"/logs", q), &res)
		return res, raw, err
	}
	res, raw, err := fetch()
	if err != nil {
		return err
	}
	if a.opts.json && !*follow {
		a.emitJSON(raw)
		return nil
	}
	a.printLogs(res.Items)
	if !*follow {
		return nil
	}
	prev := res.Items
	for {
		a.Sleep(a.Ctx, a.LogInterval)
		if a.Ctx.Err() != nil {
			return nil // Ctrl+C ends following normally
		}
		cur, _, err := fetch()
		if err != nil {
			return err
		}
		a.printLogs(newLines(prev, cur.Items))
		prev = cur.Items
	}
}

// newLines returns the lines of cur not yet seen in prev: the logs endpoint
// returns a tail window, so the longest suffix of prev that is a prefix of
// cur is the overlap.
func newLines(prev, cur []LogLine) []LogLine {
	max := len(prev)
	if len(cur) < max {
		max = len(cur)
	}
	for k := max; k > 0; k-- {
		same := true
		for i := 0; i < k; i++ {
			if prev[len(prev)-k+i] != cur[i] {
				same = false
				break
			}
		}
		if same {
			return cur[k:]
		}
	}
	return cur
}

func (a *App) printLogs(ls []LogLine) {
	for _, l := range ls {
		if a.opts.json {
			a.emitValue(l)
			continue
		}
		stream := ""
		if l.Stream == "stderr" || l.Stream == "system" {
			stream = " [" + l.Stream + "]"
		}
		fmt.Fprintf(a.Stdout, "%s%s %s\n", when(l.Time), stream, strings.TrimRight(clean(l.Text), "\r\n"))
	}
}

// ---- service environment variables ----

var envKeyRe = regexp.MustCompile(`^[A-Z_][A-Z0-9_]{0,127}$`)

func servicesEnv(a *App, args []string) error {
	s, rest := sub(args)
	switch s {
	case "get", "":
		return envGet(a, rest)
	case "set":
		return envSet(a, rest)
	case "unset":
		return envUnset(a, rest)
	}
	return usageErr("usage: nexus services env get|set|unset <service> ...")
}

func envGet(a *App, args []string) error {
	fs, g := a.newFlags("services env get")
	lf := addListFlags(fs)
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 1, 1, "services env get <service>"); err != nil {
		return err
	}
	s, err := a.resolveService(pos[0])
	if err != nil {
		return err
	}
	return runList(a, "/services/"+url.PathEscape(s.ID)+"/env", nil, lf, []string{"key", "value", "kind"},
		func(v EnvVar) []string {
			val, note := "", ""
			switch {
			case v.Secret && v.Missing:
				val, note = a.T("env.missing"), a.T("env.secret")
			case v.Secret:
				val, note = a.T("env.hidden"), a.T("env.secret")
			case v.Value != nil:
				val = *v.Value
			}
			if v.Managed {
				note = strings.TrimSpace(note + " " + a.T("env.managed"))
			}
			return []string{v.Key, val, note}
		})
}

func (a *App) patchEnv(svc string, body map[string]any) error {
	s, err := a.resolveService(svc)
	if err != nil {
		return err
	}
	var res struct {
		RestartRequired bool     `json:"restartRequired"`
		Changed         []string `json:"changed"`
	}
	raw, _, err := a.call(http.MethodPatch, "/services/"+url.PathEscape(s.ID)+"/env", body, &res)
	if err != nil {
		return err
	}
	if a.opts.json {
		a.emitJSON(raw)
		return nil
	}
	fmt.Fprintln(a.Stdout, a.T("env.changed", "keys", strings.Join(res.Changed, ", ")))
	if res.RestartRequired {
		fmt.Fprintln(a.Stderr, a.T("env.restart_required", "service", s.Name))
	}
	return nil
}

func envSet(a *App, args []string) error {
	fs, g := a.newFlags("services env set")
	secret := fs.Bool("secret", false, "")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if len(pos) < 2 {
		return usageErr("usage: nexus services env set <service> KEY=VALUE... [--secret]  (VALUE '-' reads stdin)")
	}
	var set []map[string]any
	for _, kv := range pos[1:] {
		k, v, ok := strings.Cut(kv, "=")
		if !ok || !envKeyRe.MatchString(k) {
			return usageErr(a.T("err.env_pair", "arg", k))
		}
		if v == "-" {
			b, err := io.ReadAll(io.LimitReader(a.reader(), 1<<20))
			if err != nil {
				return err
			}
			v = strings.TrimRight(string(b), "\r\n")
		}
		set = append(set, map[string]any{"key": k, "value": v, "secret": *secret})
	}
	return a.patchEnv(pos[0], map[string]any{"set": set})
}

func envUnset(a *App, args []string) error {
	fs, g := a.newFlags("services env unset")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if len(pos) < 2 {
		return usageErr("usage: nexus services env unset <service> KEY...")
	}
	return a.patchEnv(pos[0], map[string]any{"unset": pos[1:]})
}

// ---- domains ----

func cmdDomains(a *App, args []string) error {
	s, rest := sub(args)
	switch s {
	case "list", "":
		fs, g := a.newFlags("domains list")
		lf := addListFlags(fs)
		pos, err := a.parse(fs, g, rest)
		if err != nil {
			return err
		}
		if err := a.need(pos, 0, 0, "domains list [--env E] [--project P]"); err != nil {
			return err
		}
		q, err := a.scopeQuery()
		if err != nil {
			return err
		}
		return runList(a, "/domains", q, lf, []string{"id", "hostname", "verification", "certificate", "target"},
			func(d Domain) []string {
				return []string{d.ID, d.Hostname, d.Verification.Status, d.Certificate, d.DNSTarget.Type + " " + d.DNSTarget.Value}
			})
	case "add":
		return domainsAdd(a, rest)
	case "verify":
		fs, g := a.newFlags("domains verify")
		pos, err := a.parse(fs, g, rest)
		if err != nil {
			return err
		}
		if err := a.need(pos, 1, 1, "domains verify <domain>"); err != nil {
			return err
		}
		d, err := a.resolveDomain(pos[0])
		if err != nil {
			return err
		}
		raw, _, err := a.call(http.MethodPost, "/domains/"+url.PathEscape(d.ID)+"/verify", nil, nil)
		if err != nil {
			return err
		}
		return a.afterJob(raw)
	case "rename":
		return domainsRename(a, rest)
	case "temp":
		return domainsTemp(a, rest)
	case "show":
		return domainsShow(a, rest)
	case "remove", "delete":
		fs, g := a.newFlags("domains remove")
		pos, err := a.parse(fs, g, rest)
		if err != nil {
			return err
		}
		if err := a.need(pos, 1, 1, "domains remove <domain>"); err != nil {
			return err
		}
		d, err := a.resolveDomain(pos[0])
		if err != nil {
			return err
		}
		return a.planned(http.MethodDelete, "/domains/"+url.PathEscape(d.ID), nil, planOpts{})
	}
	return usageErr("usage: nexus domains list|add|verify|remove")
}

func domainsAdd(a *App, args []string) error {
	fs, g := a.newFlags("domains add")
	svc := fs.String("service", "", "")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 1, 1, "domains add <hostname> --env E [--service S]"); err != nil {
		return err
	}
	if a.opts.env == "" {
		return usageErr(a.T("err.env_required"))
	}
	e, err := a.resolveEnv(a.opts.env)
	if err != nil {
		return err
	}
	body := map[string]any{"hostname": pos[0]}
	if *svc != "" {
		saved := a.opts.env
		a.opts.env = e.ID
		s, err := a.resolveService(*svc)
		a.opts.env = saved
		if err != nil {
			return err
		}
		body["serviceId"] = s.ID
	}
	var d Domain
	raw, _, err := a.call(http.MethodPost, "/environments/"+url.PathEscape(e.ID)+"/domains", body, &d)
	if err != nil {
		return err
	}
	if a.opts.json {
		a.emitJSON(raw)
		return nil
	}
	fmt.Fprintln(a.Stdout, a.T("domain.added", "hostname", clean(d.Hostname), "id", d.ID))
	if d.Verification.TxtName != "" {
		fmt.Fprintln(a.Stdout, a.T("domain.txt", "name", clean(d.Verification.TxtName), "value", clean(d.Verification.TxtVal)))
	}
	fmt.Fprintln(a.Stdout, a.T("domain.dns", "type", d.DNSTarget.Type, "value", clean(d.DNSTarget.Value)))
	return nil
}

// ---- backups ----

func cmdBackups(a *App, args []string) error {
	s, rest := sub(args)
	switch s {
	case "list", "":
		fs, g := a.newFlags("backups list")
		lf := addListFlags(fs)
		kind := fs.String("kind", "", "")
		pos, err := a.parse(fs, g, rest)
		if err != nil {
			return err
		}
		if err := a.need(pos, 0, 0, "backups list [--env E] [--kind K]"); err != nil {
			return err
		}
		q, err := a.scopeQuery()
		if err != nil {
			return err
		}
		if *kind != "" {
			q.Set("kind", *kind)
		}
		return runList(a, "/backups", q, lf, []string{"id", "label", "kind", "status", "size", "restore_test", "created"},
			func(b Backup) []string {
				size := ""
				if b.SizeBytes != nil {
					size = humanSize(*b.SizeBytes)
				}
				return []string{b.ID, b.Label, b.Kind, b.Status, size, b.RestoreTested, when(b.CreatedAt)}
			})
	case "create":
		fs, g := a.newFlags("backups create")
		label := fs.String("label", "", "")
		pos, err := a.parse(fs, g, rest)
		if err != nil {
			return err
		}
		if err := a.need(pos, 0, 1, "backups create --env E [--label L]"); err != nil {
			return err
		}
		if len(pos) == 1 {
			a.opts.env = pos[0]
		}
		if a.opts.env == "" {
			return usageErr(a.T("err.env_required"))
		}
		e, err := a.resolveEnv(a.opts.env)
		if err != nil {
			return err
		}
		body := map[string]any{}
		if *label != "" {
			body["label"] = *label
		}
		raw, _, err := a.call(http.MethodPost, "/environments/"+url.PathEscape(e.ID)+"/backups", body, nil)
		if err != nil {
			return err
		}
		return a.afterJob(raw)
	case "restore":
		return backupsRestore(a, rest)
	case "targets":
		return backupsTargets(a, rest)
	case "policies":
		return backupsPolicies(a, rest)
	case "delete":
		fs, g := a.newFlags("backups delete")
		pos, err := a.parse(fs, g, rest)
		if err != nil {
			return err
		}
		if err := a.need(pos, 1, 1, "backups delete <backup>"); err != nil {
			return err
		}
		b, err := a.resolveBackup(pos[0])
		if err != nil {
			return err
		}
		return a.planned(http.MethodDelete, "/backups/"+url.PathEscape(b.ID), nil, planOpts{approval: true})
	}
	return usageErr("usage: nexus backups list|create|restore")
}

func backupsRestore(a *App, args []string) error {
	fs, g := a.newFlags("backups restore")
	mode := fs.String("mode", "in_place", "")
	name := fs.String("new-env", "", "")
	paths := fs.String("paths", "", "")
	overwrite := fs.Bool("overwrite", false, "")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 1, 1, "backups restore <backup> [--mode in_place|new_environment|files] [--new-env NAME] [--paths a,b] [--overwrite]"); err != nil {
		return err
	}
	body := map[string]any{"mode": *mode}
	switch *mode {
	case "in_place":
	case "new_environment":
		if *name == "" {
			return usageErr(a.T("err.new_env_required"))
		}
		body["targetEnvironmentName"] = *name
	case "files":
		if *paths == "" {
			return usageErr(a.T("err.paths_required"))
		}
		body["paths"] = strings.Split(*paths, ",")
		if *overwrite {
			body["overwrite"] = true
		}
	default:
		return usageErr(a.T("err.mode_invalid", "mode", *mode))
	}
	b, err := a.resolveBackup(pos[0])
	if err != nil {
		return err
	}
	return a.planned(http.MethodPost, "/backups/"+url.PathEscape(b.ID)+"/restore", body, planOpts{})
}
