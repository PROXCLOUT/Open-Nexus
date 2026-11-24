package fake

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// dbAdminSession is what the fake remembers of a dbadmin.start: like the real
// thing it keeps only the hash of the token, never the token itself.
type dbAdminSession struct {
	Tool      string
	TokenHash string
	ReadOnly  bool
	Started   time.Time
	Expires   time.Time
	Idle      time.Duration
}

// fakeDbAdminPort is the port the simulated tool "listens" on.
const fakeDbAdminPort = 8080

// DbAdminStart records the session (one per service: a new one replaces the
// old) and answers a listen port. The tool must run for a database of the cell.
func (b *Backend) DbAdminStart(_ context.Context, a ops.DbAdminStartArgs) (ops.DbAdminStartResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if _, err := b.active(a.Cell); err != nil {
		return ops.DbAdminStartResult{}, err
	}
	if _, err := b.database(a.Cell, a.Service); err != nil {
		return ops.DbAdminStartResult{}, err
	}
	sum := sha256.Sum256([]byte(a.SessionToken))
	now := b.now().UTC()
	if b.dbadmin == nil {
		b.dbadmin = map[string]dbAdminSession{}
	}
	b.dbadmin[a.Cell+"/"+a.Service] = dbAdminSession{
		Tool: a.Tool, TokenHash: hex.EncodeToString(sum[:]), ReadOnly: a.ReadOnly, Started: now,
		Expires: now.Add(time.Duration(a.TTLSeconds) * time.Second), Idle: time.Duration(a.IdleSeconds) * time.Second,
	}
	return ops.DbAdminStartResult{ListenPort: fakeDbAdminPort, StartedAt: now.Format(time.RFC3339)}, nil
}

// DbAdminStop ends the session of the service (no session: nothing to do).
func (b *Backend) DbAdminStop(_ context.Context, a ops.ServiceRef) (ops.Empty, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if _, err := b.database(a.Cell, a.Service); err != nil {
		return ops.Empty{}, err
	}
	delete(b.dbadmin, a.Cell+"/"+a.Service)
	return ops.Empty{}, nil
}

// DbAdminRunning reports whether a session of the service runs and has not
// passed its end (the real nexusd ends the tool itself after ttlSeconds).
func (b *Backend) DbAdminRunning(cell, service string) (tool string, ok bool) {
	b.mu.Lock()
	defer b.mu.Unlock()
	s, found := b.dbadmin[cell+"/"+service]
	if !found || !b.now().Before(s.Expires) {
		return "", false
	}
	return s.Tool, true
}
