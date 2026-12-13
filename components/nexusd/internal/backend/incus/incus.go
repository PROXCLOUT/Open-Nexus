// Package incus implements the backend on top of the Incus REST API (unix
// socket), the Caddy admin API of the platform edge cell and, for the host
// firewall, the hostexec allowlist.
//
// It has been written without access to a real Incus (the development
// machine had no root); request shapes are covered by tests against a mock
// of the Incus API. First contact with a real host is the acceptance test
// (docs/betrieb/entwicklungs-host.md).
package incus

import (
	"context"
	"crypto/rand"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/imageapproval"
	"net"
	"net/http"
	"net/netip"
	"net/url"
	"os"
	"path"
	"regexp"
	"runtime"
	"sort"
	"strconv"
	"strings"
	"sync"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/backend"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/backend/caddy"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/edgebuild"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/hostexec"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/node"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/stackapprove"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/stackregistry"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ticket"
)

const (
	keyIsol        = "user.opennexus.isolation"
	keyLabelPre    = "user.opennexus.snapshot."
	keyProtPre     = "user.opennexus.snapprot." // + snapshot id = RFC 3339 expiry of a protected snapshot
	keyCellName    = "user.opennexus.label"
	keyPurge       = "user.opennexus.purge_after"
	keyQuar        = "user.opennexus.quarantine" // JSON quarantineMark while a cell is quarantined (B-22)
	keyEgress      = "user.opennexus.egress"
	keyIP          = "user.opennexus.ip"
	keyRole        = "user.opennexus.role" // platform cells: edge | sshgw | mail
	keySvcPre      = "user.opennexus.svc."
	keyPlatVersion = "user.opennexus.platform_version"
	keyPlatDigest  = "user.opennexus.platform_digest"

	imageServer = "https://images.linuxcontainers.org"
	imageAlias  = "debian/13"
)

const (
	// maxProcesses caps the processes (PIDs) per cell (B-14). Generous for
	// PHP-FPM/Node workloads, far below a host's pid_max.
	maxProcesses = 2048
	// ioPriority is the Incus disk priority (0-10, default 5) of project cells.
	ioPriority = "3"
)

var bridgeName = regexp.MustCompile(`^[a-z][a-z0-9]{0,14}$`)

