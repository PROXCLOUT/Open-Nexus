package incus

import (
	"context"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

func runtimePhp(version string) ops.RuntimeInstallArgs {
	return ops.RuntimeInstallArgs{Cell: cellA, Service: svcA, Kind: "php", Version: version, Settings: ops.RuntimeSettings{
		Engine: "php-fpm", Extensions: []string{"intl", "redis", "pdo_pgsql"}, MemoryLimit: "256M", UploadMaxFilesize: "64M", PostMaxSize: "64M", MaxExecutionTime: 60, MaxInputVars: 1000,
	}}
}

// auf echtem Host ungetestet: runtime.install uses the packages and the node release of workload.deploy, in the cell, before any service exists.
func TestRuntimeInstallPhpUsesTheSamePackagesAsTheDeploy(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	m.exec = phpExec("8.4")
	res, err := b.RuntimeInstall(context.Background(), runtimePhp("8.4"))
	if err != nil || res.Kind != "php" || res.Version != "8.4" || res.Restarted {
		t.Fatalf("%+v %v", res, err)
	}
	log := strings.Join(m.execLog(), "\n")
	for _, want := range []string{
		"install -y -q --no-install-recommends " + strings.Join(phpBasePackages, " "),
		"install -y -q --no-install-recommends php-pgsql php-redis",
	} {
		if !strings.Contains(log, want) {
			t.Errorf("missing %q in:\n%s", want, log)
		}
	}
	if strings.Contains(log, "caddy") || m.saw("systemctl") {
		t.Errorf("runtime.install installs no web server and restarts nothing:\n%s", log)
	}
	if strings.Contains(log, "sh -c") {
		t.Errorf("no shell: %s", log)
	}
}

func TestRuntimeInstallPhpRefusesAVersionTheCellDoesNotHave(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	m.exec = phpExec("8.4")
	_, err := b.RuntimeInstall(context.Background(), runtimePhp("8.2"))
	if e, ok := err.(*ops.Error); !ok || e.Code != ops.CodeRuntimeVersionUnavailable {
		t.Fatalf("want runtime.version_unavailable, got %v", err)
	}
}

func TestRuntimeInstallPhpWorkerModeIsNotOffered(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	m.exec = phpExec("8.4")
	a := runtimePhp("8.4")
	a.Settings.WorkerMode = true
	if _, err := b.RuntimeInstall(context.Background(), a); err == nil || !strings.Contains(err.Error(), "not implemented") {
		t.Fatalf("worker mode needs FrankenPHP: %v", err)
	}
}

func TestRuntimeInstallNodeUsesThePinnedRelease(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	m.exec = func(argv []string) (int, string) {
		if argv[0] == "/usr/bin/dpkg" {
			return 0, "amd64\n"
		}
		return phpExec("8.4")(argv)
	}
	a := ops.RuntimeInstallArgs{Cell: cellA, Service: svcA, Kind: "node", Version: "22", Settings: ops.RuntimeSettings{
		PackageManager: "npm", InstallCommand: []string{"npm", "ci"}, StartCommand: []string{"npm", "start"}, WorkingDirectory: ".", NodeEnv: "production",
	}}
	res, err := b.RuntimeInstall(context.Background(), a)
	rel := ops.NodeToolsReleases["22"]
	if err != nil || res.StoreDigest != "sha256:"+rel.SHA256["amd64"] {
		t.Fatalf("%+v %v", res, err)
	}
	log := strings.Join(m.execLog(), "\n")
	if !strings.Contains(log, "https://nodejs.org/dist/v"+rel.Version+"/node-v"+rel.Version+"-linux-x64.tar.xz") || !strings.Contains(log, "/usr/bin/sha256sum --check --strict --status") {
		t.Errorf("pinned download with a sum check expected:\n%s", log)
	}
	a.Version = "18"
	if _, err := b.RuntimeInstall(context.Background(), a); err == nil {
		t.Error("node 18 is not in the release table")
	}
}
