package cli

import (
	"encoding/json"
	"fmt"
	"net/http"
)

func cmdProjects(a *App, args []string) error {
	s, rest := sub(args)
	switch s {
	case "list", "":
		return projectsList(a, rest)
	case "create":
		return projectsCreate(a, rest)
	case "show":
		return projectsShow(a, rest)
	case "delete":
		return projectsDelete(a, rest)
	}
	return usageErr("usage: nexus projects list|create|show|delete")
}

func projectRows(ps []Project) [][]string {
	rows := make([][]string, 0, len(ps))
	for _, p := range ps {
		rows = append(rows, []string{p.ID, p.Name, p.Slug, p.Isolation, p.Status, when(p.CreatedAt)})
	}
	return rows
}

func projectsList(a *App, args []string) error {
	fs, g := a.newFlags("projects list")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 0, 0, "projects list"); err != nil {
		return err
	}
	ps, raw, err := a.listProjects()
	if err != nil {
		return err
	}
	if a.opts.json {
		a.emitJSON(raw)
		return nil
	}
	a.table([]string{"id", "name", "slug", "isolation", "status", "created"}, projectRows(ps))
	return nil
}

func projectsCreate(a *App, args []string) error {
	fs, g := a.newFlags("projects create")
	iso := fs.String("isolation", "", "")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 1, 1, "projects create <name> [--isolation standard|hardened|dedicated]"); err != nil {
		return err
	}
	body := map[string]any{"name": pos[0]}
	if *iso != "" {
		body["isolation"] = *iso
	}
	var p Project
	raw, _, err := a.call(http.MethodPost, "/projects", body, &p)
	if err != nil {
		return err
	}
	if a.opts.json {
		a.emitJSON(raw)
		return nil
	}
	fmt.Fprintln(a.Stdout, a.T("project.created", "name", p.Name, "id", p.ID))
	return nil
}

func projectsShow(a *App, args []string) error {
	fs, g := a.newFlags("projects show")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 1, 1, "projects show <project>"); err != nil {
		return err
	}
	p, err := a.resolveProject(pos[0])
	if err != nil {
		return err
	}
	var full Project
	var summary struct {
		Summary struct {
			Sites             int    `json:"sites"`
			Domains           int    `json:"domains"`
			LastSnapshotAt    string `json:"lastSnapshotAt"`
			LastRestoreTestAt string `json:"lastRestoreTestAt"`
		} `json:"summary"`
	}
	raw, err := a.get("/projects/"+p.ID, &full)
	if err != nil {
		return err
	}
	_ = json.Unmarshal(raw, &summary)
	if a.opts.json {
		a.emitJSON(raw)
		return nil
	}
	a.kv(
		[2]string{"id", full.ID},
		[2]string{"name", full.Name},
		[2]string{"slug", full.Slug},
		[2]string{"isolation", full.Isolation},
		[2]string{"status", full.Status},
		[2]string{"sites", fmt.Sprint(summary.Summary.Sites)},
		[2]string{"domains", fmt.Sprint(summary.Summary.Domains)},
		[2]string{"last_snapshot", when(summary.Summary.LastSnapshotAt)},
		[2]string{"last_restore_test", when(summary.Summary.LastRestoreTestAt)},
		[2]string{"created", when(full.CreatedAt)},
	)
	return nil
}

func projectsDelete(a *App, args []string) error {
	fs, g := a.newFlags("projects delete")
	noWait := fs.Bool("no-wait", false, "")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 1, 1, "projects delete <project> [--yes] [--no-wait]"); err != nil {
		return err
	}
	p, err := a.resolveProject(pos[0])
	if err != nil {
		return err
	}
	return a.planned(http.MethodDelete, "/projects/"+p.ID, nil, *noWait, nil)
}

// ---- sites ----

func cmdSites(a *App, args []string) error {
	s, rest := sub(args)
	switch s {
	case "list", "":
		return sitesList(a, rest)
	case "create":
		return sitesCreate(a, rest)
	case "show":
		return sitesShow(a, rest)
	case "delete":
		return sitesDelete(a, rest)
	}
	return usageErr("usage: nexus sites list|create|show|delete")
}

