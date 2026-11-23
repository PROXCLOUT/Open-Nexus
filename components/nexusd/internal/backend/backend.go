// Package backend defines what nexusd needs from a host implementation.
package backend

import (
	"context"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Backend implements every operation. Implementations return *ops.Error for
// expected failures (not found, exists); any other error becomes backend.error.
type Backend interface {
	HostInfo(context.Context, ops.NoArgs) (ops.HostInfo, error)
	HostHealth(context.Context, ops.NoArgs) (ops.HostHealth, error)
	CellCreate(context.Context, ops.CellCreateArgs) (ops.Cell, error)
	CellDelete(context.Context, ops.CellRef) (ops.Empty, error)
	CellStart(context.Context, ops.CellRef) (ops.Cell, error)
	CellStop(context.Context, ops.CellRef) (ops.Cell, error)
	CellList(context.Context, ops.NoArgs) (ops.CellList, error)
	RouteSet(context.Context, ops.RouteSetArgs) (ops.Route, error)
	RouteDelete(context.Context, ops.RouteDeleteArgs) (ops.Empty, error)
	RouteList(context.Context, ops.NoArgs) (ops.RouteList, error)
	SnapshotCreate(context.Context, ops.SnapshotCreateArgs) (ops.Snapshot, error)
	SnapshotList(context.Context, ops.SnapshotListArgs) (ops.SnapshotList, error)
	SnapshotRestore(context.Context, ops.SnapshotRef) (ops.Empty, error)
	SnapshotDelete(context.Context, ops.SnapshotRef) (ops.Empty, error)
	CellExport(context.Context, ops.ExportArgs) (ops.ExportResult, error)
	CellImport(context.Context, ops.ImportArgs) (ops.Cell, error)
	// OpenExport serves GET /v1/exports/{id}; the transfer token replaces the signature.
	OpenExport(id, token string) ([]byte, error)
	WorkloadDeploy(context.Context, ops.DeployArgs) (ops.DeployResult, error)
	WorkloadLogs(context.Context, ops.LogsArgs) (ops.LogsResult, error)
	WorkloadStart(context.Context, ops.ServiceRef) (ops.WorkloadStatus, error)
	WorkloadStop(context.Context, ops.ServiceRef) (ops.WorkloadStatus, error)
	WorkloadRestart(context.Context, ops.ServiceRef) (ops.WorkloadStatus, error)
	WorkloadStatus(context.Context, ops.ServiceRef) (ops.WorkloadStatus, error)
	WorkloadDelete(context.Context, ops.WorkloadDeleteArgs) (ops.Empty, error)
	DatabaseCreate(context.Context, ops.DatabaseCreateArgs) (ops.DatabaseCreateResult, error)
	DatabaseDelete(context.Context, ops.ServiceRef) (ops.Empty, error)
	DatabaseRotatePassword(context.Context, ops.ServiceRef) (ops.RotateResult, error)
	NodeInfo(context.Context, ops.NoArgs) (ops.NodeInfo, error)
	SystemUpdateApply(context.Context, ops.UpdateArgs) (ops.UpdateResult, error)
}
