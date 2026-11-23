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

type httpWriter = http.ResponseWriter

// fakeAPI is an httptest server that records every call.
type fakeAPI struct {
	mux   *http.ServeMux
	srv   *httptest.Server
	mu    sync.Mutex
	calls []string // "METHOD /path?query body"
	langs []string // Accept-Language of each call
	auths []string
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
		f.mu.Unlock()
		r.Body = io.NopCloser(bytes.NewReader(b))
		f.mux.ServeHTTP(w, r)
	}))
	t.Cleanup(f.srv.Close)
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

// standard fixtures
var (
	proj1 = map[string]any{"id": "p1", "name": "Shop", "slug": "shop", "isolation": "standard", "status": "ready", "createdAt": "2026-01-02T03:04:05+00:00"}
	site1 = map[string]any{"id": "s1", "projectId": "p1", "name": "web", "runtime": "php", "status": "online"}
)

func (f *fakeAPI) fixtures() {
	f.json("GET /api/v1/projects", 200, []any{proj1})
	f.json("GET /api/v1/projects/p1/sites", 200, []any{site1})
}