// Backend talks to Incus, the edge Caddy and (through hostexec) nftables.
type Backend struct {
	// Unsupported answers the operations that are not written yet
	// (clone, quarantine, baseline, databases, ...): backend.error.
	backend.Unsupported

	http  *http.Client
	caddy *caddy.Client

	// NodeDir holds the node identity (keys, join state) and the image pin;
	// Mode is "standalone" or "worker". Both are set by main.
	NodeDir string
	Mode    string

	// Host configuration (defaults set by New, flags in main).
	Pool           string       // storage pool of the cells (default "default")
	Network        string       // cell bridge (default "nexusbr0")
	Subnet         netip.Prefix // cell bridge subnet (default 10.77.0.0/24; .1 gateway)
	CloudflaredDir string       // default /etc/cloudflared
	MetricsURL     string       // cloudflared readiness endpoint, default http://127.0.0.1:20241
	AdminSocket    string       // host end of the edge Caddy admin proxy
	// Listen are the listen addresses of nexusd (for node.baseline,
	// management.isolated); ExpectedPorts the TCP ports that may listen on a
	// non-loopback address besides SSH and DNS (ports.expected).
	Listen        []string
	ExpectedPorts []int
	// TrustedKeysPath and PeerTLSPath are the key files of the node (baseline keys.pinned; PeerTLSPath only on a worker, default <NodeDir>/peer-tls.pem).
	TrustedKeysPath, PeerTLSPath string
	// ApprovalPort is the port of the approval page (--approval-listen, 0: none). Together with Listen, ExpectedPorts
	// and the configured SSH gateway port it is reserved for service ports (svcports.go reservedHostPorts).
	ApprovalPort int
	// DevSudoersPath and ProcNetDir are overridden by tests.
	DevSudoersPath string
	ProcNetDir     string
	// ModprobeBlockPath is the modprobe.d file of the module block (default modprobeBlockFile; tests inject one).
	ModprobeBlockPath string
	// ProcModulesPath, ModulesBuiltinPath and KmodExceptionsPath are what kernel.modules_blocked reads besides that file
	// (defaults /proc/modules, /lib/modules/<release>/modules.builtin, modblock.ExceptionsFile; tests inject fixtures).
	ProcModulesPath, ModulesBuiltinPath, KmodExceptionsPath string
	// ProcDir is the proc root metrics.sample reads (default /proc; tests inject fixtures).
	ProcDir string
	// ImageFingerprint, if set, is the expected fingerprint of images:debian/13
	// (refuse anything else); empty: the first pull is pinned (TOFU).
	ImageFingerprint string

	// Container services (ocipull.go): Images is the registry client (default: the allowlist of the contract, tests inject a fake),
	// ImageRegistries can only narrow that allowlist, OCIMinFree/OCIPullTimeout override the defaults of a pull.
	Images ImageResolver
	// Approved is the node's own list of approved images (BC-04, imageapproval): read on every check, never cached. nil: nothing is approved.
	Approved imageapproval.Source
	// Operator compose stacks (ADR-0030, stack*.go): the node's own list of approved stacks (read on every check, never cached;
	// nil: nothing is approved), the deploy keys, the pool the stack networks' subnets come from, the resolvers upstream of the
	// stack DNS and the source of the compose file (P1b: fetch from git; nil answers backend.unsupported).
	StackApproved stackapprove.Source
	StackKeys     stackapprove.KeyStore
	StackPool     netip.Prefix // default 10.80.0.0/16, one /27 per stack
	StackDNS      []netip.Addr // upstream resolvers for the domains of a stack's egress list (none: no forwarding at all)
	StackSource   StackSource  // fetches the compose file; nil and no StackFetchImage: fetching is not available
	// Fetch and build of stacks in throw-away instances (stackjob.go, stackbuild.go; ADR-0030 2.2, 4.2). The two platform images are
	// pinned by digest ("registry/repo@sha256:...") and must be on the approved-images list. StackRegistry is the local store of built
	// images and StackRegistryAddr the loopback address (host:port) Incus pulls them from (certs.d, see host-setup.sh). Tests inject
	// StackSource and StackBuilder instead.
	StackFetchImage, StackBuildImage string
	StackBuilder                     StackBuilder
	StackRegistry                    *stackregistry.Store
	StackRegistryAddr                string
	StackFetchTimeout                time.Duration // default 10 minutes
	StackBuildTimeout                time.Duration // default 20 minutes, at most 60
	StackBuildLimits                 ops.Limits    // default 2 CPUs, 2 GB, 20 GB (ADR-0030 4.3)
	jobs                             jobState
	ImageRegistries                  []string
	OCIMinFree                       int64
	OCIPullTimeout                   time.Duration
	imagesOnce                       sync.Once
	pullMu                           sync.Mutex // one image pull per node at a time
	pullFlight                       map[string]*pullCall
	pullFlightMu                     sync.Mutex
	KernelCapPath                    string        // cap_last_cap of the kernel (default /proc/sys/kernel/cap_last_cap; tests inject a file)
	IPCooldown                       time.Duration // how long the address of a removed service instance is not reused (default 30 minutes)
	coolMu                           sync.Mutex
	cool                             map[string]int64
	dialProbe                        func(ctx context.Context, addr string) error

	// Private git repositories of customer services (gitjob.go, ADR-0031): the deploy keys (default <state>/gitkeys/<cell>/<service>)
	// and the timeout of a fetch. The fetch instance is a regular system container made from the pinned base image (no OCI), so it
	// needs no operator setting.
	GitKeysDir      string
	GitFetchTimeout time.Duration // default 5 minutes

	Exec hostexec.Runner
	// Restic runs the host's restic (restic.go); ResticTmp is the tmpfs for passphrase/key files of one call (default /run/nexusd),
	// PoolDir the mount of the storage pool (default /var/lib/incus/storage-pools/<Pool>). Tests inject fakes and temp dirs.
	Restic    hostexec.ResticRunner
	ResticTmp string
	PoolDir   string
	lookup    func(context.Context, string) ([]netip.Addr, error)
	// healthURL builds the URL for deploy health checks (tests override it).
	healthURL func(ip string, port int, p string) string
	// sleep is the pause between observation steps; wait/poll bound the wait
	// for the first healthy answer (tests shorten all three).
	sleep      func(time.Duration)
	wait, poll time.Duration

	storeMu   sync.Mutex // store.script.start: check-and-launch of one run id is atomic
	dbadminMu sync.Mutex
	portsMu   sync.Mutex                    // node.ports.set, port.set/delete and the cell purge change ports.json: read-modify-write is atomic
	dbadmin   map[string]context.CancelFunc // "<cell>/<service>" -> session timer cancel

	// stream tickets (terminal, file download/upload) and the dialer for the exec websockets
	ticketOnce  sync.Once
	ticketStore *ticket.Store
	dial        func(context.Context) (net.Conn, error)
	dns         dnsRuntime // PowerDNS in p-dns (dns.go)

	// CaddyBinary is the host path of the built edge Caddy (components/edge-caddy); CaddyEntry its verified, signed entry.
	// Without them p-edge runs Debian's Caddy: no Coraza WAF and no DNS-01 (edge.acme.set and waf.config.set refuse).
	CaddyBinary string
	CaddyEntry  *edgebuild.Entry

	// PanelKeysDir is the host directory mounted read only into p-panel (default /etc/opennexus-cp; tests set it).
	PanelKeysDir string
	// PanelEgress are extra egress entries (host:port, see ops.ValidateEgressAllow) of p-panel only: the SMTP relay and other
	// destinations the control plane needs beyond web and DNS (nexusd --panel-egress). Port 25 is refused like everywhere.
	PanelEgress []string

	cpuMu       sync.Mutex
	duMu        sync.Mutex
	duCache     map[string]duEntry // cell -> last measured size (metrics_disk.go)
	duRefreshed int                // refreshes done in the current metrics.sample
	duTTL       time.Duration      // tests; 0 = duDefaultTTL
	cpuLast     cpuTimes           // previous /proc/stat sample (memory only); cpuPercent is the delta to it

	// ExportDir holds cell exports (default <NodeDir>/exports); ExportMaxBytes
	// limits one export (default 8 GiB), ExportMaxTotal all exports (24 GiB).
	ExportDir      string
	ExportMaxBytes int64
	ExportMaxTotal int64

	scan scanRuntime // p-scan: ClamAV/YARA scans (malware.go)
	ai   aiRuntime   // p-ai: installation and model pulls in the background (ai.go)

	// OSRelease is the os-release file of the host image (default /usr/lib/os-release); sysupdate.go reads IMAGE_ID
	// and IMAGE_VERSION from it. upMu guards upJob, the one running systemd-sysupdate download.
	OSRelease string
	upMu      sync.Mutex
	upJob     *updateJob

	// Installer mode (instupdate.go): paths default to the installer constants; Fetch is the downloader (tests).
	InstallConf, ReleasePubKey, InstallCurrent string
	Fetch                                      func(ctx context.Context, url string, limit int64) ([]byte, error)
	instMu                                     sync.Mutex

	sshMu sync.Mutex // the account state of p-ssh is read, changed and written back as a whole (ssh.go)

	modMu   sync.Mutex
	modules map[string]bool // modules of the edge Caddy (list-modules), nil = unknown
	wafMu   sync.Mutex
	wafSeen map[string]bool // audit-log transaction ids that already became events
}

