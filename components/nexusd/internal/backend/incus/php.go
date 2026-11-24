package incus

import (
	"context"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// php.config.set (scaffold). The real implementation writes the pool file and the ini drop-in of the
// service inside the cell from the typed values of ops.PhpConfigSetArgs (fixed template, no free text),
// runs `php-fpm<ver> -t` (fixed argv) and only on success `systemctl reload php<ver>-fpm.service`
// (graceful). A failed check leaves the previous files in place. `open_basedir` is fixed to the web root,
// `disable_functions` is the platform base list plus the given list; php-cgi is never installed.

// PhpConfigSet is a scaffold.
func (b *Backend) PhpConfigSet(context.Context, ops.PhpConfigSetArgs) (ops.PhpConfigSetResult, error) {
	return ops.PhpConfigSetResult{}, ops.Errorf(ops.CodeBackend, "php.config.set is not implemented in the incus backend (scaffold, untested)")
}
