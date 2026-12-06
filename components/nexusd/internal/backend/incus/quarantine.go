package incus

import (
	"context"
	"encoding/json"
	"fmt"
	"net/http"
	"net/netip"
	"net/url"
	"os"
	"path/filepath"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/hostexec"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Incident response (B-22): cell.quarantine, cell.release (without a
// replacement) and node.baseline for the incus backend. Derived from the
// documentation of Incus and nftables, not measured; the first run on the VM
// (T-20) is the acceptance.
//
// A quarantined cell
//   - gets no packet in or out: the nexusd table drops its address in both
//     directions before the "established" accept (the edge gets a 502 for its
//     routes, the maintenance page for routes is not done yet);
//   - is frozen (Incus "freeze"): its processes stop, memory stays;
//   - never autostarts;
//   - has a filesystem snapshot that only snapshot.delete with a second
//     signature removes (the expiry lies at the end of time);
//   - refuses start/stop/delete and every operation inside it
//     (cell.quarantined, 409).
//
// Not done: a memory dump (evidence.memory: needs CRIU; refused before
// anything changes), the hand-over of routes to a replacement cell
// (release with replacement), the maintenance page for the routes.

// quarantineMark is stored in the instance config while a cell is quarantined.
type quarantineMark struct {
	SnapshotID string `json:"snapshotId"`
	At         string `json:"at"`
	Prev       string `json:"prev"` // running | stopped
}

const evidenceNeverExpires = "9999-12-31T00:00:00Z"

func (i instance) quarantine() (quarantineMark, bool) {
	var m quarantineMark
	if i.Config[keyQuar] == "" || json.Unmarshal([]byte(i.Config[keyQuar]), &m) != nil {
		return m, false
	}
	return m, true
}

func (b *Backend) stateAction(ctx context.Context, name, action string) error {
	return b.do(ctx, http.MethodPut, "/1.0/instances/"+url.PathEscape(name)+"/state",
		map[string]any{"action": action, "timeout": 60}, nil)
}

// CellQuarantine cuts the network of the cell, freezes it and takes the
// evidence snapshot. Idempotent: a second call finishes what the first did
// not and returns the same result.
func (b *Backend) CellQuarantine(ctx context.Context, a ops.CellQuarantineArgs) (ops.QuarantineResult, error) {
	in, err := b.instance(ctx, a.Name)
	if err != nil {
		return ops.QuarantineResult{}, err
	}
	if in.Config[keyPurge] != "" {
		return ops.QuarantineResult{}, ops.Errorf(ops.CodeCellPendingDeletion, "cell '%s' is pending deletion", a.Name)
	}
	if a.Evidence.Memory {
		return ops.QuarantineResult{}, ops.Errorf(ops.CodeBackend, "memory evidence is not supported by the incus backend: quarantine without it")
	}
	mark, already := in.quarantine()
	if !already {
		prev := "stopped"
		if in.Status == "Running" || in.Status == "Frozen" {
			prev = "running"
		}
		mark = quarantineMark{At: time.Now().UTC().Format(time.RFC3339), Prev: prev}
		// the mark first: from here on the cell is a quarantined cell, whatever fails later
		if err := b.patchConfig(ctx, a.Name, map[string]string{keyQuar: mustJSON(mark), "boot.autostart": "false"}); err != nil {
			return ops.QuarantineResult{}, err
		}
	}
	if in.Config[keyIP] != "" {
		if err := b.applyNft(ctx); err != nil { // the cut
			return ops.QuarantineResult{}, err
		}
	}
	if in.Status == "Running" {
		if err := b.stateAction(ctx, a.Name, "freeze"); err != nil {
			return ops.QuarantineResult{}, err
		}
	}
	if err := b.quarantineServices(ctx, a.Name, mark.At); err != nil { // the services of the cell: frozen, evidence snapshots, no autostart
		return ops.QuarantineResult{}, err
	}
	if mark.SnapshotID == "" {
		snap, err := b.SnapshotCreate(ctx, ops.SnapshotCreateArgs{Cell: a.Name, Label: "quarantine-evidence"})
		if err != nil {
			return ops.QuarantineResult{}, err
		}
		mark.SnapshotID = snap.ID
		if err := b.patchConfig(ctx, a.Name, map[string]string{keyProtPre + snap.ID: evidenceNeverExpires, keyQuar: mustJSON(mark)}); err != nil {
			return ops.QuarantineResult{}, err
		}
	}
	return ops.QuarantineResult{SnapshotID: mark.SnapshotID, QuarantinedAt: mark.At}, nil
}

// CellRelease lifts the quarantine (false alarm): the network is restored,
// the cell thaws if it ran before. The evidence snapshot stays. A
// replacement cell (route hand-over) is not implemented.
func (b *Backend) CellRelease(ctx context.Context, a ops.CellReleaseArgs) (ops.ReleaseResult, error) {
	in, err := b.instance(ctx, a.Name)
	if err != nil {
		return ops.ReleaseResult{}, err
	}
	mark, ok := in.quarantine()
	if !ok {
		return ops.ReleaseResult{}, ops.Errorf(ops.CodeCellNotQuarantined, "cell '%s' is not quarantined", a.Name)
	}
	if a.Replacement != "" {
		return ops.ReleaseResult{}, notImplemented("cell.release with a replacement cell")
	}
	if err := b.patchConfig(ctx, a.Name, map[string]string{keyQuar: ""}); err != nil {
		return ops.ReleaseResult{}, err
	}
	if in.Config[keyIP] != "" {
		if err := b.applyNft(ctx); err != nil {
			return ops.ReleaseResult{}, err
		}
	}
	if err := b.releaseServices(ctx, a.Name); err != nil {
		return ops.ReleaseResult{}, err
	}
	if in.Status == "Frozen" {
		if mark.Prev == "running" {
			if err := b.stateAction(ctx, a.Name, "unfreeze"); err != nil {
				return ops.ReleaseResult{}, err
			}
			_ = b.setAutostart(ctx, a.Name, true)
		} else if err := b.do(ctx, http.MethodPut, "/1.0/instances/"+url.PathEscape(a.Name)+"/state",
			map[string]any{"action": "stop", "timeout": 60, "force": true}, nil); err != nil {
			return ops.ReleaseResult{}, err
		}
	}
	in, err = b.instance(ctx, a.Name)
	return ops.ReleaseResult{Cell: in.cell()}, err
}

// Baseline check ids implemented here (a subset of the contract list plus
// dev.no_redeploy, B-25).
const (
	checkEgress     = "egress.default_deny"
	checkManagement = "management.isolated"
	checkPorts      = "ports.expected"
	checkImage      = "image.verified"
	checkDev        = "dev.no_redeploy"
	checkModules    = "kernel.modules_blocked"
)

// modprobeBlockFile is what host-setup.sh writes (BC-30): install <module> /bin/false for rare socket families and protocols.
const modprobeBlockFile = "/etc/modprobe.d/opennexus-blocklist.conf"

// blockedModulesAlways are the modules that host-setup.sh blocks on every host (the vsock group is left out: it stays allowed on
// a host that uses vsock itself). The baseline needs every one of these lines.
var blockedModulesAlways = []string{"af_alg", "algif_hash", "rds", "tipc", "sctp", "dccp", "l2tp_core", "x25", "ax25", "appletalk", "llc2", "can", "atm", "kcm", "smc", "rxrpc", "bluetooth"}

// devRedeploySudoers is the sudoers file host-setup.sh --dev-redeploy writes.
const devRedeploySudoers = "/etc/sudoers.d/opennexus-dev-redeploy"

// NodeBaseline checks what can be checked from here. All checks are derived
// from files, /proc and `nft list`: nothing here changes the host.
func (b *Backend) NodeBaseline(ctx context.Context, _ ops.NoArgs) (ops.BaselineResult, error) {
	res := ops.BaselineResult{OK: true, CheckedAt: time.Now().UTC().Format(time.RFC3339), Checks: []ops.BaselineCheck{}}
	add := func(id string, err error, detail string) {
		c := ops.BaselineCheck{ID: id, OK: err == nil, Detail: detail}
		if err != nil {
			c.Detail, res.OK = err.Error(), false
		}
		res.Checks = append(res.Checks, c)
	}
	add(checkEgress, b.checkEgressDefaultDeny(ctx), "every cell is dropped by default, the bridge has a final drop")
	add(checkManagement, b.checkManagementIsolated(ctx), "nexusd listens on a socket or loopback only; the host table drops incoming by default")
	if unexpected, err := b.unexpectedPorts(); err != nil {
		add(checkPorts, err, "")
	} else if len(unexpected) > 0 {
		add(checkPorts, fmt.Errorf("unexpected listening ports: %s", strings.Join(unexpected, ", ")), "")
	} else {
		add(checkPorts, nil, "only declared ports listen on non-loopback addresses")
	}
	add(checkImage, b.checkImageVerified(), "the base image matches the expected fingerprint")
	if _, err := os.Stat(b.devSudoers()); err == nil {
		add(checkDev, fmt.Errorf("%s exists: --dev-redeploy is active (root for the control plane user)", b.devSudoers()), "")
	} else {
		add(checkDev, nil, "no passwordless redeploy")
	}
	add(checkModules, b.checkModulesBlocked(), "rare socket families and protocols cannot be loaded (modprobe.d install /bin/false)")
	return res, nil
}

// checkModulesBlocked reads the modprobe.d file of host-setup.sh (BC-30): every module of blockedModulesAlways must have its
// "install <module> /bin/false" line. It does not look at what is loaded now (a module loaded before the file stays until reboot).
func (b *Backend) checkModulesBlocked() error {
	path := b.ModprobeBlockPath
	if path == "" {
		path = modprobeBlockFile
	}
	data, err := os.ReadFile(path)
	if err != nil {
		return fmt.Errorf("%s cannot be read: rerun scripts/host-setup.sh (BC-30)", path)
	}
	have := map[string]bool{}
	for _, l := range strings.Split(string(data), "\n") {
		have[strings.Join(strings.Fields(l), " ")] = true
	}
	var missing []string
	for _, m := range blockedModulesAlways {
		if !have["install "+m+" /bin/false"] {
			missing = append(missing, m)
		}
	}
	if len(missing) > 0 {
		return fmt.Errorf("modules not blocked in %s: %s", path, strings.Join(missing, ", "))
	}
	return nil
}

func (b *Backend) devSudoers() string {
	if b.DevSudoersPath != "" {
		return b.DevSudoersPath
	}
	return devRedeploySudoers
}

func (b *Backend) checkEgressDefaultDeny(ctx context.Context) error {
	out, err := b.Exec.Run(ctx, hostexec.Nft, []string{"list", "table", "inet", "opennexus"}, nil)
	if err != nil {
		return fmt.Errorf("the table inet opennexus cannot be read: %v", err)
	}
	live := string(out)
	if !strings.Contains(live, fmt.Sprintf("iifname %q drop", b.Network)) {
		return fmt.Errorf("no final drop for traffic from %s", b.Network)
	}
	all, err := b.instances(ctx)
	if err != nil {
		return err
	}
	var missing []string
	for _, in := range all {
		ip := in.Config[keyIP]
		if ip != "" && !strings.Contains(live, "ip saddr "+ip+" drop") {
			missing = append(missing, in.Name)
		}
	}
	if len(missing) > 0 {
		sort.Strings(missing)
		return fmt.Errorf("no default drop for: %s", strings.Join(missing, ", "))
	}
	return nil
}

func (b *Backend) checkManagementIsolated(ctx context.Context) error {
	for _, l := range b.Listen {
		if strings.HasPrefix(l, "unix:") {
			continue
		}
		host, _, err := splitHostPort(l)
		if err != nil {
			return fmt.Errorf("listener %q unreadable", l)
		}
		if ip, err := netip.ParseAddr(host); err == nil && ip.IsLoopback() {
			continue
		}
		if b.Mode == "worker" { // reachable over the WireGuard address the control plane assigned
			continue
		}
		return fmt.Errorf("nexusd listens on %s: management must be a unix socket or loopback", l)
	}
	out, err := b.Exec.Run(ctx, hostexec.Nft, []string{"list", "ruleset"}, nil)
	if err != nil {
		return fmt.Errorf("the host ruleset cannot be read: %v", err)
	}
	rs := string(out)
	i := strings.Index(rs, "table inet opennexus_host")
	if i < 0 || !strings.Contains(rs[i:], "policy drop") {
		return fmt.Errorf("the host firewall (table inet opennexus_host, policy drop) is not loaded")
	}
	return nil
}

func splitHostPort(l string) (string, string, error) {
	i := strings.LastIndexByte(l, ':')
	if i < 0 {
		return "", "", fmt.Errorf("no port")
	}
	return strings.Trim(l[:i], "[]"), l[i+1:], nil
}

// unexpectedPorts lists TCP ports that listen on a non-loopback address and
// are neither SSH, DNS nor in ExpectedPorts.
func (b *Backend) unexpectedPorts() ([]string, error) {
	dir := b.ProcNetDir
	if dir == "" {
		dir = "/proc/net"
	}
	allowed := map[int]bool{22: true, 53: true}
	for _, p := range b.ExpectedPorts {
		allowed[p] = true
	}
	seen := map[int]bool{}
	read := false
	for _, f := range []string{"tcp", "tcp6"} {
		data, err := os.ReadFile(filepath.Join(dir, f))
		if err != nil {
			continue
		}
		read = true
		for _, line := range strings.Split(string(data), "\n")[1:] {
			fields := strings.Fields(line)
			if len(fields) < 4 || fields[3] != "0A" { // 0A = LISTEN
				continue
			}
			addr, port, ok := strings.Cut(fields[1], ":")
			if !ok || isLoopbackHex(addr) {
				continue
			}
			p, err := strconv.ParseInt(port, 16, 32)
			if err == nil && !allowed[int(p)] {
				seen[int(p)] = true
			}
		}
	}
	if !read {
		return nil, fmt.Errorf("%s/tcp is not readable", dir)
	}
	out := make([]string, 0, len(seen))
	for p := range seen {
		out = append(out, strconv.Itoa(p))
	}
	sort.Strings(out)
	return out, nil
}

// isLoopbackHex: /proc/net/tcp prints 127.0.0.1 as 0100007F (little-endian
// words) and ::1 as 00000000000000000000000001000000; the stub resolver on
// 127.0.0.0/8 is loopback too.
func isLoopbackHex(a string) bool {
	switch len(a) {
	case 8:
		return strings.HasSuffix(a, "7F")
	case 32:
		return a == "00000000000000000000000001000000" || strings.HasPrefix(a, "0000000000000000FFFF0000") && strings.HasSuffix(a, "7F")
	}
	return false
}

func (b *Backend) checkImageVerified() error {
	pin, ok := b.readPins()["container"]
	if !ok {
		return fmt.Errorf("no base image pinned yet")
	}
	if b.ImageFingerprint == "" {
		return fmt.Errorf("the base image %s was pinned on first use; no expected fingerprint is configured (--image-fingerprint)", pin.Fingerprint)
	}
	if pin.Fingerprint != b.ImageFingerprint {
		return fmt.Errorf("the pinned image %s differs from the expected fingerprint", pin.Fingerprint)
	}
	return nil
}
