// Package relay is the stream relay of the control plane: the browser-facing end of the web terminal and of the
// binary file upload and download.
//
// Why a second binary of the nexusd module and not part of the PHP control plane or of nexusd: PHP's request model
// cannot hold a WebSocket or stream gigabytes; nexusd must never be reachable by a browser and keeps its
// management listener small. The relay shares the signature scheme, the trusted-key format and the WebSocket code with
// nexusd (same module), runs next to the control plane and executes nothing: it only copies bytes between the browser
// and the stream endpoints of nexusd (GET /v1/terminal/{ticket}, GET|PUT /v1/files/{ticket}) over the management
// network. Files and terminal output never touch the disk of the relay or of any host.
//
// Flow: the control plane creates a random token for the browser, keeps only its SHA-256 and registers the stream
// with a signed request (POST /v1/streams: kind, token hash, node address, the nexusd ticket, limits). The relay
// keeps the registration in memory for at most 60 s; the browser's first request with the token consumes it (single
// use). A relay restart drops all registrations, which is intended.
package relay

import (
	"bytes"
	"context"
	"crypto/ed25519"
	"crypto/mldsa"
	"crypto/sha256"
	"crypto/tls"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"net"
	"net/http"
	"net/netip"
	"net/url"
	"regexp"
	"strconv"
	"strings"
	"sync"
	"sync/atomic"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/pqsig"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pubkey"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ws"
)

// TerminalSubprotocol is what the browser asks for (contract TerminalSession); the relay answers it.
const TerminalSubprotocol = "nexus.terminal.v1"

// Limits.
const (
	maxSkew         = 60 * time.Second
	maxRegisterBody = 8 << 10
	maxRegistered   = 4096
	// MaxTTL is how long a registration can be redeemed (the nexusd ticket lives 60 s as well).
	MaxTTL          = 60 * time.Second
	maxTerminalMsg  = 1 << 20
	maxUploadBytes  = 2 << 30
	maxDownloadWait = 30 * time.Second
)

var (
	actorRe  = regexp.MustCompile(`^(user|automation|agent|extension|support|system):([A-Za-z0-9._-]{1,64})(?:;obo=([A-Za-z0-9._-]{1,64}))?$`)
	hashRe   = regexp.MustCompile(`^[0-9a-f]{64}$`)
	ticketRe = regexp.MustCompile(`^[A-Za-z0-9_-]{16,128}$`)
	tokenRe  = regexp.MustCompile(`^[A-Za-z0-9_-]{32,128}$`)
	// no control characters, no path separators: the name only ends up in Content-Disposition
	fileNameRe = regexp.MustCompile(`^[^\x00-\x1f\x7f/\\]{1,255}$`)
)

// Registration is what the control plane announces with POST /v1/streams.
type Registration struct {
	Kind      string `json:"kind"`      // terminal | download | upload
	TokenHash string `json:"tokenHash"` // hex SHA-256 of the token the browser will present
	Node      string `json:"node"`      // http://<ip>:<port> of nexusd on the management network
	Ticket    string `json:"ticket"`    // the single-use ticket of nexusd (never sent to the browser)
	MaxBytes  int64  `json:"maxBytes"`  // upload: limit; download: expected size (0 = unknown)
	FileName  string `json:"fileName"`  // download: suggested name
}

type entry struct {
	Registration
	expires time.Time
}

