// Package modblock holds the one list of kernel modules that host-setup.sh blocks (modprobe.d "install <m> /bin/false") and that
// the baseline check kernel.modules_blocked verifies (BC-30, BC-39, BC-40, BC-43). scripts/host-setup.sh reads the same file
// (blocklist.txt), so the two cannot drift.
package modblock

import (
	_ "embed"
	"fmt"
	"os"
	"strings"
	"syscall"
)

//go:embed blocklist.txt
var raw string

// Groups of the list. Core is never excepted; AFAlg and VSock can be excepted by the operator (recorded in ExceptionsFile).
const (
	Core  = "core"
	AFAlg = "af_alg"
	VSock = "vsock"
)

// ExceptionsFile is written by host-setup.sh: one group name per line (af_alg, vsock), `#` comments. Root-owned, nexusd only reads it.
const ExceptionsFile = "/etc/opennexus/kmod-exceptions"

// Parse returns the modules per group, in file order. A malformed line is an error (the embedded file is tested).
func Parse(text string) (map[string][]string, error) {
	out := map[string][]string{}
	group := ""
	for i, l := range strings.Split(text, "\n") {
		l = strings.TrimSpace(l)
		if l == "" || strings.HasPrefix(l, "#") {
			continue
		}
		if strings.HasPrefix(l, "[") && strings.HasSuffix(l, "]") {
			group = l[1 : len(l)-1]
			continue
		}
		if group == "" {
			return nil, fmt.Errorf("line %d: module %q outside a group", i+1, l)
		}
		for _, c := range l {
			if !(c >= 'a' && c <= 'z' || c >= '0' && c <= '9' || c == '_') {
				return nil, fmt.Errorf("line %d: bad module name %q", i+1, l)
			}
		}
		out[group] = append(out[group], l)
	}
	return out, nil
}

// Groups is the embedded list.
func Groups() map[string][]string {
	g, err := Parse(raw)
	if err != nil {
		panic("modblock: " + err.Error()) // the embedded file is covered by a test
	}
	return g
}

// Required returns the modules that must be blocked, loaded nowhere and built in nowhere, given the operator exceptions.
func Required(excepted map[string]bool) []string {
	g := Groups()
	var out []string
	for _, name := range []string{Core, AFAlg, VSock} {
		if name != Core && excepted[name] {
			continue
		}
		out = append(out, g[name]...)
	}
	return out
}

// ReadExceptions reads the exceptions file. A missing file means no exception; any other read error is returned (fail closed:
// the caller treats it as a failure). Unknown names are an error too, so a typo never reads as "no exception".
func ReadExceptions(path string) (map[string]bool, error) {
	fi, err := os.Lstat(path)
	if os.IsNotExist(err) {
		return map[string]bool{}, nil
	}
	if err != nil {
		return nil, err
	}
	// An exception weakens the block, so the file must be one only root could have written: a regular file (no link),
	// owned by root, not writable by group or others. Anything else fails closed.
	if !fi.Mode().IsRegular() || fi.Mode().Perm()&0o022 != 0 || !OwnerOK(fi) {
		return nil, fmt.Errorf("%s: must be a regular file owned by root and not writable by group or others", path)
	}
	data, err := os.ReadFile(path)
	if err != nil {
		return nil, err
	}
	out := map[string]bool{}
	for _, l := range strings.Split(string(data), "\n") {
		if i := strings.Index(l, "#"); i >= 0 {
			l = l[:i]
		}
		switch l = strings.TrimSpace(l); l {
		case "":
		case AFAlg, VSock:
			out[l] = true
		default:
			return nil, fmt.Errorf("%s: unknown exception %q", path, l)
		}
	}
	return out, nil
}

// OwnerOK reports whether the exceptions file is owned by root. A variable only so tests (not running as root) can accept
// their own uid.
var OwnerOK = func(fi os.FileInfo) bool {
	st, ok := fi.Sys().(*syscall.Stat_t)
	return ok && st.Uid == 0
}

// Norm normalizes a module name (the kernel treats - and _ alike).
func Norm(s string) string { return strings.ReplaceAll(s, "-", "_") }

// Loaded returns the set of module names in a /proc/modules file.
func Loaded(procModules string) (map[string]bool, error) {
	data, err := os.ReadFile(procModules)
	if err != nil {
		return nil, err
	}
	out := map[string]bool{}
	for _, l := range strings.Split(string(data), "\n") {
		if f := strings.Fields(l); len(f) > 0 {
			out[Norm(f[0])] = true
		}
	}
	return out, nil
}

// BuiltIn returns the set of module names in a modules.builtin file (lines like kernel/net/vmw_vsock/vsock.ko).
func BuiltIn(path string) (map[string]bool, error) {
	data, err := os.ReadFile(path)
	if err != nil {
		return nil, err
	}
	out := map[string]bool{}
	for _, l := range strings.Split(string(data), "\n") {
		l = strings.TrimSpace(l)
		if l == "" {
			continue
		}
		if i := strings.LastIndex(l, "/"); i >= 0 {
			l = l[i+1:]
		}
		for _, ext := range []string{".zst", ".xz", ".gz", ".ko"} {
			l = strings.TrimSuffix(l, ext)
		}
		out[Norm(l)] = true
	}
	return out, nil
}