// New connects to the Incus unix socket and the Caddy admin API
// (http://host:port or unix:/path).
func New(socket, caddyURL string) *Backend {
	return &Backend{
		http: &http.Client{Transport: &http.Transport{
			DialContext: func(ctx context.Context, _, _ string) (net.Conn, error) {
				return (&net.Dialer{Timeout: 5 * time.Second}).DialContext(ctx, "unix", socket)
			},
			// operation waits poll with ?timeout=20, so any answer comes
			// well within this; bodies are bounded by the caller's context.
			ResponseHeaderTimeout: 60 * time.Second,
			MaxIdleConnsPerHost:   4,
			IdleConnTimeout:       90 * time.Second,
		}},
		caddy: caddy.New(caddyURL),
		dial: func(ctx context.Context) (net.Conn, error) {
			return (&net.Dialer{Timeout: 5 * time.Second}).DialContext(ctx, "unix", socket)
		},
		Pool:           "default",
		Network:        "nexusbr0",
		Subnet:         netip.MustParsePrefix("10.77.0.0/24"),
		CloudflaredDir: "/etc/cloudflared",
		MetricsURL:     "http://127.0.0.1:20241",
		AdminSocket:    strings.TrimPrefix(caddyURL, "unix:"),
		Exec:           hostexec.Exec{},
		lookup:         defaultLookup,
		healthURL:      func(ip string, port int, p string) string { return fmt.Sprintf("http://%s:%d%s", ip, port, p) },
		sleep:          time.Sleep,
		wait:           60 * time.Second,
		poll:           time.Second,
	}
}

// mapNotFound turns an Incus 404 into the given op error.
func mapNotFound(err error, code, msg string) error {
	if se, ok := err.(*statusError); ok && se.status == http.StatusNotFound {
		return ops.Errorf(code, "%s", msg)
	}
	return err
}

func notImplemented(what string) error {
	return ops.Errorf(ops.CodeBackend, "%s not implemented in incus backend", what)
}

// Validate checks the host configuration (names end up in the firewall script).
func (b *Backend) Validate() error {
	if !bridgeName.MatchString(b.Network) {
		return fmt.Errorf("invalid bridge name %q", b.Network)
	}
	if !b.Subnet.IsValid() || !b.Subnet.Addr().Is4() {
		return fmt.Errorf("invalid subnet")
	}
	if err := validateStackPool(b.stackPool(), b.Subnet); err != nil {
		return err
	}
	return nil
}

func mustJSON(v any) string {
	data, _ := json.Marshal(v)
	return string(data)
}

type instance struct {
	Name            string                       `json:"name"`
	Status          string                       `json:"status"`
	Type            string                       `json:"type"`
	CreatedAt       time.Time                    `json:"created_at"`
	Config          map[string]string            `json:"config"`
	ExpandedConfig  map[string]string            `json:"expanded_config"` // own config merged over the profiles' (BC-34)
	Profiles        []string                     `json:"profiles"`
	ExpandedDevices map[string]map[string]string `json:"expanded_devices"`
}

func (i instance) egress() ops.Egress {
	e := ops.Egress{Mode: "default", Allow: []string{}}
	if raw := i.Config[keyEgress]; raw != "" {
		_ = json.Unmarshal([]byte(raw), &e)
		if e.Mode != "strict" {
			e.Mode = "default"
		}
		if e.Allow == nil {
			e.Allow = []string{}
		}
	}
	return e
}

func (i instance) cell() ops.Cell {
	c := ops.Cell{
		Name: i.Name, Label: i.Config[keyCellName], State: "stopped", Isolation: i.Config[keyIsol],
		Egress: i.egress(), CreatedAt: i.CreatedAt.UTC().Format(time.RFC3339),
	}
	if i.Status == "Running" {
		c.State = "running"
	}
	if pa := i.Config[keyPurge]; pa != "" {
		c.State, c.PurgeAfter = "pending_deletion", &pa
	}
	if i.Config[keyQuar] != "" {
		c.State = "quarantined"
	}
	c.Limits.CPU, _ = strconv.Atoi(i.Config["limits.cpu"])
	var mb, gb int
	fmt.Sscanf(i.Config["limits.memory"], "%dMiB", &mb)
	fmt.Sscanf(i.ExpandedDevices["root"]["size"], "%dGiB", &gb)
	c.Limits.MemoryMB, c.Limits.DiskGB = mb, gb
	return c
}

func (b *Backend) instance(ctx context.Context, name string) (instance, error) {
	var in instance
	err := b.do(ctx, http.MethodGet, "/1.0/instances/"+url.PathEscape(name)+"?recursion=1", nil, &in)
	if err == nil && isService(in) { // the instance of a container service is never a cell, whatever name a caller sends
		return instance{}, ops.Errorf(ops.CodeCellNotFound, "cell '%s' not found", name)
	}
	return in, mapNotFound(err, ops.CodeCellNotFound, fmt.Sprintf("cell '%s' not found", name))
}

func (b *Backend) instances(ctx context.Context) ([]instance, error) {
	var all []instance
	err := b.do(ctx, http.MethodGet, "/1.0/instances?recursion=2", nil, &all)
	return all, err
}

func (b *Backend) patchConfig(ctx context.Context, name string, cfg map[string]string) error {
	return b.do(ctx, http.MethodPatch, "/1.0/instances/"+url.PathEscape(name), map[string]any{"config": cfg}, nil)
}

