// Command nexusd is the OpenNexus host agent.
package main

import (
	"context"
	"crypto/ed25519"
	"crypto/rand"
	"crypto/x509"
	"encoding/pem"
	"errors"
	"flag"
	"fmt"
	"log/slog"
	"net"
	"net/http"
	"os"
	"os/signal"
	"path/filepath"
	"strings"
	"syscall"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/api"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/backend"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/backend/fake"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/backend/incus"
)

func main() {
	var err error
	if len(os.Args) > 1 && os.Args[1] == "keygen" {
		err = keygen(os.Args[2:])
	} else {
		err = serve(os.Args[1:])
	}
	if err != nil {
		fmt.Fprintln(os.Stderr, "nexusd:", err)
		os.Exit(1)
	}
}

func env(name, def string) string {
	if v := os.Getenv(name); v != "" {
		return v
	}
	return def
}

func serve(args []string) error {
	fs := flag.NewFlagSet("nexusd", flag.ExitOnError)
	listen := fs.String("listen", env("NEXUSD_LISTEN", "127.0.0.1:7701"), "listen address, host:port or unix:/path")
	be := fs.String("backend", env("NEXUSD_BACKEND", "fake"), "backend: fake | incus")
	stateDir := fs.String("state-dir", env("NEXUSD_STATE_DIR", "/var/lib/nexusd"), "state directory (fake backend)")
	keysPath := fs.String("trusted-keys", env("NEXUSD_TRUSTED_KEYS", "/etc/nexusd/trusted-keys.pem"), "PEM file with trusted Ed25519 public keys")
	incusSock := fs.String("incus-socket", env("NEXUSD_INCUS_SOCKET", "/var/lib/incus/unix.socket"), "Incus unix socket")
	caddyAdmin := fs.String("caddy-admin", env("NEXUSD_CADDY_ADMIN", "http://127.0.0.1:2019"), "Caddy admin API URL")
	fs.Parse(args)

	log := slog.New(slog.NewJSONHandler(os.Stderr, nil))

	data, err := os.ReadFile(*keysPath)
	if err != nil {
		return err
	}
	keys, err := api.ParseKeys(data)
	if err != nil {
		return fmt.Errorf("%s: %w", *keysPath, err)
	}

	var b backend.Backend
	switch *be {
	case "fake":
		b, err = fake.New(*stateDir)
		if err != nil {
			return err
		}
	case "incus":
		b = incus.New(*incusSock, *caddyAdmin)
	default:
		return fmt.Errorf("unknown backend %q", *be)
	}

	ln, err := listenOn(*listen)
	if err != nil {
		return err
	}
	srv := &http.Server{
		Handler:           api.New(b, keys, log),
		ReadHeaderTimeout: 5 * time.Second,
		ReadTimeout:       30 * time.Second,
		WriteTimeout:      150 * time.Second,
	}

	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
	defer stop()
	go func() {
		<-ctx.Done()
		shutdown, cancel := context.WithTimeout(context.Background(), 10*time.Second)
		defer cancel()
		srv.Shutdown(shutdown)
	}()

	log.Info("nexusd started", "listen", *listen, "backend", *be, "trustedKeys", len(keys))
	if err := srv.Serve(ln); !errors.Is(err, http.ErrServerClosed) {
		return err
	}
	return nil
}

// listenOn listens on TCP, or on a unix socket for "unix:/path".
func listenOn(addr string) (net.Listener, error) {
	path, isUnix := strings.CutPrefix(addr, "unix:")
	if !isUnix {
		return net.Listen("tcp", addr)
	}
	os.Remove(path) // stale socket from a previous run
	ln, err := net.Listen("unix", path)
	if err != nil {
		return nil, err
	}
	return ln, os.Chmod(path, 0o660)
}

// keygen writes nexusd-client.key (PKCS#8 PEM) and nexusd-client.pub (SPKI PEM).
func keygen(args []string) error {
	fs := flag.NewFlagSet("keygen", flag.ExitOnError)
	out := fs.String("out", "", "output directory")
	fs.Parse(args)
	if *out == "" {
		return errors.New("keygen: --out is required")
	}
	pub, priv, err := ed25519.GenerateKey(rand.Reader)
	if err != nil {
		return err
	}
	privDER, err := x509.MarshalPKCS8PrivateKey(priv)
	if err != nil {
		return err
	}
	pubDER, err := x509.MarshalPKIXPublicKey(pub)
	if err != nil {
		return err
	}
	if err := os.MkdirAll(*out, 0o700); err != nil {
		return err
	}
	if err := writeNew(filepath.Join(*out, "nexusd-client.key"), "PRIVATE KEY", privDER, 0o600); err != nil {
		return err
	}
	return writeNew(filepath.Join(*out, "nexusd-client.pub"), "PUBLIC KEY", pubDER, 0o644)
}

// writeNew writes a PEM file and refuses to overwrite an existing one.
func writeNew(path, typ string, der []byte, mode os.FileMode) error {
	f, err := os.OpenFile(path, os.O_WRONLY|os.O_CREATE|os.O_EXCL, mode)
	if err != nil {
		return err
	}
	if err := pem.Encode(f, &pem.Block{Type: typ, Bytes: der}); err != nil {
		f.Close()
		return err
	}
	return f.Close()
}
