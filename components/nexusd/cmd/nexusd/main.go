// Command nexusd is the OpenNexus host agent.
package main

import (
	"context"
	"crypto/ed25519"
	"crypto/rand"
	"crypto/tls"
	"crypto/x509"
	"encoding/hex"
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
	"os/user"
	osuser "os/user"
	"path/filepath"
	"strconv"
	"strings"
	"syscall"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/admitted"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/api"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/approval"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/approvepage"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/backend"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/backend/fake"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/backend/incus"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/chanbind"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/edgebuild"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/eventlog"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/hostexec"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/imageapproval"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/node"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pqsig"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pubkey"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/stackapprove"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/stackfetch"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/stackregistry"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/tlspolicy"
)

// shutdownGrace is how long SIGTERM waits for in-flight operations; it
// exceeds the per-operation timeout of the api package.
// version is stamped at build time: -ldflags "-X main.version=$(VERSION)" (Makefile, scripts/build-release.sh).
var version = "dev"

const shutdownGrace = 150 * time.Second

func main() {
	// Everything nexusd creates is at most group-readable; files that need
	// other modes set them explicitly.
	syscall.Umask(0o027)
	var err error
	switch {
	case len(os.Args) > 1 && (os.Args[1] == "version" || os.Args[1] == "--version"):
		fmt.Println("nexusd", version)
	case len(os.Args) > 1 && os.Args[1] == "keygen":
		err = keygen(os.Args[2:])
	case len(os.Args) > 1 && os.Args[1] == "join":
		err = join(os.Args[2:])
	case len(os.Args) > 1 && os.Args[1] == "approver":
		err = approverCmd(os.Args[2:])
	case len(os.Args) > 1 && os.Args[1] == "events":
		err = eventsCmd(os.Args[2:])
	case len(os.Args) > 1 && os.Args[1] == "update-run":
		err = updateRun(os.Args[2:])
	case len(os.Args) > 1 && os.Args[1] == "images":
		err = imagesCmd(os.Args[2:])
	case len(os.Args) > 1 && os.Args[1] == "stacks":
		err = stacksCmd(os.Args[2:])
	case len(os.Args) > 1 && os.Args[1] == "node":
		err = nodeCmd(os.Args[2:])
	case len(os.Args) > 1 && os.Args[1] == "firewall":
		err = firewallCmd(os.Args[2:])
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
	listen := fs.String("listen", env("NEXUSD_LISTEN", "127.0.0.1:7701"), "listen address(es), comma separated: host:port or unix:/path")
	socketGroup := fs.String("socket-group", env("NEXUSD_SOCKET_GROUP", ""), "group that owns unix sockets (mode 0660); empty: leave the group of the process")
	be := fs.String("backend", env("NEXUSD_BACKEND", "fake"), "backend: fake | incus")
	stateDir := fs.String("state-dir", env("NEXUSD_STATE_DIR", "/var/lib/nexusd"), "state directory (fake backend)")
	keysPath := fs.String("trusted-keys", env("NEXUSD_TRUSTED_KEYS", "/etc/nexusd/trusted-keys.pem"), "PEM file with trusted Ed25519 public keys")
	incusSock := fs.String("incus-socket", env("NEXUSD_INCUS_SOCKET", "/var/lib/incus/unix.socket"), "Incus unix socket")
	caddyAdmin := fs.String("caddy-admin", env("NEXUSD_CADDY_ADMIN", "unix:/run/nexusd/caddy-admin.sock"), "Caddy admin API of the edge cell: http://host:port or unix:/path")
	pool := fs.String("pool", env("NEXUSD_POOL", "default"), "Incus storage pool for cells")
	network := fs.String("network", env("NEXUSD_NETWORK", "nexusbr0"), "Incus bridge for cells")
	subnet := fs.String("subnet", env("NEXUSD_SUBNET", "10.77.0.0/24"), "subnet of the cell bridge (.1 is the gateway)")
	approvedStacks := fs.String("approved-stacks", env("NEXUSD_APPROVED_STACKS", stackapprove.DefaultPath), "node-local list of approved operator stacks (root-owned, 0644; ADR-0030). nexusd only reads it; without it no stack deploys")
	stackKeysDir := fs.String("stack-keys-dir", env("NEXUSD_STACK_KEYS_DIR", stackapprove.DefaultKeysDir), "directory of the deploy keys of stacks (one 0700 directory per stack)")
	stackPool := fs.String("stack-pool", env("NEXUSD_STACK_POOL", ""), "IPv4 pool the stack networks (/27 each) are taken from; default 10.80.0.0/16; must not overlap --subnet")
	stackFetchImage := fs.String("stack-fetch-image", env("NEXUSD_STACK_FETCH_IMAGE", ""), "platform image of the fetch instance of stacks, registry/repo@sha256:<digest> (needs sh, git, openssh-client, timeout, awk, du, wc, grep); must be on the approved-images list; empty: stacks cannot be fetched")
	stackBuildImage := fs.String("stack-build-image", env("NEXUSD_STACK_BUILD_IMAGE", ""), "platform image of the build instance (kaniko), registry/repo@sha256:<digest>; must be on the approved-images list; empty: services with build: are refused")
	stackRegistryListen := fs.String("stack-registry-listen", env("NEXUSD_STACK_REGISTRY_LISTEN", stackregistry.DefaultAddr), "loopback address of the node's registry of built images (127.0.0.1:<port>); the certs.d entry of host-setup.sh must name the same port")
	stackDNS := fs.String("stack-dns", env("NEXUSD_STACK_DNS", ""), "upstream resolver(s) for the allowed egress domains of stacks, comma separated; empty: stack instances resolve only the names of their own stack")
	cfDir := fs.String("cloudflared-dir", env("NEXUSD_CLOUDFLARED_DIR", "/etc/cloudflared"), "cloudflared configuration directory")
	imgFP := fs.String("image-fingerprint", env("NEXUSD_IMAGE_FINGERPRINT", ""), "expected fingerprint of images:debian/13 (empty: pin on first use)")
	approvers := fs.String("approvers", env("NEXUSD_APPROVERS", "/etc/nexusd/approvers.json"), "registered approvers (second signature, N5)")
	loginOrigin := fs.String("login-origin", env("NEXUSD_LOGIN_ORIGIN", ""), "origin(s) of the control plane login, comma separated; approvers on the same origin/rpId are refused (ADR-0017). Required for --backend incus")
	approvalListen := fs.String("approval-listen", env("NEXUSD_APPROVAL_LISTEN", ""), "listen address of the approval page (host:port); empty: no page. The page is a separate origin, never the control plane (B-04, ADR-0017)")
	approvalOrigin := fs.String("approval-origin", env("NEXUSD_APPROVAL_ORIGIN", ""), "https origin the approval page is reached at (own host name = own rpId); required with --approval-listen")
	approvalCert := fs.String("approval-tls-cert", env("NEXUSD_APPROVAL_TLS_CERT", ""), "TLS certificate of the approval page (PEM); empty: plain HTTP behind a terminator YOU control")
	approvalKey := fs.String("approval-tls-key", env("NEXUSD_APPROVAL_TLS_KEY", ""), "TLS key of the approval page (PEM)")
	expectedPorts := fs.String("expected-ports", env("NEXUSD_EXPECTED_PORTS", ""), "TCP ports besides 22 and 53 that may listen on a non-loopback address (node.baseline ports.expected), comma separated")
	edgeCaddy := fs.String("edge-caddy-binary", env("NEXUSD_EDGE_CADDY_BINARY", ""), "built edge Caddy (components/edge-caddy: Coraza WAF, Cloudflare DNS-01); REQUIRED to provision the edge cell p-edge (no Debian fallback); empty only keeps an already provisioned edge running (warning at start)")
	edgeEntry := fs.String("edge-caddy-entry", env("NEXUSD_EDGE_CADDY_ENTRY", ""), "signed entry of the edge Caddy (caddy.entry.json, with caddy.entry.json.sig next to it); default: <binary>.entry.json")
	edgePubkey := fs.String("edge-caddy-pubkey", env("NEXUSD_EDGE_CADDY_PUBKEY", ""), "Ed25519 public key (PEM) the entry is signed with; required with --edge-caddy-binary")
	panelEgress := fs.String("panel-egress", env("NEXUSD_PANEL_EGRESS", ""), "extra egress destinations of p-panel (host:port, comma separated), e.g. the SMTP relay smtp.example.com:587; web and DNS are always allowed, port 25 never")
	autostartGrace := fs.Duration("autostart-grace", 2*time.Minute, "after start-up wait this long, then start cells with boot.autostart=true that are stopped (0 = off)")
	purgeGrace := fs.Duration("purge-grace", 7*24*time.Hour, "grace period of cell.delete before cell.purge (at least 24h)")
	protectedGrace := fs.Duration("protected-snapshot-grace", 7*24*time.Hour, "how long the protected snapshots nexusd takes before destroying data live (at least 24h); expired ones are removed without approval")
	destructiveLimit := fs.Int("destructive-limit", 10, "unsigned destructive operations per hour and node (default 10, max 200; operations signed by an approver do not count)")
	_ = fs.Bool("allow-host-shell", false, "no effect: the break-glass system terminal was removed (2026-12-06); the flag is only accepted so that older unit files and install records keep starting")
	approvedImages := fs.String("approved-images", env("NEXUSD_APPROVED_IMAGES", imageapproval.DefaultPath), "node-local list of approved container images (root-owned, 0644, written only by `nexusd images approve` on the host; BC-04). nexusd only reads it; without it no image service starts")
	peerTLS := fs.String("peer-tls", env("NEXUSD_PEER_TLS", ""), "worker: PEM file with the transport keys (SPKI pins) of the relay allowed to connect (default <state-dir>/peer-tls.pem)")
	relayDir := fs.String("relay-dir", env("NEXUSD_RELAY_DIR", admitted.DefaultDir), "main server: directory of admitted-nodes.json and joining-nodes.json, read by nexus-relay (ADR-0029); written by node.admit, node.revoke, node.join.expect")
	relayUser := fs.String("relay-user", env("NEXUSD_RELAY_USER", "nexus-relay"), "main server: Linux user of nexus-relay; its outgoing connections are confined by nftables to the admitted worker addresses (table opennexus_relay)")
	mode := fs.String("mode", env("NEXUSD_MODE", "standalone"), "standalone | worker (worker: mTLS 1.3 listener on the address of the join file; needs `nexusd join` first)")
	fs.Parse(args)
	if *mode != "standalone" && *mode != "worker" {
		return fmt.Errorf("unknown mode %q", *mode)
	}
	joined, err := node.LoadJoined(*stateDir)
	if err != nil {
		return err
	}
	var workerCfg *tls.Config
	if *mode == "worker" { // ADR-0029: the only listener of a worker is mTLS 1.3, hybrid only, pinned keys; no plaintext fallback
		if joined == nil {
			return errors.New("--mode worker: this node has not joined; run `nexusd join --file <file>` first")
		}
		if workerCfg, err = workerTLS(*stateDir, *peerTLS, time.Now()); err != nil {
			return fmt.Errorf("--mode worker: %w", err)
		}
		*listen = joined.Address // the baseline (management.isolated) sees the real listener
	}

	log := slog.New(slog.NewJSONHandler(os.Stderr, nil))
	// The node id (derived from node.pub) is part of every approval
	// challenge: it must exist and stay stable from the first request on.
	if _, err := node.EnsureIdentity(*stateDir); err != nil {
		return fmt.Errorf("node identity: %w", err)
	}

	var keys []ed25519.PublicKey
	var pqKeys []pubkey.Key // HP-08: ML-DSA-65 keys of the control plane; with one, every signature needs its ML-DSA-65 twin
	data, err := os.ReadFile(*keysPath)
	switch {
	case err == nil:
		if keys, pqKeys, err = api.ParseKeySet(data); err != nil {
			return fmt.Errorf("%s: %w", *keysPath, err)
		}
	default:
		return err
	}

	if *protectedGrace < ops.MinProtectedGrace {
		return fmt.Errorf("--protected-snapshot-grace must be at least %s", ops.MinProtectedGrace)
	}
	ops.ProtectedGrace = *protectedGrace
	loginOrigins := splitList(*loginOrigin)
	if *be == "incus" && *mode != "worker" && len(loginOrigins) == 0 {
		return errors.New("--login-origin (or NEXUSD_LOGIN_ORIGIN) is required with --backend incus: approvers must not share the control plane login origin")
	}

	var b backend.Backend
	var loops func(locked func(func())) // background passes of the incus backend, started once the handler exists
	switch *be {
	case "fake":
		fb, err := fake.New(*stateDir)
		if err != nil {
			return err
		}
		fb.Mode = *mode
		fb.Approved = imageapproval.FromFile(*approvedImages, imageapproval.Policy{UID: os.Geteuid()}) // development: the list belongs to the user who runs the simulation
		fb.StackApproved = stackapprove.FromFile(*approvedStacks, stackapprove.Policy{UID: os.Geteuid()})
		if *stackKeysDir != stackapprove.DefaultKeysDir { // default: <state-dir>/stacks (the simulation runs as a normal user)
			fb.StackKeys = stackapprove.KeyStore{Dir: *stackKeysDir, UID: os.Geteuid()}
		}
		if err := fb.SetPurgeGrace(*purgeGrace); err != nil {
			return err
		}
		b = fb
	case "incus":
		ib := incus.New(*incusSock, *caddyAdmin)
		ib.Approved = imageapproval.FromFile(*approvedImages, imageapproval.RootPolicy)
		ib.StackApproved = stackapprove.FromFile(*approvedStacks, stackapprove.RootPolicy)
		ib.StackKeys = stackapprove.KeyStore{Dir: *stackKeysDir, UID: os.Geteuid()}
		if *stackPool != "" {
			spool, perr := netip.ParsePrefix(*stackPool)
			if perr != nil {
				return fmt.Errorf("--stack-pool %q: %w", *stackPool, perr)
			}
			ib.StackPool = spool
		}
		for _, d := range splitList(*stackDNS) {
			a, perr := netip.ParseAddr(d)
			if perr != nil {
				return fmt.Errorf("--stack-dns %q: %w", d, perr)
			}
			ib.StackDNS = append(ib.StackDNS, a)
		}
		ib.NodeDir, ib.Mode = *stateDir, *mode
		ib.StackFetchImage, ib.StackBuildImage = *stackFetchImage, *stackBuildImage
		if *stackFetchImage != "" || *stackBuildImage != "" {
			if err := stackfetch.CheckPin(); err != nil {
				return fmt.Errorf("the pinned github.com host key is damaged: %w", err)
			}
		}
		if *stackBuildImage != "" {
			store, serr := stackregistry.Open(filepath.Join(*stateDir, "registry"))
			if serr != nil {
				return fmt.Errorf("registry of built images: %w", serr)
			}
			srv, serr := stackregistry.Listen(store, *stackRegistryListen)
			if serr != nil {
				return fmt.Errorf("--stack-registry-listen %q: %w", *stackRegistryListen, serr)
			}
			defer srv.Close()
			ib.StackRegistry, ib.StackRegistryAddr = store, srv.Addr
		}
		sp, perr := netip.ParsePrefix(*subnet)
		if perr != nil || !sp.Addr().Is4() || sp.Bits() > 28 {
			return fmt.Errorf("--subnet %q: want an IPv4 prefix of at most /28", *subnet)
		}
		ib.Pool, ib.Network, ib.Subnet, ib.CloudflaredDir, ib.ImageFingerprint = *pool, *network, sp, *cfDir, *imgFP
		ib.Listen = splitList(*listen)
		ib.TrustedKeysPath, ib.PeerTLSPath = *keysPath, *peerTLS
		if pe := splitList(*panelEgress); len(pe) > 0 {
			if err := ops.ValidateEgressAllow(pe); err != nil {
				return fmt.Errorf("--panel-egress: %w", err)
			}
			ib.PanelEgress = pe
		}
		if *approvalListen != "" { // reserved for service ports: a DNAT on it would catch the approval page
			if _, port, perr := net.SplitHostPort(*approvalListen); perr == nil {
				ib.ApprovalPort, _ = strconv.Atoi(port)
			}
		}
		for _, p := range splitList(*expectedPorts) {
			n, perr := strconv.Atoi(p)
			if perr != nil || n < 1 || n > 65535 {
				return fmt.Errorf("--expected-ports: %q is no port", p)
			}
			ib.ExpectedPorts = append(ib.ExpectedPorts, n)
		}
		if *edgeCaddy != "" {
			entryPath := *edgeEntry
			if entryPath == "" {
				entryPath = *edgeCaddy + ".entry.json"
			}
			if *edgePubkey == "" {
				return errors.New("--edge-caddy-binary needs --edge-caddy-pubkey: the binary is only trusted through its signed entry")
			}
			entry, eerr := edgebuild.LoadEntry(entryPath, *edgePubkey)
			if eerr != nil {
				return eerr
			}
			if eerr := entry.VerifyBinary(*edgeCaddy); eerr != nil {
				return eerr
			}
			ib.CaddyBinary, ib.CaddyEntry = *edgeCaddy, &entry
		}
		if *edgeCaddy == "" {
			slog.Warn("no --edge-caddy-binary: a new edge cell (p-edge) cannot be provisioned; an existing edge keeps running (install with scripts/install.sh / host-setup.sh --edge-caddy)")
		}
		if err := ib.Validate(); err != nil {
			return err
		}
		if err := ib.RestoreFirewall(context.Background()); err != nil {
			return fmt.Errorf("restoring the cell firewall: %w", err)
		}
		if err := ib.RebuildFirewall(context.Background()); err != nil {
			slog.Warn("rebuilding the cell firewall from the current cells failed; the restored ruleset stays", "err", err)
		}
		if rep, err := ib.ReconcileAutostart(context.Background()); err != nil {
			slog.Warn("reconciling boot.autostart of the cells failed", "err", err)
		} else {
			slog.Info("boot.autostart reconciled", "tuned", rep.Tuned, "enabled", rep.Enabled, "disabled", rep.Disabled, "stopped_on_purpose", rep.Skipped)
		}
		ib.KernelCapsNote()
		if rep, err := ib.ReconcileServices(context.Background()); err != nil {
			slog.Warn("checking the container services failed", "err", err)
		} else if len(rep.Orphans)+len(rep.Drifted)+len(rep.Unapproved) > 0 {
			slog.Warn("container service instances were stopped", "orphans", rep.Orphans, "drifted", rep.Drifted, "unapproved", rep.Unapproved)
		}
		loops = func(locked func(func())) { // after the handler exists: every pass runs under the lock of the operations (BC-24)
			go runServiceLoops(context.Background(), ib, locked, serviceRetry, servicePeriod, serviceBootTries)
			go func() { // the edge may have been re-created or started after nexusd: bring its own state (deny route, default pages, catch-all) back, retrying until it answers
				for i := 0; i < 40; i++ {
					var err error
					locked(func() { err = ib.ReconcileEdge(context.Background()) })
					if err == nil {
						slog.Info("edge reconciled")
						return
					}
					slog.Warn("reconciling the edge failed; trying again", "err", err)
					time.Sleep(15 * time.Second)
				}
			}()
		}
		if *autostartGrace > 0 {
			go func() { // once, after Incus' own start-up pass: start cells that should run but do not
				time.Sleep(*autostartGrace)
				if started, err := ib.StartStopped(context.Background()); err != nil {
					slog.Warn("starting stopped autostart cells failed", "started", started, "err", err)
				} else if len(started) > 0 {
					slog.Info("started cells that should be running", "cells", started)
				}
			}()
		}
		if err := ib.RestorePorts(context.Background()); err != nil {
			slog.Warn("restoring the forwarded ports failed; nothing is forwarded until node.ports.set is called again", "err", err)
		}
		incus.PurgeGrace = *purgeGrace
		b = ib
	default:
		return fmt.Errorf("unknown backend %q", *be)
	}

	var lns []net.Listener
	if workerCfg != nil {
		ln, err := net.Listen("tcp", joined.Address)
		if err != nil {
			return fmt.Errorf("worker listener %s: %w", joined.Address, err)
		}
		lns = append(lns, ln)
	}
	for _, addr := range strings.Split(*listen, ",") {
		if workerCfg != nil {
			break
		}
		ln, err := listenOn(strings.TrimSpace(addr), *socketGroup)
		if err != nil {
			return err
		}
		lns = append(lns, ln)
	}
	var pageCfg *approvepage.Config
	if *approvalListen != "" || *approvalOrigin != "" {
		if *approvalListen == "" || *approvalOrigin == "" {
			return errors.New("--approval-listen and --approval-origin belong together")
		}
		if (*approvalCert == "") != (*approvalKey == "") {
			return errors.New("--approval-tls-cert and --approval-tls-key belong together")
		}
		pageCfg = &approvepage.Config{Origin: *approvalOrigin, LoginOrigins: loginOrigins}
		if err := pageCfg.Validate(); err != nil {
			return err
		}
		store := approval.Store{Path: *approvers, LoginOrigins: loginOrigins}
		if store.ConflictsWithLogin(*approvalOrigin, pageCfg.RPID()) {
			return errors.New("--approval-origin must not be (or be related to) the control plane login origin: the approval page needs its own origin and rpId (ADR-0017)")
		}
		pageCfg.NodeID = func() string { return node.ID(*stateDir) }
		pageCfg.Approvers = store.List
		// access ticket (ADR-0017 addendum): signed by the control plane key nexusd trusts; re-read so a key rotation applies
		pageCfg.Keys = func() (*pqsig.Verifier, error) {
			raw, err := os.ReadFile(*keysPath)
			if err != nil {
				return nil, err
			}
			return pqsig.ParseVerifier(raw)
		}
		pageCfg.Replay = &approvepage.FileReplay{Path: filepath.Join(*stateDir, "approve-tickets.json")}
		exe, _ := os.Executable()
		pageCfg.Install = approvepage.Install{Binary: exe, ApproversPath: *approvers, StateDir: *stateDir}
		if *approvalCert == "" {
			log.Warn("approval page without TLS: it must sit behind a TLS terminator you control, not behind a provider account you do not control (B-12)")
		}
	} else if *be == "incus" {
		log.Warn("no approval page configured (--approval-listen/--approval-origin): approvals cannot show the human what they sign (B-04)")
	}
	var admStore *admitted.Store
	var admChanged func(context.Context) error
	if *mode != "worker" { // ADR-0029: the main server keeps the list of admitted workers; a worker has none
		bridge, perr := netip.ParsePrefix(*subnet)
		if perr != nil {
			return fmt.Errorf("--subnet: %w", perr)
		}
		admStore = &admitted.Store{Dir: *relayDir, Bridge: bridge}
		fw := &admitted.Firewall{StateDir: *stateDir, RelayUID: relayUID(*relayUser)}
		if *be == "incus" {
			fw.Exec = hostexec.Exec{}
		}
		admChanged = func(ctx context.Context) error { return fw.Apply(ctx, admStore) }
		if *be == "incus" { // after a reboot the table is gone: load it from the lists before anything asks for a worker
			if err := admChanged(context.Background()); err != nil {
				slog.Warn("loading the relay firewall table failed", "err", err)
			}
		}
	}
	h, err := api.New(b, keys, log, api.Options{
		Admitted: admStore, AdmittedChanged: admChanged,
		RequireNodeBinding: *be == "incus" || *mode == "worker",
		Worker:             *mode == "worker",
		LoginOrigins:       loginOrigins,
		StateDir:           *stateDir, ApproversPath: *approvers, TrustedKeysPath: *keysPath, DestructiveLimit: *destructiveLimit, PQKeys: pqKeys,
		NodeID:       func() string { return node.ID(*stateDir) },
		Decommission: func() error { return node.Decommission(*stateDir, *peerTLS) },
		PeerTLSPath:  *peerTLS,
	})
	if err != nil {
		return err
	}
	if loops != nil {
		loops(h.Locked)
	}
	if _, err := h.Events().Append(eventlog.Event{
		Severity: "info", Category: "system", Action: "nexusd.start", Result: "success",
		Actor:    eventlog.Actor{Type: "system", ID: "nexusd"},
		Metadata: startMeta(*be, *mode, len(keys), workerCfg != nil),
	}); err != nil {
		return fmt.Errorf("event log: %w", err)
	}
	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
	defer stop()
	go func() { // protected snapshots whose grace period is over (ADR-0017 no. 2)
		t := time.NewTicker(time.Hour)
		defer t.Stop()
		for {
			if n := h.SweepProtectedSnapshots(ctx); n > 0 {
				log.Info("expired protected snapshots removed", "count", n)
			}
			select {
			case <-ctx.Done():
				return
			case <-t.C:
			}
		}
	}()
	if src, ok := b.(backend.WafEventSource); ok {
		go func() { // flagged requests of the edge WAF become events (bounded, no request data)
			t := time.NewTicker(30 * time.Second)
			defer t.Stop()
			for {
				select {
				case <-ctx.Done():
					return
				case <-t.C:
				}
				for _, ev := range src.WafEvents(ctx) {
					sev := "info"
					if ev.Action == "blocked" {
						sev = "warning"
					}
					if _, aerr := h.Events().Append(eventlog.Event{
						Severity: sev, Category: "security", Action: "nexusd.waf.event", Result: "denied",
						Actor:    eventlog.Actor{Type: "system", ID: "nexusd"},
						Resource: &eventlog.Resource{Type: "route", ID: ev.Host},
						Metadata: map[string]any{"host": ev.Host, "method": ev.Method, "path": ev.Path, "client_ip": ev.ClientIP, "status": ev.Status, "waf_action": ev.Action, "rules": ev.Rules, "time": ev.Time},
					}); aerr != nil {
						log.Error("event log write failed", "err", aerr)
					}
				}
			}
		}()
	}
	srv := &http.Server{
		Handler:           h,
		ReadHeaderTimeout: 5 * time.Second,
		ReadTimeout:       30 * time.Second,
		WriteTimeout:      150 * time.Second,
		TLSConfig:         workerCfg,
	}
	if workerCfg != nil { // proven connections reach net/http as chanbind.Conn: the TLS state travels in the context (MN-41)
		srv.ConnContext, srv.Handler = chanbind.ConnContext, chanbind.Handler(h)
	}

	go func() {
		<-ctx.Done()
		log.Info("shutting down: draining in-flight operations", "grace", shutdownGrace)
		// Shutdown waits for running requests (every op is bounded by the
		// api op timeout, below WriteTimeout); after the grace period the
		// remaining connections are cut.
		drain, cancel := context.WithTimeout(context.Background(), shutdownGrace)
		defer cancel()
		if err := srv.Shutdown(drain); err != nil {
			log.Error("graceful shutdown incomplete", "err", err)
			srv.Close()
		}
	}()

	log.Info("nexusd started", "listen", *listen, "backend", *be, "trustedKeys", len(keys))
	servers := len(lns)
	errc := make(chan error, len(lns)+1)
	for _, ln := range lns {
		go func(ln net.Listener) {
			if workerCfg != nil {
				// TLS handshake and the channel proof (MN-41) before the HTTP server sees the connection
				errc <- srv.Serve(chanbind.Listen(ln, workerCfg, workerProof(*stateDir, *peerTLS), func(err error) {
					log.Warn("worker connection refused", "err", err)
				}))
				return
			}
			errc <- srv.Serve(ln)
		}(ln)
	}
	if pageCfg != nil { // the approval page: its own listener, its own origin, no operation behind it
		pageLn, err := net.Listen("tcp", *approvalListen)
		if err != nil {
			return err
		}
		pageSrv := &http.Server{Handler: approvepage.Handler(*pageCfg), TLSConfig: tlspolicy.Server(false), // TLS 1.3, hybrid first; browsers of the approver may still fall back to X25519
			ReadHeaderTimeout: 5 * time.Second, ReadTimeout: 10 * time.Second, WriteTimeout: 10 * time.Second}
		go func() {
			<-ctx.Done()
			pageSrv.Close()
		}()
		go func() {
			if *approvalCert != "" {
				errc <- pageSrv.ServeTLS(pageLn, *approvalCert, *approvalKey)
			} else {
				errc <- pageSrv.Serve(pageLn)
			}
		}()
		servers++
		log.Info("approval page", "listen", *approvalListen, "origin", *approvalOrigin, "tls", *approvalCert != "")
	}
	for i := 0; i < servers; i++ {
		if err := <-errc; !errors.Is(err, http.ErrServerClosed) {
			return err
		}
	}
	return nil
}

// join applies a join file (ADR-0029): `nexusd join --file <file>`. It makes no network connection; it is a local command, not a signed operation.
func join(args []string) error {
	fs := flag.NewFlagSet("join", flag.ExitOnError)
	file := fs.String("file", "", "join file created in the panel (one line, nxjoin1.…, mode 0600)")
	stateDir := fs.String("state-dir", env("NEXUSD_STATE_DIR", "/var/lib/nexusd"), "state directory")
	keysPath := fs.String("trusted-keys", env("NEXUSD_TRUSTED_KEYS", "/etc/nexusd/trusted-keys.pem"), "PEM file that receives the signing keys of the control plane")
	peerTLS := fs.String("peer-tls", env("NEXUSD_PEER_TLS", ""), "PEM file that receives the transport keys of the relay (default <state-dir>/peer-tls.pem)")
	subnet := fs.String("subnet", env("NEXUSD_SUBNET", node.DefaultBridge.String()), "subnet of the cell bridge; the worker address must not be inside it")
	fs.Parse(args)
	if *file == "" {
		return errors.New("join: --file is required")
	}
	bridge, err := netip.ParsePrefix(*subnet)
	if err != nil {
		return fmt.Errorf("join: --subnet: %w", err)
	}
	res, err := node.Apply(node.ApplyOptions{File: *file, StateDir: *stateDir, TrustedKeys: *keysPath, PeerTLS: *peerTLS, Bridge: bridge})
	if err != nil {
		return fmt.Errorf("join: %w", err)
	}
	disp := func(hexFP string) string {
		var fp [32]byte
		b, _ := hex.DecodeString(hexFP)
		copy(fp[:], b)
		return pubkey.Display(fp)
	}
	recordJoined(*stateDir, res)
	fmt.Printf("joined as node %s (%s), address %s\n", res.NodeID, res.Name, res.Address)
	fmt.Printf("fingerprint of THIS server:   %s\n", disp(res.NodeFingerprint))
	fmt.Printf("fingerprint of the panel:     %s\n", disp(res.ControlPlaneFingerprint))
	fmt.Println("Compare the first line with the admission page in the panel before you approve.")
	if !res.TokenRemoved {
		fmt.Fprintf(os.Stderr, "WARNING: the token could not be removed from %s; delete the file\n", *file)
	}
	fmt.Printf("start with: nexusd --mode worker --state-dir %s\n", *stateDir)
	return nil
}

// approverCmd manages registered approvers (N5): a local console command,
// never an operation and never reachable through the control plane.
//
//	nexusd approver add --name N --credential-id ID --public-key FILE --rp-id RP --origin https://...
//	nexusd approver list
//	nexusd approver remove --credential-id ID
func approverCmd(args []string) error {
	if len(args) == 0 {
		return errors.New("approver: add | list | remove")
	}
	fs := flag.NewFlagSet("approver "+args[0], flag.ExitOnError)
	file := fs.String("approvers", env("NEXUSD_APPROVERS", "/etc/nexusd/approvers.json"), "approvers file")
	stateDir := fs.String("state-dir", env("NEXUSD_STATE_DIR", "/var/lib/nexusd"), "state directory (event log)")
	name := fs.String("name", "", "display name of the approver")
	cred := fs.String("credential-id", "", "WebAuthn credential id (base64url)")
	keyFile := fs.String("public-key", "", "SPKI PEM file of the credential public key (ECDSA P-256 or Ed25519)")
	rp := fs.String("rp-id", "", "WebAuthn relying party id")
	origin := fs.String("origin", "", "expected origin, https://...")
	loginOrigin := fs.String("login-origin", env("NEXUSD_LOGIN_ORIGIN", ""), "origin(s) of the control plane login: an approver may not use it (ADR-0017)")
	fs.Parse(args[1:])
	store := approval.Store{Path: *file, LoginOrigins: splitList(*loginOrigin)}
	actor := eventlog.Actor{Type: "system", ID: "console"}
	record := func(action string, meta map[string]any) error {
		l, err := eventlog.Open(filepath.Join(*stateDir, api.EventLogFile), func() string { return node.ID(*stateDir) })
		if err != nil {
			return err
		}
		_, err = l.Append(eventlog.Event{Severity: "warning", Category: "security", Action: action, Result: "success", Actor: actor, Metadata: meta})
		return err
	}
	switch args[0] {
	case "add":
		pem, err := os.ReadFile(*keyFile)
		if err != nil {
			return err
		}
		a := approval.Approver{Name: *name, CredentialID: *cred, PublicKey: string(pem), RPID: *rp, Origin: *origin}
		if err := store.Add(a); err != nil {
			return err
		}
		fmt.Printf("approver %q registered\n", a.Name)
		return record("nexusd.approver.added", map[string]any{"credential_id": a.CredentialID, "approver": a.Name})
	case "remove":
		a, err := store.Remove(*cred)
		if err != nil {
			return err
		}
		fmt.Printf("approver %q removed\n", a.Name)
		return record("nexusd.approver.removed", map[string]any{"credential_id": a.CredentialID, "approver": a.Name})
	case "list":
		list, err := store.List()
		if err != nil {
			return err
		}
		for _, a := range list {
			fmt.Printf("%s\t%s\t%s\t%s\n", a.Name, a.CredentialID, a.RPID, a.Origin)
		}
		return nil
	}
	return fmt.Errorf("approver: unknown subcommand %q", args[0])
}

// firewallCmd: "nexusd firewall init" writes the closed baseline ruleset of
// the cell bridge if the node has none yet. opennexus-cell-firewall.service
// loads this file before incus.service (B-01); host-setup.sh runs the
// command before it enables the service. It never overwrites an existing file.
func firewallCmd(args []string) error {
	if len(args) == 0 || args[0] != "init" {
		return errors.New("firewall: init")
	}
	fs := flag.NewFlagSet("firewall init", flag.ExitOnError)
	stateDir := fs.String("state-dir", env("NEXUSD_STATE_DIR", "/var/lib/nexusd"), "state directory")
	network := fs.String("network", env("NEXUSD_NETWORK", "nexusbr0"), "Incus bridge for cells")
	fs.Parse(args[1:])
	created, err := incus.SeedFirewall(*stateDir, *network)
	if err != nil {
		return err
	}
	if created {
		fmt.Printf("baseline ruleset written to %s\n", filepath.Join(*stateDir, incus.FirewallFile))
	} else {
		fmt.Printf("%s exists: unchanged\n", filepath.Join(*stateDir, incus.FirewallFile))
	}
	return nil
}

// eventsCmd: "nexusd events verify" checks the hash chain of the local log.
func eventsCmd(args []string) error {
	if len(args) == 0 || args[0] != "verify" {
		return errors.New("events: verify")
	}
	fs := flag.NewFlagSet("events verify", flag.ExitOnError)
	stateDir := fs.String("state-dir", env("NEXUSD_STATE_DIR", "/var/lib/nexusd"), "state directory")
	fs.Parse(args[1:])
	n, head, err := eventlog.Verify(filepath.Join(*stateDir, api.EventLogFile))
	if err != nil {
		return err
	}
	fmt.Printf("%d events, chain intact, head %s\n", n, head)
	return nil
}

// listenOn listens on TCP, or on a unix socket for "unix:/path".
func listenOn(addr, group string) (net.Listener, error) {
	path, isUnix := strings.CutPrefix(addr, "unix:")
	if !isUnix {
		return net.Listen("tcp", addr)
	}
	os.Remove(path) // stale socket from a previous run
	ln, err := net.Listen("unix", path)
	if err != nil {
		return nil, err
	}
	if group != "" {
		g, err := user.LookupGroup(group)
		if err != nil {
			ln.Close()
			return nil, fmt.Errorf("socket group: %w", err)
		}
		gid, _ := strconv.Atoi(g.Gid)
		if err := os.Chown(path, -1, gid); err != nil {
			ln.Close()
			return nil, err
		}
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

// splitList splits a comma separated list and drops empty items.
func splitList(s string) []string {
	var out []string
	for _, p := range strings.Split(s, ",") {
		if p = strings.TrimSpace(p); p != "" {
			out = append(out, p)
		}
	}
	return out
}

// envBool reads a switch from the environment (1, true, yes, on).
func envBool(name string) bool {
	switch strings.ToLower(os.Getenv(name)) {
	case "1", "true", "yes", "on":
		return true
	}
	return false
}

// relayUID resolves the numeric id of the relay user; -1 when the user does not exist (no chain is rendered then).
func relayUID(name string) int {
	u, err := osuser.Lookup(name)
	if err != nil {
		return -1
	}
	id, err := strconv.Atoi(u.Uid)
	if err != nil {
		return -1
	}
	return id
}

// recordJoined writes nexusd.node.joined into the event log (identifiers and fingerprints only: never the token or the check value). A failure
// is reported but does not undo the join: the state on disk is what counts.
func recordJoined(stateDir string, res *node.Result) {
	l, err := eventlog.Open(filepath.Join(stateDir, api.EventLogFile), func() string { return node.ID(stateDir) })
	if err == nil {
		_, err = l.Append(eventlog.Event{
			Severity: "info", Category: "security", Action: "nexusd.node.joined", Result: "success",
			Actor:    eventlog.Actor{Type: "system", ID: "console"},
			Resource: &eventlog.Resource{Type: "node", ID: res.NodeID},
			Metadata: map[string]any{"node": res.NodeID, "fingerprint": res.NodeFingerprint, "control_plane_fingerprint": res.ControlPlaneFingerprint},
		})
	}
	if err != nil {
		fmt.Fprintln(os.Stderr, "WARNING: the event nexusd.node.joined could not be written:", err)
	}
}