// Config configures a Relay.
type Config struct {
	Keys []ed25519.PublicKey // trusted control plane keys
	// PQKeys are the trusted ML-DSA-65 keys of the control plane (HP-08). With one, a stream registration needs X-Nexus-Signature-PQ too.
	PQKeys []pubkey.Key
	// AllowedOrigins are the origins of the panel (https://panel.example.com). A browser request with another
	// Origin is refused; requests without Origin (same-origin GET, curl) pass.
	AllowedOrigins []string
	// AdmittedDir holds admitted-nodes.json and joining-nodes.json (written by nexusd; the ONLY source of worker targets and pins).
	// Empty: this relay serves the local node only.
	AdmittedDir string
	// TLSCert is the transport certificate (key relay-tls.key) presented to workers; required together with AdmittedDir.
	TLSCert tls.Certificate
	// TLSKeyPath is the file of TLSCert's key; GET /v1/transport-key also names `<path>.next` and `<path>.old` while a key change runs (MN-31).
	TLSKeyPath string
	// PQKey is the ML-DSA-65 half of the transport identity (MN-40): it signs the channel proof towards workers (MN-41) and is listed in
	// GET /v1/transport-key next to the Ed25519 key. nil: classical only (a worker that pins an ML-DSA-65 relay key then refuses the relay).
	PQKey *mldsa.PrivateKey
	// Bridge is the cell bridge of this host; worker addresses inside it are refused (default 10.77.0.0/24).
	Bridge netip.Prefix
	// DevPlainLoopback accepts `http://127.0.0.1:<port>` stream targets (the fake stack of the development host and tests only; never set in
	// production: workers are reached over mTLS, the local node over its unix socket).
	DevPlainLoopback bool
	Log              *slog.Logger
	Now              func() time.Time
	// Client reaches nexusd (tests replace it); nil = a client without proxy and redirects.
	Client *http.Client
}

// Relay is the http.Handler.
type Relay struct {
	cfg      Config
	mux      *http.ServeMux
	verifier *pqsig.Verifier // from cfg.Keys and cfg.PQKeys; nil (nothing verifies) without an Ed25519 key

	mu      sync.Mutex
	reg     map[string]entry
	clients map[string]*http.Client
	ns      *nodeState
}

// New returns a relay.
func New(cfg Config) *Relay {
	if cfg.Log == nil {
		cfg.Log = slog.Default()
	}
	if cfg.Now == nil {
		cfg.Now = time.Now
	}
	r := &Relay{cfg: cfg, reg: map[string]entry{}, clients: map[string]*http.Client{}, ns: newNodeState()}
	if v, err := pqsig.NewVerifierFrom(cfg.Keys, cfg.PQKeys); err == nil {
		r.verifier = v
	} else {
		cfg.Log.Warn("relay: no usable trusted key set, every registration is refused", "err", err)
	}
	r.mux = http.NewServeMux()
	r.mux.HandleFunc("GET /v1/health", func(w http.ResponseWriter, _ *http.Request) { writeJSON(w, 200, `{"ok":true}`) })
	r.mux.HandleFunc("POST /v1/streams", r.handleRegister)
	r.mux.HandleFunc("POST /v1/nodes/{nodeId}/ops", r.handleNodeOps)
	r.mux.HandleFunc("GET /v1/nodes/{nodeId}/events", r.handleNodeEvents)
	r.mux.HandleFunc("POST /v1/nodes/{nodeId}/join-proof", r.handleJoinProof)
	r.mux.HandleFunc("POST /v1/transfers", r.handleTransfer)
	r.mux.HandleFunc("POST /v1/nodes/{nodeId}/rekey-proof", r.handleRekeyProof)
	r.mux.HandleFunc("GET /v1/transport-key", r.handleTransportKey)
	r.mux.HandleFunc("GET /ws/terminal/{token}", r.handleTerminal)
	r.mux.HandleFunc("GET /stream/download/{token}", r.handleDownload)
	r.mux.HandleFunc("POST /stream/upload/{token}", r.handleUpload)
	r.mux.HandleFunc("PUT /stream/upload/{token}", r.handleUpload)
	r.mux.HandleFunc("OPTIONS /stream/upload/{token}", r.handlePreflight)
	return r
}

// ServeHTTP implements http.Handler.
func (r *Relay) ServeHTTP(w http.ResponseWriter, req *http.Request) {
	w.Header().Set("Cache-Control", "no-store")
	w.Header().Set("X-Content-Type-Options", "nosniff")
	r.mux.ServeHTTP(w, req)
}

func writeJSON(w http.ResponseWriter, status int, body string) {
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(status)
	_, _ = io.WriteString(w, body)
}

func fail(w http.ResponseWriter, status int, code string) {
	b, _ := json.Marshal(map[string]any{"ok": false, "error": map[string]string{"code": code}})
	writeJSON(w, status, string(b))
}

// ---- registration (signed by the control plane) ---------------------------

