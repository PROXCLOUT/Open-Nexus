package incus

import (
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// This file is the whole transport to Incus: JSON calls with async
// operation handling, raw file transfer and "exec" with recorded output.
// Everything goes over the unix socket; nothing starts a process.

type statusError struct {
	status int
	msg    string
}

func (e *statusError) Error() string { return e.msg }

type envelope struct {
	Type       string          `json:"type"`
	Error      string          `json:"error"`
	StatusCode int             `json:"status_code"`
	Metadata   json.RawMessage `json:"metadata"`
	Operation  string          `json:"operation"`
}

// opState is the operation object returned by .../wait.
type opState struct {
	StatusCode int             `json:"status_code"`
	Err        string          `json:"err"`
	Metadata   json.RawMessage `json:"metadata"`
}

// do performs an Incus call. For async operations it waits until the
// operation finished and decodes the operation's own metadata into out; for
// sync calls it decodes the response metadata. out may be nil.
func (b *Backend) do(ctx context.Context, method, p string, in, out any) error {
	var body io.Reader
	if in != nil {
		data, err := json.Marshal(in)
		if err != nil {
			return err
		}
		body = bytes.NewReader(data)
	}
	env, err := b.request(ctx, method, p, body, nil)
	if err != nil {
		return err
	}
	meta := env.Metadata
	if env.Type == "async" {
		if meta, err = b.waitOperation(ctx, env.Operation); err != nil {
			return err
		}
	}
	if out != nil && len(meta) > 0 && string(meta) != "null" {
		return json.Unmarshal(meta, out)
	}
	return nil
}

func (b *Backend) request(ctx context.Context, method, p string, body io.Reader, hdr map[string]string) (envelope, error) {
	req, err := http.NewRequestWithContext(ctx, method, "http://incus"+p, body)
	if err != nil {
		return envelope{}, err
	}
	for k, v := range hdr {
		req.Header.Set(k, v)
	}
	resp, err := b.http.Do(req)
	if err != nil {
		return envelope{}, err
	}
	defer resp.Body.Close()
	var env envelope
	if err := json.NewDecoder(io.LimitReader(resp.Body, 32<<20)).Decode(&env); err != nil {
		if resp.StatusCode >= 400 {
			return envelope{}, &statusError{resp.StatusCode, fmt.Sprintf("incus %s %s: %s", method, p, resp.Status)}
		}
		return envelope{}, fmt.Errorf("incus %s %s: %w", method, p, err)
	}
	if resp.StatusCode >= 400 || env.Type == "error" {
		return envelope{}, &statusError{resp.StatusCode, fmt.Sprintf("incus %s %s: %s", method, p, env.Error)}
	}
	return env, nil
}

// waitOperation polls /wait until the operation is done (status 200) or failed.
func (b *Backend) waitOperation(ctx context.Context, opPath string) (json.RawMessage, error) {
	for {
		var st opState
		env, err := b.request(ctx, http.MethodGet, opPath+"/wait?timeout=20", nil, nil)
		if err != nil {
			// Incus answers a wait that ran out of its timeout with an error ("context deadline exceeded") while the
			// operation is still running (found on the first real host: apt-get in a fresh cell takes longer than 20 s)
			if ctx.Err() == nil && strings.Contains(err.Error(), "context deadline exceeded") {
				continue
			}
			return nil, err
		}
		if err := json.Unmarshal(env.Metadata, &st); err != nil {
			return nil, err
		}
		switch {
		case st.StatusCode == 200:
			return st.Metadata, nil
		case st.StatusCode >= 400:
			return nil, fmt.Errorf("incus operation failed: %s", st.Err)
		}
		if err := ctx.Err(); err != nil {
			return nil, err
		}
	}
}

// getRaw fetches a non-JSON body (file content, recorded exec output).
func (b *Backend) getRaw(ctx context.Context, p string, limit int64) ([]byte, error) {
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, "http://incus"+p, nil)
	if err != nil {
		return nil, err
	}
	resp, err := b.http.Do(req)
	if err != nil {
		return nil, err
	}
	defer resp.Body.Close()
	data, err := io.ReadAll(io.LimitReader(resp.Body, limit+1))
	if err != nil {
		return nil, err
	}
	if resp.StatusCode >= 400 {
		return nil, &statusError{resp.StatusCode, fmt.Sprintf("incus GET %s: %s", p, resp.Status)}
	}
	if int64(len(data)) > limit {
		return nil, fmt.Errorf("incus GET %s: more than %d bytes", p, limit)
	}
	return data, nil
}

