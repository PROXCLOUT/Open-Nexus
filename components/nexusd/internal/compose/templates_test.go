package compose

import (
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strings"
	"testing"
)

// The operator compose files under docs/store/vorlagen must pass the strict parser of nexusd with no finding at all (ADR-0030):
// whoever edits one of them runs into the same refusals the node would give. The test also pins what the README promises.

func templateCompose(t *testing.T, name string) *Result {
	t.Helper()
	b, err := os.ReadFile(filepath.Join("..", "..", "..", "..", "docs", "store", "vorlagen", name, "compose.yaml"))
	if err != nil {
		t.Fatal(err)
	}
	res, err := Parse(string(b))
	if err != nil {
		t.Fatalf("%s: %v", name, err)
	}
	if len(res.Violations) != 0 {
		t.Fatalf("%s: findings: %+v", name, res.Violations)
	}
	if len(res.Stack.Ignored) != 0 {
		t.Errorf("%s: ignored keys: %v", name, res.Stack.Ignored)
	}
	return res
}

var pinnedTag = regexp.MustCompile(`:[A-Za-z0-9][A-Za-z0-9._-]*$`)

func TestPlaneComposePassesTheStrictParser(t *testing.T) {
	st := templateCompose(t, "plane").Stack
	if len(st.Services) > MaxServices {
		t.Errorf("%d services, at most %d", len(st.Services), MaxServices)
	}
	web, routed := 0, ""
	for _, sv := range st.Services {
		if len(sv.Ports) != 0 {
			t.Errorf("%s: ports are declarations of public ports, a stack template has none", sv.Name)
		}
		if !pinnedTag.MatchString(sv.Image) || strings.HasSuffix(sv.Image, ":latest") || strings.HasSuffix(sv.Image, ":stable") {
			t.Errorf("%s: image %q is not pinned", sv.Name, sv.Image)
		}
		if sv.Healthcheck != nil && len(sv.Healthcheck.Test) == 0 {
			t.Errorf("%s: empty healthcheck", sv.Name)
		}
		if sv.WebPort > 0 {
			web++
			routed = sv.Name
		}
	}
	if web != 1 || routed != "proxy" {
		t.Errorf("exactly one routed service, the proxy of Plane: %d (%s)", web, routed)
	}
	users := map[string]string{}
	for _, sv := range st.Services {
		for _, m := range sv.Mounts {
			if prev, taken := users[m.Volume]; taken && prev != sv.Name {
				t.Errorf("volume %s is used by %s and %s", m.Volume, prev, sv.Name)
			}
			users[m.Volume] = sv.Name
		}
	}
	for _, v := range st.Volumes {
		if users[v.Name] == "" {
			t.Errorf("volume %s is used by no service", v.Name)
		}
	}
}

// requiredVariables are the ${NAME} without default of the file, per service, as `stack.variables_missing` would list them.
func requiredVariables(t *testing.T, res *Result) map[string][]string {
	t.Helper()
	out := map[string][]string{}
	none := func(string) (string, bool) { return "", false }
	for _, sv := range res.Stack.Services {
		for _, e := range sv.Environment {
			if e.Ref {
				continue
			}
			_, missing, err := InterpolateStrict(e.Value, none)
			if err != nil {
				t.Fatalf("%s.%s: %v", sv.Name, e.Name, err)
			}
			out[sv.Name] = append(out[sv.Name], missing...)
		}
	}
	for k := range out {
		sort.Strings(out[k])
	}
	return out
}

func TestPlaneRequiredVariablesAreExactlyTheDocumentedOnes(t *testing.T) {
	got := requiredVariables(t, templateCompose(t, "plane"))
	// the table "Variablen" of docs/store/vorlagen/plane/README.md assigns each of these to exactly these services
	want := map[string][]string{
		"proxy":       {"APP_DOMAIN"},
		"live":        {"LIVE_SERVER_SECRET_KEY"},
		"api":         {"APP_DOMAIN", "APP_DOMAIN", "AWS_ACCESS_KEY_ID", "AWS_SECRET_ACCESS_KEY", "LIVE_SERVER_SECRET_KEY", "POSTGRES_PASSWORD", "POSTGRES_PASSWORD", "RABBITMQ_PASSWORD", "RABBITMQ_PASSWORD", "SECRET_KEY", "APP_DOMAIN"},
		"plane-db":    {"POSTGRES_PASSWORD"},
		"plane-mq":    {"RABBITMQ_PASSWORD"},
		"plane-minio": {"AWS_ACCESS_KEY_ID", "AWS_SECRET_ACCESS_KEY"},
	}
	for _, svc := range []string{"worker", "beat-worker"} {
		want[svc] = want["api"]
	}
	uniq := func(in []string) string {
		seen := map[string]bool{}
		var out []string
		for _, s := range in {
			if !seen[s] {
				seen[s] = true
				out = append(out, s)
			}
		}
		sort.Strings(out)
		return strings.Join(out, ",")
	}
	for svc, names := range got {
		if len(names) == 0 {
			continue
		}
		if uniq(names) != uniq(want[svc]) {
			t.Errorf("%s needs %s, the README says %s", svc, uniq(names), uniq(want[svc]))
		}
	}
	for svc := range want {
		if len(got[svc]) == 0 {
			t.Errorf("%s: the README lists variables the file no longer needs", svc)
		}
	}
}
