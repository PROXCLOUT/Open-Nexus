// Package hostexec is the ONLY place in nexusd that may start a host process
// (reviewed exception to the N4 "no os/exec" build test, see
// internal/nosh). It is an allowlist: a call names an exact binary and an
// argv that must match one of a few fixed shapes (literal words or a
// narrow regular expression per position). There is no shell, the
// environment is replaced by a fixed one, stdin is data only.
//
// Why exec at all: nexusd's own nftables table and the cloudflared restart
// and "cloudflared --version" are the only host actions that have no stable stdlib API (nftables
// would need a netlink implementation; D-Bus would need a client library).
// Everything inside cells goes through the Incus REST API, never through
// this package.
package hostexec

import (
	"context"
	"errors"
	"fmt"
	"regexp"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/installer"
)

// Runner runs an allowlisted host command. Tests use a recording fake.
type Runner interface {
	Run(ctx context.Context, bin string, args []string, stdin []byte) (stdout []byte, err error)
}

// Nft and Systemctl are the only allowlisted binaries.
const (
	Nft         = "/usr/sbin/nft"
	Systemctl   = "/usr/bin/systemctl"
	Cloudflared = "/usr/bin/cloudflared"
	// Conntrack deletes the tracked flows of a closed service port (port.delete), nothing else.
	Conntrack = "/usr/sbin/conntrack"
	// Sysupdate is systemd's A/B updater of the OpenNexus OS image (system.update.apply).
	Sysupdate = "/usr/lib/systemd/systemd-sysupdate"
)

// Unit is the cloudflared service installed by scripts/host-setup.sh.
const Unit = "cloudflared.service"

// pos is one argv position: a literal, or a regular expression (anchored).
type pos struct {
	lit string
	re  *regexp.Regexp
}

func lit(s string) pos { return pos{lit: s} }

func (p pos) match(a string) bool {
	if p.re != nil {
		return p.re.MatchString(a)
	}
	return p.lit == a
}

// allow maps a binary to its permitted argv shapes.
var allow = map[string][][]pos{
	Nft: {
		{lit("-f"), lit("-")},                                        // apply a script from stdin (generated from typed values only)
		{lit("-c"), lit("-f"), lit("-")},                             // dry check
		{lit("list"), lit("table"), lit("inet"), lit("opennexus")},   // read back
		{lit("list"), lit("ruleset")},                                // read only
		{lit("delete"), lit("table"), lit("inet"), lit("opennexus")}, // uninstall
	},
	Systemctl: {
		{pos{re: regexp.MustCompile(`^(restart|start|stop|enable|disable|is-active)$`)}, lit(Unit)},
		{lit("--no-block"), lit("restart"), lit(Unit)}, // restart without waiting (the request may itself run through the tunnel)
		{lit("daemon-reload")},
	},
	Cloudflared: {
		{lit("--version")},
	},
	// Only "-D -p tcp|udp --orig-port-dst <port> --mark 0x6f6e": delete the flows of ONE port that carry the mark of
	// nexusd's port table (backend/incus/ports.go portsMark). No listing, no flush, no other filter.
	Conntrack: {
		{lit("-D"), lit("-p"), pos{re: regexp.MustCompile(`^(tcp|udp)$`)}, lit("--orig-port-dst"),
			pos{re: regexp.MustCompile(`^([1-9][0-9]{0,3}|[1-5][0-9]{4}|6[0-4][0-9]{3}|65[0-4][0-9]{2}|655[0-2][0-9]|6553[0-5])$`)},
			lit("--mark"), lit("0x6f6e")},
	},
	// Only "update <x.y.z>": the next version into the free slot, verified against the signed channel (Verify=yes in
	// the transfer files). No --reboot: the reboot is a separate, announced step (the result says rebootRequired),
	// and no other verb (vacuum, pending, reboot) is reachable.
	Sysupdate: {
		{lit("update"), pos{re: regexp.MustCompile(`^[0-9]{1,4}\.[0-9]{1,4}\.[0-9]{1,4}$`)}},
	},
}

// ErrNotAllowed is returned for every call outside the allowlist.
var ErrNotAllowed = errors.New("hostexec: command not on the allowlist")

// Check reports whether bin with args is allowed.
func Check(bin string, args []string) error {
	if bin == Restic {
		return CheckRestic(args)
	}
	if bin == SSHKeyscan {
		if len(args) == 7 && args[0] == "-p" && rePort.MatchString(args[1]) && args[2] == "-t" && args[3] == "ed25519,ecdsa,rsa" && args[4] == "-T" && args[5] == "10" && reHost.MatchString(args[6]) {
			return nil
		}
		return fmt.Errorf("%w: %s %v", ErrNotAllowed, bin, args)
	}
	if bin == SSHKeygen || bin == SystemdRun || IsInstallerScript(bin) {
		return checkInstaller(bin, args)
	}
	if bin == Systemctl && len(args) == 2 && args[0] == "is-active" && args[1] == installer.Unit() {
		return nil // installer mode: is the update unit still running
	}
	for _, shape := range allow[bin] {
		if len(shape) != len(args) {
			continue
		}
		ok := true
		for i, p := range shape {
			if !p.match(args[i]) {
				ok = false
				break
			}
		}
		if ok {
			return nil
		}
	}
	return fmt.Errorf("%w: %s %v", ErrNotAllowed, bin, args)
}