// putFile writes a file into an instance (Incus file API).
func (b *Backend) putFile(ctx context.Context, cell, abs string, content []byte, mode string, uid, gid int) error {
	hdr := map[string]string{
		"Content-Type":  "application/octet-stream",
		"X-Incus-type":  "file",
		"X-Incus-mode":  mode,
		"X-Incus-uid":   fmt.Sprint(uid),
		"X-Incus-gid":   fmt.Sprint(gid),
		"X-Incus-write": "overwrite",
	}
	p := "/1.0/instances/" + url.PathEscape(cell) + "/files?path=" + url.QueryEscape(abs)
	_, err := b.request(ctx, http.MethodPost, p, bytes.NewReader(content), hdr)
	return err
}

// execOpts are the options of one exec call.
type execOpts struct {
	Env   map[string]string
	User  int // numeric uid; 0 = root
	Group int
	Cwd   string
}

type execResult struct {
	Code   int
	Stdout []byte
	Stderr []byte
}

// exec runs argv (never a shell string) inside an instance and returns the
// recorded output. A non-zero exit code is NOT an error here.
func (b *Backend) exec(ctx context.Context, cell string, argv []string, o execOpts) (execResult, error) {
	env := map[string]string{"HOME": "/root", "PATH": "/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin", "LC_ALL": "C.UTF-8"}
	if o.User != 0 {
		env["HOME"] = "/home/project"
	}
	for k, v := range o.Env {
		env[k] = v
	}
	if o.User != 0 && o.Group == 0 {
		o.Group = o.User // measured on Incus 7.0.2: "exec --user N" without a group runs as gid 0; user AND group are always explicit
	}
	body := map[string]any{
		"command": argv, "environment": env, "wait-for-websocket": false, "interactive": false,
		"record-output": true, "user": o.User, "group": o.Group,
	}
	if o.Cwd != "" {
		body["cwd"] = o.Cwd
	}
	var meta struct {
		Return int               `json:"return"`
		Output map[string]string `json:"output"`
	}
	if err := b.do(ctx, http.MethodPost, "/1.0/instances/"+url.PathEscape(cell)+"/exec", body, &meta); err != nil {
		return execResult{}, err
	}
	res := execResult{Code: meta.Return}
	for fd, p := range meta.Output {
		data, err := b.getRaw(ctx, p, 16<<20)
		if err == nil {
			if fd == "1" {
				res.Stdout = data
			} else if fd == "2" {
				res.Stderr = data
			}
		}
		// the recorded files are removed again; failure to do so is harmless
		_, _ = b.request(ctx, http.MethodDelete, p, nil, nil)
	}
	return res, nil
}

// run is exec that turns a non-zero exit code into an error (message: argv[0]
// and the tail of stderr; arguments are not echoed, they may hold secrets).
func (b *Backend) run(ctx context.Context, cell string, argv []string, o execOpts) (execResult, error) {
	r, err := b.exec(ctx, cell, argv, o)
	if err != nil {
		return r, err
	}
	if r.Code != 0 {
		return r, fmt.Errorf("%s in %s exited with %d: %s", argv[0], cell, r.Code, tail(r.Stderr, 300))
	}
	return r, nil
}

func tail(b []byte, n int) string {
	s := ops.Scrub(strings.TrimSpace(string(b))) // B-24: a token in a git URL must not reach the journal
	if len(s) > n {
		s = "..." + s[len(s)-n:]
	}
	return s
}

// waitFor polls fn until it returns true or the timeout passes.
func waitFor(ctx context.Context, timeout, every time.Duration, fn func() bool) bool {
	deadline := time.Now().Add(timeout)
	for {
		if fn() {
			return true
		}
		if time.Now().After(deadline) || ctx.Err() != nil {
			return false
		}
		select {
		case <-ctx.Done():
			return false
		case <-time.After(every):
		}
	}
}
