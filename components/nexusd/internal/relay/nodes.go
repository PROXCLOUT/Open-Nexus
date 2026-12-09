package relay

// The relay as the connector to worker nodes (ADR-0029, MN-21). It is the ONLY way from the main server to a worker: the control plane
// (p-panel) has no route to a worker, and the TLS key lives with the relay user.
//
//   - Targets and pinned keys come from admitted-nodes.json (written by nexusd after node.admit, second signature). A node that is not in the
//     list is never contacted, whatever the control plane says. The file is read on every request: node.revoke takes effect with the next call.
//   - The connection is mTLS 1.3, X25519MLKEM768 only (tlspolicy.ClientPinned) with the worker key from the list as the only accepted server key.
//     A different key is node.pin_mismatch and is never adopted.
//   - First contact (the join proof) is the one connection to an address whose key is not known: tlspolicy.ClientFirstContact, address from
//     joining-nodes.json (never from the call), nothing is trusted from the handshake - the proof is bound to the TLS exporter of exactly this
//     connection and to the key set the worker names, which must contain the key the worker used in the handshake.
//   - Only signed calls of the control plane are forwarded, unchanged, to fixed paths; sizes and times are bounded.

import (
	"bytes"
	"context"
	"crypto/x509"
	"encoding/base64"
	"encoding/json"
	"errors"
	"io"
	"net"
	"net/http"
	"net/netip"
	"net/url"
	"strconv"
	"strings"
	"sync"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/admitted"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/chanbind"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/node"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pubkey"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/tlspolicy"
)

// Limits of the node path.
const (
	maxOpsBody       = 8 << 20
	maxOpsResponse   = 32 << 20
	opsTimeout       = 150 * time.Second
	maxProofBody     = 1 << 10
	maxProofReply    = 64 << 10
	maxEventsReply   = 16 << 20
	maxJoinTries     = 5
	candidateTTL     = time.Hour
	dialTimeout      = 5 * time.Second
	proofTimeout     = 15 * time.Second
	maxNodeConnsIdle = 2
)

// Error codes of the node path (contract: node.not_admitted, node.pin_mismatch, node.unreachable).
const (
	codeNotAdmitted = "node.not_admitted"
	codePinMismatch = "node.pin_mismatch"
	codeUnreachable = "node.unreachable"
	codeProofFailed = "node.join_proof_failed"
)

// candidate is a node that answered the join proof correctly: its key set is held in memory only, for a short time, and only node.info and
// node.baseline are forwarded to it until the human admission has put it into admitted-nodes.json.
type candidate struct {
	addr    string
	keys    []pubkey.Key
	expires time.Time
	rekey   bool // a new key set of an ADMITTED node (MN-31): valid only while the node stays in the list
}

type nodeState struct {
	mu         sync.Mutex
	candidates map[string]candidate
	tries      map[string]int
	clients    map[string]*http.Client // key: nodeID|address|set fingerprint
}

func newNodeState() *nodeState {
	return &nodeState{candidates: map[string]candidate{}, tries: map[string]int{}, clients: map[string]*http.Client{}}
}

// nodeRef is what one request is allowed to connect to.
type nodeRef struct {
	id        string
	addr      string
	keys      []pubkey.Key
	fp        string
	admitted  bool
	candidate bool
	rekey     bool
}

func (r *Relay) nodesEnabled() bool {
	return r.cfg.AdmittedDir != "" && len(r.cfg.TLSCert.Certificate) > 0
}

func (r *Relay) bridge() netip.Prefix {
	if r.cfg.Bridge.IsValid() {
		return r.cfg.Bridge
	}
	return node.DefaultBridge
}

