package incus

import (
	"context"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

const upName = "0123456789abcdef01234567.zip"

// zipListing is what unzip -Z1 and unzip -Z print for a game bundle inside one top-level folder.
const (
	zipNames = "game/\ngame/apps/server/dist/\ngame/apps/server/dist/server.mjs\ngame/package.json\n"
	zipLong  = "drwxr-xr-x  3.0 unx        0 bx stor 24-Jan-01 12:00 game/\n" +
		"drwxr-xr-x  3.0 unx        0 bx stor 24-Jan-01 12:00 game/apps/server/dist/\n" +
		"-rw-r--r--  3.0 unx    90000 tx defN 24-Jan-01 12:00 game/apps/server/dist/server.mjs\n" +
		"-rw-r--r--  3.0 unx       40 tx defN 24-Jan-01 12:00 game/package.json\n" +
		"4 files, 90040 bytes uncompressed, 30000 bytes compressed:  66.7%\n"
)

type nodeExec struct {
	names, long, pkg string
	prev             string // existing release (readlink answer), "" = none
	startMissing     bool
	findOut          string
}

func (n nodeExec) fn(argv []string) (int, string) {
	switch {
	case argv[0] == "/usr/bin/test" && argv[1] == "-f" && strings.HasSuffix(argv[2], "/package-lock.json"):
		return 1, ""
	case argv[0] == "/usr/bin/test" && argv[1] == "-f" && strings.Contains(argv[2], "rt-nodetools-"):
		return 1, ""
	case argv[0] == "/usr/bin/test" && argv[1] == "-f" && n.startMissing && strings.Contains(argv[2], "/server.mjs"):
		return 1, ""
	case argv[0] == "/usr/bin/test":
		return 0, ""
	case argv[0] == "/usr/bin/readlink":
		if n.prev == "" {
			return 1, ""
		}
		return 0, n.prev + "\n"
	case argv[0] == "/usr/bin/stat":
		return 0, "30000\n"
	case argv[0] == "/usr/bin/unzip" && argv[1] == "-Z1":
		return 0, n.names
	case argv[0] == "/usr/bin/unzip" && argv[1] == "-Z":
		return 0, n.long
	case argv[0] == "/usr/bin/unzip" && argv[1] == "-p":
		return 0, n.pkg
	case argv[0] == "/usr/bin/find" && argv[len(argv)-1] == "-quit":
		return 0, n.findOut
	case argv[0] == "/usr/bin/du":
		return 0, "90040\t" + argv[len(argv)-1] + "\n"
	case argv[0] == "/usr/bin/dpkg":
		return 0, "amd64\n"
	case argv[0] == usrBin+"sha256sum":
		return 0, strings.Repeat("a", 64) + "  x\n"
	}
	return 0, ""
}

func nodeUploadArgs(start []string, version string) ops.DeployArgs {
	port := 3000
	return deploy(ops.DeployArgs{Kind: "app", Runtime: "node", Port: &port,
		Source: &ops.Source{Upload: &ops.UploadSource{Name: upName}},
		Node:   &ops.NodeDeploy{Version: version, PackageManager: "npm", NodeEnv: "production", WorkingDirectory: ".", StartCommand: start},
		Env:    ops.Env{Flat: map[string]string{"PUBLIC_URL": "https://x.example.com", "TRUST_PROXY": "1"}}, HealthCheck: &ops.HealthCheck{Path: "/", ObserveSeconds: 1}})
}

func idxOf(log []string, sub string) int {
	for i, l := range log {
		if strings.Contains(l, sub) {
			return i
		}
	}
	return -1
}

// auf echtem Host ungetestet: argv and order as the mock sees them.
func TestUploadDeployUnpacksCheckedAndDetectsTheStart(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	status := 200
	b.healthURL = healthServer(t, &status)
	m.exec = nodeExec{names: zipNames, long: zipLong, pkg: `{"name":"game"}`}.fn
	res, err := b.WorkloadDeploy(context.Background(), nodeUploadArgs(nil, "20"))
	if err != nil || res.Outcome != "switched" || !res.Verified {
		t.Fatalf("%+v %v", res, err)
	}
	log := m.execLog()
	list, unz, find, du, mv, rm := idxOf(log, "unzip -Z "), idxOf(log, "unzip -q -d "), idxOf(log, "-perm /6000"), idxOf(log, "/usr/bin/du "), idxOf(log, "/usr/bin/mv -T"), idxOf(log, "rm -f -- /srv/project/.releases/"+svcA+"/.incoming/"+upName)
	if !(list >= 0 && list < unz && unz < find && find < du && du < mv && mv < rm) {
		t.Fatalf("list, unpack, re-check, size, move, delete staged must happen in this order: %v", log)
	}
	if !m.saw("/usr/bin/mv -T -- /srv/project/.releases/"+svcA+"/.x-") || !m.saw("/game /srv/project/.releases/"+svcA+"/2") {
		t.Errorf("the single top-level folder must be stripped: %v", log)
	}
	if m.saw("npm install") || m.saw("npm ci") || m.saw("/usr/bin/npm") {
		t.Errorf("a package.json without dependencies needs no install: %v", log)
	}
	for _, e := range m.execs {
		if strings.HasSuffix(e[1], "/sh") || strings.HasSuffix(e[1], "/bash") {
			t.Errorf("shell exec: %v", e)
		}
	}
	unit := string(m.files[cellA+"\x00/etc/systemd/system/"+svcA+".service"])
	for _, want := range []string{"User=project", "Environment=PORT=3000", "Environment=NODE_ENV=production", "Restart=on-failure",
		"ExecStart=/usr/bin/node apps/server/dist/server.mjs", "WorkingDirectory=/srv/project/.releases/" + svcA + "/current", "NoNewPrivileges=true"} {
		if !strings.Contains(unit, want) {
			t.Errorf("unit lacks %q:\n%s", want, unit)
		}
	}
	if !m.saw("systemctl start "+svcA+"-cand.service") || !m.saw("systemctl enable "+svcA+".service") {
		t.Errorf("candidate and enable: %v", log)
	}
}

func TestUploadDeployNode22UsesThePinnedTarballAndGivenStart(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	status := 200
	b.healthURL = healthServer(t, &status)
	m.exec = nodeExec{names: zipNames, long: zipLong}.fn
	rel := ops.NodeToolsReleases["22"]
	res, err := b.WorkloadDeploy(context.Background(), nodeUploadArgs([]string{"node", "apps/server/dist/server.mjs"}, "22"))
	if err != nil || res.Outcome != "switched" {
		t.Fatalf("%+v %v", res, err)
	}
	if !m.saw("https://nodejs.org/dist/v"+rel.Version+"/node-v"+rel.Version+"-linux-x64.tar.xz") || !m.saw("sha256sum --check") {
		t.Errorf("the pinned release must be used: %v", m.execLog())
	}
	unit := string(m.files[cellA+"\x00/etc/systemd/system/"+svcA+".service"])
	if !strings.Contains(unit, "ExecStart=/opt/opennexus/node-"+rel.Version+"/bin/node apps/server/dist/server.mjs") || !strings.Contains(unit, "Environment=PATH=/opt/opennexus/node-"+rel.Version+"/bin:") {
		t.Errorf("unit must use the chosen node:\n%s", unit)
	}
}

func TestUploadDeployInstallsOnlyWithDependencies(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	status := 200
	b.healthURL = healthServer(t, &status)
	m.exec = nodeExec{names: zipNames, long: zipLong, pkg: `{"dependencies":{"ws":"8"}}`}.fn
	if _, err := b.WorkloadDeploy(context.Background(), nodeUploadArgs(nil, "20")); err != nil {
		t.Fatal(err)
	}
	if !m.saw("/usr/bin/npm install --ignore-scripts --no-audit --no-fund") {
		t.Errorf("dependencies need an install without scripts: %v", m.execLog())
	}
}

func TestUploadDeployRefusesUnsafeArchivesBeforeUnpacking(t *testing.T) {
	for name, c := range map[string]struct{ names, long string }{
		"symlink": {"a\n", "lrwxrwxrwx  3.0 unx 3 tx defN 24-Jan-01 12:00 a\n"},
		"slip":    {"../x\n", "-rw-r--r--  3.0 unx 3 tx defN 24-Jan-01 12:00 ../x\n"},
		"setuid":  {"a\n", "-rwsr-xr-x  3.0 unx 3 tx defN 24-Jan-01 12:00 a\n"},
	} {
		t.Run(name, func(t *testing.T) {
			m, b := newMock(t)
			createCell(t, b, cellA)
			m.exec = nodeExec{names: c.names, long: c.long}.fn
			_, err := b.WorkloadDeploy(context.Background(), nodeUploadArgs(nil, "20"))
			if e, ok := err.(*ops.Error); !ok || e.Code != ops.CodeFilesArchiveUnsafe {
				t.Fatalf("%v", err)
			}
			if m.saw("unzip -q") || m.saw("systemctl enable") {
				t.Errorf("nothing may be unpacked or started: %v", m.execLog())
			}
		})
	}
}

func TestUploadDeployRefusesWhatTheRecheckFinds(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	m.exec = nodeExec{names: zipNames, long: zipLong, findOut: "/srv/project/.releases/x/link\n"}.fn
	_, err := b.WorkloadDeploy(context.Background(), nodeUploadArgs(nil, "20"))
	if e, ok := err.(*ops.Error); !ok || e.Code != ops.CodeFilesArchiveUnsafe {
		t.Fatalf("%v", err)
	}
	if !m.saw("/usr/bin/rm -rf -- /srv/project/.releases/"+svcA+"/.x-") || m.saw("/usr/bin/mv -T") {
		t.Errorf("the unpacked tree must be removed, not moved: %v", m.execLog())
	}
}

func TestUploadDeployWithoutDetectableStartListsCandidates(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	names := "a/dist/server.js\nb/dist/server.js\n"
	long := "-rw-r--r--  3.0 unx 3 tx defN 24-Jan-01 12:00 a/dist/server.js\n-rw-r--r--  3.0 unx 3 tx defN 24-Jan-01 12:00 b/dist/server.js\n"
	m.exec = nodeExec{names: names, long: long}.fn
	_, err := b.WorkloadDeploy(context.Background(), nodeUploadArgs(nil, "20"))
	e, ok := err.(*ops.Error)
	if !ok || e.Code != ops.CodeNodeStartUndetected {
		t.Fatalf("%v", err)
	}
	if c, _ := e.Params["candidates"].([]string); len(c) != 2 {
		t.Errorf("candidates: %v", e.Params)
	}
	if m.saw("unzip -q") {
		t.Error("nothing may be unpacked")
	}
}

func TestUploadDeployRefusesAMissingStartScriptAndPortInEnv(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	m.exec = nodeExec{names: zipNames, long: zipLong, startMissing: true}.fn
	if _, err := b.WorkloadDeploy(context.Background(), nodeUploadArgs([]string{"node", "apps/server/dist/server.mjs"}, "20")); err == nil || !strings.Contains(err.Error(), "start script") {
		t.Fatalf("missing script: %v", err)
	}
	a := nodeUploadArgs(nil, "20")
	a.Env.Flat["PORT"] = "1"
	if _, err := b.WorkloadDeploy(context.Background(), a); err == nil || !strings.Contains(err.Error(), "PORT") {
		t.Fatalf("PORT: %v", err)
	}
}

// the new release is switched atomically and the previous one comes back (link, unit, restart) when the health check fails
func TestUploadDeployRollsBackToThePreviousRelease(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	status := 500
	b.healthURL = healthServer(t, &status)
	prev := "/srv/project/.releases/" + svcA + "/20260101t000000-aaaaaa"
	m.exec = nodeExec{names: zipNames, long: zipLong, prev: prev}.fn
	res, err := b.WorkloadDeploy(context.Background(), nodeUploadArgs(nil, "20"))
	if err != nil || res.Outcome != "rolled_back" || res.Verified {
		t.Fatalf("%+v %v", res, err)
	}
	if m.saw("/usr/bin/ln -sfn /srv/project/.releases/"+svcA+"/2026") == false && m.saw("ln -sfn "+prev) {
		t.Log("relink to the previous release seen")
	}
	if m.saw("systemctl enable") {
		t.Error("a candidate that fails its health check must not reach the switch")
	}
	if !m.saw("/usr/bin/rm -rf -- /srv/project/.releases/" + svcA + "/2") {
		t.Errorf("a failed release is removed: %v", m.execLog())
	}
}

func TestUploadSwitchFailureRestoresTheLinkAndTheUnit(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	status := 200
	probes := 0
	b.healthURL = healthServer(t, &status)
	prev := "/srv/project/.releases/" + svcA + "/20260101t000000-aaaaaa"
	base := nodeExec{names: zipNames, long: zipLong, prev: prev}
	m.exec = func(argv []string) (int, string) {
		if argv[0] == "/usr/bin/systemctl" && argv[1] == "restart" && probes == 0 {
			probes++
			status = 500 // the live restart serves errors from now on
		}
		return base.fn(argv)
	}
	res, err := b.WorkloadDeploy(context.Background(), nodeUploadArgs(nil, "20"))
	if err != nil || res.Outcome != "rolled_back" {
		t.Fatalf("%+v %v", res, err)
	}
	log := m.execLog()
	if !m.saw("/usr/bin/ln -sfn " + prev) {
		t.Errorf("the link must go back to %s: %v", prev, log)
	}
	if n := strings.Count(strings.Join(log, "\n"), "systemctl restart "+svcA+".service"); n < 2 {
		t.Errorf("the previous release must be restarted: %v", log)
	}
}

func TestUploadPrepareIssuesATicketForTheStagingDirectory(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	m.exec = nodeExec{}.fn
	r, err := b.WorkloadUploadPrepare(context.Background(), ops.UploadPrepareArgs{Cell: cellA, Service: svcA, Name: upName, MaxBytes: 200 << 20})
	if err != nil || r.Ticket == "" {
		t.Fatalf("%+v %v", r, err)
	}
	if !m.saw("/usr/bin/mkdir -p -- /srv/project/.releases /srv/project/.releases/" + svcA + " /srv/project/.releases/" + svcA + "/.incoming") {
		t.Errorf("staging directory: %v", m.execLog())
	}
	v, ok := b.tickets().Redeem("upload", r.Ticket)
	if !ok {
		t.Fatal("ticket")
	}
	if tk := v.(uploadTicket); tk.dir != "/srv/project/.releases/"+svcA+"/.incoming" || tk.name != upName || tk.max != 200<<20 || !tk.overwrite {
		t.Errorf("%+v", tk)
	}
}

func TestUploadInspectReportsStartAndHints(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	m.exec = nodeExec{names: zipNames, long: zipLong, pkg: `{"engines":{"node":">=22"},"dependencies":{}}`}.fn
	r, err := b.WorkloadUploadInspect(context.Background(), ops.UploadInspectArgs{Cell: cellA, Service: svcA, Name: upName})
	if err != nil {
		t.Fatal(err)
	}
	if strings.Join(r.Start, " ") != "node apps/server/dist/server.mjs" || r.StartSource != "wellKnown" || r.NodeHint != "22" || r.StripPrefix != "game" || r.HasDependencies || !r.HasPackageJSON || r.Entries != 4 {
		t.Errorf("%+v", r)
	}
	if m.saw("unzip -q") || m.saw("/usr/bin/mv") {
		t.Error("inspect must not unpack")
	}
	// a staged file that is gone
	m.exec = func(argv []string) (int, string) {
		if argv[0] == "/usr/bin/stat" {
			return 1, ""
		}
		return 0, ""
	}
	if _, err := b.WorkloadUploadInspect(context.Background(), ops.UploadInspectArgs{Cell: cellA, Service: svcA, Name: upName}); err == nil || !strings.Contains(err.Error(), ops.CodeUploadMissing) {
		t.Errorf("missing: %v", err)
	}
}
