package compose

import (
	"errors"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// FuzzParse: nexusd parses Compose files as root (ADR-0030 section 8, "Fuzz-Test Pflicht"). Whatever the input, Parse must not
// panic, must return either a result or an *ops.Error (never both), and a result without violations must satisfy the model's
// invariants: every service has a valid name and an image or a build, at most MaxServices, every mount names a declared volume
// used by this service alone, the start order covers every service once, and no "$" survives outside environment values.
//
//	go test ./internal/compose -run=^$ -fuzz=FuzzParse -fuzztime=60s
//
// hasDotDot reports a ".." path element ("..0" is an ordinary name).
func hasDotDot(p string) bool {
	for _, e := range strings.Split(p, "/") {
		if e == ".." {
			return true
		}
	}
	return false
}

func FuzzParse(f *testing.F) {
	f.Add(mvpStack)
	for _, s := range []string{
		"services:\n  a:\n    image: nginx\n",
		"services:\n  a:\n    image: nginx\n    privileged: true\n",
		"services:\n  a:\n    build:\n      context: .\n      args: [A=1]\n",
		"services:\n  a:\n    image: nginx\n    volumes: [\"v:/data:ro\"]\nvolumes:\n  v:\nx-opennexus:\n  volumes:\n    v: {size: 3G}\n",
		"services:\n  a:\n    image: nginx\n    depends_on: [b]\n  b:\n    image: redis\n    depends_on: [a]\n",
		"services:\n  a:\n    image: nginx\n    healthcheck:\n      test: [\"CMD\", \"curl\", \"-f\", \"http://localhost\"]\n",
		"services:\n  a:\n    image: nginx\n    ports:\n      - target: 80\n        published: \"8080\"\n",
		"services:\n  a:\n    image: nginx\n    environment: [\"A=${B:-c}\", D]\n",
		"services: {a: {image: nginx, command: [a, b]}}\n",
		"services:\n  a:\n    image: \"${X}\"\n",
		"x-opennexus:\n  services:\n    a:\n      health: {tcp: 1}\nservices:\n  a:\n    image: nginx\n",
	} {
		f.Add(s)
	}
	f.Fuzz(func(t *testing.T, spec string) {
		r, err := Parse(spec)
		if err != nil {
			var e *ops.Error
			if !errors.As(err, &e) || e.Code == "" {
				t.Fatalf("error is not an ops.Error: %v", err)
			}
			if r != nil {
				t.Fatal("result together with an error")
			}
			return
		}
		if r == nil || r.Stack == nil {
			t.Fatal("no result and no error")
		}
		for _, v := range r.Violations {
			found := false
			for _, id := range Rules {
				found = found || id == v.Rule
			}
			if !found {
				t.Fatalf("unknown rule %q", v.Rule)
			}
		}
		if !r.OK() {
			if r.Err() == nil {
				t.Fatal("violations without an error")
			}
			return
		}
		st := r.Stack
		if len(st.Services) == 0 || len(st.Services) > MaxServices {
			t.Fatalf("%d services", len(st.Services))
		}
		if len(st.StartOrder) != len(st.Services) {
			t.Fatalf("start order %v for %d services", st.StartOrder, len(st.Services))
		}
		seen := map[string]bool{}
		for _, n := range st.StartOrder {
			if seen[n] || st.Service(n) == nil {
				t.Fatalf("start order %v", st.StartOrder)
			}
			seen[n] = true
		}
		used := map[string]string{}
		for _, sv := range st.Services {
			if !serviceNameRe.MatchString(sv.Name) {
				t.Fatalf("service name %q", sv.Name)
			}
			if sv.Build == nil && sv.ImageRef == nil {
				t.Fatalf("service %s without image and build", sv.Name)
			}
			if sv.ImageRef != nil && !ops.RegistryAllowed(sv.ImageRef.Registry, ops.DefaultRegistryAllowlist) {
				t.Fatalf("registry %s", sv.ImageRef.Registry)
			}
			for _, m := range sv.Mounts {
				if other, ok := used[m.Volume]; ok && other != sv.Name {
					t.Fatalf("volume %s shared by %s and %s", m.Volume, other, sv.Name)
				}
				used[m.Volume] = sv.Name
				found := false
				for _, v := range st.Volumes {
					found = found || v.Name == m.Volume
				}
				if !found || !strings.HasPrefix(m.Path, "/") {
					t.Fatalf("mount %+v", m)
				}
			}
			for _, a := range append(append(append([]string{sv.Image, sv.WorkingDir}, sv.Command...), sv.Entrypoint...), sv.EnvFiles...) {
				if strings.Contains(a, "$") {
					t.Fatalf("$ outside environment survived: %q", a)
				}
			}
			if sv.Build != nil && (strings.HasPrefix(sv.Build.Context, "/") || hasDotDot(sv.Build.Context) || hasDotDot(sv.Build.Dockerfile)) {
				t.Fatalf("build escapes the repository: %+v", sv.Build)
			}
			if sv.Healthcheck != nil && !sv.Healthcheck.Disable && len(sv.Healthcheck.Test) == 0 {
				t.Fatalf("healthcheck without test")
			}
			for _, e := range sv.Environment {
				if _, err := Interpolate(e.Value, func(string) (string, bool) { return "", false }); err != nil {
					t.Fatalf("environment value %q passed but does not interpolate", e.Value)
				}
			}
		}
		for _, v := range st.Volumes {
			if v.SizeGB < 1 || v.SizeGB > MaxVolumeSizeGB {
				t.Fatalf("volume size %d", v.SizeGB)
			}
		}
	})
}