func (r *Relay) verify(req *http.Request, body []byte) bool { return r.verifyMaterial(req, "", body) }

// verifyMaterial checks ts "\n" actor "\n" bound payload; bound is "" or "node:<id>\n" (the node binding of the signature scheme).
func (r *Relay) verifyMaterial(req *http.Request, bound string, body []byte) bool {
	sig, err := base64.StdEncoding.DecodeString(req.Header.Get("X-Nexus-Signature"))
	ts := req.Header.Get("X-Nexus-Timestamp")
	if err != nil || len(sig) != ed25519.SignatureSize || ts == "" {
		return false
	}
	actor := req.Header.Get("X-Nexus-Actor")
	if !actorRe.MatchString(actor) {
		return false
	}
	msg := []byte(ts + "\n" + actor + "\n" + bound + string(body))
	var pqSig []byte
	if v := req.Header.Get("X-Nexus-Signature-PQ"); v != "" {
		if pqSig, err = base64.StdEncoding.DecodeString(v); err != nil {
			return false
		}
	}
	if r.verifier == nil || r.verifier.Verify(msg, sig, pqSig) != nil {
		return false
	}
	t, err := time.Parse(time.RFC3339, ts)
	if err != nil {
		if n, perr := strconv.ParseInt(ts, 10, 64); perr == nil {
			t, err = time.Unix(n, 0), nil
		}
	}
	d := r.cfg.Now().Sub(t)
	return err == nil && d < maxSkew && d > -maxSkew
}

// target is the stream endpoint of one nexusd: its unix socket (same host), a worker over mTLS (node:<id>, key pinned from the list of admitted
// nodes) or, for the development stack only, loopback HTTP.
type target struct {
	u       *url.URL // https://<addr> for a worker; http://localhost for a socket
	network string
	addr    string
	tls     *tls.Config // worker only (http/1.1 for the WebSocket)
	ref     nodeRef
	client  *http.Client // worker only
	relay   *Relay       // worker only: TLS plus the channel proof (MN-41)
}

func (t *target) dial(ctx context.Context) (net.Conn, error) {
	c, err := (&net.Dialer{Timeout: 5 * time.Second}).DialContext(ctx, t.network, t.addr)
	if err != nil || t.tls == nil {
		return c, err
	}
	if t.relay != nil {
		tc, _, err := t.relay.secure(ctx, c, t.tls, t.ref.id, t.ref.keys)
		if err != nil {
			return nil, err // never a typed nil inside the interface
		}
		return tc, nil
	}
	tc := tls.Client(c, t.tls)
	if err := tc.HandshakeContext(ctx); err != nil {
		c.Close()
		return nil, err
	}
	return tc, nil
}

var socketRe = regexp.MustCompile(`^/[A-Za-z0-9._/-]{1,200}$`)

// nodeAllowed resolves a registration's `node`: `unix:/absolute/socket` (nexusd on the same host), `node:<nodeId>` (an ADMITTED worker, reached
// over mTLS with the key from admitted-nodes.json; never an address from the caller) and, only with DevPlainLoopback, `http://127.0.0.1:<port>`.
// Names and public addresses are never accepted: a worker is an entry of the list.
func (r *Relay) nodeAllowed(nodeSpec string) (*target, *relayErr) {
	if sock, ok := strings.CutPrefix(nodeSpec, "unix:"); ok {
		if !socketRe.MatchString(sock) || strings.Contains(sock, "..") {
			return nil, &relayErr{400, "args.invalid"}
		}
		return &target{u: &url.URL{Scheme: "http", Host: "localhost"}, network: "unix", addr: sock}, nil
	}
	if id, ok := strings.CutPrefix(nodeSpec, "node:"); ok {
		return r.workerTarget(id)
	}
	if !r.cfg.DevPlainLoopback {
		return nil, &relayErr{400, "args.invalid"}
	}
	u, err := url.Parse(nodeSpec)
	if err != nil || u.Scheme != "http" || u.Path != "" && u.Path != "/" || u.RawQuery != "" || u.User != nil || u.Port() == "" {
		return nil, &relayErr{400, "args.invalid"}
	}
	ip, err := netip.ParseAddr(u.Hostname())
	if err != nil || !ip.IsLoopback() {
		return nil, &relayErr{400, "args.invalid"}
	}
	return &target{u: &url.URL{Scheme: "http", Host: u.Host}, network: "tcp", addr: u.Host}, nil
}

