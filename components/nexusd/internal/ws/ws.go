// Package ws is a small RFC 6455 WebSocket implementation (standard library only): the server side for the stream
// endpoint of nexusd and the relay, the client side for the Incus exec websocket and the relay's connection to nexusd.
// No extensions, no compression, no sub-protocols. Messages are limited in size; control frames are answered inside
// ReadMessage (ping -> pong, close -> close).
package ws

import (
	"bufio"
	"bytes"
	"context"
	"crypto/rand"
	"crypto/sha1" //nolint:gosec // RFC 6455 handshake, not a security use
	"encoding/base64"
	"encoding/binary"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"strings"
	"sync"
	"time"
)

// Opcodes.
const (
	OpContinuation byte = 0x0
	OpText         byte = 0x1
	OpBinary       byte = 0x2
	OpClose        byte = 0x8
	OpPing         byte = 0x9
	OpPong         byte = 0xA
)

// Close codes used here.
const (
	CloseNormal    uint16 = 1000
	CloseGoingAway        = 1001
	CloseProtocol         = 1002
	CloseTooBig           = 1009
	CloseInternal         = 1011
)

const guid = "258EAFA5-E914-47DA-95CA-C5AB0DC85B11"

// ErrClosed is returned by ReadMessage after the peer closed the connection (close frame or EOF).
var ErrClosed = errors.New("websocket closed")

// Conn is one WebSocket connection. ReadMessage must be called from one goroutine; writes are serialised.
type Conn struct {
	nc     net.Conn
	br     *bufio.Reader
	client bool
	maxMsg int64

	wmu    sync.Mutex
	closed bool
}

func acceptKey(key string) string {
	h := sha1.Sum([]byte(key + guid)) //nolint:gosec
	return base64.StdEncoding.EncodeToString(h[:])
}

func headerHas(h http.Header, name, token string) bool {
	for _, v := range h.Values(name) {
		for _, p := range strings.Split(v, ",") {
			if strings.EqualFold(strings.TrimSpace(p), token) {
				return true
			}
		}
	}
	return false
}

// Upgrade performs the server handshake. originOK, if set, decides about the Origin header (nil: not checked).
// protos are the sub-protocols the server speaks: the first one the client offers is answered (a browser drops the
// connection when it asked for a sub-protocol and gets none).
// On failure an HTTP error was written already.
func Upgrade(w http.ResponseWriter, r *http.Request, maxMsg int64, originOK func(origin string) bool, protos ...string) (*Conn, error) {
	fail := func(code int, msg string) (*Conn, error) {
		http.Error(w, msg, code)
		return nil, errors.New(msg)
	}
	if r.Method != http.MethodGet || !headerHas(r.Header, "Connection", "upgrade") || !headerHas(r.Header, "Upgrade", "websocket") {
		return fail(http.StatusBadRequest, "websocket upgrade expected")
	}
	if r.Header.Get("Sec-WebSocket-Version") != "13" {
		w.Header().Set("Sec-WebSocket-Version", "13")
		return fail(http.StatusBadRequest, "unsupported websocket version")
	}
	key := r.Header.Get("Sec-WebSocket-Key")
	if raw, err := base64.StdEncoding.DecodeString(key); err != nil || len(raw) != 16 {
		return fail(http.StatusBadRequest, "bad Sec-WebSocket-Key")
	}
	if originOK != nil {
		if o := r.Header.Get("Origin"); o != "" && !originOK(o) {
			return fail(http.StatusForbidden, "origin not allowed")
		}
	}
	hj, ok := w.(http.Hijacker)
	if !ok {
		return fail(http.StatusInternalServerError, "no hijack")
	}
	nc, brw, err := hj.Hijack()
	if err != nil {
		return nil, err
	}
	_ = nc.SetDeadline(time.Time{})
	chosen := ""
	for _, offered := range r.Header.Values("Sec-WebSocket-Protocol") {
		for _, o := range strings.Split(offered, ",") {
			o = strings.TrimSpace(o)
			for _, p := range protos {
				if chosen == "" && o == p {
					chosen = p
				}
			}
		}
	}
	resp := "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: " + acceptKey(key) + "\r\n"
	if chosen != "" {
		resp += "Sec-WebSocket-Protocol: " + chosen + "\r\n"
	}
	resp += "\r\n"
	if _, err := brw.WriteString(resp); err != nil {
		nc.Close()
		return nil, err
	}
	if err := brw.Flush(); err != nil {
		nc.Close()
		return nil, err
	}
	return &Conn{nc: nc, br: brw.Reader, maxMsg: maxMsg}, nil
}

