package incus

import (
	"context"
	"os"
	"sort"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Review 2026-12 (checkpoint B/C): BC-05, BC-07, BC-08, BC-12, BC-13 and the orphan reconciliation of BC-03.

// BC-12 / ADR-0028 1.2: the reduction values are pinned LITERALLY, independent of the generator. Whoever adds a capability to the
// kept ones or changes the seccomp profile must change this test (and the golden file) and so make a decision.
func TestReductionValuesArePinned(t *testing.T) {
	// measured on Incus 7.0.2: this allowlist gives CapBnd 0xa00405fb and the reference image runs
	if got, want := ociRawLXC(), "lxc.cap.keep = audit_write chown dac_override fowner fsetid kill net_bind_service setfcap setgid setpcap setuid sys_chroot\nlxc.no_new_privs = 1"; got != want {
		t.Errorf("raw.lxc:\n%s\nwant\n%s", got, want)
	}
	// the names above as a bit mask must be the measured bound
	num := map[string]uint{"chown": 0, "dac_override": 1, "fowner": 3, "fsetid": 4, "kill": 5, "setgid": 6, "setuid": 7, "setpcap": 8,
		"net_bind_service": 10, "sys_chroot": 18, "audit_write": 29, "setfcap": 31}
	var mask uint64
	for _, c := range ociKeptCaps {
		n, ok := num[c]
		if !ok {
			t.Fatalf("unknown kept capability %s", c)
		}
		mask |= 1 << n
	}
	if mask != 0xa00405fb || len(ociKeptCaps) != 12 {
		t.Errorf("CapBnd would be %#x, measured 0xa00405fb", mask)
	}
	if ociMaxUserNamespaces != "0" {
		t.Errorf("max_user_namespaces %q", ociMaxUserNamespaces)
	}
	golden, err := os.ReadFile("testdata/raw_seccomp.golden")
	if err != nil {
		t.Fatal(err)
	}
	if got := ociRawSeccomp(); got != string(golden) {
		t.Errorf("raw.seccomp differs from testdata/raw_seccomp.golden:\n%s", got)
	}
	lines := strings.Split(strings.TrimSuffix(string(golden), "\n"), "\n")
	if len(lines) != 3+len(ociSeccompRules())+1 || lines[0] != "2" || lines[1] != "denylist" || lines[2] != "[all]" ||
		lines[len(lines)-1] != "reject_force_umount  # Incus-Standard" {
		t.Errorf("shape of the profile: %d lines, %q", len(lines), lines[:3])
	}
}

// BC-05: the syscall list is pinned literally as well; every rule has an explicit action; Incus' own default denials are in it.
func TestSyscallDenyListIsPinned(t *testing.T) {
	want := strings.Fields(`_sysctl acct add_key bpf clock_adjtime clock_settime create_module delete_module finit_module fsconfig fsmount
		fsopen fspick get_kernel_syms init_module io_uring_enter io_uring_register io_uring_setup ioperm iopl kcmp kexec_file_load kexec_load
		keyctl lookup_dcookie mbind migrate_pages mount mount_setattr move_mount move_pages name_to_handle_at nfsservctl open_by_handle_at
		open_tree perf_event_open personality pidfd_getfd pivot_root process_madvise process_vm_readv process_vm_writev ptrace query_module
		quotactl quotactl_fd reboot request_key set_mempolicy set_mempolicy_home_node setns settimeofday swapoff swapon sysfs syslog umount2 unshare uselib userfaultfd
		ustat vhangup`)
	if strings.Join(ociSyscallsDeny, " ") != strings.Join(want, " ") {
		t.Errorf("the denied syscalls changed:\n%v", ociSyscallsDeny)
	}
	rules := ociSeccompRules()
	have := map[string]bool{}
	for _, r := range rules {
		have[r] = true
		if !strings.Contains(r, " errno ") {
			t.Errorf("rule without an explicit action: %q", r)
		}
	}
	for _, n := range want {
		if !have[n+" errno 1"] {
			t.Errorf("no rule for %s", n)
		}
	}
	for _, n := range []string{"kexec_load", "open_by_handle_at", "init_module", "finit_module", "delete_module"} { // the Incus defaults
		if !have[n+" errno 1"] {
			t.Errorf("Incus' default denial %s is missing", n)
		}
	}
	for _, r := range []string{
		"clone3 errno 38",
		"clone errno 1 [0,268435456,SCMP_CMP_MASKED_EQ,268435456]",   // CLONE_NEWUSER
		"clone errno 1 [0,1073741824,SCMP_CMP_MASKED_EQ,1073741824]", // CLONE_NEWNET
		"clone errno 1 [0,536870912,SCMP_CMP_MASKED_EQ,536870912]",   // CLONE_NEWPID
		"clone errno 1 [0,131072,SCMP_CMP_MASKED_EQ,131072]",         // CLONE_NEWNS
		"socket errno 97 [0,17,SCMP_CMP_GE]",                         // AF_PACKET and every family above (BC-33)
		"socket errno 97 [0,3,SCMP_CMP_MASKED_EQ,4294967295]",        // AF_AX25
	} {
		if !have[r] {
			t.Errorf("rule %q is missing", r)
		}
	}
	if clones := func() (n int) {
		for _, r := range rules {
			if strings.HasPrefix(r, "clone errno") {
				n++
			}
		}
		return
	}(); clones != 7 {
		t.Errorf("one clone rule per CLONE_NEW* flag, have %d", clones)
	}
	// the instance carries exactly these three values and none of the old keys; the allowlist accepts nothing else
	m, b, _ := ociEnv(t)
	deployOK(t, b, imgDeploy())
	_, cfg := onlyService(t, m)
	if cfg["raw.seccomp"] != ociRawSeccomp() || cfg["raw.lxc"] != ociRawLXC() || cfg["linux.sysctl.user.max_user_namespaces"] != "0" {
		t.Error("the instance does not carry the fixed reduction values")
	}
	for _, k := range []string{"security.syscalls.deny", "security.syscalls.deny_default", "security.syscalls.deny_compat"} {
		if _, ok := cfg[k]; ok {
			t.Errorf("%s must not be set (measured: Incus rejects [all], with its deny action the OCI init dies)", k)
		}
	}
	for _, bad := range []map[string]string{
		{"raw.seccomp": strings.Join(want, "\n")},
		{"security.syscalls.deny": strings.Join(want, "\n")},
		{"raw.seccomp": "2\ndenylist\n[all]\nptrace errno 1\n"},
	} {
		if err := b.checkServiceInstance(bad, nil); err == nil {
			t.Errorf("%v must be refused by the allowlist", bad)
		}
	}
}

// BC-12 (relaxed): lxc.cap.keep is an allowlist, so a kernel with more capabilities than the lists know is only a warning: the
// services still deploy and start, nothing is refused.
func TestUnknownKernelCapabilitiesOnlyWarn(t *testing.T) {
	_, b, _ := ociEnv(t)
	deployOK(t, b, imgDeploy())
	if err := os.WriteFile(b.KernelCapPath, []byte("41\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	if b.kernelCapsNotice() == "" {
		t.Error("a kernel with 42 capabilities must give a notice")
	}
	if _, err := b.WorkloadRestart(context.Background(), ops.RestartArgs{Cell: cellA, Service: svcImg}); err != nil {
		t.Errorf("restart is no longer refused: %v", err)
	}
	for _, v := range []string{"", "x", "-1"} {
		os.WriteFile(b.KernelCapPath, []byte(v), 0o600)
		if b.kernelCapsNotice() == "" {
			t.Errorf("%q must give a notice", v)
		}
	}
	os.Remove(b.KernelCapPath)
	if b.kernelCapsNotice() == "" {
		t.Error("a missing file must give a notice")
	}
	os.WriteFile(b.KernelCapPath, []byte("40\n"), 0o600)
	if n := b.kernelCapsNotice(); n != "" {
		t.Errorf("40 is the known kernel: %s", n)
	}
	b.KernelCapsNote()
}

// BC-07: snapshot.restore of a cell with container services is refused (like export); nothing is restored.
func TestSnapshotRestoreRefusesCellsWithServices(t *testing.T) {
	m, b, _ := ociEnv(t)
	ctx := context.Background()
	snap, err := b.SnapshotCreate(ctx, ops.SnapshotCreateArgs{Cell: cellA, Label: "before"})
	if err != nil {
		t.Fatal(err)
	}
	deployOK(t, b, imgDeploy())
	puts := len(m.puts)
	if _, err := b.SnapshotRestore(ctx, ops.SnapshotRef{Cell: cellA, ID: snap.ID}); code(err) != ops.CodeOpInvalid {
		t.Fatalf("restore: %v", err)
	}
	if len(m.puts) != puts {
		t.Error("nothing may be changed by a refused restore")
	}
	// the record is gone but the instance is still there (an earlier restore, a lost record): still refused
	if err := b.patchConfig(ctx, cellA, map[string]string{svcKey(svcImg): ""}); err != nil {
		t.Fatal(err)
	}
	if _, err := b.SnapshotRestore(ctx, ops.SnapshotRef{Cell: cellA, ID: snap.ID}); code(err) != ops.CodeOpInvalid {
		t.Errorf("restore without a record: %v", err)
	}
}

// BC-08: runAsNonRoot needs a numeric uid above 0, and the instance must carry one.
func TestRunAsNonRootNeedsANumericUser(t *testing.T) {
	for user, ok := range map[string]bool{"1000": true, "1000:1000": true, "65534": true, "app": false, "root": false, "0": false, "0:0": false,
		"": false, "nobody:nogroup": false, "-1": false, "1000x": false} {
		m, b, fi := ociEnv(t)
		fi.img.User = user
		a := imgDeploy()
		a.RunAsNonRoot = true
		res, err := b.WorkloadDeploy(context.Background(), a)
		switch {
		case ok && (err != nil || res.Outcome != "switched"):
			t.Errorf("user %q: %v %+v", user, err, res)
		case !ok && (code(err) != ops.CodeArgsInvalid || len(serviceInstances(m)) != 0):
			t.Errorf("user %q must be refused before anything is created: %v", user, err)
		}
	}
	// without the flag any user passes (the image decides)
	_, b, fi := ociEnv(t)
	fi.img.User = "app"
	deployOK(t, b, imgDeploy())
}

// BC-08: the image says "1000" but Incus made uid 0 of it (or none): the instance is removed again, nothing runs.
func TestRunAsNonRootChecksTheInstance(t *testing.T) {
	for _, uid := range []string{"0", "x", "-3"} {
		m, b, _ := ociEnv(t)
		m.ociUID = uid
		a := imgDeploy()
		a.RunAsNonRoot = true
		if _, err := b.WorkloadDeploy(context.Background(), a); code(err) != ops.CodeArgsInvalid {
			t.Errorf("oci.uid %q: %v", uid, err)
		}
		if len(serviceInstances(m)) != 0 {
			t.Errorf("oci.uid %q: the instance must be removed again", uid)
		}
	}
	// the flag is kept on the instance and checked at every start
	m, b, _ := ociEnv(t)
	a := imgDeploy()
	a.RunAsNonRoot = true
	deployOK(t, b, a)
	name, cfg := onlyService(t, m)
	if cfg[keyNonRoot] != "true" {
		t.Fatalf("the flag is not stored: %v", cfg)
	}
	cfg["oci.uid"] = "0" // changed behind nexusd's back
	if _, err := b.WorkloadRestart(context.Background(), ops.RestartArgs{Cell: cellA, Service: svcImg}); code(err) != ops.CodePolicyViolation {
		t.Errorf("restart with uid 0: %v", err)
	}
	_ = name
}

// BC-08: the terminal never falls back to uid 0.
func TestTerminalNeverFallsBackToRoot(t *testing.T) {
	m, b, _ := ociEnv(t)
	a := imgDeploy()
	a.RunAsNonRoot = true
	deployOK(t, b, a)
	name, cfg := onlyService(t, m)
	m.files[name+"\x00/bin/sh"] = []byte("x")
	ctx := context.Background()
	svc := svcImg
	open := func(root bool) error {
		_, err := b.TerminalOpen(ctx, ops.TerminalOpenArgs{FilesBase: ops.FilesBase{Cell: cellA, Service: &svc}, Cols: 80, Rows: 24, MaxMinutes: 5, IdleMinutes: 5, AsRoot: root})
		return err
	}
	if err := open(false); err != nil {
		t.Fatalf("normal: %v", err)
	}
	for _, c := range []map[string]string{{"oci.uid": ""}, {"oci.uid": "app"}, {"oci.uid": "1000", "oci.gid": ""}, {"oci.uid": "1000", "oci.gid": "x"}, {"oci.uid": "-1", "oci.gid": "0"}} {
		old := map[string]string{}
		for k, v := range c {
			old[k], cfg[k] = cfg[k], v
		}
		if err := open(false); code(err) != ops.CodeBackend {
			t.Errorf("config %v must be an error, not root: %v", c, err)
		}
		for k, v := range old {
			cfg[k] = v
		}
	}
	cfg["oci.uid"], cfg["oci.gid"] = "0", "0" // a runAsNonRoot service that reports root
	if err := open(false); code(err) != ops.CodeBackend {
		t.Errorf("uid 0 of a runAsNonRoot service: %v", err)
	}
	if err := open(true); err != nil { // the operator's explicit root stays possible
		t.Errorf("asRoot: %v", err)
	}
	// a cwd with control characters is not used
	cfg["oci.uid"], cfg["oci.gid"], cfg["oci.cwd"] = "1000", "1000", "/app\nx"
	in, _ := b.instanceAs(ctx, name, "x", "x")
	if _, _, cwd, err := serviceIdentity(in, false); err != nil || cwd != "/" {
		t.Errorf("cwd: %q %v", cwd, err)
	}
}

// BC-13: the drift check covers the whole allowlist, not only the fixed keys.
func TestDriftChecksTheWholeAllowlist(t *testing.T) {
	for _, key := range []string{"security.syscalls.allow", "security.idmap.base", "boot.autorestart", "limits.cpu.allowance", "security.devlxd",
		"limits.memory.hugepages", "linux.kernel_modules", "user.opennexus.evil", "boot.host_shutdown_timeout"} {
		m, b, _ := ociEnv(t)
		deployOK(t, b, imgDeploy())
		_, cfg := onlyService(t, m)
		cfg[key] = "x"
		if _, err := b.WorkloadRestart(context.Background(), ops.RestartArgs{Cell: cellA, Service: svcImg}); code(err) != ops.CodePolicyViolation {
			t.Errorf("%s: %v", key, err)
		}
	}
	for name, mutate := range map[string]func(cfg map[string]string){
		"limit changed":        func(c map[string]string) { c["limits.memory"] = "1MiB" },
		"limit removed":        func(c map[string]string) { delete(c, "limits.processes") },
		"changed seccomp":      func(c map[string]string) { c["raw.seccomp"] = "2\ndenylist\n[all]\nptrace errno 1\n" },
		"old deny list":        func(c map[string]string) { c["security.syscalls.deny"] = "ptrace" },
		"old deny_default":     func(c map[string]string) { c["security.syscalls.deny_default"] = "true" },
		"cap bound widened":    func(c map[string]string) { c["raw.lxc"] += " sys_admin" },
		"userns limit lifted":  func(c map[string]string) { c["linux.sysctl.user.max_user_namespaces"] = "1000" },
		"other sysctl":         func(c map[string]string) { c["linux.sysctl.net.ipv4.ip_forward"] = "1" },
		"other raw key":        func(c map[string]string) { c["raw.idmap"] = "both 1000 1000" },
		"digest of a stranger": func(c map[string]string) { c[keyDigest] = "x" },
	} {
		m, b, _ := ociEnv(t)
		deployOK(t, b, imgDeploy())
		_, cfg := onlyService(t, m)
		mutate(cfg)
		if _, err := b.WorkloadRestart(context.Background(), ops.RestartArgs{Cell: cellA, Service: svcImg}); code(err) != ops.CodePolicyViolation {
			t.Errorf("%s: %v", name, err)
		}
	}
	// what Incus manages itself is no drift
	m, b, _ := ociEnv(t)
	deployOK(t, b, imgDeploy())
	_, cfg := onlyService(t, m)
	cfg["volatile.eth0.hwaddr"], cfg["volatile.idmap.next"], cfg["image.os"], cfg["environment.http_proxy"] = "00:16:3e:00:00:01", "[]", "alpine", "x"
	if _, err := b.WorkloadRestart(context.Background(), ops.RestartArgs{Cell: cellA, Service: svcImg}); err != nil {
		t.Errorf("Incus' own keys are no drift: %v", err)
	}
}

// BC-03 / BC-13: at nexusd start an instance that no record names is stopped and kept from autostart, and so is a drifted one.
func TestReconcileServicesStopsOrphansAndDrift(t *testing.T) {
	m, b, _ := ociEnv(t)
	ctx := context.Background()
	deployOK(t, b, imgDeploy())
	good, goodCfg := onlyService(t, m)
	// an orphan: a second instance of the same service that the record does not name (a failed rollback left it running)
	a := imgDeploy()
	a.Service = svcImg2
	deployOK(t, b, a)
	var orphan string
	for n, c := range serviceInstances(m) {
		if c[keyService] == svcImg2 {
			orphan = n
		}
	}
	if err := b.patchConfig(ctx, cellA, map[string]string{svcKey(svcImg2): ""}); err != nil { // the record is gone
		t.Fatal(err)
	}
	if m.instances[orphan]["status"] != "Running" {
		t.Fatal("setup: the orphan runs")
	}
	// an instance whose parent cell does not exist
	m.instances["s-01h0000000000000000000000b"] = map[string]any{"name": "s-01h0000000000000000000000b", "status": "Running", "type": "container",
		"config":           map[string]string{keyKind: kindService, keyParent: "c-01h0000000000000000000000z", keyService: svcImg, "boot.autostart": "true"},
		"expanded_devices": map[string]any{}, "devices": map[string]any{}}
	rep, err := b.ReconcileServices(ctx)
	if err != nil {
		t.Fatal(err)
	}
	sort.Strings(rep.Orphans)
	if len(rep.Orphans) != 2 || len(rep.Drifted) != 0 {
		t.Fatalf("report: %+v", rep)
	}
	for _, n := range []string{orphan, "s-01h0000000000000000000000b"} {
		if m.instances[n]["status"] == "Running" || m.instances[n]["config"].(map[string]string)["boot.autostart"] != "false" {
			t.Errorf("%s must be stopped and kept from autostart: %v", n, m.instances[n]["status"])
		}
		if _, ok := m.instances[n]; !ok {
			t.Errorf("%s must not be deleted (an operator decides)", n)
		}
	}
	if m.instances[good]["status"] != "Running" {
		t.Error("the service with a record keeps running")
	}
	// drift: a hand-set key on the healthy service
	goodCfg["security.syscalls.allow"] = "read"
	goodCfg["boot.autostart"] = "true"
	rep, err = b.ReconcileServices(ctx)
	if err != nil || len(rep.Drifted) != 1 || rep.Drifted[0] != good {
		t.Fatalf("drift report: %+v %v", rep, err)
	}
	if m.instances[good]["status"] == "Running" || goodCfg["boot.autostart"] != "false" {
		t.Errorf("a drifted service is stopped: %v %s", m.instances[good]["status"], goodCfg["boot.autostart"])
	}
}
