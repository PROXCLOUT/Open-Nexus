package defaultpages

import (
	"strings"
	"testing"
)

// Real host: a stack website was checked at "/" before its application existed and rolled back on a 500 from leftovers.
// Every website cell answers a liveness path of its own web server.
func TestWebsiteCaddyfileHasLivenessPath(t *testing.T) {
	for _, php := range []bool{true, false} {
		cf := WebsiteCaddyfile("/srv/project/www/public", php)
		i, j := strings.Index(cf, "handle /.well-known/opennexus-live"), strings.Index(cf, "handle {")
		if i < 0 || j < 0 || i > j {
			t.Fatalf("liveness route missing or after the catch-all (php=%v):\n%s", php, cf)
		}
	}
}
