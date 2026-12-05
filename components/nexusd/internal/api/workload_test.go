package api

import (
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"strings"
	"testing"
)

const mkCell = `{"name":"@cellA","isolation":"standard","limits":{"cpu":1,"memoryMB":512,"diskGB":5}}`

const deployWeb = `{"cell":"@cellA","service":"@web","kind":"website","runtime":"static","source":null,"image":null,"catalog":null,"port":null,"env":null}`

func TestServiceOpsOverHTTP(t *testing.T) {
	e := newEnv(t)
	e.call("cell.create", mkCell)
	steps := []struct {
		op, args, code string
		status         int
	}{
		{"workload.status", `{"cell":"@cellA","service":"@web"}`, "service.not_found", 404},
		{"workload.deploy", deployWeb, "", 200},
		{"workload.status", `{"cell":"@cellA","service":"@web"}`, "", 200},
		{"workload.logs", `{"cell":"@cellA","service":"@web","lines":10}`, "", 200},
		{"workload.stop", `{"cell":"@cellA","service":"@web"}`, "", 200},
		{"workload.start", `{"cell":"@cellA","service":"@web"}`, "", 200},
		{"workload.restart", `{"cell":"@cellA","service":"@web"}`, "", 200},
		{"route.set", `{"host":"a.example.com","cell":"@cellA","service":"@nope","port":80}`, "service.not_found", 404},
		{"route.set", `{"host":"a.example.com","cell":"@cellA","service":"@web","port":80}`, "", 200},
		{"database.create", `{"cell":"@cellA","service":"@db","engine":"mariadb","version":"11.4","database":"shop"}`, "", 200},
		{"database.create", `{"cell":"@cellA","service":"@db","engine":"mariadb","version":"11.4","database":"shop"}`, "database.exists", 409},
		{"database.rotate_password", `{"cell":"@cellA","service":"@db"}`, "", 200},
		{"database.delete", `{"cell":"@cellA","service":"@db"}`, "", 200},
		{"database.delete", `{"cell":"@cellA","service":"@db"}`, "database.not_found", 404},
		{"workload.delete", `{"cell":"@cellA","service":"@web","purgeData":true}`, "", 200},
		{"workload.delete", `{"cell":"@cellA","service":"@web","purgeData":true}`, "service.not_found", 404},
		{"cell.export", `{"name":"@cellA","snapshotId":"snap-none"}`, "snapshot.not_found", 404},
	}
	for _, s := range steps {
		if r := e.call(s.op, s.args); r.Error.Code != s.code || r.Status != s.status {
			t.Fatalf("%s: %+v (want %s/%d)", s.op, r, s.code, s.status)
		}
	}
}

func TestDeployKindRules(t *testing.T) {
	e := newEnv(t)
	e.call("cell.create", mkCell)
	cases := map[string]string{
		// website: port must be null
		`{"cell":"@cellA","service":"@ww","kind":"website","runtime":"static","port":80}`: "op.invalid",
		// app without port
		`{"cell":"@cellA","service":"@ww","kind":"app","runtime":"auto","source":{"git":"https://h/x.git","ref":"main"}}`: "op.invalid",
		// app image with source
		`{"cell":"@cellA","service":"@ww","kind":"app","runtime":"image","image":{"name":"nginx","tag":"1","digest":"sha256:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"},"source":{"git":"https://h/x.git","ref":"main"},"port":80,"limits":{"cpu":1,"memoryMB":512,"diskGB":5}}`: "op.invalid",
		// catalog needs compose + catalog
		`{"cell":"@cellA","service":"@ww","kind":"catalog","runtime":"compose","port":80}`: "op.invalid",
		// unknown kind / bad runtime
		`{"cell":"@cellA","service":"@ww","kind":"@db","runtime":"static"}`:      "args.invalid",
		`{"cell":"@cellA","service":"@ww","kind":"website","runtime":"compose"}`: "args.invalid",
		`{"cell":"@cellA","service":"W","kind":"website","runtime":"static"}`:    "args.invalid",
	}
	for args, code := range cases {
		if r := e.call("workload.deploy", args); r.Status != 400 || r.Error.Code != code {
			t.Errorf("%s: %+v (want %s)", args, r, code)
		}
	}
	for _, args := range []string{
		`{"cell":"@cellA","service":"@bb","kind":"app","runtime":"auto","source":{"git":"https://h/x.git","ref":"main"},"port":3000}`,
		`{"cell":"@cellA","service":"@cc","kind":"catalog","runtime":"compose","catalog":{"id":"wordpress","inputs":{"title":"x"}},"port":80}`,
	} {
		if r := e.call("workload.deploy", args); !r.OK {
			t.Errorf("%s: %+v", args, r)
		}
	}
}

