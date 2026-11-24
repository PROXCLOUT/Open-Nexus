package api

import (
	"encoding/json"
	"io/fs"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

const (
	resticPass = "PASSPHRASE-secret-0123456789-abcdefghijklmnop"
	resticPW   = "ftp-password-secret"
)

func resticTarget() string {
	return `"target":{"type":"ftp","config":{"host":"ftp.example.com","username":"backup","path":"/nexus"}}`
}

func resticArgs(class, rest string) string {
	return `{` + resticTarget() + `,"credentials":{"` + class + `":{"password":"` + resticPW + `"}},"passphrase":"` + resticPass + `"` + rest + `}`
}

func TestResticOverHTTPNeverLeaksSecrets(t *testing.T) {
	e := newEnv(t)
	e.call("cell.create", mkCell)
	var snap struct{ ID string }
	json.Unmarshal(e.call("snapshot.create", `{"cell":"@cellA","label":"m","quiesce":true}`).Result, &snap)

	if r := e.call("backup.restic.init", resticArgs("write", "")); !r.OK {
		t.Fatalf("%+v", r)
	}
	if r := e.call("backup.restic.init", resticArgs("write", "")); r.Error.Code != "backup.repository_exists" || r.Status != 409 {
		t.Fatalf("%+v", r)
	}
	bad := strings.Replace(resticArgs("read", ""), resticPass, "WRONG-PASSPHRASE-0123456789-abcdefghijklmnopqrs", 1)
	if r := e.call("backup.restic.status", bad); r.Error.Code != "backup.wrong_passphrase" {
		t.Fatalf("%+v", r)
	}
	if r := e.call("backup.restic.backup", resticArgs("write", `,"cell":"@cellA","snapshotId":"`+snap.ID+`","tags":[],"excludes":[],"limits":{"uploadKbps":null,"downloadKbps":null,"connections":5},"hooks":[],"databases":true`)); !r.OK {
		t.Fatalf("%+v", r)
	}
	if r := e.call("backup.restic.status", resticArgs("read", "")); !r.OK || !strings.Contains(string(r.Result), `"snapshotCount":1`) {
		t.Fatalf("%+v", r)
	}
	// plain FTP without opt-in, and a real forget without a second signature
	if r := e.call("backup.restic.init", strings.Replace(resticArgs("write", ""), `"path":"/nexus"`, `"path":"/n","ftpTls":"none"`, 1)); r.Error.Code != "backup.plain_ftp_not_allowed" || r.Status != 400 {
		t.Fatalf("%+v", r)
	}
	pol := `,"policy":{"hourly":0,"daily":7,"weekly":0,"monthly":0,"yearly":0},"prune":false,"dryRun":`
	if r := e.call("backup.restic.forget", resticArgs("maintenance", pol+"false")); r.Error.Code != "approval.required" {
		t.Fatalf("forget without approval: %+v", r)
	}
	if r := e.call("backup.restic.forget", resticArgs("read", pol+"true")); !r.OK {
		t.Fatalf("dry run needs no approval: %+v", r)
	}
	// nothing the node keeps contains a secret
	filepath.WalkDir(e.dir, func(p string, d fs.DirEntry, err error) error {
		if err == nil && !d.IsDir() {
			data, _ := os.ReadFile(p)
			for _, secret := range []string{resticPass, resticPW} {
				if strings.Contains(string(data), secret) {
					t.Errorf("secret found in %s", p)
				}
			}
		}
		return nil
	})
}
