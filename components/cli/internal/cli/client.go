package cli

import (
	"bytes"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"strconv"
	"strings"
)

// APIError is an RFC 9457 problem returned by the API.
type APIError struct {
	Status  int
	Title   string
	Code    string
	Params  map[string]any
	verbose bool
}

func (e *APIError) Error() string {
	t := e.Title
	if t == "" {
		t = fmt.Sprintf("HTTP %d", e.Status)
	}
	if e.verbose && e.Code != "" {
		return fmt.Sprintf("%s [%s, HTTP %d]", t, e.Code, e.Status)
	}
	return t
}

// Minimal typed views: only the fields the CLI prints. Everything else stays
// in the raw JSON, which --json passes through unchanged.
type (
	Membership struct {
		Scope        string   `json:"scope"`
		ID           string   `json:"id"`
		Name         string   `json:"name"`
		Role         string   `json:"role"`
		Capabilities []string `json:"capabilities"`
	}
	Me struct {
		ID           string       `json:"id"`
		Email        string       `json:"email"`
		Name         string       `json:"name"`
		Locale       string       `json:"locale"`
		Capabilities []string     `json:"capabilities"`
		Memberships  []Membership `json:"memberships"`
		Security     struct {
			MfaEnabled bool `json:"mfaEnabled"`
			Passkeys   int  `json:"passkeys"`
		} `json:"security"`
	}
	APIToken struct {
		ID             string   `json:"id"`
		Name           string   `json:"name"`
		Prefix         string   `json:"prefix"`
		Capabilities   []string `json:"capabilities"`
		SubscriptionID string   `json:"subscriptionId"`
		ProjectID      string   `json:"projectId"`
		Status         string   `json:"status"`
		CreatedAt      string   `json:"createdAt"`
		ExpiresAt      string   `json:"expiresAt"`
		LastUsedAt     string   `json:"lastUsedAt"`
		Token          string   `json:"token"`
	}
	Customer struct {
		ID           string `json:"id"`
		Name         string `json:"name"`
		Kind         string `json:"kind"`
		ContactEmail string `json:"contactEmail"`
		Locale       string `json:"locale"`
		Status       string `json:"status"`
		Summary      struct {
			Subscriptions int `json:"subscriptions"`
			Services      int `json:"services"`
			Domains       int `json:"domains"`
			Users         int `json:"users"`
		} `json:"summary"`
		CreatedAt string `json:"createdAt"`
	}
	Subscription struct {
		ID            string `json:"id"`
		CustomerID    string `json:"customerId"`
		CustomerName  string `json:"customerName"`
		PlanName      string `json:"planName"`
		Name          string `json:"name"`
		Status        string `json:"status"`
		Isolation     string `json:"isolation"`
		SecurityTier  string `json:"securityTier"`
		ProjectCount  int    `json:"projectCount"`
		CreatedAt     string `json:"createdAt"`
		BillingStatus string `json:"billingStatus"`
	}
	Project struct {
		ID               string `json:"id"`
		SubscriptionID   string `json:"subscriptionId"`
		SubscriptionName string `json:"subscriptionName"`
		Name             string `json:"name"`
		Slug             string `json:"slug"`
		NodeName         string `json:"nodeName"`
		Status           string `json:"status"`
		Isolation        string `json:"isolation"`
		EnvironmentCount int    `json:"environmentCount"`
		PurgeAfter       string `json:"purgeAfter"`
		CreatedAt        string `json:"createdAt"`
	}
	Environment struct {
		ID           string `json:"id"`
		ProjectID    string `json:"projectId"`
		Kind         string `json:"kind"`
		Name         string `json:"name"`
		Branch       string `json:"branch"`
		CellID       string `json:"cellId"`
		Status       string `json:"status"`
		ClonedFromID string `json:"clonedFromId"`
		ExpiresAt    string `json:"expiresAt"`
		PurgeAfter   string `json:"purgeAfter"`
		CreatedAt    string `json:"createdAt"`
	}
	Service struct {
		ID                  string `json:"id"`
		ProjectID           string `json:"projectId"`
		EnvironmentID       string `json:"environmentId"`
		Name                string `json:"name"`
		Kind                string `json:"kind"`
		Status              string `json:"status"`
		URL                 string `json:"url"`
		Health              string `json:"health"`
		CurrentDeploymentID string `json:"currentDeploymentId"`
		CreatedAt           string `json:"createdAt"`
	}
	Deployment struct {
		ID         string `json:"id"`
		Ref        string `json:"ref"`
		Revision   string `json:"revision"`
		Status     string `json:"status"`
		CreatedAt  string `json:"createdAt"`
		FinishedAt string `json:"finishedAt"`
	}
	Domain struct {
		ID            string `json:"id"`
		Hostname      string `json:"hostname"`
		EnvironmentID string `json:"environmentId"`
		ServiceID     string `json:"serviceId"`
		Certificate   string `json:"certificate"`
		Verification  struct {
			Status  string `json:"status"`
			TxtName string `json:"txtName"`
			TxtVal  string `json:"txtValue"`
		} `json:"verification"`
		DNSTarget struct {
			Type  string `json:"type"`
			Value string `json:"value"`
		} `json:"dnsTarget"`
	}
	Backup struct {
		ID            string `json:"id"`
		EnvironmentID string `json:"environmentId"`
		Label         string `json:"label"`
		Kind          string `json:"kind"`
		Consistency   string `json:"consistency"`
		Status        string `json:"status"`
		SizeBytes     *int64 `json:"sizeBytes"`
		RestoreTested string `json:"restoreTestResult"`
		CreatedAt     string `json:"createdAt"`
	}
	JobError struct {
		Code   string         `json:"code"`
		Params map[string]any `json:"params"`
	}
	Job struct {
		ID       string `json:"id"`
		Type     string `json:"type"`
		Status   string `json:"status"`
		Resource *struct {
			Type string `json:"type"`
			ID   string `json:"id"`
		} `json:"resource"`
		Error      *JobError      `json:"error"`
		Result     map[string]any `json:"result"`
		CreatedAt  string         `json:"createdAt"`
		FinishedAt string         `json:"finishedAt"`
	}
	LogLine struct {
		Time   string `json:"time"`
		Stream string `json:"stream"`
		Text   string `json:"text"`
	}
	LogResult struct {
		Items     []LogLine `json:"items"`
		Truncated bool      `json:"truncated"`
	}
	EnvVar struct {
		Key       string  `json:"key"`
		Value     *string `json:"value"`
		Secret    bool    `json:"secret"`
		Managed   bool    `json:"managed"`
		Missing   bool    `json:"missing"`
		UpdatedAt string  `json:"updatedAt"`
	}
	Notification struct {
		ID        string         `json:"id"`
		Key       string         `json:"key"`
		Params    map[string]any `json:"params"`
		Severity  string         `json:"severity"`
		CreatedAt string         `json:"createdAt"`
		ReadAt    string         `json:"readAt"`
	}
	Node struct {
		ID      string   `json:"id"`
		Name    string   `json:"name"`
		Status  string   `json:"status"`
		Roles   []string `json:"roles"`
		Version string   `json:"version"`
		Channel string   `json:"channel"`
		Backend string   `json:"backend"`
		Healthy *bool    `json:"healthy"`
		Cells   int      `json:"cells"`
	}
	Cell struct {
		Name      string `json:"name"`
		ProjectID string `json:"projectId"`
		Desired   string `json:"desired"`
		Actual    string `json:"actual"`
		Drift     bool   `json:"drift"`
		Isolation string `json:"isolation"`
		NodeID    string `json:"nodeId"`
	}
	AuditEvent struct {
		Timestamp string `json:"timestamp"`
		Seq       int64  `json:"seq"`
		Severity  string `json:"severity"`
		Action    string `json:"action"`
		Result    string `json:"result"`
		Actor     struct {
			Type string `json:"type"`
			ID   string `json:"id"`
		} `json:"actor"`
		Resource *struct {
			Type string `json:"type"`
			ID   string `json:"id"`
		} `json:"resource"`
	}
	UpdateStatus struct {
		Current        string `json:"current"`
		Channel        string `json:"channel"`
		LastCheckedAt  string `json:"lastCheckedAt"`
		FeedValid      *bool  `json:"feedValid"`
		PostponedUntil string `json:"postponedUntil"`
		Available      *struct {
			Version     string `json:"version"`
			Security    bool   `json:"security"`
			PublishedAt string `json:"publishedAt"`
		} `json:"available"`
	}
	PlanStep struct {
		Key    string         `json:"key"`
		Params map[string]any `json:"params"`
	}
	PlanImpact struct {
		Since           string `json:"since"`
		ChangedFiles    *int   `json:"changedFiles"`
		NewFiles        *int   `json:"newFiles"`
		RemovedFiles    *int   `json:"removedFiles"`
		NewDatabaseRows *int   `json:"newDatabaseRows"`
	}
	Plan struct {
		Action      string      `json:"action"`
		Steps       []PlanStep  `json:"steps"`
		Destructive bool        `json:"destructive"`
		Impact      *PlanImpact `json:"impact"`
	}
)

