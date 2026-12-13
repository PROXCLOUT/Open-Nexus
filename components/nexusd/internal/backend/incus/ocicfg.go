package incus

import (
	"crypto/rand"
	"fmt"
	"regexp"
	"sort"
	"strconv"
	"strings"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Container services (runtime: image, ADR-0028, contracts/nexusd-ops.md "Container-Dienste").
//
// The reduction values below were measured one by one on a real host (Incus 7.0.2 LTS from Zabbly, first reference image, ADR-0028 "Reduktionsprobe", variants V2, V4, V5);
// the capability bound, the seccomp profile and the user-namespace limit take effect and the reference image runs. The combination as nexusd sets it (V8 = V7 plus lxc.no_new_privs) was measured on 2026-12-13. Everything else
// here follows the Incus documentation and is checked against the mock.
//
// The instance of a service is built ONLY from the allowlists of this file (serviceConfig, serviceDevice). Nothing a caller
// sends becomes a config key or a device: env becomes environment.<NAME> (name regex), volumes become disk devices whose source
// is a custom volume made by nexusd, the rest are numbers. checkServiceInstance runs on the finished body before it is sent.

const (
	keyParent  = "user.opennexus.parent"   // cell the service belongs to (checked on EVERY operation)
	keyService = "user.opennexus.service"  // service name inside that cell
	keyKind    = "user.opennexus.kind"     // kindService | kindVolume
	keyDigest  = "user.opennexus.digest"   // image digest the instance was created from
	keyImage   = "user.opennexus.image"    // registry/repo the instance was created from (BC-04: with keyDigest the key of the approved-images list)
	keyStarts  = "user.opennexus.starts"   // JSON list of recent start times (restart-loop cap)
	keyEvid    = "user.opennexus.evidence" // JSON: snapshots of the quarantine
	keyAutoSn  = "user.opennexus.autosnap" // JSON: the last snapshot taken when the cell stopped
	keyPrev    = "user.opennexus.prev"     // running | stopped: state before the cell stopped or was quarantined
	keyWant    = "user.opennexus.want"     // "true": the service should run (BC-22: set by nexusd; boot.autostart of a service stays false, nexusd starts it after its checks)
	keyNonRoot = "user.opennexus.nonroot"  // "true": runAsNonRoot was asked for, oci.uid must stay a number above 0
	keyVName   = "user.opennexus.vname"    // logical volume name (volumes only)
	keyVPurge  = "user.opennexus.purge_after"

	kindService = "service"
	kindVolume  = "volume"

	// Incus API extension that means "OCI containers". Detected by extension, never by version number. Incus 7.0.2 has no digest
	// extension, yet launching remote:repo@sha256:... works (measured on Incus 7.0.2): the digest is verified after the pull
	// from the id Incus stores (verifyPulledDigest), not announced by an extension.
	extOCI = "instance_oci"
)

// Reduction of the container (ADR-0028 1.2), measured on Incus 7.0.2. The caller cannot change any of it.
//
// Incus has no dedicated keys for a capability bound, a seccomp profile with argument rules or user.max_user_namespaces; they are
// raw.lxc, raw.seccomp and linux.sysctl.*, key families the contract forbids for callers. They are set here by nexusd with these
// three fixed values only (checkServiceInstance and checkDrift accept exactly these values), never from input.
var (
	// the capabilities that stay (the Docker default set without mknod and net_raw): lxc.cap.keep is an allowlist, a capability a
	// newer kernel adds stays out by itself. Measured: CapBnd 0xa00405fb, the reference image runs
	ociKeptCaps = []string{"audit_write", "chown", "dac_override", "fowner", "fsetid", "kill", "net_bind_service", "setfcap", "setgid",
		"setpcap", "setuid", "sys_chroot"}
	// seccomp deny list, syscall names (BC-05): kernel modules and image loading, mounts and namespaces, tracing and cross-process
	// memory, clock, keyrings, BPF and perf, io_uring (the largest source of kernel LPE), handles and quota, accounting,
	// personality, NUMA policy, obsolete calls, reboot. It contains the denials Incus itself writes into its default profile
	// (kexec_load, open_by_handle_at, init_module, finit_module, delete_module): raw.seccomp replaces that profile. Every entry is
	// written with an EXPLICIT action (errno 1, EPERM): an entry without an action means "kill the thread" in the syntax of LXC
	ociSyscallsDeny = []string{"_sysctl", "acct", "add_key", "bpf", "clock_adjtime", "clock_settime", "create_module", "delete_module",
		"finit_module", "fsconfig", "fsmount", "fsopen", "fspick", "get_kernel_syms", "init_module", "io_uring_enter", "io_uring_register",
		"io_uring_setup", "ioperm", "iopl", "kcmp", "kexec_file_load", "kexec_load", "keyctl", "lookup_dcookie", "mbind", "migrate_pages",
		"mount", "mount_setattr", "move_mount", "move_pages", "name_to_handle_at", "nfsservctl", "open_by_handle_at", "open_tree",
		"perf_event_open", "personality", "pidfd_getfd", "pivot_root", "process_madvise", "process_vm_readv", "process_vm_writev", "ptrace",
		"query_module", "quotactl", "quotactl_fd", "reboot", "request_key", "set_mempolicy", "set_mempolicy_home_node", "setns", "settimeofday", "swapoff", "swapon",
		"sysfs", "syslog", "umount2", "unshare", "uselib", "userfaultfd", "ustat", "vhangup"}
	// clone with a namespace flag in argument 0 (x86-64/arm64 order: flags first); one rule per flag, the rules are OR-ed. The
	// flags: NEWNS, NEWCGROUP, NEWUTS, NEWIPC, NEWUSER, NEWPID, NEWNET
	ociCloneNSFlags = []uint64{0x00020000, 0x02000000, 0x04000000, 0x08000000, 0x10000000, 0x20000000, 0x40000000}
	// socket families, ALLOWLIST form (BC-33). Kept: AF_UNIX (1), AF_INET (2), AF_INET6 (10), AF_NETLINK (16) and AF_UNSPEC (0, which
	// the kernel rejects itself). Everything else answers EAFNOSUPPORT: the low numbers that are not kept are listed one by one
	// (3-9, 11-15), and every number from ociSocketDenyFrom up is denied with ONE rule (>=), so a family the kernel adds later is
	// closed from the start. AF_PACKET (17) is denied on purpose: it needs CAP_NET_RAW, which is not kept. Protocols inside
	// AF_INET/AF_INET6 (SCTP, DCCP, L2TP) are not covered by a family rule: that is the job of the module block of host-setup.sh.
	// Family numbers are the x86-64 ones; on arm64 the numbers of the generic Linux socket families are the same.
	ociDeniedLowFamilies = []int{3, 4, 5, 6, 7, 8, 9, 11, 12, 13, 14, 15}
	ociSocketDenyFrom    = 17
	// protocols inside the kept families that are BUILT INTO the kernel, so the module block cannot reach them (BC-42): IPPROTO_MPTCP
	// (262, CONFIG_MPTCP=y on Debian 13, no capability needed). socket(AF_INET|AF_INET6, SOCK_STREAM, 262) answers EPROTONOSUPPORT (93),
	// what a kernel without MPTCP answers, so programs fall back to TCP. Compared on argument 2, masked to the 32 bits of the int.
	// Same limit as the family rules (BC-30): x86-64 (and arm64) only, i386 socket(2)/socketcall cannot be filtered by raw.seccomp.
	ociDeniedProtocols = []int{262}
)

// ociSeccompRules are the rule lines of the profile in the syntax of the LXC seccomp profile (version 2, list "denylist"):
// "<syscall> <action> [<arg index>,<value>,<op>,<mask>]", all under the section "[all]" (BC-21: every ABI the host runs).
// Limit (BC-30, BC-33, BC-36), root cause confirmed in the sources (liblxc seccomp.c do_resolve_add_rule + libseccomp 2.6.0):
// for a compat ABI liblxc resolves the name with seccomp_syscall_resolve_name_arch(); on x86 libseccomp answers a negative pseudo
// number for "socket" (-101, multiplexed by socketcall), so liblxc skips the rule ("not supported on compat arch", DEBUG level).
// "socketcall" is not a name on the x86-64 host arch and is skipped as well; liblxc takes names only and applies an arch section
// like "[x86]" to every context, so no raw.seccomp form can reach i386 socket(2) (direct 359) or socketcall. The arguments of
// socketcall are a pointer; a family filter there is impossible in any case. 32-bit programs stay allowed; the socket families
// they could open are closed on the host by the module block of scripts/host-setup.sh (modprobe.d, install <module> /bin/false).
// clone3 cannot be filtered by flags (they are in a struct): it answers ENOSYS, glibc then falls back to clone, which is filtered
// above. Names the installed libseccomp does not know are skipped by liblxc with a warning (BC-35: open_tree_attr of kernel 6.15
// is not resolvable with libseccomp 2.6.0 and therefore missing; set_mempolicy_home_node is). Measured on Incus 7.0.2: unshare -U/-m and mount fail, the reference image runs. security.syscalls.deny cannot be used: Incus accepts
// only plain names there and with its deny action the OCI init dies.
func ociSeccompRules() []string {
	var out []string
	for _, n := range ociSyscallsDeny {
		out = append(out, n+" errno 1")
	}
	out = append(out, "clone3 errno 38")
	for _, f := range ociCloneNSFlags {
		out = append(out, fmt.Sprintf("clone errno 1 [0,%d,SCMP_CMP_MASKED_EQ,%d]", f, f))
	}
	// the kernel reads the family as an int (the low 32 bits of the register): the single numbers are compared MASKED to 32 bits so
	// that a value with junk in the upper half cannot slip past; the ">=" rule compares the whole register and only errs on the
	// strict side (a value with upper bits set is above any family number)
	for _, fam := range ociDeniedLowFamilies {
		out = append(out, fmt.Sprintf("socket errno 97 [0,%d,SCMP_CMP_MASKED_EQ,4294967295]", fam))
	}
	out = append(out, fmt.Sprintf("socket errno 97 [0,%d,SCMP_CMP_GE]", ociSocketDenyFrom))
	for _, proto := range ociDeniedProtocols {
		out = append(out, fmt.Sprintf("socket errno 93 [2,%d,SCMP_CMP_MASKED_EQ,4294967295]", proto))
	}
	sort.Strings(out)
	return out
}

// ociIncusDefaultLine is the one default line of Incus that is not a syscall denial of the list above.
const ociIncusDefaultLine = "reject_force_umount  # Incus-Standard"

// ociRawSeccomp is the value of raw.seccomp: header, "[all]", the rules, the Incus default line (as in variant V7 of the probe).
func ociRawSeccomp() string {
	return "2\ndenylist\n[all]\n" + strings.Join(ociSeccompRules(), "\n") + "\n" + ociIncusDefaultLine + "\n"
}

const ociMaxUserNamespaces = "0"

// ociRawLXC is the value of raw.lxc: the capability allowlist and NoNewPrivs. Without lxc.no_new_privs a setuid-root binary in an
// image lets uid 1000 become container root (euid 0); with it euid stays 1000 (measured on Incus 7.0.2, 2026-12-13,
// docs/security/messungen/2026-12-13-feindliche-images-lauf3.txt and ...-reduktionsprobe-lauf8-nnp.txt: postgres:16 with gosu, redis:7,
// an s6-overlay image and busybox still run). The key is set at container start and is inherited by every process, exec included.
func ociRawLXC() string {
	return "lxc.cap.keep = " + strings.Join(ociKeptCaps, " ") + "\nlxc.no_new_privs = 1"
}

// Restart-loop cap (ADR-0028 1.1): nexusd refuses a start when the service was started maxStarts times within startWindow
// seconds. Incus itself never restarts a stopped service (no autorestart key is set), so a crash loop can only be driven by
// callers, and this is the limit for them. PROVISIONAL.
const (
	maxStarts   = 5
	startWindow = 600
)

// serviceConfigFixed lists the config keys with ONE permitted value.
var serviceConfigFixed = map[string]func() string{
	"boot.autostart":                        func() string { return "false" }, // BC-22: Incus never starts a service by itself, nexusd does after its checks
	"security.idmap.isolated":               func() string { return "true" },
	"security.privileged":                   func() string { return "false" },
	"security.nesting":                      func() string { return "false" },
	"security.guestapi":                     func() string { return "false" },
	"limits.memory.enforce":                 func() string { return "hard" },
	"limits.memory.swap":                    func() string { return "false" },
	"limits.disk.priority":                  func() string { return ioPriority },
	"limits.processes":                      func() string { return strconv.Itoa(maxProcesses) },
	"raw.lxc":                               ociRawLXC,
	"raw.seccomp":                           ociRawSeccomp,
	"linux.sysctl.user.max_user_namespaces": func() string { return ociMaxUserNamespaces },
}

const ulidChars = `[0-9a-hjkmnp-tv-z]{26}`

// serviceConfigShape lists the keys whose value varies; the value must have the shape.
var serviceConfigShape = map[string]*regexp.Regexp{
	"limits.cpu":    regexp.MustCompile(`^[0-9]{1,2}$`),
	"limits.memory": regexp.MustCompile(`^[0-9]{2,6}MiB$`),
	keyParent:       regexp.MustCompile(`^c-` + ulidChars + `$`),
	keyService:      regexp.MustCompile(`^s-` + ulidChars + `$`),
	keyKind:         regexp.MustCompile(`^(service|build)$`), // build: the throw-away instance of a fetch or build (stackjob.go)
	keyIP:           regexp.MustCompile(`^[0-9]{1,3}(\.[0-9]{1,3}){3}$`),
	keyDigest:       regexp.MustCompile(`^sha256:[0-9a-f]{64}$`),
	keyImage:        regexp.MustCompile(`^[a-z0-9][a-z0-9._/-]{0,250}$`),
	keyStarts:       regexp.MustCompile(`^[\[\]0-9,]{0,512}$`),
	keyPrev:         regexp.MustCompile(`^(running|stopped|)$`),
	keyWant:         regexp.MustCompile(`^(true|false|)$`),
	keyNonRoot:      regexp.MustCompile(`^true$`),
	// instances of a stack (ADR-0030, stacknet.go): every value is made by nexusd
	keyStack:     regexp.MustCompile(`^st-` + ulidChars + `$`),
	keyStackNet:  regexp.MustCompile(`^n-[0-9a-hjkmnp-tv-z]{12}$`),
	keyCompose:   regexp.MustCompile(`^[a-z][a-z0-9-]{0,30}$`),
	keyRevision:  regexp.MustCompile(`^[0-9A-Za-z._-]{1,64}$`),
	keyRoutePort: regexp.MustCompile(`^[0-9]{1,5}$`),
	keyBuilt:     regexp.MustCompile(`^[0-9a-f]{40}$`), // the commit a built image of a stack instance was built from
	// user and working directory of a stack service (compose user, working_dir), numbers and a normalised path only
	"oci.uid": regexp.MustCompile(`^[0-9]{1,5}$`),
	"oci.gid": regexp.MustCompile(`^[0-9]{1,5}$`),
	"oci.cwd": regexp.MustCompile(`^/[A-Za-z0-9._@%+=,-]*(/[A-Za-z0-9._@%+=,-]+)*$`),
}

// serviceConfigText lists keys with free text (JSON written by nexusd) and their length limit. oci.entrypoint is the command of a
// stack service, quoted by entrypointString.
var serviceConfigText = map[string]int{keyEgress: 8192, keyEvid: 4096, keyAutoSn: 4096, "oci.entrypoint": maxEntrypointBytes + 8}

var (
	envConfigKey = regexp.MustCompile(`^environment\.[A-Z_][A-Z0-9_]{0,63}$`)
	opaqueVolume = regexp.MustCompile(`^v-` + ulidChars + `$`)
	opaqueInst   = regexp.MustCompile(`^s-` + ulidChars + `$`)
	devName      = regexp.MustCompile(`^(root|eth0|vol[0-9]{1,2})$`)
	// root disk quota: the instance root volume is where Incus 7.0.2 unpacks an OCI image (measured 2026-12-13), so this quota is the
	// hard bound on the unpacked size. A missing, zero or oddly shaped size is refused (fail closed).
	rootSizeShape = regexp.MustCompile(`^[1-9][0-9]{0,5}GiB$`)
)

// opaqueID returns prefix + "-" + 26 random Crockford-base32 characters (130 bits): no relation to any cell or service name.
func opaqueID(prefix string) string {
	const alphabet = "0123456789abcdefghjkmnpqrstvwxyz"
	rnd := make([]byte, 26)
	if _, err := rand.Read(rnd); err != nil {
		panic(err) // the OS random source failing is unrecoverable
	}
	out := make([]byte, 26)
	for i, v := range rnd {
		out[i] = alphabet[int(v)&31]
	}
	return prefix + "-" + string(out)
}

// serviceViolation builds the policy.violation error with the rule ids (contracts/security-rules.md).
func serviceViolation(rules map[string]bool, detail string) error {
	list := make([]string, 0, len(rules))
	for r := range rules {
		list = append(list, r)
	}
	sort.Strings(list)
	e := ops.Errorf(ops.CodePolicyViolation, "container instance violates the allowlist: %s", detail)
	e.Params = map[string]any{"rules": list}
	return e
}

// checkServiceInstance is the allowlist (ADR-0028 1.1) applied to the finished instance: every config key and every device must
// be one nexusd itself sets, with its fixed value or shape. Anything else is policy.violation with the rule ids.
func (b *Backend) checkServiceInstance(cfg map[string]string, devices map[string]map[string]string) error {
	rules, detail := map[string]bool{}, ""
	bad := func(rule, what string, more ...string) {
		rules[rule] = true
		for _, m := range more {
			rules[m] = true
		}
		if detail == "" {
			detail = what
		}
	}
	for k, v := range cfg {
		if fix, ok := serviceConfigFixed[k]; ok {
			if !fixedValueMatches(k, v, fix()) {
				if k == "security.privileged" || k == "security.nesting" {
					bad(ops.RuleNoNesting, k, "compose.no_privileged")
				} else {
					bad(ops.RuleConfigForbidden, k)
				}
			}
			continue
		}
		if re, ok := serviceConfigShape[k]; ok {
			if !re.MatchString(v) {
				bad(ops.RuleConfigForbidden, k)
			}
			continue
		}
		if max, ok := serviceConfigText[k]; ok {
			if len(v) > max || strings.ContainsRune(v, 0) {
				bad(ops.RuleConfigForbidden, k)
			}
			continue
		}
		if envConfigKey.MatchString(k) && len(v) <= 4096 && !strings.ContainsAny(v, "\x00\r\n") {
			continue
		}
		bad(ops.RuleConfigForbidden, k)
	}
	for name, d := range devices {
		if !devName.MatchString(name) {
			bad(ops.RuleNoDevices, "device "+name)
			continue
		}
		switch d["type"] {
		case "nic":
			if !b.nicAllowed(d, cfg) {
				bad(ops.RuleNoDevices, "nic "+name, "compose.no_host_network", ops.RuleNoNesting)
			}
		case "disk":
			if !b.diskAllowed(name, d) {
				bad(ops.RuleNoDevices, "disk "+name, "compose.no_host_mounts")
			}
		default: // proxy, unix-*, gpu, usb, infiniband, ...: never
			bad(ops.RuleNoDevices, "device type "+d["type"])
		}
	}
	if len(rules) > 0 {
		return serviceViolation(rules, detail)
	}
	return nil
}

// nicAllowed: exactly the bridged cell NIC with the address filters, port isolation and a static address. No other network type.
// An instance of a stack (user.opennexus.stack) is the other case: its ONE NIC is on its own stack network (user.opennexus.stacknet,
// a network nexusd made: startInstance compares the network's owner key with the instance's), with the address filters and a static
// address but without port isolation (the instances of a stack talk to each other). It can never sit on the cell bridge, and a
// cell service can never sit on a stack network.
func (b *Backend) nicAllowed(d map[string]string, cfg map[string]string) bool {
	if stack := cfg[keyStack]; stack != "" {
		net := cfg[keyStackNet]
		if !stackNetName.MatchString(net) || net == b.Network || d["network"] != net || d["name"] != "eth0" || d["ipv4.address"] == "" {
			return false
		}
		for k, v := range nicFilters {
			if d[k] != v {
				return false
			}
		}
		for k := range d {
			switch k {
			case "type", "network", "name", "ipv4.address", "security.mac_filtering", "security.ipv4_filtering", "security.ipv6_filtering":
			default: // in particular no security.port_isolation, no nictype/parent, no hwaddr
				return false
			}
		}
		return true
	}
	if d["network"] != b.Network || d["name"] != "eth0" || d["security.port_isolation"] != "true" || d["ipv4.address"] == "" {
		return false
	}
	for k, v := range nicFilters {
		if d[k] != v {
			return false
		}
	}
	for k := range d {
		switch k {
		case "type", "network", "name", "ipv4.address", "security.port_isolation", "security.mac_filtering", "security.ipv4_filtering", "security.ipv6_filtering":
		default:
			return false
		}
	}
	return true
}

// diskAllowed: the root disk on the pool, or a custom volume made by nexusd. Never a host path, never "shift", never readonly=false games.
func (b *Backend) diskAllowed(name string, d map[string]string) bool {
	if d["pool"] != b.Pool {
		return false
	}
	for k := range d {
		switch k {
		case "type", "pool", "path", "source", "size":
		case "readonly": // a compose volume mounted :ro
			if d[k] != "true" {
				return false
			}
		default:
			return false
		}
	}
	if name == "root" {
		return d["path"] == "/" && d["source"] == "" && rootSizeShape.MatchString(d["size"])
	}
	return strings.HasPrefix(name, "vol") && opaqueVolume.MatchString(d["source"]) && ops.ValidateVolumes([]ops.ImageVolume{{Name: "x", Path: d["path"], SizeGB: 1}}) == nil && d["size"] == ""
}

// svcSpec is what the instance of one service is built from; every value was validated by ops or made by nexusd.
type svcSpec struct {
	Name, Cell, Service, Image, Digest, IP string
	Limits                                 ops.Limits
	Env                                    map[string]string
	Egress                                 []string
	NonRoot                                bool
	Vols                                   []volAttach
	Stack                                  *stackSpec // set for an instance of a stack
}

// stackSpec is what an instance of a compose service adds (ADR-0030): the stack, its network, the service name and the compose
// settings that map onto oci.* keys.
type stackSpec struct {
	ID, Net, Service, Revision string
	Built                      string // commit of the repository the image was built from; "" for a pulled image
	RoutePort                  int
	Entrypoint                 string // the quoted value of oci.entrypoint; "" = the image decides
	UID, GID                   *int
	Cwd                        string
}

type volAttach struct {
	Vol, Path string
	ReadOnly  bool
}

// serviceBody builds the POST body of the instance and checks it against the allowlist. profiles is an EXPLICIT empty list
// (Incus must not add the implicit "default" profile): everything the instance needs is set here.
func (b *Backend) serviceBody(sp svcSpec, fingerprint string) (map[string]any, error) {
	cfg := map[string]string{
		"limits.cpu":    strconv.Itoa(sp.Limits.CPU),
		"limits.memory": fmt.Sprintf("%dMiB", sp.Limits.MemoryMB),
		keyParent:       sp.Cell, keyService: sp.Service, keyKind: kindService, keyImage: sp.Image, keyDigest: sp.Digest, keyIP: sp.IP,
		keyEgress: mustJSON(ops.Egress{Mode: "strict", Allow: nonNil(sp.Egress)}),
	}
	for k, f := range serviceConfigFixed {
		cfg[k] = f()
	}
	if sp.NonRoot {
		cfg[keyNonRoot] = "true"
	}
	for k, v := range sp.Env {
		cfg["environment."+k] = v
	}
	nic := map[string]string{"type": "nic", "network": b.Network, "name": "eth0", "ipv4.address": sp.IP, "security.port_isolation": "true"}
	if st := sp.Stack; st != nil { // the NIC of a stack instance is on the stack's own network, without port isolation
		nic = map[string]string{"type": "nic", "network": st.Net, "name": "eth0", "ipv4.address": sp.IP}
		cfg[keyStack], cfg[keyStackNet], cfg[keyCompose], cfg[keyRevision] = st.ID, st.Net, st.Service, st.Revision
		if st.RoutePort > 0 {
			cfg[keyRoutePort] = strconv.Itoa(st.RoutePort)
		}
		if st.Built != "" {
			cfg[keyBuilt] = st.Built
		}
		if st.Entrypoint != "" {
			cfg["oci.entrypoint"] = st.Entrypoint
		}
		if st.UID != nil {
			cfg["oci.uid"] = strconv.Itoa(*st.UID)
		}
		if st.GID != nil {
			cfg["oci.gid"] = strconv.Itoa(*st.GID)
		}
		if st.Cwd != "" {
			cfg["oci.cwd"] = st.Cwd
		}
	}
	for k, v := range nicFilters {
		nic[k] = v
	}
	devices := map[string]map[string]string{
		"root": {"type": "disk", "path": "/", "pool": b.Pool, "size": fmt.Sprintf("%dGiB", sp.Limits.DiskGB)},
		"eth0": nic,
	}
	for i, v := range sp.Vols {
		d := map[string]string{"type": "disk", "pool": b.Pool, "source": v.Vol, "path": v.Path}
		if v.ReadOnly {
			d["readonly"] = "true"
		}
		devices[fmt.Sprintf("vol%d", i)] = d
	}
	if err := b.checkServiceInstance(cfg, devices); err != nil {
		return nil, err
	}
	return map[string]any{
		"name": sp.Name, "type": "container", "start": false, "profiles": []string{},
		"source":  map[string]any{"type": "image", "fingerprint": fingerprint},
		"config":  cfg,
		"devices": devices,
	}, nil
}

func nonNil(s []string) []string {
	if s == nil {
		return []string{}
	}
	return s
}
