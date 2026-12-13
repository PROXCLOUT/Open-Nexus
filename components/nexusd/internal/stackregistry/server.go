package stackregistry

import (
	"context"
	"crypto/ecdsa"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/tls"
	"crypto/x509"
	"crypto/x509/pkix"
	"encoding/json"
	"encoding/pem"
	"errors"
	"fmt"
	"log/slog"
	"math/big"
	"net"
	"net/http"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/fsutil"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/tlspolicy"
)

// DefaultAddr is the loopback address of the registry. The port is part of the certs.d directory name that host-setup.sh creates
// (/etc/containers/certs.d/127.0.0.1:5810/ca.crt), so it is a fixed default, configurable with --stack-registry-listen on both sides.
const DefaultAddr = "127.0.0.1:5810"

var pathRe = regexp.MustCompile(`^/v2/(st-[0-9a-hjkmnp-tv-z]{26}/[a-z][a-z0-9-]{0,30})/(manifests|blobs)/(sha256:[0-9a-f]{64})$`)

// Handler is the read-only distribution endpoint: GET and HEAD of /v2/, of manifests by digest and of blobs by digest of a built image.
// Everything else (a tag, the catalog, the tag list, any write) is refused. Requests that do not come from loopback are refused too.
func Handler(s *Store) http.Handler {
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if host, _, err := net.SplitHostPort(r.RemoteAddr); err != nil || !net.ParseIP(host).IsLoopback() {
			regError(w, http.StatusForbidden, "DENIED", "loopback only")
			return
		}
		if r.Method != http.MethodGet && r.Method != http.MethodHead {
			w.Header().Set("Allow", "GET, HEAD")
			regError(w, http.StatusMethodNotAllowed, "UNSUPPORTED", "read only")
			return
		}
		w.Header().Set("Docker-Distribution-API-Version", "registry/2.0")
		w.Header().Set("X-Content-Type-Options", "nosniff")
		if r.URL.Path == "/v2/" || r.URL.Path == "/v2" {
			w.Header().Set("Content-Type", "application/json")
			_, _ = w.Write([]byte("{}"))
			return
		}
		m := pathRe.FindStringSubmatch(r.URL.Path)
		if m == nil || r.URL.RawQuery != "" {
			regError(w, http.StatusNotFound, "NAME_UNKNOWN", "only manifests and blobs of built images by digest are served")
			return
		}
		repo, kind, digest := m[1], m[2], m[3]
		var mediaType string
		switch kind {
		case "manifests":
			_, ok := s.lookup(repo, digest)
			if !ok {
				regError(w, http.StatusNotFound, "MANIFEST_UNKNOWN", "unknown manifest")
				return
			}
			mediaType = mtManifest
		case "blobs":
			if !s.blobOf(repo, digest) {
				regError(w, http.StatusNotFound, "BLOB_UNKNOWN", "unknown blob")
				return
			}
			mediaType = "application/octet-stream"
		}
		f, err := os.Open(s.BlobPath(digest))
		if err != nil {
			regError(w, http.StatusNotFound, "BLOB_UNKNOWN", "unknown blob")
			return
		}
		defer f.Close()
		fi, err := f.Stat()
		if err != nil || !fi.Mode().IsRegular() {
			regError(w, http.StatusNotFound, "BLOB_UNKNOWN", "unknown blob")
			return
		}
		w.Header().Set("Content-Type", mediaType)
		w.Header().Set("Docker-Content-Digest", digest)
		w.Header().Set("Etag", `"`+digest+`"`)
		w.Header().Set("Cache-Control", "public, max-age=31536000, immutable") // by digest: never changes
		http.ServeContent(w, r, "", time.Time{}, f)
	})
}

func regError(w http.ResponseWriter, status int, code, msg string) {
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(status)
	_ = json.NewEncoder(w).Encode(map[string]any{"errors": []map[string]string{{"code": code, "message": msg}}})
}

// ---- TLS: a certificate made by nexusd, trusted only through certs.d for exactly this host and port ---------------------------------

// TLSFiles are the files of the certificate. CA is the file host-setup.sh links to from certs.d/<host:port>/ca.crt; the leaf is the
// CA itself (one self-signed certificate that is valid only for the loopback IP of the registry).
type TLSFiles struct {
	Cert, Key, CA string
}

// TLSDir is the directory of the certificate below the store.
func TLSDir(storeDir string) string { return filepath.Join(storeDir, "tls") }

// CAPath is where the certificate of a store lives (the target of the symlink in certs.d).
func CAPath(storeDir string) string { return filepath.Join(TLSDir(storeDir), "ca.crt") }

const certValidity = 400 * 24 * time.Hour
const certRenewBefore = 30 * 24 * time.Hour

