// Package eventlog is the local, append-only, hash-chained event log of
// nexusd (events.log, contracts/audit-events.md): one canonical JSON event
// per line, hash = "sha256:" + hex(SHA-256(prev_hash + "\n" + canonical JSON
// without hash)).
package eventlog

import (
	"bufio"
	"bytes"
	"crypto/rand"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"sync"
	"syscall"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// SchemaVersion is the audit event schema version.
const SchemaVersion = 1

// ZeroHash is the prev_hash of the first event.
const ZeroHash = "sha256:0000000000000000000000000000000000000000000000000000000000000000"

// Actor is who acted.
type Actor struct {
	Type       string  `json:"type"`
	ID         string  `json:"id"`
	OnBehalfOf *string `json:"on_behalf_of"`
}

// Resource names the target of an event.
type Resource struct {
	Type string `json:"type"`
	ID   string `json:"id"`
}

// Event is the nexusd subset of the audit event schema.
type Event struct {
	SchemaVersion int            `json:"schema_version"`
	EventID       string         `json:"event_id"`
	Seq           uint64         `json:"seq"`
	PrevHash      string         `json:"prev_hash"`
	Hash          string         `json:"hash"`
	Timestamp     string         `json:"timestamp"`
	Layer         string         `json:"layer"`
	Severity      string         `json:"severity"` // info | warning | critical
	Category      string         `json:"category"`
	Action        string         `json:"action"`
	Result        string         `json:"result"` // success | failure | denied
	Actor         Actor          `json:"actor"`
	NodeID        string         `json:"node_id"`
	RequestID     string         `json:"request_id,omitempty"`
	Resource      *Resource      `json:"resource,omitempty"`
	PolicyID      string         `json:"policy_id,omitempty"`
	Metadata      map[string]any `json:"metadata"`
}

// Log is an append-only event log file. It is safe for concurrent use and
// for appends by a second process (the local console commands): the file is
// locked per append and the chain head is re-read when the file changed.
type Log struct {
	path string
	// NodeID provides the node_id of new events.
	NodeID func() string
	// Now is the clock (tests).
	Now func() time.Time

	mu   sync.Mutex
	seq  uint64
	head string
	size int64
}

// Open opens (creating if needed) the log at path. A torn last line (crash
// during a write that was never acknowledged) is cut off.
func Open(path string, nodeID func() string) (*Log, error) {
	l := &Log{path: path, NodeID: nodeID, Now: time.Now, head: ZeroHash}
	f, err := os.OpenFile(path, os.O_RDWR|os.O_CREATE, 0o600)
	if err != nil {
		return nil, err
	}
	defer f.Close()
	if err := lock(f); err != nil {
		return nil, err
	}
	defer unlock(f)
	if err := l.load(f); err != nil {
		return nil, err
	}
	return l, nil
}

func lock(f *os.File) error   { return syscall.Flock(int(f.Fd()), syscall.LOCK_EX) }
func unlock(f *os.File) error { return syscall.Flock(int(f.Fd()), syscall.LOCK_UN) }

// load reads the chain head from the end of the file.
func (l *Log) load(f *os.File) error {
	st, err := f.Stat()
	if err != nil {
		return err
	}
	l.size = st.Size()
	l.seq, l.head = 0, ZeroHash
	if st.Size() == 0 {
		return nil
	}
	// Read up to the last 256 KiB; an event is far smaller.
	n := int64(256 << 10)
	if n > st.Size() {
		n = st.Size()
	}
	buf := make([]byte, n)
	if _, err := f.ReadAt(buf, st.Size()-n); err != nil {
		return err
	}
	if buf[len(buf)-1] != '\n' {
		cut := bytes.LastIndexByte(buf, '\n')
		keep := st.Size() - n + int64(cut+1)
		if cut < 0 {
			keep = 0
			if st.Size() > n {
				return errors.New("eventlog: last line too long")
			}
		}
		if err := f.Truncate(keep); err != nil {
			return err
		}
		l.size = keep
		buf = buf[:max(cut+1, 0)]
		if keep == 0 {
			return nil
		}
	}
	lines := bytes.Split(bytes.TrimRight(buf, "\n"), []byte("\n"))
	last := lines[len(lines)-1]
	var e Event
	if err := json.Unmarshal(last, &e); err != nil {
		return fmt.Errorf("eventlog: last line unreadable: %w", err)
	}
	l.seq, l.head = e.Seq, e.Hash
	return nil
}

// Canonical encodes v as canonical JSON: keys sorted, no insignificant
// whitespace, UTF-8, no HTML escaping.
func Canonical(v any) ([]byte, error) {
	raw, err := json.Marshal(v)
	if err != nil {
		return nil, err
	}
	return canonicalizeJSON(raw)
}

func canonicalizeJSON(raw []byte) ([]byte, error) {
	doc, err := decodeJSON(raw)
	if err != nil {
		return nil, err
	}
	return encodeCanonical(doc)
}

func decodeJSON(raw []byte) (any, error) {
	dec := json.NewDecoder(bytes.NewReader(raw))
	dec.UseNumber()
	var doc any
	err := dec.Decode(&doc)
	return doc, err
}

// decodeDoc decodes a JSON object into a generic map (numbers kept exact).
func decodeDoc(raw []byte) (map[string]any, error) {
	doc, err := decodeJSON(raw)
	if err != nil {
		return nil, err
	}
	m, ok := doc.(map[string]any)
	if !ok {
		return nil, errors.New("eventlog: event is not a JSON object")
	}
	return m, nil
}

// encodeCanonical writes doc with sorted keys (map order), no HTML escaping.
func encodeCanonical(doc any) ([]byte, error) {
	var out bytes.Buffer
	enc := json.NewEncoder(&out)
	enc.SetEscapeHTML(false)
	if err := enc.Encode(doc); err != nil {
		return nil, err
	}
	return bytes.TrimRight(out.Bytes(), "\n"), nil
}

// hashOf computes the event hash from the canonical JSON without "hash".
func hashOf(prev string, canonicalWithoutHash []byte) string {
	h := sha256.New()
	io.WriteString(h, prev+"\n")
	h.Write(canonicalWithoutHash)
	return "sha256:" + hex.EncodeToString(h.Sum(nil))
}

// withoutHash returns the canonical JSON of the event with "hash" removed.
func withoutHash(raw []byte) ([]byte, error) {
	m, err := decodeDoc(raw)
	if err != nil {
		return nil, err
	}
	delete(m, "hash")
	return encodeCanonical(m)
}

// Append fills the chain fields of e (event_id, seq, prev_hash, hash and, if
// empty, timestamp, schema_version, layer, node_id) and writes it durably.
// It returns the completed event.
func (l *Log) Append(e Event) (Event, error) {
	l.mu.Lock()
	defer l.mu.Unlock()
	f, err := os.OpenFile(l.path, os.O_RDWR|os.O_APPEND|os.O_CREATE, 0o600)
	if err != nil {
		return e, err
	}
	defer f.Close()
	if err := lock(f); err != nil {
		return e, err
	}
	defer unlock(f)
	if st, err := f.Stat(); err != nil {
		return e, err
	} else if st.Size() != l.size {
		if err := l.load(f); err != nil { // another process appended
			return e, err
		}
	}
	now := l.Now().UTC()
	e.SchemaVersion = SchemaVersion
	if e.Layer == "" {
		e.Layer = "server"
	}
	if e.Timestamp == "" {
		e.Timestamp = now.Format(time.RFC3339)
	}
	if e.NodeID == "" && l.NodeID != nil {
		e.NodeID = l.NodeID()
	}
	if e.Metadata == nil {
		e.Metadata = map[string]any{}
	}
	e.EventID = "nev_" + ops.NewULID(now, rand.Reader)
	e.Seq = l.seq + 1
	e.PrevHash = l.head
	// One marshal+decode pass; the hash input is the document without "hash".
	raw, err := json.Marshal(e)
	if err != nil {
		return e, err
	}
	doc, err := decodeDoc(raw)
	if err != nil {
		return e, err
	}
	delete(doc, "hash")
	nohash, err := encodeCanonical(doc)
	if err != nil {
		return e, err
	}
	e.Hash = hashOf(e.PrevHash, nohash)
	doc["hash"] = e.Hash
	line, err := encodeCanonical(doc)
	if err != nil {
		return e, err
	}
	line = append(line, '\n')
	if _, err := f.Write(line); err != nil {
		return e, err
	}
	if err := f.Sync(); err != nil {
		return e, err
	}
	l.seq, l.head, l.size = e.Seq, e.Hash, l.size+int64(len(line))
	return e, nil
}

// minFreeBytes is the free space below which the log counts as not writable.
const minFreeBytes = 4 << 20

// Writable checks, without writing anything, that the next event can be
// appended: the file opens for appending and the volume has room (B-20).
func (l *Log) Writable() error {
	l.mu.Lock()
	defer l.mu.Unlock()
	f, err := os.OpenFile(l.path, os.O_WRONLY|os.O_APPEND|os.O_CREATE, 0o600)
	if err != nil {
		return err
	}
	defer f.Close()
	var st syscall.Statfs_t
	if err := syscall.Fstatfs(int(f.Fd()), &st); err != nil {
		return err
	}
	if free := int64(st.Bavail) * int64(st.Bsize); free < minFreeBytes {
		return fmt.Errorf("event log volume has only %d bytes free", free)
	}
	return nil
}

// Head returns the last sequence number and chain hash.
func (l *Log) Head() (uint64, string) {
	l.mu.Lock()
	defer l.mu.Unlock()
	if f, err := os.Open(l.path); err == nil {
		defer f.Close()
		if st, err := f.Stat(); err == nil && st.Size() != l.size {
			l.load(f)
		}
	}
	return l.seq, l.head
}

// Read returns up to limit events with seq > after as raw canonical JSON,
// plus the head. It errors with events.after_invalid if after is beyond the
// last sequence number.
func (l *Log) Read(after uint64, limit int) ([]json.RawMessage, uint64, string, error) {
	last, head := l.Head()
	if after > last {
		return nil, last, head, ops.Errorf(ops.CodeEventsAfterInvalid, "after=%d is beyond the last seq %d", after, last)
	}
	f, err := os.Open(l.path)
	if err != nil {
		return nil, last, head, err
	}
	defer f.Close()
	out := []json.RawMessage{}
	sc := bufio.NewScanner(f)
	sc.Buffer(make([]byte, 64<<10), 4<<20)
	for sc.Scan() && len(out) < limit {
		var probe struct {
			Seq uint64 `json:"seq"`
		}
		if err := json.Unmarshal(sc.Bytes(), &probe); err != nil {
			return nil, last, head, err
		}
		if probe.Seq > after {
			out = append(out, append(json.RawMessage(nil), sc.Bytes()...))
		}
	}
	return out, last, head, sc.Err()
}

// BrokenError describes where a chain verification failed.
type BrokenError struct {
	Seq    uint64
	Reason string
}

func (e *BrokenError) Error() string {
	return fmt.Sprintf("event chain broken at seq %d: %s", e.Seq, e.Reason)
}

// Verify checks a whole log: gap-free seq from 1, prev_hash links and every
// hash. It returns the number of events and the head hash.
func Verify(path string) (int, string, error) {
	f, err := os.Open(path)
	if err != nil {
		return 0, "", err
	}
	defer f.Close()
	return VerifyReader(f)
}

// VerifyReader is Verify over a reader of JSON lines.
func VerifyReader(r io.Reader) (int, string, error) {
	sc := bufio.NewScanner(r)
	sc.Buffer(make([]byte, 64<<10), 4<<20)
	prev, n := ZeroHash, 0
	for sc.Scan() {
		n++
		var e Event
		if err := json.Unmarshal(sc.Bytes(), &e); err != nil {
			return n, prev, &BrokenError{Seq: uint64(n), Reason: "unreadable line"}
		}
		if e.Seq != uint64(n) {
			return n, prev, &BrokenError{Seq: uint64(n), Reason: fmt.Sprintf("seq gap (found %d)", e.Seq)}
		}
		if e.PrevHash != prev {
			return n, prev, &BrokenError{Seq: e.Seq, Reason: "prev_hash does not match the previous event"}
		}
		nohash, err := withoutHash(sc.Bytes())
		if err != nil {
			return n, prev, &BrokenError{Seq: e.Seq, Reason: "unreadable event"}
		}
		if hashOf(e.PrevHash, nohash) != e.Hash {
			return n, prev, &BrokenError{Seq: e.Seq, Reason: "hash mismatch (event modified)"}
		}
		prev = e.Hash
	}
	if err := sc.Err(); err != nil {
		return n, prev, err
	}
	return n, prev, nil
}
