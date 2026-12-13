package fake

import (
	"context"
	"os"
	"sort"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/stackapprove"
)

// Simulation of operator stacks (ADR-0030, phase 1a): keys, the approval list and a deploy that creates one simulated instance per
// service of stack.services. The fake reads no compose file and builds nothing; it applies the same authorization and the same
// addressing (composeService) as the real backend.

// fakeStack is the stack part of a simulated service.
type fakeStack struct {
	ID       string            `json:"id"`
	Commit   string            `json:"commit"`
	Services []string          `json:"services"` // sorted
	Desired  map[string]string `json:"desired"`  // compose service -> running | stopped
}

func (b *Backend) stackKeys() stackapprove.KeyStore {
	ks := b.StackKeys
	if ks.Dir == "" {
		ks.Dir = b.dir + "/stacks"
		ks.UID = os.Geteuid()
	}
	return ks
}

func (b *Backend) stackList() *stackapprove.List {
	if b.StackApproved == nil {
		return &stackapprove.List{State: stackapprove.StateMissing}
	}
	return b.StackApproved()
}

// StackKeyCreate makes (or returns) the deploy key of a stack.
func (b *Backend) StackKeyCreate(_ context.Context, a ops.StackKeyArgs) (ops.StackKeyResult, error) {
	return b.stackKeys().Create(a.StackID)
}

// StackKeyRotate prepares a new key; the promotion needs the probe fetch of phase 1b (none in the simulation).
func (b *Backend) StackKeyRotate(ctx context.Context, a ops.StackKeyArgs) (ops.StackKeyResult, error) {
	return b.stackKeys().Rotate(ctx, a.StackID)
}

// StackKeyDelete removes the key.
func (b *Backend) StackKeyDelete(_ context.Context, a ops.StackKeyArgs) (ops.Empty, error) {
	return ops.Empty{}, b.stackKeys().Delete(a.StackID)
}

// StackApprovals answers stack.approvals.list.
func (b *Backend) StackApprovals(_ context.Context, _ ops.NoArgs) (ops.StackApprovalsResult, error) {
	return b.stackList().Result(), nil
}

// stackDeployChecks is the authorization of a stack deploy (the list entry, the repository, the key, the ref rule). Without a
// configured list the check is off in the simulation, like Approved for images.
func (b *Backend) stackDeployChecks(a ops.DeployArgs) error {
	if b.StackApproved == nil {
		return nil
	}
	ks := b.stackKeys()
	fp := ""
	if _, f, err := stackapprove.ReadKeyFingerprint(ks.Dir, a.Stack.ID, ks.UID); err == nil {
		fp = f
	} else if b.stackList().Lookup(a.Stack.ID) != nil {
		return err
	}
	_, err := b.stackList().Authorize(a.Stack.ID, a.Source.Git, fp, a.Stack.Ref)
	return err
}

// deployStackFake replaces the stack of a service (all services start, healthy unless FailHealth says otherwise).
func (b *Backend) deployStackFake(a ops.DeployArgs, old *service) (ops.DeployResult, error) {
	now := b.now().UTC()
	names := make([]string, 0, len(a.Stack.Services))
	for n := range a.Stack.Services {
		names = append(names, n)
	}
	sort.Strings(names)
	rev := now.Format("20060102t150405") + "-fake"
	s := &service{Kind: "app", Label: a.Label, Runtime: "compose", Revision: rev, Desired: "running", StartedAt: now.Format(time.RFC3339Nano),
		Stack: &fakeStack{ID: a.Stack.ID, Commit: a.Stack.Commit, Services: names, Desired: map[string]string{}}}
	for _, n := range names {
		s.Stack.Desired[n] = "running"
	}
	if old != nil {
		s.Logs, s.Restarts = old.Logs, old.Restarts+1
	}
	for _, n := range names {
		s.logf(now, "stdout", "[%s] started (commit %s)", n, a.Stack.Commit[:12])
	}
	b.put(a.Cell, a.Service, s)
	var res []ops.StackServiceResult
	for _, n := range names {
		res = append(res, ops.StackServiceResult{Name: n, Instance: "s-fake-" + n, Healthy: true})
	}
	ts := now.Format(time.RFC3339)
	return ops.DeployResult{Revision: rev, StartedAt: ts, FinishedAt: ts, Outcome: "switched", Verified: true, ObservedFor: 60, Services: res}, b.save()
}

