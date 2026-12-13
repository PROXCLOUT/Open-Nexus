package ops

import (
	"sort"
	"strings"
	"testing"
)

// BC-04: the control plane can READ the node's list of approved images, and there is no operation that changes it. A new op
// that touches approvals must be added here on purpose (and will then be seen in review).
func TestNoOperationWritesTheApprovedImages(t *testing.T) {
	var found []string
	for name := range Specs {
		low := strings.ToLower(name)
		if strings.Contains(low, "approv") && !strings.HasPrefix(low, "approval.") || strings.HasPrefix(low, "image.") {
			found = append(found, name)
		}
	}
	sort.Strings(found)
	want := []string{"image.approvals.list", "image.resolve", "stack.approvals.list"}
	if strings.Join(found, ",") != strings.Join(want, ",") {
		t.Fatalf("operations that touch images or approvals: %v, expected exactly %v", found, want)
	}
	for _, n := range want {
		if !ReadOnly(n) {
			t.Errorf("%s must be read-only", n)
		}
	}
}
