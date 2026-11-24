package incus

import (
	"context"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Database administration in the browser (dbadmin.start / dbadmin.stop).
//
// NOT IMPLEMENTED AND UNTESTED: scaffold until stage 0 on a real host. What it
// has to do, so that the fake and the contract (nexusd-ops.md) stay honest:
//
// dbadmin.start
//  1. Check that the service is a database of the cell and running; otherwise database.not_found.
//  2. Install the tool once per cell from the store, pinned (version and SHA-256 of the package):
//     phpMyAdmin for mariadb/mysql, Adminer (single file, with the login-password plugin) for postgres.
//     No download from the internet at session time.
//  3. Write the tool configuration into the cell, owned by an unprivileged user, mode 0600:
//     phpMyAdmin "signon" (auth_type=signon, SignonSession) or a config with a one-time sign-on script;
//     Adminer login plugin. The script reads the password from the secret named by credentialRef
//     INSIDE the cell. The password is never an op argument, never written to the event log, never sent to the browser.
//     readOnly: sign in with the separate database user that only has SELECT (created on demand), not the owner.
//  4. Start the tool bound to the cell address only (no 0.0.0.0, no host port), on a free port in the cell
//     (php -S or php-fpm behind a tiny nginx), with disable_functions, open_basedir, no file upload to system paths,
//     and the session token as the only way in: it keeps only the SHA-256 of sessionToken; the edge asks for the
//     token path /dbadmin/<token>/ and the tool answers only for a matching token cookie set on the first request.
//  5. Arm two timers: ttlSeconds (hard end) and idleSeconds (no request); on expiry stop the tool and delete the
//     configuration and the sign-on session files. A second dbadmin.start for the same service replaces the first.
//  6. Answer {listenPort, startedAt}.
//
// dbadmin.stop: stop the tool, delete configuration and session files of the service; no session is not an error.

// DbAdminStart is a scaffold.
func (b *Backend) DbAdminStart(context.Context, ops.DbAdminStartArgs) (ops.DbAdminStartResult, error) {
	return ops.DbAdminStartResult{}, ops.Errorf(ops.CodeBackend, "dbadmin.start is not implemented in the incus backend (scaffold, untested)")
}

// DbAdminStop is a scaffold.
func (b *Backend) DbAdminStop(context.Context, ops.ServiceRef) (ops.Empty, error) {
	return ops.Empty{}, ops.Errorf(ops.CodeBackend, "dbadmin.stop is not implemented in the incus backend (scaffold, untested)")
}
