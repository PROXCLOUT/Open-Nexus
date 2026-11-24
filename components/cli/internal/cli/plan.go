package cli

import (
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"sort"
	"strings"
	"time"
)

const jobTimeout = 15 * time.Minute

// planOpts tune planned().
type planOpts struct {
	// approval marks operations with x-approval (second signature): the CLI
	// shows the plan, then refuses and points to the panel.
	approval bool
	// extra adds fields (e.g. version) from the reviewed plan to the confirmation.
	extra func(Plan) map[string]any
}

// planned implements "plan, then confirm": the first call goes without
// `confirm`, the plan is shown, and only after consent the call is repeated
// with confirm:true.
func (a *App) planned(method, path string, body map[string]any, o planOpts) error {
	if body == nil {
		body = map[string]any{}
	}
	raw, status, err := a.call(method, path, body, nil)
	if err != nil {
		return err
	}
	if status == http.StatusAccepted { // server executed without a plan step
		return a.afterJob(raw)
	}
	if status == http.StatusNoContent || len(strings.TrimSpace(string(raw))) == 0 {
		a.done(nil)
		return nil
	}
	var plan Plan
	if err := json.Unmarshal(raw, &plan); err != nil {
		return fmt.Errorf("%s: %w", a.T("err.bad_response"), err)
	}
	a.printPlan(plan)
	if o.approval {
		return usageErr(a.T("err.approval_required"))
	}
	if !a.opts.yes {
		if !a.StdinTTY() {
			return usageErr(a.T("err.confirm_required"))
		}
		if !a.askConfirm() {
			return &exitError{ExitAborted, a.T("confirm.aborted")}
		}
	}
	confirmed := map[string]any{}
	for k, v := range body {
		confirmed[k] = v
	}
	confirmed["confirm"] = true
	if o.extra != nil {
		for k, v := range o.extra(plan) {
			confirmed[k] = v
		}
	}
	raw, _, err = a.call(method, path, confirmed, nil)
	if err != nil {
		var pe *APIError
		if errors.As(err, &pe) && pe.Code == "approval.required" {
			return usageErr(a.T("err.approval_required"))
		}
		return err
	}
	return a.afterJob(raw)
}

// printPlan writes the localized plan to stderr (stdout stays machine-readable).
func (a *App) printPlan(p Plan) {
	fmt.Fprintln(a.Stderr, a.T("plan.intro"))
	hasImpactStep := false
	for _, s := range p.Steps {
		if s.Key == "plan.impact" {
			hasImpactStep = true
		}
		fmt.Fprintln(a.Stderr, "  - "+clean(a.Render(s.Key, s.Params)))
	}
	if p.Impact != nil && !hasImpactStep {
		fmt.Fprintln(a.Stderr, "  - "+clean(a.renderImpact(*p.Impact)))
	}
	if p.Destructive {
		fmt.Fprintln(a.Stderr, a.T("plan.destructive_warning"))
	}
}

// renderImpact explains what is lost when restoring (only measurable numbers).
func (a *App) renderImpact(i PlanImpact) string {
	var parts []string
	add := func(n *int, key string) {
		if n != nil {
			parts = append(parts, a.T(key, "n", *n))
		}
	}
	add(i.ChangedFiles, "impact.changed_files")
	add(i.NewFiles, "impact.new_files")
	add(i.RemovedFiles, "impact.removed_files")
	add(i.NewDatabaseRows, "impact.new_rows")
	since := i.Since
	if t, ok := parseTime(since); ok {
		since = formatTime(t)
	}
	if len(parts) == 0 {
		return a.T("impact.unknown", "since", since)
	}
	return a.T("impact.lost", "since", since, "list", strings.Join(parts, ", "))
}

var yesAnswers = map[string]bool{"j": true, "ja": true, "y": true, "yes": true, "o": true, "oui": true, "s": true, "si": true, "sí": true}