// apiBase returns the API root for a configured server (origin or full /api/v1 URL).
func apiBase(server string) string {
	s := strings.TrimRight(server, "/")
	if strings.HasSuffix(s, "/api/v1") {
		return s
	}
	return s + "/api/v1"
}

// origin returns the server address without the /api/v1 suffix.
func origin(server string) string {
	return strings.TrimSuffix(strings.TrimRight(server, "/"), "/api/v1")
}

// call performs one API request. body may be nil; out may be nil. It returns
// the raw response body and status. Responses >= 400 become *APIError. A
// `403 auth.reauth_required` triggers one re-confirmation (POST /auth/reauth)
// and a retry with the X-Nexus-Reauth header.
func (a *App) call(method, path string, body any, out any) ([]byte, int, error) {
	raw, status, err := a.do(method, path, body, out)
	var pe *APIError
	if errors.As(err, &pe) && pe.Status == http.StatusForbidden && pe.Code == "auth.reauth_required" && path != "/auth/reauth" {
		if rerr := a.reauth(); rerr != nil {
			return raw, status, rerr
		}
		return a.do(method, path, body, out)
	}
	return raw, status, err
}

func (a *App) do(method, path string, body any, out any) ([]byte, int, error) {
	server, token := a.effective()
	if server == "" {
		return nil, 0, usageErr(a.T("err.no_server"))
	}
	var rd io.Reader
	if body != nil {
		b, err := json.Marshal(body)
		if err != nil {
			return nil, 0, err
		}
		rd = bytes.NewReader(b)
	}
	req, err := http.NewRequestWithContext(a.Ctx, method, apiBase(server)+path, rd)
	if err != nil {
		return nil, 0, err
	}
	req.Header.Set("Accept", "application/json, application/problem+json")
	req.Header.Set("Accept-Language", a.lang)
	req.Header.Set("User-Agent", "nexus-cli")
	if body != nil {
		req.Header.Set("Content-Type", "application/json")
	}
	if token != "" {
		req.Header.Set("Authorization", "Bearer "+token)
	}
	if a.reauthToken != "" {
		req.Header.Set("X-Nexus-Reauth", a.reauthToken)
	}
	resp, err := a.HTTP.Do(req)
	if err != nil {
		if a.Ctx.Err() != nil {
			return nil, 0, a.Ctx.Err()
		}
		return nil, 0, fmt.Errorf("%s", a.T("err.network", "error", err.Error()))
	}
	defer resp.Body.Close()
	raw, err := io.ReadAll(io.LimitReader(resp.Body, 32<<20))
	if err != nil {
		return nil, resp.StatusCode, err
	}
	if resp.StatusCode >= 400 {
		pe := &APIError{Status: resp.StatusCode, verbose: a.opts.verbose}
		var p struct {
			Title  string         `json:"title"`
			Code   string         `json:"code"`
			Params map[string]any `json:"params"`
		}
		if json.Unmarshal(raw, &p) == nil {
			pe.Title, pe.Code, pe.Params = p.Title, p.Code, p.Params
		}
		return raw, resp.StatusCode, pe
	}
	if out != nil && len(bytes.TrimSpace(raw)) > 0 {
		if err := json.Unmarshal(raw, out); err != nil {
			return raw, resp.StatusCode, fmt.Errorf("%s: %w", a.T("err.bad_response"), err)
		}
	}
	return raw, resp.StatusCode, nil
}