// HostInfo reports host data from /proc.
func (b *Backend) HostInfo(ctx context.Context, _ ops.NoArgs) (ops.HostInfo, error) {
	host, _ := os.Hostname()
	info := ops.HostInfo{Hostname: host, Version: ops.DefaultVersion, Channel: ops.DefaultChannel, Backend: "incus"}
	if v, ok := b.imageVersion(); ok { // on the OpenNexus OS image the version is the image's (it changes with system.update.apply)
		info.Version = v
	} else if h, inst := b.installerHost(); inst { // installed by scripts/install.sh: the version is the current release
		info.Version = h.current
		info.Update = b.instUpdateStatus(ctx)
	}
	info.CPUCount = runtime.NumCPU()
	if data, err := os.ReadFile("/proc/uptime"); err == nil {
		f, _ := strconv.ParseFloat(strings.Fields(string(data))[0], 64)
		info.UptimeSeconds = int64(f)
	}
	if data, err := os.ReadFile("/proc/meminfo"); err == nil {
		var total, avail int
		for _, l := range strings.Split(string(data), "\n") {
			fmt.Sscanf(l, "MemTotal: %d kB", &total)
			fmt.Sscanf(l, "MemAvailable: %d kB", &avail)
		}
		info.MemoryTotalMB, info.MemoryUsedMB = total/1024, (total-avail)/1024
	}
	return info, nil
}

// HostHealth checks that Incus and Caddy answer.
func (b *Backend) HostHealth(ctx context.Context, _ ops.NoArgs) (ops.HostHealth, error) {
	h := ops.HostHealth{OK: true}
	add := func(name string, err error) {
		c := ops.Check{Name: name, OK: err == nil, Detail: "ok"}
		if err != nil {
			c.Detail, h.OK = err.Error(), false
		}
		h.Checks = append(h.Checks, c)
	}
	add("incus", b.do(ctx, http.MethodGet, "/1.0", nil, nil))
	if in, err := b.instance(ctx, "p-edge"); err == nil && in.Status == "Running" {
		_, err := b.caddy.List(ctx, "pending")
		add("edge-caddy", err)
	} else {
		h.Checks = append(h.Checks, ops.Check{Name: "edge-caddy", OK: true, Detail: "edge cell not created yet"})
	}
	return h, nil
}

// instanceSpec describes one new instance (project cell or platform cell).
type instanceSpec struct {
	Name, Label, Isolation, Role string
	IP                           string
	Limits                       ops.Limits
	VM                           bool
	AdminProxy                   bool                         // edge: Caddy admin API on a host unix socket
	Devices                      map[string]map[string]string // further devices (panel: nexusd socket, relay, keys directory)
	Extra                        map[string]string
}

// nicFilters are the Incus bridged-NIC options that make the bridge port drop
// frames with a foreign source MAC, IPv4 or IPv6 address. The egress rules
// bind to the cell's IP; without these a root user in a cell could take
// over the address of another cell (or of p-mail) and inherit its rules.
// The bridge has no IPv6: ipv6_filtering drops all IPv6 from the cell.
var nicFilters = map[string]string{
	"security.mac_filtering":  "true",
	"security.ipv4_filtering": "true",
	"security.ipv6_filtering": "true",
}

// ensureNICFilters brings the NIC of an instance created before the filters
// existed up to date. Called before every start (the change applies to the
// next start of the instance).
func (b *Backend) ensureNICFilters(ctx context.Context, in instance) error {
	nic, ok := in.ExpandedDevices["eth0"]
	if !ok || nic["type"] != "nic" {
		return nil
	}
	missing := false
	for k, v := range nicFilters {
		if nic[k] != v {
			missing = true
		}
	}
	if !missing {
		return nil
	}
	merged := map[string]string{}
	for k, v := range nic {
		merged[k] = v
	}
	for k, v := range nicFilters {
		merged[k] = v
	}
	return b.do(ctx, http.MethodPatch, "/1.0/instances/"+url.PathEscape(in.Name), map[string]any{"devices": map[string]any{"eth0": merged}}, nil)
}

// ensureLimits brings an instance created before the process and I/O limits
// (B-14) or the guest API switch (B-26) up to date; called before every start.
func (b *Backend) ensureLimits(ctx context.Context, in instance) error {
	want := map[string]string{"limits.disk.priority": ioPriority, "security.guestapi": "false"}
	if in.Type != "virtual-machine" {
		want["limits.processes"] = strconv.Itoa(maxProcesses)
	}
	patch := map[string]string{}
	for k, v := range want {
		if cur, ok := in.Config[k]; !ok || (k == "security.guestapi" && cur != v) {
			patch[k] = v // an operator's own limits.processes / priority stays
		}
	}
	if len(patch) == 0 {
		return nil
	}
	return b.patchConfig(ctx, in.Name, patch)
}

// setAutostart records whether Incus may start the instance at boot. A cell
// that was stopped on purpose (cell.stop, cell.delete) must not come back
// after a reboot or an Incus restart (B-07); cell.start turns it on again.
func (b *Backend) setAutostart(ctx context.Context, name string, on bool) error {
	return b.patchConfig(ctx, name, map[string]string{"boot.autostart": strconv.FormatBool(on)})
}

