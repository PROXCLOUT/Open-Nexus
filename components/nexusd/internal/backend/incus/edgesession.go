package incus

import (
	"context"
	"fmt"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Session routes of the edge: short-lived tools in a cell (phpMyAdmin/Adminer: `/dbadmin/<token>/`, Roundcube in the
// mail cell: `/webmail/<token>/`) are reached through p-edge on an unguessable path. nexusd adds the route when the
// session starts and removes it when the session ends (TTL, idle timeout, dbadmin.stop). The edge forwards the path
// unchanged; the tool in the cell checks the token hash itself (dbadmin: router.php), so a leaked route alone is not
// enough. The route is set before any customer host route can match and carries no host (it works on the panel
// host and on every server domain).
//
// Without a running edge cell (development without an edge) the route is skipped; the tool is then only reachable
// on the cell address.
//
// auf echtem Host ungetestet: the Caddy JSON is checked against an admin API mock only. There is no operation that
// opens a webmail session yet (mail cell: queue Q10); edgeSessionSet already serves the `webmail` kind.

func (b *Backend) edgeRunning(ctx context.Context) bool {
	in, err := b.instance(ctx, edgeName)
	return err == nil && in.Status == "Running"
}

// edgeSessionSet routes /<kind>/<token>/ to the address of the cell.
func (b *Backend) edgeSessionSet(ctx context.Context, kind, cell, service, token, ip string, port int) error {
	if !b.edgeRunning(ctx) {
		return nil
	}
	if ip == "" || port < 1 || port > 65535 {
		return ops.Errorf(ops.CodeBackend, "no address for the %s session route", kind)
	}
	if err := b.caddy.EnsureDenyFrom(ctx, []string{b.Subnet.Masked().String()}); err != nil {
		return err
	}
	return b.caddy.SetSession(ctx, kind, cell, service, token, fmt.Sprintf("%s:%d", ip, port))
}

// edgeSessionDelete removes the route again (best effort: a session that ended must not fail on the edge).
func (b *Backend) edgeSessionDelete(ctx context.Context, kind, cell, service string) {
	if b.edgeRunning(ctx) {
		_ = b.caddy.DeleteSession(ctx, kind, cell, service)
	}
}
