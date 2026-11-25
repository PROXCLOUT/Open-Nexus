package incus

import (
	"context"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

func strp(s string) *string { return &s }

func TestIngressTunnelSet(t *testing.T) {
	m, b := newMock(t)
	ctx := context.Background()
	if _, err := b.IngressTunnelSet(ctx, ops.IngressTunnelSetArgs{Enabled: true, TunnelToken: "abcdefghijklmnopqrstuvwxyz", OriginURL: "http://127.0.0.1:18080"}); err == nil {
		t.Fatal("without an edge cell there is nothing to forward to")
	}
	startCaddy(t, b, nil)
	if _, err := b.PlatformCellEnsure(ctx, edgeArgs); err != nil {
		t.Fatal(err)
	}
	// cloudflared's readiness endpoint
	ready := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		w.Write([]byte(`{"status":200,"readyConnections":4}`))
	}))
	defer ready.Close()
	b.MetricsURL = ready.URL
	f := nftFake(b)
	f.Calls = nil
	const token = "abcdefghijklmnopqrstuvwxyz0123456789=="
	st, err := b.IngressTunnelSet(ctx, ops.IngressTunnelSetArgs{Enabled: true, TunnelToken: token, OriginURL: "http://127.0.0.1:18080"})
	if err != nil {
		t.Fatal(err)
	}
	if !st.Enabled {
		t.Errorf("%+v", st)
	}
	data, _ := os.ReadFile(filepath.Join(b.CloudflaredDir, "token"))
	if strings.TrimSpace(string(data)) != token {
		t.Errorf("token file: %q", data)
	}
	if fi, _ := os.Stat(filepath.Join(b.CloudflaredDir, "token")); fi.Mode().Perm() != 0o600 {
		t.Errorf("the token file must be 0600, is %v", fi.Mode().Perm())
	}
	// loopback port forwarded into the edge cell
	dev := m.puts[len(m.puts)-1]["devices"].(map[string]any)["ingress"].(map[string]any)
	if dev["type"] != "proxy" || dev["listen"] != "tcp:127.0.0.1:18080" || dev["connect"] != "tcp:127.0.0.1:80" || dev["bind"] != "host" {
		t.Errorf("proxy device: %v", dev)
	}
	if got := strings.Join(f.Calls, "|"); !strings.HasPrefix(got, "/usr/bin/systemctl enable cloudflared.service|/usr/bin/systemctl start cloudflared.service|/usr/bin/systemctl --no-block restart cloudflared.service") {
		t.Errorf("a new token restarts without waiting: %s", got)
	}
	// the same token again (e.g. saving the form through the tunnel): no restart at all
	f.Calls = nil
	if _, err := b.IngressTunnelSet(ctx, ops.IngressTunnelSetArgs{Enabled: true, TunnelToken: token, OriginURL: "http://127.0.0.1:18080"}); err != nil {
		t.Fatal(err)
	}
	if got := strings.Join(f.Calls, "|"); strings.Contains(got, "restart") {
		t.Errorf("an unchanged token must not restart the tunnel: %s", got)
	}
	if b.tlsState() != "active" {
		t.Error("with a tunnel, routes are tls=active (certificate at the Cloudflare edge)")
	}
	// the token never leaves nexusd: not in any result
	if strings.Contains(strings.Join(f.Calls, " "), token) {
		t.Error("token on a command line")
	}
	// disable: device removed, unit stopped
	f.Calls = nil
	st, err = b.IngressTunnelSet(ctx, ops.IngressTunnelSetArgs{Enabled: false, OriginURL: "http://127.0.0.1:18080"})
	if err != nil || st.Enabled {
		t.Fatalf("%+v %v", st, err)
	}
	if _, ok := m.puts[len(m.puts)-1]["devices"].(map[string]any)["ingress"]; ok {
		t.Error("ingress device must be removed")
	}
	if got := strings.Join(f.Calls, "|"); !strings.Contains(got, "stop cloudflared.service") {
		t.Errorf("%s", got)
	}
	// loopback only
	if _, err := (ops.IngressTunnelSetArgs{OriginURL: "http://10.0.0.5:80"}).OriginPort(); err == nil {
		t.Error("only loopback origins")
	}
}