// Dial performs the client handshake over an already connected nc (a unix socket for Incus, TCP for nexusd).
// host is the Host header, path includes the query. hdr is added to the request.
func Dial(ctx context.Context, nc net.Conn, host, path string, hdr http.Header, maxMsg int64) (*Conn, error) {
	if dl, ok := ctx.Deadline(); ok {
		_ = nc.SetDeadline(dl)
		defer nc.SetDeadline(time.Time{})
	}
	raw := make([]byte, 16)
	if _, err := rand.Read(raw); err != nil {
		return nil, err
	}
	key := base64.StdEncoding.EncodeToString(raw)
	var req bytes.Buffer
	fmt.Fprintf(&req, "GET %s HTTP/1.1\r\nHost: %s\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: %s\r\nSec-WebSocket-Version: 13\r\n", path, host, key)
	for k, vs := range hdr {
		for _, v := range vs {
			if strings.ContainsAny(k+v, "\r\n") {
				return nil, errors.New("ws: bad header")
			}
			fmt.Fprintf(&req, "%s: %s\r\n", k, v)
		}
	}
	req.WriteString("\r\n")
	if _, err := nc.Write(req.Bytes()); err != nil {
		return nil, err
	}
	br := bufio.NewReader(nc)
	resp, err := http.ReadResponse(br, &http.Request{Method: http.MethodGet})
	if err != nil {
		return nil, err
	}
	if resp.StatusCode != http.StatusSwitchingProtocols || resp.Header.Get("Sec-WebSocket-Accept") != acceptKey(key) {
		resp.Body.Close()
		return nil, fmt.Errorf("ws: handshake refused: %s", resp.Status)
	}
	return &Conn{nc: nc, br: br, client: true, maxMsg: maxMsg}, nil
}

// SetReadDeadline sets the read deadline of the underlying connection.
func (c *Conn) SetReadDeadline(t time.Time) error { return c.nc.SetReadDeadline(t) }

// RemoteAddr is the peer address.
func (c *Conn) RemoteAddr() net.Addr { return c.nc.RemoteAddr() }

func (c *Conn) writeFrame(op byte, payload []byte) error {
	c.wmu.Lock()
	defer c.wmu.Unlock()
	if c.closed {
		return ErrClosed
	}
	return c.writeLocked(op, payload)
}

// writeLocked writes one frame; the caller holds wmu.
func (c *Conn) writeLocked(op byte, payload []byte) error {
	var hdr [14]byte
	hdr[0] = 0x80 | op
	n := 2
	maskBit := byte(0)
	if c.client {
		maskBit = 0x80
	}
	switch l := len(payload); {
	case l < 126:
		hdr[1] = maskBit | byte(l)
	case l <= 0xFFFF:
		hdr[1] = maskBit | 126
		binary.BigEndian.PutUint16(hdr[2:], uint16(l))
		n = 4
	default:
		hdr[1] = maskBit | 127
		binary.BigEndian.PutUint64(hdr[2:], uint64(l))
		n = 10
	}
	out := payload
	if c.client {
		var mask [4]byte
		if _, err := rand.Read(mask[:]); err != nil {
			return err
		}
		copy(hdr[n:], mask[:])
		n += 4
		out = make([]byte, len(payload))
		for i, b := range payload {
			out[i] = b ^ mask[i%4]
		}
	}
	_ = c.nc.SetWriteDeadline(time.Now().Add(30 * time.Second))
	if _, err := c.nc.Write(hdr[:n]); err != nil {
		return err
	}
	_, err := c.nc.Write(out)
	return err
}

// WriteMessage sends one text or binary message.
func (c *Conn) WriteMessage(op byte, data []byte) error {
	if op != OpText && op != OpBinary {
		return errors.New("ws: not a data opcode")
	}
	return c.writeFrame(op, data)
}

