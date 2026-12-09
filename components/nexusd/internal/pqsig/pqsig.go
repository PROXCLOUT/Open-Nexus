// Package pqsig is the one place for ML-DSA-65 signatures (FIPS 204) and for the hybrid rule "Ed25519 and ML-DSA-65, both
// required" (HP-08, ADR-0029 phase 4). It is shared by every trust anchor of nexusd: control-plane request signing (P7), store and
// edge entries (P6), node identity.
//
// Interoperability: signatures are pure ML-DSA-65 (no pre-hash) with the empty context string. That is what `openssl pkeyutl -sign
// -rawin` (OpenSSL >= 3.5) and PHP `openssl_sign($msg, $sig, $key, 0)` produce, so build scripts and the control plane can sign for
// nexusd and the other way round. Domain separation is the caller's job (a fixed prefix in the signed message), exactly as with the
// Ed25519 signature next to it.
//
// Public keys are parsed only through internal/pubkey. Private keys are PKCS #8 PEM ("PRIVATE KEY"), strictly one block, ML-DSA-65
// only. The standard library reads the seed-only form; OpenSSL writes seed+expanded unless told otherwise, so every key command
// generates with `openssl genpkey -provparam ml-dsa.output_formats=seed-only -algorithm ML-DSA-65` (PHP and OpenSSL read both).
package pqsig

import (
	"bytes"
	"crypto/ed25519"
	"crypto/mldsa"
	"crypto/x509"
	"encoding/pem"
	"errors"
	"fmt"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/pubkey"
)

// SignatureSize is the size of an ML-DSA-65 signature in bytes.
const SignatureSize = 3309

// PublicKeySize is the size of an encoded ML-DSA-65 public key in bytes.
const PublicKeySize = 1952

// maxPrivatePEM bounds a private key file (seed-only PKCS #8 is 128 bytes as PEM, seed+expanded about 5.7 kB).
const maxPrivatePEM = 16 << 10

// Errors of the hybrid verifier. Callers map them to their own codes; the text never contains key material.
var (
	ErrNoClassicalKey = errors.New("pqsig: the key set has no Ed25519 key")
	ErrClassical      = errors.New("pqsig: Ed25519 signature missing or invalid")
	ErrPQMissing      = errors.New("pqsig: the key set requires an ML-DSA-65 signature")
	ErrPQ             = errors.New("pqsig: ML-DSA-65 signature invalid")
)

// GenerateKey creates a new ML-DSA-65 key.
func GenerateKey() (*mldsa.PrivateKey, error) { return mldsa.GenerateKey(mldsa.MLDSA65()) }

// MarshalPrivateKeyPEM encodes sk as PKCS #8 PEM. The caller writes it with mode 0600.
func MarshalPrivateKeyPEM(sk *mldsa.PrivateKey) ([]byte, error) {
	if sk == nil || sk.PublicKey().Parameters() != mldsa.MLDSA65() {
		return nil, errors.New("pqsig: not an ML-DSA-65 key")
	}
	der, err := x509.MarshalPKCS8PrivateKey(sk)
	if err != nil {
		return nil, err
	}
	return pem.EncodeToMemory(&pem.Block{Type: "PRIVATE KEY", Bytes: der}), nil
}

// ParsePrivateKeyPEM reads exactly one PKCS #8 "PRIVATE KEY" block holding an ML-DSA-65 key. Anything else (another block type,
// headers, a second block, text around it, another algorithm or parameter set) is an error.
func ParsePrivateKeyPEM(data []byte) (*mldsa.PrivateKey, error) {
	if len(data) > maxPrivatePEM {
		return nil, errors.New("pqsig: private key file too large")
	}
	if !bytes.HasPrefix(bytes.TrimLeft(data, " \t\r\n"), []byte("-----BEGIN ")) {
		return nil, errors.New("pqsig: data outside of a PEM block")
	}
	blk, rest := pem.Decode(data)
	if blk == nil {
		return nil, errors.New("pqsig: damaged or truncated PEM block")
	}
	if blk.Type != "PRIVATE KEY" || len(blk.Headers) != 0 {
		return nil, fmt.Errorf("pqsig: unexpected PEM block %q", blk.Type)
	}
	if len(bytes.TrimSpace(rest)) != 0 {
		return nil, errors.New("pqsig: data after the private key")
	}
	k, err := x509.ParsePKCS8PrivateKey(blk.Bytes)
	if err != nil {
		return nil, fmt.Errorf("pqsig: %w", err)
	}
	sk, ok := k.(*mldsa.PrivateKey)
	if !ok || sk.PublicKey().Parameters() != mldsa.MLDSA65() {
		return nil, errors.New("pqsig: not an ML-DSA-65 private key")
	}
	return sk, nil
}

// MarshalPublicKeyPEM encodes pk as SPKI PEM (the format internal/pubkey reads).
func MarshalPublicKeyPEM(pk *mldsa.PublicKey) ([]byte, error) {
	if pk == nil || pk.Parameters() != mldsa.MLDSA65() {
		return nil, errors.New("pqsig: not an ML-DSA-65 key")
	}
	der, err := x509.MarshalPKIXPublicKey(pk)
	if err != nil {
		return nil, err
	}
	return pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: der}), nil
}

// PublicKey returns the pubkey.Key of sk (the form the verifier and fingerprints use).
func PublicKey(sk *mldsa.PrivateKey) (pubkey.Key, error) {
	p, err := MarshalPublicKeyPEM(sk.PublicKey())
	if err != nil {
		return pubkey.Key{}, err
	}
	return pubkey.ParseOne(p, pubkey.MLDSA65)
}

