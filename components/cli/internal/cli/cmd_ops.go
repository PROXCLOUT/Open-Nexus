package cli

import (
	"fmt"
	"net/http"
	"net/url"
	"strconv"
	"strings"
	"time"
)

// ---- jobs ----

func cmdJobs(a *App, args []string) error {
	s, rest := sub(args)
	switch s {
	case "list", "":
		fs, g := a.newFlags("jobs list")
		lf := addListFlags(fs)
		status := fs.String("status", "", "")
		typ := fs.String("type", "", "")
		pos, err := a.parse(fs, g, rest)
		if err != nil {
			return err
		}
		if err := a.need(pos, 0, 0, "jobs list [--status S] [--type T] [--subscription S]"); err != nil {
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
		if *status != "" {
			q.Set("status", *status)
		}
		if *typ != "" {
			q.Set("type", *typ)
		}
		return runList(a, "/jobs", q, lf, []string{"id", "type", "status", "created", "finished"},
			func(j Job) []string { return []string{j.ID, j.Type, j.Status, when(j.CreatedAt), when(j.FinishedAt)} })
	case "show", "wait":
		fs, g := a.newFlags("jobs " + s)
		wait := fs.Bool("wait", s == "wait", "")
		pos, err := a.parse(fs, g, rest)
		if err != nil {
			return err
		}
		if err := a.need(pos, 1, 1, "jobs "+s+" <jobId>"); err != nil {
			return err
		}
		var j Job
		raw, err := a.get("/jobs/"+url.PathEscape(pos[0]), &j)
		if err != nil {
			return err
		}
		if *wait {
			return a.waitJob(j, raw)
		}
		if a.opts.json {
			a.emitJSON(raw)
			return nil
		}
		errText := ""
		if j.Error != nil {
			errText = a.Render(j.Error.Code, j.Error.Params)
		}
		res := ""
		if j.Resource != nil {
			res = j.Resource.Type + " " + j.Resource.ID
		}
		a.kv(
			[2]string{"id", j.ID}, [2]string{"type", j.Type}, [2]string{"status", j.Status},
			[2]string{"resource", res}, [2]string{"error", errText},
			[2]string{"created", when(j.CreatedAt)}, [2]string{"finished", when(j.FinishedAt)},
		)
		return nil
	}
	return usageErr("usage: nexus jobs list|show|wait")
}

// ---- notifications ----

func cmdNotifications(a *App, args []string) error {
	if s, rest := sub(args); s == "read-all" {
		fs, g := a.newFlags("notifications read-all")
		if _, err := a.parse(fs, g, rest); err != nil {
			return err
		}
		return notificationsReadAll(a)
	}
	if s, rest := sub(args); s == "read" {
		fs, g := a.newFlags("notifications read")
		pos, err := a.parse(fs, g, rest)
		if err != nil {
			return err
		}
		if err := a.need(pos, 1, 1, "notifications read <id>"); err != nil {
			return err
		}
		if _, _, err := a.call(http.MethodPost, "/notifications/"+url.PathEscape(pos[0])+"/read", nil, nil); err != nil {
			return err
		}
		if !a.opts.json {
			fmt.Fprintln(a.Stdout, a.T("notification.marked_read"))
		}
		return nil
	}
	fs, g := a.newFlags("notifications")
	lf := addListFlags(fs)
	unread := fs.Bool("unread", false, "")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 0, 0, "notifications [--unread] | notifications read <id>"); err != nil {
		return err
	}
	q := url.Values{}
	if *unread {
		q.Set("unread", "true")
	}
	return runList(a, "/notifications", q, lf, []string{"unread", "id", "severity", "created", "message"},
		func(n Notification) []string {
			mark := " "
			if n.ReadAt == "" {
				mark = "*"
			}
			return []string{mark, n.ID, a.T("severity." + n.Severity), when(n.CreatedAt), a.Render(n.Key, n.Params)}
		})
}

// ---- system (operator) ----

func cmdSystem(a *App, args []string) error {
	s, rest := sub(args)
	switch s {
	case "nodes":
		fs, g := a.newFlags("system nodes")
		lf := addListFlags(fs)
		pos, err := a.parse(fs, g, rest)
		if err != nil {
			return err
		}
		if err := a.need(pos, 0, 0, "system nodes"); err != nil {
			return err
		}
		return runList(a, "/system/nodes", nil, lf, []string{"name", "status", "roles", "version", "channel", "healthy", "cells"},
			func(n Node) []string {
				h := ""
				if n.Healthy != nil {
					h = yesNo(a, *n.Healthy)
				}
				return []string{n.Name, n.Status, strings.Join(n.Roles, ","), n.Version, n.Channel, h, strconv.Itoa(n.Cells)}
			})
	case "cells":
		fs, g := a.newFlags("system cells")
		lf := addListFlags(fs)
		drift := fs.Bool("drift", false, "")
		pos, err := a.parse(fs, g, rest)
		if err != nil {
			return err
		}
		if err := a.need(pos, 0, 0, "system cells [--drift]"); err != nil {
			return err
		}
		q := url.Values{}
		if *drift {
			q.Set("drift", "true")
		}
		return runList(a, "/system/cells", q, lf, []string{"name", "desired", "actual", "drift", "isolation"},
			func(c Cell) []string {
				return []string{c.Name, c.Desired, c.Actual, yesNo(a, c.Drift), c.Isolation}
			})
	case "updates":
		return systemUpdates(a, rest)
	}
	return usageErr("usage: nexus system nodes|cells|updates")
}