func (b *Backend) createInstance(ctx context.Context, sp instanceSpec) error {
	fp, err := b.baseImage(ctx, sp.VM)
	if err != nil {
		return err
	}
	typ := "container"
	if sp.VM {
		typ = "virtual-machine"
	}
	nic := map[string]string{"type": "nic", "network": b.Network, "name": "eth0", "ipv4.address": sp.IP}
	for k, v := range nicFilters { // a cell cannot take over the MAC or an address of another cell (B-02)
		nic[k] = v
	}
	cfg := map[string]string{
		"limits.cpu":    strconv.Itoa(sp.Limits.CPU),
		"limits.memory": fmt.Sprintf("%dMiB", sp.Limits.MemoryMB),
		// every container gets its own uid/gid range on the host (a break-out
		// in one cell does not carry uid rights into another)
		"security.idmap.isolated": "true",
		// a fork bomb in one cell must not exhaust the PID table of the host (B-14);
		// the I/O priority keeps a disk-hungry cell from starving the others
		"limits.disk.priority": ioPriority,
		// the guest API would expose user.opennexus.* (egress list, metadata) to the cell (B-26)
		"security.guestapi": "false",
		"boot.autostart":    "true",
		keyIP:               sp.IP,
		keyCellName:         sp.Label,
	}
	if !sp.VM { // limits.processes exists for containers only
		cfg["limits.processes"] = strconv.Itoa(maxProcesses)
	}
	for k, v := range autostartConfig(sp.Role) { // platform cells first at boot, project cells after
		cfg[k] = v
	}
	for k, v := range sp.Extra {
		cfg[k] = v
	}
	if sp.Role != "" {
		cfg[keyRole] = sp.Role
	} else {
		cfg[keyIsol] = sp.Isolation
		// bridge port isolation: project cells cannot talk to each other,
		// only to non-isolated ports (the edge cell, the gateway)
		nic["security.port_isolation"] = "true"
	}
	devices := map[string]any{
		"root": map[string]string{"type": "disk", "path": "/", "pool": b.Pool, "size": fmt.Sprintf("%dGiB", sp.Limits.DiskGB)},
		"eth0": nic,
	}
	if sp.AdminProxy {
		devices["admin"] = map[string]string{
			"type": "proxy", "bind": "host", "listen": "unix:" + b.AdminSocket, "connect": "tcp:127.0.0.1:2019",
			"mode": "0600", "uid": "0", "gid": "0",
		}
	}
	for k, d := range sp.Devices {
		devices[k] = d
	}
	body := map[string]any{
		"name": sp.Name, "type": typ, "start": false,
		"source":  map[string]any{"type": "image", "fingerprint": fp},
		"config":  cfg,
		"devices": devices,
	}
	return b.do(ctx, http.MethodPost, "/1.0/instances", body, nil)
}

// CellCreate creates and starts a project cell: a Debian 13 system container
// (hardened/dedicated: virtual machine) from the pinned image, with limits,
// a static address on the cell bridge and port isolation.
func (b *Backend) CellCreate(ctx context.Context, a ops.CellCreateArgs) (ops.Cell, error) {
	_, err := b.instance(ctx, a.Name)
	if err == nil {
		return ops.Cell{}, ops.Errorf(ops.CodeCellExists, "cell '%s' already exists", a.Name)
	}
	if oe, ok := err.(*ops.Error); !ok || oe.Code != ops.CodeCellNotFound {
		return ops.Cell{}, err // not "does not exist": do not create blindly
	}
	// a service port that is still stored for this NAME (cell removed behind nexusd's back) must not apply to the new
	// cell, and a stale address is cleaned in applyNft (refreshPorts)
	if err := b.dropCellPorts(ctx, a.Name); err != nil {
		return ops.Cell{}, err
	}
	ip, err := b.allocIP(ctx)
	if err != nil {
		return ops.Cell{}, err
	}
	if err := b.createInstance(ctx, instanceSpec{
		Name: a.Name, Label: a.Label, Isolation: a.Isolation, IP: ip, Limits: a.Limits, VM: a.Isolation != "standard",
	}); err != nil {
		return ops.Cell{}, err
	}
	return b.CellStart(ctx, ops.CellRef{Name: a.Name})
}

// allocIP picks the lowest free host address from .10 on (.2-.9 are reserved
// for platform cells). Operations are serialised by the api layer.
func (b *Backend) allocIP(ctx context.Context) (string, error) {
	all, err := b.instances(ctx)
	if err != nil {
		return "", err
	}
	used := b.coolingIPs() // addresses of removed service instances rest for a while (ipcool.go)
	for _, in := range all {
		used[in.Config[keyIP]] = true
	}
	base := b.Subnet.Masked().Addr()
	ip := base
	for i := 0; i < 10; i++ {
		ip = ip.Next()
	}
	for b.Subnet.Contains(ip) && ip.Next().IsValid() && b.Subnet.Contains(ip.Next()) { // never the broadcast address
		if !used[ip.String()] {
			return ip.String(), nil
		}
		ip = ip.Next()
	}
	return "", ops.Errorf(ops.CodeBackend, "no free address in %s", b.Subnet)
}

// platformIP is the fixed address of a platform cell.
func (b *Backend) platformIP(role string) string {
	off := map[string]int{"edge": 2, "dns": 3, "mail": 4, "ssh": 5, "scan": 6, "panel": 7, "ai": 8}[role]
	ip := b.Subnet.Masked().Addr()
	for i := 0; i < off; i++ {
		ip = ip.Next()
	}
	return ip.String()
}

// PurgeGrace is the time between cell.delete and the earliest cell.purge.
var PurgeGrace = 7 * 24 * time.Hour

// CellDelete only marks: stop the instance and record purgeAfter. The data
// stays until cell.purge (UNTESTED; network cut-off is still missing).
func (b *Backend) CellDelete(ctx context.Context, a ops.CellRef) (ops.CellDeleteResult, error) {
	in, err := b.instance(ctx, a.Name)
	if err != nil {
		return ops.CellDeleteResult{}, err
	}
	if in.Config[keyQuar] != "" { // the evidence stays until somebody releases the cell
		return ops.CellDeleteResult{}, ops.Errorf(ops.CodeCellQuarantined, "cell '%s' is quarantined (evidence is kept)", a.Name)
	}
	if in.Status == "Running" {
		if _, err := b.CellStop(ctx, a); err != nil {
			return ops.CellDeleteResult{}, err
		}
	}
	after := time.Now().Add(PurgeGrace).UTC().Format(time.RFC3339)
	// a cell marked for deletion never autostarts, even if it was stopped already
	err = b.patchConfig(ctx, a.Name, map[string]string{keyPurge: after, "boot.autostart": "false"})
	return ops.CellDeleteResult{State: "pending_deletion", PurgeAfter: after}, err
}