// Sign returns the pure ML-DSA-65 signature of msg (hedged, empty context).
func Sign(sk *mldsa.PrivateKey, msg []byte) ([]byte, error) {
	if sk == nil || sk.PublicKey().Parameters() != mldsa.MLDSA65() {
		return nil, errors.New("pqsig: not an ML-DSA-65 key")
	}
	return sk.Sign(nil, msg, nil)
}

// Verify reports whether sig is a valid ML-DSA-65 signature of msg by k. A key of another algorithm never verifies.
func Verify(k pubkey.Key, msg, sig []byte) bool {
	if k.Algorithm != pubkey.MLDSA65 || len(sig) != SignatureSize {
		return false
	}
	pk, ok := k.Public.(*mldsa.PublicKey)
	if !ok || pk.Parameters() != mldsa.MLDSA65() {
		return false
	}
	return mldsa.Verify(pk, msg, sig, nil) == nil
}

// Verifier checks the hybrid pair. A key set always needs at least one Ed25519 key. As soon as it holds one ML-DSA-65 key, every
// message needs a valid ML-DSA-65 signature too; there is no fallback a sender (or an attacker who strips a header) can choose.
// Within each algorithm any key of the set may match (rotation: old and new key are listed side by side).
type Verifier struct {
	ed []ed25519.PublicKey
	ml []pubkey.Key
}

// NewVerifier builds a verifier from keys parsed with pubkey (allowed: Ed25519, MLDSA65). Another algorithm is an error, never
// silently ignored.
func NewVerifier(keys []pubkey.Key) (*Verifier, error) {
	v := &Verifier{}
	for _, k := range keys {
		switch k.Algorithm {
		case pubkey.Ed25519:
			p, ok := k.Ed25519()
			if !ok {
				return nil, errors.New("pqsig: malformed Ed25519 key")
			}
			v.ed = append(v.ed, p)
		case pubkey.MLDSA65:
			if _, ok := k.Public.(*mldsa.PublicKey); !ok {
				return nil, errors.New("pqsig: malformed ML-DSA-65 key")
			}
			v.ml = append(v.ml, k)
		default:
			return nil, fmt.Errorf("pqsig: a %s key cannot take part in a hybrid signature", k.Algorithm)
		}
	}
	if len(v.ed) == 0 {
		return nil, ErrNoClassicalKey
	}
	return v, nil
}

// NewVerifierFrom builds the verifier from raw Ed25519 keys (the form most callers already hold) and parsed ML-DSA-65 keys.
func NewVerifierFrom(ed []ed25519.PublicKey, pq []pubkey.Key) (*Verifier, error) {
	ks := make([]pubkey.Key, 0, len(ed)+len(pq))
	for _, e := range ed {
		der, err := x509.MarshalPKIXPublicKey(e)
		if err != nil {
			return nil, err
		}
		ks = append(ks, pubkey.Key{Algorithm: pubkey.Ed25519, Public: e, DER: der})
	}
	return NewVerifier(append(ks, pq...))
}

// ParseVerifier reads a PEM key file (trusted-keys.pem and the like) strictly and builds the verifier.
func ParseVerifier(data []byte) (*Verifier, error) {
	keys, err := pubkey.ParseMany(data, pubkey.Ed25519, pubkey.MLDSA65)
	if err != nil {
		return nil, err
	}
	return NewVerifier(keys)
}

// RequiresPQ reports whether the key set makes the ML-DSA-65 signature mandatory.
func (v *Verifier) RequiresPQ() bool { return len(v.ml) > 0 }

// Ed25519Keys returns the Ed25519 keys of the set (copy of the slice).
func (v *Verifier) Ed25519Keys() []ed25519.PublicKey {
	return append([]ed25519.PublicKey(nil), v.ed...)
}

// Verify checks both signatures of msg. edSig must be valid for one Ed25519 key. If the set holds an ML-DSA-65 key, pqSig must be
// present and valid for one of them. If the set holds none, pqSig is not looked at (a sender that already signs both ways talks to
// a receiver that does not know the new key yet).
func (v *Verifier) Verify(msg, edSig, pqSig []byte) error {
	okEd := false
	if len(edSig) == ed25519.SignatureSize {
		for _, k := range v.ed {
			if ed25519.Verify(k, msg, edSig) {
				okEd = true
				break
			}
		}
	}
	if !okEd {
		return ErrClassical
	}
	if len(v.ml) == 0 {
		return nil
	}
	if len(pqSig) == 0 {
		return ErrPQMissing
	}
	for _, k := range v.ml {
		if Verify(k, msg, pqSig) {
			return nil
		}
	}
	return ErrPQ
}

// Signer holds the hybrid pair of private keys. ML may be nil while a key set is still classical only; then SignBoth returns an
// empty second signature.
type Signer struct {
	Ed ed25519.PrivateKey
	ML *mldsa.PrivateKey
}

// SignBoth returns the Ed25519 and (if present) the ML-DSA-65 signature of msg.
func (s Signer) SignBoth(msg []byte) (edSig, pqSig []byte, err error) {
	if len(s.Ed) != ed25519.PrivateKeySize {
		return nil, nil, errors.New("pqsig: no Ed25519 private key")
	}
	edSig = ed25519.Sign(s.Ed, msg)
	if s.ML == nil {
		return edSig, nil, nil
	}
	pqSig, err = Sign(s.ML, msg)
	return edSig, pqSig, err
}
