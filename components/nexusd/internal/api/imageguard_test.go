package api

import (
	"strconv"
	"strings"
	"testing"
)

const imgDigest = `"sha256:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"`

const deployImg = `{"cell":"@cellA","service":"@aa","kind":"app","runtime":"image","image":{"name":"nginx","tag":"1","digest":` + imgDigest + `},"port":80,` +
	`"limits":{"cpu":1,"memoryMB":512,"diskGB":5},"ports":[{"name":"web","proto":"tcp","containerPort":80,"public":false}]}`

// callAs sends one op as the given actor.
func (e *env) callAs(actor, op, args string) reply {
	seq++
	return e.postAs(`{"requestId":"r`+strconv.Itoa(seq)+`","op":"`+op+`","args":`+args+`}`, e.now, e.priv, actor)
}

// Phase 1 (ADR-0028): a container image comes from an operator-curated template. nexusd fails closed on the actor type:
// user, agent, extension and support are refused with image.operator_only (403), system and automation pass.
func TestImageIsOperatorOnly(t *testing.T) {
	e := newEnv(t)
	e.must("cell.create", mkCell)
	for _, a := range []string{"user:u1", "agent:a1", "extension:x1", "support:s1"} {
		for op, args := range map[string]string{"workload.deploy": deployImg, "image.resolve": `{"name":"nginx","tag":"1"}`} {
			r := e.callAs(a, op, args)
			if r.Status != 403 || r.Error.Code != "image.operator_only" {
				t.Errorf("%s %s: %+v", a, op, r)
			}
		}
	}
	for _, a := range []string{"system:control-plane", "automation:store-template"} {
		if r := e.callAs(a, "image.resolve", `{"name":"nginx","tag":"1"}`); !r.OK {
			t.Errorf("%s image.resolve: %+v", a, r)
		}
	}
	if r := e.callAs("system:control-plane", "workload.deploy", deployImg); !r.OK {
		t.Errorf("operator deploy: %+v", r)
	}
	// a website deploy by a user is not affected
	if r := e.call("workload.deploy", deployWeb); !r.OK {
		t.Errorf("website deploy: %+v", r)
	}
}

// A digest-less image never reaches the backend, whoever asks (platform.image_unpinned, 400), and the refusal of a wrong
// actor does not leak which of the two reasons applied: validation runs first.
func TestImageDeployValidationBeforeActor(t *testing.T) {
	e := newEnv(t)
	e.must("cell.create", mkCell)
	bad := strings.Replace(deployImg, `,"digest":`+imgDigest, "", 1)
	if r := e.callAs("system:control-plane", "workload.deploy", bad); r.Status != 400 || r.Error.Code != "platform.image_unpinned" {
		t.Errorf("unpinned: %+v", r)
	}
	if r := e.callAs("user:u1", "workload.deploy", bad); r.Status != 400 || r.Error.Code != "platform.image_unpinned" {
		t.Errorf("unpinned as user: %+v", r)
	}
}
