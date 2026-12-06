package tlspolicy

import (
	"crypto"
	"crypto/rand"
	"crypto/subtle"
	"crypto/tls"
	"crypto/x509"
	"crypto/x509/pkix"
	"errors"
	"fmt"
	"math/big"
	"os"
	"strings"
	"time"
)

// Pins is the set of public keys (SPKI, DER) a peer may present. It is a function so that a key change (host.keys.rotate, node.admit,
// node.revoke) applies to the next handshake without a restart. An empty set trusts nobody.
type Pins func() [][]byte

// StaticPins is a fixed set.
func StaticPins(spki ...[]byte) Pins { return func() [][]byte { return spki } }

// ErrPeerNotPinned: the peer presented a key that is not in the pinned set. It carries no detail about the key on purpose.
var ErrPeerNotPinned = errors.New("tlspolicy: peer key is not pinned")

// ServerMutual is the config of the worker listener (ADR-0029): TLS 1.3 only, X25519MLKEM768 only, a client certificate is required and
// its public key must be one of clientPins (no CA, no names: the pinned key is the only trust anchor), no session tickets (no resumption,
// no 0-RTT). Over this connection both ends are ours, so there is no fallback to classical groups.
func ServerMutual(cert tls.Certificate, clientPins Pins) *tls.Config {
	c := Server(true)
	c.MaxVersion = tls.VersionTLS13
	c.Certificates = []tls.Certificate{cert}
	c.ClientAuth = tls.RequireAnyClientCert
	c.VerifyPeerCertificate = verifyPinned(clientPins)
	c.SessionTicketsDisabled = true
	c.NextProtos = []string{"h2", "http/1.1"}
	return c
}

// ClientPinned is the matching client config: it presents cert and accepts only a server whose public key is in serverPins.
// InsecureSkipVerify is set because the Go chain and name verification is replaced, not skipped, by the pin comparison in
// VerifyPeerCertificate (the two only ever go together here).
func ClientPinned(cert tls.Certificate, serverPins Pins) *tls.Config {
	c := Client(true)
	c.MaxVersion = tls.VersionTLS13
	c.Certificates = []tls.Certificate{cert}
	c.InsecureSkipVerify = true //nolint:gosec // replaced by the SPKI pin comparison below
	c.VerifyPeerCertificate = verifyPinned(serverPins)
	c.NextProtos = []string{"h2", "http/1.1"}
	return c
}

// ClientFirstContact is for the one connection to a worker whose key is not known yet (the join proof, ADR-0029 step 4): it presents cert and
// accepts any server key. Nothing may be trusted from this connection except what is bound to the channel (TLS exporter); the caller
// reads the peer key from the connection state and pins it only after the proof and the human admission.
func ClientFirstContact(cert tls.Certificate) *tls.Config {
	c := Client(true)
	c.MaxVersion = tls.VersionTLS13
	c.Certificates = []tls.Certificate{cert}
	c.InsecureSkipVerify = true //nolint:gosec // first contact; trust comes from the channel-bound proof and the admission, never from this handshake
	c.NextProtos = []string{"h2", "http/1.1"}
	return c
}

// verifyPinned compares the SPKI of the leaf with every pin in constant time per pin and without an early exit.
func verifyPinned(pins Pins) func([][]byte, [][]*x509.Certificate) error {
	return func(raw [][]byte, _ [][]*x509.Certificate) error {
		if len(raw) == 0 {
			return errors.New("tlspolicy: no certificate")
		}
		leaf, err := x509.ParseCertificate(raw[0])
		if err != nil {
			return fmt.Errorf("tlspolicy: certificate: %w", err)
		}
		match := 0
		for _, p := range pins() {
			if len(p) == len(leaf.RawSubjectPublicKeyInfo) {
				match |= subtle.ConstantTimeCompare(p, leaf.RawSubjectPublicKeyInfo)
			}
		}
		if match != 1 {
			return ErrPeerNotPinned
		}
		return nil
	}
}

// SPKI returns the DER of the public key of the leaf certificate of a connection's peer.
func SPKI(cs tls.ConnectionState) ([]byte, error) {
	if len(cs.PeerCertificates) == 0 {
		return nil, errors.New("tlspolicy: the peer sent no certificate")
	}
	return cs.PeerCertificates[0].RawSubjectPublicKeyInfo, nil
}

// SelfSigned creates the self-signed certificate of an identity key. The lifetime (two years) is no protection - the pinned key is - it only
// keeps the file tidy; callers renew it with the same key. The name is informational, the peer never checks it.
func SelfSigned(priv crypto.Signer, name string, now time.Time) (tls.Certificate, error) {
	serial, err := rand.Int(rand.Reader, new(big.Int).Lsh(big.NewInt(1), 120))
	if err != nil {
		return tls.Certificate{}, err
	}
	tpl := &x509.Certificate{
		SerialNumber: serial, Subject: pkix.Name{CommonName: strings.TrimSpace(name)},
		NotBefore: now.Add(-time.Hour), NotAfter: now.AddDate(2, 0, 0),
		KeyUsage: x509.KeyUsageDigitalSignature, ExtKeyUsage: []x509.ExtKeyUsage{x509.ExtKeyUsageServerAuth, x509.ExtKeyUsageClientAuth},
		BasicConstraintsValid: true,
	}
	der, err := x509.CreateCertificate(rand.Reader, tpl, tpl, priv.Public(), priv)
	if err != nil {
		return tls.Certificate{}, err
	}
	return tls.Certificate{Certificate: [][]byte{der}, PrivateKey: priv}, nil
}

// CheckEnvironment refuses to run when GODEBUG would weaken the key exchange (tlsmlkem=0 removes X25519MLKEM768; the worker listener
// would then fail every handshake, or a future default would fall back). Called at start-up of every process that opens a pinned listener.
func CheckEnvironment() error {
	for _, kv := range strings.Split(os.Getenv("GODEBUG"), ",") {
		k, v, _ := strings.Cut(strings.TrimSpace(kv), "=")
		if k == "tlsmlkem" && v != "1" {
			return errors.New("GODEBUG tlsmlkem=" + v + " is not allowed: the post-quantum key exchange X25519MLKEM768 is mandatory (ADR-0029)")
		}
	}
	return nil
}