// clientFor returns the HTTP client for a target (one per socket path; a worker has its pinned client; a configured Client wins, for tests).
func (r *Relay) clientFor(t *target) *http.Client {
	if t.client != nil {
		return t.client
	}
	if r.cfg.Client != nil {
		return r.cfg.Client
	}
	r.mu.Lock()
	defer r.mu.Unlock()
	key := t.network + ":" + t.addr
	if c, ok := r.clients[key]; ok {
		return c
	}
	c := &http.Client{
		Transport: &http.Transport{
			Proxy:                 nil,
			DialContext:           func(ctx context.Context, _, _ string) (net.Conn, error) { return t.dial(ctx) },
			ResponseHeaderTimeout: maxDownloadWait,
			MaxIdleConnsPerHost:   2,
			IdleConnTimeout:       30 * time.Second,
		},
		CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
	}
	r.clients[key] = c
	return c
}

func (r *Relay) handleRegister(w http.ResponseWriter, req *http.Request) {
	_ = http.NewResponseController(w).SetReadDeadline(time.Now().Add(10 * time.Second)) // no slow-body holding of unauthenticated requests
	body, err := io.ReadAll(http.MaxBytesReader(w, req.Body, maxRegisterBody))
	if err != nil {
		fail(w, 400, "args.invalid")
		return
	}
	if !r.verify(req, body) {
		r.cfg.Log.Warn("registration rejected", "remote", req.RemoteAddr)
		fail(w, 401, "auth.invalid_signature")
		return
	}
	var g Registration
	dec := json.NewDecoder(strings.NewReader(string(body)))
	dec.DisallowUnknownFields()
	if err := dec.Decode(&g); err != nil {
		fail(w, 400, "op.invalid")
		return
	}
	if _, e := r.nodeAllowed(g.Node); e != nil || !hashRe.MatchString(g.TokenHash) || !ticketRe.MatchString(g.Ticket) {
		if e != nil && e.status != 400 {
			fail(w, e.status, e.code)
			return
		}
		fail(w, 400, "args.invalid")
		return
	}
	switch g.Kind {
	case "terminal":
		g.MaxBytes, g.FileName = 0, ""
	case "download":
		if g.MaxBytes < 0 || g.MaxBytes > 10<<30 || !fileNameRe.MatchString(g.FileName) {
			fail(w, 400, "args.invalid")
			return
		}
	case "upload":
		if g.MaxBytes < 1 || g.MaxBytes > maxUploadBytes {
			fail(w, 400, "args.invalid")
			return
		}
		g.FileName = ""
	default:
		fail(w, 400, "args.invalid")
		return
	}
	now := r.cfg.Now()
	r.mu.Lock()
	defer r.mu.Unlock()
	for h, e := range r.reg {
		if now.After(e.expires) {
			delete(r.reg, h)
		}
	}
	if _, dup := r.reg[g.TokenHash]; dup {
		fail(w, 409, "request.conflict")
		return
	}
	if len(r.reg) >= maxRegistered {
		fail(w, 429, "relay.busy")
		return
	}
	r.reg[g.TokenHash] = entry{Registration: g, expires: now.Add(MaxTTL)}
	writeJSON(w, 200, `{"ok":true}`)
}

// redeem consumes the registration of the token (single use; a wrong kind burns it as well).
func (r *Relay) redeem(kind, token string) (Registration, bool) {
	if !tokenRe.MatchString(token) {
		return Registration{}, false
	}
	sum := sha256.Sum256([]byte(token))
	h := hex.EncodeToString(sum[:])
	r.mu.Lock()
	defer r.mu.Unlock()
	e, ok := r.reg[h]
	if !ok {
		return Registration{}, false
	}
	delete(r.reg, h)
	if e.Kind != kind || r.cfg.Now().After(e.expires) {
		return Registration{}, false
	}
	return e.Registration, true
}

