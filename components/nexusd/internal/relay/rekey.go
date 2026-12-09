package relay

import (
	"bytes"
	"context"
	"crypto/tls"
	"encoding/json"
	"io"
	"net"
	"net/http"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/admitted"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/node"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pubkey"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/tlspolicy"
)

// handleRekeyProof is the re-admission after `opennexus node rekey` (ADR-0029, MN-31): POST /v1/nodes/{nodeId}/rekey-proof, signed and bound.
// The target is the ADMITTED address (never one from the call). The handshake accepts any server key; the answer counts only if the key of the
// handshake is in the new set and the OLD admitted identity signed this connection's exporter together with the new set. A valid answer makes
// the new set a candidate (node.info and node.baseline only) for as long as the node stays admitted; nothing is written: the list changes only
// with node.admit and the second signature.
func (r *Relay) handleRekeyProof(w http.ResponseWriter, req *http.Request) {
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
	if string(bytes.TrimSpace(body)) != "{}" {
		fail(w, 400, "args.invalid")
		return
	}
	ref, e := r.admittedRef(id)
	if e != nil {
		fail(w, e.status, e.code)
		return
	}
	key := "rekey:" + id
	r.ns.mu.Lock()
	if r.ns.tries[key] >= maxJoinTries {
		r.ns.mu.Unlock()
		r.cfg.Log.Warn("rekey proof: too many tries", "node", id)
		fail(w, 409, codeProofFailed)
		return
	}
	r.ns.tries[key]++
	r.ns.mu.Unlock()

	keys, valid, perr := r.askRekeyProof(req.Context(), ref)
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
		r.ns.candidates[id] = candidate{addr: ref.addr, keys: keys, expires: r.cfg.Now().Add(candidateTTL), rekey: true}
		delete(r.ns.tries, key)
		r.ns.mu.Unlock()
	} else {
		r.cfg.Log.Warn("rekey proof invalid", "node", id)
	}
	out, _ := json.Marshal(resp)
	writeJSON(w, 200, string(out))
}

func (r *Relay) askRekeyProof(ctx context.Context, ref nodeRef) ([]pubkey.Key, bool, *relayErr) {
	ctx, cancel := context.WithTimeout(ctx, proofTimeout)
	defer cancel()
	raw, err := (&net.Dialer{Timeout: dialTimeout}).DialContext(ctx, "tcp", ref.addr)
	if err != nil {
		return nil, false, &relayErr{502, codeUnreachable}
	}
	cfg := tlspolicy.ClientFirstContact(r.cfg.TLSCert)
	cfg.NextProtos = []string{"http/1.1"}
	conn := tls.Client(raw, cfg)
	defer conn.Close()
	if err := conn.HandshakeContext(ctx); err != nil {
		return nil, false, &relayErr{502, codeUnreachable}
	}
	_ = conn.SetDeadline(time.Now().Add(proofTimeout))
	hreq, _ := http.NewRequestWithContext(ctx, http.MethodPost, "https://"+ref.addr+"/v1/rekey-proof", nil)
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
	var ans node.RekeyAnswer
	dec := json.NewDecoder(bytes.NewReader(data))
	dec.DisallowUnknownFields()
	if dec.Decode(&ans) != nil {
		return nil, false, nil
	}
	keys, setFP, err := admitted.ParseKeys(ans.Keys)
	if err != nil || ans.Fingerprint != pubkey.Hex(setFP) {
		return nil, false, nil
	}
	peer, err := tlspolicy.SPKI(conn.ConnectionState())
	if err != nil {
		return nil, false, nil
	}
	member := false
	for _, k := range keys {
		member = member || bytes.Equal(k.DER, peer)
	}
	if !member {
		return nil, false, nil
	}
	cs := conn.ConnectionState()
	exporter, err := cs.ExportKeyingMaterial(node.RekeyExporterLabel, nil, 32)
	if err != nil {
		return nil, false, &relayErr{502, codeUnreachable}
	}
	if !node.VerifyRekeyProof(ref.keys, ref.id, exporter, setFP, ans.Signature) {
		return nil, false, nil
	}
	return keys, true, nil
}
