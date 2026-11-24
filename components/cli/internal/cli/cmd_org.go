package cli

import (
	"encoding/json"
	"fmt"
	"net/http"
	"net/url"
	"strconv"
	"strings"
)

// showObject fetches one object and prints raw JSON or the key/value view.
func showObject[T any](a *App, path string, view func(T) [][2]string) error {
	var v T
	raw, err := a.get(path, &v)
	if err != nil {
		return err
	}
	if a.opts.json {
		a.emitJSON(raw)
		return nil
	}
	if a.opts.quiet {
		a.printIDs([]json.RawMessage{raw})
		return nil
	}
	a.kv(view(v)...)
	return nil
}

// ---- customers ----

func cmdCustomers(a *App, args []string) error {
	s, rest := sub(args)
	switch s {
	case "list", "":
		fs, g := a.newFlags("customers list")
		lf := addListFlags(fs)
		pos, err := a.parse(fs, g, rest)
		if err != nil {
			return err
		}
		if err := a.need(pos, 0, 0, "customers list"); err != nil {
			return err
		}
		return runList(a, "/customers", nil, lf, []string{"id", "name", "kind", "status", "subscriptions", "services"},
			func(c Customer) []string {
				return []string{c.ID, c.Name, c.Kind, c.Status, strconv.Itoa(c.Summary.Subscriptions), strconv.Itoa(c.Summary.Services)}
			})
	case "show":
		fs, g := a.newFlags("customers show")
		pos, err := a.parse(fs, g, rest)
		if err != nil {
			return err
		}
		if err := a.need(pos, 1, 1, "customers show <customer>"); err != nil {
			return err
		}
		c, err := a.resolveCustomer(pos[0])
		if err != nil {
			return err
		}
		return showObject(a, "/customers/"+url.PathEscape(c.ID), func(c Customer) [][2]string {
			return [][2]string{
				{"id", c.ID}, {"name", c.Name}, {"kind", c.Kind}, {"email", c.ContactEmail},
				{"locale", c.Locale}, {"status", c.Status},
				{"subscriptions", strconv.Itoa(c.Summary.Subscriptions)}, {"services", strconv.Itoa(c.Summary.Services)},
				{"domains", strconv.Itoa(c.Summary.Domains)}, {"users", strconv.Itoa(c.Summary.Users)},
				{"created", when(c.CreatedAt)},
			}
		})
	case "create":
		return customersCreate(a, rest)
	case "delete":
		return customersDelete(a, rest)
	}
	return usageErr("usage: nexus customers list|show|create|delete")
}

// ---- subscriptions ----

func cmdSubscriptions(a *App, args []string) error {
	s, rest := sub(args)
	switch s {
	case "list", "":
		fs, g := a.newFlags("subscriptions list")
		lf := addListFlags(fs)
		customer := fs.String("customer", "", "")
		pos, err := a.parse(fs, g, rest)
		if err != nil {
			return err
		}
		if err := a.need(pos, 0, 0, "subscriptions list [--customer C]"); err != nil {
			return err
		}
		q := url.Values{}
		if *customer != "" {
			c, err := a.resolveCustomer(*customer)
			if err != nil {
				return err
			}
			q.Set("customerId", c.ID)
		}
		return runList(a, "/subscriptions", q, lf, []string{"id", "name", "customer", "plan", "status", "projects"},
			func(s Subscription) []string {
				return []string{s.ID, s.Name, s.CustomerName, s.PlanName, s.Status, strconv.Itoa(s.ProjectCount)}
			})
	case "show":
		fs, g := a.newFlags("subscriptions show")
		pos, err := a.parse(fs, g, rest)
		if err != nil {
			return err
		}
		if err := a.need(pos, 1, 1, "subscriptions show <subscription>"); err != nil {
			return err
		}
		sb, err := a.resolveSubscription(pos[0])
		if err != nil {
			return err
		}
		return showObject(a, "/subscriptions/"+url.PathEscape(sb.ID), func(s Subscription) [][2]string {
			return [][2]string{
				{"id", s.ID}, {"name", s.Name}, {"customer", s.CustomerName}, {"plan", s.PlanName},
				{"status", s.Status}, {"isolation", s.Isolation}, {"security_tier", s.SecurityTier},
				{"projects", strconv.Itoa(s.ProjectCount)}, {"billing", s.BillingStatus}, {"created", when(s.CreatedAt)},
			}
		})
	case "create":
		return subscriptionsCreate(a, rest)
	case "delete":
		return subscriptionsDelete(a, rest)
	}
	return usageErr("usage: nexus subscriptions list|show|create|delete")
}

