package transfer

import (
	"context"
	"crypto/rand"
	"crypto/sha256"
	"crypto/subtle"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/fsutil"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Staging is the receiving end of a move between nodes (ADR-0029, MN-30). The target of a move has no route to the source (star: a worker never
// talks to another worker, and has no channel to the main server), so the relay pushes the export: cell.import.prepare announces sha256 and size
// and returns a single-use ticket; PUT /v1/imports/{ticket} stores exactly that many bytes with exactly that hash; cell.import with
// from.importId takes the staged file (once). Only the hash of the ticket is kept; an import lives one hour.
type Staging struct {
	Dir string
	Now func() time.Time

	mu sync.Mutex
}

// Limits of the staging area.
const (
	StageTTL   = time.Hour
	maxPending = 8
)

type stageMeta struct {
	ImportID   string `json:"importId"`
	TicketHash string `json:"ticketHash"` // hex SHA-256 of the ticket; empty once the ticket was used
	SHA256     string `json:"sha256"`
	Size       int64  `json:"sizeBytes"`
	ExpiresAt  string `json:"expiresAt"`
	Received   bool   `json:"received"`
}

func (s *Staging) now() time.Time {
	if s.Now != nil {
		return s.Now()
	}
	return time.Now()
}

func (s *Staging) dir() (string, error) {
	if s.Dir == "" {
		return "", errors.New("staging: no directory")
	}
	return s.Dir, os.MkdirAll(s.Dir, 0o700)
}

func (s *Staging) metaPath(dir, id string) string { return filepath.Join(dir, id+".json") }
func (s *Staging) dataPath(dir, id string) string { return filepath.Join(dir, id+".tar") }

func (s *Staging) load(dir, id string) (stageMeta, error) {
	var m stageMeta
	raw, err := os.ReadFile(s.metaPath(dir, id))
	if err != nil {
		return m, err
	}
	return m, json.Unmarshal(raw, &m)
}

func (s *Staging) save(dir string, m stageMeta) error {
	raw, _ := json.Marshal(m)
	return fsutil.WriteAtomic(s.metaPath(dir, m.ImportID), raw, 0o600)
}

func (s *Staging) drop(dir, id string) {
	os.Remove(s.dataPath(dir, id))
	os.Remove(s.dataPath(dir, id) + ".part")
	os.Remove(s.metaPath(dir, id))
}

// sweep removes expired imports and stray files; it returns the number of live ones.
func (s *Staging) sweep(dir string) int {
	entries, _ := os.ReadDir(dir)
	live := 0
	for _, e := range entries {
		id, ok := strings.CutSuffix(e.Name(), ".json")
		if !ok {
			base := strings.TrimSuffix(strings.TrimSuffix(e.Name(), ".part"), ".tar")
			if _, err := os.Stat(s.metaPath(dir, base)); errors.Is(err, os.ErrNotExist) {
				os.Remove(filepath.Join(dir, e.Name())) // data without metadata: never usable
			}
			continue
		}
		m, err := s.load(dir, id)
		exp, perr := time.Parse(time.RFC3339, m.ExpiresAt)
		if err != nil || perr != nil || !s.now().Before(exp) || !ops.ImportIDRe.MatchString(id) {
			s.drop(dir, id)
			continue
		}
		live++
	}
	return live
}

func random(n int) string {
	b := make([]byte, n)
	if _, err := rand.Read(b); err != nil {
		panic(err)
	}
	return base64.RawURLEncoding.EncodeToString(b)
}

func hashHex(s string) string {
	h := sha256.Sum256([]byte(s))
	return hex.EncodeToString(h[:])
}

// Prepare announces an import of size bytes with the given SHA-256 and returns its id and the single-use ticket.
func (s *Staging) Prepare(a ops.ImportPrepareArgs) (ops.ImportPrepareResult, error) {
	s.mu.Lock()
	defer s.mu.Unlock()
	dir, err := s.dir()
	if err != nil {
		return ops.ImportPrepareResult{}, err
	}
	if s.sweep(dir) >= maxPending {
		return ops.ImportPrepareResult{}, ops.Errorf(ops.CodeTransferBusy, "at most %d imports may wait at once", maxPending)
	}
	idb := make([]byte, 12)
	if _, err := rand.Read(idb); err != nil {
		return ops.ImportPrepareResult{}, err
	}
	id, ticket := "imp-"+hex.EncodeToString(idb), random(32)
	exp := s.now().Add(StageTTL).UTC()
	m := stageMeta{ImportID: id, TicketHash: hashHex(ticket), SHA256: a.SHA256, Size: a.SizeBytes, ExpiresAt: exp.Format(time.RFC3339)}
	if err := s.save(dir, m); err != nil {
		return ops.ImportPrepareResult{}, err
	}
	return ops.ImportPrepareResult{ImportID: id, Ticket: ticket, ExpiresAt: m.ExpiresAt}, nil
}

// find returns the import a ticket belongs to (constant-time comparison per entry).
func (s *Staging) find(dir, ticket string) (stageMeta, bool) {
	want := hashHex(ticket)
	entries, _ := os.ReadDir(dir)
	var hit stageMeta
	found := false
	for _, e := range entries {
		id, ok := strings.CutSuffix(e.Name(), ".json")
		if !ok {
			continue
		}
		m, err := s.load(dir, id)
		if err != nil || m.TicketHash == "" {
			continue
		}
		if subtle.ConstantTimeCompare([]byte(m.TicketHash), []byte(want)) == 1 {
			hit, found = m, true
		}
	}
	return hit, found
}

// Receive stores the body for the ticket: exactly the announced size, exactly the announced hash. The ticket is consumed before the first byte
// is read (a second PUT with it is refused, also after a failure); a failed transfer leaves nothing behind.
func (s *Staging) Receive(ticket string, body io.Reader) (int64, error) {
	s.mu.Lock()
	dir, err := s.dir()
	if err != nil {
		s.mu.Unlock()
		return 0, err
	}
	s.sweep(dir)
	m, ok := s.find(dir, ticket)
	if ok {
		m.TicketHash = ""
		err = s.save(dir, m)
	}
	s.mu.Unlock()
	if !ok {
		return 0, ops.Errorf(ops.CodeInvalidTransfer, "unknown, used or expired import ticket")
	}
	if err != nil {
		return 0, err
	}
	part := s.dataPath(dir, m.ImportID) + ".part"
	f, err := os.OpenFile(part, os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0o600)
	if err != nil {
		return 0, err
	}
	h := sha256.New()
	n, cerr := io.Copy(io.MultiWriter(f, h), io.LimitReader(body, m.Size+1))
	if err := f.Close(); cerr == nil {
		cerr = err
	}
	fail := func(e error) (int64, error) {
		s.mu.Lock()
		s.drop(dir, m.ImportID)
		s.mu.Unlock()
		return n, e
	}
	if cerr != nil {
		return fail(fmt.Errorf("import stream: %w", cerr))
	}
	if n != m.Size {
		return fail(ops.Errorf(ops.CodeTransferIntegrity, "import stream has %d bytes, %d were announced", n, m.Size))
	}
	if subtle.ConstantTimeCompare([]byte(hex.EncodeToString(h.Sum(nil))), []byte(m.SHA256)) != 1 {
		return fail(ops.Errorf(ops.CodeTransferIntegrity, "import stream sha256 does not match"))
	}
	s.mu.Lock()
	defer s.mu.Unlock()
	if err := os.Rename(part, s.dataPath(dir, m.ImportID)); err != nil {
		s.drop(dir, m.ImportID)
		return n, err
	}
	m.Received = true
	if err := s.save(dir, m); err != nil {
		s.drop(dir, m.ImportID)
		return n, err
	}
	return n, nil
}

// take hands out a received import once: the data file is moved out of the staging area (the caller removes it) and the entry is gone.
func (s *Staging) take(id, sha string) (string, error) {
	s.mu.Lock()
	defer s.mu.Unlock()
	dir, err := s.dir()
	if err != nil {
		return "", err
	}
	s.sweep(dir)
	if !ops.ImportIDRe.MatchString(id) {
		return "", ops.Errorf(ops.CodeExportNotFound, "import '%s' not found", id)
	}
	m, err := s.load(dir, id)
	if err != nil || !m.Received {
		return "", ops.Errorf(ops.CodeExportNotFound, "import '%s' not found or not received", id)
	}
	if subtle.ConstantTimeCompare([]byte(m.SHA256), []byte(sha)) != 1 {
		return "", ops.Errorf(ops.CodeArgsInvalid, "import sha256 mismatch")
	}
	taken := s.dataPath(dir, id) + ".taken"
	if err := os.Rename(s.dataPath(dir, id), taken); err != nil {
		return "", err
	}
	os.Remove(s.metaPath(dir, id))
	return taken, nil
}

type stagingKey struct{}

// WithStaging lets FetchTo resolve from.importId (set by the api layer for cell.import).
func WithStaging(ctx context.Context, s *Staging) context.Context {
	return context.WithValue(ctx, stagingKey{}, s)
}

// fetchStaged copies a staged import into dst, verifying the hash once more (the file sat on disk). The import is consumed.
func fetchStaged(ctx context.Context, from ops.ImportFrom, dst io.Writer, max int64) error {
	s, _ := ctx.Value(stagingKey{}).(*Staging)
	if s == nil {
		return ops.Errorf(ops.CodeExportNotFound, "no staged imports on this node")
	}
	path, err := s.take(from.ImportID, from.SHA256)
	if err != nil {
		return err
	}
	defer os.Remove(path)
	f, err := os.Open(path)
	if err != nil {
		return err
	}
	defer f.Close()
	h := sha256.New()
	n, err := io.Copy(io.MultiWriter(dst, h), io.LimitReader(f, max+1))
	if err != nil {
		return fmt.Errorf("staged import: %w", err)
	}
	if n > max {
		return fmt.Errorf("staged import exceeds %d bytes", max)
	}
	if subtle.ConstantTimeCompare([]byte(hex.EncodeToString(h.Sum(nil))), []byte(from.SHA256)) != 1 {
		return ops.Errorf(ops.CodeArgsInvalid, "export sha256 mismatch")
	}
	return nil
}
