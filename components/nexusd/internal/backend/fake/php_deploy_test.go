package fake

import (
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// The fake accepts a deploy with the typed php block and then still takes php.config.set for the service.
func TestDeployWithPhpBlock(t *testing.T) {
	b := newBackend(t)
	d := site(svcWeb)
	d.Runtime = "php"
	d.Php = &ops.PhpDeploy{Version: "8.4", Engine: "php-fpm", Settings: ops.PhpDeploySettings{MemoryLimit: "256M", UploadMaxFilesize: "64M", PostMaxSize: "64M", MaxExecutionTime: 30, MaxInputVars: 1000,
		Opcache: ops.PhpOpcache{Enabled: true, ValidateTimestamps: true}}, Extensions: []string{"intl"}}
	if err := d.Validate(); err != nil {
		t.Fatal(err)
	}
	if res, err := b.WorkloadDeploy(ctx, d); err != nil || res.Outcome != "switched" {
		t.Fatalf("%+v %v", res, err)
	}
	if _, err := b.PhpConfigSet(ctx, phpArgs("8.4")); err != nil {
		t.Fatal(err)
	}
}
