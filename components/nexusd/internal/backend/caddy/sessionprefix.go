package caddy

import "context"

// SetPrefixSession routes `/<kind>/*` (any host) to upstream without a token in the route. It is used where nexusd
// does not know the raw token: webmail (mail.webmail.login.set carries only the SHA-256). The tool in the cell
// (Roundcube plugin nexus_sso) redeems the token from the path exactly once, so the route alone opens nothing. Like
// SetSession the route sits before the customer routes; DeleteSession removes it.
func (c *Client) SetPrefixSession(ctx context.Context, kind, cell, service, upstream string) error {
	return c.putSessionRoute(ctx, kind, cell, service, []string{"/" + kind + "/*"}, upstream)
}
