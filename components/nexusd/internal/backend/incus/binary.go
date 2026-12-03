package incus

import (
	"context"
	"fmt"
	"path"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Binary apps (runtime "binary"): a prebuilt release program as a long-running systemd unit inside the project cell.
//
// Layout in the cell:
//
//	/srv/project/.releases/<service>/<rev>/        the unpacked release (one directory per deploy, like Node apps)
//	/srv/project/.releases/<service>/current       symlink to the live revision
//	/srv/project/data/<service>/                   persistent data directory: survives revisions, is the only writable path
//	                                               of the unit (ReadWritePaths), working directory and HOME of the program
//
// Supply chain and safety (every point is a fixed argument vector, there is no shell and nexusd starts nothing on the host):
//   - the download runs INSIDE the cell as the unprivileged user `project` (curl, `--proto =https`, redirects https only, size and
//     time limits); the cell's egress rules decide what it can reach, like for npm and git. Nothing is fetched by the host.
//   - the SHA-256 from the contract is checked BEFORE anything is unpacked or made executable: `sha256sum -- <file>` runs as `project`
//     with a fixed argv and nexusd compares the printed digest with the pinned one; a mismatch deletes the download and fails with
//     args.invalid. No sum file is written: root never writes below /srv/project (see below).
//   - root never creates, chowns or writes anything below the project-writable tree: `project` could plant a symlink there
//     (/srv/project/data -> /etc) and a root `install -o`/putFile would follow it. Directories are created AS `project` and checked
//     (not a symlink, owned by project); only /etc/systemd/system and the root-owned env directory are written as root.
//   - the unit runs as `project` with NoNewPrivileges, ProtectSystem=strict (only the data directory is writable), PrivateTmp,
//     ProtectHome, no devices, and sees of /srv/project only its own release directory (read-only) and its data directory
//     (TemporaryFileSystem + bind), so it cannot read the .env or wp-config.php of other services; ExecStart is the entrypoint plus `args` as quoted argv words (systemd quoting, `%` and `$` escaped),
//     never a command line.
//   - deploy order as for Node apps (N10): candidate on another port, verify, atomic symlink switch, verify the live port, restore
//     the previous revision on failure. A program that cannot run twice at the same time (own ports, exclusive data) sets
//     exclusiveVolume: the candidate is skipped and the live unit is replaced directly.
//
// auf echtem Host ungetestet: only the mock (see binary_test.go).

const (
	dataRoot       = projectRoot + "/data"
	binaryDepsMark = "/var/lib/opennexus/rt-binary"
	binaryDownload = ".download"
	// binaryMaxBytes bounds the download (curl --max-filesize).
	binaryMaxBytes = "2G"
)

// systemdWord quotes one argv word for a unit's ExecStart: double quotes, with backslash, quote, `%` (specifier) and `$` (variable
// substitution) escaped. Control characters are refused by ops.BinaryDeploy.Validate.
func systemdWord(s string) string {
	r := strings.NewReplacer(`\`, `\\`, `"`, `\"`, `%`, `%%`, `$`, `$$`)
	return `"` + r.Replace(s) + `"`
}

// binaryUnitFile renders the unit of one binary revision. exe is the absolute path of the entrypoint.
//
// Of /srv/project the unit sees only the release directory of this service (read-only; the `current` symlink and the revisions
// below it resolve at the same path) and its data directory (writable). MemoryDenyWriteExecute stays OFF (JVM programs need it).
// DNS: /etc (resolv.conf) and /run (systemd-resolved stub) are not hidden, AF_UNIX and AF_NETLINK stay allowed. The unit waits for
// network-online.target: a program that reads resolv.conf once at start (Rust resolvers) must not start before DHCP has set it.
func binaryUnitFile(service, exe string, args []string, port int) string {
	data := dataRoot + "/" + service
	releases := projectRoot + "/.releases/" + service
	words := []string{exe}
	words = append(words, args...)
	for i := range words {
		words[i] = systemdWord(words[i])
	}
	return fmt.Sprintf(`[Unit]
Description=OpenNexus workload %s
Wants=network-online.target
After=network-online.target

[Service]
User=project
Group=project
WorkingDirectory=%s
EnvironmentFile=-%s/%s.env
Environment=PORT=%d
Environment=HOME=%s
Environment=NEXUS_DATA_DIR=%s
ExecStart=%s
Restart=on-failure
RestartSec=2
NoNewPrivileges=true
PrivateTmp=true
PrivateDevices=true
ProtectSystem=strict
ProtectHome=true
ProtectKernelTunables=true
ProtectKernelModules=true
ProtectControlGroups=true
ProtectKernelLogs=true
ProtectClock=true
ProtectHostname=true
ProtectProc=invisible
RestrictSUIDSGID=true
RestrictNamespaces=yes
LockPersonality=yes
RestrictAddressFamilies=AF_INET AF_INET6 AF_UNIX AF_NETLINK
SystemCallFilter=@system-service
UMask=0077
TemporaryFileSystem=%s
BindReadOnlyPaths=%s
BindPaths=%s
ReadWritePaths=%s

[Install]
WantedBy=multi-user.target
`, service, data, envDir, service, port, data, data, strings.Join(words, " "), projectRoot, releases, data, data)
}

// fetchBinary downloads the release into relDir, verifies the SHA-256 and unpacks it; returns the absolute entrypoint path.
func (b *Backend) fetchBinary(ctx context.Context, cell, relDir string, bin ops.BinaryDeploy) (string, error) {
	dl := relDir + "/" + binaryDownload
	cleanup := func() { _, _ = b.exec(ctx, cell, []string{"/usr/bin/rm", "-rf", "--", dl}, asProject) }
	run := func(argv ...string) error { _, err := b.run(ctx, cell, argv, asProject); return err }
	if err := b.projectDirs(ctx, cell, "0755", true, projectRoot+"/.releases", path.Dir(relDir), relDir); err != nil {
		return "", err
	}
	if err := run("/usr/bin/curl", "-q", "--globoff", "--fail", "--silent", "--show-error", "--location", "--proto", "=https", "--proto-redir", "=https", "--tlsv1.2",
		"--max-filesize", binaryMaxBytes, "--max-time", "900", "--output", dl, bin.URL); err != nil {
		cleanup()
		return "", err
	}
	// the digest is computed in the cell as `project` (fixed argv) and compared here: a mismatch stops before anything is unpacked
	// or executable, and no file is written by root into the project-writable release directory
	r, err := b.run(ctx, cell, []string{usrBin + "sha256sum", "--", dl}, asProject)
	if fields := strings.Fields(string(r.Stdout)); err != nil || len(fields) == 0 || fields[0] != bin.SHA256 {
		cleanup()
		return "", ops.Errorf(ops.CodeArgsInvalid, "binary download does not match the SHA-256 of the contract")
	}
	entry := relDir + "/" + bin.EntryPath()
	var unpack []string
	switch bin.ArchiveKind() {
	case "tar.gz":
		unpack = []string{"/usr/bin/tar", "--extract", "--gzip", "--file", dl, "--directory", relDir, "--no-same-owner", "--no-same-permissions"}
	case "zip":
		unpack = []string{"/usr/bin/unzip", "-q", "-o", dl, "-d", relDir}
	default:
		unpack = []string{"/usr/bin/mv", "-T", dl, entry}
	}
	if err := run(unpack...); err != nil {
		cleanup()
		return "", err
	}
	cleanup()
	// the entrypoint must be a real file below the revision (an archive can carry symlinks)
	r, err = b.run(ctx, cell, []string{"/usr/bin/readlink", "-f", "--", entry}, asProject)
	if err != nil {
		return "", err
	}
	if !strings.HasPrefix(strings.TrimSpace(string(r.Stdout)), relDir+"/") || !b.test(ctx, cell, "-f", entry) {
		return "", ops.Errorf(ops.CodeArgsInvalid, "binary.entrypoint %q is not a file inside the release", bin.EntryPath())
	}
	if err := run("/usr/bin/chmod", "0755", "--", entry); err != nil {
		return "", err
	}
	return entry, nil
}

// projectDirs creates directories below the project tree AS the project user (never as root: root would follow a symlink the project
// user planted) and sets their mode by chmod as `project`. With check, each one is then verified: a real directory (no symlink)
// owned by the project user.
func (b *Backend) projectDirs(ctx context.Context, cell, mode string, check bool, dirs ...string) error {
	if _, err := b.run(ctx, cell, append([]string{"/usr/bin/mkdir", "-p", "--"}, dirs...), asProject); err != nil {
		return err
	}
	for _, d := range dirs {
		if _, err := b.run(ctx, cell, []string{"/usr/bin/chmod", mode, "--", d}, asProject); err != nil {
			return err
		}
		if !check {
			continue
		}
		for _, chk := range [][]string{{"!", "-L", d}, {"-d", d}, {"-O", d}} {
			if _, err := b.run(ctx, cell, append([]string{"/usr/bin/test"}, chk...), asProject); err != nil {
				return ops.Errorf(ops.CodeArgsInvalid, "%s is not a plain directory of the project user", d)
			}
		}
	}
	return nil
}

func (b *Backend) deployBinary(ctx context.Context, in instance, a ops.DeployArgs, hc ops.HealthCheck) (ops.DeployResult, error) {
	cell, svc, port, bin := a.Cell, a.Service, *a.Port, *a.Binary
	hc.TLS = bin.TLS
	if err := b.ensureBase(ctx, cell); err != nil {
		return ops.DeployResult{}, err
	}
	if err := b.apt(ctx, cell, binaryDepsMark, "curl", "ca-certificates", "unzip"); err != nil {
		return ops.DeployResult{}, err
	}
	envBody, err := envFile(a.Env)
	if err != nil {
		return ops.DeployResult{}, err
	}
	rev := newRevision()
	base := projectRoot + "/.releases/" + svc
	relDir := base + "/" + rev
	current := base + "/current"
	if _, err := b.fetchBinary(ctx, cell, relDir, bin); err != nil {
		return ops.DeployResult{}, err
	}
	rel := bin.EntryPath()
	if err := b.projectDirs(ctx, cell, "0750", true, dataRoot, dataRoot+"/"+svc); err != nil {
		return ops.DeployResult{}, err
	}
	if err := b.putFile(ctx, cell, envDir+"/"+svc+".env", []byte(envBody), "0600", 0, 0); err != nil {
		return ops.DeployResult{}, err
	}
	unit := unitName(svc)
	unitPath := "/etc/systemd/system/" + unit
	sc := func(args ...string) error {
		_, err := b.run(ctx, cell, append([]string{"/usr/bin/systemctl"}, args...), execOpts{})
		return err
	}
	// The live unit (entrypoint and args of the new release) is written only at the switch; the previous one is kept so a
	// rollback restores the release AND its start command (a failed candidate leaves the live unit untouched).
	var prevUnit []byte
	if r, err := b.exec(ctx, cell, []string{"/usr/bin/cat", "--", unitPath}, execOpts{}); err == nil && r.Code == 0 {
		prevUnit = r.Stdout
	}
	prev := ""
	if r, _ := b.exec(ctx, cell, []string{"/usr/bin/readlink", current}, execOpts{}); r.Code == 0 {
		prev = strings.TrimSpace(string(r.Stdout))
	}
	m := svcMeta{Kind: "app", Runtime: "binary", Label: a.Label, Port: port, Revision: rev, Units: []string{unit},
		HealthPath: hc.Path, HealthCode: hc.ExpectedStatus}
	fail := func(observed int) (ops.DeployResult, error) {
		if old, had := b.meta(in, svc); had {
			m = old
		}
		if err := b.saveMeta(ctx, cell, svc, m); err != nil {
			return ops.DeployResult{}, err
		}
		return ops.DeployResult{Revision: m.Revision, Outcome: "rolled_back", Verified: false, ObservedFor: observed}, nil
	}
	// 1. candidate next to the live revision (skipped for programs that cannot run twice)
	if !a.ExclusiveVolume {
		cand := svc + "-cand"
		candPort := 40000 + port%20000
		if candPort == port {
			candPort++
		}
		if err := b.putFile(ctx, cell, "/etc/systemd/system/"+cand+".service", []byte(binaryUnitFile(svc, relDir+"/"+rel, bin.Args, candPort)), "0644", 0, 0); err != nil {
			return ops.DeployResult{}, err
		}
		if err := sc("daemon-reload"); err != nil {
			return ops.DeployResult{}, err
		}
		_ = sc("start", cand+".service")
		ok, observed := b.verify(ctx, in.Config[keyIP], candPort, hc, b.wait, hc.ObserveSeconds)
		_, _ = b.exec(ctx, cell, []string{"/usr/bin/systemctl", "stop", cand + ".service"}, execOpts{})
		_, _ = b.exec(ctx, cell, []string{"/usr/bin/rm", "-f", "--", "/etc/systemd/system/" + cand + ".service"}, execOpts{})
		_, _ = b.exec(ctx, cell, []string{"/usr/bin/systemctl", "daemon-reload"}, execOpts{})
		if !ok {
			return fail(observed)
		}
	}
	// 2. switch and verify the live port. Every failure from here on (also a failing write, daemon-reload, enable or restart)
	// goes through the same rollback: previous link and unit restored, previous release restarted (or the stopped unit left stopped).
	rollback := func(observed int) (ops.DeployResult, error) {
		if prev != "" {
			_ = b.relink(ctx, cell, current, prev)
			if prevUnit != nil {
				_ = b.putFile(ctx, cell, unitPath, prevUnit, "0644", 0, 0)
				_, _ = b.exec(ctx, cell, []string{"/usr/bin/systemctl", "daemon-reload"}, execOpts{})
			}
			_, _ = b.exec(ctx, cell, []string{"/usr/bin/systemctl", "restart", unit}, execOpts{})
		} else {
			_, _ = b.exec(ctx, cell, []string{"/usr/bin/systemctl", "stop", unit}, execOpts{})
		}
		return fail(observed)
	}
	if a.ExclusiveVolume {
		_, _ = b.exec(ctx, cell, []string{"/usr/bin/systemctl", "stop", unit}, execOpts{})
	}
	if err := b.relink(ctx, cell, current, relDir); err != nil {
		return rollback(0)
	}
	if err := b.putFile(ctx, cell, unitPath, []byte(binaryUnitFile(svc, current+"/"+rel, bin.Args, port)), "0644", 0, 0); err != nil {
		return rollback(0)
	}
	for _, step := range [][]string{{"daemon-reload"}, {"enable", unit}, {"restart", unit}} {
		if err := sc(step...); err != nil {
			return rollback(0)
		}
	}
	ok, observed := b.verify(ctx, in.Config[keyIP], port, hc, b.wait, 0)
	if !ok {
		return rollback(observed)
	}
	m.StartedAt = time.Now().UTC().Format(time.RFC3339)
	if err := b.saveMeta(ctx, cell, svc, m); err != nil {
		return ops.DeployResult{}, err
	}
	return ops.DeployResult{Revision: rev, Outcome: "switched", Verified: true, ObservedFor: hc.ObserveSeconds, Restarts: b.restarts(ctx, cell, unit)}, nil
}
