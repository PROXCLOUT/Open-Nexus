package incus

import (
	"context"
	"crypto/sha256"
	"encoding/base64"
	"net/http"
	"os"
	"path/filepath"
	"strings"
	"syscall"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/hostexec"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

const testPass = "abcdefghijklmnopqrstuvwxyz0123456789_-AB"

func resticFixture(t *testing.T) (*mockIncus, *Backend, *hostexec.Fake, string) {
	t.Helper()
	m, b := newMock(t)
	pool := t.TempDir()
	b.PoolDir = pool
	b.ResticTmp = filepath.Join(t.TempDir(), "run")
	f := &hostexec.Fake{}
	b.Restic = f
	createCell(t, b, cellA)
	return m, b, f, pool
}

func localTarget(dir string) ops.BackupTarget {
	return ops.BackupTarget{Type: "local", Config: ops.BackupTargetConfig{Path: &dir}}
}

func TestResticBackupReadsTheSnapshotDirectoryAndKeepsSecretsOutOfArgv(t *testing.T) {
	m, b, f, pool := resticFixture(t)
	m.instances[cellA]["config"].(map[string]string)["volatile.idmap.base"] = "1000000"
	root := filepath.Join(pool, "containers-snapshots", cellA, "snap-0a1b2c3d", "rootfs")
	if err := os.MkdirAll(root, 0o755); err != nil {
		t.Fatal(err)
	}
	var pwFile, pwContent string
	f.Script = func(args []string) ([]byte, error) {
		for i, a := range args {
			if a == "--password-file" {
				pwFile = args[i+1]
				d, _ := os.ReadFile(pwFile)
				pwContent = string(d)
				if st, _ := os.Stat(pwFile); st.Mode().Perm() != 0o600 {
					t.Errorf("password file mode %v", st.Mode())
				}
			}
		}
		return []byte(`{"message_type":"status","percent_done":0.5}` + "\n" + `{"message_type":"summary","files_new":12,"files_changed":1,"data_added":4096,"total_bytes_processed":9000,"snapshot_id":"1a2b3c4d"}` + "\n"), nil
	}
	snap := "snap-0a1b2c3d"
	up := 512
	res, err := b.ResticBackup(context.Background(), ops.ResticBackupArgs{
		Target: localTarget(t.TempDir()), Passphrase: testPass, Cell: cellA, SnapshotID: &snap,
		Tags: []string{"manual"}, Excludes: []string{"*.log"}, Limits: ops.ResticLimits{UploadKbps: &up},
	})
	if err != nil || res.ResticSnapshotID != "1a2b3c4d" || res.FilesNew != 12 || res.BytesAdded != 4096 {
		t.Fatalf("%+v %v", res, err)
	}
	call := strings.Join(f.Restic[0].Args, " ")
	for _, want := range []string{"backup", "--tag cell:" + cellA, "--tag idmap:1000000", "--tag manual", "--exclude *.log", "--limit-upload 512", root} {
		if !strings.Contains(call, want) {
			t.Errorf("argv lacks %q: %s", want, call)
		}
	}
	if pwContent != testPass {
		t.Error("restic did not get the passphrase through the file")
	}
	if strings.Contains(call, testPass) || strings.Contains(strings.Join(f.Restic[0].Env, " "), testPass) {
		t.Error("passphrase leaked into argv or environment")
	}
	if _, err := os.Stat(pwFile); !os.IsNotExist(err) {
		t.Error("password file must be removed after the call")
	}
}

func TestResticBackupRefusesWhenSnapshotIsNotADirectory(t *testing.T) {
	_, b, _, _ := resticFixture(t)
	snap := "snap-0a1b2c3d"
	_, err := b.ResticBackup(context.Background(), ops.ResticBackupArgs{Target: localTarget(t.TempDir()), Passphrase: testPass, Cell: cellA, SnapshotID: &snap})
	if code(err) != ops.CodeBackupPathNotFound {
		t.Fatalf("%v", err)
	}
}

func keyLine(host string) (string, string) {
	blob := []byte("fake-ed25519-host-key-blob-for-the-test")
	sum := sha256.Sum256(blob)
	return host + " ssh-ed25519 " + base64.StdEncoding.EncodeToString(blob) + "\n", "SHA256:" + base64.RawStdEncoding.EncodeToString(sum[:])
}

func sftpTarget(fp string) ops.BackupTarget {
	h, u, p, path := "10.77.0.5", "e2e", 22, "/backups/repo"
	return ops.BackupTarget{Type: "sftp", Config: ops.BackupTargetConfig{Host: &h, Port: &p, Username: &u, Path: &path, HostKeyFingerprint: &fp}}
}

func TestResticSftpPinsTheHostKeyAndNeverTrustsOnFirstUse(t *testing.T) {
	_, b, f, _ := resticFixture(t)
	ex := b.Exec.(*hostexec.Fake)
	line, fp := keyLine("10.77.0.5")
	ex.Out = map[string]string{hostexec.SSHKeyscan + " -p 22 -t ed25519,ecdsa,rsa -T 10 10.77.0.5": "# 10.77.0.5:22 SSH-2.0-OpenSSH\n" + line}
	var kh, key string
	f.Script = func(args []string) ([]byte, error) {
		for _, a := range args {
			if strings.HasPrefix(a, "sftp.command=") {
				for _, w := range strings.Fields(a) {
					if strings.HasPrefix(w, "UserKnownHostsFile=") {
						d, _ := os.ReadFile(strings.TrimPrefix(w, "UserKnownHostsFile="))
						kh = string(d)
					}
				}
				for i, w := range strings.Fields(a) {
					if w == "-i" {
						d, _ := os.ReadFile(strings.Fields(a)[i+1])
						key = string(d)
					}
				}
			}
		}
		return []byte("{\n  \"version\": 2,\n  \"id\": \"abc123\",\n  \"chunker_polynomial\": \"2bdeb9102a37f1\"\n}\n"), nil
	}
	creds := ops.BackupCredentials{Write: map[string]string{"privateKey": "-----BEGIN OPENSSH PRIVATE KEY-----\nAAAA\n-----END OPENSSH PRIVATE KEY-----"}}
	res, err := b.ResticInit(context.Background(), ops.ResticInitArgs{Target: sftpTarget(fp), Credentials: creds, Passphrase: testPass})
	if err != nil || res.RepositoryID != "abc123" || res.Version != 2 || !res.Created {
		t.Fatalf("%+v %v", res, err)
	}
	if kh != line {
		t.Errorf("known_hosts must hold exactly the pinned key, got %q", kh)
	}
	if !strings.HasSuffix(key, "-----END OPENSSH PRIVATE KEY-----\n") {
		t.Errorf("private key file must end with a newline: %q", key)
	}
	call := f.Restic[0].Args
	if call[0] != "-r" || call[1] != "sftp:e2e@10.77.0.5:/backups/repo" {
		t.Errorf("repository %v", call[:2])
	}
	if !strings.Contains(strings.Join(call, " "), "StrictHostKeyChecking=yes") || strings.Contains(strings.Join(call, " "), "BEGIN") {
		t.Errorf("ssh command %v", call)
	}

	// another fingerprint: refused before restic is started
	f.Restic = nil
	_, err = b.ResticInit(context.Background(), ops.ResticInitArgs{Target: sftpTarget("SHA256:" + strings.Repeat("A", 43)), Credentials: creds, Passphrase: testPass})
	if code(err) != ops.CodeBackupHostKeyMismatch || len(f.Restic) != 0 {
		t.Fatalf("%v, restic calls %d", err, len(f.Restic))
	}
	// nothing from keyscan: target unreachable
	ex.Out = nil
	_, err = b.ResticInit(context.Background(), ops.ResticInitArgs{Target: sftpTarget(fp), Credentials: creds, Passphrase: testPass})
	if code(err) != ops.CodeBackupTargetDown {
		t.Fatalf("%v", err)
	}
}

func TestResticSftpRelativePathStaysRelative(t *testing.T) {
	_, b, f, _ := resticFixture(t)
	ex := b.Exec.(*hostexec.Fake)
	line, fp := keyLine("10.77.0.5")
	ex.Out = map[string]string{hostexec.SSHKeyscan + " -p 22 -t ed25519,ecdsa,rsa -T 10 10.77.0.5": line}
	f.Script = func([]string) ([]byte, error) { return []byte(`{"id":"x","version":2}`), nil }
	tg := sftpTarget(fp)
	rel := "q22-repo"
	tg.Config.Path = &rel
	creds := ops.BackupCredentials{Write: map[string]string{"privateKey": "KEY"}}
	if _, err := b.ResticInit(context.Background(), ops.ResticInitArgs{Target: tg, Credentials: creds, Passphrase: testPass}); err != nil {
		t.Fatal(err)
	}
	if r := f.Restic[0].Args[1]; r != "sftp:e2e@10.77.0.5:q22-repo" {
		t.Errorf("a relative path must stay relative (found on the real host: /q22-repo is the filesystem root): %s", r)
	}
}

func TestResticErrorsAreStableCodesWithoutRawOutput(t *testing.T) {
	_, b, f, _ := resticFixture(t)
	for class, want := range map[string]string{
		hostexec.ClassWrongPassphrase: ops.CodeBackupWrongPassphrase, hostexec.ClassNotFound: ops.CodeBackupRepoNotFound,
		hostexec.ClassExists: ops.CodeBackupRepoExists, hostexec.ClassUnreachable: ops.CodeBackupTargetDown,
	} {
		f.Script = func([]string) ([]byte, error) { return nil, &hostexec.ResticError{Exit: 1, Class: class} }
		_, err := b.ResticStatus(context.Background(), ops.ResticStatusArgs{Target: localTarget(t.TempDir()), Passphrase: testPass})
		if code(err) != want {
			t.Errorf("%s: %v", class, err)
		}
	}
}

func TestResticUnsupportedTargetTypesAreRefusedClearly(t *testing.T) {
	_, b, _, _ := resticFixture(t)
	bucket := "bkt"
	_, err := b.ResticInit(context.Background(), ops.ResticInitArgs{Target: ops.BackupTarget{Type: "b2", Config: ops.BackupTargetConfig{Bucket: &bucket}}, Credentials: ops.BackupCredentials{Write: map[string]string{"keyId": "k", "applicationKey": "v"}}, Passphrase: testPass})
	if code(err) != ops.CodeBackupTargetInvalid {
		t.Fatalf("%v", err)
	}
}

func TestResticS3KeysTravelInTheEnvironmentOnly(t *testing.T) {
	_, b, f, _ := resticFixture(t)
	f.Script = func([]string) ([]byte, error) { return []byte(`[]`), nil }
	bucket, ep, region, pfx := "bkt", "https://fsn1.your-objectstorage.com", "fsn1", "nexus/a"
	ps := true
	tgt := ops.BackupTarget{Type: "s3", Config: ops.BackupTargetConfig{Bucket: &bucket, Endpoint: &ep, Region: &region, Prefix: &pfx, PathStyle: &ps}}
	_, err := b.ResticSnapshots(context.Background(), ops.ResticSnapshotsArgs{Target: tgt, Credentials: ops.BackupCredentials{Read: map[string]string{"accessKeyId": "AKIAEXAMPLE", "secretAccessKey": "s3cr3tvalue"}}, Passphrase: testPass})
	if err != nil {
		t.Fatal(err)
	}
	c := f.Restic[0]
	if strings.Contains(strings.Join(c.Args, " "), "s3cr3tvalue") || !strings.Contains(strings.Join(c.Env, " "), "AWS_SECRET_ACCESS_KEY=s3cr3tvalue") {
		t.Errorf("secret handling: args %v", c.Args)
	}
	if c.Args[1] != "s3:https://fsn1.your-objectstorage.com/bkt/nexus/a" || !strings.Contains(strings.Join(c.Args, " "), "s3.bucket-lookup=path") {
		t.Errorf("repo %v", c.Args)
	}
}

// stageRestore makes the fake restic "restore" a hostile tree into the --target directory, like a snapshot of a cell whose
// customer controls everything: a symlink www -> /etc, a file below it is impossible in one tree, so the hostile parts are the
// link itself, hardlinks, a device node (not creatable without root: a fifo stands in), setuid files and odd names.
func hostileRestore(t *testing.T, hostEtc string) func(args []string) ([]byte, error) {
	snaps := `[{"id":"1a2b3c4d5e6f","short_id":"1a2b3c4d","time":"t","paths":["/pool/snap/rootfs"],"tags":["cell:` + cellA + `","idmap:1000000"]}]`
	return func(args []string) ([]byte, error) {
		for i, a := range args {
			switch a {
			case "snapshots":
				return []byte(snaps), nil
			case "--target":
				tree := args[i+1]
				must := func(err error) {
					if err != nil {
						t.Fatal(err)
					}
				}
				must(os.Symlink(hostEtc, filepath.Join(tree, "www")))                  // www -> /etc (a host path)
				must(os.Symlink("../../../../etc/shadow", filepath.Join(tree, "rel"))) // relative escape
				must(os.WriteFile(filepath.Join(tree, "a.txt"), []byte("data"), 0o644))
				must(os.Link(filepath.Join(tree, "a.txt"), filepath.Join(tree, "hard.txt"))) // hardlink
				must(os.WriteFile(filepath.Join(tree, "suid"), []byte("x"), 0o755))
				must(os.Chmod(filepath.Join(tree, "suid"), 0o755|os.ModeSetuid|os.ModeSetgid))
				must(syscall.Mkfifo(filepath.Join(tree, "pipe"), 0o644)) // special file stands in for a device node
				return []byte(`{"message_type":"summary","files_restored":5}`), nil
			}
		}
		return nil, nil
	}
}

func TestResticRestoreNeverWritesAHostPathAndDropsDangerousNodes(t *testing.T) {
	m, b, f, pool := resticFixture(t)
	hostEtc := t.TempDir() // plays the host's /etc
	sentinel := filepath.Join(hostEtc, "passwd")
	if err := os.WriteFile(sentinel, []byte("untouched"), 0o644); err != nil {
		t.Fatal(err)
	}
	// the cell rootfs on the pool also has the hostile link: restore must not write through it either
	rootfs := filepath.Join(pool, "containers", cellA, "rootfs")
	if err := os.MkdirAll(rootfs, 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(hostEtc, filepath.Join(rootfs, "www")); err != nil {
		t.Fatal(err)
	}
	f.Script = hostileRestore(t, hostEtc)
	res, err := b.ResticRestore(context.Background(), ops.ResticRestoreArgs{Target: localTarget(t.TempDir()), Passphrase: testPass, ResticSnapshotID: "1a2b3c4d", To: ops.ResticRestoreTo{Cell: cellA, Mode: "new_cell", Overwrite: true}})
	if err != nil {
		t.Fatal(err)
	}
	// 4 files/links pushed (www link, rel link, a.txt, hard.txt, suid = 5); the fifo is skipped
	if res.FilesRestored != 5 {
		t.Errorf("restored %d", res.FilesRestored)
	}
	// nothing on the host changed: the Incus API was the only writer
	if d, _ := os.ReadFile(sentinel); string(d) != "untouched" {
		t.Error("host file changed")
	}
	if es, _ := os.ReadDir(hostEtc); len(es) != 1 {
		t.Errorf("host directory got new entries: %v", es)
	}
	if es, _ := os.ReadDir(rootfs); len(es) != 1 {
		t.Errorf("the pool rootfs must not be written by nexusd: %v", es)
	}
	key := func(p string) string { return cellA + "\x00" + p }
	// symlinks arrive as symlinks (type symlink, target as body), not as followed content
	if h := m.fileHdr[key("/www")]; h.Get("X-Incus-type") != "symlink" || string(m.files[key("/www")]) != hostEtc {
		t.Errorf("www: %v %q", h, m.files[key("/www")])
	}
	if m.fileHdr[key("/rel")].Get("X-Incus-type") != "symlink" {
		t.Error("rel must be a symlink")
	}
	// hardlink: its own regular file with its own content, never a link
	if h := m.fileHdr[key("/hard.txt")]; h.Get("X-Incus-type") != "file" || string(m.files[key("/hard.txt")]) != "data" {
		t.Errorf("hard.txt: %v", h)
	}
	// setuid and setgid are dropped
	if mode := m.fileHdr[key("/suid")].Get("X-Incus-mode"); mode != "0755" {
		t.Errorf("suid file mode %q", mode)
	}
	if _, ok := m.files[key("/pipe")]; ok {
		t.Error("special files must not be restored")
	}
	// ids: the snapshot's host ids are turned into the ids inside the cell (idmap:1000000 tag), ids outside become 65534
	if m.fileHdr[key("/a.txt")].Get("X-Incus-uid") == "" {
		t.Error("uid header missing")
	}
	if es, _ := os.ReadDir(b.stageDir()); len(es) != 0 {
		t.Error("stage must be removed")
	}
}

func TestResticRestoreStagingIsPrivateAndNamesAreChecked(t *testing.T) {
	_, b, _, _ := resticFixture(t)
	parent, tree, err := b.newStage()
	if err != nil {
		t.Fatal(err)
	}
	defer os.RemoveAll(parent)
	if st, _ := os.Stat(parent); st.Mode().Perm() != 0o700 {
		t.Errorf("stage mode %v", st.Mode())
	}
	if st, _ := os.Stat(b.stageDir()); st.Mode().Perm() != 0o700 {
		t.Errorf("stage root mode %v", st.Mode())
	}
	if !strings.HasPrefix(tree, b.NodeDir) || strings.HasPrefix(tree, b.poolDir()) {
		t.Errorf("stage must be outside every cell: %s", tree)
	}
	for _, bad := range []string{"", "x", "/../etc/passwd", "/a/../b", "/a//b", "/a/./b", "/a\x00b"} {
		if cleanRel(bad) == nil {
			t.Errorf("%q must be refused", bad)
		}
	}
	if cleanRel("/www/index.php") != nil {
		t.Error("good path refused")
	}
	// a symlinked stage root is refused
	_ = os.RemoveAll(b.stageDir())
	if err := os.Symlink(t.TempDir(), b.stageDir()); err != nil {
		t.Fatal(err)
	}
	if _, _, err := b.newStage(); err == nil {
		t.Error("a symlinked staging root must be refused")
	}
}

func TestResticContainerIDShift(t *testing.T) {
	for _, c := range []struct{ raw, base, want int }{{1000000, 1000000, 0}, {1001000, 1000000, 1000}, {5, 1000000, 65534}, {2000000, 1000000, 65534}, {33, 0, 33}, {1000000, 0, 65534}} {
		if got := containerID(c.raw, c.base); got != c.want {
			t.Errorf("%+v -> %d", c, got)
		}
	}
}

func TestResticRestoreFilesAddsRestoredSuffixAndInPlaceProtectsFirst(t *testing.T) {
	m, b, f, _ := resticFixture(t)
	snaps := `[{"id":"1a2b3c4d5e6f","short_id":"1a2b3c4d","time":"t","paths":["/pool/snap/rootfs"],"tags":["cell:` + cellA + `"]}]`
	f.Script = func(args []string) ([]byte, error) {
		for i, a := range args {
			if a == "snapshots" {
				return []byte(snaps), nil
			}
			if a == "--target" {
				d := filepath.Join(args[i+1], "www")
				_ = os.MkdirAll(d, 0o755)
				_ = os.WriteFile(filepath.Join(d, "index.php"), []byte("from backup"), 0o644)
			}
		}
		return nil, nil
	}
	// the cell already has /www/index.php: the restored copy gets a suffix
	m.exec = func(argv []string) (int, string) {
		if len(argv) > 1 && argv[0] == "/usr/bin/find" && argv[1] == "/www/index.php" {
			return 0, "f\t4\t644\t1.0\t0:0\t0\t0\t\tindex.php\x00"
		}
		return 0, ""
	}
	a := ops.ResticRestoreArgs{Target: localTarget(t.TempDir()), Passphrase: testPass, ResticSnapshotID: "1a2b3c4d", To: ops.ResticRestoreTo{Cell: cellA, Mode: "files", Paths: []string{"/www/index.php"}}}
	res, err := b.ResticRestore(context.Background(), a)
	if err != nil || res.FilesRestored != 1 || res.PreRestoreSnapshotID != nil {
		t.Fatalf("%+v %v", res, err)
	}
	if _, ok := m.files[cellA+"\x00/www/index.php.restored"]; !ok {
		t.Errorf("suffix missing")
	}
	if _, ok := m.files[cellA+"\x00/www/index.php"]; ok {
		t.Error("existing file must not be overwritten without overwrite")
	}
	restore := strings.Join(f.Restic[len(f.Restic)-1].Args, " ")
	if !strings.Contains(restore, "restore 1a2b3c4d:/pool/snap/rootfs --target") || !strings.Contains(restore, "--include /www/index.php") || strings.Contains(restore, "/containers/") {
		t.Errorf("restore argv %s", restore)
	}
	// in place: the cell is snapshotted first (N2) and the id is reported
	a.To = ops.ResticRestoreTo{Cell: cellA, Mode: "in_place"}
	m.exec = nil
	res, err = b.ResticRestore(context.Background(), a)
	if err != nil || res.PreRestoreSnapshotID == nil || !strings.HasPrefix(*res.PreRestoreSnapshotID, "snap-") {
		t.Fatalf("%+v %v", res, err)
	}
	a.To = ops.ResticRestoreTo{Cell: cellA, Mode: "databases", Services: []string{"db"}}
	if _, err := b.ResticRestore(context.Background(), a); code(err) != ops.CodeBackend {
		t.Fatalf("%v", err)
	}
}

func TestResticBackupStoresLinksAsLinksAndRefusesALinkedSnapshotRoot(t *testing.T) {
	_, b, f, pool := resticFixture(t)
	secret := filepath.Join(t.TempDir(), "shadow")
	_ = os.WriteFile(secret, []byte("root:secret"), 0o600)
	snap := "snap-0a1b2c3d"
	root := filepath.Join(pool, "containers-snapshots", cellA, snap, "rootfs")
	_ = os.MkdirAll(root, 0o755)
	if err := os.Symlink(secret, filepath.Join(root, "evil")); err != nil { // evil -> /etc/shadow inside the snapshot
		t.Fatal(err)
	}
	f.Script = func([]string) ([]byte, error) {
		return []byte(`{"message_type":"summary","snapshot_id":"1a2b3c4d"}`), nil
	}
	if _, err := b.ResticBackup(context.Background(), ops.ResticBackupArgs{Target: localTarget(t.TempDir()), Passphrase: testPass, Cell: cellA, SnapshotID: &snap}); err != nil {
		t.Fatal(err)
	}
	args := f.Restic[0].Args
	// restic gets only the snapshot root and flags from the grammar; it has no option to dereference links, and the grammar
	// refuses everything that would read other paths
	if args[len(args)-1] != root || strings.Contains(strings.Join(args, " "), "files-from") {
		t.Errorf("argv %v", args)
	}
	for _, bad := range []string{"--files-from", "--exclude-file", "--ignore-inode", "--one-file-system", "--stdin-from-command"} {
		if hostexec.CheckRestic(append([]string{"-r", "/r", "--password-file", "/p", "backup", bad, "/etc/shadow"}, root)) == nil {
			t.Errorf("%s must not pass the grammar", bad)
		}
	}
	// a snapshot whose rootfs is itself a link out of the pool is refused
	snap2 := "snap-0b1b2c3d"
	d2 := filepath.Join(pool, "containers-snapshots", cellA, snap2)
	_ = os.MkdirAll(d2, 0o755)
	if err := os.Symlink(filepath.Dir(secret), filepath.Join(d2, "rootfs")); err != nil {
		t.Fatal(err)
	}
	f.Restic = nil
	_, err := b.ResticBackup(context.Background(), ops.ResticBackupArgs{Target: localTarget(t.TempDir()), Passphrase: testPass, Cell: cellA, SnapshotID: &snap2})
	if code(err) != ops.CodeBackupPathNotFound || len(f.Restic) != 0 {
		t.Fatalf("%v (%d restic calls)", err, len(f.Restic))
	}
}

func TestResticForgetPassesOnlyTheTypedPolicyAndCountsRemovedSnapshots(t *testing.T) {
	_, b, f, _ := resticFixture(t)
	f.Script = func(args []string) ([]byte, error) {
		for _, a := range args {
			if a == "stats" {
				return []byte(`{"total_size":1000}`), nil
			}
			if a == "forget" {
				return []byte(`[{"keep":[{"id":"a"},{"id":"b"}],"remove":[{"id":"c"}]}]`), nil
			}
		}
		return nil, nil
	}
	res, err := b.ResticForget(context.Background(), ops.ResticForgetArgs{Target: localTarget(t.TempDir()), Passphrase: testPass, Policy: ops.ResticPolicy{Daily: 7, Weekly: 4}, Prune: true})
	if err != nil || res.KeptSnapshots != 2 || res.RemovedSnapshots != 1 {
		t.Fatalf("%+v %v", res, err)
	}
	var forget string
	for _, c := range f.Restic {
		if strings.Contains(strings.Join(c.Args, " "), " forget") {
			forget = strings.Join(c.Args, " ")
		}
	}
	if !strings.Contains(forget, "--keep-daily 7") || !strings.Contains(forget, "--keep-weekly 4") || !strings.Contains(forget, "--prune") || strings.Contains(forget, "--keep-hourly") {
		t.Errorf("forget argv %s", forget)
	}
}

func TestResticLsReturnsOneLevelAndSnapshotsParseTags(t *testing.T) {
	_, b, f, _ := resticFixture(t)
	snaps := `[{"id":"1a2b3c4d5e6f","short_id":"1a2b3c4d","time":"2026-11-26T10:00:00Z","paths":["/p/rootfs"],"tags":["cell:` + cellA + `","manual"],"summary":{"total_files_processed":3,"total_bytes_processed":99}}]`
	f.Script = func(args []string) ([]byte, error) {
		for _, a := range args {
			if a == "ls" {
				return []byte(`{"struct_type":"snapshot","id":"1a2b3c4d5e6f"}` + "\n" +
					`{"struct_type":"node","path":"/www","type":"dir"}` + "\n" +
					`{"struct_type":"node","path":"/www/index.php","type":"file","size":11,"mtime":"2026-11-26T09:00:00Z"}` + "\n" +
					`{"struct_type":"node","path":"/www/sub/deep.txt","type":"file","size":1}` + "\n"), nil
			}
		}
		return []byte(snaps), nil
	}
	sn, err := b.ResticSnapshots(context.Background(), ops.ResticSnapshotsArgs{Target: localTarget(t.TempDir()), Passphrase: testPass, Cell: cellA})
	if err != nil || len(sn.Snapshots) != 1 || sn.Snapshots[0].Cell != cellA || sn.Snapshots[0].Files != 3 || sn.Snapshots[0].ResticSnapshotID != "1a2b3c4d" {
		t.Fatalf("%+v %v", sn, err)
	}
	ls, err := b.ResticLs(context.Background(), ops.ResticLsArgs{Target: localTarget(t.TempDir()), Passphrase: testPass, ResticSnapshotID: "1a2b3c4d", Path: "/www", Limit: 10})
	if err != nil || len(ls.Entries) != 1 || ls.Entries[0].Name != "index.php" || *ls.Entries[0].SizeBytes != 11 {
		t.Fatalf("%+v %v", ls, err)
	}
}

func TestResticVerifyRestoresIntoATemporaryDirectoryAndRemovesIt(t *testing.T) {
	_, b, f, _ := resticFixture(t)
	var staged string
	f.Script = func(args []string) ([]byte, error) {
		for i, a := range args {
			if a == "snapshots" {
				return []byte(`[{"id":"1a2b3c4d5e6f","short_id":"1a2b3c4d","time":"t","paths":["/p/rootfs"],"tags":[]}]`), nil
			}
			if a == "--target" {
				staged = args[i+1]
				_ = os.WriteFile(filepath.Join(staged, "f.txt"), []byte("x"), 0o644)
			}
		}
		return nil, nil
	}
	res, err := b.ResticVerify(context.Background(), ops.ResticVerifyArgs{Target: localTarget(t.TempDir()), Passphrase: testPass, ResticSnapshotID: "1a2b3c4d", Cell: cellA})
	if err != nil || !res.OK || len(res.Checks) != 2 || res.Checks[0].ID != "restore" {
		t.Fatalf("%+v %v", res, err)
	}
	if _, err := os.Stat(staged); !os.IsNotExist(err) {
		t.Error("the restore test must remove its copy")
	}
}

func TestBackupTargetTestLocalProbesWriteAndRead(t *testing.T) {
	_, b, f, _ := resticFixture(t)
	dir := t.TempDir()
	f.Script = func(args []string) ([]byte, error) { return []byte(`{"id":"x","version":2}`), nil }
	res, err := b.BackupTargetTest(context.Background(), ops.BackupTargetTestArgs{Target: localTarget(dir), Probe: true})
	if err != nil || !res.Reachable || !res.Write || !res.Read || res.DeleteDenied != nil {
		t.Fatalf("%+v %v", res, err)
	}
	if !strings.Contains(strings.Join(f.Restic[0].Args, " "), dir+"/.nexus-probe") {
		t.Errorf("probe repository must sit next to the real one: %v", f.Restic[0].Args)
	}
}

func TestResticRestoreToleratesMetadataOnlyErrorsButNotMissingFiles(t *testing.T) {
	m, b, f, _ := resticFixture(t)
	snaps := `[{"id":"1a2b3c4d5e6f","short_id":"1a2b3c4d","time":"t","paths":["/p/rootfs"],"tags":[]}]`
	summary := func(done int) []byte {
		return []byte(`{"message_type":"summary","total_files":3,"files_restored":` + string(rune('0'+done)) + `}`)
	}
	mk := func(done int) func([]string) ([]byte, error) {
		return func(args []string) ([]byte, error) {
			for i, a := range args {
				if a == "snapshots" {
					return []byte(snaps), nil
				}
				if a == "--target" {
					_ = os.WriteFile(filepath.Join(args[i+1], "su"), []byte("x"), 0o755)
					// like the real host: chmod of a setuid binary refused by RestrictSUIDSGID -> exit 1 with the summary
					return summary(done), &hostexec.ResticError{Exit: 1, Class: hostexec.ClassOther, Detail: "ignoring error for /usr/bin/su: chmod: operation not permitted"}
				}
			}
			return nil, nil
		}
	}
	a := ops.ResticRestoreArgs{Target: localTarget(t.TempDir()), Passphrase: testPass, ResticSnapshotID: "1a2b3c4d", To: ops.ResticRestoreTo{Cell: cellA, Mode: "new_cell", Overwrite: true}}
	f.Script = mk(3)
	if _, err := b.ResticRestore(context.Background(), a); err != nil {
		t.Fatalf("all files restored, only metadata failed: %v", err)
	}
	if _, ok := m.files[cellA+"\x00/su"]; !ok {
		t.Error("the file must still be placed")
	}
	// real output: no summary, only refused chmod calls
	f.Script = func(args []string) ([]byte, error) {
		for i, x := range args {
			if x == "snapshots" {
				return []byte(snaps), nil
			}
			if x == "--target" {
				_ = os.WriteFile(filepath.Join(args[i+1], "su2"), []byte("x"), 0o755)
				return nil, &hostexec.ResticError{Exit: 1, Class: hostexec.ClassOther, MetadataOnly: true}
			}
		}
		return nil, nil
	}
	if _, err := b.ResticRestore(context.Background(), a); err != nil {
		t.Fatalf("metadata-only errors without summary: %v", err)
	}
	f.Script = mk(2)
	if _, err := b.ResticRestore(context.Background(), a); err == nil {
		t.Error("missing files must fail")
	}
}

func TestResticRestoreReplacesAnExistingSymlink(t *testing.T) {
	m, b, f, _ := resticFixture(t)
	snaps := `[{"id":"1a2b3c4d5e6f","short_id":"1a2b3c4d","time":"t","paths":["/p/rootfs"],"tags":[]}]`
	f.Script = func(args []string) ([]byte, error) {
		for i, a := range args {
			if a == "snapshots" {
				return []byte(snaps), nil
			}
			if a == "--target" {
				_ = os.Symlink("/usr/bin/gawk", filepath.Join(args[i+1], "awk"))
			}
		}
		return nil, nil
	}
	// a fresh Debian cell already has /awk (like /etc/alternatives/awk): the real file API answers "file exists" for a symlink push
	m.files[cellA+"\x00/awk"] = []byte("/usr/bin/mawk")
	m.fileHdr[cellA+"\x00/awk"] = http.Header{"X-Incus-Type": {"symlink"}}
	a := ops.ResticRestoreArgs{Target: localTarget(t.TempDir()), Passphrase: testPass, ResticSnapshotID: "1a2b3c4d", To: ops.ResticRestoreTo{Cell: cellA, Mode: "new_cell", Overwrite: true}}
	if _, err := b.ResticRestore(context.Background(), a); err != nil {
		t.Fatal(err)
	}
	if string(m.files[cellA+"\x00/awk"]) != "/usr/bin/gawk" {
		t.Errorf("symlink not replaced: %q", m.files[cellA+"\x00/awk"])
	}
}

func TestResticRestoreReplacesARunningBinary(t *testing.T) {
	m, b, f, _ := resticFixture(t)
	snaps := `[{"id":"1a2b3c4d5e6f","short_id":"1a2b3c4d","time":"t","paths":["/p/rootfs"],"tags":[]}]`
	f.Script = func(args []string) ([]byte, error) {
		for i, a := range args {
			if a == "snapshots" {
				return []byte(snaps), nil
			}
			if a == "--target" {
				_ = os.WriteFile(filepath.Join(args[i+1], "dbus-daemon"), []byte("new binary"), 0o755)
			}
		}
		return nil, nil
	}
	m.busy = map[string]bool{cellA + "\x00/dbus-daemon": true}
	m.files[cellA+"\x00/dbus-daemon"] = []byte("old binary")
	a := ops.ResticRestoreArgs{Target: localTarget(t.TempDir()), Passphrase: testPass, ResticSnapshotID: "1a2b3c4d", To: ops.ResticRestoreTo{Cell: cellA, Mode: "new_cell", Overwrite: true}}
	if _, err := b.ResticRestore(context.Background(), a); err != nil {
		t.Fatalf("text file busy must be handled: %v", err)
	}
	if string(m.files[cellA+"\x00/dbus-daemon"]) != "new binary" {
		t.Errorf("binary not replaced: %q", m.files[cellA+"\x00/dbus-daemon"])
	}
}
