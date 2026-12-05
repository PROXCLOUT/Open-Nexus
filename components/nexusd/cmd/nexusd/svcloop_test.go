package main

import (
	"context"
	"errors"
	"sync"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/backend/incus"
)

type stubChecker struct {
	mu                       sync.Mutex
	recFails, startFails     int
	rec, start, appr, routes int
	inLock                   *bool
	outsideLock              int
}

func (s *stubChecker) note() {
	if s.inLock != nil && !*s.inLock {
		s.outsideLock++
	}
}

func (s *stubChecker) ReconcileServices(context.Context) (incus.ServiceReport, error) {
	s.mu.Lock()
	defer s.mu.Unlock()
	s.note()
	s.rec++
	if s.rec <= s.recFails {
		return incus.ServiceReport{}, errors.New("incus does not answer")
	}
	return incus.ServiceReport{}, nil
}

func (s *stubChecker) ReconcileApprovals(context.Context) ([]string, error) {
	s.mu.Lock()
	defer s.mu.Unlock()
	s.note()
	s.appr++
	return nil, nil
}

func (s *stubChecker) StartServices(context.Context) ([]string, []string, error) {
	s.mu.Lock()
	defer s.mu.Unlock()
	s.note()
	s.start++
	if s.start <= s.startFails {
		return nil, []string{"s-x"}, nil
	}
	return nil, nil, nil
}

func (s *stubChecker) ReconcileRoutes(context.Context) error {
	s.mu.Lock()
	defer s.mu.Unlock()
	s.note()
	s.routes++
	return nil
}

// BC-22/BC-24: the start-up check is repeated until it works, the boot pass waits for the cells, the periodic pass runs
// services, approvals and routes, and everything runs under the operation lock.
func TestServiceLoopsRetryRunPeriodicallyAndLock(t *testing.T) {
	var opMu sync.Mutex
	held := false
	sc := &stubChecker{recFails: 2, startFails: 1, inLock: &held}
	locked := func(fn func()) {
		opMu.Lock()
		held = true
		defer func() { held = false; opMu.Unlock() }()
		fn()
	}
	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan struct{})
	go func() { runServiceLoops(ctx, sc, locked, time.Millisecond, 5*time.Millisecond, 50); close(done) }()
	deadline := time.Now().Add(3 * time.Second)
	for time.Now().Before(deadline) {
		sc.mu.Lock()
		ok := sc.routes >= 2 && sc.appr >= 2
		sc.mu.Unlock()
		if ok {
			break
		}
		time.Sleep(2 * time.Millisecond)
	}
	cancel()
	<-done
	sc.mu.Lock()
	defer sc.mu.Unlock()
	if sc.rec < 4 || sc.start < 2 { // 2 failed checks, then a start that waits for its cell, then the one that works
		t.Errorf("boot pass did not retry: check %d start %d", sc.rec, sc.start)
	}
	if sc.routes < 2 || sc.appr < 2 {
		t.Errorf("no periodic pass: routes %d approvals %d", sc.routes, sc.appr)
	}
	if sc.outsideLock != 0 {
		t.Errorf("%d calls ran outside the operation lock", sc.outsideLock)
	}
}
