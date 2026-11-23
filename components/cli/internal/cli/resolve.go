package cli

import (
	"fmt"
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

func (a *App) listProjects() ([]Project, []byte, error) {
	var ps []Project
	raw, err := a.get("/projects", &ps)
	return ps, raw, err
}

func (a *App) resolveProject(ref string) (Project, error) {
	ps, _, err := a.listProjects()
	if err != nil {
		return Project{}, err
	}
	return pick(a, a.T("kind.project"), ref, ps,
		func(p Project) string { return p.ID },
		func(p Project) []string { return []string{p.Slug, p.Name} }, "")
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
	ps, _, err := a.listProjects()
	return ps, err
}

// resolveSite accepts an id or a site name; names are searched across all
// projects (or only --project) and must be unambiguous.
func (a *App) resolveSite(ref string) (Site, error) {
	ps, err := a.scopeProjects()
	if err != nil {
		return Site{}, err
	}
	var all []Site
	for _, p := range ps {
		var ss []Site
		if _, err := a.get("/projects/"+p.ID+"/sites", &ss); err != nil {
			return Site{}, err
		}
		all = append(all, ss...)
	}
	return pick(a, a.T("kind.site"), ref, all,
		func(s Site) string { return s.ID },
		func(s Site) []string { return []string{s.Name} }, a.T("hint.project_flag"))
}

// resolveDomain accepts a domain id or hostname.
func (a *App) resolveDomain(ref string) (Domain, error) {
	ps, err := a.scopeProjects()
	if err != nil {
		return Domain{}, err
	}
	var all []Domain
	for _, p := range ps {
		var ds []Domain
		if _, err := a.get("/projects/"+p.ID+"/domains", &ds); err != nil {
			return Domain{}, err
		}
		all = append(all, ds...)
	}
	return pick(a, a.T("kind.domain"), ref, all,
		func(d Domain) string { return d.ID },
		func(d Domain) []string { return []string{d.Hostname} }, "")
}