// admittedRef reads the list and returns the entry of the node. Errors: node.not_admitted (not listed, or the list is unreadable: fail closed).
func (r *Relay) admittedRef(id string) (nodeRef, *relayErr) {
	if !r.nodesEnabled() || !admitted.ValidNodeID(id) {
		return nodeRef{}, &relayErr{409, codeNotAdmitted}
	}
	raw, err := readSmall(r.cfg.AdmittedDir+"/"+admitted.AdmittedFile, 1<<20)
	if err != nil {
		return nodeRef{}, &relayErr{409, codeNotAdmitted}
	}
	var list []admitted.Node
	if r.cfg.DevPlainLoopback {
		list, err = admitted.DecodeAdmittedDev(raw)
	} else {
		list, err = admitted.DecodeAdmitted(raw, r.bridge())
	}
	if err != nil {
		r.cfg.Log.Error("admitted-nodes.json is damaged: nobody is trusted", "err", err)
		return nodeRef{}, &relayErr{409, codeNotAdmitted}
	}
	for _, n := range list {
		if n.NodeID != id {
			continue
		}
		keys, _, err := admitted.ParseKeys(n.Keys)
		if err != nil {
			return nodeRef{}, &relayErr{409, codeNotAdmitted}
		}
		return nodeRef{id: id, addr: n.Address, keys: keys, fp: n.Fingerprint, admitted: true}, nil
	}
	r.dropClients(id) // revoked: no cached connection to it may live on
	return nodeRef{}, &relayErr{409, codeNotAdmitted}
}

// joiningAddress returns the first-contact address registered with node.join.expect.
func (r *Relay) joiningAddress(id string) (string, bool) {
	if !r.nodesEnabled() || !admitted.ValidNodeID(id) {
		return "", false
	}
	raw, err := readSmall(r.cfg.AdmittedDir+"/"+admitted.JoiningFile, 1<<18)
	if err != nil {
		return "", false
	}
	var list []admitted.Joining
	if r.cfg.DevPlainLoopback {
		list, err = admitted.DecodeJoiningDev(raw)
	} else {
		list, err = admitted.DecodeJoining(raw, r.bridge())
	}
	if err != nil {
		return "", false
	}
	for _, j := range list {
		if t, _ := time.Parse(time.RFC3339, j.ExpiresAt); j.NodeID == id && t.After(r.cfg.Now()) {
			return j.Address, true
		}
	}
	return "", false
}

type relayErr struct {
	status int
	code   string
}

func readSmall(path string, max int64) ([]byte, error) {
	f, err := openRegular(path)
	if err != nil {
		return nil, err
	}
	defer f.Close()
	return io.ReadAll(io.LimitReader(f, max+1))
}

func pinsOf(keys []pubkey.Key) tlspolicy.Pins {
	ders := make([][]byte, len(keys))
	for i, k := range keys {
		ders[i] = k.DER
	}
	return tlspolicy.StaticPins(ders...)
}

// workerClient returns the HTTP client for a node: mTLS 1.3 hybrid, the worker key pinned, HTTP/2 allowed. One client per (node, address, key
// set): a re-admission with another key gets a new one, a revoked node loses its connections (dropClients).
func (r *Relay) workerClient(ref nodeRef) *http.Client {
	key := ref.id + "|" + ref.addr + "|" + ref.fp
	if ref.fp == "" {
		key += pubkey.Hex(pubkey.SetFingerprint(ref.keys))
	}
	r.ns.mu.Lock()
	defer r.ns.mu.Unlock()
	if c, ok := r.ns.clients[key]; ok {
		return c
	}
	cfg := tlspolicy.ClientPinned(r.cfg.TLSCert, pinsOf(ref.keys))
	c := &http.Client{
		Transport: &http.Transport{
			Proxy:             nil,
			TLSClientConfig:   cfg,
			ForceAttemptHTTP2: true,
			// TLS and the channel proof (MN-41) in one step: a connection reaches the pool only after both
			DialTLSContext: func(ctx context.Context, _, _ string) (net.Conn, error) {
				ctx, cancel := context.WithTimeout(ctx, dialTimeout+chanbind.Timeout)
				defer cancel()
				tc, _, err := r.dialSecure(ctx, ref.addr, cfg, ref.id, ref.keys)
				if err != nil {
					return nil, err // never a typed nil inside the interface
				}
				return tc, nil
			},
			ResponseHeaderTimeout: opsTimeout,
			MaxIdleConnsPerHost:   maxNodeConnsIdle,
			IdleConnTimeout:       30 * time.Second,
		},
		CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
	}
	r.ns.clients[key] = c
	return c
}