// ---- projects ----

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
		return projectsDelete(a, rest, false)
	case "purge":
		return projectsDelete(a, rest, true)
	}
	return usageErr("usage: nexus projects list|show|create|delete")
}

func projectRow(p Project) []string {
	return []string{p.ID, p.Name, p.Slug, p.SubscriptionName, p.Status, strconv.Itoa(p.EnvironmentCount)}
}

func projectsList(a *App, args []string) error {
	fs, g := a.newFlags("projects list")
	lf := addListFlags(fs)
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 0, 0, "projects list [--subscription S]"); err != nil {
		return err
	}
	q := url.Values{}
	if a.opts.subscription != "" {
		sb, err := a.resolveSubscription(a.opts.subscription)
		if err != nil {
			return err
		}
		q.Set("subscriptionId", sb.ID)
	}
	return runList(a, "/projects", q, lf, []string{"id", "name", "slug", "subscription", "status", "environments"}, projectRow)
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
	return showObject(a, "/projects/"+url.PathEscape(p.ID), func(p Project) [][2]string {
		return [][2]string{
			{"id", p.ID}, {"name", p.Name}, {"slug", p.Slug}, {"subscription", p.SubscriptionName},
			{"node", p.NodeName}, {"status", p.Status}, {"isolation", p.Isolation},
			{"environments", strconv.Itoa(p.EnvironmentCount)}, {"purge_after", when(p.PurgeAfter)}, {"created", when(p.CreatedAt)},
		}
	})
}

func projectsCreate(a *App, args []string) error {
	fs, g := a.newFlags("projects create")
	iso := fs.String("isolation", "", "")
	slug := fs.String("slug", "", "")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 1, 1, "projects create <name> [--subscription S] [--slug SLUG] [--isolation standard|hardened|dedicated]"); err != nil {
		return err
	}
	var sbID string
	if a.opts.subscription != "" {
		sb, err := a.resolveSubscription(a.opts.subscription)
		if err != nil {
			return err
		}
		sbID = sb.ID
	} else {
		subs, _, err := fetchAll[Subscription](a, "/subscriptions", nil)
		if err != nil {
			return err
		}
		if len(subs) != 1 {
			return usageErr(a.T("err.subscription_required"))
		}
		sbID = subs[0].ID
	}
	body := map[string]any{"name": pos[0]}
	if *slug != "" {
		body["slug"] = *slug
	}
	if *iso != "" {
		body["isolation"] = *iso
	}
	raw, _, err := a.call(http.MethodPost, "/subscriptions/"+url.PathEscape(sbID)+"/projects", body, nil)
	if err != nil {
		return err
	}
	return a.afterJob(raw)
}

// projectsDelete marks a project for deletion (plan, reauth); purge needs a
// second signature (x-approval) which a CLI cannot give.
func projectsDelete(a *App, args []string, purge bool) error {
	name := "projects delete"
	if purge {
		name = "projects purge"
	}
	fs, g := a.newFlags(name)
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 1, 1, name+" <project>"); err != nil {
		return err
	}
	p, err := a.resolveProject(pos[0])
	if err != nil {
		return err
	}
	if purge {
		return a.planned(http.MethodPost, "/projects/"+url.PathEscape(p.ID)+"/purge", nil, planOpts{approval: true})
	}
	return a.planned(http.MethodDelete, "/projects/"+url.PathEscape(p.ID), nil, planOpts{})
}

// ---- environments ----

func cmdEnvs(a *App, args []string) error {
	s, rest := sub(args)
	switch s {
	case "list", "":
		return envsList(a, rest)
	case "show":
		return envsShow(a, rest)
	case "clone":
		return envsClone(a, rest)
	case "promote":
		return envsPromote(a, rest)
	case "purge":
		return envsPurge(a, rest)
	case "delete":
		return envsDelete(a, rest)
	}
	return usageErr("usage: nexus envs list|show|clone|promote")
}

