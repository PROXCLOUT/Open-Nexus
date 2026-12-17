package incus

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/fsutil"
	"io"
	"net/http"
	"net/url"
	"os"
	"os/user"
	"path/filepath"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/backend/caddy"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/defaultpages"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/hostexec"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Platform cells are cells the platform itself runs in: p-edge (Caddy),
// later p-dns (PowerDNS, dns.go), p-mail, p-ssh, p-scan, p-panel (the control plane, panel.go). Fixed address (.2 edge, .3 dns,
// .4 mail, .5 ssh, .6 scan, .7 panel), are NOT listed by cell.list and are NOT port isolated:
// project cells can reach them, they reach project cells.
//
// TLS matrix (ingress):
//
//	tunnel (Cloudflare Tunnel)  TLS ends at the Cloudflare edge (their
//	                            certificate; optionally a Cloudflare Origin CA
//	                            certificate for "Full (strict)"). cloudflared
//	                            (host) talks plain HTTP to 127.0.0.1:<port>,
//	                            which is forwarded into the edge cell's port 80;
//	                            the edge Caddy routes by Host header.
//	                            Route.tls = active once a token is installed.
//	direct (public IP)          Let's Encrypt with HTTP-01 in the edge Caddy
//	                            (edgetls.go: edge.acme.set, edge.route.set,
//	                            edge.cert.*). HTTP-01 is impossible behind a
//	                            tunnel; DNS-01 (wildcards, hosts behind the
//	                            tunnel) needs the Caddy build of
//	                            components/edge-caddy with the Cloudflare DNS
//	                            module, which Debian's package does not have.
//	                            Opening ports 80/443 of the host towards p-edge
//	                            is NOT done here (node.ports.set).

const (
	edgeCaddyBin = "/usr/local/bin/caddy" // the signed build of components/edge-caddy
	edgeUnit     = "/etc/systemd/system/caddy.service"
	edgeName     = "p-edge"
	projectUID   = 1000
	edgeReadyMk  = "/var/lib/opennexus/edge-ready"
	edgeCaddyCfg = "/etc/caddy/nexus.json"
	edgeDropIn   = "/etc/systemd/system/caddy.service.d/10-opennexus.conf"
)

const edgeConfig = `{
  "admin": {"listen": "127.0.0.1:2019"},
  "apps": {"http": {"servers": {"nexus": {
    "listen": [":80"],
    "automatic_https": {"disable": true},
    "routes": []
  }}}}
}
`

// The Debian unit runs "caddy run --config /etc/caddy/Caddyfile". Admin-API
// changes would be lost at restart, so the drop-in uses our JSON config and
// --resume (Caddy then prefers its autosaved config, i.e. the routes).
// edgeDropInBody adapts Debian's caddy.service in p-edge. EnvironmentFile carries the ACME account key and the DNS token
// (first real VPS, 2026-12-03: without it Caddy refused the TLS app, "{env.NEXUS_ACME_ACCOUNT_KEY} is empty"); no --environ,
// it would print both into the journal.
const edgeDropInBody = `[Service]
EnvironmentFile=-/etc/opennexus/caddy.env
ExecStart=
ExecStart=/usr/bin/caddy run --resume --config /etc/caddy/nexus.json
ExecReload=
`

