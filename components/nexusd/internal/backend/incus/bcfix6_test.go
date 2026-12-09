package incus

import (
	"context"
	"fmt"
	"regexp"
	"strconv"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Review 2026-12 after Phase 0 (BC-30..BC-37), fourth rework.

// evalSocketRules applies the socket rules of the profile to a 64-bit register value the way libseccomp does (full-width compare)
// and reports whether the call is answered with EAFNOSUPPORT (97).
func evalSocketRules(rules []string, arg uint64) bool {
	re := regexp.MustCompile(`^socket errno 97 \[0,(\d+),(SCMP_CMP_\w+)(?:,(\d+))?\]$`)
	for _, r := range rules {
		if !strings.HasPrefix(r, "socket ") || strings.HasPrefix(r, "socket errno 93 [2,") { // protocol rules: TestMptcpIsDenied
			continue
		}
		m := re.FindStringSubmatch(r)
		if m == nil {
			panic("unparsed socket rule " + r)
		}
		val, _ := strconv.ParseUint(m[1], 10, 64)
		switch m[2] {
		case "SCMP_CMP_EQ":
			if arg == val {
				return true
			}
		case "SCMP_CMP_GE":
			if arg >= val {
				return true
			}
		case "SCMP_CMP_MASKED_EQ":
			mask, _ := strconv.ParseUint(m[3], 10, 64)
			if arg&mask == val {
				return true
			}
		default:
			panic("operator " + m[2])
		}
	}
	return false
}

// BC-33: the socket rules are an allowlist. Only AF_UNIX (1), AF_INET (2), AF_INET6 (10) and AF_NETLINK (16) reach the kernel
// (AF_UNSPEC 0 is rejected by the kernel itself); every other number, also one that is not assigned yet, and every value with junk
// in the upper half of the register is answered with EAFNOSUPPORT.
func TestSocketFamilyRulesAreAnAllowlist(t *testing.T) {
	rules := ociSeccompRules()
	kept := map[uint64]bool{0: true, 1: true, 2: true, 10: true, 16: true}
	for fam := uint64(0); fam < 1000; fam++ {
		if denied := evalSocketRules(rules, fam); denied == kept[fam] {
			t.Errorf("family %d: denied=%v", fam, denied)
		}
		if fam < 64 && kept[fam] && fam != 0 {
			// the kernel reads an int: the same family with junk above bit 31 must not be a way around a rule or into one
			if !evalSocketRules(rules, fam|1<<32) { // over-denying a kept family with junk is fine, passing a denied one is not
				t.Errorf("family %d with upper bits set passes", fam)
			}
		}
	}
	for _, fam := range []uint64{3, 9, 21, 38, 40, 45, 46, 255} {
		if !evalSocketRules(rules, fam|1<<32) || !evalSocketRules(rules, fam|0xffffffff<<32) {
			t.Errorf("family %d with upper bits set passes", fam)
		}
	}
	if fmt.Sprint(ociDeniedLowFamilies) != "[3 4 5 6 7 8 9 11 12 13 14 15]" || ociSocketDenyFrom != 17 {
		t.Errorf("low families %v, deny from %d", ociDeniedLowFamilies, ociSocketDenyFrom)
	}
}

// BC-42: MPTCP (built into the kernel, not reachable by the module block) is refused by protocol number on argument 2, masked to
// 32 bits; plain TCP (protocol 0 or 6) and every other protocol stay allowed.
func TestMptcpIsDenied(t *testing.T) {
	re := regexp.MustCompile(`^socket errno 93 \[2,(\d+),SCMP_CMP_MASKED_EQ,4294967295\]$`)
	denied := func(proto uint64) bool {
		for _, r := range ociSeccompRules() {
			if m := re.FindStringSubmatch(r); m != nil {
				v, _ := strconv.ParseUint(m[1], 10, 64)
				if proto&0xffffffff == v {
					return true
				}
			}
		}
		return false
	}
	for _, p := range []uint64{262, 262 | 1<<32} {
		if !denied(p) {
			t.Errorf("protocol %#x passes", p)
		}
	}
	for _, p := range []uint64{0, 6, 17, 132, 261, 263} {
		if denied(p) {
			t.Errorf("protocol %d denied", p)
		}
	}
	if !strings.Contains(ociRawSeccomp(), "\nsocket errno 93 [2,262,SCMP_CMP_MASKED_EQ,4294967295]\n") {
		t.Error("MPTCP rule missing from raw.seccomp")
	}
}

// BC-35: set_mempolicy_home_node is in the list; names must be plain lower-case syscall names.
func TestMissingNewSyscallsAreDenied(t *testing.T) {
	have := map[string]bool{}
	for _, n := range ociSyscallsDeny {
		have[n] = true
		if !regexp.MustCompile(`^[a-z0-9_]+$`).MatchString(n) {
			t.Errorf("odd syscall name %q", n)
		}
	}
	if !have["set_mempolicy_home_node"] {
		t.Error("set_mempolicy_home_node is not denied")
	}
	if have["open_tree_attr"] {
		t.Error("open_tree_attr cannot be resolved by libseccomp 2.6.0: liblxc would skip it with a warning; keep it out until it resolves")
	}
}

// driftEnv deploys one service and returns the mock, the backend and the name of the instance.
func driftEnv(t *testing.T) (*mockIncus, *Backend, string) {
	t.Helper()
	m, b, _ := ociEnv(t)
	deployOK(t, b, imgDeploy())
	name, _ := onlyService(t, m)
	return m, b, name
}

func restartCode(b *Backend) string {
	_, err := b.WorkloadRestart(context.Background(), ops.RestartArgs{Cell: cellA, Service: svcImg})
	return code(err)
}

// BC-34: the drift check reads the EXPANDED config and the profile list. What a profile brings is drift, even if the instance's
// own config is clean.
func TestDriftChecksExpandedConfigAndProfiles(t *testing.T) {
	for _, key := range []string{"raw.apparmor", "raw.idmap", "security.syscalls.intercept.mknod", "limits.kernel.nofile", "security.idmap.base",
		"linux.kernel_modules", "security.devlxd"} {
		m, b, name := driftEnv(t)
		exp := map[string]string{}
		for k, v := range m.instances[name]["config"].(map[string]string) {
			exp[k] = v
		}
		exp[key] = "x" // comes from a profile: not in the instance's own config
		m.instances[name]["expanded_config"] = exp
		if got := restartCode(b); got != ops.CodePolicyViolation {
			t.Errorf("%s from a profile: %q", key, got)
		}
	}
	// a profile attached by hand is drift even when it carries nothing we know
	m, b, name := driftEnv(t)
	m.instances[name]["profiles"] = []string{"default"}
	if got := restartCode(b); got != ops.CodePolicyViolation {
		t.Errorf("attached profile: %q", got)
	}
	// a profile that LOWERS a fixed value (the own key is gone) is drift as well
	m, b, name = driftEnv(t)
	exp := map[string]string{}
	for k, v := range m.instances[name]["config"].(map[string]string) {
		exp[k] = v
	}
	exp["raw.lxc"] = "lxc.cap.drop ="
	m.instances[name]["expanded_config"] = exp
	if got := restartCode(b); got != ops.CodePolicyViolation {
		t.Errorf("profile overrides raw.lxc: %q", got)
	}
	// the clean instance (no profile, expanded = own) starts
	_, b, _ = driftEnv(t)
	if got := restartCode(b); got != "" {
		t.Errorf("clean instance: %q", got)
	}
	// Incus without expanded_config is not trusted
	in := instance{Config: map[string]string{}, Profiles: []string{}}
	if err := b.checkDrift(in); code(err) != ops.CodePolicyViolation {
		t.Errorf("no expanded_config: %v", err)
	}
}

// BC-37: raw.seccomp may come back with or without exactly one trailing newline; anything else is still drift.
func TestRawSeccompDriftToleratesOneTrailingNewline(t *testing.T) {
	want := ociRawSeccomp()
	if !strings.HasSuffix(want, "\n") {
		t.Fatal("the profile ends with a newline")
	}
	cases := map[string]bool{
		want:                           true,
		strings.TrimSuffix(want, "\n"): true,
		want + "\n":                    false,
		want + " ":                     false,
		strings.Replace(want, "[all]", "[all] ", 1): false,
		strings.ReplaceAll(want, "\n", "\r\n"):      false,
		"":                                          false,
	}
	for v, ok := range cases {
		if got := fixedValueMatches("raw.seccomp", v, want); got != ok {
			t.Errorf("%q...: %v, want %v", v[:min(len(v), 12)]+v[max(0, len(v)-6):], got, ok)
		}
	}
	// only raw.seccomp is tolerant
	if fixedValueMatches("raw.lxc", ociRawLXC()+"\n", ociRawLXC()) {
		t.Error("raw.lxc must stay byte-exact")
	}
	// through the whole path: the value without its newline starts, with two it does not
	m, b, name := driftEnv(t)
	cfg := m.instances[name]["config"].(map[string]string)
	cfg["raw.seccomp"] = strings.TrimSuffix(want, "\n")
	if got := restartCode(b); got != "" {
		t.Errorf("without the newline: %q", got)
	}
	cfg["raw.seccomp"] = want + "\n"
	if got := restartCode(b); got != ops.CodePolicyViolation {
		t.Errorf("two newlines: %q", got)
	}
}
