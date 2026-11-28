package incus

import (
	"bytes"
	"context"
	"encoding/json"
	"io"
	"net/http"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ws"
)

// realpath answers with its argument; a file is a regular file of the given size (find -printf record).
func streamExec(sizes map[string]int) func([]string) (int, string) {
	return func(argv []string) (int, string) {
		switch argv[0] {
		case "/usr/bin/realpath":
			return 0, argv[len(argv)-1] + "\n"
		case "/usr/bin/find":
			p := argv[1]
			if n, ok := sizes[p]; ok {
				typ := "f"
				if n < 0 {
					typ, n = "d", 4096
				}
				return 0, typ + "\t" + itoa(n) + "\t644\t1700000000.0\tproject:project\t1000\t1000\t\t" + p[strings.LastIndex(p, "/")+1:] + "\x00"
			}
			return 0, ""
		case "/usr/bin/test":
			return 1, "" // not existing
		}
		return 0, ""
	}
}

func itoa(n int) string { b, _ := json.Marshal(n); return string(b) }

func TestFileDownloadStreamsFromTheCell(t *testing.T) {
	m, b := newMock(t)
	ctx := context.Background()
	createCell(t, b, cellA)
	m.exec = streamExec(map[string]int{"/srv/project/photo.bin": 6, "/srv/project/dir": -1})
	m.files[cellA+"\x00/srv/project/photo.bin"] = []byte{0, 1, 2, 3, 4, 255}
	prep, err := b.FilesDownloadPrepare(ctx, ops.FilesDownloadPrepareArgs{FilesBase: ops.FilesBase{Cell: cellA}, Path: "/photo.bin", MaxBytes: 100})
	if err != nil || prep.Size != 6 || prep.Ticket == "" {
		t.Fatalf("%+v %v", prep, err)
	}
	d, err := b.FileDownload(ctx, prep.Ticket)
	if err != nil {
		t.Fatal(err)
	}
	got, _ := io.ReadAll(d.Body)
	d.Body.Close()
	if !bytes.Equal(got, []byte{0, 1, 2, 3, 4, 255}) || d.Size != 6 || d.Name != "photo.bin" {
		t.Errorf("%v %+v", got, d)
	}
	if _, err := b.FileDownload(ctx, prep.Ticket); err == nil || err.(*ops.Error).Code != ops.CodeInvalidTransfer {
		t.Errorf("a ticket works once: %v", err)
	}
	// limits, directories and system paths
	if _, err := b.FilesDownloadPrepare(ctx, ops.FilesDownloadPrepareArgs{FilesBase: ops.FilesBase{Cell: cellA}, Path: "/photo.bin", MaxBytes: 5}); err == nil || err.(*ops.Error).Code != ops.CodeFilesTooLarge {
		t.Errorf("too large: %v", err)
	}
	if _, err := b.FilesDownloadPrepare(ctx, ops.FilesDownloadPrepareArgs{FilesBase: ops.FilesBase{Cell: cellA}, Path: "/dir", MaxBytes: 100}); err == nil {
		t.Error("directories are packed with files.compress, not streamed")
	}
	if _, err := b.FilesDownloadPrepare(ctx, ops.FilesDownloadPrepareArgs{FilesBase: ops.FilesBase{Cell: cellA}, Path: "/.nexus/x", MaxBytes: 100}); err == nil || err.(*ops.Error).Code != ops.CodeFilesPathDenied {
		t.Errorf("system path: %v", err)
	}
}