func envRow(e Environment) []string {
	return []string{e.ID, e.Name, e.Kind, e.Branch, e.Status, when(e.CreatedAt)}
}

var envHeader = []string{"id", "name", "kind", "branch", "status", "created"}

func envsList(a *App, args []string) error {
	fs, g := a.newFlags("envs list")
	lf := addListFlags(fs)
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 0, 1, "envs list [project]"); err != nil {
		return err
	}
	if len(pos) == 1 {
		a.opts.project = pos[0]
	}
	if a.opts.project == "" {
		return usageErr(a.T("err.project_required"))
	}
	p, err := a.resolveProject(a.opts.project)
	if err != nil {
		return err
	}
	return runList(a, "/projects/"+url.PathEscape(p.ID)+"/environments", nil, lf, envHeader, envRow)
}

func envsShow(a *App, args []string) error {
	fs, g := a.newFlags("envs show")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 1, 1, "envs show <env|project/env>"); err != nil {
		return err
	}
	e, err := a.resolveEnv(pos[0])
	if err != nil {
		return err
	}
	return showObject(a, "/environments/"+url.PathEscape(e.ID), func(e Environment) [][2]string {
		return [][2]string{
			{"id", e.ID}, {"name", e.Name}, {"kind", e.Kind}, {"branch", e.Branch}, {"cell", e.CellID},
			{"status", e.Status}, {"expires", when(e.ExpiresAt)}, {"purge_after", when(e.PurgeAfter)}, {"created", when(e.CreatedAt)},
		}
	})
}

func envsClone(a *App, args []string) error {
	fs, g := a.newFlags("envs clone")
	name := fs.String("name", "", "")
	kind := fs.String("kind", "staging", "")
	branch := fs.String("branch", "", "")
	noData := fs.Bool("no-data", false, "")
	withData := fs.Bool("with-data", false, "")
	expires := fs.String("expires", "", "")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 1, 1, "envs clone <source-env> --name N [--kind staging|preview] [--branch B] [--with-data|--no-data] [--expires RFC3339]"); err != nil {
		return err
	}
	if *name == "" {
		return usageErr(a.T("err.name_required"))
	}
	if *kind != "staging" && *kind != "preview" {
		return usageErr(a.T("err.kind_invalid"))
	}
	src, err := a.resolveEnv(pos[0])
	if err != nil {
		return err
	}
	body := map[string]any{"kind": *kind, "name": *name, "cloneFromId": src.ID}
	if *branch != "" {
		body["branch"] = *branch
	}
	if *noData {
		body["copyData"] = false
	}
	if *withData {
		body["copyData"] = true
	}
	if *expires != "" {
		body["expiresAt"] = *expires
	}
	return a.planned(http.MethodPost, "/projects/"+url.PathEscape(src.ProjectID)+"/environments", body, planOpts{})
}

func envsPromote(a *App, args []string) error {
	fs, g := a.newFlags("envs promote")
	svcs := fs.String("services", "", "")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 1, 1, "envs promote <env> [--services a,b]"); err != nil {
		return err
	}
	e, err := a.resolveEnv(pos[0])
	if err != nil {
		return err
	}
	body := map[string]any{}
	if *svcs != "" {
		saved := a.opts.env
		a.opts.env = e.ID
		var ids []string
		for _, ref := range strings.Split(*svcs, ",") {
			s, err := a.resolveService(strings.TrimSpace(ref))
			if err != nil {
				return err
			}
			ids = append(ids, s.ID)
		}
		a.opts.env = saved
		body["serviceIds"] = ids
	}
	return a.planned(http.MethodPost, "/environments/"+url.PathEscape(e.ID)+"/promote", body, planOpts{})
}

func envsPurge(a *App, args []string) error {
	fs, g := a.newFlags("envs purge")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 1, 1, "envs purge <env>"); err != nil {
		return err
	}
	e, err := a.resolveEnv(pos[0])
	if err != nil {
		return err
	}
	return a.planned(http.MethodPost, "/environments/"+url.PathEscape(e.ID)+"/purge", nil, planOpts{approval: true})
}

var _ = fmt.Sprint