func (b *Backend) action(ctx context.Context, name, action string) (ops.Cell, error) {
	in, err := b.instance(ctx, name)
	if err != nil {
		return ops.Cell{}, err
	}
	if in.Config[keyPurge] != "" && action == "start" {
		return ops.Cell{}, ops.Errorf(ops.CodeCellPendingDeletion, "cell '%s' is pending deletion", name)
	}
	if in.Config[keyQuar] != "" {
		return ops.Cell{}, ops.Errorf(ops.CodeCellQuarantined, "cell '%s' is quarantined", name)
	}
	if action == "start" {
		if in.Config[keyIP] != "" {
			// the firewall rules exist before the cell can send a single packet
			if err := b.applyNft(ctx); err != nil {
				return ops.Cell{}, err
			}
		}
		if err := b.ensureNICFilters(ctx, in); err != nil {
			return ops.Cell{}, err
		}
		if err := b.ensureLimits(ctx, in); err != nil {
			return ops.Cell{}, err
		}
	}
	if action == "stop" {
		// first: if nexusd or the host dies right after, the cell stays down
		if err := b.setAutostart(ctx, name, false); err != nil {
			return ops.Cell{}, err
		}
		if err := b.stopServices(ctx, name); err != nil { // the container services go down with their cell
			return ops.Cell{}, err
		}
	}
	err = b.do(ctx, http.MethodPut, "/1.0/instances/"+url.PathEscape(name)+"/state",
		map[string]any{"action": action, "timeout": 60, "force": action == "stop"}, nil)
	if err != nil {
		return ops.Cell{}, err
	}
	if action == "start" {
		if err := b.setAutostart(ctx, name, true); err != nil {
			return ops.Cell{}, err
		}
		if err := b.startServices(ctx, name); err != nil {
			return ops.Cell{}, err
		}
	}
	in, err = b.instance(ctx, name)
	return in.cell(), err
}

// CellStart starts an instance.
// The start/stop operations record the operator's intent in boot.autostart, so a reboot keeps exactly that state.
func (b *Backend) CellStart(ctx context.Context, a ops.CellRef) (ops.Cell, error) {
	c, err := b.action(ctx, a.Name, "start")
	if err == nil {
		_ = b.patchConfig(ctx, a.Name, map[string]string{keyAutoOn: "true"})
	}
	return c, err
}

// CellStop stops an instance.
func (b *Backend) CellStop(ctx context.Context, a ops.CellRef) (ops.Cell, error) {
	if err := b.patchConfig(ctx, a.Name, map[string]string{keyAutoOn: "false"}); err != nil {
		return ops.Cell{}, err
	}
	return b.action(ctx, a.Name, "stop")
}

// CellUpdateLimits changes limits; for containers Incus applies them live.
func (b *Backend) CellUpdateLimits(ctx context.Context, a ops.CellUpdateLimitsArgs) (ops.CellLimitsResult, error) {
	in, err := b.instance(ctx, a.Name)
	if err != nil {
		return ops.CellLimitsResult{}, err
	}
	root := map[string]string{}
	for k, v := range in.ExpandedDevices["root"] {
		root[k] = v
	}
	root["size"] = fmt.Sprintf("%dGiB", a.Limits.DiskGB)
	err = b.do(ctx, http.MethodPatch, "/1.0/instances/"+url.PathEscape(a.Name), map[string]any{
		"config":  map[string]string{"limits.cpu": strconv.Itoa(a.Limits.CPU), "limits.memory": fmt.Sprintf("%dMiB", a.Limits.MemoryMB)},
		"devices": map[string]any{"root": root},
	}, nil)
	if err != nil {
		return ops.CellLimitsResult{}, err
	}
	in, err = b.instance(ctx, a.Name)
	return ops.CellLimitsResult{Cell: in.cell(), Restarted: false}, err
}

// CellList lists instances that carry the nexusd isolation marker.
func (b *Backend) CellList(ctx context.Context, _ ops.NoArgs) (ops.CellList, error) {
	var all []instance
	if err := b.do(ctx, http.MethodGet, "/1.0/instances?recursion=2", nil, &all); err != nil {
		return ops.CellList{}, err
	}
	out := ops.CellList{Cells: []ops.Cell{}}
	for _, in := range all {
		if in.Config[keyIsol] != "" && in.Config[keyTemp] == "" {
			out.Cells = append(out.Cells, in.cell())
		}
	}
	sort.Slice(out.Cells, func(i, j int) bool { return out.Cells[i].Name < out.Cells[j].Name })
	return out, nil
}

// SnapshotCreate creates an Incus snapshot; the label is kept in instance
// config. a.Quiesce (N6) is not wired up yet: snapshots are "crash" consistent.
func (b *Backend) SnapshotCreate(ctx context.Context, a ops.SnapshotCreateArgs) (ops.Snapshot, error) {
	if _, err := b.instance(ctx, a.Cell); err != nil {
		return ops.Snapshot{}, err
	}
	rnd := make([]byte, 4)
	if _, err := rand.Read(rnd); err != nil {
		return ops.Snapshot{}, err
	}
	id := "snap-" + hex.EncodeToString(rnd)
	p := "/1.0/instances/" + url.PathEscape(a.Cell)
	if err := b.do(ctx, http.MethodPost, p+"/snapshots", map[string]any{"name": id, "stateful": false}, nil); err != nil {
		return ops.Snapshot{}, err
	}
	if err := b.do(ctx, http.MethodPatch, p, map[string]any{"config": map[string]string{keyLabelPre + id: a.Label}}, nil); err != nil {
		return ops.Snapshot{}, err
	}
	l, err := b.SnapshotList(ctx, ops.SnapshotListArgs{Cell: a.Cell})
	if err != nil {
		return ops.Snapshot{}, err
	}
	for _, s := range l.Snapshots {
		if s.ID == id {
			return s, nil
		}
	}
	return ops.Snapshot{}, ops.Errorf(ops.CodeBackend, "snapshot vanished after creation")
}