func filesFixture(t *testing.T) (*mockIncus, *Backend) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	m.exec = func(argv []string) (int, string) {
		switch argv[0] {
		case "/usr/bin/test":
			return 0, ""
		case "/usr/bin/realpath": // the last argument is the path; "evil" is a symlink out of the root
			p := argv[len(argv)-1]
			if strings.Contains(p, "evil") {
				return 0, "/etc\n"
			}
			return 0, p + "\n"
		case "/usr/bin/find":
			abs := argv[1]
			list := argv[3] == "1"
			switch {
			case list && abs == "/srv/project/www":
				return 0, ent("f", 12, "644", "index.html", "") + ent("d", 4096, "755", "sub dir", "") + ent("l", 3, "777", "lnk", "/etc/passwd")
			case abs == "/srv/project/www/index.html":
				return 0, ent("f", 12, "644", "index.html", "")
			case abs == "/srv/project/www", abs == "/srv/project":
				return 0, ent("d", 4096, "755", path0(abs), "")
			case abs == "/srv/project/a.zip":
				return 0, ent("f", 100, "644", "a.zip", "")
			}
			return 1, "" // does not exist
		case "/usr/bin/du":
			return 0, "12\t" + argv[len(argv)-1] + "\n"
		}
		return 0, ""
	}
	return m, b
}

func path0(p string) string { return p[strings.LastIndex(p, "/")+1:] }

func ent(typ string, size int, mode, name, link string) string {
	return typ + "\t" + strconv.Itoa(size) + "\t" + mode + "\t1700000000.5000000000\tproject:project\t1000\t1000\t" + link + "\t" + name + "\x00"
}

func TestFilesConfinement(t *testing.T) {
	m, b := filesFixture(t)
	ctx := context.Background()
	base := ops.FilesBase{Cell: cellA}
	l, err := b.FilesList(ctx, ops.FilesListArgs{FilesBase: base, Path: "/www", Limit: 10})
	if err != nil || len(l.Entries) != 3 || l.Entries[0].Name != "index.html" || l.Entries[1].Name != "lnk" || l.Entries[2].Name != "sub dir" {
		t.Fatalf("%+v %v", l, err)
	}
	if lnk := l.Entries[1]; lnk.Type != "symlink" || lnk.LinkTarget == nil || *lnk.LinkTarget != "/etc/passwd" {
		t.Errorf("link entry: %+v", lnk)
	}
	if e := l.Entries[0]; e.Mode != "0644" || e.Owner != "project:project" || e.Mtime != "2023-11-14T22:13:20.5Z" {
		t.Errorf("entry: %+v", e)
	}
	if l, _ = b.FilesList(ctx, ops.FilesListArgs{FilesBase: base, Path: "/www", Limit: 2}); !l.Truncated || len(l.Entries) != 2 {
		t.Errorf("limit: %+v", l)
	}
	escape := []func() error{
		func() error {
			_, err := b.FilesList(ctx, ops.FilesListArgs{FilesBase: base, Path: "/evil", Limit: 5})
			return err
		},
		func() error {
			_, err := b.FilesRead(ctx, ops.FilesReadArgs{FilesBase: base, Path: "/evil/passwd", MaxBytes: 100})
			return err
		},
		func() error {
			_, err := b.FilesWrite(ctx, ops.FilesWriteArgs{FilesBase: base, Path: "/evil/x", Content: "x", Overwrite: true})
			return err
		},
		func() error {
			_, err := b.FilesMkdir(ctx, ops.FilesMkdirArgs{FilesBase: base, Path: "/evil/d"})
			return err
		},
		func() error {
			_, err := b.FilesMove(ctx, ops.FilesMoveArgs{FilesBase: base, From: []string{"/www/index.html"}, To: "/evil/x"})
			return err
		},
	}
	for i, f := range escape {
		err := f()
		if oe, ok := err.(*ops.Error); !ok || oe.Code != ops.CodeFilesPathInvalid {
			t.Errorf("#%d: a path resolving outside the root must be files.path_invalid, got %v", i, err)
		}
	}
	if m.saw("/usr/bin/mkdir -p -- /etc") || m.saw("/usr/bin/mv -f -T -- /srv/project/www/index.html /etc") {
		t.Error("nothing may have run on the escaped path")
	}
	// denied system paths
	for _, p := range []string{"/.nexus/key", "/.releases/s-x/current", "/www/.git/config"} {
		if _, err := b.FilesStat(ctx, ops.FilesPathArgs{FilesBase: base, Path: p}); err == nil || err.(*ops.Error).Code != ops.CodeFilesPathDenied {
			t.Errorf("%s must be files.path_denied: %v", p, err)
		}
	}
	// delete: the root never, a missing file is files.not_found
	if _, err := b.FilesDelete(ctx, ops.FilesDeleteArgs{FilesBase: base, Paths: []string{"/"}}); err == nil || err.(*ops.Error).Code != ops.CodeFilesPathDenied {
		t.Errorf("root delete: %v", err)
	}
	if _, err := b.FilesDelete(ctx, ops.FilesDeleteArgs{FilesBase: base, Paths: []string{"/nope"}}); err == nil || err.(*ops.Error).Code != ops.CodeFilesNotFound {
		t.Errorf("missing: %v", err)
	}
	m.execs, m.execOpts = nil, nil
	d, err := b.FilesDelete(ctx, ops.FilesDeleteArgs{FilesBase: base, Paths: []string{"/www/index.html"}})
	if err != nil || d.Deleted != 1 || d.Bytes != 12 {
		t.Fatalf("%+v %v", d, err)
	}
	if !m.saw("/usr/bin/rm -- /srv/project/www/index.html") {
		t.Errorf("%v", m.execLog())
	}
	if u := m.execOpts[len(m.execOpts)-1]["user"]; u != float64(1000) {
		t.Errorf("rm must run as uid 1000, got %v", u)
	}
	// a service root for an unknown service
	if _, err := b.FilesList(ctx, ops.FilesListArgs{FilesBase: ops.FilesBase{Cell: cellA, Service: strp(svcA)}, Path: "/", Limit: 5}); err == nil || err.(*ops.Error).Code != ops.CodeServiceNotFound {
		t.Errorf("unknown service: %v", err)
	}
}

