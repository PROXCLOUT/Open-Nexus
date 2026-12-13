package ops

import (
	"bytes"
	"encoding/json"
	"io"
	"sort"
	"strings"
)

// Spec describes how one operation's arguments are decoded and what the
// pipeline must do with them. There is no op without a Spec (N4): decoding
// is strict (unknown fields and trailing data are op.invalid), every field
// is validated against a fixed pattern.
type Spec struct {
	// Decode strictly decodes and validates raw args into the op's type.
	Decode func(raw []byte) (any, *Error)
	// Target is the approval target ("second signature") of the op; nil if
	// the op does not need an approval.
	Target func(args any) string
	// Destructive reports whether the call counts towards the rate limit.
	Destructive func(args any) bool
	// Resource names the resource of the audit event.
	Resource func(args any) (typ, id string)
	// Async ops (builds) run without holding the global operation lock.
	Async bool
	// Protect names the cell whose data the call is about to destroy ("" =
	// nothing to protect). nexusd then takes a protected snapshot itself
	// BEFORE the op runs; if that fails the op does not run (ADR-0017 no. 2).
	Protect func(args any) (cell string)
}

// Specs holds every operation, keyed by op name.
var Specs = map[string]Spec{}

// OpNames returns all op names, sorted.
func OpNames() []string {
	out := make([]string, 0, len(Specs))
	for n := range Specs {
		out = append(out, n)
	}
	sort.Strings(out)
	return out
}

// DecodeStrict decodes exactly one JSON value, rejecting unknown fields and
// trailing data.
func DecodeStrict(raw []byte, v any) *Error {
	dec := json.NewDecoder(bytes.NewReader(raw))
	dec.DisallowUnknownFields()
	if err := dec.Decode(v); err != nil {
		if strings.HasPrefix(err.Error(), "json: unknown field") {
			return Errorf(CodeOpInvalid, "%v", err)
		}
		return Errorf(CodeArgsInvalid, "malformed args: %v", err)
	}
	if _, err := dec.Token(); err != io.EOF {
		return Errorf(CodeOpInvalid, "trailing data after JSON value")
	}
	return nil
}

type validator interface{ Validate() error }

func def[A validator](name string, s Spec) {
	s.Decode = func(raw []byte) (any, *Error) {
		var a A
		if len(raw) == 0 || string(raw) == "null" {
			raw = []byte("{}")
		}
		if e := DecodeStrict(raw, &a); e != nil {
			return nil, e
		}
		if err := a.Validate(); err != nil {
			if oe, ok := err.(*Error); ok {
				return nil, oe
			}
			return nil, Errorf(CodeArgsInvalid, "%v", err)
		}
		return a, nil
	}
	Specs[name] = s
}

// readOnly lists the operations that change nothing. Every other operation
// (also a future one: the default is "changes something") is refused while
// the event log cannot be written (B-20, fail closed).
var readOnly = map[string]bool{
	"host.info": true, "host.health": true, "node.info": true, "node.baseline": true, "cell.list": true, "route.list": true,
	"snapshot.list": true, "snapshot.diff": true, "cell.compare": true, "compose.check": true, "workload.logs": true,
	"workload.status": true, "platform.cell.status": true, "ingress.tunnel.status": true, "files.list": true,
	"files.stat": true, "ai.runtime.status": true, "ai.model.list": true, "files.read": true, "metrics.sample": true,
	"ips.decisions.list": true, "malware.scan.status": true, "malware.scan.report": true, "wp.inventory": true,
	"node.admitted.list": true, "image.resolve": true, "image.approvals.list": true, "stack.approvals.list": true, "backup.restic.check": true, "backup.restic.status": true, "backup.restic.snapshots": true, "backup.restic.ls": true,
}

// ReadOnly reports whether the op changes nothing on the node.
func ReadOnly(op string) bool { return readOnly[op] }

func cellRes(name func(any) string) func(any) (string, string) {
	return func(a any) (string, string) { return "cell", name(a) }
}

func resNode(any) (string, string) { return "node", "" }

