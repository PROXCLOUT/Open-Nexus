package api

import (
	"bytes"
	"context"
	"encoding/json"
	"io"
	"net"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/backend"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ws"
)

func ticketOf(t *testing.T, r reply) string {
	t.Helper()
	var res struct{ Ticket string }
	if err := json.Unmarshal(r.Result, &res); err != nil || res.Ticket == "" {
		t.Fatalf("no ticket in %s", r.Result)
	}
	return res.Ticket
}

func TestDownloadStreamsTheFileOnce(t *testing.T) {
	e := newEnv(t)
	e.must("cell.create", mkCell)
	r := e.must("files.download.prepare", `{"cell":"@cellA","service":"@web","path":"/index.html","maxBytes":1048576}`)
	tk := ticketOf(t, r)
	resp, err := http.Get(e.srv.URL + "/v1/files/" + tk)
	if err != nil {
		t.Fatal(err)
	}
	body, _ := io.ReadAll(resp.Body)
	resp.Body.Close()
	if resp.StatusCode != 200 || !strings.Contains(string(body), "<h1>Hallo Welt</h1>") || resp.Header.Get("X-Nexus-File-Name") != "index.html" || resp.ContentLength != int64(len(body)) {
		t.Fatalf("%d %q %v", resp.StatusCode, body, resp.Header)
	}
	// the ticket works once
	resp, _ = http.Get(e.srv.URL + "/v1/files/" + tk)
	resp.Body.Close()
	if resp.StatusCode != 401 {
		t.Errorf("second use: %d", resp.StatusCode)
	}
	// limits and paths are the ones of the file manager
	if r := e.call("files.download.prepare", `{"cell":"@cellA","service":"@web","path":"/index.html","maxBytes":10}`); r.Error.Code != "files.too_large" || r.Status != 413 {
		t.Errorf("too large: %+v", r)
	}
	if r := e.call("files.download.prepare", `{"cell":"@cellA","service":"@web","path":"/../etc/passwd","maxBytes":10}`); r.Error.Code != "files.path_invalid" {
		t.Errorf("traversal: %+v", r)
	}
	if r := e.call("files.download.prepare", `{"cell":"@cellA","service":"@web","path":"/.nexus/crontab","maxBytes":10}`); r.Error.Code != "files.path_denied" {
		t.Errorf("system path: %+v", r)
	}
	// a guessed ticket and a ticket of another kind are refused
	resp, _ = http.Get(e.srv.URL + "/v1/files/" + strings.Repeat("a", 43))
	resp.Body.Close()
	if resp.StatusCode != 401 {
		t.Errorf("guessed ticket: %d", resp.StatusCode)
	}
}

func put(t *testing.T, url string, body []byte) (int, string) {
	t.Helper()
	req, _ := http.NewRequest(http.MethodPut, url, bytes.NewReader(body))
	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		t.Fatal(err)
	}
	defer resp.Body.Close()
	b, _ := io.ReadAll(resp.Body)
	return resp.StatusCode, string(b)
}

