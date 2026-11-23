// Package ratelimit enforces the destructive-operation limit of a node
// (contracts/nexusd-ops.md, "Ratenbegrenzung"): at most Limit per Window,
// persisted so a restart does not reset it.
package ratelimit

import (
	"encoding/json"
	"os"
	"path/filepath"
	"sync"
	"time"
)

// Default limits of the contract.
const (
	DefaultLimit  = 10
	DefaultWindow = time.Hour
)

// Limiter is a sliding-window counter persisted in a JSON file.
type Limiter struct {
	path   string
	limit  int
	window time.Duration
	now    func() time.Time

	mu    sync.Mutex
	stamp []int64 // unix nanoseconds of accepted calls
}

// New loads (or creates) the limiter. The configured limit can only lower
// the contract default: values above DefaultLimit are clamped.
func New(path string, limit int, now func() time.Time) (*Limiter, error) {
	if limit <= 0 || limit > DefaultLimit {
		limit = DefaultLimit
	}
	if now == nil {
		now = time.Now
	}
	l := &Limiter{path: path, limit: limit, window: DefaultWindow, now: now}
	data, err := os.ReadFile(path)
	switch {
	case err == nil:
		if err := json.Unmarshal(data, &l.stamp); err != nil {
			return nil, err
		}
	case os.IsNotExist(err):
	default:
		return nil, err
	}
	return l, nil
}

// Limit returns the effective limit per window.
func (l *Limiter) Limit() int { return l.limit }

// Allow records one destructive call and reports whether it is within the
// limit. A refused call is not recorded.
func (l *Limiter) Allow() (bool, error) {
	l.mu.Lock()
	defer l.mu.Unlock()
	now := l.now()
	cut := now.Add(-l.window).UnixNano()
	kept := l.stamp[:0]
	for _, s := range l.stamp {
		if s > cut {
			kept = append(kept, s)
		}
	}
	l.stamp = kept
	if len(l.stamp) >= l.limit {
		return false, nil
	}
	l.stamp = append(l.stamp, now.UnixNano())
	return true, l.save()
}

func (l *Limiter) save() error {
	data, err := json.Marshal(l.stamp)
	if err != nil {
		return err
	}
	tmp, err := os.CreateTemp(filepath.Dir(l.path), ".tmp-*")
	if err != nil {
		return err
	}
	defer os.Remove(tmp.Name())
	if _, err := tmp.Write(data); err != nil {
		tmp.Close()
		return err
	}
	if err := tmp.Sync(); err != nil {
		tmp.Close()
		return err
	}
	if err := tmp.Close(); err != nil {
		return err
	}
	return os.Rename(tmp.Name(), l.path)
}
