package incus

import (
	"context"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

const binSum = "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef"

func binaryArgs(b ops.BinaryDeploy) ops.DeployArgs {
	port := 16662
	return deploy(ops.DeployArgs{Kind: "app", Runtime: "binary", Port: &port, Binary: &b,
		Env:         ops.Env{Flat: map[string]string{"MODE": "x"}},
		HealthCheck: &ops.HealthCheck{Path: "/", ObserveSeconds: 1}})
}

func lodestone() ops.BinaryDeploy {
	return ops.BinaryDeploy{URL: "https://github.com/Lodestone-Team/lodestone/releases/download/v0.5.1/lodestone_core_x86_64-unknown-linux-gnu",
		SHA256: binSum, Archive: "none", Entrypoint: "lodestone", Args: []string{"--flag", `a "q" $HOME 100%`}}
}

// execFor answers the probes of the deploy: provisioned base, no previous revision, readlink -f resolves below the release.
func binaryExec(argv []string) (int, string) {
	switch {
	case argv[0] == "/usr/bin/test" && strings.Contains(argv[2], "-ready"), argv[0] == "/usr/bin/test" && strings.Contains(argv[2], "/var/lib/opennexus/rt-"):
		return 0, ""
	case argv[0] == "/usr/bin/test" && argv[1] == "-f":
		return 0, "" // the entrypoint is a file
	case argv[0] == "/usr/bin/readlink" && argv[1] == "-f":
		return 0, argv[len(argv)-1] + "\n"
	case argv[0] == "/usr/bin/readlink":
		return 1, "" // no previous revision
	case argv[0] == "/usr/bin/sha256sum":
		return 0, binSum + "  " + argv[len(argv)-1] + "\n"
	}
	return 0, ""
}

// auf echtem Host ungetestet: unit, argv and order as the mock sees them.
func TestDeployBinaryDownloadsVerifiesAndHardensTheUnit(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	status := 200
	b.healthURL = healthServer(t, &status)
	m.exec = binaryExec
	res, err := b.WorkloadDeploy(context.Background(), binaryArgs(lodestone()))
	if err != nil || res.Outcome != "switched" || !res.Verified {
		t.Fatalf("%+v %v", res, err)
	}
	log := m.execLog()
	idx := func(sub string) int {
		for i, l := range log {
			if strings.Contains(l, sub) {
				return i
			}
		}
		return -1
	}
	lastIdx := func(sub string) int {
		n := -1
		for i, l := range log {
			if strings.Contains(l, sub) {
				n = i
			}
		}
		return n
	}
	dl, sum, mv, ch := idx("/usr/bin/curl"), idx("/usr/bin/sha256sum -- "), idx("/usr/bin/mv -T"), lastIdx("/usr/bin/chmod 0755 -- ")
	if dl < 0 || !(dl < sum && sum < mv && mv < ch) {
		t.Fatalf("download, checksum, unpack, chmod must happen in this order: %v", log)
	}
	if !strings.Contains(log[dl], "--proto =https") || !strings.Contains(log[dl], "--proto-redir =https") || !strings.Contains(log[dl], "lodestone_core_x86_64") {
		t.Errorf("curl must be https only: %s", log[dl])
	}
	// no shell anywhere (the mock does not record the exec user; the download uses asProject in the code)
	for _, e := range m.execs {
		if strings.HasSuffix(e[1], "/sh") || strings.HasSuffix(e[1], "/bash") {
			t.Errorf("shell exec: %v", e)
		}
	}
	unit := string(m.files[cellA+"\x00/etc/systemd/system/"+svcA+".service"])
	for _, want := range []string{
		"User=project", "After=network-online.target", "NoNewPrivileges=true", "TemporaryFileSystem=/srv/project",
		"BindReadOnlyPaths=/srv/project/.releases/" + svcA, "BindPaths=/srv/project/data/" + svcA, "RestrictNamespaces=yes", "LockPersonality=yes",
		"ProtectProc=invisible", "ProtectKernelLogs=true", "ProtectClock=true", "ProtectHostname=true", "SystemCallFilter=@system-service", "UMask=0077",
		"RestrictAddressFamilies=AF_INET AF_INET6 AF_UNIX AF_NETLINK", "NoNewPrivileges=true", "ProtectSystem=strict", "PrivateTmp=true", "ProtectHome=true", "PrivateDevices=true",
		"ReadWritePaths=/srv/project/data/" + svcA, "WorkingDirectory=/srv/project/data/" + svcA, "Environment=PORT=16662",
		`ExecStart="/srv/project/.releases/` + svcA + `/current/lodestone" "--flag" "a \"q\" $$HOME 100%%"`,
	} {
		if !strings.Contains(unit, want) {
			t.Errorf("unit lacks %q:\n%s", want, unit)
		}
	}
	if strings.Contains(unit, "MemoryDenyWriteExecute") {
		t.Error("MemoryDenyWriteExecute must stay off (JVM programs)")
	}
	if !m.saw("/usr/bin/mkdir -p -- /srv/project/data /srv/project/data/"+svcA) || !m.saw("systemctl start "+svcA+"-cand.service") {
		t.Errorf("data dir and candidate: %v", log)
	}
	if !m.saw("-q --globoff --fail") {
		t.Errorf("curl needs -q and --globoff: %s", log[dl])
	}
	assertNoRootWriteBelowProject(t, m)
	if got := string(m.files[cellA+"\x00"+envDir+"/"+svcA+".env"]); got != "MODE=\"x\"\n" {
		t.Errorf("env file: %q", got)
	}
}

func TestDeployBinaryStopsWhenTheSumDoesNotMatch(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	status := 200
	b.healthURL = healthServer(t, &status)
	m.exec = func(argv []string) (int, string) {
		if argv[0] == "/usr/bin/sha256sum" {
			return 0, strings.Repeat("f", 64) + "  " + argv[len(argv)-1] + "\n"
		}
		return binaryExec(argv)
	}
	_, err := b.WorkloadDeploy(context.Background(), binaryArgs(lodestone()))
	if err == nil || !strings.Contains(err.Error(), "SHA-256") {
		t.Fatalf("a wrong checksum must fail the deploy: %v", err)
	}
	for _, sub := range []string{"/usr/bin/mv -T", "/usr/bin/tar", "systemctl start", "systemctl enable"} {
		if m.saw(sub) {
			t.Errorf("nothing may be unpacked, made executable or started after a failed check (%s): %v", sub, m.execLog())
		}
	}
	for _, l := range m.execLog() {
		if strings.Contains(l, "/usr/bin/chmod 0755") && strings.HasSuffix(l, "/lodestone") {
			t.Errorf("the entrypoint must not be made executable after a failed check: %s", l)
		}
	}
	if _, ok := m.files[cellA+"\x00/etc/systemd/system/"+svcA+".service"]; ok {
		t.Error("no unit may be written")
	}
}

func TestDeployBinaryArchivesAndEntrypointEscape(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	status := 200
	b.healthURL = healthServer(t, &status)
	m.exec = binaryExec
	tgz := ops.BinaryDeploy{URL: "https://h.example/a.tar.gz", SHA256: binSum, Archive: "tar.gz", Entrypoint: "bin/app"}
	if res, err := b.WorkloadDeploy(context.Background(), binaryArgs(tgz)); err != nil || res.Outcome != "switched" {
		t.Fatalf("%+v %v", res, err)
	}
	if !m.saw("/usr/bin/tar --extract --gzip") || !m.saw("--no-same-owner --no-same-permissions") {
		t.Errorf("tar argv: %v", m.execLog())
	}
	zip := tgz
	zip.Archive, zip.URL = "zip", "https://h.example/a.zip"
	if _, err := b.WorkloadDeploy(context.Background(), binaryArgs(zip)); err != nil || !m.saw("/usr/bin/unzip -q -o") {
		t.Errorf("unzip argv: %v %v", err, m.execLog())
	}
	// an entrypoint that resolves outside the release (symlink in the archive) is refused
	m.exec = func(argv []string) (int, string) {
		if argv[0] == "/usr/bin/readlink" && argv[1] == "-f" {
			return 0, "/etc/passwd\n"
		}
		return binaryExec(argv)
	}
	if _, err := b.WorkloadDeploy(context.Background(), binaryArgs(tgz)); err == nil {
		t.Error("an entrypoint outside the release must be refused")
	}
}

func TestDeployBinaryRollsBackAndSkipsTheCandidateForExclusiveVolume(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	status := 503
	b.healthURL = healthServer(t, &status)
	m.exec = binaryExec
	res, err := b.WorkloadDeploy(context.Background(), binaryArgs(lodestone()))
	if err != nil || res.Outcome != "rolled_back" || res.Verified {
		t.Fatalf("a failing candidate must roll back: %+v %v", res, err)
	}
	if m.saw("systemctl restart "+svcA+".service") || m.saw("systemctl enable") {
		t.Errorf("the live unit must stay untouched when the candidate fails: %v", m.execLog())
	}
	unitKey := cellA + "\x00/etc/systemd/system/" + svcA + ".service"
	if _, written := m.files[unitKey]; written {
		t.Error("a failed candidate must not rewrite the live unit (it would start the broken release at the next restart)")
	}
	// exclusive: no candidate, the live unit is replaced and rolled back to the previous revision when it fails
	m.execs = nil
	m.exec = func(argv []string) (int, string) {
		if argv[0] == "/usr/bin/readlink" && argv[1] != "-f" {
			return 0, "/srv/project/.releases/old\n"
		}
		if argv[0] == "/usr/bin/cat" {
			return 0, "OLD UNIT\n"
		}
		return binaryExec(argv)
	}
	a := binaryArgs(lodestone())
	a.ExclusiveVolume = true
	res, err = b.WorkloadDeploy(context.Background(), a)
	if err != nil || res.Outcome != "rolled_back" {
		t.Fatalf("%+v %v", res, err)
	}
	if m.saw("-cand.service") || !m.saw("/usr/bin/ln -sfn /srv/project/.releases/old") {
		t.Errorf("exclusive deploy: no candidate, previous revision restored: %v", m.execLog())
	}
	if got := string(m.files[unitKey]); got != "OLD UNIT\n" {
		t.Errorf("the rollback restores the unit of the previous release (entrypoint and args), got %q", got)
	}
}

func TestBinaryTLSProbe(t *testing.T) {
	_, b := newMock(t)
	srv := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) { w.WriteHeader(200) }))
	defer srv.Close()
	b.healthURL = func(_ string, _ int, p string) string { return srv.URL + p }
	if !b.probeOnce(context.Background(), "x", 1, ops.HealthCheck{Path: "/", TLS: true}) {
		t.Error("a TLS workload with a self-signed certificate must pass the probe")
	}
	if b.probeOnce(context.Background(), "x", 1, ops.HealthCheck{Path: "/"}) {
		t.Error("without tls the verifying client must reject the self-signed certificate")
	}
}

