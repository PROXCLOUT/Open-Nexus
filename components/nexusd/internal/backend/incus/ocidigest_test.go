package incus

import (
	"context"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// ADR-0028 (measured on Incus 7.0.2): Incus stores the pinned reference as "<repo>@sha256:<64 hex>" in the image property "id".
// The full digest AND the repository must match; anything else (other digest, other repo, prefix, wrong shape, extra text) fails
// closed with image.digest_mismatch and no instance is made.
func TestPulledDigestIsVerifiedFromTheImageID(t *testing.T) {
	good := "library/nginx@" + imgDigest
	for name, id := range map[string]string{
		"other digest":      "library/nginx@sha256:" + strings.Repeat("b", 64),
		"other repo":        "evil/nginx@" + imgDigest,
		"no repo":           "@" + imgDigest,
		"digest prefix":     "library/nginx@" + imgDigest[:20],
		"extra text":        good + "x",
		"uppercase digest":  "library/nginx@sha256:" + strings.Repeat("A", 64),
		"no sha256 prefix":  "library/nginx@" + strings.Repeat("a", 64),
		"digest only":       imgDigest,
		"two digests":       good + "@" + imgDigest,
		"tag instead":       "library/nginx:1",
		"newline injection": good + "\nlibrary/x@" + imgDigest,
		"missing":           "",
	} {
		m, b, _ := ociEnv(t)
		m.ociID = id
		if id == "" {
			m.ociNoDigest = true
		}
		if _, err := b.WorkloadDeploy(context.Background(), imgDeploy()); code(err) != ops.CodeImageDigestMismatch {
			t.Errorf("%s (%q): %v", name, id, err)
		}
		if len(serviceInstances(m)) != 0 {
			t.Errorf("%s: no instance from an unverified image", name)
		}
	}
	m, b, _ := ociEnv(t)
	m.ociID = good
	deployOK(t, b, imgDeploy())
	if len(serviceInstances(m)) != 1 {
		t.Error("the exact id must be accepted")
	}
}

// Measured on Incus 7.0.2 (M5): a pull of a TAG yields id = "<repo>@sha256:<digest of the resolved manifest>"; the id is computed by
// Incus, has no registry host (repository path only) and docker.io official images carry "library/". The check compares exactly
// that form: the short name "nginx" must be stored as library/nginx, a third-party registry as its bare path, and an id that
// still carries the registry host is NOT accepted.
func TestPulledIDHasNoRegistryHostAndOfficialImagesCarryLibrary(t *testing.T) {
	const lab = "registry.gitlab.com/crafty-controller/crafty-4"
	for name, tc := range map[string]struct {
		image, id string
		ok        bool
	}{
		"official short name":      {"nginx", "library/nginx@" + imgDigest, true},
		"official without library": {"nginx", "nginx@" + imgDigest, false},
		"official with docker.io":  {"nginx", "docker.io/library/nginx@" + imgDigest, false},
		"third party bare path":    {lab, "crafty-controller/crafty-4@" + imgDigest, true},
		"third party with host":    {lab, lab + "@" + imgDigest, false},
	} {
		m, b, _ := ociEnv(t)
		m.ociID = tc.id
		setApproved(t, b, tc.image+"@"+imgDigest)
		a := imgDeploy()
		a.Image.Name = tc.image
		_, err := b.WorkloadDeploy(context.Background(), a)
		if tc.ok && err != nil {
			t.Errorf("%s: %v", name, err)
		}
		if !tc.ok && code(err) != ops.CodeImageDigestMismatch {
			t.Errorf("%s: want image.digest_mismatch, got %v", name, err)
		}
	}
}

// Incus 7.0.2 announces instance_oci but no digest extension: that alone is enough (detection by extension, never by version).
func TestOCIDetectionNeedsOnlyInstanceOCI(t *testing.T) {
	m, b, _ := ociEnv(t)
	m.extensions = []string{"projects", "instance_oci"}
	if err := b.requireOCI(context.Background()); err != nil {
		t.Errorf("instance_oci alone: %v", err)
	}
	deployOK(t, b, imgDeploy())
}

// Measured on Incus 7.0.2: "exec --user 65534" without a group runs as gid 0. Every exec body carries user AND group; a caller that
// names only a user gets that id as group, never the root group.
func TestExecAlwaysCarriesUserAndGroup(t *testing.T) {
	m, b, _ := ociEnv(t)
	deployOK(t, b, imgDeploy())
	name, _ := onlyService(t, m)
	for _, tc := range []struct {
		o        execOpts
		user, gr float64
	}{
		{execOpts{User: 65534}, 65534, 65534},
		{execOpts{User: 1000, Group: 1001}, 1000, 1001},
		{execOpts{}, 0, 0},
	} {
		if _, err := b.exec(context.Background(), name, []string{"/bin/true"}, tc.o); err != nil {
			t.Fatal(err)
		}
		body := m.execOpts[len(m.execOpts)-1]
		u, uok := body["user"].(float64)
		g, gok := body["group"].(float64)
		if !uok || !gok || u != tc.user || g != tc.gr {
			t.Errorf("%+v: user %v group %v", tc.o, body["user"], body["group"])
		}
	}
}
