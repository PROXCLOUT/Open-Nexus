package incus

import (
	"context"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

func nodeDeployArgs(major string) ops.DeployArgs {
	a := phpDeployArgs()
	a.Php.Node = major
	return a
}

// The KIWI stack asks for Node.js 22 next to PHP: pinned release, checked sum, symlinks on the PATH, no shell pipe.
func TestDeployPhpInstallsPinnedNodeTools(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	status := 200
	b.healthURL = healthServer(t, &status)
	exec := phpExec("8.4")
	m.exec = func(argv []string) (int, string) {
		if argv[0] == "/usr/bin/dpkg" {
			return 0, "amd64\n"
		}
		return exec(argv)
	}
	if _, err := b.WorkloadDeploy(context.Background(), nodeDeployArgs("22")); err != nil {
		t.Fatal(err)
	}
	rel := ops.NodeToolsReleases["22"]
	log := strings.Join(m.execLog(), "\n")
	for _, want := range []string{
		"install -y -q --no-install-recommends ca-certificates curl xz-utils",
		"/usr/bin/curl --fail --silent --show-error --location --proto =https --tlsv1.2 --max-time 600 --output /var/lib/opennexus/node-v" + rel.Version + "-linux-x64.tar.xz https://nodejs.org/dist/v" + rel.Version + "/node-v" + rel.Version + "-linux-x64.tar.xz",
		"/usr/bin/sha256sum --check --strict --status /var/lib/opennexus/node-v" + rel.Version + "-linux-x64.tar.xz.sha256",
		"/usr/bin/tar --extract --xz --file /var/lib/opennexus/node-v" + rel.Version + "-linux-x64.tar.xz --directory /opt/opennexus/node-" + rel.Version + " --strip-components=1 --no-same-owner",
		"/usr/bin/ln -sfn /opt/opennexus/node-" + rel.Version + "/bin/node /usr/local/bin/node",
		"/usr/bin/ln -sfn /opt/opennexus/node-" + rel.Version + "/bin/npm /usr/local/bin/npm",
	} {
		if !strings.Contains(log, want) {
			t.Errorf("missing step %q in:\n%s", want, log)
		}
	}
	if strings.Contains(log, "sh -c") || strings.Contains(log, "| sh") || strings.Contains(log, "nodesource") {
		t.Errorf("no shell pipe and no third-party repository allowed:\n%s", log)
	}
	if got := string(m.files[cellA+"\x00/var/lib/opennexus/node-v"+rel.Version+"-linux-x64.tar.xz.sha256"]); !strings.HasPrefix(got, rel.SHA256["amd64"]+"  ") {
		t.Errorf("sum file = %q, want the pinned sum", got)
	}
}

func TestDeployPhpStopsWhenTheNodeSumDoesNotMatch(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	status := 200
	b.healthURL = healthServer(t, &status)
	exec := phpExec("8.4")
	m.exec = func(argv []string) (int, string) {
		switch argv[0] {
		case "/usr/bin/dpkg":
			return 0, "amd64\n"
		case "/usr/bin/sha256sum":
			return 1, ""
		}
		return exec(argv)
	}
	if _, err := b.WorkloadDeploy(context.Background(), nodeDeployArgs("22")); err == nil {
		t.Fatal("a wrong checksum must fail the deploy")
	}
	if m.saw("/usr/bin/tar --extract") {
		t.Errorf("nothing may be unpacked after a failed check: %v", m.execLog())
	}
}

func TestNodeToolsValidation(t *testing.T) {
	a := phpDeployArgs()
	a.Php.Node = "21"
	if err := a.Validate(); err == nil {
		t.Error("an unknown Node.js major must be refused")
	}
	a.Php.Node = "22"
	if err := a.Validate(); err != nil {
		t.Errorf("22 is offered: %v", err)
	}
	for major, rel := range ops.NodeToolsReleases {
		if !strings.HasPrefix(rel.Version, major+".") {
			t.Errorf("release %s does not belong to major %s", rel.Version, major)
		}
		for arch := range ops.NodeToolsArch {
			if len(rel.SHA256[arch]) != 64 {
				t.Errorf("node %s/%s: sum is not a SHA-256", major, arch)
			}
		}
	}
}