func (r *Relay) dropClients(id string) {
	r.ns.mu.Lock()
	defer r.ns.mu.Unlock()
	for k, c := range r.ns.clients {
		if strings.HasPrefix(k, id+"|") {
			c.CloseIdleConnections()
			delete(r.ns.clients, k)
		}
	}
}

// pinned worker target for the stream endpoints (terminal, files): the same pins, the same transport rules, http/1.1 for the WebSocket.
func (r *Relay) workerTarget(id string) (*target, *relayErr) {
	ref, e := r.admittedRef(id)
	if e != nil {
		return nil, e
	}
	cfg := tlspolicy.ClientPinned(r.cfg.TLSCert, pinsOf(ref.keys))
	cfg.NextProtos = []string{"http/1.1"}
	return &target{u: &url.URL{Scheme: "https", Host: ref.addr}, network: "tcp", addr: ref.addr, tls: cfg, ref: ref, client: r.workerClient(ref), relay: r}, nil
}

// unreachable classifies a transport error: a key that is not the pinned one is node.pin_mismatch (never adopted, the control plane raises the
// alarm), anything else node.unreachable.
func (r *Relay) classify(id string, err error) *relayErr {
	if errors.Is(err, chanbind.ErrRequired) || errors.Is(err, chanbind.ErrInvalid) {
		// MN-41: the admitted key set holds an ML-DSA-65 key and the peer did not prove it on this channel: not the admitted node
		r.cfg.Log.Warn("node did not prove its ML-DSA-65 key", "node", id, "err", err)
		return &relayErr{409, codePinMismatch}
	}
	if errors.Is(err, tlspolicy.ErrPeerNotPinned) || strings.Contains(err.Error(), tlspolicy.ErrPeerNotPinned.Error()) {
		r.cfg.Log.Warn("node key does not match the admitted key", "node", id)
		return &relayErr{409, codePinMismatch}
	}
	r.cfg.Log.Warn("node unreachable", "node", id, "err", err)
	return &relayErr{502, codeUnreachable}
}

// verifyNode checks the signature of a control plane call bound to a node: ts "\n" actor "\n" "node:" id "\n" payload. The binding header must
// name the node of the path. The relay forwards the call unchanged, the worker verifies it again with its own keys.
func (r *Relay) verifyNode(req *http.Request, id string, payload []byte) bool {
	if req.Header.Get("X-Nexus-Node") != id {
		return false
	}
	return r.verifyMaterial(req, "node:"+id+"\n", payload)
}

// ---- ops --------------------------------------------------------------------

func (r *Relay) handleNodeOps(w http.ResponseWriter, req *http.Request) {
	id := req.PathValue("nodeId")
	_ = http.NewResponseController(w).SetReadDeadline(time.Now().Add(30 * time.Second))
	body, err := io.ReadAll(http.MaxBytesReader(w, req.Body, maxOpsBody))
	if err != nil {
		fail(w, 413, "args.invalid")
		return
	}
	if !r.verifyNode(req, id, body) {
		r.cfg.Log.Warn("node call rejected", "remote", req.RemoteAddr)
		fail(w, 401, "auth.invalid_signature")
		return
	}
	var peek struct {
		Op string `json:"op"`
	}
	_ = json.Unmarshal(body, &peek)
	check := peek.Op == "node.info" || peek.Op == "node.baseline"
	ref, e := r.admittedRef(id)
	c, hasCand := r.candidateFor(id)
	switch {
	case e == nil && hasCand && c.rekey && check && pubkey.SetFingerprint(c.keys) != pubkey.SetFingerprint(ref.keys):
		// rekeyed (MN-31): the technical check runs against the new key set the old identity vouched for, until the human admits it
		ref = c
	case e == nil:
	case hasCand && !c.rekey && check:
		// before the admission only the read-only technical check may reach a node, and only one that has proven the join token
		ref = c
	default:
		fail(w, e.status, e.code)
		return
	}
	r.forward(w, req, ref, http.MethodPost, "/v1/ops", body, opsTimeout, maxOpsResponse)
}

