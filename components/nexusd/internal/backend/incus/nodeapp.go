package incus

import (
	"context"
	"fmt"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/nodeapp"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Node.js apps of runtime "node" and uploaded archives (contracts/nexusd-ops.md, "Hochgeladene Node-Apps"). NOT TESTED ON A
// REAL HOST: only against the Incus mock.
//
// Layout per service (all below /srv/project/.releases/<service>, owned by `project`, denied to the file manager):
//
//	.incoming/<24 hex>.zip|.tar.gz   the staged archive (ticket upload of workload.upload.prepare)
//	.x-<rev>/                        extraction area, removed afterwards
//	<rev>/                           one release per deploy
//	current                          symlink to the live release
//
// Extraction decision (safer of the two options): the archive is listed INSIDE the cell with fixed argv (unzip -Z1/-Z, tar -t/-tv),
// the listing is judged in Go (package nodeapp: names, links, devices, setuid, entry count, declared sizes, ratio), and only then the
// same tool unpacks it as user `project` into a fresh directory; afterwards a `find` re-checks the result (no link, device, setuid
// file; size) and refuses it otherwise. Writing member by member through the Incus file API from the host would need 20000 API calls
// and its own zip/tar reader parsing untrusted data on the host with the daemon's privileges; the in-cell tools run as the
// unprivileged user inside the cell sandbox, which is the same boundary every other workload command already relies on.
// Residual risk: a header that lies about its size can unpack more than declared; the cell's disk quota bounds it and the
// post-check (`du`) removes the release. No os/exec on the host anywhere (rule N4).

const (
	incomingDir  = ".incoming"
	keepReleases = 3
	staleMinutes = 24 * 60
)

func relBase(svc string) string { return projectRoot + "/.releases/" + svc }

// nodeBinDir returns the directory with node, npm and npx for a major version, after installing the runtime in the cell.
// "20" is the Debian package; the other majors are the pinned tarballs of nodejs.org (nodetools.go).
func (b *Backend) nodeBinDir(ctx context.Context, cell, major string) (string, error) {
	if major == "" || major == nodeapp.DebianMajor {
		if err := b.apt(ctx, cell, "/var/lib/opennexus/rt-node", "nodejs", "npm"); err != nil {
			return "", err
		}
		return "/usr/bin", nil
	}
	rel, ok := ops.NodeToolsReleases[major]
	if !ok {
		return "", ops.Errorf(ops.CodeRuntimeVersionUnavailable, "node %s is not offered", major)
	}
	if err := b.installNodeTools(ctx, cell, major); err != nil {
		return "", err
	}
	return "/opt/opennexus/node-" + rel.Version + "/bin", nil
}

// WorkloadUploadPrepare issues the ticket for one archive in the staging directory of the service.
func (b *Backend) WorkloadUploadPrepare(ctx context.Context, a ops.UploadPrepareArgs) (ops.TicketResult, error) {
	if err := a.Validate(); err != nil { // the name becomes a path: do not rely on the caller having validated
		return ops.TicketResult{}, err
	}
	in, err := b.runningCell(ctx, a.Cell)
	if err != nil {
		return ops.TicketResult{}, err
	}
	if m, ok := b.meta(in, a.Service); ok && (m.Kind != "app" || m.Image != nil || m.Stack != nil) {
		return ops.TicketResult{}, ops.Errorf(ops.CodeArgsInvalid, "service '%s' is not an app that can take an upload", a.Service)
	}
	if err := b.ensureBase(ctx, a.Cell); err != nil {
		return ops.TicketResult{}, err
	}
	dir := relBase(a.Service) + "/" + incomingDir
	if err := b.projectDirs(ctx, a.Cell, "0755", true, projectRoot+"/.releases", relBase(a.Service), dir); err != nil {
		return ops.TicketResult{}, err
	}
	// uploads nobody deployed are removed after a day
	_, _ = b.exec(ctx, a.Cell, []string{"/usr/bin/find", dir, "-maxdepth", "1", "-type", "f", "-mmin", "+" + strconv.Itoa(staleMinutes), "-delete"}, asProject)
	t, exp, err := b.issue("upload", uploadTicket{cell: a.Cell, dir: dir, name: a.Name, max: a.MaxBytes, overwrite: true})
	return ops.TicketResult{Ticket: t, ExpiresAt: exp}, err
}

type stagedArchive struct {
	path, format string
	size         int64
	entries      []nodeapp.Entry
	files        []string
	strip        string
	pkg          []byte
	detection    nodeapp.Detection
}

// inspectStaged lists and judges the staged archive; nothing is unpacked.
func (b *Backend) inspectStaged(ctx context.Context, cell, svc, name string, l *ops.UploadLimits) (stagedArchive, error) {
	st := stagedArchive{path: relBase(svc) + "/" + incomingDir + "/" + name}
	st.format, _ = nodeapp.Format(name)
	r, err := b.exec(ctx, cell, []string{"/usr/bin/stat", "-c", "%s", "--", st.path}, asProject)
	if err != nil {
		return st, err
	}
	if r.Code != 0 {
		return st, ops.Errorf(ops.CodeUploadMissing, "the uploaded archive does not exist (any more)")
	}
	st.size, _ = strconv.ParseInt(strings.TrimSpace(string(r.Stdout)), 10, 64)
	var names, long []string
	if st.format == "zip" {
		names, long = []string{"/usr/bin/unzip", "-Z1", "--", st.path}, []string{"/usr/bin/unzip", "-Z", "--", st.path}
	} else {
		names, long = []string{"/usr/bin/tar", "-tzf", st.path}, []string{"/usr/bin/tar", "-tvzf", st.path}
	}
	nr, err := b.exec(ctx, cell, names, asProject)
	if err != nil {
		return st, err
	}
	if nr.Code != 0 {
		return st, ops.Errorf(ops.CodeFilesArchiveUnsafe, "the archive cannot be read")
	}
	lr, err := b.exec(ctx, cell, long, asProject)
	if err != nil {
		return st, err
	}
	if lr.Code != 0 {
		return st, ops.Errorf(ops.CodeFilesArchiveUnsafe, "the archive cannot be read")
	}
	if st.format == "zip" {
		st.entries, err = nodeapp.ParseZipListing(string(nr.Stdout), string(lr.Stdout))
	} else {
		st.entries, err = nodeapp.ParseTarListing(string(nr.Stdout), string(lr.Stdout))
	}
	if err == nil {
		err = nodeapp.Check(st.entries, st.size, limitsOf(l))
	}
	if err != nil {
		return st, ops.Errorf(ops.CodeFilesArchiveUnsafe, "%v", err)
	}
	st.strip = nodeapp.StripPrefix(st.entries)
	st.files = nodeapp.Files(st.entries)
	st.pkg = b.readPackageJSON(ctx, cell, st)
	st.detection = nodeapp.Detect(st.files, st.pkg)
	return st, nil
}

func limitsOf(l *ops.UploadLimits) nodeapp.Limits {
	if l == nil {
		return nodeapp.Limits{}
	}
	return nodeapp.Limits{MaxArchiveBytes: l.MaxArchiveBytes, MaxUnpackedBytes: l.MaxUnpackedBytes, MaxEntries: l.MaxEntries}
}

// readPackageJSON reads the member package.json (at most 1 MiB) with a fixed argv; names with glob characters are not looked up.
func (b *Backend) readPackageJSON(ctx context.Context, cell string, st stagedArchive) []byte {
	member := ""
	for _, e := range st.entries {
		c := nodeapp.Clean(e.Name)
		if st.strip != "" {
			c = strings.TrimPrefix(c, st.strip+"/")
		}
		if e.Kind == 'f' && c == "package.json" && e.Size <= 1<<20 {
			member = e.Name
			break
		}
	}
	if member == "" || strings.ContainsAny(member, "*?[]\\") {
		return nil
	}
	argv := []string{"/usr/bin/tar", "-xzOf", st.path, "--no-wildcards", "--", member}
	if st.format == "zip" {
		argv = []string{"/usr/bin/unzip", "-p", "--", st.path, member}
	}
	r, err := b.exec(ctx, cell, argv, asProject)
	if err != nil || r.Code != 0 || len(r.Stdout) > 1<<20 {
		return nil
	}
	return r.Stdout
}

// WorkloadUploadInspect reports what a staged archive holds.
func (b *Backend) WorkloadUploadInspect(ctx context.Context, a ops.UploadInspectArgs) (ops.UploadInspectResult, error) {
	if err := a.Validate(); err != nil {
		return ops.UploadInspectResult{}, err
	}
	if _, err := b.runningCell(ctx, a.Cell); err != nil {
		return ops.UploadInspectResult{}, err
	}
	st, err := b.inspectStaged(ctx, a.Cell, a.Service, a.Name, a.Limits)
	if err != nil {
		return ops.UploadInspectResult{}, err
	}
	var total int64
	for _, e := range st.entries {
		total += e.Size
	}
	d := st.detection
	cands := d.Candidates
	if cands == nil {
		cands = []string{}
	}
	return ops.UploadInspectResult{Format: st.format, Entries: len(st.entries), UnpackedBytes: total, ArchiveBytes: st.size, StripPrefix: st.strip,
		Start: d.Start, StartSource: d.Source, Candidates: cands, NodeHint: d.NodeHint, HasPackageJSON: d.HasPackageJSON, HasDependencies: d.HasDependencies}, nil
}

// unpackStaged unpacks the staged archive into relDir (a new directory) as user project and removes the staged file.
func (b *Backend) unpackStaged(ctx context.Context, cell, svc, rev, relDir string, st stagedArchive, u ops.UploadSource) error {
	base := relBase(svc)
	tmp := base + "/.x-" + rev
	cleanup := func() {
		_, _ = b.exec(context.WithoutCancel(ctx), cell, []string{"/usr/bin/rm", "-rf", "--", tmp, relDir}, asProject)
	}
	if u.SHA256 != "" {
		r, err := b.run(ctx, cell, []string{usrBin + "sha256sum", "--", st.path}, asProject)
		if f := strings.Fields(string(r.Stdout)); err != nil || len(f) == 0 || f[0] != u.SHA256 {
			return ops.Errorf(ops.CodeTransferIntegrity, "the uploaded archive does not match the SHA-256")
		}
	}
	if err := b.projectDirs(ctx, cell, "0755", true, projectRoot+"/.releases", base, tmp); err != nil {
		return err
	}
	unpack := []string{"/usr/bin/tar", "-xzf", st.path, "-C", tmp, "--no-same-owner", "--no-same-permissions"}
	if st.format == "zip" {
		unpack = []string{"/usr/bin/unzip", "-q", "-d", tmp, "--", st.path} // without -K: setuid and setgid bits are dropped
	}
	if _, err := b.run(ctx, cell, unpack, asProject); err != nil {
		cleanup()
		return err
	}
	// the result is checked again, whatever the listing said
	for _, chk := range [][]string{
		{"/usr/bin/find", tmp, "!", "-type", "f", "!", "-type", "d", "-print", "-quit"},
		{"/usr/bin/find", tmp, "-perm", "/6000", "-print", "-quit"},
	} {
		r, err := b.run(ctx, cell, chk, asProject)
		if err != nil {
			cleanup()
			return err
		}
		if strings.TrimSpace(string(r.Stdout)) != "" {
			cleanup()
			return ops.Errorf(ops.CodeFilesArchiveUnsafe, "the unpacked archive contains links, special files or setuid files")
		}
	}
	lim := limitsOf(u.Limits).Resolve()
	if r, err := b.run(ctx, cell, []string{"/usr/bin/du", "-sb", "--apparent-size", "--", tmp}, asProject); err != nil {
		cleanup()
		return err
	} else if n, _ := strconv.ParseInt(strings.Fields(string(r.Stdout) + " 0")[0], 10, 64); n > lim.MaxUnpackedBytes {
		cleanup()
		return ops.Errorf(ops.CodeFilesArchiveUnsafe, "the archive unpacked to more than %d bytes", lim.MaxUnpackedBytes)
	}
	_, _ = b.exec(ctx, cell, []string{"/usr/bin/rm", "-rf", "--", tmp + "/__MACOSX"}, asProject)
	src := tmp
	if st.strip != "" {
		src = tmp + "/" + st.strip
	}
	for _, argv := range [][]string{
		{"/usr/bin/mv", "-T", "--", src, relDir},
		{"/usr/bin/chmod", "-R", "u+rwX,go-w", "--", relDir},
		{"/usr/bin/rm", "-rf", "--", tmp},
		{"/usr/bin/rm", "-f", "--", st.path},
	} {
		if _, err := b.run(ctx, cell, argv, asProject); err != nil {
			cleanup()
			return err
		}
	}
	return nil
}

// nodeExecStart turns the start command into the ExecStart line: the program is replaced by its absolute path in binDir.
func nodeExecStart(binDir string, argv []string) string {
	prog := binDir + "/" + argv[0]
	if argv[0] == "sh" { // only `sh <script under /srv/project>`, see nodeapp.ValidateStackStart
		prog = scriptShell
	}
	out := append([]string{prog}, argv[1:]...)
	return strings.Join(out, " ")
}

// nodeUnitFile is the unit of a runtime node service. The environment file comes after Environment= in precedence, which is why
// the control plane never lets PORT into it (and nexusd refuses PORT in env for this runtime).
func nodeUnitFile(service, wd string, port int, nodeEnv, binDir string, argv []string) string {
	return fmt.Sprintf(`[Unit]
Description=OpenNexus workload %s
After=network.target

[Service]
User=project
Group=project
WorkingDirectory=%s
EnvironmentFile=-%s/%s.env
Environment=PORT=%d
Environment=NODE_ENV=%s
Environment=PATH=%s:/usr/local/bin:/usr/bin:/bin
ExecStart=%s
Restart=on-failure
RestartSec=2
LimitNOFILE=65536
NoNewPrivileges=true
PrivateTmp=true
ProtectSystem=full

[Install]
WantedBy=multi-user.target
`, service, wd, envDir, service, port, nodeEnv, binDir, nodeExecStart(binDir, argv))
}

// prune keeps the live release and the newest ones (keepReleases in total); older release directories are removed.
func (b *Backend) pruneReleases(ctx context.Context, cell, svc, live string) {
	base := relBase(svc)
	r, err := b.exec(ctx, cell, []string{"/usr/bin/find", base, "-mindepth", "1", "-maxdepth", "1", "-type", "d", "-name", "2*-*", "-printf", "%f\n"}, asProject)
	if err != nil || r.Code != 0 {
		return
	}
	var revs []string
	for _, l := range strings.Split(string(r.Stdout), "\n") {
		if l = strings.TrimSpace(l); l != "" {
			revs = append(revs, l)
		}
	}
	sort.Sort(sort.Reverse(sort.StringSlice(revs)))
	liveRev := live[strings.LastIndex(live, "/")+1:]
	for i, rev := range revs {
		if i < keepReleases || rev == liveRev {
			continue
		}
		_, _ = b.exec(ctx, cell, []string{"/usr/bin/rm", "-rf", "--", base + "/" + rev}, asProject)
	}
}

func (b *Backend) deployNodeRuntime(ctx context.Context, in instance, a ops.DeployArgs, hc ops.HealthCheck) (ops.DeployResult, error) {
	cell, svc, port := a.Cell, a.Service, *a.Port
	n := a.Node
	if n == nil {
		return ops.DeployResult{}, ops.Errorf(ops.CodeOpInvalid, "runtime node requires node")
	}
	if a.Source != nil && a.Source.Stack {
		return b.deployStackNode(ctx, in, a, hc)
	}
	if _, ok := a.Env.Flat["PORT"]; ok {
		return ops.DeployResult{}, ops.Errorf(ops.CodeArgsInvalid, "env must not set PORT: the platform sets it")
	}
	if err := b.ensureBase(ctx, cell); err != nil {
		return ops.DeployResult{}, err
	}
	binDir, err := b.nodeBinDir(ctx, cell, n.Version)
	if err != nil {
		return ops.DeployResult{}, err
	}
	envBody, err := envFile(a.Env)
	if err != nil {
		return ops.DeployResult{}, err
	}
	rev := newRevision()
	base := relBase(svc)
	relDir := base + "/" + rev
	current := base + "/current"
	start := n.StartCommand
	hasPkg, hasDeps := true, true
	lockfile := false
	if u := a.Source.Upload; u != nil {
		st, err := b.inspectStaged(ctx, cell, svc, u.Name, u.Limits)
		if err != nil {
			return ops.DeployResult{}, err
		}
		if len(start) == 0 {
			if len(st.detection.Start) == 0 {
				e := ops.Errorf(ops.CodeNodeStartUndetected, "no start command given and none found in the archive")
				e.Params = map[string]any{"candidates": st.detection.Candidates}
				return ops.DeployResult{}, e
			}
			start = st.detection.Start
		}
		hasPkg, hasDeps = st.detection.HasPackageJSON, st.detection.HasDependencies
		for _, f := range st.files {
			lockfile = lockfile || f == "package-lock.json"
		}
		if err := b.unpackStaged(ctx, cell, svc, rev, relDir, st, *u); err != nil {
			return ops.DeployResult{}, err
		}
	} else {
		if len(start) == 0 {
			return ops.DeployResult{}, ops.Errorf(ops.CodeArgsInvalid, "node.startCommand is required without an uploaded archive")
		}
		if err := b.fetchSource(ctx, cell, svc, relDir, *a.Source); err != nil {
			return ops.DeployResult{}, err
		}
		hasPkg = b.test(ctx, cell, "-f", relDir+"/package.json")
		hasDeps = hasPkg
		lockfile = b.test(ctx, cell, "-f", relDir+"/package-lock.json")
	}
	discard := func() {
		_, _ = b.exec(context.WithoutCancel(ctx), cell, []string{"/usr/bin/rm", "-rf", "--", relDir}, asProject)
	}
	wdRel := strings.Trim(n.WorkingDirectory, "/")
	if wdRel == "." {
		wdRel = ""
	}
	appDir := relDir
	liveWd := current
	if wdRel != "" {
		appDir, liveWd = relDir+"/"+wdRel, current+"/"+wdRel
	}
	if wdRel != "" && !b.test(ctx, cell, "-d", appDir) {
		discard()
		return ops.DeployResult{}, ops.Errorf(ops.CodeArgsInvalid, "workingDirectory %s does not exist in the app", wdRel)
	}
	if s := nodeapp.StartScript(start); s != "" && !b.test(ctx, cell, "-f", appDir+"/"+s) {
		discard()
		return ops.DeployResult{}, ops.Errorf(ops.CodeArgsInvalid, "the start script %s does not exist in the app", s)
	}
	// install: the given command, else npm only when there is something to install (prebuilt bundles have no dependencies)
	run := execOpts{User: projectUID, Group: projectUID, Cwd: appDir, Env: map[string]string{"HOME": "/home/project", "PATH": binDir + ":/usr/local/bin:/usr/bin:/bin"}}
	install := n.InstallCommand
	if len(install) == 0 && hasPkg && hasDeps {
		install = []string{"npm", "install", "--ignore-scripts", "--no-audit", "--no-fund"}
		if lockfile {
			install[1] = "ci"
		}
	}
	for _, cmd := range [][]string{install, n.BuildCommand} {
		if len(cmd) == 0 {
			continue
		}
		switch cmd[0] {
		case "node", "npm", "npx":
		default:
			discard()
			return ops.DeployResult{}, notImplemented("package manager " + cmd[0])
		}
		if _, err := b.run(ctx, cell, append([]string{binDir + "/" + cmd[0]}, cmd[1:]...), run); err != nil {
			discard()
			return ops.DeployResult{}, err
		}
	}
	if err := b.putFile(ctx, cell, envDir+"/"+svc+".env", []byte(envBody), "0600", 0, 0); err != nil {
		discard()
		return ops.DeployResult{}, err
	}
	nodeEnv := n.NodeEnv
	if nodeEnv == "" {
		nodeEnv = "production"
	}
	unit := unitName(svc)
	unitPath := "/etc/systemd/system/" + unit
	sc := func(args ...string) error {
		_, err := b.run(ctx, cell, append([]string{"/usr/bin/systemctl"}, args...), execOpts{})
		return err
	}
	// like binary apps: the live unit is written at the switch, the previous one is kept for the rollback (a new release may
	// have another start command or Node version)
	var prevUnit []byte
	if r, err := b.exec(ctx, cell, []string{"/usr/bin/cat", "--", unitPath}, execOpts{}); err == nil && r.Code == 0 {
		prevUnit = r.Stdout
	}
	prev := ""
	if r, _ := b.exec(ctx, cell, []string{"/usr/bin/readlink", current}, execOpts{}); r.Code == 0 {
		prev = strings.TrimSpace(string(r.Stdout))
	}
	m := svcMeta{Kind: "app", Runtime: "node", Label: a.Label, Port: port, Revision: rev, Units: []string{unit}, HealthPath: hc.Path, HealthCode: hc.ExpectedStatus}
	fail := func(observed int) (ops.DeployResult, error) {
		if old, had := b.meta(in, svc); had {
			m = old
		}
		if err := b.saveMeta(ctx, cell, svc, m); err != nil {
			return ops.DeployResult{}, err
		}
		discard() // a failed release is not kept (the previous one is)
		return ops.DeployResult{Revision: m.Revision, Outcome: "rolled_back", Verified: false, ObservedFor: observed}, nil
	}
	if !a.ExclusiveVolume {
		cand := svc + "-cand"
		candPort := 40000 + port%20000
		if candPort == port {
			candPort++
		}
		if err := b.putFile(ctx, cell, "/etc/systemd/system/"+cand+".service", []byte(nodeUnitFile(svc, appDir, candPort, nodeEnv, binDir, start)), "0644", 0, 0); err != nil {
			discard()
			return ops.DeployResult{}, err
		}
		if err := sc("daemon-reload"); err != nil {
			discard()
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
	if err := b.putFile(ctx, cell, unitPath, []byte(nodeUnitFile(svc, liveWd, port, nodeEnv, binDir, start)), "0644", 0, 0); err != nil {
		return rollback(0)
	}
	for _, step := range [][]string{{"daemon-reload"}, {"enable", unit}, {"restart", unit}} {
		if err := sc(step...); err != nil {
			return rollback(0)
		}
	}
	if ok, observed := b.verify(ctx, in.Config[keyIP], port, hc, b.wait, 0); !ok {
		return rollback(observed)
	}
	m.StartedAt = time.Now().UTC().Format(time.RFC3339)
	if err := b.saveMeta(ctx, cell, svc, m); err != nil {
		return ops.DeployResult{}, err
	}
	b.pruneReleases(ctx, cell, svc, relDir)
	return ops.DeployResult{Revision: rev, Outcome: "switched", Verified: true, ObservedFor: hc.ObserveSeconds, Restarts: b.restarts(ctx, cell, unit)}, nil
}