func (r *Relay) originOK(origin string) bool {
	if len(r.cfg.AllowedOrigins) == 0 {
		return false // without a configured panel origin no cross-origin request is trusted
	}
	for _, o := range r.cfg.AllowedOrigins {
		if strings.EqualFold(strings.TrimRight(o, "/"), origin) {
			return true
		}
	}
	return false
}

// sameOriginOrAllowed: a browser sends Origin on WebSocket handshakes and on cross-origin and POST requests.
// Requests without Origin are not browser cross-site requests.
func (r *Relay) sameOriginOrAllowed(req *http.Request) bool {
	o := req.Header.Get("Origin")
	if o == "" {
		return true
	}
	if r.originOK(o) {
		return true
	}
	return strings.EqualFold(o, "http://"+req.Host) || strings.EqualFold(o, "https://"+req.Host)
}

func (r *Relay) cors(w http.ResponseWriter, req *http.Request) {
	if o := req.Header.Get("Origin"); o != "" && r.originOK(o) {
		w.Header().Set("Access-Control-Allow-Origin", o)
		w.Header().Set("Vary", "Origin")
	}
}

func (r *Relay) handlePreflight(w http.ResponseWriter, req *http.Request) {
	if o := req.Header.Get("Origin"); o == "" || !r.originOK(o) {
		fail(w, 403, "origin.forbidden")
		return
	}
	r.cors(w, req)
	w.Header().Set("Access-Control-Allow-Methods", "POST, PUT")
	w.Header().Set("Access-Control-Allow-Headers", "Content-Type")
	w.Header().Set("Access-Control-Max-Age", "60")
	w.WriteHeader(http.StatusNoContent)
}

// ---- terminal ---------------------------------------------------------------

func (r *Relay) handleTerminal(w http.ResponseWriter, req *http.Request) {
	g, ok := r.redeem("terminal", req.PathValue("token"))
	if !ok {
		fail(w, 401, "auth.invalid_token")
		return
	}
	node, e := r.nodeAllowed(g.Node)
	if e != nil { // revoked (or the list changed) between registration and redemption
		fail(w, e.status, e.code)
		return
	}
	ctx, cancel := context.WithTimeout(req.Context(), 10*time.Second)
	nc, err := node.dial(ctx)
	if err != nil {
		cancel()
		r.cfg.Log.Warn("terminal: node unreachable", "err", err)
		fail(w, 502, "node.unreachable")
		return
	}
	up, err := ws.Dial(ctx, nc, node.u.Host, "/v1/terminal/"+g.Ticket, nil, maxTerminalMsg)
	cancel()
	if err != nil {
		nc.Close()
		r.cfg.Log.Warn("terminal: nexusd refused", "err", err)
		fail(w, 502, "node.refused")
		return
	}
	down, err := ws.Upgrade(w, req, maxTerminalMsg, func(o string) bool {
		return r.originOK(o) || strings.EqualFold(o, "http://"+req.Host) || strings.EqualFold(o, "https://"+req.Host)
	}, TerminalSubprotocol)
	if err != nil {
		up.Close(ws.CloseGoingAway, "")
		return
	}
	r.cfg.Log.Info("terminal relayed")
	pump(down, up)
	r.cfg.Log.Info("terminal ended")
}

// pump copies messages in both directions until one side ends, then closes both.
func pump(a, b *ws.Conn) {
	var once sync.Once
	stop := func() {
		once.Do(func() {
			_ = a.Close(ws.CloseNormal, "")
			_ = b.Close(ws.CloseNormal, "")
		})
	}
	// closedSeen: nexusd told the browser why the session ended; if the node side just vanishes, the browser hears node_offline
	var closedSeen atomic.Bool
	copyTo := func(src, dst *ws.Conn, fromNode bool, done chan<- struct{}) {
		defer close(done)
		defer stop()
		for {
			op, data, err := src.ReadMessage()
			if err != nil {
				if fromNode && !closedSeen.Load() {
					_ = dst.WriteMessage(ws.OpText, []byte(`{"type":"closed","reason":"node_offline"}`))
				}
				return
			}
			if fromNode && op == ws.OpText && bytes.Contains(data, []byte(`"type":"closed"`)) {
				closedSeen.Store(true)
			}
			if dst.WriteMessage(op, data) != nil {
				return
			}
		}
	}
	d1, d2 := make(chan struct{}), make(chan struct{})
	go copyTo(a, b, false, d1)
	go copyTo(b, a, true, d2)
	<-d1
	<-d2
}