func (r *Relay) handleNodeEvents(w http.ResponseWriter, req *http.Request) {
	id := req.PathValue("nodeId")
	q := req.URL.Query()
	for k := range q {
		if k != "after" && k != "limit" {
			fail(w, 400, "args.invalid")
			return
		}
	}
	for _, k := range []string{"after", "limit"} {
		if v := q.Get(k); v != "" {
			if _, err := strconv.ParseUint(v, 10, 32); err != nil {
				fail(w, 400, "args.invalid")
				return
			}
		}
	}
	uri := "/v1/events"
	if enc := q.Encode(); enc != "" {
		uri += "?" + enc
	}
	if !r.verifyNode(req, id, []byte(uri)) {
		fail(w, 401, "auth.invalid_signature")
		return
	}
	ref, e := r.admittedRef(id)
	if e != nil {
		fail(w, e.status, e.code)
		return
	}
	r.forward(w, req, ref, http.MethodGet, uri, nil, 30*time.Second, maxEventsReply)
}

// forward sends the signed call to the worker and passes status and body back. Only the headers that are part of the signature scheme go out.
func (r *Relay) forward(w http.ResponseWriter, in *http.Request, ref nodeRef, method, path string, body []byte, timeout time.Duration, maxReply int64) {
	ctx, cancel := context.WithTimeout(in.Context(), timeout)
	defer cancel()
	var rd io.Reader
	if body != nil {
		rd = bytes.NewReader(body)
	}
	out, err := http.NewRequestWithContext(ctx, method, "https://"+ref.addr+path, rd)
	if err != nil {
		fail(w, 500, "backend.error")
		return
	}
	for _, h := range []string{"X-Nexus-Timestamp", "X-Nexus-Actor", "X-Nexus-Node", "X-Nexus-Signature"} {
		out.Header.Set(h, in.Header.Get(h))
	}
	// P7 (HP-08, ADR-0029 MN-42): the ML-DSA-65 signature of the control plane travels unchanged; the worker requires it once its
	// trusted-keys.pem holds an ML-DSA-65 key (no fallback). Absent stays absent: an empty header would read as "present".
	if pq := in.Header.Get("X-Nexus-Signature-PQ"); pq != "" {
		out.Header.Set("X-Nexus-Signature-PQ", pq)
	}

	if body != nil {
		out.Header.Set("Content-Type", "application/json")
	}
	var resp *http.Response
	if ref.admitted {
		resp, err = r.workerClient(ref).Do(out)
	} else { // candidate: a throw-away client pinned to the key the join proof named
		resp, err = r.candidateClient(ref).Do(out)
	}
	if err != nil {
		e := r.classify(ref.id, err)
		fail(w, e.status, e.code)
		return
	}
	defer resp.Body.Close()
	data, err := io.ReadAll(io.LimitReader(resp.Body, maxReply+1))
	if err != nil || int64(len(data)) > maxReply {
		r.cfg.Log.Warn("node answer too large or cut off", "node", ref.id)
		fail(w, 502, codeUnreachable)
		return
	}
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(resp.StatusCode)
	_, _ = w.Write(data)
}

func (r *Relay) candidateFor(id string) (nodeRef, bool) {
	r.ns.mu.Lock()
	defer r.ns.mu.Unlock()
	c, ok := r.ns.candidates[id]
	if !ok || !r.cfg.Now().Before(c.expires) {
		delete(r.ns.candidates, id)
		return nodeRef{}, false
	}
	return nodeRef{id: id, addr: c.addr, keys: c.keys, candidate: true, rekey: c.rekey}, true
}