func (a *App) get(path string, out any) ([]byte, error) {
	raw, _, err := a.call(http.MethodGet, path, nil, out)
	return raw, err
}

// reauth re-confirms the person (password by default, or --reauth totp) and
// stores the short-lived token. Without a terminal it needs --password-stdin.
func (a *App) reauth() error {
	body := map[string]any{}
	switch a.opts.reauth {
	case "totp":
		if !a.StdinTTY() && !a.opts.passwordStdin {
			return usageErr(a.T("err.reauth_noninteractive"))
		}
		fmt.Fprint(a.Stderr, a.T("reauth.totp")+" ")
		code, err := readLine(a.reader())
		if err != nil {
			return err
		}
		body["method"], body["code"] = "totp", strings.TrimSpace(code)
	case "", "password":
		var pw string
		var err error
		switch {
		case a.opts.passwordStdin:
			pw, err = readLine(a.reader())
		case a.StdinTTY() || a.ReadSecret != nil:
			fmt.Fprintln(a.Stderr, a.T("reauth.intro"))
			fmt.Fprint(a.Stderr, a.T("login.password")+" ")
			pw, err = a.readPassword()
		default:
			return usageErr(a.T("err.reauth_noninteractive"))
		}
		if err != nil {
			return err
		}
		body["method"], body["password"] = "password", pw
	default:
		return usageErr(a.T("err.reauth_method", "method", a.opts.reauth))
	}
	var res struct {
		ReauthToken string `json:"reauthToken"`
	}
	a.reauthToken = ""
	if _, _, err := a.do(http.MethodPost, "/auth/reauth", body, &res); err != nil {
		return err
	}
	if res.ReauthToken == "" {
		return errors.New(a.T("err.bad_response"))
	}
	a.reauthToken = res.ReauthToken
	return nil
}

