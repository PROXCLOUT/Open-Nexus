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

// BC-12: both capability lists are pinned LITERALLY, independent of the generator: whoever removes bpf or net_admin from the drop
// list, or adds a capability to the kept ones, must change this test and so make a decision.
func TestCapabilityListsArePinned(t *testing.T) {
	wantDropped := strings.Fields(`audit_control audit_read block_suspend bpf checkpoint_restore dac_read_search ipc_lock ipc_owner lease
		linux_immutable mac_admin mac_override mknod net_admin net_broadcast net_raw perfmon sys_admin sys_boot sys_module sys_nice sys_pacct
		sys_ptrace sys_rawio sys_resource sys_time sys_tty_config syslog wake_alarm`)
	wantKept := strings.Fields(`audit_write chown dac_override fowner fsetid kill net_bind_service setfcap setgid setpcap setuid sys_chroot`)
	// all capabilities of a kernel with cap_last_cap 40, in the order of their numbers
	all := strings.Fields(`chown dac_override dac_read_search fowner fsetid kill setgid setuid setpcap linux_immutable net_bind_service
		net_broadcast net_admin net_raw ipc_lock ipc_owner sys_module sys_rawio sys_chroot sys_ptrace sys_pacct sys_admin sys_boot sys_nice
		sys_resource sys_time sys_tty_config mknod lease audit_write audit_control setfcap mac_override mac_admin syslog wake_alarm
		block_suspend audit_read perfmon bpf checkpoint_restore`)
	if len(all) != ociKnownCaps {
		t.Fatalf("the literal list has %d capabilities, ociKnownCaps is %d", len(all), ociKnownCaps)
	}
	if strings.Join(ociDroppedCaps, " ") != strings.Join(wantDropped, " ") {
		t.Errorf("dropped capabilities changed:\n%v", ociDroppedCaps)
	}
	if strings.Join(ociKeptCaps, " ") != strings.Join(wantKept, " ") {
		t.Errorf("kept capabilities changed:\n%v", ociKeptCaps)
	}
	if got, want := ociRawLXC(), "lxc.cap.drop = "+strings.Join(wantDropped, " "); got != want {
		t.Errorf("raw.lxc:\n%s\nwant\n%s", got, want)
	}
	union := append(append([]string{}, wantDropped...), wantKept...)
	sort.Strings(union)
	sorted := append([]string{}, all...)
	sort.Strings(sorted)
	if strings.Join(union, " ") != strings.Join(sorted, " ") {
		t.Errorf("dropped and kept must be exactly the capabilities of the kernel:\n%v\n%v", union, sorted)
	}
}

// BC-05 / BC-12: the syscall list is pinned literally as well; every rule has an explicit action.
func TestSyscallDenyListIsPinned(t *testing.T) {
	want := strings.Fields(`_sysctl acct add_key bpf clock_adjtime clock_settime create_module delete_module finit_module fsconfig fsmount
		fsopen fspick get_kernel_syms init_module io_uring_enter io_uring_register io_uring_setup ioperm iopl kcmp kexec_file_load kexec_load
		keyctl lookup_dcookie mbind migrate_pages mount mount_setattr move_mount move_pages name_to_handle_at nfsservctl open_by_handle_at
		open_tree perf_event_open personality pidfd_getfd pivot_root process_madvise process_vm_readv process_vm_writev ptrace query_module
		quotactl quotactl_fd reboot request_key set_mempolicy setns settimeofday swapoff swapon sysfs syslog umount2 unshare uselib userfaultfd
		ustat vhangup`)
	if strings.Join(ociSyscallsDeny, " ") != strings.Join(want, " ") {
		t.Errorf("the denied syscalls changed:\n%v", ociSyscallsDeny)
	}
	rules := ociSeccompRules()
	have := map[string]bool{}
	if rules[0] != "[all]" { // BC-21: the list must apply to every ABI, not to the section Incus left open (deny_compat)
		t.Errorf("the raw value must start with the [all] section, it starts with %q", rules[0])
	}
	for _, r := range rules[1:] {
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
	for _, r := range []string{
		"clone3 errno 38",
		"clone errno 1 [0,268435456,SCMP_CMP_MASKED_EQ,268435456]",   // CLONE_NEWUSER
		"clone errno 1 [0,1073741824,SCMP_CMP_MASKED_EQ,1073741824]", // CLONE_NEWNET
		"clone errno 1 [0,536870912,SCMP_CMP_MASKED_EQ,536870912]",   // CLONE_NEWPID
		"clone errno 1 [0,131072,SCMP_CMP_MASKED_EQ,131072]",         // CLONE_NEWNS
		"socket errno 97 [0,38,SCMP_CMP_EQ]",                         // AF_ALG
		"socket errno 97 [0,40,SCMP_CMP_EQ]",                         // AF_VSOCK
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
	// the instance carries exactly these rules, and the allowlist accepts nothing else
	m, b, _ := ociEnv(t)
	deployOK(t, b, imgDeploy())
	_, cfg := onlyService(t, m)
	if cfg["security.syscalls.deny"] != strings.Join(rules, "\n") {
		t.Error("the instance does not carry the rule list")
	}
	bad := map[string]string{"security.syscalls.deny": strings.Join(want, "\n")}
	if err := b.checkServiceInstance(bad, nil); err == nil {
		t.Error("a shortened list (no actions) must be refused by the allowlist")
	}
}

// BC-12: a kernel with more capabilities than the lists know refuses container services (deploy and start).
func TestUnknownKernelCapabilitiesRefuseServices(t *testing.T) {
	m, b, _ := ociEnv(t)
	deployOK(t, b, imgDeploy())
	name, _ := onlyService(t, m)
	if err := os.WriteFile(b.KernelCapPath, []byte("41\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	if err := b.KernelCapsCheck(); code(err) != ops.CodeOCIUnsupported {
		t.Fatalf("check: %v", err)
	}
	if _, err := b.WorkloadDeploy(context.Background(), imgDeploy()); code(err) != ops.CodeOCIUnsupported {
		t.Errorf("deploy: %v", err)
	}
	if _, err := b.WorkloadRestart(context.Background(), ops.RestartArgs{Cell: cellA, Service: svcImg}); code(err) != ops.CodeOCIUnsupported {
		t.Errorf("restart: %v", err)
	}
	// unreadable or garbage: fail closed
	for _, v := range []string{"", "x", "-1"} {
		os.WriteFile(b.KernelCapPath, []byte(v), 0o600)
		if err := b.KernelCapsCheck(); err == nil {
			t.Errorf("%q must fail closed", v)
		}
	}
	os.Remove(b.KernelCapPath)
	if err := b.KernelCapsCheck(); err == nil {
		t.Error("a missing file must fail closed")
	}
	os.WriteFile(b.KernelCapPath, []byte("40\n"), 0o600)
	if err := b.KernelCapsCheck(); err != nil {
		t.Errorf("40 is the known kernel: %v", err)
	}
	_ = name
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
		"changed deny list":    func(c map[string]string) { c["security.syscalls.deny"] = "ptrace errno 1" },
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
