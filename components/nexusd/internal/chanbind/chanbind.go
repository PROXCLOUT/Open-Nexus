// Package chanbind is the channel-bound ML-DSA-65 proof between the relay and a worker (ADR-0029 phase 4, MN-41, O-9).
//
// TLS authenticates both ends with pinned Ed25519 keys; the key exchange is already hybrid (X25519MLKEM768). To make the authentication
// post-quantum too, each end signs the TLS exporter of the connection with its ML-DSA-65 identity key right after the handshake, before any
// HTTP byte. The signature binds the purpose, the role, the node id and this very channel, so it cannot be replayed on another connection,
// towards another node or in the other direction.
//
// Negotiation: the relay offers the ALPN protocol "opennexus-pq1" first; a worker that knows it selects it. Then:
//
//	worker → relay: frame(signature of the worker, or empty if it has no ML-DSA-65 key)
//	relay → worker: frame(signature of the relay, or empty)
//
// Each end REQUIRES a valid signature as soon as the key set it pins for the other end holds an ML-DSA-65 key; then a connection without the
// protocol, with an empty frame or with a wrong signature is closed (fail closed, no downgrade: an attacker cannot strip the proof, because the
// requirement comes from the pinned key set, never from the connection). Before both sides have ML-DSA-65 keys, the classical Ed25519 pin alone
// applies, as in phase 2.
package chanbind

import (
	"context"
	"crypto/mldsa"
	"crypto/tls"
	"encoding/binary"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"sync"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/pqsig"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pubkey"
)

const (
	// ALPN is the protocol name that announces the proof; after the two frames the connection carries HTTP/1.1.
	ALPN = "opennexus-pq1"
	// ExporterLabel derives the 32 bytes the signatures bind.
	ExporterLabel = "EXPORTER-opennexus-pq-v1"
	// Timeout bounds the exchange (the handshake has its own deadline).
	Timeout = 10 * time.Second

	frameVersion = 1
	RoleWorker   = "worker"
	RoleRelay    = "relay"
)

var (
	// ErrRequired: the pinned key set of the peer holds an ML-DSA-65 key, but the peer did not prove with it.
	ErrRequired = errors.New("chanbind: the peer must prove its ML-DSA-65 key on this channel")
	// ErrInvalid: a signature was sent but does not verify with the pinned ML-DSA-65 keys.
	ErrInvalid = errors.New("chanbind: ML-DSA-65 channel proof invalid")
	errFrame   = errors.New("chanbind: malformed frame")
)

// Message is what one end signs: purpose prefix, role of the signer, node id, exporter of the channel.
func Message(role, nodeID string, exporter []byte) []byte {
	m := []byte("opennexus-node-v1:channel\n" + role + "\n" + nodeID + "\n")
	return append(m, exporter...)
}

// HasPQ reports whether a key set holds an ML-DSA-65 key (then the proof is mandatory).
func HasPQ(keys []pubkey.Key) bool {
	for _, k := range keys {
		if k.Algorithm == pubkey.MLDSA65 {
			return true
		}
	}
	return false
}

// VerifyAny reports whether sig is a valid ML-DSA-65 signature of msg by one of the ML-DSA-65 keys in keys.
func VerifyAny(keys []pubkey.Key, msg, sig []byte) bool {
	for _, k := range keys {
		if k.Algorithm == pubkey.MLDSA65 && pqsig.Verify(k, msg, sig) {
			return true
		}
	}
	return false
}

func exporter(conn *tls.Conn) ([]byte, error) {
	cs := conn.ConnectionState()
	return cs.ExportKeyingMaterial(ExporterLabel, nil, 32)
}

func writeFrame(w io.Writer, sig []byte) error {
	hdr := []byte{frameVersion, 0, 0}
	binary.BigEndian.PutUint16(hdr[1:], uint16(len(sig)))
	_, err := w.Write(append(hdr, sig...))
	return err
}

