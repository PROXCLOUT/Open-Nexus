package ops

import (
	"strings"
	"testing"
)

func TestMetricsSampleArgs(t *testing.T) {
	dec := func(s string) *Error { _, e := Specs["metrics.sample"].Decode([]byte(s)); return e }
	one := `"` + testCell + `"`
	for in, ok := range map[string]bool{
		`null`: true, `{}`: true, `{"cells":[]}`: true, `{"cells":[` + one + `]}`: true,
		`{"cells":["x"]}`: false, `{"cells":[` + one + `,` + one + `]}`: false, `{"cells":"c"}`: false, `{"other":1}`: false,
		`{"cells":[` + strings.Repeat(`"c-01h00000000000000000000001",`, 501) + `"c-01h00000000000000000000002"]}`: false,
	} {
		if (dec(in) == nil) != ok {
			t.Errorf("%.60s: ok=%v", in, ok)
		}
	}
	if !ReadOnly("metrics.sample") {
		t.Error("metrics.sample is read-only")
	}
}