func certOK(certPEM []byte, ip net.IP, now time.Time) bool {
	blk, _ := pem.Decode(certPEM)
	if blk == nil {
		return false
	}
	c, err := x509.ParseCertificate(blk.Bytes)
	if err != nil || !c.IsCA || now.Add(certRenewBefore).After(c.NotAfter) || now.Before(c.NotBefore) {
		return false
	}
	for _, a := range c.IPAddresses {
		if a.Equal(ip) && len(c.IPAddresses) == 1 && len(c.DNSNames) == 0 {
			return true
		}
	}
	return false
}

// EnsureTLS creates (or keeps) the certificate for the IP of addr: ECDSA P-256, self-signed, CA:TRUE (so a client can take it as
// its only trust anchor), valid for that one IP only, renewed 30 days before it ends or when the address changed. The private key
// is 0600 and never leaves the store.
func EnsureTLS(storeDir, addr string, now time.Time) (TLSFiles, error) {
	host, _, err := net.SplitHostPort(addr)
	ip := net.ParseIP(host)
	if err != nil || ip == nil || !ip.IsLoopback() {
		return TLSFiles{}, fmt.Errorf("the registry address %q must be a loopback IP and a port", addr)
	}
	dir := TLSDir(storeDir)
	if err := os.MkdirAll(dir, 0o755); err != nil { // the certificate is public; incusd (root) reads it through certs.d
		return TLSFiles{}, err
	}
	f := TLSFiles{Cert: CAPath(storeDir), CA: CAPath(storeDir), Key: filepath.Join(dir, "server.key")}
	if certPEM, err := os.ReadFile(f.Cert); err == nil && certOK(certPEM, ip, now) {
		if _, err := os.Stat(f.Key); err == nil {
			if _, err := tls.LoadX509KeyPair(f.Cert, f.Key); err == nil {
				return f, nil
			}
		}
	}
	key, err := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	if err != nil {
		return TLSFiles{}, err
	}
	serial, err := rand.Int(rand.Reader, new(big.Int).Lsh(big.NewInt(1), 120))
	if err != nil {
		return TLSFiles{}, err
	}
	tpl := &x509.Certificate{
		SerialNumber: serial, Subject: pkix.Name{CommonName: "opennexus local registry " + addr},
		NotBefore: now.Add(-time.Hour), NotAfter: now.Add(certValidity),
		KeyUsage: x509.KeyUsageDigitalSignature | x509.KeyUsageCertSign, ExtKeyUsage: []x509.ExtKeyUsage{x509.ExtKeyUsageServerAuth},
		BasicConstraintsValid: true, IsCA: true, MaxPathLenZero: true, IPAddresses: []net.IP{ip},
	}
	der, err := x509.CreateCertificate(rand.Reader, tpl, tpl, &key.PublicKey, key)
	if err != nil {
		return TLSFiles{}, err
	}
	keyDER, err := x509.MarshalECPrivateKey(key)
	if err != nil {
		return TLSFiles{}, err
	}
	if err := fsutil.WriteAtomic(f.Key, pem.EncodeToMemory(&pem.Block{Type: "EC PRIVATE KEY", Bytes: keyDER}), 0o600); err != nil {
		return TLSFiles{}, err
	}
	if err := fsutil.WriteAtomic(f.Cert, pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: der}), 0o644); err != nil {
		return TLSFiles{}, err
	}
	return f, nil
}

// Server is the running endpoint.
type Server struct {
	Addr string
	srv  *http.Server
	ln   net.Listener
}

// Listen starts the registry on addr (a loopback IP and a port; ":0" style ports are allowed for tests). The returned server serves
// until Close.
func Listen(s *Store, addr string) (*Server, error) {
	tf, err := EnsureTLS(s.Dir(), addr, time.Now())
	if err != nil {
		return nil, err
	}
	cert, err := tls.LoadX509KeyPair(tf.Cert, tf.Key)
	if err != nil {
		return nil, err
	}
	ln, err := net.Listen("tcp", addr)
	if err != nil {
		return nil, err
	}
	// a client that connects while the certificate is renewed gets the new one on its next connection
	cfg := tlspolicy.Server(false) // Incus (a third party to this package) is the client: X25519 stays as fallback
	cfg.Certificates = []tls.Certificate{cert}
	srv := &http.Server{Handler: Handler(s), ReadHeaderTimeout: 10 * time.Second, IdleTimeout: 2 * time.Minute, MaxHeaderBytes: 16 << 10}
	out := &Server{Addr: ln.Addr().String(), srv: srv, ln: ln}
	go func() {
		if err := srv.Serve(tls.NewListener(ln, cfg)); err != nil && !errors.Is(err, http.ErrServerClosed) {
			slog.Error("the local registry stopped", "err", err)
		}
	}()
	return out, nil
}

// Close stops the server.
func (s *Server) Close() error {
	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()
	return s.srv.Shutdown(ctx)
}

// TrustName is the directory name below certs.d for an address ("127.0.0.1:5810").
func TrustName(addr string) string { return strings.TrimSpace(addr) }
