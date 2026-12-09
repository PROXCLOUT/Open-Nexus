package chanbind

import (
	"bytes"
	"crypto/ed25519"
	"crypto/mldsa"
	"crypto/rand"
	"crypto/tls"
	"crypto/x509"
	"encoding/pem"
	"errors"
	"net"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/pqsig"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pubkey"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/tlspolicy"
)

type end struct {
	cert tls.Certificate
	spki []byte
	ed   pubkey.Key
	ml   *mldsa.PrivateKey
	mlK  pubkey.Key
}

func newEnd(t *testing.T, withML bool) end {
	t.Helper()
	pub, priv, _ := ed25519.GenerateKey(rand.Reader)
	cert, err := tlspolicy.SelfSigned(priv, "x", time.Now())
	if err != nil {
		t.Fatal(err)
	}
	der, _ := x509.MarshalPKIXPublicKey(pub)
	k, _ := pubkey.ParseOne(pemOf(der), pubkey.Ed25519)
	e := end{cert: cert, spki: der, ed: k}
	if withML {
		e.ml, _ = pqsig.GenerateKey()
		e.mlK, _ = pqsig.PublicKey(e.ml)
	}
	return e
}

func pemOf(der []byte) []byte {
	return pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: der})
}

func (e end) keys() []pubkey.Key {
	if e.ml == nil {
		return []pubkey.Key{e.ed}
	}
	return []pubkey.Key{e.ed, e.mlK}
}

type outcome struct {
	client, server error
	res            Result
}

// run connects a relay (client) to a worker (server). pinRelay/pinWorker are what each side pins for the other; alpnC/alpnS switch the
// protocol offer of each side (an old peer does not know it).
func run(t *testing.T, worker, relay end, pinWorker, pinRelay []pubkey.Key, workerSigner *mldsa.PrivateKey, alpnC, alpnS bool) outcome {
	t.Helper()
	srvCfg := tlspolicy.ServerMutual(worker.cert, tlspolicy.StaticPins(relay.spki))
	if alpnS {
		srvCfg.NextProtos = WithALPN(srvCfg.NextProtos)
	}
	cliCfg := tlspolicy.ClientPinned(relay.cert, tlspolicy.StaticPins(worker.spki))
	if alpnC {
		cliCfg.NextProtos = WithALPN(cliCfg.NextProtos)
	}
	ln, _ := net.Listen("tcp", "127.0.0.1:0")
	defer ln.Close()
	srvErr := make(chan error, 1)
	go func() {
		c, err := ln.Accept()
		if err != nil {
			srvErr <- err
			return
		}
		tc := tls.Server(c, srvCfg)
		if err := tc.Handshake(); err != nil {
			srvErr <- err
			return
		}
		err = Server(tc, "node_w1", workerSigner, pinRelay)
		if err == nil {
			tc.Write([]byte("ok"))
		}
		srvErr <- err
		tc.Close()
	}()
	raw, err := net.Dial("tcp", ln.Addr().String())
	if err != nil {
		t.Fatal(err)
	}
	tc := tls.Client(raw, cliCfg)
	defer tc.Close()
	if err := tc.Handshake(); err != nil {
		t.Fatal(err)
	}
	res, cerr := Client(tc, "node_w1", relay.ml, pinWorker)
	if cerr != nil {
		tc.Close()
	}
	return outcome{client: cerr, server: <-srvErr, res: res}
}

func TestProofInBothDirections(t *testing.T) {
	w, r := newEnd(t, true), newEnd(t, true)
	o := run(t, w, r, w.keys(), r.keys(), w.ml, true, true)
	if o.client != nil || o.server != nil || !o.res.Negotiated || len(o.res.PeerSig) != pqsig.SignatureSize {
		t.Fatalf("valid proof refused: %+v", o)
	}
}

func TestClassicalPeersStillTalk(t *testing.T) {
	w, r := newEnd(t, false), newEnd(t, false)
	for _, alpn := range []bool{true, false} {
		if o := run(t, w, r, w.keys(), r.keys(), nil, alpn, alpn); o.client != nil || o.server != nil {
			t.Fatalf("classical (alpn %v): %+v", alpn, o)
		}
	}
}

// No downgrade: whoever pins an ML-DSA-65 key for the other end refuses a connection without a valid proof.
func TestNoDowngrade(t *testing.T) {
	w, r := newEnd(t, true), newEnd(t, true)
	other, _ := pqsig.GenerateKey()
	cases := map[string]struct {
		o          outcome
		wantClient error
		wantServer bool // server must fail
	}{
		"worker without the protocol":         {o: run(t, w, r, w.keys(), r.keys(), w.ml, true, false), wantClient: ErrRequired},
		"worker sends no signature":           {o: run(t, w, r, w.keys(), r.keys(), nil, true, true), wantClient: ErrRequired},
		"worker signs with another key":       {o: run(t, w, r, w.keys(), r.keys(), other, true, true), wantClient: ErrInvalid},
		"relay without the protocol":          {o: run(t, w, r, w.keys(), r.keys(), w.ml, false, true), wantClient: ErrRequired, wantServer: true},
		"relay without a key, worker pins it": {o: run(t, w, newEndNoML(r), w.keys(), r.keys(), w.ml, true, true), wantServer: true},
	}
	for name, c := range cases {
		if c.wantClient != nil && !errors.Is(c.o.client, c.wantClient) {
			t.Errorf("%s: client %v, want %v", name, c.o.client, c.wantClient)
		}
		if c.wantServer && c.o.server == nil {
			t.Errorf("%s: worker accepted the connection", name)
		}
	}
}

func newEndNoML(e end) end { e.ml = nil; return e }

func TestMessageBindsRoleNodeAndChannel(t *testing.T) {
	exp := bytes.Repeat([]byte{7}, 32)
	base := Message(RoleWorker, "node_a", exp)
	for name, m := range map[string][]byte{
		"role":    Message(RoleRelay, "node_a", exp),
		"node":    Message(RoleWorker, "node_b", exp),
		"channel": Message(RoleWorker, "node_a", bytes.Repeat([]byte{8}, 32)),
	} {
		if bytes.Equal(base, m) {
			t.Errorf("%s does not change the message", name)
		}
	}
	sk, _ := pqsig.GenerateKey()
	k, _ := pqsig.PublicKey(sk)
	sig, _ := pqsig.Sign(sk, base)
	if !VerifyAny([]pubkey.Key{k}, base, sig) || VerifyAny([]pubkey.Key{k}, Message(RoleRelay, "node_a", exp), sig) {
		t.Fatal("signature not bound to the role")
	}
}

func TestMalformedFramesAreRefused(t *testing.T) {
	for name, raw := range map[string][]byte{
		"version": {2, 0, 0},
		"length":  {1, 0, 10, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10},
		"short":   {1, 0x0c},
	} {
		if _, err := readFrame(bytes.NewReader(raw)); err == nil {
			t.Errorf("%s: accepted", name)
		}
	}
}