// SnapshotList lists snapshots of a cell.
func (b *Backend) SnapshotList(ctx context.Context, a ops.SnapshotListArgs) (ops.SnapshotList, error) {
	in, err := b.instance(ctx, a.Cell)
	if err != nil {
		return ops.SnapshotList{}, err
	}
	var raw []struct {
		Name      string    `json:"name"`
		CreatedAt time.Time `json:"created_at"`
		Size      int64     `json:"size"`
	}
	if err := b.do(ctx, http.MethodGet, "/1.0/instances/"+url.PathEscape(a.Cell)+"/snapshots?recursion=1", nil, &raw); err != nil {
		return ops.SnapshotList{}, err
	}
	out := ops.SnapshotList{Snapshots: []ops.Snapshot{}}
	for _, s := range raw {
		id := path.Base(s.Name)
		snap := ops.Snapshot{
			ID: id, Cell: a.Cell, Label: in.Config[keyLabelPre+id],
			CreatedAt: s.CreatedAt.UTC().Format(time.RFC3339), SizeBytes: s.Size, Consistency: "crash",
		}
		if exp := in.Config[keyProtPre+id]; exp != "" {
			snap.Protected, snap.ExpiresAt = true, &exp
		}
		out.Snapshots = append(out.Snapshots, snap)
	}
	return out, nil
}

// SnapshotProtect takes a snapshot nexusd needs itself (ADR-0017 no. 2) and
// records its expiry in the instance config. Only snapshot.delete with a
// second signature removes it earlier.
func (b *Backend) SnapshotProtect(ctx context.Context, a ops.ProtectArgs) (ops.Snapshot, error) {
	s, err := b.SnapshotCreate(ctx, ops.SnapshotCreateArgs{Cell: a.Cell, Label: ops.ProtectedLabel(a.Reason)})
	if err != nil {
		return ops.Snapshot{}, err
	}
	exp := time.Now().Add(ops.ProtectedGrace).UTC().Format(time.RFC3339)
	if err := b.patchConfig(ctx, a.Cell, map[string]string{keyProtPre + s.ID: exp}); err != nil {
		// an unmarked snapshot would be an ordinary one: do not leave it half-protected
		b.do(ctx, http.MethodDelete, "/1.0/instances/"+url.PathEscape(a.Cell)+"/snapshots/"+url.PathEscape(s.ID), nil, nil)
		return ops.Snapshot{}, err
	}
	s.Protected, s.ExpiresAt = true, &exp
	return s, nil
}

// SnapshotExpire deletes protected snapshots whose expiry has passed, in
// every cell (also those pending deletion).
func (b *Backend) SnapshotExpire(ctx context.Context, now time.Time) ([]ops.Snapshot, error) {
	all, err := b.instances(ctx)
	if err != nil {
		return nil, err
	}
	var gone []ops.Snapshot
	for _, in := range all {
		if in.Config[keyIsol] == "" && in.Config[keyRole] == "" {
			continue
		}
		for k, v := range in.Config {
			id, ok := strings.CutPrefix(k, keyProtPre)
			if !ok || v == "" {
				continue
			}
			exp, perr := time.Parse(time.RFC3339, v)
			if perr != nil || now.Before(exp) {
				continue // an unreadable expiry never deletes anything
			}
			p := "/1.0/instances/" + url.PathEscape(in.Name)
			if err := b.do(ctx, http.MethodDelete, p+"/snapshots/"+url.PathEscape(id), nil, nil); err != nil {
				return gone, err
			}
			if err := b.patchConfig(ctx, in.Name, map[string]string{keyProtPre + id: "", keyLabelPre + id: ""}); err != nil {
				return gone, err
			}
			gone = append(gone, ops.Snapshot{ID: id, Cell: in.Name, Label: in.Config[keyLabelPre+id], Protected: true, ExpiresAt: &v})
		}
	}
	sort.Slice(gone, func(i, j int) bool { return gone[i].Cell+gone[i].ID < gone[j].Cell+gone[j].ID })
	return gone, b.sweepVolumes(ctx, now) // volumes of purged services whose grace has passed
}

// SnapshotRestore takes a pre-restore snapshot first, then restores.
func (b *Backend) SnapshotRestore(ctx context.Context, a ops.SnapshotRef) (ops.RestoreResult, error) {
	if err := b.checkSnapshot(ctx, a); err != nil {
		return ops.RestoreResult{}, err
	}
	// a restore rolls back the instance configuration with the service records (user.opennexus.svc.*) while the service instances
	// and volumes live on: records and instances would no longer match. Refused like export and clone (BC-07).
	cell, err := b.instance(ctx, a.Cell)
	if err != nil {
		return ops.RestoreResult{}, err
	}
	if err := b.refuseWithServices(cell, "snapshot.restore"); err != nil {
		return ops.RestoreResult{}, err
	}
	if owned, err := b.ownedServices(ctx, a.Cell); err != nil {
		return ops.RestoreResult{}, err
	} else if len(owned) > 0 {
		return ops.RestoreResult{}, ops.Errorf(ops.CodeOpInvalid, "cell '%s' has container services: snapshot.restore does not include them or their volumes and is refused", a.Cell)
	}
	// nexusd's own protected snapshot of the current state: the restore destroys it
	pre, err := b.SnapshotProtect(ctx, ops.ProtectArgs{Cell: a.Cell, Reason: "snapshot.restore"})
	if err != nil {
		return ops.RestoreResult{}, err
	}
	err = b.do(ctx, http.MethodPut, "/1.0/instances/"+url.PathEscape(a.Cell), map[string]any{"restore": a.ID}, nil)
	return ops.RestoreResult{PreRestoreSnapshotID: pre.ID}, err
}

