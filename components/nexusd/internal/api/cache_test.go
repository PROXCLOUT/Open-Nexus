package api

import (
	"fmt"
	"net/http/httptest"
	"testing"
	"time"
)

func TestReplayCacheBounded(t *testing.T) {
	e := newEnv(t)
	for i := 0; i < maxCache+50; i++ {
		body := fmt.Sprintf(`{"requestId":"cap-%d","op":"node.info","args":{}}`, i)
		w := httptest.NewRecorder()
		e.h.ServeHTTP(w, benchReq(e, body))
		if w.Code != 200 {
			t.Fatal(w.Code, w.Body.String())
		}
	}
	if len(e.h.cache) > maxCache || len(e.h.order) != len(e.h.cache) {
		t.Fatalf("cache %d, order %d, cap %d", len(e.h.cache), len(e.h.order), maxCache)
	}
	e.now = e.now.Add(replayTTL + time.Minute)
	w := httptest.NewRecorder()
	e.h.ServeHTTP(w, benchReq(e, `{"requestId":"after","op":"node.info","args":{}}`))
	if len(e.h.cache) != 1 {
		t.Fatalf("expired entries not evicted: %d", len(e.h.cache))
	}
}