func TestUploadStoresBinaryAndRefusesOversize(t *testing.T) {
	e := newEnv(t)
	e.must("cell.create", mkCell)
	bin := append([]byte{0x00, 0xff, 0xfe, 0x89, 'P', 'N', 'G'}, bytes.Repeat([]byte{0xAB}, 5000)...)
	tk := ticketOf(t, e.must("files.upload.prepare", `{"cell":"@cellA","service":"@web","dir":"/","name":"logo.png","maxBytes":10000,"overwrite":false}`))
	if code, out := put(t, e.srv.URL+"/v1/files/"+tk, bin); code != 200 || !strings.Contains(out, `"size":5007`) {
		t.Fatalf("%d %s", code, out)
	}
	// byte-exact back through a download ticket
	dl := ticketOf(t, e.must("files.download.prepare", `{"cell":"@cellA","service":"@web","path":"/logo.png","maxBytes":1048576}`))
	resp, _ := http.Get(e.srv.URL + "/v1/files/" + dl)
	got, _ := io.ReadAll(resp.Body)
	resp.Body.Close()
	if !bytes.Equal(got, bin) {
		t.Errorf("binary round trip failed (%d bytes)", len(got))
	}
	// existing file without overwrite; with overwrite and a body over the limit
	if r := e.call("files.upload.prepare", `{"cell":"@cellA","service":"@web","dir":"/","name":"logo.png","maxBytes":10000,"overwrite":false}`); r.Error.Code != "files.exists" {
		t.Errorf("exists: %+v", r)
	}
	tk = ticketOf(t, e.must("files.upload.prepare", `{"cell":"@cellA","service":"@web","dir":"/","name":"logo.png","maxBytes":100,"overwrite":true}`))
	if code, out := put(t, e.srv.URL+"/v1/files/"+tk, bin); code != 413 || !strings.Contains(out, "files.too_large") {
		t.Errorf("oversize: %d %s", code, out)
	}
	dl = ticketOf(t, e.must("files.download.prepare", `{"cell":"@cellA","service":"@web","path":"/logo.png","maxBytes":1048576}`))
	resp, _ = http.Get(e.srv.URL + "/v1/files/" + dl)
	got, _ = io.ReadAll(resp.Body)
	resp.Body.Close()
	if !bytes.Equal(got, bin) {
		t.Error("a refused upload must leave the old file untouched")
	}
	// bad names and directories
	for _, args := range []string{
		`{"cell":"@cellA","service":"@web","dir":"/","name":"../x","maxBytes":10,"overwrite":false}`,
		`{"cell":"@cellA","service":"@web","dir":"/","name":"a/b","maxBytes":10,"overwrite":false}`,
		`{"cell":"@cellA","service":"@web","dir":"/..","name":"x","maxBytes":10,"overwrite":false}`,
	} {
		if r := e.call("files.upload.prepare", args); r.Status != 400 {
			t.Errorf("%s: %+v", args, r)
		}
	}
	if r := e.call("files.upload.prepare", `{"cell":"@cellA","service":"@web","dir":"/nope","name":"x","maxBytes":10,"overwrite":false}`); r.Error.Code != "files.not_found" {
		t.Errorf("missing directory: %+v", r)
	}
	// one use only
	if code, _ := put(t, e.srv.URL+"/v1/files/"+tk, bin); code != 401 {
		t.Errorf("second use: %d", code)
	}
}

func dialTerminal(t *testing.T, e *env, ticket string) *ws.Conn {
	t.Helper()
	nc, err := net.Dial("tcp", strings.TrimPrefix(e.srv.URL, "http://"))
	if err != nil {
		t.Fatal(err)
	}
	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()
	c, err := ws.Dial(ctx, nc, "nexusd", "/v1/terminal/"+ticket, nil, 1<<20)
	if err != nil {
		nc.Close()
		t.Fatal(err)
	}
	return c
}

func readUntil(t *testing.T, c *ws.Conn, want string) string {
	t.Helper()
	_ = c.SetReadDeadline(time.Now().Add(5 * time.Second))
	var all strings.Builder
	for !strings.Contains(all.String(), want) {
		_, data, err := c.ReadMessage()
		if err != nil {
			t.Fatalf("waiting for %q: %v (got %q)", want, err, all.String())
		}
		all.Write(data)
	}
	return all.String()
}

func TestTerminalOverWebSocket(t *testing.T) {
	e := newEnv(t)
	e.must("cell.create", mkCell)
	r := e.must("terminal.open", `{"cell":"@cellA","service":null,"cols":120,"rows":30,"maxMinutes":5,"idleMinutes":2,"record":false}`)
	tk := ticketOf(t, r)
	c := dialTerminal(t, e, tk)
	defer c.Close(ws.CloseNormal, "")
	readUntil(t, c, "$ ")
	if err := c.WriteMessage(ws.OpBinary, []byte("echo hallo\r")); err != nil {
		t.Fatal(err)
	}
	readUntil(t, c, "hallo\r\n")
	// JSON frames: resize is accepted, ping is answered
	_ = c.WriteMessage(ws.OpText, []byte(`{"type":"resize","cols":100,"rows":40}`))
	_ = c.WriteMessage(ws.OpText, []byte(`{"type":"ping"}`))
	readUntil(t, c, `"type":"pong"`)
	// exit ends the session with a closed frame
	_ = c.WriteMessage(ws.OpBinary, []byte("exit\r"))
	readUntil(t, c, `"reason":"closed_by_user"`)
	// the ticket works once
	nc, _ := net.Dial("tcp", strings.TrimPrefix(e.srv.URL, "http://"))
	defer nc.Close()
	if _, err := ws.Dial(context.Background(), nc, "nexusd", "/v1/terminal/"+tk, nil, 1<<20); err == nil {
		t.Error("a used ticket must not open a terminal")
	}
}