func TestBinaryDeleteRemovesTheDataDirOnPurge(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	status := 200
	b.healthURL = healthServer(t, &status)
	m.exec = binaryExec
	if _, err := b.WorkloadDeploy(context.Background(), binaryArgs(lodestone())); err != nil {
		t.Fatal(err)
	}
	m.execs = nil
	if _, err := b.WorkloadDelete(context.Background(), ops.WorkloadDeleteArgs{Cell: cellA, Service: svcA, PurgeData: true}); err != nil {
		t.Fatal(err)
	}
	if !m.saw("/usr/bin/rm -rf -- /srv/project/data/" + svcA) {
		t.Errorf("purge must remove the data dir: %v", m.execLog())
	}
	// without purge the data survives
	if _, err := b.WorkloadDeploy(context.Background(), binaryArgs(lodestone())); err != nil {
		t.Fatal(err)
	}
	m.execs = nil
	_, _ = b.WorkloadDelete(context.Background(), ops.WorkloadDeleteArgs{Cell: cellA, Service: svcA})
	if m.saw("/srv/project/data/") {
		t.Errorf("data must survive a delete without purgeData: %v", m.execLog())
	}
}

func TestBinaryValidation(t *testing.T) {
	ok := lodestone()
	if err := binaryArgs(ok).Validate(); err != nil {
		t.Fatalf("valid: %v", err)
	}
	bad := map[string]func(*ops.BinaryDeploy){
		"http url":         func(b *ops.BinaryDeploy) { b.URL = "http://h.example/x" },
		"file url":         func(b *ops.BinaryDeploy) { b.URL = "file:///etc/passwd" },
		"credentials":      func(b *ops.BinaryDeploy) { b.URL = "https://u:p@h.example/x" },
		"leading dash":     func(b *ops.BinaryDeploy) { b.URL = "-o/etc/x https://h.example/x" },
		"space in url":     func(b *ops.BinaryDeploy) { b.URL = "https://h.example/a b" },
		"no sha":           func(b *ops.BinaryDeploy) { b.SHA256 = "" },
		"upper sha":        func(b *ops.BinaryDeploy) { b.SHA256 = strings.ToUpper(binSum) },
		"short sha":        func(b *ops.BinaryDeploy) { b.SHA256 = "abc" },
		"archive kind":     func(b *ops.BinaryDeploy) { b.Archive = "rar" },
		"dotdot":           func(b *ops.BinaryDeploy) { b.Archive, b.Entrypoint = "tar.gz", "../x" },
		"absolute":         func(b *ops.BinaryDeploy) { b.Archive, b.Entrypoint = "tar.gz", "/bin/sh" },
		"archive no entry": func(b *ops.BinaryDeploy) { b.Archive, b.Entrypoint = "zip", "" },
		"path without arc": func(b *ops.BinaryDeploy) { b.Entrypoint = "a/b" },
		"nul arg":          func(b *ops.BinaryDeploy) { b.Args = []string{"a\x00b"} },
		"newline arg":      func(b *ops.BinaryDeploy) { b.Args = []string{"a\nb"} },
		"escape arg":       func(b *ops.BinaryDeploy) { b.Args = []string{"a\x1bb"} },
		"del arg":          func(b *ops.BinaryDeploy) { b.Args = []string{"a\x7fb"} },
		"tab arg":          func(b *ops.BinaryDeploy) { b.Args = []string{"a\tb"} },
		"long arg":         func(b *ops.BinaryDeploy) { b.Args = []string{strings.Repeat("a", ops.MaxBinaryArg+1)} },
		"many args":        func(b *ops.BinaryDeploy) { b.Args = make([]string, ops.MaxBinaryArgs+1) },
	}
	for name, mut := range bad {
		b := lodestone()
		mut(&b)
		if err := binaryArgs(b).Validate(); err == nil {
			t.Errorf("%s must be refused", name)
		}
	}
	// the field belongs to runtime binary only; runtime binary needs it and refuses a source
	a := binaryArgs(ok)
	a.Runtime = "auto"
	if err := a.Validate(); err == nil {
		t.Error("binary with another runtime must be op.invalid")
	}
	a = binaryArgs(ok)
	a.Binary = nil
	if err := a.Validate(); err == nil {
		t.Error("runtime binary without binary must be op.invalid")
	}
	a = binaryArgs(ok)
	a.Source = &ops.Source{Git: "https://h.example/x.git", Ref: "main"}
	if err := a.Validate(); err == nil {
		t.Error("runtime binary with a source must be op.invalid")
	}
}

