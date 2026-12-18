package incus

import (
	"context"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// auf echtem Host ungetestet: shape of the calls only (mock).
func TestStoreScriptPreparesPackagesAsRootBeforeTheScript(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	m.exec = func(argv []string) (int, string) {
		if argv[0] == "/usr/bin/test" && strings.Contains(argv[2], "rt-syspkgs-") {
			return 1, ""
		}
		if argv[0] == "/usr/bin/test" && strings.Contains(argv[2], "rt-nodetools-") {
			return 1, ""
		}
		if argv[0] == "/usr/bin/dpkg" {
			return 0, "amd64\n"
		}
		return 0, ""
	}
	a := storeArgs("install", "echo ok\n")
	a.Prepare = &ops.StorePrepare{Node: "22", SystemPackages: []string{"libnss3", "libgbm1"}}
	if _, err := b.StoreScriptRun(context.Background(), a); err != nil {
		t.Fatal(err)
	}
	log := m.execLog()
	apt, script := idxOf(log, "apt-get -o DPkg::Lock::Timeout=300 install -y -q --no-install-recommends libgbm1 libnss3"), idxOf(log, "/usr/bin/timeout")
	if apt < 0 || script < 0 || apt > script {
		t.Fatalf("the packages (sorted, one apt call) must be installed before the script: %v", log)
	}
	if !m.saw("node-v"+ops.NodeToolsReleases["22"].Version+"-linux-x64.tar.xz") || !m.saw("sha256sum --check") {
		t.Errorf("the pinned Node release is expected: %v", log)
	}
	for i, e := range m.execs {
		if strings.Contains(strings.Join(e, " "), "apt-get") && int(m.execOpts[i]["user"].(float64)) != 0 {
			t.Errorf("apt must run as root: %v", m.execOpts[i])
		}
	}
}

func stackAppArgs(start []string) ops.DeployArgs {
	port := 3000
	return deploy(ops.DeployArgs{Kind: "app", Runtime: "node", Port: &port, Source: &ops.Source{Stack: true},
		Node: &ops.NodeDeploy{Version: "22", PackageManager: "npm", NodeEnv: "production", WorkingDirectory: ".", StartCommand: start},
		Env:  ops.Env{Flat: map[string]string{"PUBLIC_URL": "https://x.example.com", "TRUST_PROXY": "1"}}, HealthCheck: &ops.HealthCheck{Path: "/", ObserveSeconds: 1}})
}

func TestStackAppDeployWritesTheUnitForShAndSkipsFetchAndUnpack(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	status := 200
	b.healthURL = healthServer(t, &status)
	m.exec = nodeExec{}.fn
	res, err := b.WorkloadDeploy(context.Background(), stackAppArgs([]string{"sh", "/srv/project/app/opennexus/start.sh"}))
	if err != nil || res.Outcome != "switched" || !res.Verified {
		t.Fatalf("%+v %v", res, err)
	}
	log := m.execLog()
	for _, bad := range []string{"/usr/bin/git ", "unzip", "npm install", "npm ci", "/usr/bin/npm "} {
		if m.saw(bad) {
			t.Errorf("a stack app is neither fetched nor unpacked nor installed (%q): %v", bad, log)
		}
	}
	unit := string(m.files[cellA+"\x00/etc/systemd/system/"+svcA+".service"])
	rel := ops.NodeToolsReleases["22"]
	for _, want := range []string{"User=project", "WorkingDirectory=/srv/project\n", "Environment=PORT=3000", "ExecStart=/bin/sh /srv/project/app/opennexus/start.sh",
		"Environment=PATH=/opt/opennexus/node-" + rel.Version + "/bin:", "NoNewPrivileges=true"} {
		if !strings.Contains(unit, want) {
			t.Errorf("unit lacks %q:\n%s", want, unit)
		}
	}
}

func TestStackAppDeployRefusesAMissingStartFile(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	m.exec = func(argv []string) (int, string) {
		if argv[0] == "/usr/bin/test" && argv[1] == "-f" && strings.HasSuffix(argv[2], "/start.sh") {
			return 1, ""
		}
		return nodeExec{}.fn(argv)
	}
	_, err := b.WorkloadDeploy(context.Background(), stackAppArgs([]string{"sh", "/srv/project/app/opennexus/start.sh"}))
	if err == nil || !strings.Contains(err.Error(), "start.sh") {
		t.Fatalf("a missing start file must fail with a clear error: %v", err)
	}
}

// The node app of a template stack has no releases: its files are the project directory (the file manager would else
// open the missing /srv/project/.releases/<svc>/current: "Datei nicht gefunden").
func TestStackAppFilesRootIsTheProjectDirectory(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	status := 200
	b.healthURL = healthServer(t, &status)
	m.exec = nodeExec{}.fn
	if _, err := b.WorkloadDeploy(context.Background(), stackAppArgs([]string{"sh", "/srv/project/app/opennexus/start.sh"})); err != nil {
		t.Fatal(err)
	}
	inner := m.exec
	m.exec = func(argv []string) (int, string) {
		if argv[0] == "/usr/bin/realpath" {
			return 0, argv[len(argv)-1] + "\n"
		}
		return inner(argv)
	}
	svc := svcA
	root, err := b.filesRoot(context.Background(), ops.FilesBase{Cell: cellA, Service: &svc})
	if err != nil || root != "/srv/project" {
		t.Errorf("files root must be the project directory: %q %v", root, err)
	}
}
