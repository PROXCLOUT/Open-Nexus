package api

import (
	"strings"
	"testing"
)

// node.ports.set, inventory.collect and wp.clone through the signed pipeline (fake backend).
func TestQ21OpsThroughThePipeline(t *testing.T) {
	e := newEnv(t)
	r := e.call("node.ports.set", `{"forwards":[{"role":"edge","proto":"tcp","hostPort":443,"cellPort":443}]}`)
	if !r.OK || !strings.Contains(string(r.Result), `"appliedAt"`) || r.Event == nil || r.Event.Category != "security" {
		t.Fatalf("%+v", r)
	}
	r = e.call("node.ports.set", `{"forwards":[{"role":"mail","proto":"tcp","hostPort":143,"cellPort":143}]}`)
	if r.OK || r.Error.Code != "ports.forbidden" || r.Status != 400 {
		t.Fatalf("%+v", r)
	}
	r = e.call("node.ports.set", `{}`)
	if r.OK || r.Error.Code != "args.invalid" {
		t.Fatalf("the whole list is required: %+v", r)
	}
	r = e.call("inventory.collect", `{"scope":"node","include":["apt"]}`)
	if !r.OK || !strings.Contains(string(r.Result), `"components":[]`) {
		t.Fatalf("%+v", r)
	}
	r = e.call("wp.clone", `{"cell":"@cellA","service":"@web","path":"/var/www/html","fromSnapshot":"s1","targetUrl":"https://staging.example.com","discourageIndexing":true,"disableMail":true}`)
	if r.OK || r.Error.Code != "cell.not_found" {
		t.Fatalf("%+v", r)
	}
	r = e.call("system.update.apply", `{"version":"9.9.9"}`)
	if !r.OK {
		t.Fatalf("the fake backend still simulates the update: %+v", r)
	}
}
