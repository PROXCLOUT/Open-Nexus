package incus

import (
	"context"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// A cell with the PHP CLI but without composer (what the real KIWI cell looked like): `php` is there, `composer` is not.
func phpCellWithoutComposer(fail string) func([]string) (int, string) {
	base := phpExec("8.4")
	return func(argv []string) (int, string) {
		switch {
		case argv[0] == "/usr/bin/test" && len(argv) == 3 && argv[1] == "-x" && argv[2] == "/usr/bin/php":
			return 0, ""
		case argv[0] == "/usr/bin/sha256sum" && fail == "sum":
			return 1, ""
		}
		return base(argv)
	}
}

func TestDeployPhpInstallsPinnedComposer(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	status := 200
	b.healthURL = healthServer(t, &status)
	m.exec = phpCellWithoutComposer("")
	if _, err := b.WorkloadDeploy(context.Background(), phpDeployArgs()); err != nil {
		t.Fatal(err)
	}
	log := strings.Join(m.execLog(), "\n")
	for _, want := range []string{
		"install -y -q --no-install-recommends ca-certificates curl git unzip",
		"/usr/bin/curl --fail --silent --show-error --location --proto =https --tlsv1.2 --max-time 300 --output /var/lib/opennexus/composer-2.8.12.phar https://getcomposer.org/download/2.8.12/composer.phar",
		"/usr/bin/sha256sum --check --strict --status /var/lib/opennexus/composer-2.8.12.phar.sha256",
		"/usr/bin/install -o root -g root -m 0755 /var/lib/opennexus/composer-2.8.12.phar /usr/local/bin/composer",
	} {
		if !strings.Contains(log, want) {
			t.Errorf("missing step %q in:\n%s", want, log)
		}
	}
	if strings.Contains(log, "| sh") || strings.Contains(log, "sh -c") {
		t.Errorf("no shell pipe allowed:\n%s", log)
	}
	if got := string(m.files[cellA+"\x00/var/lib/opennexus/composer-2.8.12.phar.sha256"]); !strings.HasPrefix(got, ops.ComposerRelease.SHA256+"  ") {
		t.Errorf("sum file = %q", got)
	}
}

func TestComposerIsRefusedWhenTheSumDoesNotMatch(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	m.exec = phpCellWithoutComposer("sum")
	if err := b.installComposer(context.Background(), cellA); err == nil {
		t.Fatal("a wrong checksum must fail")
	}
	if m.saw("/usr/local/bin/composer") {
		t.Errorf("nothing may be installed after a failed check: %v", m.execLog())
	}
}

func TestComposerSkipsCellsWithoutPhp(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	m.exec = phpExec("8.4") // test -x /usr/bin/php fails
	if err := b.installComposer(context.Background(), cellA); err != nil || m.saw("/usr/bin/curl") {
		t.Fatalf("err=%v, a cell without php gets no download: %v", err, m.execLog())
	}
}