// assertNoRootWriteBelowProject: root (uid 0) must not create, chown or write anything below /srv/project (H1: the project user
// can plant a symlink there, root would follow it); directory creation and the digest run as the project user.
func assertNoRootWriteBelowProject(t *testing.T, m *mockIncus) {
	t.Helper()
	for i, e := range m.execs {
		root := int(m.execOpts[i]["user"].(float64)) == 0
		argv := e[1:]
		if !root {
			continue
		}
		for _, a := range argv {
			if strings.HasPrefix(a, projectRoot+"/") && (strings.Contains(argv[0], "install") || strings.Contains(argv[0], "chown") || strings.Contains(argv[0], "chmod") || strings.Contains(argv[0], "mkdir")) {
				t.Errorf("root exec touches the project tree: %v", argv)
			}
		}
	}
	for key, hdr := range m.fileHdr {
		p := key[strings.Index(key, "\x00")+1:]
		if strings.HasPrefix(p, projectRoot+"/") && hdr.Get("X-Incus-uid") == "0" {
			t.Errorf("root writes %s below the project tree", p)
		}
	}
	for _, sub := range []string{"/usr/bin/mkdir -p -- /srv/project/data", "/usr/bin/sha256sum -- "} {
		found := false
		for i, e := range m.execs {
			if strings.Contains(strings.Join(e, " "), sub) {
				found = true
				if int(m.execOpts[i]["user"].(float64)) != projectUID {
					t.Errorf("%s must run as the project user", sub)
				}
			}
		}
		if !found {
			t.Errorf("expected %s", sub)
		}
	}
}