// ---- download ---------------------------------------------------------------

func (r *Relay) handleDownload(w http.ResponseWriter, req *http.Request) {
	g, ok := r.redeem("download", req.PathValue("token"))
	if !ok {
		fail(w, 401, "auth.invalid_token")
		return
	}
	node, e := r.nodeAllowed(g.Node)
	if e != nil {
		fail(w, e.status, e.code)
		return
	}
	up, err := http.NewRequestWithContext(req.Context(), http.MethodGet, node.u.String()+"/v1/files/"+g.Ticket, nil)
	if err != nil {
		fail(w, 500, "backend.error")
		return
	}
	resp, err := r.clientFor(node).Do(up)
	if err != nil {
		r.cfg.Log.Warn("download: node unreachable", "err", err)
		fail(w, 502, "node.unreachable")
		return
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		// pass the error code of nexusd on (a small JSON body), never a stream
		body, _ := io.ReadAll(io.LimitReader(resp.Body, 4<<10))
		status := resp.StatusCode
		if status < 400 {
			status = 502
		}
		writeJSON(w, status, string(body))
		return
	}
	_ = http.NewResponseController(w).SetWriteDeadline(time.Time{})
	h := w.Header()
	h.Set("Content-Type", "application/octet-stream")
	h.Set("Content-Disposition", "attachment; filename*=UTF-8''"+url.PathEscape(g.FileName))
	if resp.ContentLength >= 0 {
		h.Set("Content-Length", strconv.FormatInt(resp.ContentLength, 10))
	}
	n, err := io.Copy(w, resp.Body)
	r.cfg.Log.Info("download relayed", "bytes", n, "complete", err == nil)
}

// ---- upload -----------------------------------------------------------------

func (r *Relay) handleUpload(w http.ResponseWriter, req *http.Request) {
	if !r.sameOriginOrAllowed(req) {
		fail(w, 403, "origin.forbidden")
		return
	}
	r.cors(w, req)
	g, ok := r.redeem("upload", req.PathValue("token"))
	if !ok {
		fail(w, 401, "auth.invalid_token")
		return
	}
	if req.ContentLength > g.MaxBytes {
		fail(w, 413, "files.too_large")
		return
	}
	_ = http.NewResponseController(w).SetReadDeadline(time.Time{})
	_ = http.NewResponseController(w).SetWriteDeadline(time.Time{})
	node, e := r.nodeAllowed(g.Node)
	if e != nil {
		fail(w, e.status, e.code)
		return
	}
	// never more than the limit, whatever the client announces; nexusd checks it again against its ticket
	body := http.MaxBytesReader(w, req.Body, g.MaxBytes)
	up, err := http.NewRequestWithContext(req.Context(), http.MethodPut, node.u.String()+"/v1/files/"+g.Ticket, body)
	if err != nil {
		fail(w, 500, "backend.error")
		return
	}
	up.ContentLength = req.ContentLength
	up.Header.Set("Content-Type", "application/octet-stream")
	resp, err := r.clientFor(node).Do(up)
	if err != nil {
		var mbe *http.MaxBytesError
		if errors.As(err, &mbe) {
			fail(w, 413, "files.too_large")
			return
		}
		r.cfg.Log.Warn("upload: node unreachable", "err", err)
		fail(w, 502, "node.unreachable")
		return
	}
	defer resp.Body.Close()
	out, _ := io.ReadAll(io.LimitReader(resp.Body, 4<<10))
	r.cfg.Log.Info("upload relayed", "status", resp.StatusCode)
	writeJSON(w, resp.StatusCode, string(out))
}

// String is for logs: a registration without ticket.
func (g Registration) String() string {
	return fmt.Sprintf("%s node=%s", g.Kind, g.Node)
}