func siteRows(ss []Site) [][]string {
	rows := make([][]string, 0, len(ss))
	for _, s := range ss {
		rows = append(rows, []string{s.ID, s.Name, s.Runtime, s.Status, s.URL})
	}
	return rows
}

func sitesList(a *App, args []string) error {
	fs, g := a.newFlags("sites list")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 0, 1, "sites list [project]"); err != nil {
		return err
	}
	if len(pos) == 1 {
		a.opts.project = pos[0]
	}
	ps, err := a.scopeProjects()
	if err != nil {
		return err
	}
	var all []Site
	var raws []json.RawMessage
	for _, p := range ps {
		var ss []Site
		raw, err := a.get("/projects/"+p.ID+"/sites", &ss)
		if err != nil {
			return err
		}
		all = append(all, ss...)
		raws = append(raws, raw)
	}
	if a.opts.json {
		return emitMerged(a, raws)
	}
	a.table([]string{"id", "name", "runtime", "status", "url"}, siteRows(all))
	return nil
}

// emitMerged concatenates several JSON arrays into one.
func emitMerged(a *App, raws []json.RawMessage) error {
	merged := []json.RawMessage{}
	for _, r := range raws {
		var items []json.RawMessage
		if err := json.Unmarshal(r, &items); err != nil {
			return err
		}
		merged = append(merged, items...)
	}
	a.emitValue(merged)
	return nil
}

func sitesCreate(a *App, args []string) error {
	fs, g := a.newFlags("sites create")
	runtime := fs.String("runtime", "", "")
	gitURL := fs.String("git-url", "", "")
	branch := fs.String("branch", "", "")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 2, 2, "sites create <project> <name> --runtime static|php|php-legacy|compose [--git-url URL] [--branch B]"); err != nil {
		return err
	}
	if *runtime == "" {
		return usageErr(a.T("err.runtime_required"))
	}
	p, err := a.resolveProject(pos[0])
	if err != nil {
		return err
	}
	body := map[string]any{"name": pos[1], "runtime": *runtime}
	if *gitURL != "" {
		body["gitUrl"] = *gitURL
	}
	if *branch != "" {
		body["branch"] = *branch
	}
	var s Site
	raw, _, err := a.call(http.MethodPost, "/projects/"+p.ID+"/sites", body, &s)
	if err != nil {
		return err
	}
	if a.opts.json {
		a.emitJSON(raw)
		return nil
	}
	fmt.Fprintln(a.Stdout, a.T("site.created", "name", s.Name, "id", s.ID))
	return nil
}

func sitesShow(a *App, args []string) error {
	fs, g := a.newFlags("sites show")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 1, 1, "sites show <site>"); err != nil {
		return err
	}
	site, err := a.resolveSite(pos[0])
	if err != nil {
		return err
	}
	var s Site
	raw, err := a.get("/sites/"+site.ID, &s)
	if err != nil {
		return err
	}
	if a.opts.json {
		a.emitJSON(raw)
		return nil
	}
	a.kv(
		[2]string{"id", s.ID},
		[2]string{"name", s.Name},
		[2]string{"project", s.ProjectID},
		[2]string{"runtime", s.Runtime},
		[2]string{"status", s.Status},
		[2]string{"branch", s.Branch},
		[2]string{"url", s.URL},
	)
	return nil
}

func sitesDelete(a *App, args []string) error {
	fs, g := a.newFlags("sites delete")
	noWait := fs.Bool("no-wait", false, "")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 1, 1, "sites delete <site> [--yes] [--no-wait]"); err != nil {
		return err
	}
	site, err := a.resolveSite(pos[0])
	if err != nil {
		return err
	}
	return a.planned(http.MethodDelete, "/sites/"+site.ID, nil, *noWait, nil)
}

// ---- domains ----

func cmdDomains(a *App, args []string) error {
	s, rest := sub(args)
	switch s {
	case "list", "":
		return domainsList(a, rest)
	case "add":
		return domainsAdd(a, rest)
	case "remove":
		return domainsRemove(a, rest)
	}
	return usageErr("usage: nexus domains list|add|remove")
}

