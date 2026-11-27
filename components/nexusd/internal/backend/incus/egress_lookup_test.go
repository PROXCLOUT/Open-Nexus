package incus

import (
	"testing"
	"time"
)

// Real host: the first resolv.conf server was dead; the Go resolver needs ~5 s per server, so the total budget must
// leave room for at least a second and third server.
func TestLookupTimeoutCoversSeveralNameservers(t *testing.T) {
	if lookupTimeout < 15*time.Second {
		t.Fatalf("lookupTimeout %s cannot reach the second nameserver", lookupTimeout)
	}
}
