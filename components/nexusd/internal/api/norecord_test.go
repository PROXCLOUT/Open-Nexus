package api

import (
	"encoding/json"
	"os"
	"path/filepath"
	"testing"
)

// T-18 (B-20): when the event log cannot be written, operations that change
// something fail and change nothing; reads keep working.
func TestNoChangeWithoutRecord(t *testing.T) {
	e := newEnv(t)
	e.must("cell.create", `{"name":"@cellA","isolation":"standard","limits":{"cpu":1,"memoryMB":512,"diskGB":5}}`)
	logPath := filepath.Join(e.dir, EventLogFile)
	if err := os.Remove(logPath); err != nil {
		t.Fatal(err)
	}
	if err := os.Mkdir(logPath, 0o700); err != nil { // the file can no longer be opened for appending
		t.Fatal(err)
	}
	r := e.call("cell.create", `{"name":"@cellB","isolation":"standard","limits":{"cpu":1,"memoryMB":512,"diskGB":5}}`)
	if r.OK || r.Error.Code != "backend.error" {
		t.Fatalf("a change without a record must fail: %+v", r)
	}
	if r := e.call("cell.stop", `{"name":"@cellA"}`); r.OK {
		t.Fatalf("cell.stop must fail too: %+v", r)
	}
	var l struct {
		Cells []struct{ Name, State string }
	}
	r = e.call("cell.list", `null`)
	if !r.OK {
		t.Fatalf("reads keep working: %+v", r)
	}
	json.Unmarshal(r.Result, &l)
	if len(l.Cells) != 1 || l.Cells[0].State != "running" {
		t.Fatalf("nothing may have changed: %+v", l)
	}
}
