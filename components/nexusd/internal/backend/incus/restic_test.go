package incus

import (
	"context"
	"crypto/sha256"
	"encoding/base64"
	"os"
	"path/filepath"
	"strings"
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
		return []byte(`{"id":"abc123","version":2}`), nil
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

func TestResticRestoreFilesAddsRestoredSuffixAndInPlaceProtectsFirst(t *testing.T) {
	m, b, f, pool := resticFixture(t)
	root := filepath.Join(pool, "containers", cellA, "rootfs")
	if err := os.MkdirAll(filepath.Join(root, "www"), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(root, "www", "index.php"), []byte("current"), 0o644); err != nil {
		t.Fatal(err)
	}
	snaps := `[{"id":"1a2b3c4d5e6f","short_id":"1a2b3c4d","time":"2026-11-26T10:00:00Z","paths":["/pool/snap/rootfs"],"tags":["cell:` + cellA + `"]}]`
	f.Script = func(args []string) ([]byte, error) {
		for i, a := range args {
			switch a {
			case "snapshots":
				return []byte(snaps), nil
			case "restore":
				target := args[i+2+0]
				_ = target
				for j, x := range args {
					if x == "--target" {
						d := filepath.Join(args[j+1], "www")
						_ = os.MkdirAll(d, 0o755)
						_ = os.WriteFile(filepath.Join(d, "index.php"), []byte("from backup"), 0o644)
					}
				}
				return []byte(`{"message_type":"summary","files_restored":1,"bytes_restored":11}`), nil
			}
		}
		return nil, nil
	}
	a := ops.ResticRestoreArgs{Target: localTarget(t.TempDir()), Passphrase: testPass, ResticSnapshotID: "1a2b3c4d", To: ops.ResticRestoreTo{Cell: cellA, Mode: "files", Paths: []string{"/www/index.php"}}}
	res, err := b.ResticRestore(context.Background(), a)
	if err != nil || res.FilesRestored != 1 || res.PreRestoreSnapshotID != nil {
		t.Fatalf("%+v %v", res, err)
	}
	if d, _ := os.ReadFile(filepath.Join(root, "www", "index.php")); string(d) != "current" {
		t.Error("existing file must not be overwritten without overwrite")
	}
	if d, _ := os.ReadFile(filepath.Join(root, "www", "index.php.restored")); string(d) != "from backup" {
		t.Errorf("restored copy missing: %q", d)
	}
	if es, _ := os.ReadDir(b.stageDir()); len(es) != 0 {
		t.Error("stage must be removed")
	}
	restore := strings.Join(f.Restic[len(f.Restic)-1].Args, " ")
	if !strings.Contains(restore, "restore 1a2b3c4d:/pool/snap/rootfs --target") || !strings.Contains(restore, "--include /www/index.php") {
		t.Errorf("restore argv %s", restore)
	}

	// in place: the cell is snapshotted first (N2) and the id is reported
	m.snaps[cellA] = nil
	a.To = ops.ResticRestoreTo{Cell: cellA, Mode: "in_place"}
	res, err = b.ResticRestore(context.Background(), a)
	if err != nil || res.PreRestoreSnapshotID == nil || !strings.HasPrefix(*res.PreRestoreSnapshotID, "snap-") {
		t.Fatalf("%+v %v", res, err)
	}
	// databases mode is not available and says so
	a.To = ops.ResticRestoreTo{Cell: cellA, Mode: "databases", Services: []string{"db"}}
	if _, err := b.ResticRestore(context.Background(), a); code(err) != ops.CodeBackend {
		t.Fatalf("%v", err)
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
