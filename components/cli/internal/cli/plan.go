package cli

import (
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"strings"
	"time"
)

const jobTimeout = 15 * time.Minute

// planned implements "plan, then confirm": the first call goes without
// `confirm`, the plan is shown, and only after consent the call is repeated
// with confirm:true. extra may add fields (e.g. version) from the plan.
func (a *App) planned(method, path string, body map[string]any, noWait bool, extra func(Plan) map[string]any) error {
	if body == nil {
		body = map[string]any{}
	}
	raw, status, err := a.call(method, path, body, nil)
	if err != nil {
		return err
	}
	if status == http.StatusAccepted { // server executed without a plan step
		return a.afterJob(raw, noWait)
	}
	var plan Plan
	if err := json.Unmarshal(raw, &plan); err != nil {
		return fmt.Errorf("%s: %w", a.T("err.bad_response"), err)
	}
	a.printPlan(plan)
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
	if extra != nil {
		for k, v := range extra(plan) {
			confirmed[k] = v
		}
	}
	raw, _, err = a.call(method, path, confirmed, nil)
	if err != nil {
		return err
	}
	return a.afterJob(raw, noWait)
}

// printPlan writes the localized plan to stderr (stdout stays machine-readable).
func (a *App) printPlan(p Plan) {
	fmt.Fprintln(a.Stderr, a.T("plan.intro"))
	for _, s := range p.Steps {
		fmt.Fprintln(a.Stderr, "  - "+clean(a.Render(s.Key, s.Params)))
	}
	if p.Destructive {
		fmt.Fprintln(a.Stderr, a.T("plan.destructive_warning"))
	}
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

// afterJob handles a 202 Job response: wait (default) or print and return.
func (a *App) afterJob(raw []byte, noWait bool) error {
	var job Job
	if err := json.Unmarshal(raw, &job); err != nil || job.ID == "" {
		return fmt.Errorf("%s", a.T("err.bad_response"))
	}
	if noWait {
		if a.opts.json {
			a.emitJSON(raw)
		} else {
			fmt.Fprintln(a.Stdout, a.T("job.started", "id", job.ID))
		}
		return nil
	}
	return a.waitJob(job, raw)
}

func isDone(s string) bool { return s == "succeeded" || s == "failed" }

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
		raw, err = a.get("/jobs/"+job.ID, &job)
		if err != nil {
			return err
		}
	}
	if a.opts.json {
		a.emitJSON(raw)
	}
	if job.Status == "failed" {
		reason := a.T("job.unknown_error")
		if job.Error != nil {
			reason = a.Render(job.Error.Code, job.Error.Params)
		}
		return &exitError{ExitJobFail, a.T("job.failed", "id", job.ID, "error", clean(reason))}
	}
	if !a.opts.json {
		fmt.Fprintln(a.Stdout, a.T("job.succeeded", "id", job.ID))
	}
	return nil
}

// readLine reads one line without the trailing newline.
func readLine(r interface{ ReadString(byte) (string, error) }) (string, error) {
	s, err := r.ReadString('\n')
	if err != nil && (!errors.Is(err, io.EOF) || s == "") {
		return "", err
	}
	return strings.TrimRight(s, "\r\n"), nil
}