// PlatformCellEnsure creates (once) and starts a platform cell p-<role>.
// Idempotent. Role edge is provisioned (Caddy from Debian packages), mail is
// created as a bare cell (member of the port-25 set), ssh runs OpenSSH in
// p-ssh, dns runs PowerDNS (dns.go). The image digest is recorded but, without a signed
// store on the development host, not verified (platform.image_unverified is
// not enforced); the base image is the pinned Debian 13 image.
func (b *Backend) PlatformCellEnsure(ctx context.Context, a ops.PlatformCellEnsureArgs) (ops.PlatformCell, error) {
	name := "p-" + a.Role
	created := false
	in, err := b.instance(ctx, name)
	if err != nil {
		if oe, ok := err.(*ops.Error); !ok || oe.Code != ops.CodeCellNotFound {
			return ops.PlatformCell{}, err
		}
		lim := ops.Limits{CPU: 1, MemoryMB: 512, DiskGB: 4}
		if a.Role == "scan" {
			lim = ops.Limits{CPU: 2, MemoryMB: 2048, DiskGB: 10} // clamscan loads the signature database (about 1.2 GB)
		}
		if a.Role == "mail" {
			lim = ops.Limits{CPU: 2, MemoryMB: 2048, DiskGB: 20} // clamd loads the signatures (about 1 GB); the mailboxes live in the cell
		}
		if a.Role == "panel" {
			lim = panelLimits // PHP-FPM, the worker and PostgreSQL share the cell
		}
		if a.Limits != nil {
			lim = *a.Limits
		}
		var devs map[string]map[string]string
		if a.Role == "panel" {
			if devs, err = b.panelCreateDevices(); err != nil {
				return ops.PlatformCell{}, err
			}
		}
		if err := b.createInstance(ctx, instanceSpec{
			Name: name, Label: "platform " + a.Role, Role: a.Role, IP: b.platformIP(a.Role), Limits: lim,
			AdminProxy: a.Role == "edge", Devices: devs,
			Extra: map[string]string{keyPlatVersion: a.Version, keyPlatDigest: a.Image.Digest},
		}); err != nil {
			return ops.PlatformCell{}, err
		}
		created = true
		if in, err = b.instance(ctx, name); err != nil {
			return ops.PlatformCell{}, err
		}
	}
	changed := created || in.Config[keyPlatVersion] != a.Version || in.Config[keyPlatDigest] != a.Image.Digest
	if !created && changed {
		if err := b.patchConfig(ctx, name, map[string]string{keyPlatVersion: a.Version, keyPlatDigest: a.Image.Digest}); err != nil {
			return ops.PlatformCell{}, err
		}
	}
	if a.Role == "panel" && !created {
		dropped, err := b.dropStalePanelSocket(ctx, in)
		if err != nil {
			return ops.PlatformCell{}, err
		}
		if dropped {
			delete(in.ExpandedDevices, panelSockDev) // provisionPanel adds the device at the new path
		}
	}
	if in.Status != "Running" {
		if _, err := b.action(ctx, name, "start"); err != nil {
			return ops.PlatformCell{}, err
		}
		changed = true
	}
	if a.Role == "edge" {
		if err := b.provisionEdge(ctx); err != nil {
			return ops.PlatformCell{}, err
		}
		if err := b.caddy.EnsureDenyFrom(ctx, []string{b.Subnet.Masked().String()}); err != nil {
			return ops.PlatformCell{}, err
		}
	}
	if a.Role == "panel" {
		ch, err := b.provisionPanel(ctx, in)
		if err != nil {
			return ops.PlatformCell{}, err
		}
		changed = changed || ch
	}
	if a.Role == "ssh" {
		if err := b.provisionSSH(ctx); err != nil {
			return ops.PlatformCell{}, err
		}
	}
	if a.Role == "scan" {
		ch, err := b.provisionScan(ctx)
		if err != nil {
			return ops.PlatformCell{}, err
		}
		changed = changed || ch
	}
	if a.Role == "mail" {
		ch, err := b.provisionMail(ctx)
		if err != nil {
			return ops.PlatformCell{}, err
		}
		changed = changed || ch
	}
	restarted := false
	if a.Role == "dns" {
		r, err := b.provisionDNS(ctx)
		if err != nil {
			return ops.PlatformCell{}, err
		}
		restarted = r
		changed = changed || r
	}
	return ops.PlatformCell{Cell: name, Role: a.Role, Version: a.Version, ImageDigest: a.Image.Digest, State: "running", Changed: changed, Restarted: restarted}, nil
}

