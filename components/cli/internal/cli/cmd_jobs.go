package cli

import (
	"fmt"
	"net/http"
	"net/url"
)

func cmdJobs(a *App, args []string) error {
	s, rest := sub(args)
	switch s {
	case "list", "":
		return jobsList(a, rest)
	case "show":
		return jobsShow(a, rest)
	}
	return usageErr("usage: nexus jobs list|show")
}

func jobsList(a *App, args []string) error {
	fs, g := a.newFlags("jobs list")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 0, 1, "jobs list [project]"); err != nil {
		return err
	}
	if len(pos) == 1 {
		a.opts.project = pos[0]
	}
	path := "/jobs"
	if a.opts.project != "" {
		p, err := a.resolveProject(a.opts.project)
		if err != nil {
			return err
		}
		path += "?projectId=" + url.QueryEscape(p.ID)
	}
	var js []Job
	raw, err := a.get(path, &js)
	if err != nil {
		return err
	}
	if a.opts.json {
		a.emitJSON(raw)
		return nil
	}
	rows := make([][]string, 0, len(js))
	for _, j := range js {
		rows = append(rows, []string{j.ID, j.Type, j.Status, when(j.CreatedAt), when(j.FinishedAt)})
	}
	a.table([]string{"id", "type", "status", "created", "finished"}, rows)
	return nil
}

func jobsShow(a *App, args []string) error {
	fs, g := a.newFlags("jobs show")
	wait := fs.Bool("wait", false, "")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 1, 1, "jobs show <jobId> [--wait]"); err != nil {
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
	a.kv(
		[2]string{"id", j.ID},
		[2]string{"type", j.Type},
		[2]string{"status", j.Status},
		[2]string{"error", errText},
		[2]string{"created", when(j.CreatedAt)},
		[2]string{"finished", when(j.FinishedAt)},
	)
	return nil
}

// ---- notifications ----

func cmdNotifications(a *App, args []string) error {
	if s, rest := sub(args); s == "read" {
		return notificationsRead(a, rest)
	}
	fs, g := a.newFlags("notifications")
	unread := fs.Bool("unread", false, "")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 0, 1, "notifications [--unread] | notifications read <id>"); err != nil {
		return err
	}
	path := "/notifications"
	if *unread {
		path += "?unread=true"
	}
	var ns []Notification
	raw, err := a.get(path, &ns)
	if err != nil {
		return err
	}
	if a.opts.json {
		a.emitJSON(raw)
		return nil
	}
	rows := make([][]string, 0, len(ns))
	for _, n := range ns {
		mark := " "
		if n.ReadAt == "" {
			mark = "*"
		}
		rows = append(rows, []string{mark, n.ID, a.T("severity." + n.Severity), when(n.CreatedAt), a.Render(n.Key, n.Params)})
	}
	a.table([]string{"unread", "id", "severity", "created", "message"}, rows)
	return nil
}

func notificationsRead(a *App, args []string) error {
	fs, g := a.newFlags("notifications read")
	pos, err := a.parse(fs, g, args)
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