func TestFileUploadGoesThroughTheCellAndCleansUp(t *testing.T) {
	m, b := newMock(t)
	ctx := context.Background()
	createCell(t, b, cellA)
	m.exec = streamExec(map[string]int{"/srv/project": -1})
	prep, err := b.FilesUploadPrepare(ctx, ops.FilesUploadPrepareArgs{FilesBase: ops.FilesBase{Cell: cellA}, Dir: "/", Name: "logo.png", MaxBytes: 1000})
	if err != nil {
		t.Fatal(err)
	}
	data := append([]byte{0x89, 'P', 'N', 'G', 0}, bytes.Repeat([]byte{7}, 500)...)
	n, err := b.FileUpload(ctx, prep.Ticket, bytes.NewReader(data))
	if err != nil || n != int64(len(data)) {
		t.Fatalf("%d %v", n, err)
	}
	var tmp string
	for k, v := range m.files {
		if strings.Contains(k, ".nexus-upload-") {
			tmp = k
			if !bytes.Equal(v, data) {
				t.Error("the temporary file must hold the bytes")
			}
			if h := m.fileHdr[k]; h.Get("X-Incus-uid") != "1000" || h.Get("X-Incus-mode") != "0644" {
				t.Errorf("the file belongs to the project user: %v", h)
			}
		}
	}
	if tmp == "" || !m.saw("/usr/bin/mv -f -T -- /srv/project/.nexus-upload-") || !m.saw("/srv/project/logo.png") {
		t.Errorf("upload then rename into place: %v", m.execLog())
	}
	// a body over the limit is refused and the temporary file is removed
	prep, _ = b.FilesUploadPrepare(ctx, ops.FilesUploadPrepareArgs{FilesBase: ops.FilesBase{Cell: cellA}, Dir: "/", Name: "big.bin", MaxBytes: 100})
	m.execs = nil
	if _, err := b.FileUpload(ctx, prep.Ticket, bytes.NewReader(data)); err == nil || err.(*ops.Error).Code != ops.CodeFilesTooLarge {
		t.Fatalf("oversize: %v", err)
	}
	if !m.saw("/usr/bin/rm -f -- /srv/project/.nexus-upload-") || m.saw("/usr/bin/mv") {
		t.Errorf("clean up, no rename: %v", m.execLog())
	}
	if _, err := b.FileUpload(ctx, prep.Ticket, bytes.NewReader(nil)); err == nil || err.(*ops.Error).Code != ops.CodeInvalidTransfer {
		t.Errorf("a ticket works once: %v", err)
	}
	// target directory must exist and be a directory
	if _, err := b.FilesUploadPrepare(ctx, ops.FilesUploadPrepareArgs{FilesBase: ops.FilesBase{Cell: cellA}, Dir: "/nope", Name: "x", MaxBytes: 10}); err == nil {
		t.Error("unknown directory")
	}
}

