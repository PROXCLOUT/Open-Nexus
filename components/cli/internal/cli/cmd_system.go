package cli

import (
	"net/http"
	"strconv"
)

func cmdSystem(a *App, args []string) error {
	s, rest := sub(args)
	switch s {
	case "nodes":
		return systemNodes(a, rest)
	case "cells":
		return systemCells(a, rest)
	case "audit":
		return systemAudit(a, rest)
	case "updates":
		return systemUpdates(a, rest)
	}
	return usageErr("usage: nexus system nodes|cells|audit|updates")
}

func systemNodes(a *App, args []string) error {
	fs, g := a.newFlags("system nodes")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 0, 0, "system nodes"); err != nil {
		return err
	}
	var ns []Node
	raw, err := a.get("/system/nodes", &ns)
	if err != nil {
		return err
	}
	if a.opts.json {
		a.emitJSON(raw)
		return nil
	}
	rows := make([][]string, 0, len(ns))
	for _, n := range ns {
		rows = append(rows, []string{n.Name, n.Version, n.Channel, n.Backend, yesNo(a, n.Healthy), strconv.Itoa(n.Cells)})
	}
	a.table([]string{"name", "version", "channel", "backend", "healthy", "cells"}, rows)
	return nil
}

func systemCells(a *App, args []string) error {
	fs, g := a.newFlags("system cells")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 0, 0, "system cells"); err != nil {
		return err
	}
	var cs []Cell
	raw, err := a.get("/system/cells", &cs)
	if err != nil {
		return err
	}
	if a.opts.json {
		a.emitJSON(raw)
		return nil
	}
	rows := make([][]string, 0, len(cs))
	for _, c := range cs {
		rows = append(rows, []string{c.Name, c.Isolation, c.Desired, c.Actual, yesNo(a, c.Drift)})
	}
	a.table([]string{"name", "isolation", "desired", "actual", "drift"}, rows)
	return nil
}

func systemAudit(a *App, args []string) error {
	fs, g := a.newFlags("system audit")
	limit := fs.Int("limit", 100, "")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 0, 0, "system audit [--limit N]"); err != nil {
		return err
	}
	if *limit < 1 || *limit > 500 {
		return usageErr(a.T("err.limit_range"))
	}
	var es []AuditEntry
	raw, err := a.get("/system/audit?limit="+strconv.Itoa(*limit), &es)
	if err != nil {
		return err
	}
	if a.opts.json {
		a.emitJSON(raw)
		return nil
	}
	rows := make([][]string, 0, len(es))
	for _, e := range es {
		rows = append(rows, []string{when(e.At), e.Actor, e.Action, e.Target})
	}
	a.table([]string{"time", "actor", "action", "target"}, rows)
	return nil
}

func systemUpdates(a *App, args []string) error {
	s, rest := sub(args)
	switch s {
	case "", "status":
		return updatesShow(a, rest, "status", http.MethodGet, "/system/updates", nil)
	case "check":
		return updatesShow(a, rest, "check", http.MethodPost, "/system/updates/check", nil)
	case "channel":
		return updatesChannel(a, rest)
	case "apply":
		return updatesApply(a, rest)
	}
	return usageErr("usage: nexus system updates [check|channel <stable|candidate|edge>|apply]")
}

func updatesShow(a *App, args []string, name, method, path string, body any) error {
	fs, g := a.newFlags("system updates " + name)
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 0, 0, "system updates "+name); err != nil {
		return err
	}
	return a.fetchUpdateStatus(method, path, body)
}

func (a *App) fetchUpdateStatus(method, path string, body any) error {
	var st UpdateStatus
	raw, _, err := a.call(method, path, body, &st)
	if err != nil {
		return err
	}
	if a.opts.json {
		a.emitJSON(raw)
		return nil
	}
	feed := ""
	if st.FeedValid != nil {
		feed = yesNo(a, *st.FeedValid)
	}
	avail := a.T("update.none_available")
	if st.Available != nil {
		avail = st.Available.Version
		if st.Available.Security {
			avail += " (" + a.T("val.security") + ")"
		}
	}
	a.kv(
		[2]string{"current", st.Current},
		[2]string{"channel", st.Channel},
		[2]string{"available", avail},
		[2]string{"last_checked", when(st.LastCheckedAt)},
		[2]string{"feed_valid", feed},
	)
	return nil
}

func updatesChannel(a *App, args []string) error {
	fs, g := a.newFlags("system updates channel")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 1, 1, "system updates channel <stable|candidate|edge>"); err != nil {
		return err
	}
	switch pos[0] {
	case "stable", "candidate", "edge":
	default:
		return usageErr(a.T("err.channel_invalid", "channel", pos[0]))
	}
	return a.fetchUpdateStatus(http.MethodPut, "/system/updates/channel", map[string]string{"channel": pos[0]})
}

func updatesApply(a *App, args []string) error {
	fs, g := a.newFlags("system updates apply")
	noWait := fs.Bool("no-wait", false, "")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 0, 0, "system updates apply [--yes] [--no-wait]"); err != nil {
		return err
	}
	// The contract requires `version` with confirm: take it from the plan
	// the user just saw, so the confirmed version is the reviewed one.
	return a.planned(http.MethodPost, "/system/updates/apply", nil, *noWait, func(p Plan) map[string]any {
		for _, s := range p.Steps {
			if s.Key == "plan.apply_update" {
				if v, ok := s.Params["version"].(string); ok {
					return map[string]any{"version": v}
				}
			}
		}
		return nil
	})
}