func readFrame(r io.Reader) ([]byte, error) {
	hdr := make([]byte, 3)
	if _, err := io.ReadFull(r, hdr); err != nil {
		return nil, err
	}
	n := int(binary.BigEndian.Uint16(hdr[1:]))
	if hdr[0] != frameVersion || (n != 0 && n != pqsig.SignatureSize) {
		return nil, errFrame
	}
	sig := make([]byte, n)
	if _, err := io.ReadFull(r, sig); err != nil {
		return nil, err
	}
	return sig, nil
}

func sign(own *mldsa.PrivateKey, role, nodeID string, exp []byte) ([]byte, error) {
	if own == nil {
		return nil, nil
	}
	return pqsig.Sign(own, Message(role, nodeID, exp))
}

// check applies the rule "required once the pinned set has an ML-DSA-65 key"; a signature that is sent is always checked.
func check(peer []pubkey.Key, role, nodeID string, exp, sig []byte) error {
	if len(sig) == 0 {
		if HasPQ(peer) {
			return ErrRequired
		}
		return nil
	}
	if !VerifyAny(peer, Message(role, nodeID, exp), sig) {
		if HasPQ(peer) {
			return ErrInvalid
		}
		return nil // nothing pinned to check against yet (first contact): the caller verifies the frame later (Result.PeerSig)
	}
	return nil
}

// Result of the client side.
type Result struct {
	Negotiated bool   // the worker spoke the protocol
	PeerSig    []byte // the worker's signature (empty if none); at first contact the caller checks it against the proven key set
	Exporter   []byte
}

// Client runs the relay side on a finished handshake: read the worker's frame, check it against peer (the pinned key set of the worker; nil at
// first contact), send its own. nodeID is the id the relay wants to talk to.
func Client(conn *tls.Conn, nodeID string, own *mldsa.PrivateKey, peer []pubkey.Key) (Result, error) {
	if conn.ConnectionState().NegotiatedProtocol != ALPN {
		if HasPQ(peer) {
			return Result{}, ErrRequired // the pinned worker has an ML-DSA-65 key: it must not get away without the proof
		}
		return Result{}, nil
	}
	_ = conn.SetDeadline(time.Now().Add(Timeout))
	defer conn.SetDeadline(time.Time{})
	exp, err := exporter(conn)
	if err != nil {
		return Result{}, err
	}
	sig, err := readFrame(conn)
	if err != nil {
		return Result{}, err
	}
	if err := check(peer, RoleWorker, nodeID, exp, sig); err != nil {
		return Result{}, err
	}
	mine, err := sign(own, RoleRelay, nodeID, exp)
	if err != nil {
		return Result{}, err
	}
	if err := writeFrame(conn, mine); err != nil {
		return Result{}, err
	}
	return Result{Negotiated: true, PeerSig: sig, Exporter: exp}, nil
}

// Server runs the worker side on a finished handshake: send its own frame, read the relay's, check it against peer (the pinned relay keys).
func Server(conn *tls.Conn, nodeID string, own *mldsa.PrivateKey, peer []pubkey.Key) error {
	if conn.ConnectionState().NegotiatedProtocol != ALPN {
		if HasPQ(peer) {
			return ErrRequired
		}
		return nil
	}
	_ = conn.SetDeadline(time.Now().Add(Timeout))
	defer conn.SetDeadline(time.Time{})
	exp, err := exporter(conn)
	if err != nil {
		return err
	}
	mine, err := sign(own, RoleWorker, nodeID, exp)
	if err != nil {
		return err
	}
	if err := writeFrame(conn, mine); err != nil {
		return err
	}
	sig, err := readFrame(conn)
	if err != nil {
		return err
	}
	return check(peer, RoleRelay, nodeID, exp, sig)
}

// ServerState is what the worker side needs per connection; it is read again for every connection (a rekey or a changed peer-tls.pem
// applies without a restart).
type ServerState func() (nodeID string, own *mldsa.PrivateKey, peer []pubkey.Key, err error)

// Listener wraps the worker listener: it runs the TLS handshake and the proof before handing a connection to the HTTP server. A connection
// that fails either is closed and never seen by the server. Handshakes run concurrently; at most backlog finished connections wait.
type Listener struct {
	inner  net.Listener
	cfg    *tls.Config
	state  ServerState
	onFail func(error)
	conns  chan net.Conn
	errs   chan error
	once   sync.Once
	closed chan struct{}
}