func TestDeployBinaryChecksDirectoriesAsProject(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	status := 200
	b.healthURL = healthServer(t, &status)
	m.exec = func(argv []string) (int, string) {
		if argv[0] == "/usr/bin/test" && argv[1] == "-O" && strings.HasSuffix(argv[2], "/data") {
			return 1, "" // the planted directory is not owned by the project user
		}
		return binaryExec(argv)
	}
	if _, err := b.WorkloadDeploy(context.Background(), binaryArgs(lodestone())); err == nil {
		t.Fatal("a data directory that fails the ownership/symlink check must fail the deploy")
	}
	if m.saw("systemctl enable") {
		t.Error("nothing may be started")
	}
	for i, e := range m.execs {
		if e[1] == "/usr/bin/test" && int(m.execOpts[i]["user"].(float64)) != projectUID && strings.Contains(strings.Join(e, " "), "/srv/project/data") {
			t.Errorf("directory checks run as the project user: %v", e)
		}
	}
}

func TestDeployBinaryRollsBackWhenTheSwitchFailsEarly(t *testing.T) {
	for _, failing := range []string{"daemon-reload", "enable", "restart"} {
		m, b := newMock(t)
		createCell(t, b, cellA)
		status := 200
		b.healthURL = healthServer(t, &status)
		switched := false
		m.exec = func(argv []string) (int, string) {
			if argv[0] == "/usr/bin/ln" {
				switched = true
			}
			if argv[0] == "/usr/bin/readlink" && argv[1] != "-f" {
				return 0, "/srv/project/.releases/old\n"
			}
			if argv[0] == "/usr/bin/systemctl" && argv[1] == failing && switched && !strings.HasSuffix(argv[len(argv)-1], "-cand.service") {
				return 1, ""
			}
			return binaryExec(argv)
		}
		res, err := b.WorkloadDeploy(context.Background(), binaryArgs(lodestone()))
		if err != nil || res.Outcome != "rolled_back" {
			t.Fatalf("%s failing after the switch must roll back, got %+v %v", failing, res, err)
		}
		if !m.saw("/usr/bin/ln -sfn /srv/project/.releases/old") {
			t.Errorf("%s: the previous link must be restored: %v", failing, m.execLog())
		}
	}
}
