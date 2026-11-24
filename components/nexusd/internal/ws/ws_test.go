package ws

import (
	"bytes"
	"context"
	"errors"
	"net"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
	"time"
)

func echoServer(t *testing.T, maxMsg int64, origin func(string) bool) *httptest.Server {
	t.Helper()
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		c, err := Upgrade(w, r, maxMsg, origin)
		if err != nil {
			return
		}
		defer c.Close(CloseNormal, "")
		for {
			op, data, err := c.ReadMessage()
			if err != nil {
				return
			}
			if c.WriteMessage(op, data) != nil {
				return
			}
		}
	}))
	t.Cleanup(srv.Close)
	return srv
}

func dial(t *testing.T, srv *httptest.Server, hdr http.Header, maxMsg int64) (*Conn, error) {
	t.Helper()
	nc, err := net.Dial("tcp", strings.TrimPrefix(srv.URL, "http://"))
	if err != nil {
		t.Fatal(err)
	}
	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()
	c, err := Dial(ctx, nc, "localhost", "/x?y=1", hdr, maxMsg)
	if err != nil {
		nc.Close()
	}
	return c, err
}

func TestEchoTextBinaryAndLargeFrames(t *testing.T) {
	srv := echoServer(t, 1<<20, nil)
	c, err := dial(t, srv, nil, 1<<20)
	if err != nil {
		t.Fatal(err)
	}
	defer c.Close(CloseNormal, "")
	for _, size := range []int{0, 1, 125, 126, 70000} { // all three length encodings
		msg := bytes.Repeat([]byte{0xA5}, size)
		if err := c.WriteMessage(OpBinary, msg); err != nil {
			t.Fatal(err)
		}
		op, got, err := c.ReadMessage()
		if err != nil || op != OpBinary || !bytes.Equal(got, msg) {
			t.Fatalf("size %d: op %d len %d err %v", size, op, len(got), err)
		}
	}
	if err := c.WriteMessage(OpText, []byte(`{"type":"ping"}`)); err != nil {
		t.Fatal(err)
	}
	if op, got, err := c.ReadMessage(); err != nil || op != OpText || string(got) != `{"type":"ping"}` {
		t.Fatalf("%d %q %v", op, got, err)
	}
}

func TestCloseEndsTheReader(t *testing.T) {
	srv := echoServer(t, 1<<20, nil)
	c, err := dial(t, srv, nil, 1<<20)
	if err != nil {
		t.Fatal(err)
	}
	_ = c.Close(CloseNormal, "bye")
	if _, _, err := c.ReadMessage(); err == nil {
		t.Fatal("reading after close must fail")
	}
	if err := c.WriteMessage(OpText, []byte("x")); !errors.Is(err, ErrClosed) {
		t.Errorf("writing after close: %v", err)
	}
}

func TestOversizedMessageClosesTheConnection(t *testing.T) {
	srv := echoServer(t, 1024, nil)
	c, err := dial(t, srv, nil, 1<<20)
	if err != nil {
		t.Fatal(err)
	}
	defer c.Close(CloseNormal, "")
	_ = c.WriteMessage(OpBinary, make([]byte, 4096))
	if _, _, err := c.ReadMessage(); err == nil {
		t.Fatal("the server must refuse a message over its limit")
	}
}

func TestOriginIsChecked(t *testing.T) {
	srv := echoServer(t, 1024, func(o string) bool { return o == "https://panel.example.com" })
	if _, err := dial(t, srv, http.Header{"Origin": {"https://evil.example"}}, 1024); err == nil {
		t.Error("a foreign origin must be refused")
	}
	c, err := dial(t, srv, http.Header{"Origin": {"https://panel.example.com"}}, 1024)
	if err != nil {
		t.Fatal(err)
	}
	c.Close(CloseNormal, "")
}

func TestPlainHTTPIsNotAnUpgrade(t *testing.T) {
	srv := echoServer(t, 1024, nil)
	resp, err := http.Get(srv.URL)
	if err != nil {
		t.Fatal(err)
	}
	resp.Body.Close()
	if resp.StatusCode != http.StatusBadRequest {
		t.Errorf("status %d", resp.StatusCode)
	}
}

// A server must refuse unmasked client frames.
func TestUnmaskedClientFrameIsRefused(t *testing.T) {
	srv := echoServer(t, 1024, nil)
	c, err := dial(t, srv, nil, 1024)
	if err != nil {
		t.Fatal(err)
	}
	c.client = false // write an unmasked frame
	_ = c.WriteMessage(OpBinary, []byte("x"))
	c.client = true
	if _, _, err := c.ReadMessage(); err == nil {
		t.Fatal("unmasked frame must close the connection")
	}
}