func (a *App) askConfirm() bool {
	fmt.Fprint(a.Stderr, a.T("confirm.prompt")+" ")
	line, err := a.reader().ReadString('\n')
	if err != nil && line == "" {
		fmt.Fprintln(a.Stderr)
		return false
	}
	return yesAnswers[strings.ToLower(strings.TrimSpace(line))]
}

// afterJob handles a 202 JobAccepted response: wait (default) or print and return.
func (a *App) afterJob(raw []byte) error {
	var job Job
	if err := json.Unmarshal(raw, &job); err != nil || job.ID == "" {
		return fmt.Errorf("%s", a.T("err.bad_response"))
	}
	if a.opts.noWait {
		if a.opts.json {
			a.emitJSON(raw)
		} else if a.opts.quiet {
			fmt.Fprintln(a.Stdout, job.ID)
		} else {
			fmt.Fprintln(a.Stdout, a.T("job.started", "id", job.ID))
		}
		return nil
	}
	return a.waitJob(job, raw)
}

func isDone(s string) bool { return s == "succeeded" || s == "failed" || s == "canceled" }

// waitJob polls the job until it ends. Failed jobs yield exit code 4.
func (a *App) waitJob(job Job, raw []byte) error {
	if !isDone(job.Status) {
		fmt.Fprintln(a.Stderr, a.T("job.waiting", "id", job.ID))
	}
	deadline := time.Now().Add(jobTimeout)
	for !isDone(job.Status) {
		if time.Now().After(deadline) {
			return fmt.Errorf("%s", a.T("err.timeout", "id", job.ID))
		}
		a.Sleep(a.Ctx, a.PollInterval)
		if err := a.Ctx.Err(); err != nil {
			return err
		}
		var err error
		id := job.ID
		job = Job{}
		raw, err = a.get("/jobs/"+id, &job)
		if err != nil {
			return err
		}
	}
	return a.finishJob(job, raw)
}

func (a *App) finishJob(job Job, raw []byte) error {
	if a.opts.json {
		a.emitJSON(raw)
	}
	if job.Status != "succeeded" {
		reason := a.T("job.unknown_error")
		if job.Error != nil {
			reason = a.Render(job.Error.Code, job.Error.Params)
		}
		return &exitError{ExitJobFail, a.T("job.failed", "id", job.ID, "error", clean(reason))}
	}
	if a.opts.json {
		return nil
	}
	if a.opts.quiet {
		id := job.ID
		if job.Resource != nil && job.Resource.ID != "" {
			id = job.Resource.ID
		}
		fmt.Fprintln(a.Stdout, id)
		a.printSecrets(job, a.Stderr)
		return nil
	}
	if job.Resource != nil && job.Resource.ID != "" {
		fmt.Fprintln(a.Stdout, a.T("job.succeeded_resource", "id", job.ID, "type", job.Resource.Type, "resource", job.Resource.ID))
	} else {
		fmt.Fprintln(a.Stdout, a.T("job.succeeded", "id", job.ID))
	}
	a.printSecrets(job, a.Stdout)
	return nil
}

// printSecrets prints one-time credentials from a finished job.
func (a *App) printSecrets(job Job, w io.Writer) {
	if secrets, ok := job.Result["secrets"].(map[string]any); ok && len(secrets) > 0 {
		fmt.Fprintln(w, a.T("job.secrets_once"))
		keys := make([]string, 0, len(secrets))
		for k := range secrets {
			keys = append(keys, k)
		}
		sort.Strings(keys)
		for _, k := range keys {
			fmt.Fprintf(w, "  %s=%s\n", clean(k), clean(formatValue(secrets[k])))
		}
	}
}

// readLine reads one line without the trailing newline.
func readLine(r interface{ ReadString(byte) (string, error) }) (string, error) {
	s, err := r.ReadString('\n')
	if err != nil && (!errors.Is(err, io.EOF) || s == "") {
		return "", err
	}
	return strings.TrimRight(s, "\r\n"), nil
}
