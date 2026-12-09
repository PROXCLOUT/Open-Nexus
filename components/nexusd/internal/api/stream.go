package api

import (
	"encoding/json"
	"errors"
	"io"
	"net/http"
	"net/url"
	"strconv"
	"sync"
	"sync/atomic"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/backend"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ws"
)

// Stream endpoints (contracts/nexusd-ops.md, "Terminal" and "Dateien"). Like GET /v1/exports/{id} they carry no
// signature: the single-use ticket from terminal.open / files.download.prepare / files.upload.prepare is the
// authority. They are reached by the stream relay of the control plane over the management network, never by a browser.
//
//	GET /v1/terminal/{ticket}   WebSocket: binary frames = PTY bytes, JSON text frames `resize` / `ping` / `closed`
//	GET /v1/files/{ticket}      the file, Content-Length, X-Nexus-File-Name (percent-encoded)
//	PUT /v1/files/{ticket}      the body is stored into the cell (size limit of the ticket), `{ok, result:{size}}`

const (
	maxTerminalMsg   = 1 << 20
	terminalChunk    = 32 << 10
	terminalTickRate = time.Second
	idleWarning      = 60 * time.Second
)

func (h *Handler) registerStreams() {
	h.mux.HandleFunc("GET /v1/terminal/{ticket}", h.handleTerminal)
	h.mux.HandleFunc("GET /v1/files/{ticket}", h.handleFileDownload)
	h.mux.HandleFunc("PUT /v1/files/{ticket}", h.handleFileUpload)
}

func (h *Handler) streamError(w http.ResponseWriter, what string, err error) {
	var oe *ops.Error
	if !errors.As(err, &oe) {
		h.log.Error(what+" failure", "err", err)
		oe = ops.Errorf(ops.CodeBackend, "backend failure")
	}
	h.reply(w, oe.Status(), oe)
}

func (h *Handler) handleFileDownload(w http.ResponseWriter, r *http.Request) {
	d, err := h.b.FileDownload(r.Context(), r.PathValue("ticket"))
	if err != nil {
		h.streamError(w, "download", err)
		return
	}
	defer d.Body.Close()
	_ = http.NewResponseController(w).SetWriteDeadline(time.Time{}) // big files outlive the server's write timeout
	w.Header().Set("Content-Type", "application/octet-stream")
	w.Header().Set("Content-Length", strconv.FormatInt(d.Size, 10))
	w.Header().Set("X-Nexus-File-Name", url.PathEscape(d.Name))
	n, err := io.Copy(w, d.Body)
	h.log.Info("file streamed", "bytes", n, "complete", err == nil && n == d.Size)
}

// handleImport serves PUT /v1/imports/{ticket}: the relay pushes the export of a move between nodes (ADR-0029, MN-30). Like the file upload the
// single-use ticket of cell.import.prepare is the authority; size and hash were announced in that signed call and are enforced while writing.
func (h *Handler) handleImport(w http.ResponseWriter, r *http.Request) {
	if e := h.workerActive(); e != nil {
		h.reply(w, e.Status(), e)
		return
	}
	rc := http.NewResponseController(w)
	_ = rc.SetReadDeadline(time.Time{})
	_ = rc.SetWriteDeadline(time.Time{})
	n, err := h.staging.Receive(r.PathValue("ticket"), r.Body)
	if err != nil {
		h.streamError(w, "import", err)
		return
	}
	h.log.Info("import staged", "bytes", n)
	writeJSON(w, http.StatusOK, []byte(`{"ok":true,"result":{"sizeBytes":`+strconv.FormatInt(n, 10)+`}}`))
}

func (h *Handler) handleFileUpload(w http.ResponseWriter, r *http.Request) {
	rc := http.NewResponseController(w)
	_ = rc.SetReadDeadline(time.Time{})
	_ = rc.SetWriteDeadline(time.Time{})
	n, err := h.b.FileUpload(r.Context(), r.PathValue("ticket"), r.Body)
	if err != nil {
		h.streamError(w, "upload", err)
		return
	}
	h.log.Info("file stored", "bytes", n)
	writeJSON(w, http.StatusOK, []byte(`{"ok":true,"result":{"size":`+strconv.FormatInt(n, 10)+`}}`))
}

