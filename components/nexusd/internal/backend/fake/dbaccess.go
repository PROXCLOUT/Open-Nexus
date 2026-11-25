package fake

import (
	"context"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// DatabaseAccessSet records whether the simulated engine listens beyond the loopback address (ADR-0024; default: no).
func (b *Backend) DatabaseAccessSet(_ context.Context, a ops.DatabaseAccessSetArgs) (ops.DatabaseAccessSetResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if _, err := b.active(a.Cell); err != nil {
		return ops.DatabaseAccessSetResult{}, err
	}
	s, err := b.database(a.Cell, a.Service)
	if err != nil {
		return ops.DatabaseAccessSetResult{}, err
	}
	s.External = a.External
	s.logf(b.now().UTC(), "stdout", "database listener changed")
	return ops.DatabaseAccessSetResult{External: a.External, Port: s.Port, TLS: a.External}, b.save()
}

// DatabaseExternal reports whether a simulated database listens beyond the loopback address (tests).
func (b *Backend) DatabaseExternal(cell, service string) bool {
	b.mu.Lock()
	defer b.mu.Unlock()
	s, err := b.database(cell, service)
	return err == nil && s.External
}