func TestDatabasePasswordNotRepeatedInStatus(t *testing.T) {
	e := newEnv(t)
	e.call("cell.create", mkCell)
	r := e.call("database.create", `{"cell":"@cellA","service":"@db","engine":"postgres","version":"16","database":"shop"}`)
	var res struct{ Password string }
	json.Unmarshal(r.Result, &res)
	if res.Password == "" {
		t.Fatalf("%+v", r)
	}
	st := e.call("workload.status", `{"cell":"@cellA","service":"@db"}`)
	if strings.Contains(string(st.Result), res.Password) {
		t.Fatal("password leaked in status")
	}
}

func TestExportStreamOverHTTP(t *testing.T) {
	e := newEnv(t)
	e.call("cell.create", mkCell)
	e.call("workload.deploy", deployWeb)
	var snap struct{ ID string }
	json.Unmarshal(e.call("snapshot.create", `{"cell":"@cellA","label":"m"}`).Result, &snap)
	var exp struct {
		ExportID, TransferToken string
		SizeBytes               int
	}
	r := e.call("cell.export", `{"name":"@cellA","snapshotId":"`+snap.ID+`"}`)
	json.Unmarshal(r.Result, &exp)
	if !r.OK || exp.ExportID == "" {
		t.Fatalf("%+v", r)
	}
	get := func(id, token string) (int, []byte) {
		req, _ := http.NewRequest("GET", e.srv.URL+"/v1/exports/"+id, nil) // note: no signature
		if token != "" {
			req.Header.Set("X-Nexus-Transfer-Token", token)
		}
		resp, err := http.DefaultClient.Do(req)
		if err != nil {
			t.Fatal(err)
		}
		defer resp.Body.Close()
		b, _ := io.ReadAll(resp.Body)
		return resp.StatusCode, b
	}
	if st, _ := get(exp.ExportID, ""); st != 401 {
		t.Fatalf("missing token: %d", st)
	}
	if st, _ := get("exp-unknown", "x"); st != 404 {
		t.Fatalf("unknown id: %d", st)
	}
	st, body := get(exp.ExportID, exp.TransferToken)
	if st != 200 || len(body) != exp.SizeBytes {
		t.Fatalf("%d, %d bytes (want %d)", st, len(body), exp.SizeBytes)
	}
	if st, _ := get(exp.ExportID, exp.TransferToken); st != 404 {
		t.Fatalf("reuse: %d", st)
	}
}

func TestNodeInfoAndGate(t *testing.T) {
	e := newEnv(t)
	r := e.call("node.info", `null`)
	var info struct {
		PublicKey, Mode string
		Joined          bool
	}
	json.Unmarshal(r.Result, &info)
	if !r.OK || info.Mode != "standalone" || !strings.Contains(info.PublicKey, "PUBLIC KEY") {
		t.Fatalf("%+v", r)
	}
	e.h.Gate = func() error { return errors.New("not joined") }
	if r := e.call("cell.list", `null`); r.Status != 409 || r.Error.Code != "node.not_joined" {
		t.Fatalf("%+v", r)
	}
	if r := e.call("node.info", `null`); !r.OK {
		t.Fatalf("node.info must stay available: %+v", r)
	}
}

func TestStoreScriptRunOverHTTP(t *testing.T) {
	e := newEnv(t)
	e.call("cell.create", mkCell)
	script := "echo hi\n"
	sum := sha256.Sum256([]byte(script))
	args := `{"cell":"@cellA","service":null,"itemId":"local.demo","version":"1.0.0","phase":"uninstall","script":"echo hi\n","scriptSha256":"` + hex.EncodeToString(sum[:]) +
		`","env":{"APP_TOKEN":"supersecret"},"secretKeys":["APP_TOKEN"],"timeoutSeconds":60}`
	r := e.call("store.script.run", args)
	if !r.OK || strings.Contains(string(r.Result), "supersecret") || !strings.Contains(string(r.Result), "APP_TOKEN=***") {
		t.Fatalf("%+v %s", r, r.Result)
	}
	// uninstall takes the protected snapshot first (ADR-0017), and the event never holds env values
	if r.Event == nil || r.Event.Metadata["protected_snapshot"] == nil || strings.Contains(fmt.Sprint(r.Event.Metadata), "supersecret") || r.Event.Metadata["phase"] != "uninstall" {
		t.Fatalf("event: %+v", r.Event)
	}
	if r = e.call("store.script.run", strings.Replace(args, `echo hi`, `echo no`, 1)); r.Error.Code != "store.script_hash_mismatch" || r.Status != 400 {
		t.Fatalf("hash mismatch: %+v", r)
	}
	if r = e.call("store.script.run", strings.Replace(args, `"@cellA"`, `"@cellB"`, 1)); r.Error.Code != "cell.not_found" {
		t.Fatalf("unknown cell: %+v", r)
	}
}
