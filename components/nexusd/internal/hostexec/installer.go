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
//	ssh-keygen -Y verify -f <root>/<v>/allowed_signers -I release@opennexus -n opennexus-release -s <root>/<v>/SHA256SUMS.sig
//	    (stdin: the downloaded SHA256SUMS; the same check scripts/install.sh makes)
//	systemctl is-active opennexus-update-<v>.service
//	systemd-run --unit=opennexus-update-<v> --collect --setenv=HOME=/root --description=<fixed> <nexusd> update-run <v>
//	<root>/<v>/install.sh <the recorded options> --version <v> --yes --lang en     (only by `nexusd update-run`, in the unit)
//
// <root> is UpdateRoot (nexusd's own state directory, 0700 root), <v> is n.n.n.
const (
	// SSHKeygen verifies the detached signature of SHA256SUMS.
	SSHKeygen = "/usr/bin/ssh-keygen"
	// SystemdRun starts the detached, transient update unit.
	SystemdRun = "/usr/bin/systemd-run"
)

// UpdateRoot is the work directory of installer mode; a variable only so tests can point it at a temporary directory.
var UpdateRoot = installer.UpdateRoot

var (
	reUpdateUnit = regexp.MustCompile(`^` + installer.UnitPrefix + `[0-9]{1,4}\.[0-9]{1,4}\.[0-9]{1,4}\.service$`)
	rePortNum    = regexp.MustCompile(`^[0-9]{4,5}$`)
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
		}
	case bin == SystemdRun:
		if len(args) == 7 && versionOf(args[6]) && args[0] == "--unit="+installer.UnitPrefix+args[6] && args[1] == "--collect" &&
			args[2] == "--setenv=HOME=/root" && args[3] == "--description=OpenNexus update "+args[6] && args[4] == installer.NexusdBin && args[5] == "update-run" {
			return nil
		}
	default: // the verified install.sh itself
		if v, ok := updateFile(bin, "install.sh"); ok && checkInstallerArgs(args, v) {
			return nil
		}
	}
	return notAllowed(bin, args)
}

// IsInstallerScript reports whether bin has the shape <UpdateRoot>/<version>/install.sh.
func IsInstallerScript(bin string) bool {
	_, ok := updateFile(bin, "install.sh")
	return ok
}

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