// stackLifecycle is start, stop and restart of a stack or of one of its compose services (the caller holds the lock).
func (b *Backend) stackLifecycle(a ops.ServiceRef, s *service, action string, env *ops.Env) (ops.WorkloadStatus, error) {
	names, err := s.stackTargets(a.ComposeService)
	if err != nil {
		return ops.WorkloadStatus{}, err
	}
	if env != nil {
		if env.Flat != nil {
			return ops.WorkloadStatus{}, ops.Errorf(ops.CodeArgsInvalid, "a stack needs env per compose service")
		}
		for n := range env.Nested {
			if _, err := s.stackTargets(n); err != nil {
				return ops.WorkloadStatus{}, ops.Errorf(ops.CodeArgsInvalid, "env names the compose service %q, which is not in the stack", n)
			}
			if a.ComposeService != "" && n != a.ComposeService {
				return ops.WorkloadStatus{}, ops.Errorf(ops.CodeArgsInvalid, "env names a compose service other than composeService")
			}
		}
	}
	now := b.now().UTC()
	for _, n := range names {
		switch action {
		case "start":
			s.Stack.Desired[n] = "running"
			s.logf(now, "stdout", "[%s] started", n)
		case "stop":
			s.Stack.Desired[n] = "stopped"
			s.logf(now, "stdout", "[%s] stopped", n)
		case "restart":
			s.Stack.Desired[n] = "running"
			s.Restarts++
			s.logf(now, "stdout", "[%s] restarted", n) // never environment values
		}
	}
	if action != "stop" {
		s.Desired, s.StartedAt = "running", now.Format(time.RFC3339Nano)
	}
	st, err := b.stackStatus(a.Cell, a.Service, s, a.ComposeService)
	if err != nil {
		return st, err
	}
	return st, b.save()
}

func (s *service) stackTargets(compose string) ([]string, error) {
	if compose == "" {
		return s.Stack.Services, nil
	}
	for _, n := range s.Stack.Services {
		if n == compose {
			return []string{n}, nil
		}
	}
	return nil, ops.Errorf(ops.CodeServiceNotFound, "compose service '%s' not found in stack", compose)
}

// stackStatus aggregates the services; with composeService only that one.
func (b *Backend) stackStatus(cell, name string, s *service, compose string) (ops.WorkloadStatus, error) {
	names, err := s.stackTargets(compose)
	if err != nil {
		return ops.WorkloadStatus{}, err
	}
	st := b.status(cell, name, s)
	running := 0
	var list []ops.StackServiceState
	for _, n := range names {
		state, health := "stopped", "unknown"
		if s.Stack.Desired[n] == "running" && b.st.Cells[cell].State == "running" {
			state, health = "running", "healthy"
			running++
		}
		list = append(list, ops.StackServiceState{Name: n, Instance: "s-fake-" + n, State: state, Health: health})
	}
	switch {
	case running == len(names) && running > 0:
		st.State, st.Health = "running", "healthy"
	case running > 0:
		st.State, st.Health = "starting", "unknown"
	default:
		st.State, st.Health = "stopped", "unknown"
	}
	if compose == "" {
		st.Services = list
	}
	return st, nil
}

// StackInspect simulates stack.inspect: the same authorization as a deploy, then a fixed plausible result (the fake reads no
// repository). A ref that is a commit answers with that commit.
func (b *Backend) StackInspect(_ context.Context, a ops.StackInspectArgs) (ops.StackInspectResult, error) {
	if err := a.Validate(); err != nil {
		return ops.StackInspectResult{}, err
	}
	if b.StackApproved != nil {
		ks := b.stackKeys()
		fp := ""
		if _, f, err := stackapprove.ReadKeyFingerprint(ks.Dir, a.StackID, ks.UID); err == nil {
			fp = f
		} else if b.stackList().Lookup(a.StackID) != nil {
			return ops.StackInspectResult{}, err
		}
		if _, err := b.stackList().Authorize(a.StackID, a.Repo, fp, a.Ref); err != nil {
			return ops.StackInspectResult{}, err
		}
	}
	commit := strings.Repeat("0", 40)
	if len(a.Ref) == 40 {
		commit = a.Ref
	}
	return ops.StackInspectResult{Commit: commit, ComposeSHA256: strings.Repeat("0", 64), Violations: []ops.Violation{},
		Images: []ops.StackInspectImage{}, Builds: []ops.StackInspectBuild{}, Warnings: []string{}}, nil
}
