package hostexec

import (
	"fmt"
	"path"
	"regexp"
	"strings"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/installer"
)

// Installer mode of system.update.apply (backend/incus/instupdate.go). Four narrow forms, nothing else:
//
//	ssh-keygen -Y verify -f <dir>/allowed_signers -I release@opennexus -n opennexus-release -s <dir>/SHA256SUMS.sig
//	    (stdin: the downloaded SHA256SUMS; <dir> is <UpdateRoot>/<v> for nexusd, RunRoot for `nexusd update-run`)
//	systemctl is-active opennexus-update.service
//	systemd-run --unit=opennexus-update --collect --property=RuntimeDirectory=opennexus-update
//	    --property=RuntimeDirectoryMode=0700 --property=StateDirectory=opennexus-update
//	    --property=StateDirectoryMode=0755 --property=RuntimeMaxSec=2700 --description=<fixed> <nexusd> update-run <v>
//	<RunRoot>/install.sh <the recorded options> --version <v> --yes --lang en     (only by `nexusd update-run`, in the unit)
//
// <UpdateRoot> is nexusd's own (sandbox-writable, therefore untrusted) state directory, RunRoot the 0700 root
// RuntimeDirectory of the unit that nexusd cannot write; install.sh is only ever executed from RunRoot.
const (
	// SSHKeygen verifies the detached signature of SHA256SUMS.
	SSHKeygen = "/usr/bin/ssh-keygen"
	// SystemdRun starts the detached, transient update unit.
	SystemdRun = "/usr/bin/systemd-run"
)

// UpdateRoot is the work directory of installer mode; a variable only so tests can point it at a temporary directory.
var UpdateRoot = installer.UpdateRoot

// RunRoot is where update-run places the re-verified install.sh; a variable only for tests.
var RunRoot = installer.RunRoot

// StatusRoot is where update-run writes its result (root-only directory); a variable only for tests.
var StatusRoot = installer.StatusRoot

// Bash runs install.sh: the script is read, not executed as a file (RunRoot lies on /run, which Debian mounts noexec).
const Bash = "/bin/bash"

var (
	rePortNum = regexp.MustCompile(`^[0-9]{4,5}$`)
)

func notAllowed(bin string, args []string) error {
	return fmt.Errorf("%w: %s %v", ErrNotAllowed, bin, args)
}

func versionOf(v string) bool { return installer.ReVersion.MatchString(v) }

// updateFile reports whether p is <UpdateRoot>/<version>/<name> and returns the version.
func updateFile(p, name string) (string, bool) {
	if path.Base(p) != name || path.Clean(p) != p {
		return "", false
	}
	dir := path.Dir(p)
	v := path.Base(dir)
	return v, path.Dir(dir) == path.Clean(UpdateRoot) && versionOf(v)
}

// runFile reports whether p is <RunRoot>/<name>.
func runFile(p, name string) bool {
	return path.Clean(p) == p && p == path.Clean(RunRoot)+"/"+name
}

// checkInstaller covers the four forms above (bin is already known to be one of them by name).
func checkInstaller(bin string, args []string) error {
	switch {
	case bin == SSHKeygen:
		if len(args) == 10 && args[0] == "-Y" && args[1] == "verify" && args[2] == "-f" && args[4] == "-I" && args[5] == installer.Signer &&
			args[6] == "-n" && args[7] == installer.Namespace && args[8] == "-s" {
			v1, ok1 := updateFile(args[3], "allowed_signers")
			v2, ok2 := updateFile(args[9], "SHA256SUMS.sig")
			if ok1 && ok2 && v1 == v2 {
				return nil
			}
			if runFile(args[3], "allowed_signers") && runFile(args[9], "SHA256SUMS.sig") {
				return nil
			}
		}
	case bin == SystemdRun:
		if len(args) == 11 && versionOf(args[10]) && args[0] == "--unit="+installer.UnitName && args[1] == "--collect" &&
			args[2] == "--property=RuntimeDirectory=opennexus-update" && args[3] == "--property=RuntimeDirectoryMode=0700" &&
			args[4] == "--property=StateDirectory=opennexus-update" && args[5] == "--property=StateDirectoryMode=0755" &&
			args[6] == "--property=RuntimeMaxSec=2700" && args[7] == "--description=OpenNexus update "+args[10] &&
			args[8] == installer.NexusdBin && args[9] == "update-run" {
			return nil
		}
	default: // the re-verified install.sh itself
		if runFile(bin, "install.sh") && len(args) >= 5 && versionOf(args[len(args)-4]) && checkInstallerArgs(args, args[len(args)-4]) {
			return nil
		}
	}
	return notAllowed(bin, args)
}

// IsInstallerScript reports whether bin is <RunRoot>/install.sh.
func IsInstallerScript(bin string) bool { return runFile(bin, "install.sh") }

// checkInstallerArgs accepts exactly what installer.Conf.Args produces, in that order.
func checkInstallerArgs(a []string, version string) bool {
	take := func(flag string, re *regexp.Regexp) bool {
		if len(a) >= 2 && a[0] == flag && re.MatchString(a[1]) {
			a = a[2:]
			return true
		}
		return false
	}
	if !take("--domain", installer.ReDomain) {
		return false
	}
	if len(a) < 2 || a[0] != "--ingress" || (a[1] != "tunnel" && a[1] != "direct") {
		return false
	}
	direct := a[1] == "direct"
	a = a[2:]
	if direct && !take("--panel-port", rePortNum) {
		return false
	}
	if len(a) >= 1 && a[0] == "--approval-listen" {
		if !take("--approval-listen", installer.ReListen) || !take("--approval-origin", installer.ReOrigin) {
			return false
		}
	}
	if len(a) >= 1 && a[0] == "--allow-host-shell" {
		a = a[1:]
	}
	return strings.Join(a, " ") == "--version "+version+" --yes --lang en" && len(a) == 5
}
