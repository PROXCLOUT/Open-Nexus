package incus

import (
	"context"
	"os"
	"strings"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Review 2026-12 (checkpoint B/C): BC-03 (rollback and pull against the op budget), BC-06 (quota, size), BC-09 (digest check).

// BC-03: the call context ends while the new instance starts: rollback must still remove the new instance, its volume and
// give the old instance its volume back (own context, not the expired one).
func TestRollbackWorksAfterTheCallContextEnded(t *testing.T) {
	m, b, _ := ociEnv(t)
	a := imgDeploy()
	a.Volumes = []ops.ImageVolume{{Name: "data", Path: "/data", SizeGB: 1}}
	deployOK(t, b, a)
	old, _ := onlyService(t, m)
	a.Image.Digest = "sha256:" + strings.Repeat("d", 64)
	a.Volumes = []ops.ImageVolume{{Name: "data", Path: "/data", SizeGB: 1}, {Name: "new", Path: "/new", SizeGB: 1}}
	ctx, cancel := context.WithCancel(context.Background())
	m.startFails = func(in map[string]any) string {
		if in["name"] != old {
			cancel() // the operation budget is over while the new instance starts
			return "container failed to start"
		}
		return ""
	}
	if _, err := b.WorkloadDeploy(ctx, a); err == nil {
		t.Fatal("a deploy whose call ended must report an error")
	}
	m.startFails = nil
	name, _ := onlyService(t, m)
	if name != old || m.instances[old]["status"] != "Running" {
		t.Errorf("the old instance must run again and the new one be gone: %s %v", name, m.instances[old]["status"])
	}
	if _, ok := m.instances[old]["expanded_devices"].(map[string]any)["vol0"]; !ok {
		t.Error("the old instance gets its volume back")
	}
	if len(m.volumes) != 1 {
		t.Errorf("the volume of the failed revision must be removed: %d volumes", len(m.volumes))
	}
}

// BC-03: a pull that outlasts the call goes on detached; the call fails with image.pull_failed and a repeated deploy uses the
// finished image without a second pull.
func TestPullOutlastingTheCallContinuesDetached(t *testing.T) {
	m, b, _ := ociEnv(t)
	gate := make(chan struct{})
	m.pullGate = gate
	ctx, cancel := context.WithTimeout(context.Background(), 150*time.Millisecond)
	defer cancel()
	if _, err := b.WorkloadDeploy(ctx, imgDeploy()); code(err) != ops.CodeImagePullFailed || !strings.Contains(err.Error(), "background") {
		t.Fatalf("a pull longer than the call: %v", err)
	}
	if len(serviceInstances(m)) != 0 {
		t.Error("nothing may be created for the failed call")
	}
	// a second call during the pull joins it instead of starting another one
	ctx2, cancel2 := context.WithTimeout(context.Background(), 100*time.Millisecond)
	defer cancel2()
	if _, err := b.WorkloadDeploy(ctx2, imgDeploy()); code(err) != ops.CodeImagePullFailed {
		t.Fatalf("second call: %v", err)
	}
	close(gate)
	deadline := time.Now().Add(5 * time.Second)
	for {
		if _, err := os.Stat(b.ociMapPath()); err == nil {
			break
		}
		if time.Now().After(deadline) {
			t.Fatal("the detached pull did not finish")
		}
		time.Sleep(10 * time.Millisecond)
	}
	m.pullGate = nil
	deployOK(t, b, imgDeploy())
	m.mu.Lock()
	pulls := len(m.ociPulls)
	m.mu.Unlock()
	if pulls != 1 {
		t.Errorf("one pull for three calls, got %d", pulls)
	}
}

// BC-06: the images volume must exist and carry a quota; nothing is pulled otherwise.
func TestPullNeedsAnImagesVolumeWithAQuota(t *testing.T) {
	for name, vol := range map[string]map[string]any{
		"no size":       {"name": "images", "config": map[string]string{}},
		"size zero":     {"name": "images", "config": map[string]string{"size": "0"}},
		"volume gone":   nil,
		"size is blank": {"name": "images", "config": map[string]string{"size": " "}},
	} {
		m, b, _ := ociEnv(t)
		m.imagesVol = vol
		if _, err := b.WorkloadDeploy(context.Background(), imgDeploy()); code(err) != ops.CodeImagePullFailed || len(m.ociPulls) != 0 {
			t.Errorf("%s: %v (pulls %d)", name, err, len(m.ociPulls))
		}
	}
}

// BC-06: the growth of the used space during the pull counts, not only the size field of the image.
func TestPullCountsTheGrowthOfThePool(t *testing.T) {
	m, b, _ := ociEnv(t)
	m.poolAfter = map[string]any{"space": map[string]any{"used": int64(40) << 30, "total": int64(100) << 30}}
	if _, err := b.WorkloadDeploy(context.Background(), imgDeploy()); code(err) != ops.CodeImageTooLarge {
		t.Fatalf("a pull that grew the pool by 39 GiB: %v", err)
	}
	if _, err := os.Stat(b.ociMapPath()); err == nil {
		t.Error("a refused image is not recorded")
	}
	for fp := range m.images {
		if strings.HasPrefix(fp, "fp-oci-") {
			t.Error("the refused image must be deleted")
		}
	}
}

// BC-09: the digest comes from the property Incus recorded; the alias nexusd sent itself is no proof.
func TestDigestIsNotTakenFromTheAlias(t *testing.T) {
	m, b, _ := ociEnv(t)
	m.ociNoDigest = true
	if _, err := b.WorkloadDeploy(context.Background(), imgDeploy()); code(err) != ops.CodeImageDigestMismatch {
		t.Fatalf("missing digest field must fail closed: %v", err)
	}
	if len(serviceInstances(m)) != 0 {
		t.Error("no instance from an image whose digest cannot be verified")
	}
}
