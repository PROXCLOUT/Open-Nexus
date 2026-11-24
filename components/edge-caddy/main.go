// Command caddy is the OpenNexus edge: the stock Caddy entry point plus exactly two modules.
//
//   - github.com/corazawaf/coraza-caddy/v2: the Coraza WAF (handler "waf") with the embedded OWASP CRS 4,
//   - github.com/caddy-dns/cloudflare: the Cloudflare DNS provider for ACME DNS-01 (wildcard certificates).
//
// The module versions are pinned in go.mod and go.sum (the source of truth for the build); pins.json repeats them for
// the store entry and is checked against go.mod by build.sh. Everything else comes from Caddy's standard modules.
// This is the file xcaddy generates, kept in the tree so the build needs no code generation and no network access
// beyond the pinned module downloads.
package main

import (
	caddycmd "github.com/caddyserver/caddy/v2/cmd"

	// the standard Caddy modules
	_ "github.com/caddyserver/caddy/v2/modules/standard"

	// the two additions
	_ "github.com/caddy-dns/cloudflare"
	_ "github.com/corazawaf/coraza-caddy/v2"
)

func main() {
	caddycmd.Main()
}
