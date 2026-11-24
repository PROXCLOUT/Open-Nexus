package approvepage

import (
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/approval"
)

// The vector app.test.mjs checks the JavaScript against: both sides must
// compute the challenge nexusd compares with clientDataJSON.
func TestChallengeVector(t *testing.T) {
	got := approval.Challenge("host.keys.rotate", "node_4fc8cb92d69541e4", "node/add:abc;remove:", "AAAAAAAAAAAAAAAAAAAAAAAA", "2026-11-24T12:00:00Z")
	const want = "puKVkfa-ZSxIO0uWQIgRUScpZaTRy5DbB9TJ488F2eU"
	if got != want {
		t.Fatalf("challenge vector changed: %s (update app.test.mjs together with it)", got)
	}
}
