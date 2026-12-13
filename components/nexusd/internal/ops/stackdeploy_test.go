package ops

import (
	"encoding/json"
	"strings"
	"testing"
)

const (
	tsStack  = "st-01jabcdefghjkmnpqrstvwxyz0"
	tsCommit = "0123456789abcdef0123456789abcdef01234567"
	tsSum    = "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef"
)

func stackDeployJSON(mut func(m map[string]any)) []byte {
	m := map[string]any{
		"cell": "c-01h00000000000000000000001", "service": "s-01h00000000000000000000009", "label": "Shop", "kind": "app", "runtime": "compose",
		"source": map[string]any{"git": "ssh://git@github.com/acme/shop.git", "ref": tsCommit},
		"env":    map[string]any{"app": map[string]any{"A": "b"}},
		"stack": map[string]any{
			"id": tsStack, "ref": "refs/heads/main", "commit": tsCommit, "composeSha256": tsSum,
			"services": map[string]any{"app": map[string]any{"limits": map[string]any{"cpu": 1, "memoryMB": 256, "diskGB": 2}, "routePort": 8080}},
			"volumes":  map[string]any{"data": map[string]any{"sizeGB": 2}},
		},
	}
	if mut != nil {
		mut(m)
	}
	b, _ := json.Marshal(m)
	return b
}

func TestStackDeployArgsDecode(t *testing.T) {
	if _, err := Specs["workload.deploy"].Decode(stackDeployJSON(nil)); err != nil {
		t.Fatalf("a valid stack deploy: %v", err)
	}
	set := func(path string, v any) func(map[string]any) {
		return func(m map[string]any) {
			cur := m
			parts := strings.Split(path, ".")
			for _, p := range parts[:len(parts)-1] {
				cur = cur[p].(map[string]any)
			}
			if v == nil {
				delete(cur, parts[len(parts)-1])
			} else {
				cur[parts[len(parts)-1]] = v
			}
		}
	}
	bad := map[string]func(map[string]any){
		"the ref is not a commit":          set("source.ref", "refs/heads/main"),
		"ref and commit differ":            set("source.ref", strings.Repeat("a", 40)),
		"flat env":                         set("env", map[string]any{"__flat": 1}),
		"env of an unknown service":        set("env", map[string]any{"nope": map[string]any{"A": "b"}}),
		"a port of its own":                set("port", 8080),
		"policy exceptions":                set("policyExceptions", []any{"compose.privileged"}),
		"a bad composeSha256":              set("stack.composeSha256", "xyz"),
		"a bad stack id":                   set("stack.id", "st-1"),
		"a service name with an uppercase": set("stack.services", map[string]any{"App": map[string]any{"limits": map[string]any{"cpu": 1, "memoryMB": 256, "diskGB": 2}}}),
		"no services":                      set("stack.services", map[string]any{}),
		"a volume without size":            set("stack.volumes", map[string]any{"data": map[string]any{"sizeGB": 0}}),
		"a public port that is reserved":   set("stack.services.app.publicPorts", []any{map[string]any{"proto": "tcp", "containerPort": 80, "publicPort": 22}}),
		"health with tcp and http":         set("stack.services.app.health", map[string]any{"tcp": 80, "http": "/", "port": 80}),
		"another runtime":                  set("runtime", "image"),
		"unknown field in stack":           set("stack.extra", true),
		"an invalid egress entry":          set("stack.egress", []any{"smtp.example.com:25"}),
	}
	for name, mut := range bad {
		if name == "flat env" {
			mut = func(m map[string]any) { m["env"] = map[string]any{"A": "b"} }
		}
		if _, err := Specs["workload.deploy"].Decode(stackDeployJSON(mut)); err == nil {
			t.Errorf("%s must be refused", name)
		}
	}
}

func TestComposeServiceArgs(t *testing.T) {
	cell, svc := `"cell":"c-01h00000000000000000000001","service":"s-01h00000000000000000000009"`, ""
	_ = svc
	for _, op := range []string{"workload.status", "workload.start", "workload.stop", "workload.restart", "workload.delete"} {
		if _, err := Specs[op].Decode([]byte(`{` + cell + `,"composeService":"db"}`)); err != nil {
			t.Errorf("%s: %v", op, err)
		}
		if _, err := Specs[op].Decode([]byte(`{` + cell + `,"composeService":"DB;rm"}`)); err == nil {
			t.Errorf("%s: a bad composeService must be refused", op)
		}
	}
	if _, err := Specs["workload.logs"].Decode([]byte(`{` + cell + `,"lines":10,"composeService":"db"}`)); err != nil {
		t.Errorf("workload.logs: %v", err)
	}
	// databases have no compose services
	for _, op := range []string{"database.delete", "database.rotate_password"} {
		if _, err := Specs[op].Decode([]byte(`{` + cell + `,"composeService":"db"}`)); err == nil {
			t.Errorf("%s must refuse composeService", op)
		}
	}
}

func TestStackKeyOpsSpecs(t *testing.T) {
	for _, op := range []string{"stack.key.create", "stack.key.rotate", "stack.key.delete"} {
		if _, err := Specs[op].Decode([]byte(`{"stackId":"` + tsStack + `"}`)); err != nil {
			t.Errorf("%s: %v", op, err)
		}
		if _, err := Specs[op].Decode([]byte(`{"stackId":"../etc"}`)); err == nil {
			t.Errorf("%s: a path in stackId must be refused", op)
		}
		if _, err := Specs[op].Decode([]byte(`{"stackId":"` + tsStack + `","extra":1}`)); err == nil {
			t.Errorf("%s: unknown fields must be refused", op)
		}
	}
	if !ReadOnly("stack.approvals.list") || ReadOnly("stack.key.create") {
		t.Error("only stack.approvals.list is read-only")
	}
	if d := Specs["stack.key.delete"].Destructive; d == nil || !d(nil) {
		t.Error("stack.key.delete is destructive")
	}
}