// PlatformCellStatus lists platform cells (read only).
func (b *Backend) PlatformCellStatus(ctx context.Context, a ops.PlatformCellStatusArgs) (ops.PlatformCellStatusResult, error) {
	all, err := b.instances(ctx)
	if err != nil {
		return ops.PlatformCellStatusResult{}, err
	}
	res := ops.PlatformCellStatusResult{Cells: []ops.PlatformCellState{}}
	for _, in := range all {
		role := in.Config[keyRole]
		if role == "" || (a.Role != "" && a.Role != role) {
			continue
		}
		st := ops.PlatformCellState{Cell: in.Name, Role: role, Version: in.Config[keyPlatVersion], State: "stopped", Health: "unknown"}
		if in.Status == "Running" {
			st.State = "running"
			if role == "edge" {
				if _, err := b.caddy.List(ctx, "pending"); err == nil {
					st.Health = "healthy"
				} else {
					st.Health = "unhealthy"
				}
			}
			if role == "dns" {
				st.Health = "unhealthy"
				if b.dnsHealthy(ctx) {
					st.Health = "healthy"
				}
			}
		}
		res.Cells = append(res.Cells, st)
	}
	sort.Slice(res.Cells, func(i, j int) bool { return res.Cells[i].Cell < res.Cells[j].Cell })
	return res, nil
}

// provisionEdge installs Caddy inside the edge cell and writes the fixed configuration. With b.CaddyBinary (the signed
// build of components/edge-caddy: Coraza WAF, Cloudflare DNS-01) that binary is pushed into the cell after its hash was
// checked against the signed entry. Without it provisioning fails (no Debian fallback); an edge provisioned earlier keeps
// running (refreshEdgeDropIn stays tolerant).
// refreshEdgeDropIn brings the drop-in of Debian's Caddy of an edge provisioned by an older nexusd up to date and restarts
// Caddy when it changed (the provisioning itself runs only once). The built edge Caddy has its own unit.
func (b *Backend) refreshEdgeDropIn(ctx context.Context) error {
	if b.CaddyBinary != "" { // the signed build has its own unit, no drop-in; an older edge is upgraded to it (once)
		changed, err := b.upgradeEdgeCaddy(ctx)
		if err != nil || !changed {
			return err
		}
		// the new build knows the modules the stored wishes may need (DNS-01, WAF): apply them again
		if err := b.applyTLS(ctx); err != nil {
			return err
		}
		return b.applyWafStored(ctx)
	}
	if cur, err := b.readFile(ctx, edgeName, edgeDropIn); err == nil && string(cur) == edgeDropInBody {
		return nil
	}
	if err := b.putFile(ctx, edgeName, edgeDropIn, []byte(edgeDropInBody), "0644", 0, 0); err != nil {
		return err
	}
	for _, argv := range [][]string{{"/usr/bin/systemctl", "daemon-reload"}, {"/usr/bin/systemctl", "restart", "caddy"}} {
		if _, err := b.run(ctx, edgeName, argv, execOpts{}); err != nil {
			return err
		}
	}
	if !waitFor(ctx, 30*time.Second, time.Second, func() bool { _, err := b.caddy.List(ctx, "pending"); return err == nil }) {
		return ops.Errorf(ops.CodeBackend, "edge Caddy admin API does not answer after the restart")
	}
	return nil
}

