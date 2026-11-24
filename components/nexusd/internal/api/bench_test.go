package api

import (
	"bytes"
	"fmt"
	"net/http"
	"net/http/httptest"
	"testing"
)

func benchReq(e *env, body string) *http.Request {
	t, sig := sign(e.priv, e.now, testActor, body)
	req := httptest.NewRequest("POST", "/v1/ops", bytes.NewBufferString(body))
	req.Header.Set("X-Nexus-Timestamp", t)
	req.Header.Set("X-Nexus-Actor", testActor)
	req.Header.Set("X-Nexus-Signature", sig)
	return req
}

// BenchmarkReplay measures signature verification, strict decoding and the
// replay-cache hit path (no backend, no event log write).
func BenchmarkReplay(b *testing.B) {
	e := newEnv(b)
	body := `{"requestId":"bench-replay","op":"node.info","args":{}}`
	e.h.ServeHTTP(httptest.NewRecorder(), benchReq(e, body))
	reqs := make([]*http.Request, b.N)
	for i := range reqs {
		reqs[i] = benchReq(e, body)
	}
	b.ReportAllocs()
	b.ResetTimer()
	for i := 0; i < b.N; i++ {
		w := httptest.NewRecorder()
		e.h.ServeHTTP(w, reqs[i])
		if w.Code != 200 {
			b.Fatal(w.Code)
		}
	}
}

// BenchmarkDispatch measures the full pipeline for a fresh request id
// (verification, decode, op, event log append with fsync).
func BenchmarkDispatch(b *testing.B) {
	e := newEnv(b)
	reqs := make([]*http.Request, b.N)
	for i := range reqs {
		reqs[i] = benchReq(e, fmt.Sprintf(`{"requestId":"bench-%d","op":"node.info","args":{}}`, i))
	}
	b.ReportAllocs()
	b.ResetTimer()
	for i := 0; i < b.N; i++ {
		w := httptest.NewRecorder()
		e.h.ServeHTTP(w, reqs[i])
		if w.Code != 200 {
			b.Fatal(w.Code, w.Body.String())
		}
	}
}
