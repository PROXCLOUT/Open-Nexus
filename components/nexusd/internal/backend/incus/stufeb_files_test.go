package incus

import (
	"context"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// T-23 (B-23): the deny list applies to where a link points, not to its name.
func TestDeniedPathsAreCheckedAfterResolution(t *testing.T) {
	m, b := filesFixture(t)
	inner := m.exec
	m.exec = func(argv []string) (int, string) {
		if argv[0] == "/usr/bin/realpath" {
			switch p := argv[len(argv)-1]; {
			case strings.Contains(p, "releaselink"):
				return 0, "/srv/project/.releases/svc/current/app.env\n"
			case strings.Contains(p, "gitlink"):
				return 0, "/srv/project/www/.git/config\n"
			}
		}
		return inner(argv)
	}
	ctx := context.Background()
	for _, p := range []string{"/releaselink", "/gitlink"} {
		_, err := b.FilesRead(ctx, ops.FilesReadArgs{FilesBase: ops.FilesBase{Cell: cellA}, Path: p, MaxBytes: 100})
		if oe, ok := err.(*ops.Error); !ok || oe.Code != ops.CodeFilesPathDenied {
			t.Errorf("%s: want files.path_denied, got %v", p, err)
		}
	}
	// an ordinary file still works
	if _, err := b.FilesStat(ctx, ops.FilesPathArgs{FilesBase: ops.FilesBase{Cell: cellA}, Path: "/www/index.html"}); err != nil {
		t.Errorf("ordinary path: %v", err)
	}
}

// B-24: a credential that a tool in the cell echoes (the remote URL) never
// reaches the error text, hence never the journal.
func TestExecErrorTextIsScrubbed(t *testing.T) {
	got := tail([]byte("fatal: unable to access 'https://u:geheim@host.example.com/x/'"), 300)
	if strings.Contains(got, "geheim") {
		t.Errorf("tail leaks: %s", got)
	}
}
