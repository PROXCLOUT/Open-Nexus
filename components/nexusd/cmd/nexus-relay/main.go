// Command nexus-relay is the stream relay of the control plane: the WebSocket of the web terminal and the binary file
// upload and download between browser and nexusd. See internal/relay for the design.
package main

import (
	"context"
	"errors"
	"flag"
	"fmt"
	"log/slog"
	"net"
	"net/http"
	"os"
	"os/signal"
	"strings"
	"syscall"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/api"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/relay"
)

func env(k, def string) string {
	if v := os.Getenv(k); v != "" {
		return v
	}
	return def
}

// version is stamped at build time: -ldflags "-X main.version=$(VERSION)".
var version = "dev"

func main() {
	if len(os.Args) > 1 && (os.Args[1] == "version" || os.Args[1] == "--version") {
		fmt.Println("nexus-relay", version)
		return
	}
	if err := run(os.Args[1:]); err != nil {
		fmt.Fprintln(os.Stderr, "nexus-relay:", err)
		os.Exit(1)
	}
}

func run(args []string) error {
	fs := flag.NewFlagSet("nexus-relay", flag.ContinueOnError)
	listen := fs.String("listen", env("NEXUS_RELAY_LISTEN", "127.0.0.1:7720"), "address of the browser-facing listener (behind the panel's reverse proxy, which terminates TLS)")
	keys := fs.String("trusted-keys", env("NEXUS_RELAY_TRUSTED_KEYS", "/etc/nexus-relay/trusted-keys.pem"), "PEM file with the Ed25519 public key(s) of the control plane")
	origins := fs.String("allowed-origin", env("NEXUS_RELAY_ALLOWED_ORIGINS", ""), "comma separated origins of the panel (https://panel.example.com); same-origin requests need none")
	public := fs.Bool("allow-public-nodes", os.Getenv("NEXUS_RELAY_ALLOW_PUBLIC_NODES") == "1", "accept node addresses outside private ranges (development only)")
	if err := fs.Parse(args); err != nil {
		return err
	}
	raw, err := os.ReadFile(*keys)
	if err != nil {
		return err
	}
	pub, err := api.ParseKeys(raw)
	if err != nil {
		return fmt.Errorf("%s: %w", *keys, err)
	}
	var allowed []string
	for _, o := range strings.Split(*origins, ",") {
		if o = strings.TrimSpace(o); o != "" {
			allowed = append(allowed, o)
		}
	}
	log := slog.New(slog.NewJSONHandler(os.Stderr, nil))
	h := relay.New(relay.Config{Keys: pub, AllowedOrigins: allowed, AllowPublicNodes: *public, Log: log})
	ln, err := net.Listen("tcp", *listen)
	if err != nil {
		return err
	}
	// no Read/WriteTimeout: streams run as long as their token allows; handlers set their own deadlines
	srv := &http.Server{Handler: h, ReadHeaderTimeout: 10 * time.Second, IdleTimeout: 60 * time.Second}
	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
	defer stop()
	go func() {
		<-ctx.Done()
		sctx, cancel := context.WithTimeout(context.Background(), 10*time.Second)
		defer cancel()
		_ = srv.Shutdown(sctx)
	}()
	log.Info("nexus-relay listening", "addr", ln.Addr().String(), "origins", len(allowed))
	if err := srv.Serve(ln); err != nil && !errors.Is(err, http.ErrServerClosed) {
		return err
	}
	return nil
}
