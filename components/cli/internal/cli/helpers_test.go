package cli

import (
	"bytes"
	"context"
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"sync"
	"testing"
	"time"
)

type (
	httpWriter  = http.ResponseWriter
	httpRequest = http.Request
)

// fakeAPI is an httptest server that records every call.
type fakeAPI struct {
	mux   *http.ServeMux
	srv   *httptest.Server
	mu    sync.Mutex
	calls []string // "METHOD /path?query body"
	langs []string // Accept-Language of each call
	auths []string
	reqs  [][2]string // method, path without /api/v1 and query
}

func newFakeAPI(t *testing.T) *fakeAPI {
	t.Helper()
	f := &fakeAPI{mux: http.NewServeMux()}
	f.srv = httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		b, _ := io.ReadAll(r.Body)
		f.mu.Lock()
		f.calls = append(f.calls, strings.TrimSpace(r.Method+" "+r.URL.RequestURI()+" "+string(b)))
		f.langs = append(f.langs, r.Header.Get("Accept-Language"))
		f.auths = append(f.auths, r.Header.Get("Authorization"))
		f.reqs = append(f.reqs, [2]string{r.Method, strings.TrimPrefix(r.URL.Path, "/api/v1")})
		f.mu.Unlock()
		r.Body = io.NopCloser(bytes.NewReader(b))
		f.mux.ServeHTTP(w, r)
	}))
	t.Cleanup(f.srv.Close)
	// Every request the CLI sends must resolve to an operation of the contract.
	t.Cleanup(func() {
		ops, err := loadContract()
		if err != nil {
			t.Errorf("contract: %v", err)
			return
		}
		f.mu.Lock()
		defer f.mu.Unlock()
		for _, r := range f.reqs {
			if matchContract(ops, r[0], r[1]) == nil {
				t.Errorf("CLI request %s %s does not resolve to a contract operation", r[0], r[1])
			}
		}
	})
	return f
}

func (f *fakeAPI) handle(pattern string, fn func(w http.ResponseWriter, body map[string]any)) {
	f.mux.HandleFunc(pattern, func(w http.ResponseWriter, r *http.Request) {
		var body map[string]any
		b, _ := io.ReadAll(r.Body)
		_ = json.Unmarshal(b, &body)
		fn(w, body)
	})
}

func (f *fakeAPI) json(pattern string, status int, v any) {
	f.handle(pattern, func(w http.ResponseWriter, _ map[string]any) { writeJSON(w, status, v) })
}

func (f *fakeAPI) callList() []string {
	f.mu.Lock()
	defer f.mu.Unlock()
	return append([]string(nil), f.calls...)
}

func (f *fakeAPI) count(prefix string) int {
	n := 0
	for _, c := range f.callList() {
		if strings.HasPrefix(c, prefix) {
			n++
		}
	}
	return n
}

func writeJSON(w http.ResponseWriter, status int, v any) {
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(status)
	_ = json.NewEncoder(w).Encode(v)
}

func writeProblem(w http.ResponseWriter, status int, title, code string) {
	w.Header().Set("Content-Type", "application/problem+json")
	w.WriteHeader(status)
	_ = json.NewEncoder(w).Encode(map[string]any{"status": status, "title": title, "code": code})
}

// session is one test invocation environment.
type session struct {
	app    *App
	out    *bytes.Buffer
	errb   *bytes.Buffer
	cfgDir string
	env    map[string]string
	sleeps int
	cancel context.CancelFunc
}

type sessionOpts struct {
	stdin string
	tty   bool
	env   map[string]string
}

func newSession(t *testing.T, f *fakeAPI, o sessionOpts) *session {
	t.Helper()
	time.Local = time.UTC
	s := &session{out: &bytes.Buffer{}, errb: &bytes.Buffer{}, cfgDir: t.TempDir()}
	s.env = map[string]string{"XDG_CONFIG_HOME": s.cfgDir, "NEXUS_LANG": "en"}
	if f != nil {
		s.env["NEXUS_SERVER"] = f.srv.URL
		s.env["NEXUS_TOKEN"] = "tok"
	}
	for k, v := range o.env {
		s.env[k] = v
	}
	ctx, cancel := context.WithCancel(context.Background())
	s.cancel = cancel
	t.Cleanup(cancel)
	s.app = &App{
		Stdin:        strings.NewReader(o.stdin),
		Stdout:       s.out,
		Stderr:       s.errb,
		Getenv:       func(k string) string { return s.env[k] },
		HTTP:         &http.Client{Timeout: 10 * time.Second},
		Ctx:          ctx,
		StdinTTY:     func() bool { return o.tty },
		Sleep:        func(context.Context, time.Duration) { s.sleeps++ },
		PollInterval: time.Millisecond,
		LogInterval:  time.Millisecond,
	}
	return s
}

func (s *session) run(args ...string) int { return s.app.Run(args) }

// page wraps items in the list envelope {items,total,page,perPage}.
func page(items ...any) map[string]any {
	if items == nil {
		items = []any{}
	}
	return map[string]any{"items": items, "total": len(items), "page": 1, "perPage": 100}
}

// standard fixtures
var (
	sub1  = map[string]any{"id": "sb1", "name": "Acme Hosting", "customerId": "c1", "customerName": "Acme", "planName": "Pro", "status": "active", "projectCount": 1, "createdAt": "2026-01-02T03:04:05Z"}
	proj1 = map[string]any{"id": "p1", "subscriptionId": "sb1", "subscriptionName": "Acme Hosting", "name": "Shop", "slug": "shop", "status": "active", "environmentCount": 2, "createdAt": "2026-01-02T03:04:05Z"}
	env1  = map[string]any{"id": "e1", "projectId": "p1", "kind": "production", "name": "production", "status": "active", "createdAt": "2026-01-02T03:04:05Z"}
	env2  = map[string]any{"id": "e2", "projectId": "p1", "kind": "staging", "name": "staging", "status": "active", "createdAt": "2026-01-02T03:04:05Z"}
	svc1  = map[string]any{"id": "s1", "projectId": "p1", "environmentId": "e1", "name": "web", "kind": "website", "status": "running", "currentDeploymentId": "d2"}
)

func (f *fakeAPI) fixtures() {
	f.json("GET /api/v1/subscriptions", 200, page(sub1))
	f.json("GET /api/v1/projects", 200, page(proj1))
	f.json("GET /api/v1/projects/p1/environments", 200, page(env1, env2))
	f.json("GET /api/v1/services", 200, page(svc1))
}

// jobOK registers a 202 response for pattern and a finished job j1.
func (f *fakeAPI) jobOK(pattern string) {
	f.json(pattern, 202, map[string]any{"id": "j1", "type": "service.deploy", "status": "queued", "createdAt": "2026-01-02T03:04:05Z"})
	f.json("GET /api/v1/jobs/j1", 200, map[string]any{"id": "j1", "type": "service.deploy", "status": "succeeded", "createdAt": "2026-01-02T03:04:05Z"})
}
