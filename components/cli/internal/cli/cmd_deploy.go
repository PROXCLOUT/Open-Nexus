package cli

import (
	"fmt"
	"net/http"
	"net/url"
	"strconv"
	"strings"
)

func cmdDeploy(a *App, args []string) error {
	fs, g := a.newFlags("deploy")
	ref := fs.String("ref", "", "")
	noWait := fs.Bool("no-wait", false, "")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 1, 1, "deploy <site> [--ref REF] [--no-wait]"); err != nil {
		return err
	}
	site, err := a.resolveSite(pos[0])
	if err != nil {
		return err
	}
	body := map[string]any{}
	if *ref != "" {
		body["ref"] = *ref
	}
	raw, _, err := a.call(http.MethodPost, "/sites/"+site.ID+"/deployments", body, nil)
	if err != nil {
		return err
	}
	return a.afterJob(raw, *noWait)
}

func cmdDeployments(a *App, args []string) error {
	fs, g := a.newFlags("deployments")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 1, 1, "deployments <site>"); err != nil {
		return err
	}
	site, err := a.resolveSite(pos[0])
	if err != nil {
		return err
	}
	var ds []Deployment
	raw, err := a.get("/sites/"+site.ID+"/deployments", &ds)
	if err != nil {
		return err
	}
	if a.opts.json {
		a.emitJSON(raw)
		return nil
	}
	rows := make([][]string, 0, len(ds))
	for _, d := range ds {
		rows = append(rows, []string{d.ID, d.Status, d.Ref, short(d.Revision), when(d.CreatedAt), when(d.FinishedAt)})
	}
	a.table([]string{"id", "status", "ref", "revision", "created", "finished"}, rows)
	return nil
}

func short(s string) string {
	if len(s) > 12 {
		return s[:12]
	}
	return s
}

func cmdRollback(a *App, args []string) error {
	fs, g := a.newFlags("rollback")
	noWait := fs.Bool("no-wait", false, "")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 2, 2, "rollback <site> <deploymentId> [--yes] [--no-wait]"); err != nil {
		return err
	}
	site, err := a.resolveSite(pos[0])
	if err != nil {
		return err
	}
	return a.planned(http.MethodPost, "/sites/"+site.ID+"/rollback", map[string]any{"deploymentId": pos[1]}, *noWait, nil)
}

// ---- logs ----

func cmdLogs(a *App, args []string) error {
	fs, g := a.newFlags("logs")
	n := fs.Int("n", 200, "")
	fs.IntVar(n, "lines", 200, "")
	follow := fs.Bool("f", false, "")
	fs.BoolVar(follow, "follow", false, "")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 1, 1, "logs <site> [-n 200] [-f]"); err != nil {
		return err
	}
	if *n < 1 || *n > 1000 {
		return usageErr(a.T("err.lines_range"))
	}
	site, err := a.resolveSite(pos[0])
	if err != nil {
		return err
	}
	fetch := func(lines int) ([]LogLine, []byte, error) {
		var ls []LogLine
		raw, err := a.get("/sites/"+site.ID+"/logs?lines="+url.QueryEscape(strconv.Itoa(lines)), &ls)
		return ls, raw, err
	}
	ls, raw, err := fetch(*n)
	if err != nil {
		return err
	}
	if a.opts.json && !*follow {
		a.emitJSON(raw)
		return nil
	}
	a.printLogs(ls)
	if !*follow {
		return nil
	}
	prev := ls
	for {
		a.Sleep(a.Ctx, a.LogInterval)
		if a.Ctx.Err() != nil {
			return nil // Ctrl+C ends following normally
		}
		cur, _, err := fetch(*n)
		if err != nil {
			return err
		}
		a.printLogs(newLines(prev, cur))
		prev = cur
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
