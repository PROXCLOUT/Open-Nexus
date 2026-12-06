// Package pubkey is the one strict parser for public keys (HP-23, ADR-0029).
//
// A key file is a sequence of PEM blocks of type PUBLIC KEY holding an SPKI. Nothing else is accepted: no other block type, no PEM headers,
// no text before, between or after the blocks, no trailing data inside the DER, no oversized input. The algorithm is never "whatever the
// parser knows": the caller names the set it accepts, so an algorithm added later becomes valid nowhere by itself.
package pubkey

import (
	"bytes"
	"crypto"
	"crypto/ecdsa"
	"crypto/ed25519"
	"crypto/elliptic"
	"crypto/mldsa"
	"crypto/sha256"
	"crypto/subtle"
	"crypto/x509"
	"encoding/hex"
	"encoding/pem"
	"errors"
	"fmt"
	"sort"
	"strings"
)

// Algorithm names a signature algorithm a caller accepts.
type Algorithm string

const (
	Ed25519   Algorithm = "Ed25519"
	ECDSAP256 Algorithm = "ECDSAP256"
	MLDSA65   Algorithm = "MLDSA65"
)

const (
	// MaxBytes bounds the input of ParseOne and ParseMany.
	MaxBytes = 64 << 10
	// MaxKeys bounds the number of keys of ParseMany.
	MaxKeys = 64
)

// Key is a parsed public key together with the algorithm it was accepted as.
type Key struct {
	Algorithm Algorithm
	Public    crypto.PublicKey
	DER       []byte // the SPKI as it was in the PEM block
}

// Fingerprint is SHA-256 over the DER of the SPKI (the same value as `host.keys.rotate` uses).
func (k Key) Fingerprint() [32]byte { return sha256.Sum256(k.DER) }

// PEM returns the canonical PEM encoding of the key.
func (k Key) PEM() []byte { return pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: k.DER}) }

// Equal reports whether both keys have the same SPKI (constant time).
func (k Key) Equal(o Key) bool { return subtle.ConstantTimeCompare(k.DER, o.DER) == 1 }

// Ed25519 returns the key if it is an Ed25519 key.
func (k Key) Ed25519() (ed25519.PublicKey, bool) {
	p, ok := k.Public.(ed25519.PublicKey)
	return p, ok
}

// ParseOne reads exactly one key. allow must name at least one algorithm.
func ParseOne(data []byte, allow ...Algorithm) (Key, error) {
	keys, blocks, err := parse(data, allow)
	if err != nil {
		return Key{}, err
	}
	if blocks != 1 || len(keys) != 1 {
		return Key{}, fmt.Errorf("pubkey: want exactly one PEM block, found %d", blocks)
	}
	return keys[0], nil
}

// ParseMany reads one or more keys (trusted-keys.pem). Every byte of data must belong to a valid block (surrounding white space excepted):
// a damaged or truncated block is an error, never a silently dropped key.
func ParseMany(data []byte, allow ...Algorithm) ([]Key, error) {
	keys, _, err := parse(data, allow)
	return keys, err
}

// parse returns the distinct keys and the number of PEM blocks that were read.
func parse(data []byte, allow []Algorithm) ([]Key, int, error) {
	if len(allow) == 0 {
		return nil, 0, errors.New("pubkey: the caller names no accepted algorithm")
	}
	if len(data) > MaxBytes {
		return nil, 0, fmt.Errorf("pubkey: input larger than %d bytes", MaxBytes)
	}
	var keys []Key
	blocks := 0
	rest := data
	for {
		if len(bytes.TrimSpace(rest)) == 0 {
			break
		}
		// pem.Decode skips anything before the first "-----BEGIN"; that would hide junk, so the block has to start right here.
		if !bytes.HasPrefix(bytes.TrimLeft(rest, " \t\r\n"), []byte("-----BEGIN ")) {
			return nil, 0, errors.New("pubkey: data outside of a PEM block")
		}
		var blk *pem.Block
		blk, rest = pem.Decode(rest)
		if blk == nil {
			return nil, 0, errors.New("pubkey: damaged or truncated PEM block")
		}
		if blk.Type != "PUBLIC KEY" {
			return nil, 0, fmt.Errorf("pubkey: unexpected PEM block %q", blk.Type)
		}
		if len(blk.Headers) != 0 {
			return nil, 0, errors.New("pubkey: PEM headers are not allowed")
		}
		blocks++
		if blocks > MaxKeys {
			return nil, 0, fmt.Errorf("pubkey: more than %d keys", MaxKeys)
		}
		k, err := fromDER(blk.Bytes, allow)
		if err != nil {
			return nil, 0, err
		}
		if !contains(keys, k) { // a key listed twice (a file appended to by hand) is one key, never a second one
			keys = append(keys, k)
		}
	}
	if len(keys) == 0 {
		return nil, 0, errors.New("pubkey: no public key found")
	}
	return keys, blocks, nil
}

func contains(keys []Key, k Key) bool {
	for _, o := range keys {
		if o.Equal(k) {
			return true
		}
	}
	return false
}

func fromDER(der []byte, allow []Algorithm) (Key, error) {
	pub, err := x509.ParsePKIXPublicKey(der) // rejects trailing data inside the DER
	if err != nil {
		return Key{}, fmt.Errorf("pubkey: %w", err)
	}
	var alg Algorithm
	switch t := pub.(type) {
	case ed25519.PublicKey:
		alg = Ed25519
	case *ecdsa.PublicKey:
		if t.Curve != elliptic.P256() {
			return Key{}, errors.New("pubkey: only the curve P-256 is supported")
		}
		alg = ECDSAP256
	case *mldsa.PublicKey:
		if t.Parameters() != mldsa.MLDSA65() {
			return Key{}, errors.New("pubkey: only ML-DSA-65 is supported")
		}
		alg = MLDSA65
	default:
		return Key{}, fmt.Errorf("pubkey: unsupported key type %T", pub)
	}
	for _, a := range allow {
		if a == alg {
			return Key{Algorithm: alg, Public: pub, DER: append([]byte(nil), der...)}, nil
		}
	}
	return Key{}, fmt.Errorf("pubkey: a %s key is not accepted here", alg)
}

// SetFingerprint is the fingerprint of a key set (ADR-0029): SHA-256 over the single fingerprints (32 bytes each), sorted bytewise and
// concatenated. The order of the keys does not matter. It is shown to a human as Display(...).
func SetFingerprint(keys []Key) [32]byte {
	fps := make([][]byte, len(keys))
	for i, k := range keys {
		f := k.Fingerprint()
		fps[i] = f[:]
	}
	sort.Slice(fps, func(i, j int) bool { return bytes.Compare(fps[i], fps[j]) < 0 })
	h := sha256.New()
	for _, f := range fps {
		h.Write(f)
	}
	var out [32]byte
	copy(out[:], h.Sum(nil))
	return out
}

// Hex returns the fingerprint as 64 lower-case hex characters.
func Hex(fp [32]byte) string { return hex.EncodeToString(fp[:]) }

// Display is what a human compares: the first 32 hex characters (128 bits) in blocks of four.
func Display(fp [32]byte) string {
	h := Hex(fp)[:32]
	parts := make([]string, 0, 8)
	for i := 0; i < len(h); i += 4 {
		parts = append(parts, h[i:i+4])
	}
	return strings.Join(parts, " ")
}