func TestFilesReadWrite(t *testing.T) {
	m, b := filesFixture(t)
	ctx := context.Background()
	base := ops.FilesBase{Cell: cellA}
	m.files[cellA+"\x00/srv/project/www/index.html"] = []byte("<h1>hi</h1>")
	r, err := b.FilesRead(ctx, ops.FilesReadArgs{FilesBase: base, Path: "/www/index.html", MaxBytes: 1000})
	if err != nil || r.Content == nil || *r.Content != "<h1>hi</h1>" || r.Binary || r.Size != 12 {
		t.Fatalf("%+v %v", r, err)
	}
	if r, _ = b.FilesRead(ctx, ops.FilesReadArgs{FilesBase: base, Path: "/www/index.html", MaxBytes: 5}); r.Content != nil || r.Binary {
		t.Errorf("too large: content null, not binary: %+v", r)
	}
	m.files[cellA+"\x00/srv/project/www/index.html"] = []byte{0xff, 0xfe, 0}
	if r, _ = b.FilesRead(ctx, ops.FilesReadArgs{FilesBase: base, Path: "/www/index.html", MaxBytes: 1000}); r.Content != nil || !r.Binary {
		t.Errorf("binary: %+v", r)
	}
	// existing file: needs overwrite or the right expectedMtime
	w := ops.FilesWriteArgs{FilesBase: base, Path: "/www/index.html", Content: "new"}
	if _, err := b.FilesWrite(ctx, w); err == nil || err.(*ops.Error).Code != ops.CodeFilesExists {
		t.Errorf("exists: %v", err)
	}
	w.ExpectedMtime = strp("2020-01-01T00:00:00Z")
	if _, err := b.FilesWrite(ctx, w); err == nil || err.(*ops.Error).Code != ops.CodeFilesConflict {
		t.Errorf("conflict: %v", err)
	} else if err.(*ops.Error).Params["mtime"] != "2023-11-14T22:13:20.5Z" {
		t.Errorf("conflict must report the current mtime: %v", err.(*ops.Error).Params)
	}
	w.ExpectedMtime = strp("2023-11-14T22:13:20.5Z")
	m.execs = nil
	res, err := b.FilesWrite(ctx, w)
	if err != nil || res.Size != 3 {
		t.Fatalf("%+v %v", res, err)
	}
	// atomic: written next to the target, then renamed over it
	var tmp string
	for k := range m.files {
		if strings.Contains(k, ".nexus-tmp-") {
			tmp = strings.TrimPrefix(k, cellA+"\x00")
		}
	}
	if tmp == "" || !strings.HasPrefix(tmp, "/srv/project/www/index.html.nexus-tmp-") {
		t.Fatalf("temporary file: %v", m.files)
	}
	if !m.saw("/usr/bin/mv -f -T -- " + tmp + " /srv/project/www/index.html") {
		t.Errorf("%v", m.execLog())
	}
	if h := m.fileHdr[cellA+"\x00"+tmp]; h.Get("X-Incus-mode") != "0644" || h.Get("X-Incus-uid") != "1000" {
		t.Errorf("existing mode and owner are kept: %v", h)
	}
	// the control plane makes the snapshot; nexusd adds none
	if len(m.snaps[cellA]) != 0 {
		t.Errorf("nexusd must not snapshot on its own: %v", m.snaps)
	}
}

