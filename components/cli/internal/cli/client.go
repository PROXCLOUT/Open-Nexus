package cli

import (
	"bytes"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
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

// Minimal typed views: only the fields the CLI prints.
type (
	Me struct {
		ID           string   `json:"id"`
		Email        string   `json:"email"`
		Name         string   `json:"name"`
		Locale       string   `json:"locale"`
		Capabilities []string `json:"capabilities"`
		Memberships  []struct {
			ProjectID string `json:"projectId"`
			Role      string `json:"role"`
		} `json:"memberships"`
	}
	Project struct {
		ID        string `json:"id"`
		Name      string `json:"name"`
		Slug      string `json:"slug"`
		Isolation string `json:"isolation"`
		Status    string `json:"status"`
		Role      string `json:"role"`
		CreatedAt string `json:"createdAt"`
	}
	Site struct {
		ID        string `json:"id"`
		ProjectID string `json:"projectId"`
		Name      string `json:"name"`
		Runtime   string `json:"runtime"`
		Status    string `json:"status"`
		Branch    string `json:"branch"`
		URL       string `json:"url"`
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
		ID          string `json:"id"`
		Hostname    string `json:"hostname"`
		SiteID      string `json:"siteId"`
		Certificate string `json:"certificate"`
	}
	Snapshot struct {
		ID        string `json:"id"`
		ProjectID string `json:"projectId"`
		Label     string `json:"label"`
		Kind      string `json:"kind"`
		SizeBytes int64  `json:"sizeBytes"`
		CreatedAt string `json:"createdAt"`
	}
	JobError struct {
		Code   string         `json:"code"`
		Params map[string]any `json:"params"`
	}
	Job struct {
		ID         string    `json:"id"`
		Type       string    `json:"type"`
		Status     string    `json:"status"`
		Error      *JobError `json:"error"`
		CreatedAt  string    `json:"createdAt"`
		FinishedAt string    `json:"finishedAt"`
	}
	LogLine struct {
		Time   string `json:"time"`
		Stream string `json:"stream"`
		Text   string `json:"text"`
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
		Name    string `json:"name"`
		Version string `json:"version"`
		Channel string `json:"channel"`
		Backend string `json:"backend"`
		Healthy bool   `json:"healthy"`
		Cells   int    `json:"cells"`
	}
	Cell struct {
		Name      string `json:"name"`
		Desired   string `json:"desired"`
		Actual    string `json:"actual"`
		Drift     bool   `json:"drift"`
		Isolation string `json:"isolation"`
	}
	AuditEntry struct {
		At     string `json:"at"`
		Actor  string `json:"actor"`
		Action string `json:"action"`
		Target string `json:"target"`
	}
	UpdateStatus struct {
		Current       string `json:"current"`
		Channel       string `json:"channel"`
		LastCheckedAt string `json:"lastCheckedAt"`
		FeedValid     *bool  `json:"feedValid"`
		Available     *struct {
			Version     string `json:"version"`
			Security    bool   `json:"security"`
			PublishedAt string `json:"publishedAt"`
		} `json:"available"`
	}
	PlanStep struct {
		Key    string         `json:"key"`
		Params map[string]any `json:"params"`
	}
	Plan struct {
		Action      string     `json:"action"`
		Steps       []PlanStep `json:"steps"`
		Destructive bool       `json:"destructive"`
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

// call performs one API request. body may be nil; out may be nil. It returns
// the raw response body and status. Responses >= 400 become *APIError.
func (a *App) call(method, path string, body any, out any) ([]byte, int, error) {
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

// isAPIStatus reports whether err is an API problem with the given status.
func isAPIStatus(err error, status int) bool {
	var pe *APIError
	return errors.As(err, &pe) && pe.Status == status
}
