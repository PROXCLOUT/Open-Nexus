package ops

import (
	"strings"
	"testing"
)

func decode(t *testing.T, op, raw string) *Error {
	t.Helper()
	_, e := Specs[op].Decode([]byte(raw))
	return e
}

func ftp(cfg string) string {
	return `{"target":{"type":"ftp","config":` + cfg + `},"credentials":{"write":{"password":"top-secret-pw"}},"passphrase":"` + strings.Repeat("p", 40) + `"}`
}

func TestFTPDefaultsToFTPSAndPlainNeedsOptIn(t *testing.T) {
	if e := decode(t, "backup.restic.init", ftp(`{"host":"ftp.example.com","username":"u"}`)); e != nil {
		t.Fatalf("explicit TLS is the default: %v", e)
	}
	if e := decode(t, "backup.restic.init", ftp(`{"host":"ftp.example.com","username":"u","ftpTls":"implicit","port":990}`)); e != nil {
		t.Fatal(e)
	}
	if e := decode(t, "backup.restic.init", ftp(`{"host":"ftp.example.com","username":"u","ftpTls":"none"}`)); e == nil || e.Code != CodeBackupPlainFTP {
		t.Fatalf("plain FTP without opt-in: %v", e)
	}
	if e := decode(t, "backup.restic.init", ftp(`{"host":"ftp.example.com","username":"u","ftpTls":"none","allowPlainFtp":false}`)); e == nil || e.Code != CodeBackupPlainFTP {
		t.Fatalf("explicit false: %v", e)
	}
	if e := decode(t, "backup.restic.init", ftp(`{"host":"ftp.example.com","username":"u","ftpTls":"none","allowPlainFtp":true}`)); e != nil {
		t.Fatalf("opt-in: %v", e)
	}
	if e := decode(t, "backup.restic.init", ftp(`{"host":"ftp.example.com","username":"u","allowPlainFtp":true}`)); e == nil || e.Code != CodeBackupTargetInvalid {
		t.Fatalf("opt-in without ftpTls none must be refused: %v", e)
	}
}

func TestTargetFieldsMustMatchTheType(t *testing.T) {
	for name, cfg := range map[string]string{
		"s3 field on ftp":   `{"host":"h.example","username":"u","bucket":"abc"}`,
		"missing host":      `{"username":"u"}`,
		"shell in host":     `{"host":"h;rm","username":"u"}`,
		"traversal in path": `{"host":"h.example","username":"u","path":"/a/../b"}`,
		"bad port":          `{"host":"h.example","username":"u","port":70000}`,
	} {
		if e := decode(t, "backup.restic.init", ftp(cfg)); e == nil {
			t.Errorf("%s accepted", name)
		}
	}
	sftp := `{"target":{"type":"sftp","config":{"host":"h.example","username":"u"}},"credentials":{"write":{"privateKey":"k"}},"passphrase":"` + strings.Repeat("p", 40) + `"}`
	if e := decode(t, "backup.restic.init", sftp); e == nil {
		t.Fatal("sftp without hostKeyFingerprint (no trust on first use)")
	}
}

func TestResticStrictness(t *testing.T) {
	base := ftp(`{"host":"h.example","username":"u"}`)
	if e := decode(t, "backup.restic.init", strings.Replace(base, `"passphrase"`, `"extra":1,"passphrase"`, 1)); e == nil || e.Code != CodeOpInvalid {
		t.Fatalf("unknown field: %v", e)
	}
	if e := decode(t, "backup.restic.init", strings.Replace(base, strings.Repeat("p", 40), "short", 1)); e == nil {
		t.Fatal("short passphrase")
	}
	if e := decode(t, "backup.restic.init", strings.Replace(base, `"write"`, `"read"`, 1)); e == nil {
		t.Fatal("init with read credentials")
	}
}

func TestForgetApprovalOnlyWithoutDryRun(t *testing.T) {
	pol := `,"policy":{"hourly":0,"daily":7,"weekly":0,"monthly":0,"yearly":0},"prune":true,"dryRun":`
	a, e := Specs["backup.restic.forget"].Decode([]byte(rsBase(`"maintenance"`, pol+`false`)))
	if e != nil {
		t.Fatal(e)
	}
	if Specs["backup.restic.forget"].Target(a) == "" || !Specs["backup.restic.forget"].Destructive(a) {
		t.Fatal("a real forget needs the second signature and counts as destructive")
	}
	a, e = Specs["backup.restic.forget"].Decode([]byte(rsBase(`"read"`, pol+`true`)))
	if e != nil || Specs["backup.restic.forget"].Target(a) != "" || Specs["backup.restic.forget"].Destructive(a) {
		t.Fatalf("dry run: %v", e)
	}
	if e := decode(t, "backup.restic.forget", rsBase(`"read"`, pol+`false`)); e == nil {
		t.Fatal("a real forget with read credentials")
	}
}

func TestErrorsNeverContainSecrets(t *testing.T) {
	for _, raw := range []string{
		strings.Replace(ftp(`{"host":"h.example","username":"u"}`), `"passphrase"`, `"x":1,"passphrase"`, 1),
		ftp(`{"host":"h.example","username":"u","port":"top-secret-pw"}`),
		ftp(`{"host":"top-secret-pw;","username":"u"}`),
	} {
		e := decode(t, "backup.restic.init", raw)
		if e == nil {
			t.Fatal("must fail")
		}
		if strings.Contains(e.Message, "top-secret-pw") || strings.Contains(e.Message, strings.Repeat("p", 40)) {
			t.Fatalf("secret in error: %s", e.Message)
		}
	}
}

func TestResticPaths(t *testing.T) {
	for _, p := range []string{"/", "/app/sub-a", "/a.b/c"} {
		if !ValidBackupPath(p) {
			t.Errorf("%q must be valid", p)
		}
	}
	for _, p := range []string{"", "app", "/a/../b", "/a//b", "/a/./b", "/a b", "/a;b"} {
		if ValidBackupPath(p) {
			t.Errorf("%q must be invalid", p)
		}
	}
}
