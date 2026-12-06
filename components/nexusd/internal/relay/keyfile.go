package relay

import (
	"bufio"
	"crypto/ed25519"
	"crypto/rand"
	"crypto/tls"
	"crypto/x509"
	"encoding/pem"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"syscall"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/fsutil"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/tlspolicy"
)

// EnsureTransportKey loads the relay transport key (Ed25519, PKCS#8 PEM, 0600; it never leaves the host and is readable by the relay user only)
// or creates it. It returns the TLS certificate (self-signed, regenerated on every start from the same key: the pinned thing is the key).
func EnsureTransportKey(path string, now time.Time) (tls.Certificate, error) {
	raw, err := os.ReadFile(path)
	if errors.Is(err, os.ErrNotExist) {
		_, priv, gerr := ed25519.GenerateKey(rand.Reader)
		if gerr != nil {
			return tls.Certificate{}, gerr
		}
		der, merr := x509.MarshalPKCS8PrivateKey(priv)
		if merr != nil {
			return tls.Certificate{}, merr
		}
		if err := os.MkdirAll(filepath.Dir(path), 0o700); err != nil {
			return tls.Certificate{}, err
		}
		raw = pem.EncodeToMemory(&pem.Block{Type: "PRIVATE KEY", Bytes: der})
		if err := fsutil.WriteAtomic(path, raw, 0o600); err != nil {
			return tls.Certificate{}, err
		}
	} else if err != nil {
		return tls.Certificate{}, err
	}
	blk, rest := pem.Decode(raw)
	if blk == nil || blk.Type != "PRIVATE KEY" || len(rest) != 0 {
		return tls.Certificate{}, fmt.Errorf("%s: not a single PKCS#8 private key", path)
	}
	k, err := x509.ParsePKCS8PrivateKey(blk.Bytes)
	if err != nil {
		return tls.Certificate{}, fmt.Errorf("%s: %w", path, err)
	}
	priv, ok := k.(ed25519.PrivateKey)
	if !ok {
		return tls.Certificate{}, fmt.Errorf("%s: not an Ed25519 key", path)
	}
	return tlspolicy.SelfSigned(priv, "nexus-relay", now)
}

// openRegular opens a regular file without following a symlink (the lists are written by root; a link planted elsewhere must not redirect).
func openRegular(path string) (*os.File, error) {
	f, err := os.OpenFile(path, os.O_RDONLY|syscall.O_NOFOLLOW|syscall.O_NONBLOCK, 0)
	if err != nil {
		return nil, err
	}
	st, err := f.Stat()
	if err != nil || !st.Mode().IsRegular() {
		f.Close()
		return nil, errors.New("not a regular file")
	}
	return f, nil
}

func bufioReader(r io.Reader) *bufio.Reader { return bufio.NewReader(r) }

func pemOfSPKI(der []byte) []byte {
	return pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: der})
}