func TestTerminalIsAnExecWebsocketWithAFixedVector(t *testing.T) {
	m, b := newMock(t)
	ctx := context.Background()
	createCell(t, b, cellA)
	m.exec = streamExec(nil)
	var mu sync.Mutex
	var resizes []string
	got := make(chan string, 4)
	m.ws = func(w http.ResponseWriter, r *http.Request) {
		secret := r.URL.Query().Get("secret")
		c, err := ws.Upgrade(w, r, 1<<20, nil)
		if err != nil {
			return
		}
		defer c.Close(ws.CloseNormal, "")
		for {
			op, data, err := c.ReadMessage()
			if err != nil {
				return
			}
			switch {
			case secret == "secret-control":
				mu.Lock()
				resizes = append(resizes, string(data))
				mu.Unlock()
			case op == ws.OpBinary && string(data) == "ls\r":
				_ = c.WriteMessage(ws.OpBinary, []byte("a.txt\r\n"))
				got <- "ok"
			case op == ws.OpBinary && string(data) == "exit\r":
				return
			}
		}
	}
	prep, err := b.TerminalOpen(ctx, ops.TerminalOpenArgs{FilesBase: ops.FilesBase{Cell: cellA}, Cols: 100, Rows: 30, MaxMinutes: 30, IdleMinutes: 10})
	if err != nil {
		t.Fatal(err)
	}
	s, lim, err := b.TerminalAttach(ctx, prep.Ticket)
	if err != nil {
		t.Fatal(err)
	}
	defer s.Close()
	if lim.MaxDuration != 30*time.Minute || lim.Idle != 10*time.Minute {
		t.Errorf("%+v", lim)
	}
	// the exec request: fixed argv, project user, fixed environment, working directory = root
	var req map[string]any
	for _, o := range m.execOpts {
		if o["wait-for-websocket"] == true {
			req = o
		}
	}
	if req == nil {
		t.Fatalf("no exec with websocket: %v", m.execLog())
	}
	if cmd, _ := json.Marshal(req["command"]); string(cmd) != `["/bin/bash","-l"]` {
		t.Errorf("fixed argv expected: %s", cmd)
	}
	if req["user"] != float64(1000) || req["group"] != float64(1000) || req["cwd"] != "/srv/project" || req["interactive"] != true {
		t.Errorf("project user, never root: %v", req)
	}
	env, _ := req["environment"].(map[string]any)
	if len(env) != 4 || env["TERM"] != "xterm-256color" || env["HOME"] != "/home/project" {
		t.Errorf("fixed environment: %v", env)
	}
	if _, err := s.Write([]byte("ls\r")); err != nil {
		t.Fatal(err)
	}
	buf := make([]byte, 64)
	n, err := s.Read(buf)
	if err != nil || string(buf[:n]) != "a.txt\r\n" {
		t.Fatalf("%q %v", buf[:n], err)
	}
	if err := s.Resize(120, 40); err != nil {
		t.Fatal(err)
	}
	_, _ = s.Write([]byte("exit\r"))
	if _, err := s.Read(buf); err == nil {
		t.Error("the end of the process ends the stream")
	}
	deadline := time.Now().Add(2 * time.Second)
	for {
		mu.Lock()
		n := len(resizes)
		mu.Unlock()
		if n == 1 || time.Now().After(deadline) {
			break
		}
		time.Sleep(10 * time.Millisecond)
	}
	mu.Lock()
	defer mu.Unlock()
	if len(resizes) != 1 || !strings.Contains(resizes[0], `"command":"window-resize"`) || !strings.Contains(resizes[0], `"width":"120"`) || !strings.Contains(resizes[0], `"height":"40"`) {
		t.Errorf("control socket: %v", resizes)
	}
	if _, _, err := b.TerminalAttach(ctx, prep.Ticket); err == nil {
		t.Error("a ticket works once")
	}
}

// An operator who asked for root gets root INSIDE the cell (uid 0, HOME /root); the vector and the rest of the environment stay fixed.
func TestTerminalAsRootStaysInsideTheCell(t *testing.T) {
	m, b := newMock(t)
	ctx := context.Background()
	createCell(t, b, cellA)
	m.exec = streamExec(nil)
	m.ws = func(w http.ResponseWriter, r *http.Request) {
		if c, err := ws.Upgrade(w, r, 1<<20, nil); err == nil {
			defer c.Close(ws.CloseNormal, "")
			_, _, _ = c.ReadMessage()
		}
	}
	prep, err := b.TerminalOpen(ctx, ops.TerminalOpenArgs{FilesBase: ops.FilesBase{Cell: cellA}, Cols: 100, Rows: 30, MaxMinutes: 5, IdleMinutes: 2, AsRoot: true})
	if err != nil {
		t.Fatal(err)
	}
	s, _, err := b.TerminalAttach(ctx, prep.Ticket)
	if err != nil {
		t.Fatal(err)
	}
	defer s.Close()
	var req map[string]any
	for _, o := range m.execOpts {
		if o["wait-for-websocket"] == true {
			req = o
		}
	}
	if req == nil || req["user"] != float64(0) || req["group"] != float64(0) {
		t.Fatalf("root inside the cell: %v", req)
	}
	if cmd, _ := json.Marshal(req["command"]); string(cmd) != `["/bin/bash","-l"]` {
		t.Errorf("argv stays fixed: %s", cmd)
	}
	if env, _ := req["environment"].(map[string]any); len(env) != 4 || env["HOME"] != "/root" {
		t.Errorf("fixed environment: %v", env)
	}
}