// Listen returns the wrapping listener. cfg must offer ALPN first in NextProtos (see WithALPN). onFail (may be nil) sees every refused
// connection (for the log).
func Listen(inner net.Listener, cfg *tls.Config, state ServerState, onFail func(error)) *Listener {
	l := &Listener{inner: inner, cfg: cfg, state: state, onFail: onFail, conns: make(chan net.Conn, 16), errs: make(chan error, 1), closed: make(chan struct{})}
	go l.loop()
	return l
}

// WithALPN puts the proof protocol first in the ALPN list of cfg (server: preferred; client: offered).
func WithALPN(protos []string) []string {
	out := []string{ALPN}
	for _, p := range protos {
		if p != ALPN {
			out = append(out, p)
		}
	}
	return out
}

func (l *Listener) loop() {
	for {
		c, err := l.inner.Accept()
		if err != nil {
			select {
			case l.errs <- err:
			case <-l.closed:
			}
			return
		}
		go l.handle(c)
	}
}

func (l *Listener) handle(c net.Conn) {
	ctx, cancel := context.WithTimeout(context.Background(), Timeout)
	defer cancel()
	tc := tls.Server(c, l.cfg)
	if err := tc.HandshakeContext(ctx); err != nil {
		l.fail(fmt.Errorf("handshake: %w", err))
		c.Close()
		return
	}
	id, own, peer, err := l.state()
	if err == nil {
		err = Server(tc, id, own, peer)
	}
	if err != nil {
		l.fail(err)
		tc.Close()
		return
	}
	var out net.Conn = tc // no proof protocol (h2, http/1.1): net/http handles the *tls.Conn as before
	if tc.ConnectionState().NegotiatedProtocol == ALPN {
		out = &Conn{Conn: tc, tls: tc}
	}
	select {
	case l.conns <- out:
	case <-l.closed:
		tc.Close()
	}
}

func (l *Listener) fail(err error) {
	if l.onFail != nil {
		l.onFail(err)
	}
}

// Accept returns the next connection that passed handshake and proof.
func (l *Listener) Accept() (net.Conn, error) {
	select {
	case c := <-l.conns:
		return c, nil
	case err := <-l.errs:
		return nil, err
	case <-l.closed:
		return nil, net.ErrClosed
	}
}

// Close stops accepting.
func (l *Listener) Close() error {
	l.once.Do(func() { close(l.closed) })
	return l.inner.Close()
}

// Addr is the address of the inner listener.
func (l *Listener) Addr() net.Addr { return l.inner.Addr() }

// Conn is a connection that carried the proof. It hides the *tls.Conn from net/http: the server would otherwise look up the negotiated ALPN
// protocol ("opennexus-pq1") in TLSNextProto, find nothing and close the connection. After the frames the connection carries plain HTTP/1.1;
// the TLS state reaches the handlers through ConnContext and Handler.
type Conn struct {
	net.Conn
	tls *tls.Conn
}

// ConnectionState is the TLS state of the underlying connection.
func (c *Conn) ConnectionState() tls.ConnectionState { return c.tls.ConnectionState() }

type stateKey struct{}

// ConnContext is http.Server.ConnContext for a server behind Listen: it keeps the TLS state of a proven connection for Handler.
func ConnContext(ctx context.Context, c net.Conn) context.Context {
	if pc, ok := c.(*Conn); ok {
		st := pc.tls.ConnectionState()
		return context.WithValue(ctx, stateKey{}, &st)
	}
	return ctx
}

// Handler sets Request.TLS for requests on a proven connection (exporters, peer certificates), as net/http does for a *tls.Conn.
func Handler(h http.Handler) http.Handler {
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.TLS == nil {
			if st, ok := r.Context().Value(stateKey{}).(*tls.ConnectionState); ok {
				r.TLS = st
			}
		}
		h.ServeHTTP(w, r)
	})
}
