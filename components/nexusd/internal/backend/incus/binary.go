package incus

import (
	"context"
	"fmt"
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
//   - the SHA-256 from the contract is checked with `sha256sum --check` BEFORE anything is unpacked or made executable; a mismatch
//     deletes the download and fails with args.invalid.
//   - the unit runs as `project` with NoNewPrivileges, ProtectSystem=strict (only the data directory is writable), PrivateTmp,
//     ProtectHome, no devices; ExecStart is the entrypoint plus `args` as quoted argv words (systemd quoting, `%` and `$` escaped),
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
func binaryUnitFile(service, exe string, args []string, port int) string {
	data := dataRoot + "/" + service
	words := []string{exe}
	words = append(words, args...)
	for i := range words {
		words[i] = systemdWord(words[i])
	}
	return fmt.Sprintf(`[Unit]
Description=OpenNexus workload %s
After=network.target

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
RestrictSUIDSGID=true
ReadWritePaths=%s

[Install]
WantedBy=multi-user.target
`, service, data, envDir, service, port, data, data, strings.Join(words, " "), data)
}

// fetchBinary downloads the release into relDir, verifies the SHA-256 and unpacks it; returns the absolute entrypoint path.
func (b *Backend) fetchBinary(ctx context.Context, cell, relDir string, bin ops.BinaryDeploy) (string, error) {
	dl := relDir + "/" + binaryDownload
	sums := dl + ".sha256"
	cleanup := func() { _, _ = b.exec(ctx, cell, []string{"/usr/bin/rm", "-rf", "--", dl, sums}, asProject) }
	run := func(argv ...string) error { _, err := b.run(ctx, cell, argv, asProject); return err }
	if err := run("/usr/bin/mkdir", "-p", relDir); err != nil {
		return "", err
	}
	if err := run("/usr/bin/curl", "--fail", "--silent", "--show-error", "--location", "--proto", "=https", "--proto-redir", "=https", "--tlsv1.2",
		"--max-filesize", binaryMaxBytes, "--max-time", "900", "--output", dl, bin.URL); err != nil {
		cleanup()
		return "", err
	}
	// the sum file is written by nexusd (root) and checked by sha256sum: a mismatch stops here, nothing is unpacked or executable
	if err := b.putFile(ctx, cell, sums, []byte(bin.SHA256+"  "+dl+"\n"), "0644", 0, 0); err != nil {
		cleanup()
		return "", err
	}
	if _, err := b.run(ctx, cell, []string{usrBin + "sha256sum", "--check", "--strict", "--status", sums}, asProject); err != nil {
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
	r, err := b.run(ctx, cell, []string{"/usr/bin/readlink", "-f", "--", entry}, asProject)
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
	if _, err := b.run(ctx, cell, []string{"/usr/bin/install", "-d", "-o", "project", "-g", "project", "-m", "0750", dataRoot, dataRoot + "/" + svc}, execOpts{}); err != nil {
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
	// 2. switch and verify the live port
	if a.ExclusiveVolume {
		_, _ = b.exec(ctx, cell, []string{"/usr/bin/systemctl", "stop", unit}, execOpts{})
	}
	if err := b.relink(ctx, cell, current, relDir); err != nil {
		return ops.DeployResult{}, err
	}
	if err := b.putFile(ctx, cell, unitPath, []byte(binaryUnitFile(svc, current+"/"+rel, bin.Args, port)), "0644", 0, 0); err != nil {
		return ops.DeployResult{}, err
	}
	if err := sc("daemon-reload"); err != nil {
		return ops.DeployResult{}, err
	}
	if err := sc("enable", unit); err != nil {
		return ops.DeployResult{}, err
	}
	if err := sc("restart", unit); err != nil {
		return ops.DeployResult{}, err
	}
	ok, observed := b.verify(ctx, in.Config[keyIP], port, hc, b.wait, 0)
	if !ok {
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
	m.StartedAt = time.Now().UTC().Format(time.RFC3339)
	if err := b.saveMeta(ctx, cell, svc, m); err != nil {
		return ops.DeployResult{}, err
	}
	return ops.DeployResult{Revision: rev, Outcome: "switched", Verified: true, ObservedFor: hc.ObserveSeconds, Restarts: b.restarts(ctx, cell, unit)}, nil
}