func (b *Backend) provisionEdge(ctx context.Context) error {
	if err := b.ensureAdminSocket(ctx); err != nil {
		return err
	}
	if r, err := b.exec(ctx, edgeName, []string{"/usr/bin/test", "-f", edgeReadyMk}, execOpts{}); err == nil && r.Code == 0 {
		return b.refreshEdgeDropIn(ctx)
	}
	if b.CaddyBinary == "" { // no Debian fallback (HP-01): its Caddy 2.6 has no hybrid key exchange, no WAF, no DNS-01
		return ops.Errorf(ops.CodeBackend, "signed edge Caddy required: install with scripts/install.sh / host-setup.sh --edge-caddy (nexusd --edge-caddy-binary), there is no Debian fallback")
	}
	if err := b.waitNetwork(ctx, edgeName); err != nil {
		return err
	}
	env := execOpts{Env: map[string]string{"DEBIAN_FRONTEND": "noninteractive"}}
	pkgs := []string{"ca-certificates"}
	steps := [][]string{
		{"/usr/bin/apt-get", "-o", "DPkg::Lock::Timeout=300", "update", "-q"},
		append([]string{"/usr/bin/apt-get", "-o", "DPkg::Lock::Timeout=300", "install", "-y", "-q", "--no-install-recommends"}, pkgs...),
	}
	for _, argv := range steps {
		if _, err := b.run(ctx, edgeName, argv, env); err != nil {
			return err
		}
	}
	if err := b.putFile(ctx, edgeName, edgeCaddyCfg, []byte(edgeConfig), "0644", 0, 0); err != nil {
		return err
	}
	if _, err := b.run(ctx, edgeName, []string{"/usr/bin/mkdir", "-p", filepath.Dir(edgeDropIn), filepath.Dir(edgeReadyMk)}, execOpts{}); err != nil {
		return err
	}
	if err := b.installEdgeCaddy(ctx); err != nil {
		return err
	}
	b.forgetModules()
	for _, argv := range [][]string{
		{"/usr/bin/systemctl", "daemon-reload"},
		{"/usr/bin/systemctl", "enable", "caddy"},
		{"/usr/bin/systemctl", "restart", "caddy"},
	} {
		if _, err := b.run(ctx, edgeName, argv, execOpts{}); err != nil {
			return err
		}
	}
	// The admin API answers, but the running config may be the package's autosaved Caddyfile config (no "nexus" server):
	// load ours explicitly; Caddy then autosaves it and --resume keeps it across restarts.
	if !waitFor(ctx, 30*time.Second, time.Second, func() bool {
		if _, err := b.caddy.List(ctx, "pending"); err == nil {
			return true
		}
		_ = b.caddy.Load(ctx, []byte(edgeConfig))
		_, err := b.caddy.List(ctx, "pending")
		return err == nil
	}) {
		return ops.Errorf(ops.CodeBackend, "edge Caddy admin API does not answer on %s", b.AdminSocket)
	}
	if err := b.applyEdgePages(ctx); err != nil {
		return err
	}
	// a re-created edge gets the stored wishes back: environment (secrets), certificates and WAF
	if a, ok := b.loadAcme(); ok {
		a.EnvHash = ""
		if _, err := b.applyEnv(ctx, a); err != nil {
			return err
		}
	}
	if err := b.applyTLS(ctx); err != nil {
		return err
	}
	if err := b.applyWafStored(ctx); err != nil {
		return err
	}
	_, err := b.run(ctx, edgeName, []string{"/usr/bin/touch", edgeReadyMk}, execOpts{})
	return err
}

// waitNetwork waits until the cell resolves a Debian mirror name.
func (b *Backend) waitNetwork(ctx context.Context, cell string) error {
	ok := waitFor(ctx, 90*time.Second, 2*time.Second, func() bool {
		r, err := b.exec(ctx, cell, []string{"/usr/bin/getent", "hosts", "deb.debian.org"}, execOpts{})
		return err == nil && r.Code == 0
	})
	if !ok {
		return ops.Errorf(ops.CodeBackend, "cell %s has no network (DNS for deb.debian.org does not resolve; check the host firewall and the bridge)", cell)
	}
	return nil
}

func (b *Backend) tokenPath() string { return filepath.Join(b.CloudflaredDir, "token") }

// tlsState: with a tunnel token installed the certificate is the Cloudflare
// edge's (TLS ends there, origin traffic is plain HTTP on loopback).
func (b *Backend) tlsState() string {
	if _, err := os.Stat(b.tokenPath()); err == nil {
		return "active"
	}
	return "pending"
}

func (b *Backend) edgeReady(ctx context.Context) (instance, error) {
	in, err := b.instance(ctx, edgeName)
	if err != nil || in.Status != "Running" {
		return in, ops.Errorf(ops.CodeBackend, "the edge cell is not running: run platform.cell.ensure {role: edge} first")
	}
	if err := b.ensureAdminSocket(ctx); err != nil {
		return in, err
	}
	return in, nil
}