func TestFilesMoveCopyChmod(t *testing.T) {
	m, b := filesFixture(t)
	ctx := context.Background()
	base := ops.FilesBase{Cell: cellA}
	// target exists -> files.exists without overwrite
	if _, err := b.FilesMove(ctx, ops.FilesMoveArgs{FilesBase: base, From: []string{"/www/index.html"}, To: "/www/index.html"}); err == nil {
		t.Error("onto itself")
	}
	m.execs = nil
	mv, err := b.FilesMove(ctx, ops.FilesMoveArgs{FilesBase: base, From: []string{"/www/index.html"}, To: "/www/renamed.html"})
	if err != nil || mv.Moved != 1 || !m.saw("/usr/bin/mv -f -T -- /srv/project/www/index.html /srv/project/www/renamed.html") {
		t.Fatalf("%+v %v %v", mv, err, m.execLog())
	}
	cp, err := b.FilesCopy(ctx, ops.FilesCopyArgs{FilesBase: base, From: []string{"/www/index.html"}, To: "/www/sub dir", Recursive: true})
	_ = cp
	_ = err
	m.execs = nil
	ch, err := b.FilesChmod(ctx, ops.FilesChmodArgs{FilesBase: base, Paths: []string{"/www/index.html"}, Mode: "0640"})
	if err != nil || ch.Changed != 1 || !m.saw("/usr/bin/chmod 0640 -- /srv/project/www/index.html") {
		t.Fatalf("%+v %v %v", ch, err, m.execLog())
	}
}

func TestExtractRefusesTraps(t *testing.T) {
	m, b := filesFixture(t)
	ctx := context.Background()
	var names, long string
	prev := m.exec
	m.exec = func(argv []string) (int, string) {
		if argv[0] == "/usr/bin/unzip" && argv[1] == "-Z1" {
			return 0, names
		}
		if argv[0] == "/usr/bin/unzip" && argv[1] == "-Z" {
			return 0, long
		}
		return prev(argv)
	}
	a := ops.FilesExtractArgs{FilesBase: ops.FilesBase{Cell: cellA}, Archive: "/a.zip", Target: "/www", Format: "zip", Limits: ops.ArchiveLimits{MaxBytes: 1000, MaxFiles: 10}}
	for name, c := range map[string]struct{ names, long string }{
		"dotdot":   {"ok.txt\n../../etc/passwd\n", "-rw-a-- 3.0 unx 1 tx stor 20260101 00:00 ok.txt\n"},
		"absolute": {"/etc/cron.d/x\n", "-rw-a-- 3.0 unx 1 tx stor 20260101 00:00 x\n"},
		"symlink":  {"ok.txt\nlink\n", "-rw-a-- 3.0 unx 1 tx stor 20260101 00:00 ok.txt\nlrwxrwxrwx 3.0 unx 5 tx stor 20260101 00:00 link\n"},
		"bomb":     {"big\n", "-rw-a-- 3.0 unx 999999 tx stor 20260101 00:00 big\n"},
		"many":     {strings.Repeat("f\n", 11), "-rw-a-- 3.0 unx 1 tx stor 20260101 00:00 f\n"},
	} {
		names, long = c.names, c.long
		m.execs = nil
		_, err := b.FilesExtract(ctx, a)
		if oe, ok := err.(*ops.Error); !ok || oe.Code != ops.CodeFilesArchiveUnsafe {
			t.Errorf("%s: want files.archive_unsafe, got %v", name, err)
		}
		if m.saw("unzip -q -n -d") {
			t.Errorf("%s: extraction must not have started", name)
		}
	}
	names, long = "dir/\ndir/a.txt\n", "drwxr-xr-x 3.0 unx 0 bx stor 20260101 00:00 dir/\n-rw-a-- 3.0 unx 7 tx stor 20260101 00:00 dir/a.txt\n"
	m.execs = nil
	res, err := b.FilesExtract(ctx, a)
	if err != nil || res.Files != 2 || res.Bytes != 7 {
		t.Fatalf("%+v %v", res, err)
	}
	if !m.saw("/usr/bin/unzip -q -n -d /srv/project/www -- /srv/project/a.zip") {
		t.Errorf("%v", m.execLog())
	}
}

func TestPlatformStatusAndVersionChange(t *testing.T) {
	m, b := newMock(t)
	ctx := context.Background()
	startCaddy(t, b, nil)
	m.exec = func(argv []string) (int, string) { return 0, "" }
	if _, err := b.PlatformCellEnsure(ctx, edgeArgs); err != nil {
		t.Fatal(err)
	}
	st, err := b.PlatformCellStatus(ctx, ops.PlatformCellStatusArgs{})
	if err != nil || len(st.Cells) != 1 || st.Cells[0].Cell != "p-edge" || st.Cells[0].Health != "healthy" || st.Cells[0].Version != "1.0.0" {
		t.Fatalf("%+v %v", st, err)
	}
	args := edgeArgs
	args.Version = "1.1.0"
	res, err := b.PlatformCellEnsure(ctx, args)
	if err != nil || !res.Changed {
		t.Fatalf("%+v %v", res, err)
	}
	if res, _ = b.PlatformCellEnsure(ctx, args); res.Changed {
		t.Error("same version again: unchanged")
	}
}
