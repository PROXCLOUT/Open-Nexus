package ops

import (
	"strings"
	"testing"
)

const rtPhp = `{"engine":"php-fpm","workerMode":false,"extensions":["intl","redis"],"memoryLimit":"256M","uploadMaxFilesize":"64M","postMaxSize":"64M","maxExecutionTime":60,"maxInputVars":1000,"opcache":{"enabled":true,"validateTimestamps":true}}`
const rtNode = `{"packageManager":"npm","installCommand":["npm","ci"],"buildCommand":null,"startCommand":["npm","start"],"requireLockfile":true,"workingDirectory":".","nodeEnv":"production"}`

func decodeRuntime(kind, version, settings string) *Error {
	_, e := Specs["runtime.install"].Decode([]byte(`{"cell":"` + testCell + `","service":"` + testSvc + `","kind":"` + kind + `","version":"` + version + `","settings":` + settings + `}`))
	return e
}

// What the control plane sends (RuntimeInstaller, PhpApplier) is accepted; what workload.deploy refuses is refused here as well.
func TestRuntimeInstallArgs(t *testing.T) {
	if e := decodeRuntime("php", "8.4", rtPhp); e != nil {
		t.Fatal(e)
	}
	if e := decodeRuntime("node", "22", rtNode); e != nil {
		t.Fatal(e)
	}
	for name, e := range map[string]*Error{
		"unknown kind":   decodeRuntime("python", "3", `{}`),
		"php version":    decodeRuntime("php", "7.4", rtPhp),
		"php extension":  decodeRuntime("php", "8.4", strings.Replace(rtPhp, `"intl"`, `"xdebug"`, 1)),
		"php engine":     decodeRuntime("php", "8.4", strings.Replace(rtPhp, `"php-fpm"`, `"php-cgi"`, 1)),
		"php memory":     decodeRuntime("php", "8.4", strings.Replace(rtPhp, `"256M"`, `"256M; x=1"`, 1)),
		"node in php":    decodeRuntime("php", "8.4", strings.Replace(rtPhp, `{`, `{"packageManager":"npm",`, 1)),
		"php in node":    decodeRuntime("node", "22", strings.Replace(rtNode, `{`, `{"engine":"php-fpm",`, 1)),
		"node version":   decodeRuntime("node", "latest", rtNode),
		"node traversal": decodeRuntime("node", "22", strings.Replace(rtNode, `"workingDirectory":"."`, `"workingDirectory":"../x"`, 1)),
		"node no start":  decodeRuntime("node", "22", strings.Replace(rtNode, `["npm","start"]`, `[]`, 1)),
		"unknown field":  decodeRuntime("node", "22", strings.Replace(rtNode, `{`, `{"shell":"sh",`, 1)),
		"no settings":    decodeRuntime("node", "22", `{}`),
	} {
		if e == nil {
			t.Errorf("%s must be rejected", name)
		}
	}
}