// ensureAdminSocket re-creates the proxy device of the Caddy admin API when its socket file is gone. systemd empties
// nexusd's RuntimeDirectory on every restart; Incus keeps listening on the deleted inode, so the path would stay dead.
func (b *Backend) ensureAdminSocket(ctx context.Context) error {
	if b.AdminSocket == "" {
		return nil
	}
	if _, err := os.Stat(b.AdminSocket); err == nil {
		return nil
	}
	dev := map[string]string{
		"type": "proxy", "bind": "host", "listen": "unix:" + b.AdminSocket, "connect": "tcp:127.0.0.1:2019",
		"mode": "0600", "uid": "0", "gid": "0",
	}
	if err := b.setDevice(ctx, edgeName, "admin", nil); err != nil {
		return err
	}
	return b.setDevice(ctx, edgeName, "admin", dev)
}

func svcKey(service string) string { return keySvcPre + service }

// RouteSet points a hostname at <cell address>:<port> in the edge Caddy.
func (b *Backend) RouteSet(ctx context.Context, a ops.RouteSetArgs) (ops.Route, error) {
	in, err := b.instance(ctx, a.Cell)
	if err != nil {
		return ops.Route{}, err
	}
	switch {
	case a.IsPanel(): // the hostname of the control plane: the platform cell p-panel answers (Caddy, port 80)
		if in.Status != "Running" {
			return ops.Route{}, ops.Errorf(ops.CodeBackend, "the panel cell is not running: run platform.cell.ensure {role: panel} first")
		}
	case a.Page != "": // a default page needs no workload behind it (a script template has none): the cell is enough
	case in.Config[svcKey(a.Service)] == "":
		return ops.Route{}, ops.Errorf(ops.CodeServiceNotFound, "service '%s' not found in cell '%s'", a.Service, a.Cell)
	}
	if _, err := b.edgeReady(ctx); err != nil {
		return ops.Route{}, err
	}
	// the edge never answers requests from the cell network (B-10); also for
	// edges provisioned before that rule existed
	if err := b.caddy.EnsureDenyFrom(ctx, []string{b.Subnet.Masked().String()}); err != nil {
		return ops.Route{}, err
	}
	if a.Page != "" {
		if err := b.applyEdgePages(ctx); err != nil {
			return ops.Route{}, err
		}
	}
	upstream, tr := fmt.Sprintf("%s:%d", in.Config[keyIP], a.Port), caddy.Transport{}
	if m, ok := b.meta(in, a.Service); ok && m.Image != nil && a.Page == "" && !a.IsPanel() {
		// a container service: the address is the one of ITS instance, resolved here after the ownership check; the
		// TLS mode comes from the declaration of the service, never from the caller
		if err := notLocked(in); err != nil {
			return ops.Route{}, err
		}
		if upstream, tr, err = b.imageUpstream(ctx, in, m, a); err != nil {
			return ops.Route{}, err
		}
	}
	if m, ok := b.meta(in, a.Service); ok && m.Stack != nil && a.Page == "" && !a.IsPanel() {
		if err := notLocked(in); err != nil {
			return ops.Route{}, err
		}
		if upstream, tr, err = b.stackUpstream(ctx, in, m, a); err != nil {
			return ops.Route{}, err
		}
	}
	route, err := b.caddy.SetTransport(ctx, a, upstream, b.tlsState(), tr)
	if err != nil {
		return route, err
	}
	// the catch-all stays behind the customer routes (Caddy appends new routes at the end)
	if err := b.caddy.KeepFallbackLast(ctx, defaultpages.PagesDir); err != nil {
		return route, err
	}
	b.autoCert(ctx, a.Host)
	if a.IsPanel() { // direct mode: the panel hostname moves to its own listener (no-op without ACME names / behind the tunnel)
		if err := b.applyTLS(ctx); err != nil {
			return route, err
		}
	}
	route.TLS = b.routeTLS(ctx)(a.Host)
	return route, nil
}