// Close sends a close frame (once) and closes the connection.
func (c *Conn) Close(code uint16, reason string) error {
	c.wmu.Lock()
	if !c.closed {
		c.closed = true
		if len(reason) > 100 {
			reason = reason[:100]
		}
		p := make([]byte, 2, 2+len(reason))
		binary.BigEndian.PutUint16(p, code)
		_ = c.writeLocked(OpClose, append(p, reason...))
	}
	c.wmu.Unlock()
	return c.nc.Close()
}

// ReadMessage returns the next complete text or binary message. Control frames are handled here. After the peer
// closed, it returns ErrClosed.
func (c *Conn) ReadMessage() (byte, []byte, error) {
	var msg []byte
	var msgOp byte
	for {
		fin, op, payload, err := c.readFrame()
		if err != nil {
			return 0, nil, err
		}
		switch op {
		case OpPing:
			_ = c.writeFrame(OpPong, payload)
			continue
		case OpPong:
			continue
		case OpClose:
			code := CloseNormal
			if len(payload) >= 2 {
				code = binary.BigEndian.Uint16(payload)
			}
			_ = c.Close(code, "")
			return 0, nil, ErrClosed
		case OpText, OpBinary:
			if msg != nil {
				_ = c.Close(CloseProtocol, "unfinished message")
				return 0, nil, errors.New("ws: new data frame inside a fragmented message")
			}
			msgOp = op
		case OpContinuation:
			if msg == nil {
				_ = c.Close(CloseProtocol, "unexpected continuation")
				return 0, nil, errors.New("ws: unexpected continuation frame")
			}
		default:
			_ = c.Close(CloseProtocol, "unknown opcode")
			return 0, nil, errors.New("ws: unknown opcode")
		}
		if int64(len(msg))+int64(len(payload)) > c.maxMsg {
			_ = c.Close(CloseTooBig, "message too big")
			return 0, nil, errors.New("ws: message too big")
		}
		if msg == nil {
			msg = make([]byte, 0, len(payload))
		}
		msg = append(msg, payload...)
		if fin {
			return msgOp, msg, nil
		}
	}
}

func (c *Conn) readFrame() (fin bool, op byte, payload []byte, err error) {
	var h [2]byte
	if _, err = io.ReadFull(c.br, h[:]); err != nil {
		if errors.Is(err, io.EOF) || errors.Is(err, io.ErrUnexpectedEOF) || errors.Is(err, net.ErrClosed) {
			err = ErrClosed
		}
		return
	}
	fin, op = h[0]&0x80 != 0, h[0]&0x0F
	if h[0]&0x70 != 0 {
		_ = c.Close(CloseProtocol, "reserved bits")
		return false, 0, nil, errors.New("ws: reserved bits set")
	}
	masked := h[1]&0x80 != 0
	if masked == c.client { // clients must mask, servers must not
		_ = c.Close(CloseProtocol, "mask")
		return false, 0, nil, errors.New("ws: wrong masking")
	}
	l := uint64(h[1] & 0x7F)
	switch l {
	case 126:
		var b [2]byte
		if _, err = io.ReadFull(c.br, b[:]); err != nil {
			return
		}
		l = uint64(binary.BigEndian.Uint16(b[:]))
	case 127:
		var b [8]byte
		if _, err = io.ReadFull(c.br, b[:]); err != nil {
			return
		}
		l = binary.BigEndian.Uint64(b[:])
	}
	if op >= 0x8 && (l > 125 || !fin) {
		_ = c.Close(CloseProtocol, "control frame")
		return false, 0, nil, errors.New("ws: bad control frame")
	}
	if l > uint64(c.maxMsg) {
		_ = c.Close(CloseTooBig, "frame too big")
		return false, 0, nil, errors.New("ws: frame too big")
	}
	var mask [4]byte
	if masked {
		if _, err = io.ReadFull(c.br, mask[:]); err != nil {
			return
		}
	}
	payload = make([]byte, l)
	if _, err = io.ReadFull(c.br, payload); err != nil {
		return
	}
	if masked {
		for i := range payload {
			payload[i] ^= mask[i%4]
		}
	}
	return
}
