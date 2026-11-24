// Package ticket issues single-use, short-lived tickets for byte streams (terminal, file download and upload).
// Only the SHA-256 of a ticket is kept, so a memory dump of nexusd does not yield usable tickets.
package ticket

import (
	"crypto/rand"
	"crypto/sha256"
	"encoding/base64"
	"sync"
	"time"
)

// TTL is how long a ticket can be redeemed.
const TTL = 60 * time.Second

const maxOpen = 4096

type entry struct {
	kind    string
	data    any
	expires time.Time
}

// Store holds open tickets in memory (they die with the process, which is intended).
type Store struct {
	mu  sync.Mutex
	m   map[[32]byte]entry
	now func() time.Time
}

// New returns an empty store.
func New() *Store { return &Store{m: map[[32]byte]entry{}, now: time.Now} }

// SetClock replaces the clock (tests).
func (s *Store) SetClock(now func() time.Time) { s.now = now }

// Issue returns a new ticket for kind and data and its expiry; ok is false when too many tickets are open.
func (s *Store) Issue(kind string, data any) (ticket string, expires time.Time, ok bool) {
	raw := make([]byte, 32)
	if _, err := rand.Read(raw); err != nil {
		return "", time.Time{}, false
	}
	ticket = base64.RawURLEncoding.EncodeToString(raw)
	s.mu.Lock()
	defer s.mu.Unlock()
	now := s.now()
	for h, e := range s.m {
		if now.After(e.expires) {
			delete(s.m, h)
		}
	}
	if len(s.m) >= maxOpen {
		return "", time.Time{}, false
	}
	expires = now.Add(TTL)
	s.m[sha256.Sum256([]byte(ticket))] = entry{kind: kind, data: data, expires: expires}
	return ticket, expires, true
}

// Redeem consumes the ticket: it works once, only for its kind and only until it expires.
func (s *Store) Redeem(kind, ticket string) (any, bool) {
	h := sha256.Sum256([]byte(ticket))
	s.mu.Lock()
	defer s.mu.Unlock()
	e, ok := s.m[h]
	if !ok {
		return nil, false
	}
	delete(s.m, h) // a wrong kind burns the ticket as well
	if e.kind != kind || s.now().After(e.expires) {
		return nil, false
	}
	return e.data, true
}
