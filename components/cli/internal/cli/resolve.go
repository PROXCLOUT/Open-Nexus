package cli

import (
	"fmt"
	"net/url"
	"strings"
)

// pick finds ref among items: an exact id wins, then a unique case-insensitive name.
func pick[T any](a *App, kind, ref string, items []T, id func(T) string, names func(T) []string, hint string) (T, error) {
	var zero T
	for _, it := range items {
		if id(it) == ref {
			return it, nil
		}
	}
	var hits []T
	for _, it := range items {
		for _, n := range names(it) {
			if strings.EqualFold(n, ref) {
				hits = append(hits, it)
				break
			}
		}
	}
	switch len(hits) {
	case 1:
		return hits[0], nil
	case 0:
		return zero, fmt.Errorf("%s", a.T("err.not_found", "kind", kind, "ref", ref))
	}
	ids := make([]string, len(hits))
	for i, h := range hits {
		ids[i] = id(h)
	}
	return zero, fmt.Errorf("%s", a.T("err.ambiguous", "kind", kind, "ref", ref, "ids", strings.Join(ids, ", "), "hint", hint))
}

func (a *App) resolveSubscription(ref string) (Subscription, error) {
	items, _, err := fetchAll[Subscription](a, "/subscriptions", nil)
	if err != nil {
		return Subscription{}, err
	}
	return pick(a, a.T("kind.subscription"), ref, items,
		func(s Subscription) string { return s.ID },
		func(s Subscription) []string { return []string{s.Name} }, "")
}

func (a *App) resolveCustomer(ref string) (Customer, error) {
	items, _, err := fetchAll[Customer](a, "/customers", nil)
	if err != nil {
		return Customer{}, err
	}
	return pick(a, a.T("kind.customer"), ref, items,
		func(c Customer) string { return c.ID },
		func(c Customer) []string { return []string{c.Name} }, "")
}

// resolveProject accepts id, slug or name; --subscription narrows the search.
func (a *App) resolveProject(ref string) (Project, error) {
	q := url.Values{}
	if a.opts.subscription != "" {
		s, err := a.resolveSubscription(a.opts.subscription)
		if err != nil {
			return Project{}, err
		}
		q.Set("subscriptionId", s.ID)
	}
	items, _, err := fetchAll[Project](a, "/projects", q)
	if err != nil {
		return Project{}, err
	}
	return pick(a, a.T("kind.project"), ref, items,
		func(p Project) string { return p.ID },
		func(p Project) []string { return []string{p.Slug, p.Name} }, a.T("hint.scope_flags"))
}

// scopeProjects returns the project named by --project, else all projects.
func (a *App) scopeProjects() ([]Project, error) {
	if a.opts.project != "" {
		p, err := a.resolveProject(a.opts.project)
		if err != nil {
			return nil, err
		}
		return []Project{p}, nil
	}
	q := url.Values{}
	if a.opts.subscription != "" {
		s, err := a.resolveSubscription(a.opts.subscription)
		if err != nil {
			return nil, err
		}
		q.Set("subscriptionId", s.ID)
	}
	ps, _, err := fetchAll[Project](a, "/projects", q)
	return ps, err
}

// resolveEnv accepts an id, "project/env", or an environment name or kind
// (production, staging, preview) within --project (or all projects).
func (a *App) resolveEnv(ref string) (Environment, error) {
	if i := strings.Index(ref, "/"); i > 0 {
		a.opts.project, ref = ref[:i], ref[i+1:]
	}
	ps, err := a.scopeProjects()
	if err != nil {
		return Environment{}, err
	}
	var all []Environment
	for _, p := range ps {
		es, _, err := fetchAll[Environment](a, "/projects/"+url.PathEscape(p.ID)+"/environments", nil)
		if err != nil {
			return Environment{}, err
		}
		all = append(all, es...)
	}
	return pick(a, a.T("kind.environment"), ref, all,
		func(e Environment) string { return e.ID },
		func(e Environment) []string { return []string{e.Name, e.Kind} }, a.T("hint.scope_flags"))
}

// scopeQuery builds list filters from --subscription/--project/--env.
func (a *App) scopeQuery() (url.Values, error) {
	q := url.Values{}
	switch {
	case a.opts.env != "":
		e, err := a.resolveEnv(a.opts.env)
		if err != nil {
			return nil, err
		}
		q.Set("environmentId", e.ID)
	case a.opts.project != "":
		p, err := a.resolveProject(a.opts.project)
		if err != nil {
			return nil, err
		}
		q.Set("projectId", p.ID)
	case a.opts.subscription != "":
		s, err := a.resolveSubscription(a.opts.subscription)
		if err != nil {
			return nil, err
		}
		q.Set("subscriptionId", s.ID)
	}
	return q, nil
}

func (a *App) resolveService(ref string) (Service, error) {
	q, err := a.scopeQuery()
	if err != nil {
		return Service{}, err
	}
	items, _, err := fetchAll[Service](a, "/services", q)
	if err != nil {
		return Service{}, err
	}
	return pick(a, a.T("kind.service"), ref, items,
		func(s Service) string { return s.ID },
		func(s Service) []string { return []string{s.Name} }, a.T("hint.scope_flags"))
}

func (a *App) resolveDomain(ref string) (Domain, error) {
	q, err := a.scopeQuery()
	if err != nil {
		return Domain{}, err
	}
	items, _, err := fetchAll[Domain](a, "/domains", q)
	if err != nil {
		return Domain{}, err
	}
	return pick(a, a.T("kind.domain"), ref, items,
		func(d Domain) string { return d.ID },
		func(d Domain) []string { return []string{d.Hostname} }, a.T("hint.scope_flags"))
}

func (a *App) resolveBackup(ref string) (Backup, error) {
	q, err := a.scopeQuery()
	if err != nil {
		return Backup{}, err
	}
	items, _, err := fetchAll[Backup](a, "/backups", q)
	if err != nil {
		return Backup{}, err
	}
	return pick(a, a.T("kind.backup"), ref, items,
		func(b Backup) string { return b.ID },
		func(b Backup) []string { return []string{b.Label} }, a.T("hint.scope_flags"))
}

func (a *App) resolveToken(ref string) (APIToken, error) {
	items, _, err := fetchAll[APIToken](a, "/me/tokens", nil)
	if err != nil {
		return APIToken{}, err
	}
	return pick(a, a.T("kind.token"), ref, items,
		func(t APIToken) string { return t.ID },
		func(t APIToken) []string { return []string{t.Name} }, "")
}
