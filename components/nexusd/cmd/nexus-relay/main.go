// Command nexus-relay is the stream relay of the control plane: the WebSocket of the web terminal and the binary file
// upload and download between browser and nexusd. See internal/relay for the design.
package main

import (
	"context"
	"crypto/x509"
	"encoding/pem"
	"errors"
	"flag"
	"fmt"
	"log/slog"
	"net"
	"net/http"
	"net/netip"
	"os"
	"os/signal"
	"strings"
	"syscall"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/admitted"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/api"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/node"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pqsig"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pubkey"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/relay"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/tlspolicy"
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

const defaultTLSKey = "/var/lib/nexus-relay/relay-tls.key"

// printKey is `nexus-relay tls-key [--key FILE]`: creates the transport key if there is none and prints its public part (SPKI PEM) and the
// fingerprint (what an operator compares). host-setup.sh calls it once; the key stays owned by the relay user.
func printKey(args []string) error {
	fs := flag.NewFlagSet("tls-key", flag.ContinueOnError)
	path := fs.String("key", env("NEXUS_RELAY_TLS_KEY", defaultTLSKey), "transport key file")
	next := fs.Bool("next", false, "key change (MN-31): create <key>.next if needed and print ITS public part")
	activate := fs.Bool("activate", false, "key change: make <key>.next the transport key (the current one becomes <key>.old); restart the relay afterwards")
	dropOld := fs.Bool("drop-old", false, "key change: delete <key>.old once no worker lists it any more")
	if err := fs.Parse(args); err != nil {
		return err
	}
	switch {
	case *activate:
		if err := relay.ActivateNextTransportKey(*path); err != nil {
			return err
		}
	case *dropOld:
		return relay.DropOldTransportKey(*path)
	case *next:
		*path += relay.NextSuffix
	}
	cert, err := relay.EnsureTransportKey(*path, time.Now())
	if err != nil {
		return err
	}
	leaf, err := x509.ParseCertificate(cert.Certificate[0])
	if err != nil {
		return err
	}
	k, err := pubkey.ParseOne(pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: leaf.RawSubjectPublicKeyInfo}), pubkey.Ed25519)
	if err != nil {
		return err
	}
	set := []pubkey.Key{k}
	if !*next { // MN-40: the transport identity is {Ed25519, ML-DSA-65} (the ML-DSA-65 key is not rotated with --next)
		sk, err := relay.EnsurePQKey(strings.TrimSuffix(*path, relay.NextSuffix) + relay.PQSuffix)
		if err != nil {
			return err
		}
		ml, err := pqsig.PublicKey(sk)
		if err != nil {
			return err
		}
		set = append(set, ml)
	}
	for _, s := range set {
		fmt.Print(string(s.PEM()))
	}
	fmt.Println("fingerprint:", pubkey.Display(pubkey.SetFingerprint(set)))
	return nil
}

func run(args []string) error {
	if len(args) > 0 && args[0] == "tls-key" {
		return printKey(args[1:])
	}
	fs := flag.NewFlagSet("nexus-relay", flag.ContinueOnError)
	listen := fs.String("listen", env("NEXUS_RELAY_LISTEN", "127.0.0.1:7720"), "address of the browser-facing listener (behind the panel's reverse proxy, which terminates TLS)")
	keys := fs.String("trusted-keys", env("NEXUS_RELAY_TRUSTED_KEYS", "/etc/nexus-relay/trusted-keys.pem"), "PEM file with the Ed25519 public key(s) of the control plane")
	origins := fs.String("allowed-origin", env("NEXUS_RELAY_ALLOWED_ORIGINS", ""), "comma separated origins of the panel (https://panel.example.com); same-origin requests need none")
	admittedDir := fs.String("admitted-dir", env("NEXUS_RELAY_ADMITTED_DIR", admitted.DefaultDir), "directory of admitted-nodes.json and joining-nodes.json (written by nexusd node.admit; the only source of worker targets and pinned keys, ADR-0029)")
	tlsKey := fs.String("tls-key", env("NEXUS_RELAY_TLS_KEY", defaultTLSKey), "transport key of the relay (Ed25519, created on first start, 0600): the TLS client key towards workers")
	subnet := fs.String("subnet", env("NEXUS_RELAY_SUBNET", node.DefaultBridge.String()), "cell bridge of this host; a worker address inside it is refused")
	devPlain := fs.Bool("dev-plain-loopback", os.Getenv("NEXUS_RELAY_DEV_PLAIN_LOOPBACK") == "1", "accept http://127.0.0.1:<port> stream targets (fake stack of the development host only; never in production)")
	if err := fs.Parse(args); err != nil {
		return err
	}
	if err := tlspolicy.CheckEnvironment(); err != nil {
		return err
	}
	bridge, err := netip.ParsePrefix(*subnet)
	if err != nil {
		return fmt.Errorf("--subnet: %w", err)
	}
	raw, err := os.ReadFile(*keys)
	if err != nil {
		return err
	}
	pub, pq, err := api.ParseKeySet(raw) // HP-08: with an ML-DSA-65 key every registration needs both signatures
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
	cfg := relay.Config{Keys: pub, PQKeys: pq, AllowedOrigins: allowed, Bridge: bridge, DevPlainLoopback: *devPlain, Log: log}
	if cert, kerr := relay.EnsureTransportKey(*tlsKey, time.Now()); kerr != nil {
		log.Warn("no transport key: workers cannot be reached, the local node only", "err", kerr)
	} else {
		cfg.TLSCert, cfg.AdmittedDir, cfg.TLSKeyPath = cert, *admittedDir, *tlsKey
		// MN-40: the ML-DSA-65 half of the transport identity (channel proof towards workers, MN-41)
		if cfg.PQKey, kerr = relay.EnsurePQKey(*tlsKey + relay.PQSuffix); kerr != nil {
			return fmt.Errorf("ML-DSA-65 transport key: %w", kerr)
		}
	}
	h := relay.New(cfg)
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
