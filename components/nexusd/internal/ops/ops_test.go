package ops

import (
	"strings"
	"testing"
)

func TestValidName(t *testing.T) {
	for s, ok := range map[string]bool{"ab": true, "a-b": true, "a1": true, "a": false, "a-": false, "-a": false, "1a": false, "A1": false} {
		if (ValidName(s) == nil) != ok {
			t.Errorf("%q: want ok=%v", s, ok)
		}
	}
	long := "a" + strings.Repeat("b", 40)
	if ValidName(long) != nil || ValidName(long+"b") == nil {
		t.Error("length bounds 2-41")
	}
}

func TestDeploySource(t *testing.T) {
	cases := []struct {
		git, ref string
		ok       bool
	}{
		{"https://github.com/x/y.git", "main", true},
		{"ssh://git@host/x.git", "v1.0", true},
		{"file:///etc", "main", false},
		{"ext::sh -c id", "main", false},
		{"/srv/x", "main", false},
		{"-u", "main", false},
		{"https:///x", "main", false},
		{"https://h/x.git", "-x", false},
		{"https://h/x.git", "a..b", false},
		{"https://h/x.git", "a b", false},
		{"https://h/x.git", "a\x01", false},
	}
	for _, c := range cases {
		a := DeployArgs{Cell: "ab", Service: "web", Kind: "website", Runtime: "static", Source: &Source{Git: c.git, Ref: c.ref}}
		if (a.Validate() == nil) != c.ok {
			t.Errorf("%q %q: want ok=%v", c.git, c.ref, c.ok)
		}
	}
}