// RouteDelete removes a route from the edge Caddy.
func (b *Backend) RouteDelete(ctx context.Context, a ops.RouteDeleteArgs) (ops.Empty, error) {
	if _, err := b.edgeReady(ctx); err != nil {
		return ops.Empty{}, err
	}
	if err := b.caddy.Delete(ctx, a.Host); err != nil {
		return ops.Empty{}, err
	}
	return ops.Empty{}, b.applyTLS(ctx)
}

// RouteList lists the routes of the edge Caddy.
func (b *Backend) RouteList(ctx context.Context, _ ops.NoArgs) (ops.RouteList, error) {
	if in, err := b.instance(ctx, edgeName); err != nil || in.Status != "Running" {
		return ops.RouteList{Routes: []ops.Route{}}, nil
	}
	r, err := b.caddy.List(ctx, b.tlsState())
	tls := b.routeTLS(ctx)
	for i := range r {
		r[i].TLS = tls(r[i].Host)
	}
	return ops.RouteList{Routes: r}, err
}

// IngressTunnelSet configures the Cloudflare Tunnel (remotely managed: the
// control plane publishes hostnames through the Cloudflare API, nexusd does
// not). It
//   - forwards 127.0.0.1:<port> of the host to port 80 of the edge cell (an
//     Incus proxy device; loopback only, nothing is exposed),
//   - stores the token in /etc/cloudflared/token (0600, owner cloudflared; the
//     value is never returned, logged or put into an event or error),
//   - enables/starts or stops cloudflared.service through the hostexec
//     allowlist (the contract prefers systemd D-Bus; there is no D-Bus
//     client in the standard library).
func (b *Backend) IngressTunnelSet(ctx context.Context, a ops.IngressTunnelSetArgs) (ops.TunnelStatus, error) {
	port, err := a.OriginPort()
	if err != nil {
		return ops.TunnelStatus{}, err
	}
	if _, err := b.edgeReady(ctx); err != nil {
		return ops.TunnelStatus{}, err
	}
	if !a.Enabled {
		if err := b.setDevice(ctx, edgeName, "ingress", nil); err != nil {
			return ops.TunnelStatus{}, err
		}
		_, _ = b.Exec.Run(ctx, hostexec.Systemctl, []string{"stop", hostexec.Unit}, nil)
		_, _ = b.Exec.Run(ctx, hostexec.Systemctl, []string{"disable", hostexec.Unit}, nil)
		st := b.tunnelStatus(ctx)
		st.Enabled = false
		return st, nil
	}
	changed := false
	if a.TunnelToken == "" {
		if _, err := os.Stat(b.tokenPath()); err != nil {
			return ops.TunnelStatus{}, ops.Errorf(ops.CodeArgsInvalid, "tunnelToken is required to enable the tunnel the first time")
		}
	} else if old, _ := os.ReadFile(b.tokenPath()); strings.TrimSpace(string(old)) != a.TunnelToken {
		changed = true
		if err := b.writeToken(a.TunnelToken); err != nil {
			// the error text never contains the token (only the failing step)
			return ops.TunnelStatus{}, ops.Errorf(ops.CodeBackend, "cannot store the tunnel token: %v", errors.Unwrap(err))
		}
	}
	if err := b.setDevice(ctx, edgeName, "ingress", map[string]string{
		"type": "proxy", "bind": "host", "listen": fmt.Sprintf("tcp:127.0.0.1:%d", port), "connect": "tcp:127.0.0.1:80",
	}); err != nil {
		return ops.TunnelStatus{}, err
	}
	// enable + start is a no-op for a running tunnel. A new token needs a restart, which must not be waited for: the
	// request that sets it may itself come through this tunnel, and cloudflared drains open requests before it stops
	// (found on the first real host: "systemctl restart cloudflared failed" after 30 s).
	steps := [][]string{{"enable", hostexec.Unit}, {"start", hostexec.Unit}}
	if changed {
		steps = append(steps, []string{"--no-block", "restart", hostexec.Unit})
	}
	for _, args := range steps {
		if _, err := b.Exec.Run(ctx, hostexec.Systemctl, args, nil); err != nil {
			return ops.TunnelStatus{}, ops.Errorf(ops.CodeBackend, "systemctl %s cloudflared failed", args[len(args)-2])
		}
	}
	st := b.tunnelStatus(ctx)
	st.Enabled = true
	return st, nil
}

