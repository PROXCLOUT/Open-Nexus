package main

import (
	"context"
	"log/slog"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/backend/incus"
)

// The background passes over container services (BC-22, BC-24). A service never carries boot.autostart=true: Incus does not start it
// after a host reboot, nexusd does, after the same checks as for any start (drift, approval, kernel capabilities). Every pass runs
// under the lock of the operations, so it never meets a deploy or an update that is half done.
const (
	serviceRetry     = 15 * time.Second
	servicePeriod    = 5 * time.Minute
	serviceBootTries = 40 // about ten minutes: until Incus answers and the cells are up
)

type serviceChecker interface {
	ReconcileServices(ctx context.Context) (incus.ServiceReport, error)
	ReconcileApprovals(ctx context.Context) ([]string, error)
	StartServices(ctx context.Context) (started, pending []string, err error)
	ReconcileRoutes(ctx context.Context) error
}

// reconcilePass is the periodic check: drift, orphans, approval (a revoked image stops its service within one period) and the
// edge routes of the services (an edge that came back later, a failed re-point of a rollback).
func reconcilePass(ctx context.Context, c serviceChecker, locked func(func())) {
	locked(func() {
		if rep, err := c.ReconcileServices(ctx); err != nil {
			slog.Warn("checking the container services failed", "err", err)
		} else if len(rep.Orphans)+len(rep.Drifted)+len(rep.Unapproved) > 0 {
			slog.Warn("container service instances were stopped", "orphans", rep.Orphans, "drifted", rep.Drifted, "unapproved", rep.Unapproved)
		}
		if stopped, err := c.ReconcileApprovals(ctx); err != nil {
			slog.Warn("checking the approved images of running services failed", "err", err)
		} else if len(stopped) > 0 {
			slog.Warn("container service instances were stopped: image no longer approved", "instances", stopped)
		}
		if err := c.ReconcileRoutes(ctx); err != nil {
			slog.Warn("reconciling the routes of the container services failed", "err", err)
		}
	})
}

// bootPass checks, then starts: it is done when the check ran without error and no service waits for its cell.
func bootPass(ctx context.Context, c serviceChecker, locked func(func())) (done bool) {
	locked(func() {
		if _, err := c.ReconcileServices(ctx); err != nil {
			slog.Warn("checking the container services failed; trying again", "err", err)
			return
		}
		started, pending, err := c.StartServices(ctx)
		if len(started) > 0 {
			slog.Info("container services started after the checks", "instances", started)
		}
		if err != nil {
			slog.Warn("starting the container services failed; trying again", "err", err)
			return
		}
		if len(pending) > 0 {
			slog.Info("container services wait for their cell", "instances", pending)
			return
		}
		done = true
	})
	return done
}

func runServiceLoops(ctx context.Context, c serviceChecker, locked func(func()), retry, period time.Duration, bootTries int) {
	for i := 0; i < bootTries && ctx.Err() == nil; i++ {
		if bootPass(ctx, c, locked) {
			break
		}
		select {
		case <-ctx.Done():
			return
		case <-time.After(retry):
		}
	}
	t := time.NewTicker(period)
	defer t.Stop()
	for {
		select {
		case <-ctx.Done():
			return
		case <-t.C:
			reconcilePass(ctx, c, locked)
		}
	}
}
