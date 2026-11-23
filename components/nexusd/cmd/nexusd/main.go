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
	"github.com/opennexus/opennexus-os/components/nexusd/internal/node"
)

func main() {
	var err error
	switch {
	case len(os.Args) > 1 && os.Args[1] == "keygen":
		err = keygen(os.Args[2:])
	case len(os.Args) > 1 && os.Args[1] == "join":
		err = join(os.Args[2:])
	default:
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
	mode := fs.String("mode", env("NEXUSD_MODE", "standalone"), "standalone | worker (worker: ops are refused with node.not_joined until `nexusd join` ran)")
	fs.Parse(args)
	if *mode != "standalone" && *mode != "worker" {
		return fmt.Errorf("unknown mode %q", *mode)
	}
	joined, err := node.LoadJoined(*stateDir)
	if err != nil {
		return err
	}
	listenSet := false
	fs.Visit(func(f *flag.Flag) { listenSet = listenSet || f.Name == "listen" })
	if joined != nil && !listenSet && os.Getenv("NEXUSD_LISTEN") == "" {
		*listen = joined.NexusdListen // the address the control plane assigned (WireGuard IP)
	}

	log := slog.New(slog.NewJSONHandler(os.Stderr, nil))

	var keys []ed25519.PublicKey
	data, err := os.ReadFile(*keysPath)
	switch {
	case err == nil:
		if keys, err = api.ParseKeys(data); err != nil {
			return fmt.Errorf("%s: %w", *keysPath, err)
		}
	case errors.Is(err, os.ErrNotExist) && *mode == "worker" && joined == nil:
		log.Warn("worker not joined yet: no trusted keys; run `nexusd join`", "trustedKeys", *keysPath)
	default:
		return err
	}

	var b backend.Backend
	switch *be {
	case "fake":
		fb, err := fake.New(*stateDir)
		if err != nil {
			return err
		}
		fb.Mode = *mode
		b = fb
	case "incus":
		ib := incus.New(*incusSock, *caddyAdmin)
		ib.NodeDir, ib.Mode = *stateDir, *mode
		b = ib
	default:
		return fmt.Errorf("unknown backend %q", *be)
	}

	ln, err := listenOn(*listen)
	if err != nil {
		return err
	}
	h := api.New(b, keys, log)
	if *mode == "worker" {
		h.Gate = func() error {
			if j, err := node.LoadJoined(*stateDir); err != nil || j == nil {
				return errors.New("node has not joined a control plane")
			}
			return nil
		}
	}
	srv := &http.Server{
		Handler:           h,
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

// join registers this (fresh worker) node at the control plane with a
// one-time token. It is a local command, not a signed operation.
func join(args []string) error {
	fs := flag.NewFlagSet("join", flag.ExitOnError)
	cp := fs.String("control-plane", "", "control plane base URL (https://...)")
	panel := fs.String("panel", "", "alias of --control-plane")
	token := fs.String("token", os.Getenv("NEXUSD_JOIN_TOKEN"), "one-time join token (or NEXUSD_JOIN_TOKEN)")
	stateDir := fs.String("state-dir", env("NEXUSD_STATE_DIR", "/var/lib/nexusd"), "state directory")
	keysPath := fs.String("trusted-keys", env("NEXUSD_TRUSTED_KEYS", "/etc/nexusd/trusted-keys.pem"), "PEM file that receives the control plane public key")
	hostname := fs.String("hostname", "", "node name suggestion")
	endpoint := fs.String("endpoint", "", "public WireGuard endpoint host:port, if reachable")
	insecure := fs.Bool("insecure-dev", false, "allow http:// control plane URLs (development only)")
	fs.Parse(args)
	if *cp == "" {
		*cp = *panel
	}
	if *cp == "" {
		return errors.New("join: --control-plane is required")
	}
	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
	defer stop()
	res, err := node.Join(ctx, node.JoinOptions{
		ControlPlane: *cp, Token: *token, StateDir: *stateDir, TrustedKeys: *keysPath,
		Hostname: *hostname, Endpoint: *endpoint, InsecureDev: *insecure,
	})
	if err != nil {
		return fmt.Errorf("join: %w", err)
	}
	fmt.Printf("joined as node %s (%s); control plane key written to %s\n", res.NodeID, res.Name, *keysPath)
	fmt.Printf("start with: nexusd --mode worker --state-dir %s   (listens on %s)\n", *stateDir, res.NexusdListen)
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