// writeToken replaces the token file atomically: 0600, owned by the
// cloudflared user when that user exists.
func (b *Backend) writeToken(token string) error {
	if err := os.MkdirAll(b.CloudflaredDir, 0o750); err != nil {
		return fmt.Errorf("mkdir: %w", os.ErrPermission)
	}
	owner, group := -1, -1
	// only root can hand the file to another user (nexusd runs as root; tests and dev runs do not)
	if u, err := user.Lookup("cloudflared"); err == nil && os.Geteuid() == 0 {
		owner, _ = strconv.Atoi(u.Uid)
		group, _ = strconv.Atoi(u.Gid)
	}
	if err := fsutil.WriteAtomicOwned(b.tokenPath(), []byte(token+"\n"), 0o600, owner, group); err != nil {
		return fmt.Errorf("write: %w", os.ErrPermission)
	}
	return nil
}

// tunnelStatus reads systemd state, the cloudflared readiness endpoint and the version.
func (b *Backend) tunnelStatus(ctx context.Context) ops.TunnelStatus {
	st := ops.TunnelStatus{State: "stopped"}
	out, _ := b.Exec.Run(ctx, hostexec.Systemctl, []string{"is-active", hostexec.Unit}, nil)
	switch strings.TrimSpace(string(out)) {
	case "active":
		st.State = "connecting"
		cctx, cancel := context.WithTimeout(ctx, 2*time.Second)
		defer cancel()
		if req, err := http.NewRequestWithContext(cctx, http.MethodGet, b.MetricsURL+"/ready", nil); err == nil {
			if resp, err := probeClient.Do(req); err == nil {
				var ready struct {
					ReadyConnections int `json:"readyConnections"`
				}
				_ = json.NewDecoder(io.LimitReader(resp.Body, 4096)).Decode(&ready)
				resp.Body.Close()
				st.Connections = ready.ReadyConnections
				if ready.ReadyConnections > 0 {
					st.State = "connected"
				}
			}
		}
	case "activating", "reloading":
		st.State = "connecting"
	case "failed":
		st.State = "error"
	}
	if v, err := b.Exec.Run(ctx, hostexec.Cloudflared, []string{"--version"}, nil); err == nil {
		if f := strings.Fields(string(v)); len(f) >= 3 && f[0] == "cloudflared" {
			st.Version = f[2]
		}
	}
	return st
}

// IngressTunnelStatus reports the tunnel state (read only).
func (b *Backend) IngressTunnelStatus(ctx context.Context, _ ops.NoArgs) (ops.TunnelStatusResult, error) {
	st := b.tunnelStatus(ctx)
	return ops.TunnelStatusResult{State: st.State, Connections: st.Connections, Version: st.Version}, nil
}

// setDevice adds, replaces or (dev == nil) removes one device of an instance.
func (b *Backend) setDevice(ctx context.Context, name, key string, dev map[string]string) error {
	var cur map[string]any
	if err := b.do(ctx, http.MethodGet, "/1.0/instances/"+url.PathEscape(name), nil, &cur); err != nil {
		return err
	}
	devices, _ := cur["devices"].(map[string]any)
	if devices == nil {
		devices = map[string]any{}
	}
	if dev == nil {
		if _, ok := devices[key]; !ok {
			return nil
		}
		delete(devices, key)
	} else {
		devices[key] = dev
	}
	body := map[string]any{}
	for _, k := range []string{"architecture", "config", "ephemeral", "profiles", "stateful", "description"} {
		if v, ok := cur[k]; ok {
			body[k] = v
		}
	}
	body["devices"] = devices
	return b.do(ctx, http.MethodPut, "/1.0/instances/"+url.PathEscape(name), body, nil)
}