// SnapshotDiff estimates what a restore would lose (N2). Incus offers no file
// diff against a snapshot over the REST API, so the files below /srv/project
// that were modified after the snapshot was taken are counted as changed;
// new and removed files and database rows are unknown (0 / nil).
func (b *Backend) SnapshotDiff(ctx context.Context, a ops.SnapshotRef) (ops.SnapshotDiffResult, error) {
	in, err := b.instance(ctx, a.Cell)
	if err != nil {
		return ops.SnapshotDiffResult{}, err
	}
	l, err := b.SnapshotList(ctx, ops.SnapshotListArgs{Cell: a.Cell})
	if err != nil {
		return ops.SnapshotDiffResult{}, err
	}
	var snap *ops.Snapshot
	for i := range l.Snapshots {
		if l.Snapshots[i].ID == a.ID {
			snap = &l.Snapshots[i]
		}
	}
	if snap == nil {
		return ops.SnapshotDiffResult{}, ops.Errorf(ops.CodeSnapshotNotFound, "snapshot '%s' not found in cell '%s'", a.ID, a.Cell)
	}
	res := ops.SnapshotDiffResult{Since: snap.CreatedAt, Databases: []ops.DatabaseDiff{}}
	if in.Status == "Running" {
		if r, err := b.exec(ctx, a.Cell, []string{"/usr/bin/find", "/srv/project", "-xdev", "-type", "f", "-newermt", snap.CreatedAt, "-printf", ".\\n"}, execOpts{}); err == nil && r.Code == 0 {
			res.ChangedFiles = strings.Count(string(r.Stdout), "\n")
		}
	}
	var names []string
	for k, raw := range in.Config {
		var m dbMeta
		if strings.HasPrefix(k, keySvcPre) && json.Unmarshal([]byte(raw), &m) == nil && m.Kind == "database" {
			names = append(names, strings.TrimPrefix(k, keySvcPre))
		}
	}
	sort.Strings(names)
	for _, n := range names {
		res.Databases = append(res.Databases, ops.DatabaseDiff{Service: n})
	}
	return res, nil
}

// SnapshotDelete deletes a snapshot.
func (b *Backend) SnapshotDelete(ctx context.Context, a ops.SnapshotRef) (ops.Empty, error) {
	if err := b.checkSnapshot(ctx, a); err != nil {
		return ops.Empty{}, err
	}
	return ops.Empty{}, b.do(ctx, http.MethodDelete, "/1.0/instances/"+url.PathEscape(a.Cell)+"/snapshots/"+url.PathEscape(a.ID), nil, nil)
}

func (b *Backend) checkSnapshot(ctx context.Context, a ops.SnapshotRef) error {
	l, err := b.SnapshotList(ctx, ops.SnapshotListArgs{Cell: a.Cell})
	if err != nil {
		return err
	}
	for _, s := range l.Snapshots {
		if s.ID == a.ID {
			return nil
		}
	}
	return ops.Errorf(ops.CodeSnapshotNotFound, "snapshot '%s' not found in cell '%s'", a.ID, a.Cell)
}

// NodeInfo reports the node identity from NodeDir (set by main) and host data.
func (b *Backend) NodeInfo(context.Context, ops.NoArgs) (ops.NodeInfo, error) {
	mode := b.Mode
	if mode == "" {
		mode = "standalone"
	}
	info, err := node.Info(b.NodeDir, mode)
	if err != nil {
		return info, err
	}
	info.Backend = "incus"
	return info, nil
}

// CellPurge deletes the instance for good (the api layer checked the second
// signature and the rate limit; the grace period is checked here). UNTESTED.
func (b *Backend) CellPurge(ctx context.Context, a ops.CellRef) (ops.Empty, error) {
	in, err := b.instance(ctx, a.Name)
	if err != nil {
		return ops.Empty{}, err
	}
	after := in.Config[keyPurge]
	if after == "" {
		return ops.Empty{}, ops.Errorf(ops.CodeCellNotPending, "cell '%s' is not pending deletion", a.Name)
	}
	if t, err := time.Parse(time.RFC3339, after); err != nil || (time.Now().Before(t) && !ops.GraceWaived(ctx)) {
		return ops.Empty{}, ops.Errorf(ops.CodeGracePeriodActive, "purge allowed after %s", after)
	}
	if err := b.dropCellPorts(ctx, a.Name); err != nil { // published service ports first: the address may be reused
		return ops.Empty{}, err
	}
	if err := b.purgeServices(ctx, a.Name); err != nil { // routes, instances and volumes of the container services, before the address is free
		return ops.Empty{}, err
	}
	if err := b.releaseIP(in.Config[keyIP]); err != nil { // the address of a cell rests as well (BC-26e)
		return ops.Empty{}, err
	}
	if err := b.do(ctx, http.MethodDelete, "/1.0/instances/"+url.PathEscape(a.Name), nil, nil); err != nil {
		return ops.Empty{}, err
	}
	return ops.Empty{}, b.applyNft(ctx) // the address leaves the firewall table
}

// CellUndelete clears the deletion mark (UNTESTED).
func (b *Backend) CellUndelete(ctx context.Context, a ops.CellRef) (ops.Cell, error) {
	in, err := b.instance(ctx, a.Name)
	if err != nil {
		return ops.Cell{}, err
	}
	if in.Config[keyPurge] == "" {
		return ops.Cell{}, ops.Errorf(ops.CodeCellNotPending, "cell '%s' is not pending deletion", a.Name)
	}
	// back to the state it has: a running cell autostarts again, a stopped one
	// stays down until cell.start
	err = b.patchConfig(ctx, a.Name, map[string]string{keyPurge: "", "boot.autostart": strconv.FormatBool(in.Status == "Running")})
	if err != nil {
		return ops.Cell{}, err
	}
	in, err = b.instance(ctx, a.Name)
	return in.cell(), err
}
