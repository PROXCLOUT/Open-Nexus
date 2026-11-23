package api

import (
	"encoding/json"
	"errors"
	"io"
	"net/http"
	"strings"
	"testing"
)

const mkCell = `{"name":"p-shop","isolation":"standard","limits":{"cpu":1,"memoryMB":512,"diskGB":5}}`

const deployWeb = `{"cell":"p-shop","service":"web","kind":"website","runtime":"static","source":null,"image":null,"catalog":null,"port":null,"env":null}`

func TestServiceOpsOverHTTP(t *testing.T) {
	e := newEnv(t)
	e.call("cell.create", mkCell)
	steps := []struct {
		op, args, code string
		status         int
	}{
		{"workload.status", `{"cell":"p-shop","service":"web"}`, "service.not_found", 404},
		{"workload.deploy", deployWeb, "", 200},
		{"workload.status", `{"cell":"p-shop","service":"web"}`, "", 200},
		{"workload.logs", `{"cell":"p-shop","service":"web","lines":10}`, "", 200},
		{"workload.stop", `{"cell":"p-shop","service":"web"}`, "", 200},
		{"workload.start", `{"cell":"p-shop","service":"web"}`, "", 200},
		{"workload.restart", `{"cell":"p-shop","service":"web"}`, "", 200},
		{"route.set", `{"host":"a.example.com","cell":"p-shop","service":"nope","port":80}`, "service.not_found", 404},
		{"route.set", `{"host":"a.example.com","cell":"p-shop","service":"web","port":80}`, "", 200},
		{"database.create", `{"cell":"p-shop","service":"db","engine":"mariadb","version":"11.4","database":"shop"}`, "", 200},
		{"database.create", `{"cell":"p-shop","service":"db","engine":"mariadb","version":"11.4","database":"shop"}`, "database.exists", 409},
		{"database.rotate_password", `{"cell":"p-shop","service":"db"}`, "", 200},
		{"database.delete", `{"cell":"p-shop","service":"db"}`, "", 200},
		{"database.delete", `{"cell":"p-shop","service":"db"}`, "database.not_found", 404},
		{"workload.delete", `{"cell":"p-shop","service":"web","purgeData":true}`, "", 200},
		{"workload.delete", `{"cell":"p-shop","service":"web","purgeData":true}`, "service.not_found", 404},
		{"cell.export", `{"name":"p-shop","snapshotId":"snap-none"}`, "snapshot.not_found", 404},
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
		`{"cell":"p-shop","service":"ww","kind":"website","runtime":"static","port":80}`: "op.invalid",
		// app without port
		`{"cell":"p-shop","service":"ww","kind":"app","runtime":"image","image":{"name":"nginx","tag":"1"}}`: "op.invalid",
		// app image with source
		`{"cell":"p-shop","service":"ww","kind":"app","runtime":"image","image":{"name":"nginx","tag":"1"},"source":{"git":"https://h/x.git","ref":"main"},"port":80}`: "op.invalid",
		// catalog needs compose + catalog
		`{"cell":"p-shop","service":"ww","kind":"catalog","runtime":"compose","port":80}`: "op.invalid",
		// unknown kind / bad runtime
		`{"cell":"p-shop","service":"ww","kind":"db","runtime":"static"}`:       "args.invalid",
		`{"cell":"p-shop","service":"ww","kind":"website","runtime":"compose"}`: "args.invalid",
		`{"cell":"p-shop","service":"W","kind":"website","runtime":"static"}`:   "args.invalid",
	}
	for args, code := range cases {
		if r := e.call("workload.deploy", args); r.Status != 400 || r.Error.Code != code {
			t.Errorf("%s: %+v (want %s)", args, r, code)
		}
	}
	for _, args := range []string{
		`{"cell":"p-shop","service":"aa","kind":"app","runtime":"image","image":{"name":"nginx","tag":"1"},"port":80,"env":{"A":"b"}}`,
		`{"cell":"p-shop","service":"bb","kind":"app","runtime":"auto","source":{"git":"https://h/x.git","ref":"main"},"port":3000}`,
		`{"cell":"p-shop","service":"cc","kind":"catalog","runtime":"compose","catalog":{"id":"wordpress","inputs":{"title":"x"}},"port":80}`,
	} {
		if r := e.call("workload.deploy", args); !r.OK {
			t.Errorf("%s: %+v", args, r)
		}
	}
}

func TestDatabasePasswordNotRepeatedInStatus(t *testing.T) {
	e := newEnv(t)
	e.call("cell.create", mkCell)
	r := e.call("database.create", `{"cell":"p-shop","service":"db","engine":"postgres","version":"16","database":"shop"}`)
	var res struct{ Password string }
	json.Unmarshal(r.Result, &res)
	if res.Password == "" {
		t.Fatalf("%+v", r)
	}
	st := e.call("workload.status", `{"cell":"p-shop","service":"db"}`)
	if strings.Contains(string(st.Result), res.Password) {
		t.Fatal("password leaked in status")
	}
}

func TestExportStreamOverHTTP(t *testing.T) {
	e := newEnv(t)
	e.call("cell.create", mkCell)
	e.call("workload.deploy", deployWeb)
	var snap struct{ ID string }
	json.Unmarshal(e.call("snapshot.create", `{"cell":"p-shop","label":"m"}`).Result, &snap)
	var exp struct {
		ExportID, TransferToken string
		SizeBytes               int
	}
	r := e.call("cell.export", `{"name":"p-shop","snapshotId":"`+snap.ID+`"}`)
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
