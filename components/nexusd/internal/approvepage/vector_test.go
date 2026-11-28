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

// The batch vector app.test.mjs checks the JavaScript against: the page sorts the listed cells and signs
// "batch:" + names exactly as nexusd verifies it (approval.BatchTarget).
func TestBatchChallengeVector(t *testing.T) {
	target := approval.BatchTarget([]string{"c-b", "c-a", "c-c"})
	if target != "batch:c-a,c-b,c-c" {
		t.Fatalf("batch target: %s", target)
	}
	got := approval.Challenge("cell.purge", "node_4fc8cb92d69541e4", target, "AAAAAAAAAAAAAAAAAAAAAAAA", "2026-11-24T12:00:00Z")
	const want = "gvj0HWNUiJPaRQBBkyz0AfD7ot4S9hk3PLttp_JG1VY"
	if got != want {
		t.Fatalf("batch challenge vector changed: %s (update app.test.mjs together with it)", got)
	}
}