func (r *Relay) candidateClient(ref nodeRef) *http.Client {
	cfg := tlspolicy.ClientPinned(r.cfg.TLSCert, pinsOf(ref.keys))
	return &http.Client{
		Timeout: opsTimeout,
		Transport: &http.Transport{
			Proxy: nil, TLSClientConfig: cfg, ForceAttemptHTTP2: true, DisableKeepAlives: true,
			DialTLSContext: func(ctx context.Context, _, _ string) (net.Conn, error) {
				tc, _, err := r.dialSecure(ctx, ref.addr, cfg, ref.id, ref.keys) // the candidate set: hybrid candidates prove on the channel too
				if err != nil {
					return nil, err // never a typed nil inside the interface
				}
				return tc, nil
			},
		},
		CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
	}
}

// ---- first contact ----------------------------------------------------------

// the control plane keeps only the check value SHA-256("nxjoin-v1" || token) and sends that (contract: `{"checkValue":"<64 hex>"}`)

type proofReply struct {
	Keys        []string `json:"keys"`
	Fingerprint string   `json:"fingerprint"`
	Proof       string   `json:"proof"`
}

func (r *Relay) handleJoinProof(w http.ResponseWriter, req *http.Request) {
	id := req.PathValue("nodeId")
	_ = http.NewResponseController(w).SetReadDeadline(time.Now().Add(10 * time.Second))
	body, err := io.ReadAll(http.MaxBytesReader(w, req.Body, maxProofBody))
	if err != nil {
		fail(w, 400, "args.invalid")
		return
	}
	if !r.verifyNode(req, id, body) {
		fail(w, 401, "auth.invalid_signature")
		return
	}
	var in struct {
		CheckValue string `json:"checkValue"`
	}
	dec := json.NewDecoder(bytes.NewReader(body))
	dec.DisallowUnknownFields()
	if dec.Decode(&in) != nil || !hashRe.MatchString(in.CheckValue) {
		fail(w, 400, "args.invalid")
		return
	}
	addr, ok := r.joiningAddress(id)
	if !ok {
		fail(w, 409, codeNotAdmitted)
		return
	}
	r.ns.mu.Lock()
	if r.ns.tries[id] >= maxJoinTries {
		r.ns.mu.Unlock()
		r.cfg.Log.Warn("join proof: too many tries", "node", id)
		fail(w, 409, codeProofFailed)
		return
	}
	r.ns.tries[id]++
	r.ns.mu.Unlock()

	keys, valid, perr := r.askJoinProof(req.Context(), id, addr, in.CheckValue)
	if perr != nil {
		fail(w, perr.status, perr.code)
		return
	}
	resp := map[string]any{"keys": []string{}, "fingerprint": "", "proofValid": valid}
	if valid {
		pems := make([]string, len(keys))
		for i, k := range keys {
			pems[i] = string(k.PEM())
		}
		resp["keys"], resp["fingerprint"] = pems, pubkey.Hex(pubkey.SetFingerprint(keys))
		r.ns.mu.Lock()
		r.ns.candidates[id] = candidate{addr: addr, keys: keys, expires: r.cfg.Now().Add(candidateTTL)}
		r.ns.mu.Unlock()
	} else {
		r.cfg.Log.Warn("join proof invalid", "node", id)
	}
	out, _ := json.Marshal(resp)
	writeJSON(w, 200, string(out))
}