func domainsList(a *App, args []string) error {
	fs, g := a.newFlags("domains list")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 0, 1, "domains list [project]"); err != nil {
		return err
	}
	if len(pos) == 1 {
		a.opts.project = pos[0]
	}
	ps, err := a.scopeProjects()
	if err != nil {
		return err
	}
	var rows [][]string
	var raws []json.RawMessage
	for _, p := range ps {
		var ds []Domain
		raw, err := a.get("/projects/"+p.ID+"/domains", &ds)
		if err != nil {
			return err
		}
		raws = append(raws, raw)
		for _, d := range ds {
			rows = append(rows, []string{d.ID, d.Hostname, d.SiteID, d.Certificate})
		}
	}
	if a.opts.json {
		return emitMerged(a, raws)
	}
	a.table([]string{"id", "hostname", "site", "certificate"}, rows)
	return nil
}

func domainsAdd(a *App, args []string) error {
	fs, g := a.newFlags("domains add")
	siteRef := fs.String("site", "", "")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 1, 1, "domains add <hostname> --site <site>"); err != nil {
		return err
	}
	if *siteRef == "" {
		return usageErr(a.T("err.site_required"))
	}
	site, err := a.resolveSite(*siteRef)
	if err != nil {
		return err
	}
	var d Domain
	raw, _, err := a.call(http.MethodPost, "/projects/"+site.ProjectID+"/domains", map[string]any{"hostname": pos[0], "siteId": site.ID}, &d)
	if err != nil {
		return err
	}
	if a.opts.json {
		a.emitJSON(raw)
		return nil
	}
	fmt.Fprintln(a.Stdout, a.T("domain.added", "hostname", d.Hostname, "id", d.ID))
	return nil
}

func domainsRemove(a *App, args []string) error {
	fs, g := a.newFlags("domains remove")
	noWait := fs.Bool("no-wait", false, "")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 1, 1, "domains remove <domain|hostname> [--yes] [--no-wait]"); err != nil {
		return err
	}
	d, err := a.resolveDomain(pos[0])
	if err != nil {
		return err
	}
	return a.planned(http.MethodDelete, "/domains/"+d.ID, nil, *noWait, nil)
}

// ---- snapshots / restore ----

func cmdSnapshots(a *App, args []string) error {
	s, rest := sub(args)
	switch s {
	case "list", "":
		return snapshotsList(a, rest)
	case "create":
		return snapshotsCreate(a, rest)
	}
	return usageErr("usage: nexus snapshots list|create")
}

func snapshotsList(a *App, args []string) error {
	fs, g := a.newFlags("snapshots list")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 0, 1, "snapshots list [project]"); err != nil {
		return err
	}
	if len(pos) == 1 {
		a.opts.project = pos[0]
	}
	ps, err := a.scopeProjects()
	if err != nil {
		return err
	}
	var rows [][]string
	var raws []json.RawMessage
	for _, p := range ps {
		var ss []Snapshot
		raw, err := a.get("/projects/"+p.ID+"/snapshots", &ss)
		if err != nil {
			return err
		}
		raws = append(raws, raw)
		for _, s := range ss {
			rows = append(rows, []string{s.ID, p.Slug, s.Label, s.Kind, humanSize(s.SizeBytes), when(s.CreatedAt)})
		}
	}
	if a.opts.json {
		return emitMerged(a, raws)
	}
	a.table([]string{"id", "project", "label", "kind", "size", "created"}, rows)
	return nil
}

func snapshotsCreate(a *App, args []string) error {
	fs, g := a.newFlags("snapshots create")
	label := fs.String("label", "", "")
	noWait := fs.Bool("no-wait", false, "")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 1, 1, "snapshots create <project> [--label L] [--no-wait]"); err != nil {
		return err
	}
	p, err := a.resolveProject(pos[0])
	if err != nil {
		return err
	}
	body := map[string]any{}
	if *label != "" {
		body["label"] = *label
	}
	raw, _, err := a.call(http.MethodPost, "/projects/"+p.ID+"/snapshots", body, nil)
	if err != nil {
		return err
	}
	return a.afterJob(raw, *noWait)
}

func cmdRestore(a *App, args []string) error {
	fs, g := a.newFlags("restore")
	noWait := fs.Bool("no-wait", false, "")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 1, 1, "restore <snapshotId> [--yes] [--no-wait]"); err != nil {
		return err
	}
	return a.planned(http.MethodPost, "/snapshots/"+pos[0]+"/restore", nil, *noWait, nil)
}
