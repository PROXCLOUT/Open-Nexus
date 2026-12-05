package incus

import (
	"context"
	"os"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// BC-28a: the pull deadline counts from the start of the pull, not from the wait for the node-wide pull lock.
func TestPullDeadlineStartsAfterTheLock(t *testing.T) {
	_, b, _ := ociEnv(t)
	b.OCIPullTimeout = 300 * time.Millisecond
	b.pullMu.Lock() // another pull is running
	go func() {
		time.Sleep(600 * time.Millisecond) // longer than the whole limit
		b.pullMu.Unlock()
	}()
	res, err := b.WorkloadDeploy(context.Background(), imgDeploy())
	if err != nil || res.Outcome != "switched" {
		t.Fatalf("a pull that waited for the lock must still get its own time: %+v %v", res, err)
	}
}

// BC-28b: an image revoked while its pull waited for the lock is not pulled.
func TestRevokedWhileWaitingForThePullLockIsNotPulled(t *testing.T) {
	m, b, _ := ociEnv(t)
	before := len(m.images)
	b.pullMu.Lock()
	go func() {
		time.Sleep(200 * time.Millisecond)
		setApproved(nil, b) // the operator revokes
		b.pullMu.Unlock()
	}()
	_, err := b.WorkloadDeploy(context.Background(), imgDeploy())
	if code(err) != ops.CodeImageNotApproved {
		t.Fatalf("want image.not_approved, have %v", err)
	}
	if len(m.images) != before || len(serviceInstances(m)) != 0 || fileExists(b.ociMapPath()) {
		t.Errorf("nothing may be pulled, stored or created: images %v", m.images)
	}
}

func fileExists(p string) bool { _, err := os.Stat(p); return err == nil }