// askJoinProof is the first contact: one connection, any server key accepted at the handshake, then the checks that give the answer its worth.
func (r *Relay) askJoinProof(ctx context.Context, id, addr, checkValue string) ([]pubkey.Key, bool, *relayErr) {
	ctx, cancel := context.WithTimeout(ctx, proofTimeout)
	defer cancel()
	cfg := tlspolicy.ClientFirstContact(r.cfg.TLSCert)
	cfg.NextProtos = []string{"http/1.1"}
	conn, chres, err := r.dialSecure(ctx, addr, cfg, id, nil) // keys unknown yet: the worker's channel signature is checked below
	if err != nil {
		return nil, false, &relayErr{502, codeUnreachable}
	}
	defer conn.Close()
	_ = conn.SetDeadline(time.Now().Add(proofTimeout))
	hreq, _ := http.NewRequestWithContext(ctx, http.MethodPost, "https://"+addr+"/v1/join-proof", nil)
	hreq.Header.Set("Content-Length", "0")
	if err := hreq.Write(conn); err != nil {
		return nil, false, &relayErr{502, codeUnreachable}
	}
	resp, err := http.ReadResponse(bufioReader(conn), hreq)
	if err != nil {
		return nil, false, &relayErr{502, codeUnreachable}
	}
	defer resp.Body.Close()
	data, err := io.ReadAll(io.LimitReader(resp.Body, maxProofReply+1))
	if err != nil || len(data) > maxProofReply {
		return nil, false, &relayErr{502, codeUnreachable}
	}
	if resp.StatusCode != 200 {
		return nil, false, &relayErr{409, codeProofFailed}
	}
	var pr proofReply
	dec := json.NewDecoder(bytes.NewReader(data))
	dec.DisallowUnknownFields()
	if dec.Decode(&pr) != nil {
		return nil, false, nil // malformed answer: not a valid proof
	}
	keys, setFP, err := admitted.ParseKeys(pr.Keys)
	if err != nil || pr.Fingerprint != pubkey.Hex(setFP) {
		return nil, false, nil
	}
	// the key the worker used in this handshake must be part of the key set it names: otherwise the proof says nothing about the peer
	peer, err := tlspolicy.SPKI(conn.ConnectionState())
	if err != nil {
		return nil, false, nil
	}
	if _, err := x509.ParsePKIXPublicKey(peer); err != nil {
		return nil, false, nil
	}
	member := false
	for _, k := range keys {
		member = member || bytes.Equal(k.DER, peer)
	}
	if !member {
		return nil, false, nil
	}
	proof, err := base64.StdEncoding.DecodeString(pr.Proof)
	if err != nil {
		return nil, false, nil
	}
	cs := conn.ConnectionState()
	exporter, err := cs.ExportKeyingMaterial(node.ExporterLabel, nil, 32)
	if err != nil {
		return nil, false, &relayErr{502, codeUnreachable}
	}
	if !node.VerifyJoinProofCheckValue(checkValue, exporter, setFP, proof) {
		return nil, false, nil
	}
	if !firstContactProof(keys, id, chres) { // MN-41: a hybrid key set is only worth something if its ML-DSA-65 key signed this channel
		return nil, false, nil
	}
	return keys, true, nil
}

// ---- transport key -----------------------------------------------------------

// handleTransportKey publishes the public part of the relay's transport key (the join file lists it as `relayKeys`). Public information; the
// listener is the loopback listener behind the panel.
func (r *Relay) handleTransportKey(w http.ResponseWriter, _ *http.Request) {
	if len(r.cfg.TLSCert.Certificate) == 0 {
		fail(w, 404, "node.not_admitted")
		return
	}
	cert, err := x509.ParseCertificate(r.cfg.TLSCert.Certificate[0])
	if err != nil {
		fail(w, 500, "backend.error")
		return
	}
	k, err := pubkey.ParseOne(pemOfSPKI(cert.RawSubjectPublicKeyInfo), pubkey.Ed25519)
	if err != nil {
		fail(w, 500, "backend.error")
		return
	}
	set := []pubkey.Key{k}
	if ml, ok := pqPublic(r.cfg.PQKey); ok { // MN-40: the transport identity is {Ed25519, ML-DSA-65}; workers pin both
		set = append(set, ml)
	}
	pems := make([]string, len(set))
	for i, s := range set {
		pems[i] = string(s.PEM())
	}
	resp := map[string]any{"keys": pems, "fingerprint": pubkey.Hex(pubkey.SetFingerprint(set)), "next": nil, "previous": nil}
	if p := r.cfg.TLSKeyPath; p != "" { // a key change in progress (MN-31): the control plane hands `next` to the workers, later removes `previous`
		if s := publicOf(p+NextSuffix, r.cfg.Now()); s != "" {
			resp["next"] = s
		}
		if s := publicOf(p+OldSuffix, r.cfg.Now()); s != "" {
			resp["previous"] = s
		}
	}
	out, _ := json.Marshal(resp)
	writeJSON(w, 200, string(out))
}
