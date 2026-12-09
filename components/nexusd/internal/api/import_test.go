package api

import (
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"io"
	"net/http"
	"strconv"
	"strings"
	"testing"
)

// MN-30: a move between nodes. Node A exports, the relay pushes the bytes into node B's staging area (PUT /v1/imports/{ticket}), B imports
// from it. Here both ends are fake nexusd handlers and the test plays the relay.
func TestStagedImportBetweenNodes(t *testing.T) {
	a, b := newEnv(t), newEnv(t)
	a.must("cell.create", mkCell)
	a.must("workload.deploy", deployWeb)
	var snap struct{ ID string }
	json.Unmarshal(a.must("snapshot.create", `{"cell":"@cellA","label":"m"}`).Result, &snap)
	var exp struct {
		ExportID, TransferToken, SHA256 string
		SizeBytes                       int64
	}
	json.Unmarshal(a.must("cell.export", `{"name":"@cellA","snapshotId":"`+snap.ID+`"}`).Result, &exp)
	req, _ := http.NewRequest("GET", a.srv.URL+"/v1/exports/"+exp.ExportID, nil)
	req.Header.Set("X-Nexus-Transfer-Token", exp.TransferToken)
	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		t.Fatal(err)
	}
	data, _ := io.ReadAll(resp.Body)
	resp.Body.Close()

	prepArgs := `{"sha256":"` + exp.SHA256 + `","sizeBytes":` + strconv.FormatInt(exp.SizeBytes, 10) + `}`
	var prep struct{ ImportID, Ticket string }
	json.Unmarshal(b.must("cell.import.prepare", prepArgs).Result, &prep)
	if prep.ImportID == "" || prep.Ticket == "" {
		t.Fatal("no import id or ticket")
	}
	importArgs := func(id, sha string) string {
		return `{"name":"@cellA","isolation":"standard","limits":{"cpu":1,"memoryMB":512,"diskGB":5},"from":{"importId":"` + id + `","sha256":"` + sha + `"}}`
	}
	// nothing staged yet: refused
	if r := b.call("cell.import", importArgs(prep.ImportID, exp.SHA256)); r.OK || r.Error.Code != "export.not_found" {
		t.Fatalf("import before the stream: %+v", r)
	}
	// a guessed ticket is refused
	if st, _ := put(t, b.srv.URL+"/v1/imports/"+strings.Repeat("a", 43), data); st != 401 {
		t.Fatalf("guessed ticket: %d", st)
	}
	if st, body := put(t, b.srv.URL+"/v1/imports/"+prep.Ticket, data); st != 200 {
		t.Fatalf("push: %d %s", st, body)
	}
	// the ticket is single-use
	if st, _ := put(t, b.srv.URL+"/v1/imports/"+prep.Ticket, data); st != 401 {
		t.Fatalf("second push: %d", st)
	}
	// a wrong hash in cell.import is refused and does not consume the staged export
	other := sha256.Sum256([]byte("x"))
	if r := b.call("cell.import", importArgs(prep.ImportID, hex.EncodeToString(other[:]))); r.OK {
		t.Fatal("import with another hash")
	}
	r := b.must("cell.import", importArgs(prep.ImportID, exp.SHA256))
	if !strings.Contains(string(r.Result), "c-01h00000000000000000000001") {
		t.Fatalf("import: %s", r.Result)
	}
	// consumed: a second import of the same staged export fails (B removes the cell first so cell.exists does not hide it)
	if r := b.call("cell.import", strings.Replace(importArgs(prep.ImportID, exp.SHA256), "@cellA", "@cellB", 1)); r.OK || r.Error.Code != "export.not_found" {
		t.Fatalf("second import of one staged export: %+v", r)
	}
	// the mixed form is refused at decoding
	mixed := `{"name":"@cellB","isolation":"standard","limits":{"cpu":1,"memoryMB":512,"diskGB":5},"from":{"importId":"` + prep.ImportID + `","address":"127.0.0.1:1","sha256":"` + exp.SHA256 + `"}}`
	if r := b.call("cell.import", mixed); r.OK || r.Error.Code != "args.invalid" {
		t.Fatalf("mixed from: %+v", r)
	}
}

// MN-30: the stream must have exactly the announced size and hash; a failed stream leaves nothing behind and burns the ticket.
func TestStagedImportRefusesWrongStream(t *testing.T) {
	b := newEnv(t)
	data := []byte(strings.Repeat("payload", 100))
	sum := sha256.Sum256(data)
	prep := func(size int) (string, string) {
		var p struct{ ImportID, Ticket string }
		json.Unmarshal(b.must("cell.import.prepare", `{"sha256":"`+hex.EncodeToString(sum[:])+`","sizeBytes":`+strconv.Itoa(size)+`}`).Result, &p)
		return p.ImportID, p.Ticket
	}
	for name, c := range map[string]struct {
		size int
		body []byte
	}{
		"longer":     {len(data), append(append([]byte{}, data...), 'x')},
		"shorter":    {len(data), data[:len(data)-1]},
		"other data": {len(data), []byte(strings.Repeat("PAYLOAD", 100))},
	} {
		id, tk := prep(c.size)
		if st, body := put(t, b.srv.URL+"/v1/imports/"+tk, c.body); st != 400 || !strings.Contains(body, "transfer.integrity") {
			t.Errorf("%s: %d %s", name, st, body)
		}
		if st, _ := put(t, b.srv.URL+"/v1/imports/"+tk, data); st != 401 {
			t.Errorf("%s: the ticket survived a failed stream", name)
		}
		if r := b.call("cell.import", `{"name":"@cellA","isolation":"standard","limits":{"cpu":1,"memoryMB":512,"diskGB":5},"from":{"importId":"`+id+`","sha256":"`+hex.EncodeToString(sum[:])+`"}}`); r.OK {
			t.Errorf("%s: a failed stream was importable", name)
		}
	}
	for _, bad := range []string{`{"sha256":"zz","sizeBytes":1}`, `{"sha256":"` + hex.EncodeToString(sum[:]) + `","sizeBytes":0}`, `{"sha256":"` + hex.EncodeToString(sum[:]) + `","sizeBytes":9999999999}`} {
		if r := b.call("cell.import.prepare", bad); r.OK || r.Error.Code != "args.invalid" {
			t.Errorf("prepare %s: %+v", bad, r)
		}
	}
	// at most 8 imports wait at once
	n := 0
	for i := 0; i < 12; i++ {
		if r := b.call("cell.import.prepare", `{"sha256":"`+hex.EncodeToString(sum[:])+`","sizeBytes":10}`); r.OK {
			n++
		} else if r.Error.Code != "transfer.busy" {
			t.Fatalf("prepare: %+v", r)
		}
	}
	if n != 8 {
		t.Fatalf("%d imports may wait", n)
	}
}