func init() {
	cellOf := func(a any) string { return a.(CellRef).Name }
	svcRes := func(a any) (string, string) { return "service", a.(ServiceRef).Service }

	def[NoArgs]("host.info", Spec{Resource: resNode})
	def[NoArgs]("host.health", Spec{Resource: resNode})
	def[NoArgs]("node.baseline", Spec{Resource: resNode})
	def[NoArgs]("node.info", Spec{Resource: resNode})
	def[NoArgs]("node.activate", Spec{Resource: resNode})
	def[MetricsSampleArgs]("metrics.sample", Spec{Resource: resNode})
	def[NodeIsolateArgs]("node.isolate", Spec{Resource: resNode})
	def[NoArgs]("node.release", Spec{Resource: resNode})
	def[NoArgs]("node.decommission", Spec{
		Resource:    resNode,
		Target:      func(any) string { return "node" },
		Destructive: func(any) bool { return true },
	})
	def[HostKeysRotateArgs]("host.keys.rotate", Spec{
		Resource:    resNode,
		Target:      func(a any) string { return a.(HostKeysRotateArgs).RotateTarget() },
		Destructive: func(any) bool { return true },
	})
	// a download can take minutes: no global lock (the backend serialises updates itself)
	def[UpdateArgs]("system.update.apply", Spec{Resource: resNode, Async: true})

	def[CellCreateArgs]("cell.create", Spec{Resource: cellRes(func(a any) string { return a.(CellCreateArgs).Name })})
	def[CellCloneArgs]("cell.clone", Spec{Resource: cellRes(func(a any) string { return a.(CellCloneArgs).Name })})
	def[CellUpdateLimitsArgs]("cell.update_limits", Spec{Resource: cellRes(func(a any) string { return a.(CellUpdateLimitsArgs).Name })})
	def[CellRef]("cell.delete", Spec{Resource: cellRes(cellOf), Destructive: func(any) bool { return true }})
	def[CellRef]("cell.undelete", Spec{Resource: cellRes(cellOf)})
	def[CellRef]("cell.purge", Spec{
		Resource:    cellRes(cellOf),
		Target:      func(a any) string { return a.(CellRef).Name },
		Destructive: func(any) bool { return true },
	})
	// admin choice "Endgueltig loeschen": the same removal without waiting for purgeAfter; own operation, so the approver signs this very intent
	def[CellRef]("cell.purge_now", Spec{
		Resource:    cellRes(cellOf),
		Target:      func(a any) string { return a.(CellRef).Name },
		Destructive: func(any) bool { return true },
	})
	def[CellRef]("cell.start", Spec{Resource: cellRes(cellOf)})
	def[CellRef]("cell.stop", Spec{Resource: cellRes(cellOf)})
	def[NoArgs]("cell.list", Spec{Resource: resNode})
	def[CellEgressSetArgs]("cell.egress.set", Spec{Resource: cellRes(func(a any) string { return a.(CellEgressSetArgs).Name })})
	def[CellQuarantineArgs]("cell.quarantine", Spec{Resource: cellRes(func(a any) string { return a.(CellQuarantineArgs).Name })})
	def[CellCompareArgs]("cell.compare", Spec{Resource: cellRes(func(a any) string { return a.(CellCompareArgs).Name })})
	def[CellReleaseArgs]("cell.release", Spec{Resource: cellRes(func(a any) string { return a.(CellReleaseArgs).Name })})
	def[ExportArgs]("cell.export", Spec{Resource: cellRes(func(a any) string { return a.(ExportArgs).Name })})
	def[ImportArgs]("cell.import", Spec{Resource: cellRes(func(a any) string { return a.(ImportArgs).Name })})
	def[ImportPrepareArgs]("cell.import.prepare", Spec{Resource: resNode})

	def[RouteSetArgs]("route.set", Spec{Resource: func(a any) (string, string) { return "route", a.(RouteSetArgs).Host }})
	def[RouteDeleteArgs]("route.delete", Spec{Resource: func(a any) (string, string) { return "route", a.(RouteDeleteArgs).Host }})
	def[NoArgs]("route.list", Spec{Resource: resNode})

	def[SnapshotCreateArgs]("snapshot.create", Spec{Resource: cellRes(func(a any) string { return a.(SnapshotCreateArgs).Cell })})
	def[SnapshotListArgs]("snapshot.list", Spec{Resource: cellRes(func(a any) string { return a.(SnapshotListArgs).Cell })})
	snapRes := func(a any) (string, string) { return "snapshot", a.(SnapshotRef).ID }
	def[SnapshotRef]("snapshot.diff", Spec{Resource: snapRes})
	def[SnapshotRef]("snapshot.restore", Spec{Resource: snapRes})
	def[SnapshotRef]("snapshot.delete", Spec{
		Resource:    snapRes,
		Target:      func(a any) string { return a.(SnapshotRef).Cell + "/" + a.(SnapshotRef).ID },
		Destructive: func(any) bool { return true },
	})

	def[BuildRunArgs]("build.run", Spec{
		Async:    true,
		Resource: func(a any) (string, string) { return "build", a.(BuildRunArgs).BuildID },
	})
	def[ComposeCheckArgs]("compose.check", Spec{Resource: resNode})

	def[ImageResolveArgs]("image.resolve", Spec{Resource: func(a any) (string, string) { return "image", a.(ImageResolveArgs).Name }})
	def[NoArgs]("image.approvals.list", Spec{Resource: resNode})
	// operator compose stacks (ADR-0030): the deploy key of a stack and the node's own list of approved stacks (read only: there is
	// no operation that writes the list, only the console command does)
	stackRes := func(a any) (string, string) { return "stack", a.(StackKeyArgs).StackID }
	def[StackKeyArgs]("stack.key.create", Spec{Resource: stackRes})
	def[StackKeyArgs]("stack.key.rotate", Spec{Resource: stackRes})
	def[StackKeyArgs]("stack.key.delete", Spec{Resource: stackRes, Destructive: func(any) bool { return true }})
	def[NoArgs]("stack.approvals.list", Spec{Resource: resNode})
	// deploy keys of private git repositories of customer services (ADR-0031): one key per service, fetch outside the cell
	gitRes := func(a any) (string, string) {
		switch v := a.(type) {
		case GitKeyArgs:
			return "service", v.Service
		case GitCheckArgs:
			return "service", v.Service
		}
		return "service", ""
	}
	def[GitKeyArgs]("git.key.create", Spec{Resource: gitRes})
	def[GitKeyArgs]("git.key.rotate", Spec{Resource: gitRes})
	def[GitKeyArgs]("git.key.delete", Spec{Resource: gitRes, Destructive: func(any) bool { return true }})
	def[GitCheckArgs]("git.check", Spec{Resource: gitRes})
	// stack.inspect creates and destroys a throw-away build instance: it changes nothing that stays, but it is not read-only for the
	// event log (fail closed like every other operation that touches the node)
	def[StackInspectArgs]("stack.inspect", Spec{Resource: func(a any) (string, string) { return "stack", a.(StackInspectArgs).StackID }})
	def[DeployArgs]("workload.deploy", Spec{Resource: func(a any) (string, string) { return "service", a.(DeployArgs).Service }})
	def[LogsArgs]("workload.logs", Spec{Resource: func(a any) (string, string) { return "service", a.(LogsArgs).Service }})
	def[ServiceRef]("workload.start", Spec{Resource: svcRes})
	def[ServiceRef]("workload.stop", Spec{Resource: svcRes})
	def[RestartArgs]("workload.restart", Spec{Resource: func(a any) (string, string) { return "service", a.(RestartArgs).Service }})
	def[ServiceRef]("workload.status", Spec{Resource: svcRes})
	def[WorkloadDeleteArgs]("workload.delete", Spec{
		Resource:    func(a any) (string, string) { return "service", a.(WorkloadDeleteArgs).Service },
		Destructive: func(a any) bool { return a.(WorkloadDeleteArgs).PurgeData },
		Protect: func(a any) string {
			if d := a.(WorkloadDeleteArgs); d.PurgeData {
				return d.Cell
			}
			return ""
		},
	})
	def[DatabaseCreateArgs]("database.create", Spec{Resource: func(a any) (string, string) { return "service", a.(DatabaseCreateArgs).Service }})
	def[ServiceRef]("database.delete", Spec{Resource: svcRes, Destructive: func(any) bool { return true }, Protect: func(a any) string { return a.(ServiceRef).Cell }})
	def[ServiceRef]("database.rotate_password", Spec{Resource: svcRes})
	for _, n := range []string{"database.delete", "database.rotate_password"} { // composeService belongs to workload.* only
		spec := Specs[n]
		inner := spec.Decode
		spec.Decode = func(raw []byte) (any, *Error) {
			v, e := inner(raw)
			if e == nil && v.(ServiceRef).ComposeService != "" {
				return nil, Errorf(CodeArgsInvalid, "composeService is only for workload operations")
			}
			return v, e
		}
		Specs[n] = spec
	}

	// ADR-0018: runs an operator-authored store script inside the cell (fixed argv, project user). Async: up to 30 minutes.
	def[StoreScriptRunArgs]("store.script.run", Spec{
		Async:    true,
		Resource: func(a any) (string, string) { return "cell", a.(StoreScriptRunArgs).Cell },
		Protect: func(a any) string { // ADR-0017: a protected snapshot before uninstall
			if r := a.(StoreScriptRunArgs); r.Phase == "uninstall" {
				return r.Cell
			}
			return ""
		},
	})
}