// isAPIStatus reports whether err is an API problem with the given status.
func isAPIStatus(err error, status int) bool {
	var pe *APIError
	return errors.As(err, &pe) && pe.Status == status
}

// ---- pagination ----

// pageEnvelope is the list envelope {items,total,page,perPage}.
type pageEnvelope struct {
	Items   []json.RawMessage `json:"items"`
	Total   int               `json:"total"`
	Page    int               `json:"page"`
	PerPage int               `json:"perPage"`
}

const maxPerPage = 100

func withQuery(path string, q url.Values) string {
	if len(q) == 0 {
		return path
	}
	return path + "?" + q.Encode()
}

// listAll walks all pages (perPage 100) and returns the raw items.
func (a *App) listAll(path string, q url.Values) ([]json.RawMessage, error) {
	var all []json.RawMessage
	for page := 1; page < 10000; page++ {
		qq := url.Values{}
		for k, v := range q {
			qq[k] = v
		}
		qq.Set("page", strconv.Itoa(page))
		qq.Set("perPage", strconv.Itoa(maxPerPage))
		var env pageEnvelope
		if _, err := a.get(withQuery(path, qq), &env); err != nil {
			return nil, err
		}
		all = append(all, env.Items...)
		if len(env.Items) == 0 || len(all) >= env.Total {
			break
		}
	}
	return all, nil
}

func decodeItems[T any](a *App, raws []json.RawMessage) ([]T, error) {
	out := make([]T, 0, len(raws))
	for _, r := range raws {
		var v T
		if err := json.Unmarshal(r, &v); err != nil {
			return nil, fmt.Errorf("%s: %w", a.T("err.bad_response"), err)
		}
		out = append(out, v)
	}
	return out, nil
}

// fetchAll lists everything under path and decodes it.
func fetchAll[T any](a *App, path string, q url.Values) ([]T, []json.RawMessage, error) {
	raws, err := a.listAll(path, q)
	if err != nil {
		return nil, nil, err
	}
	items, err := decodeItems[T](a, raws)
	return items, raws, err
}

// listFlags are the common collection flags.
type listFlags struct {
	q, sort       string
	page, perPage int
}

func addListFlags(fs interface {
	StringVar(*string, string, string, string)
	IntVar(*int, string, int, string)
}) *listFlags {
	lf := &listFlags{}
	fs.StringVar(&lf.q, "q", "", "")
	fs.StringVar(&lf.sort, "sort", "", "")
	fs.IntVar(&lf.page, "page", 0, "")
	fs.IntVar(&lf.perPage, "per-page", 0, "")
	return lf
}

func (lf *listFlags) values(q url.Values) url.Values {
	if q == nil {
		q = url.Values{}
	}
	if lf.q != "" {
		q.Set("q", lf.q)
	}
	if lf.sort != "" {
		q.Set("sort", lf.sort)
	}
	return q
}

// runList prints a collection: all pages merged (table, or --json envelope
// with every item unchanged), or exactly one page with --page/--per-page.
func runList[T any](a *App, path string, q url.Values, lf *listFlags, header []string, row func(T) []string) error {
	q = lf.values(q)
	if lf.page > 0 || lf.perPage > 0 {
		page, perPage := lf.page, lf.perPage
		if page < 1 {
			page = 1
		}
		if perPage < 1 || perPage > maxPerPage {
			perPage = maxPerPage
		}
		q.Set("page", strconv.Itoa(page))
		q.Set("perPage", strconv.Itoa(perPage))
		var env pageEnvelope
		raw, err := a.get(withQuery(path, q), &env)
		if err != nil {
			return err
		}
		if a.opts.json {
			a.emitJSON(raw)
			return nil
		}
		if a.opts.quiet {
			a.printIDs(env.Items)
			return nil
		}
		items, err := decodeItems[T](a, env.Items)
		if err != nil {
			return err
		}
		printRows(a, header, items, row)
		if env.Total > 0 {
			fmt.Fprintln(a.Stderr, a.T("list.page", "page", env.Page, "perPage", env.PerPage, "total", env.Total))
		}
		return nil
	}
	items, raws, err := fetchAll[T](a, path, q)
	if err != nil {
		return err
	}
	if a.opts.json {
		a.emitValue(pageEnvelope{Items: nonNil(raws), Total: len(raws), Page: 1, PerPage: len(raws)})
		return nil
	}
	if a.opts.quiet {
		a.printIDs(raws)
		return nil
	}
	printRows(a, header, items, row)
	return nil
}

func nonNil(r []json.RawMessage) []json.RawMessage {
	if r == nil {
		return []json.RawMessage{}
	}
	return r
}

func printRows[T any](a *App, header []string, items []T, row func(T) []string) {
	rows := make([][]string, 0, len(items))
	for _, it := range items {
		rows = append(rows, row(it))
	}
	a.table(header, rows)
}