func TestTerminalOpenValidation(t *testing.T) {
	e := newEnv(t)
	e.must("cell.create", mkCell)
	for _, args := range []string{
		`{"cell":"@cellA","service":null,"cols":10,"rows":30,"maxMinutes":5,"idleMinutes":2,"record":false}`,
		`{"cell":"@cellA","service":null,"cols":120,"rows":30,"maxMinutes":0,"idleMinutes":2,"record":false}`,
		`{"cell":"@cellA","service":null,"cols":120,"rows":30,"maxMinutes":5,"idleMinutes":2,"record":false,"command":["sh"]}`,
	} {
		if r := e.call("terminal.open", args); r.Status != 400 {
			t.Errorf("%s: %+v", args, r)
		}
	}
	// a quarantined cell has no terminal
	e.must("cell.quarantine", `{"name":"@cellA","evidence":{"memory":false}}`)
	if r := e.call("terminal.open", `{"cell":"@cellA","service":null,"cols":120,"rows":30,"maxMinutes":5,"idleMinutes":2,"record":false}`); r.Error.Code != "cell.quarantined" {
		t.Errorf("quarantine: %+v", r)
	}
}

// fakeSession is a PTY that never produces output on its own.
type fakeSession struct {
	in      chan []byte
	closed  chan struct{}
	resized chan [2]int
}

func newFakeSession() *fakeSession {
	return &fakeSession{in: make(chan []byte, 8), closed: make(chan struct{}), resized: make(chan [2]int, 4)}
}
func (f *fakeSession) Read(p []byte) (int, error) {
	select {
	case d := <-f.in:
		return copy(p, d), nil
	case <-f.closed:
		return 0, io.EOF
	}
}
func (f *fakeSession) Write(p []byte) (int, error) { return len(p), nil }
func (f *fakeSession) Resize(c, r int) error       { f.resized <- [2]int{c, r}; return nil }
func (f *fakeSession) Close() error {
	select {
	case <-f.closed:
	default:
		close(f.closed)
	}
	return nil
}

func TestTerminalLimitsEndTheSession(t *testing.T) {
	for _, tc := range []struct {
		name, reason string
		lim          backend.TerminalLimits
	}{
		{"idle", "idle", backend.TerminalLimits{Idle: 1500 * time.Millisecond}},
		{"max", "max_time", backend.TerminalLimits{MaxDuration: 1500 * time.Millisecond}},
	} {
		t.Run(tc.name, func(t *testing.T) {
			sess := newFakeSession()
			srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
				c, err := ws.Upgrade(w, r, maxTerminalMsg, nil)
				if err != nil {
					return
				}
				runTerminal(c, sess, tc.lim)
			}))
			defer srv.Close()
			nc, _ := net.Dial("tcp", strings.TrimPrefix(srv.URL, "http://"))
			c, err := ws.Dial(context.Background(), nc, "x", "/", nil, 1<<20)
			if err != nil {
				t.Fatal(err)
			}
			defer c.Close(ws.CloseNormal, "")
			readUntil(t, c, `"reason":"`+tc.reason+`"`)
			select {
			case <-sess.closed:
			case <-time.After(2 * time.Second):
				t.Error("the process must be ended with the session")
			}
		})
	}
}

// 60 s before the idle limit the browser gets the countdown message (contract TerminalSession), once.
func TestTerminalIdleWarning(t *testing.T) {
	sess := newFakeSession()
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		c, err := ws.Upgrade(w, r, maxTerminalMsg, nil)
		if err != nil {
			return
		}
		runTerminal(c, sess, backend.TerminalLimits{Idle: 62 * time.Second})
	}))
	defer srv.Close()
	nc, _ := net.Dial("tcp", strings.TrimPrefix(srv.URL, "http://"))
	c, err := ws.Dial(context.Background(), nc, "x", "/", nil, 1<<20)
	if err != nil {
		t.Fatal(err)
	}
	defer c.Close(ws.CloseNormal, "")
	readUntil(t, c, `"key":"terminal.idle_warning","params":{"seconds":60}`)
}

func TestResizeOutOfRangeIsIgnored(t *testing.T) {
	sess := newFakeSession()
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		c, err := ws.Upgrade(w, r, maxTerminalMsg, nil)
		if err != nil {
			return
		}
		runTerminal(c, sess, backend.TerminalLimits{})
	}))
	defer srv.Close()
	nc, _ := net.Dial("tcp", strings.TrimPrefix(srv.URL, "http://"))
	c, err := ws.Dial(context.Background(), nc, "x", "/", nil, 1<<20)
	if err != nil {
		t.Fatal(err)
	}
	defer c.Close(ws.CloseNormal, "")
	_ = c.WriteMessage(ws.OpText, []byte(`{"type":"resize","cols":9000,"rows":1}`))
	_ = c.WriteMessage(ws.OpText, []byte(`{"type":"resize","cols":90,"rows":20}`))
	select {
	case got := <-sess.resized:
		if got != [2]int{90, 20} {
			t.Errorf("only the valid resize may arrive, got %v", got)
		}
	case <-time.After(2 * time.Second):
		t.Fatal("no resize")
	}
}
