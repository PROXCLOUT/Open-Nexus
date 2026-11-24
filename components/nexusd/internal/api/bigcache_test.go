package api

import (
	"context"
	"net/http/httptest"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// B-18: big answers of read-only ops (files.read) do not sit in the replay
// cache for ten minutes; small ones and every change do.
func TestBigReadAnswersAreNotCached(t *testing.T) {
	e := newEnv(t)
	big := ops.HostInfo{Hostname: strings.Repeat("h", maxCachedBody+1024)}
	e.h.run["host.info"] = func(context.Context, any) (any, error) { return big, nil }
	w := httptest.NewRecorder()
	e.h.ServeHTTP(w, benchReq(e, `{"requestId":"big-1","op":"host.info","args":{}}`))
	if w.Code != 200 || len(e.h.cache) != 0 {
		t.Fatalf("status %d, cache %d: a big read must not be cached", w.Code, len(e.h.cache))
	}
	w = httptest.NewRecorder()
	e.h.ServeHTTP(w, benchReq(e, `{"requestId":"small-1","op":"node.info","args":{}}`))
	if w.Code != 200 || len(e.h.cache) != 1 {
		t.Fatalf("status %d, cache %d: small answers stay cached", w.Code, len(e.h.cache))
	}
}
