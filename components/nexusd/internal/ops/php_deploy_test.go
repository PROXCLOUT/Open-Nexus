package ops

import (
	"strings"
	"testing"
)

const phpDeployBase = `{"cell":"` + testCell + `","service":"` + testSvc + `","kind":"website","runtime":"php","source":null,"image":null,"catalog":null,"port":null,"env":{},"healthCheck":null,"exclusiveVolume":false,"policyExceptions":[],"php":`

const phpOK = `{"version":"8.4","engine":"php-fpm","workerMode":false,"settings":{"memoryLimit":"256M","uploadMaxFilesize":"64M","postMaxSize":"64M","maxExecutionTime":30,"maxInputVars":1000,"opcache":{"enabled":true,"validateTimestamps":true}},"extensions":["intl","gd"]}`

func decodeDeploy(raw string) *Error {
	_, e := Specs["workload.deploy"].Decode([]byte(raw))
	return e
}

// The payload the control plane sends (RuntimeSpecs::phpPayload) is accepted.
func TestDeployAcceptsPhpBlock(t *testing.T) {
	if e := decodeDeploy(phpDeployBase + phpOK + `}`); e != nil {
		t.Fatal(e)
	}
	if e := decodeDeploy(phpDeployBase + `null}`); e != nil {
		t.Fatal(e)
	}
}

func TestDeployPhpIsStrict(t *testing.T) {
	cases := map[string]struct{ from, to, code string }{
		"unknown field":      {`"workerMode":false`, `"workerMode":false,"free":"x"`, CodeOpInvalid},
		"bad version":        {`"8.4"`, `"7.4"`, CodeArgsInvalid},
		"bad engine":         {`"php-fpm"`, `"php-cgi"`, CodeArgsInvalid},
		"worker w/o franken": {`"workerMode":false`, `"workerMode":true`, CodeArgsInvalid},
		"memory not size":    {`"256M"`, `"256M\nauto_prepend_file=/x"`, CodeArgsInvalid},
		"exec time range":    {`"maxExecutionTime":30`, `"maxExecutionTime":9000`, CodeArgsInvalid},
		"input vars range":   {`"maxInputVars":1000`, `"maxInputVars":5`, CodeArgsInvalid},
		"extension off list": {`"intl"`, `"phar"`, CodeRuntimeExtensionForbidden},
		"extension shape":    {`"intl"`, `"in tl;"`, CodeArgsInvalid},
	}
	for name, c := range cases {
		raw := strings.Replace(phpOK, c.from, c.to, 1)
		if raw == phpOK {
			t.Fatalf("%s: case does not change the payload", name)
		}
		e := decodeDeploy(phpDeployBase + raw + `}`)
		if e == nil || e.Code != c.code {
			t.Errorf("%s: want %s, got %v", name, c.code, e)
		}
	}
	// frankenphp worker mode is valid on its own
	raw := strings.Replace(strings.Replace(phpOK, `"php-fpm"`, `"frankenphp"`, 1), `"workerMode":false`, `"workerMode":true`, 1)
	if e := decodeDeploy(phpDeployBase + raw + `}`); e != nil {
		t.Errorf("frankenphp worker: %v", e)
	}
}

func TestDeployPhpOnlyForPhpWebsites(t *testing.T) {
	for _, kind := range []string{`"kind":"website","runtime":"static"`, `"kind":"app","runtime":"auto"`} {
		raw := `{"cell":"` + testCell + `","service":"` + testSvc + `",` + kind + `,"source":{"git":"https://h/x.git","ref":"main"},"port":80,"env":{},"php":` + phpOK + `}`
		if e := decodeDeploy(raw); e == nil || e.Code != CodeOpInvalid {
			t.Errorf("%s: want op.invalid, got %v", kind, e)
		}
	}
}

const nodeOK = `{"version":"24","packageManager":"npm","installCommand":["npm","ci"],"buildCommand":null,"startCommand":["node","server.js"],"requireLockfile":true,"workingDirectory":".","nodeEnv":"production"}`

func TestDeployNodeBlock(t *testing.T) {
	d := func(node string) *Error {
		return decodeDeploy(`{"cell":"` + testCell + `","service":"` + testSvc + `","kind":"app","runtime":"node","source":{"git":"https://h/x.git","ref":"main"},"port":3000,"env":{},"node":` + node + `}`)
	}
	if e := d(nodeOK); e != nil {
		t.Fatal(e)
	}
	for name, bad := range map[string]string{
		"traversal": strings.Replace(nodeOK, `"workingDirectory":"."`, `"workingDirectory":"../x"`, 1),
		"manager":   strings.Replace(nodeOK, `"packageManager":"npm"`, `"packageManager":"bun"`, 1),
		"no start":  strings.Replace(nodeOK, `["node","server.js"]`, `[]`, 1),
		"newline":   strings.Replace(nodeOK, `"server.js"`, `"a\nb"`, 1),
	} {
		if e := d(bad); e == nil {
			t.Errorf("%s must be rejected", name)
		}
	}
}
