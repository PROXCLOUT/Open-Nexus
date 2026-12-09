package relay

// Moving a cell between nodes (ADR-0029, MN-30). The target of a move has no route to the source (star: workers never talk to each other and
// have no channel to the main server), so the relay carries the export: it reads GET /v1/exports/{exportId} on the source (transfer token of
// cell.export) and writes PUT /v1/imports/{ticket} on the target (ticket of cell.import.prepare), streaming, never to disk. Both ends are
// named the way stream registrations name them: `unix:/socket` (the local node) or `node:<id>` (an ADMITTED worker, reached over mTLS with
// the pinned key; never an address from the call). The control plane signs the call; size and hash were announced to both nodes in signed
// operations and are checked here on the way and again by the target.

import (
	"context"
	"crypto/sha256"
	"crypto/subtle"
	"encoding/hex"
	"encoding/json"
	"errors"
	"io"
	"net/http"
	"net/url"
	"regexp"
	"strings"
	"time"
)

// Limits of a transfer.
const (
	maxTransferBody  = 4 << 10
	maxTransferBytes = 8 << 30 // ops.MaxImportBytes
	transferTimeout  = 2 * time.Hour
)

var (
	exportIDRe      = regexp.MustCompile(`^[A-Za-z0-9_-]{1,64}$`)
	transferTokenRe = regexp.MustCompile(`^[A-Za-z0-9_.~-]{8,256}$`)
)

// Transfer is what the control plane asks for with POST /v1/transfers.
type Transfer struct {
	Source        string `json:"source"` // unix:/socket | node:<id>
	ExportID      string `json:"exportId"`
	TransferToken string `json:"transferToken"`
	Target        string `json:"target"` // unix:/socket | node:<id>
	Ticket        string `json:"ticket"`
	SHA256        string `json:"sha256"`
	SizeBytes     int64  `json:"sizeBytes"`
}

func (t Transfer) valid() bool {
	return t.Source != t.Target && exportIDRe.MatchString(t.ExportID) && transferTokenRe.MatchString(t.TransferToken) &&
		ticketRe.MatchString(t.Ticket) && hashRe.MatchString(t.SHA256) && t.SizeBytes > 0 && t.SizeBytes <= maxTransferBytes &&
		(strings.HasPrefix(t.Source, "node:") || strings.HasPrefix(t.Target, "node:")) // a move on one host never needs the relay
}

// hashingReader hashes what passes and counts it.
type hashingReader struct {
	r io.Reader
	h interface {
		io.Writer
		Sum([]byte) []byte
	}
	n int64
}

func (h *hashingReader) Read(p []byte) (int, error) {
	n, err := h.r.Read(p)
	h.n += int64(n)
	_, _ = h.h.Write(p[:n])
	return n, err
}

func (r *Relay) handleTransfer(w http.ResponseWriter, req *http.Request) {
	_ = http.NewResponseController(w).SetReadDeadline(time.Now().Add(10 * time.Second))
	body, err := io.ReadAll(http.MaxBytesReader(w, req.Body, maxTransferBody))
	if err != nil {
		fail(w, 400, "args.invalid")
		return
	}
	if !r.verify(req, body) {
		r.cfg.Log.Warn("transfer rejected", "remote", req.RemoteAddr)
		fail(w, 401, "auth.invalid_signature")
		return
	}
	var t Transfer
	dec := json.NewDecoder(strings.NewReader(string(body)))
	dec.DisallowUnknownFields()
	if dec.Decode(&t) != nil || dec.More() || !t.valid() {
		fail(w, 400, "args.invalid")
		return
	}
	src, e := r.nodeAllowed(t.Source)
	if e == nil && src.network == "tcp" && src.tls == nil {
		e = &relayErr{400, "args.invalid"} // the development loopback form is a stream target, never a move end
	}
	if e != nil {
		fail(w, e.status, e.code)
		return
	}
	dst, e := r.nodeAllowed(t.Target)
	if e == nil && dst.network == "tcp" && dst.tls == nil {
		e = &relayErr{400, "args.invalid"}
	}
	if e != nil {
		fail(w, e.status, e.code)
		return
	}
	rc := http.NewResponseController(w)
	_ = rc.SetReadDeadline(time.Time{})
	_ = rc.SetWriteDeadline(time.Time{})
	ctx, cancel := context.WithTimeout(req.Context(), transferTimeout)
	defer cancel()

	in, err := http.NewRequestWithContext(ctx, http.MethodGet, src.u.String()+"/v1/exports/"+url.PathEscape(t.ExportID), nil)
	if err != nil {
		fail(w, 500, "backend.error")
		return
	}
	in.Header.Set("X-Nexus-Transfer-Token", t.TransferToken)
	resp, err := r.streamClient(src).Do(in)
	if err != nil {
		r.failNode(w, src, err)
		return
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		passError(w, resp)
		return
	}
	if resp.ContentLength >= 0 && resp.ContentLength != t.SizeBytes {
		fail(w, 409, "transfer.integrity")
		return
	}
	hr := &hashingReader{r: io.LimitReader(resp.Body, t.SizeBytes), h: sha256.New()}
	out, err := http.NewRequestWithContext(ctx, http.MethodPut, dst.u.String()+"/v1/imports/"+url.PathEscape(t.Ticket), hr)
	if err != nil {
		fail(w, 500, "backend.error")
		return
	}
	out.ContentLength = t.SizeBytes
	out.Header.Set("Content-Type", "application/octet-stream")
	put, err := r.streamClient(dst).Do(out)
	if err != nil {
		r.failNode(w, dst, err)
		return
	}
	defer put.Body.Close()
	reply, _ := io.ReadAll(io.LimitReader(put.Body, 4<<10))
	if put.StatusCode == http.StatusOK && (hr.n != t.SizeBytes || subtle.ConstantTimeCompare([]byte(hex.EncodeToString(hr.h.Sum(nil))), []byte(t.SHA256)) != 1) {
		// the target checks the same and must have refused; an OK here means something is badly wrong: never report success
		r.cfg.Log.Error("transfer: the target accepted a stream that does not match", "bytes", hr.n)
		fail(w, 409, "transfer.integrity")
		return
	}
	r.cfg.Log.Info("transfer relayed", "bytes", hr.n, "status", put.StatusCode)
	writeJSON(w, put.StatusCode, string(reply))
}

// streamClient is the client for a stream end: the pinned worker client (no overall timeout: a move can take long) or the socket client.
func (r *Relay) streamClient(t *target) *http.Client {
	if t.client != nil {
		c := *t.client
		c.Timeout = 0
		return &c
	}
	return r.clientFor(t)
}

func (r *Relay) failNode(w http.ResponseWriter, t *target, err error) {
	if t.ref.id != "" {
		e := r.classify(t.ref.id, err)
		fail(w, e.status, e.code)
		return
	}
	if errors.Is(err, context.DeadlineExceeded) {
		fail(w, 504, "node.unreachable")
		return
	}
	r.cfg.Log.Warn("transfer: node unreachable", "err", err)
	fail(w, 502, "node.unreachable")
}

// passError hands the small JSON error of nexusd on, never a stream.
func passError(w http.ResponseWriter, resp *http.Response) {
	body, _ := io.ReadAll(io.LimitReader(resp.Body, 4<<10))
	status := resp.StatusCode
	if status < 400 {
		status = 502
	}
	writeJSON(w, status, string(body))
}