type terminalFrame struct {
	Type   string `json:"type"`
	Cols   int    `json:"cols"`
	Rows   int    `json:"rows"`
	Reason string `json:"reason,omitempty"`
}

func (h *Handler) handleTerminal(w http.ResponseWriter, r *http.Request) {
	sess, lim, err := h.b.TerminalAttach(r.Context(), r.PathValue("ticket"))
	if err != nil {
		h.streamError(w, "terminal", err)
		return
	}
	c, err := ws.Upgrade(w, r, maxTerminalMsg, nil)
	if err != nil {
		sess.Close()
		return
	}
	h.log.Info("terminal attached")
	runTerminal(c, sess, lim)
	h.log.Info("terminal closed")
}

// runTerminal pumps both directions until one side ends or a limit is reached, then tells the peer why.
func runTerminal(c *ws.Conn, sess backend.TerminalSession, lim backend.TerminalLimits) {
	var last atomic.Int64
	last.Store(time.Now().UnixNano())
	touch := func() { last.Store(time.Now().UnixNano()) }
	var once sync.Once
	end := func(reason string) {
		once.Do(func() {
			if sr, ok := sess.(interface{ SetReason(string) }); ok {
				sr.SetReason(reason) // the host shell records why it ended
			}
			b, _ := json.Marshal(terminalFrame{Type: "closed", Reason: reason})
			_ = c.WriteMessage(ws.OpText, b)
			_ = sess.Close()
			_ = c.Close(ws.CloseNormal, reason)
		})
	}
	done := make(chan struct{})
	defer close(done)

	// process -> browser
	go func() {
		buf := make([]byte, terminalChunk)
		for {
			n, err := sess.Read(buf)
			if n > 0 {
				touch()
				if c.WriteMessage(ws.OpBinary, buf[:n]) != nil {
					end("disconnected")
					return
				}
			}
			if err != nil {
				end("closed_by_user")
				return
			}
		}
	}()
	// limits
	go func() {
		start := time.Now()
		var warnedFor int64
		t := time.NewTicker(terminalTickRate)
		defer t.Stop()
		for {
			select {
			case <-done:
				return
			case now := <-t.C:
				switch {
				case lim.MaxDuration > 0 && now.Sub(start) >= lim.MaxDuration:
					end("max_time")
					return
				case lim.Idle > 0 && now.Sub(time.Unix(0, last.Load())) >= lim.Idle:
					end("idle")
					return
				case lim.Idle > idleWarning && now.Sub(time.Unix(0, last.Load())) >= lim.Idle-idleWarning:
					// once per idle period: the UI shows the countdown (contract TerminalSession)
					if last.Load() != warnedFor {
						warnedFor = last.Load()
						b, _ := json.Marshal(map[string]any{"type": "warning", "key": "terminal.idle_warning", "params": map[string]int{"seconds": int(idleWarning / time.Second)}})
						_ = c.WriteMessage(ws.OpText, b)
					}
				}
			}
		}
	}()
	// browser -> process
	for {
		op, data, err := c.ReadMessage()
		if err != nil {
			end("disconnected")
			return
		}
		touch()
		switch op {
		case ws.OpBinary:
			if _, err := sess.Write(data); err != nil {
				end("closed_by_user")
				return
			}
		case ws.OpText:
			var f terminalFrame
			if json.Unmarshal(data, &f) != nil {
				continue
			}
			switch f.Type {
			case "resize":
				if f.Cols >= 20 && f.Cols <= 500 && f.Rows >= 5 && f.Rows <= 200 {
					_ = sess.Resize(f.Cols, f.Rows)
				}
			case "ping":
				b, _ := json.Marshal(terminalFrame{Type: "pong"})
				_ = c.WriteMessage(ws.OpText, b)
			}
		}
	}
}