func systemUpdates(a *App, args []string) error {
	s, rest := sub(args)
	switch s {
	case "", "status":
		return updatesShow(a, rest, "status", http.MethodGet, "/system/updates", nil)
	case "check":
		return updatesShow(a, rest, "check", http.MethodPost, "/system/updates/check", nil)
	case "channel":
		fs, g := a.newFlags("system updates channel")
		pos, err := a.parse(fs, g, rest)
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
	case "apply":
		fs, g := a.newFlags("system updates apply")
		pos, err := a.parse(fs, g, rest)
		if err != nil {
			return err
		}
		if err := a.need(pos, 0, 0, "system updates apply [--yes] [--no-wait]"); err != nil {
			return err
		}
		// `version` is required with confirm: take it from the plan the
		// user just saw, so the confirmed version is the reviewed one.
		return a.planned(http.MethodPost, "/system/updates/apply", nil, planOpts{extra: func(p Plan) map[string]any {
			for _, st := range p.Steps {
				if st.Key == "plan.apply_update" {
					if v, ok := st.Params["version"].(string); ok {
						return map[string]any{"version": v}
					}
				}
			}
			return nil
		}})
	case "postpone":
		fs, g := a.newFlags("system updates postpone")
		until := fs.String("until", "", "")
		reason := fs.String("reason", "", "")
		cancel := fs.Bool("cancel", false, "")
		pos, err := a.parse(fs, g, rest)
		if err != nil {
			return err
		}
		if err := a.need(pos, 0, 0, "system updates postpone --until 7d|RFC3339 [--reason R] | --cancel"); err != nil {
			return err
		}
		if *cancel {
			return a.fetchUpdateStatus(http.MethodDelete, "/system/updates/postpone", nil)
		}
		ts, ok := parseSince("", time.Now())
		if m := durationRe.FindStringSubmatch(*until); m != nil {
			n, _ := strconv.Atoi(m[1])
			unit := map[string]time.Duration{"s": time.Second, "m": time.Minute, "h": time.Hour, "d": 24 * time.Hour}[m[2]]
			ts, ok = time.Now().Add(time.Duration(n)*unit).UTC().Format(time.RFC3339), true
		} else if _, err := time.Parse(time.RFC3339, *until); err == nil {
			ts, ok = *until, true
		}
		if !ok || ts == "" {
			return usageErr(a.T("err.until_invalid"))
		}
		body := map[string]any{"until": ts}
		if *reason != "" {
			body["reason"] = *reason
		}
		return a.fetchUpdateStatus(http.MethodPost, "/system/updates/postpone", body)
	}
	return usageErr("usage: nexus system updates [check|channel <c>|apply|postpone]")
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
		[2]string{"postponed", when(st.PostponedUntil)},
		[2]string{"last_checked", when(st.LastCheckedAt)},
		[2]string{"feed_valid", feed},
	)
	return nil
}

// ---- audit (operator) ----

func cmdAudit(a *App, args []string) error {
	fs, g := a.newFlags("audit")
	lf := addListFlags(fs)
	action := fs.String("action", "", "")
	severity := fs.String("severity", "", "")
	category := fs.String("category", "", "")
	from := fs.String("from", "", "")
	to := fs.String("to", "", "")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 0, 0, "audit [--action A*] [--severity S] [--category C] [--from T] [--to T]"); err != nil {
		return err
	}
	q := url.Values{}
	for k, v := range map[string]string{"action": *action, "severity": *severity, "category": *category, "from": *from, "to": *to} {
		if v != "" {
			q.Set(k, v)
		}
	}
	if a.opts.subscription != "" {
		sb, err := a.resolveSubscription(a.opts.subscription)
		if err != nil {
			return err
		}
		q.Set("subscriptionId", sb.ID)
	}
	if lf.page == 0 && lf.perPage == 0 {
		lf.perPage = 50 // newest first: one page is the useful default
	}
	return runList(a, "/system/audit", q, lf, []string{"time", "severity", "actor", "action", "result", "target"},
		func(e AuditEvent) []string {
			target := ""
			if e.Resource != nil {
				target = e.Resource.Type + " " + e.Resource.ID
			}
			return []string{when(e.Timestamp), e.Severity, e.Actor.Type + ":" + e.Actor.ID, e.Action, e.Result, target}
		})
}

// ---- docs ----

func cmdDocs(a *App, args []string) error {
	fs, g := a.newFlags("docs")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 0, 0, "docs"); err != nil {
		return err
	}
	server, _ := a.effective()
	if server == "" {
		return usageErr(a.T("err.no_server"))
	}
	o := origin(server)
	if a.opts.json {
		a.emitValue(map[string]string{"docs": o + "/docs", "llms": o + "/llms.txt"})
		return nil
	}
	fmt.Fprintln(a.Stdout, o+"/docs")
	fmt.Fprintln(a.Stdout, o+"/llms.txt")
	return nil
}
