// Package backend defines what nexusd needs from a host implementation.
package backend

import (
	"context"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Backend implements every operation. Implementations return *ops.Error for
// expected failures (not found, exists); any other error becomes backend.error.
//
// compose.check, host.keys.rotate and node.decommission are not backend
// operations: the api layer handles them (pure check / trusted key store).
// Approvals and the destructive rate limit are enforced by the api layer
// before the backend is called.
type Backend interface {
	HostInfo(context.Context, ops.NoArgs) (ops.HostInfo, error)
	HostHealth(context.Context, ops.NoArgs) (ops.HostHealth, error)
	CellCreate(context.Context, ops.CellCreateArgs) (ops.Cell, error)
	CellClone(context.Context, ops.CellCloneArgs) (ops.Cell, error)
	CellUpdateLimits(context.Context, ops.CellUpdateLimitsArgs) (ops.CellLimitsResult, error)
	// CellDelete only marks the cell (pending_deletion); CellPurge removes it
	// after the grace period.
	CellDelete(context.Context, ops.CellRef) (ops.CellDeleteResult, error)
	CellUndelete(context.Context, ops.CellRef) (ops.Cell, error)
	CellPurge(context.Context, ops.CellRef) (ops.Empty, error)
	CellStart(context.Context, ops.CellRef) (ops.Cell, error)
	CellStop(context.Context, ops.CellRef) (ops.Cell, error)
	CellList(context.Context, ops.NoArgs) (ops.CellList, error)
	CellEgressSet(context.Context, ops.CellEgressSetArgs) (ops.EgressResult, error)
	CellQuarantine(context.Context, ops.CellQuarantineArgs) (ops.QuarantineResult, error)
	CellCompare(context.Context, ops.CellCompareArgs) (ops.CompareResult, error)
	CellRelease(context.Context, ops.CellReleaseArgs) (ops.ReleaseResult, error)
	RouteSet(context.Context, ops.RouteSetArgs) (ops.Route, error)
	RouteDelete(context.Context, ops.RouteDeleteArgs) (ops.Empty, error)
	RouteList(context.Context, ops.NoArgs) (ops.RouteList, error)
	SnapshotCreate(context.Context, ops.SnapshotCreateArgs) (ops.Snapshot, error)
	SnapshotList(context.Context, ops.SnapshotListArgs) (ops.SnapshotList, error)
	SnapshotDiff(context.Context, ops.SnapshotRef) (ops.SnapshotDiffResult, error)
	SnapshotRestore(context.Context, ops.SnapshotRef) (ops.RestoreResult, error)
	SnapshotDelete(context.Context, ops.SnapshotRef) (ops.Empty, error)
	// SnapshotProtect takes the protected snapshot nexusd itself needs before
	// data is destroyed; SnapshotExpire removes protected snapshots past their
	// expiry (the only deletion that needs no second signature) and returns them.
	SnapshotProtect(context.Context, ops.ProtectArgs) (ops.Snapshot, error)
	SnapshotExpire(context.Context, time.Time) ([]ops.Snapshot, error)
	CellExport(context.Context, ops.ExportArgs) (ops.ExportResult, error)
	CellImport(context.Context, ops.ImportArgs) (ops.Cell, error)
	// OpenExport serves GET /v1/exports/{id}; the transfer token replaces the signature.
	OpenExport(id, token string) ([]byte, error)
	BuildRun(context.Context, ops.BuildRunArgs) (ops.BuildResult, error)
	WorkloadDeploy(context.Context, ops.DeployArgs) (ops.DeployResult, error)
	// WorkloadUploadPrepare issues the stream ticket for an archive of an uploaded Node.js app (staging directory of the service in
	// its cell); WorkloadUploadInspect reads that archive (nothing is unpacked): safety checks, detected start command, hints.
	WorkloadUploadPrepare(context.Context, ops.UploadPrepareArgs) (ops.TicketResult, error)
	WorkloadUploadInspect(context.Context, ops.UploadInspectArgs) (ops.UploadInspectResult, error)
	// ImageResolve reads the metadata of a container image (ADR-0028); nothing is pulled or started.
	ImageResolve(context.Context, ops.ImageResolveArgs) (ops.ImageResolveResult, error)
	// ImageApprovals reads the node's own list of approved images (BC-04). READ-ONLY: there is no write method and no op to approve.
	ImageApprovals(context.Context, ops.NoArgs) (ops.ImageApprovalsResult, error)
	// StackKeyCreate, StackKeyRotate and StackKeyDelete manage the deploy key of an operator stack (ADR-0030 2.1); only the public
	// half ever leaves the node.
	StackKeyCreate(context.Context, ops.StackKeyArgs) (ops.StackKeyResult, error)
	StackKeyRotate(context.Context, ops.StackKeyArgs) (ops.StackKeyResult, error)
	StackKeyDelete(context.Context, ops.StackKeyArgs) (ops.Empty, error)
	// GitKeyCreate, GitKeyRotate and GitKeyDelete manage the deploy key of ONE customer service for private repositories (ADR-0031);
	// GitCheck reads the ref with that key in a throw-away instance (nothing stays). Only the public half of a key leaves the node.
	GitKeyCreate(context.Context, ops.GitKeyArgs) (ops.GitKeyResult, error)
	GitKeyRotate(context.Context, ops.GitKeyArgs) (ops.GitKeyResult, error)
	GitKeyDelete(context.Context, ops.GitKeyArgs) (ops.Empty, error)
	GitCheck(context.Context, ops.GitCheckArgs) (ops.GitCheckResult, error)
	// StackApprovals reads the node's own list of approved stacks. READ-ONLY: only the console command writes it.
	StackApprovals(context.Context, ops.NoArgs) (ops.StackApprovalsResult, error)
	// StackInspect fetches a ref in a throw-away build instance and checks the compose file there (ADR-0030); it changes nothing that stays.
	StackInspect(context.Context, ops.StackInspectArgs) (ops.StackInspectResult, error)
	WorkloadLogs(context.Context, ops.LogsArgs) (ops.LogsResult, error)
	WorkloadStart(context.Context, ops.ServiceRef) (ops.WorkloadStatus, error)
	WorkloadStop(context.Context, ops.ServiceRef) (ops.WorkloadStatus, error)
	WorkloadRestart(context.Context, ops.RestartArgs) (ops.WorkloadStatus, error)
	WorkloadStatus(context.Context, ops.ServiceRef) (ops.WorkloadStatus, error)
	WorkloadDelete(context.Context, ops.WorkloadDeleteArgs) (ops.Empty, error)
	DatabaseCreate(context.Context, ops.DatabaseCreateArgs) (ops.DatabaseCreateResult, error)
	DatabaseDelete(context.Context, ops.ServiceRef) (ops.Empty, error)
	DatabaseRotatePassword(context.Context, ops.ServiceRef) (ops.RotateResult, error)
	StoreScriptRun(context.Context, ops.StoreScriptRunArgs) (ops.StoreScriptResult, error)
	StoreScriptStart(context.Context, ops.StoreScriptStartArgs) (ops.StoreScriptStartResult, error)
	StoreScriptStatus(context.Context, ops.StoreScriptStatusArgs) (ops.StoreScriptStatusResult, error)
	StoreScriptCancel(context.Context, ops.StoreScriptRunRef) (ops.StoreScriptCancelResult, error)
	NodeInfo(context.Context, ops.NoArgs) (ops.NodeInfo, error)
	MetricsSample(context.Context, ops.MetricsSampleArgs) (ops.MetricsSampleResult, error)
	NodeBaseline(context.Context, ops.NoArgs) (ops.BaselineResult, error)
	NodeIsolate(context.Context, ops.NodeIsolateArgs) (ops.IsolateResult, error)
	NodeRelease(context.Context, ops.NoArgs) (ops.NodeReleaseResult, error)
	SystemUpdateApply(context.Context, ops.UpdateArgs) (ops.UpdateResult, error)

	// Real hosting (platform cells, tunnel ingress, file manager). Backends
	// that do not support them embed Unsupported.
	PlatformCellEnsure(context.Context, ops.PlatformCellEnsureArgs) (ops.PlatformCell, error)
	PlatformCellStatus(context.Context, ops.PlatformCellStatusArgs) (ops.PlatformCellStatusResult, error)
	IngressTunnelSet(context.Context, ops.IngressTunnelSetArgs) (ops.TunnelStatus, error)
	IngressTunnelStatus(context.Context, ops.NoArgs) (ops.TunnelStatusResult, error)
	FilesList(context.Context, ops.FilesListArgs) (ops.FilesListResult, error)
	FilesStat(context.Context, ops.FilesPathArgs) (ops.FilesStatResult, error)
	FilesRead(context.Context, ops.FilesReadArgs) (ops.FilesReadResult, error)
	FilesWrite(context.Context, ops.FilesWriteArgs) (ops.FilesWriteResult, error)
	FilesMkdir(context.Context, ops.FilesMkdirArgs) (ops.Empty, error)
	FilesDelete(context.Context, ops.FilesDeleteArgs) (ops.FilesDeletedResult, error)
	FilesMove(context.Context, ops.FilesMoveArgs) (ops.FilesMovedResult, error)
	FilesCopy(context.Context, ops.FilesCopyArgs) (ops.FilesCopiedResult, error)
	FilesChmod(context.Context, ops.FilesChmodArgs) (ops.FilesChangedResult, error)
	FilesExtract(context.Context, ops.FilesExtractArgs) (ops.FilesExtractedResult, error)
	FilesCompress(context.Context, ops.FilesCompressArgs) (ops.FilesCompressedResult, error)
	CronSet(context.Context, ops.CronSetArgs) (ops.CronSetResult, error)
	CronRun(context.Context, ops.CronRunArgs) (ops.CronRunResult, error)
	DbAdminStart(context.Context, ops.DbAdminStartArgs) (ops.DbAdminStartResult, error)
	DbAdminStop(context.Context, ops.ServiceRef) (ops.Empty, error)
	WafConfigSet(context.Context, ops.WafConfigSetArgs) (ops.WafConfigSetResult, error)
	IpsConfigSet(context.Context, ops.IpsConfigSetArgs) (ops.IpsConfigSetResult, error)
	IpsDecisionsList(context.Context, ops.IpsDecisionsListArgs) (ops.IpsDecisionsListResult, error)
	IpsBan(context.Context, ops.IpsBanArgs) (ops.IpsBanResult, error)
	IpsUnban(context.Context, ops.IpsUnbanArgs) (ops.Empty, error)
	MalwareScanStart(context.Context, ops.MalwareScanStartArgs) (ops.MalwareScanStartResult, error)
	MalwareScanStatus(context.Context, ops.MalwareScanRef) (ops.MalwareScanStatusResult, error)
	MalwareScanReport(context.Context, ops.MalwareScanReportArgs) (ops.MalwareScanReportResult, error)
	MalwareScanCancel(context.Context, ops.MalwareScanRef) (ops.MalwareScanCancelResult, error)
	MalwareSignaturesUpdate(context.Context, ops.MalwareSignaturesUpdateArgs) (ops.MalwareSignaturesUpdateResult, error)
	MalwareQuarantineMove(context.Context, ops.MalwareQuarantineMoveArgs) (ops.MalwareQuarantineMoveResult, error)
	MalwareQuarantineRestore(context.Context, ops.MalwareQuarantineRestoreArgs) (ops.MalwareQuarantineRestoreResult, error)
	MalwareQuarantineDelete(context.Context, ops.MalwareQuarantineRef) (ops.Empty, error)
	WpInventory(context.Context, ops.WpInventoryArgs) (ops.WpInventoryResult, error)
	WpUpdate(context.Context, ops.WpUpdateArgs) (ops.WpUpdateResult, error)
	WpMaintenance(context.Context, ops.WpMaintenanceArgs) (ops.WpMaintenanceResult, error)
	WpHardening(context.Context, ops.WpHardeningArgs) (ops.WpHardeningResults, error)
	WpResetPassword(context.Context, ops.WpResetPasswordArgs) (ops.WpResetPasswordResult, error)
	WpSearchReplace(context.Context, ops.WpSearchReplaceArgs) (ops.WpSearchReplaceResult, error)
	WpClone(context.Context, ops.WpCloneArgs) (ops.WpCloneResult, error)
	NodePortsSet(context.Context, ops.NodePortsSetArgs) (ops.NodePortsSetResult, error)
	PortSet(context.Context, ops.PortSetArgs) (ops.PortSetResult, error)
	PortDelete(context.Context, ops.PortDeleteArgs) (ops.Empty, error)
	PortList(context.Context, ops.PortListArgs) (ops.PortList, error)
	DatabaseAccessSet(context.Context, ops.DatabaseAccessSetArgs) (ops.DatabaseAccessSetResult, error)
	InventoryCollect(context.Context, ops.InventoryCollectArgs) (ops.InventoryCollectResult, error)

	// Backups to targets with restic (contracts/nexusd-ops.md, "restic").
	ResticInit(context.Context, ops.ResticInitArgs) (ops.ResticInitResult, error)
	ResticBackup(context.Context, ops.ResticBackupArgs) (ops.ResticBackupResult, error)
	ResticCheck(context.Context, ops.ResticCheckArgs) (ops.ResticCheckResult, error)
	ResticRestore(context.Context, ops.ResticRestoreArgs) (ops.ResticRestoreResult, error)
	ResticForget(context.Context, ops.ResticForgetArgs) (ops.ResticForgetResult, error)
	ResticStatus(context.Context, ops.ResticStatusArgs) (ops.ResticStatusResult, error)
	ResticSnapshots(context.Context, ops.ResticSnapshotsArgs) (ops.ResticSnapshotsResult, error)
	ResticLs(context.Context, ops.ResticLsArgs) (ops.ResticLsResult, error)
	ResticVerify(context.Context, ops.ResticVerifyArgs) (ops.ResticVerifyResult, error)
	BackupTargetTest(context.Context, ops.BackupTargetTestArgs) (ops.BackupTargetTestResult, error)
	// Local AI in p-ai (ADR-0026).
	AiRuntimeSet(context.Context, ops.AiRuntimeSetArgs) (ops.AiRuntimeStatus, error)
	AiRuntimeStatus(context.Context, ops.NoArgs) (ops.AiRuntimeStatus, error)
	AiModelPull(context.Context, ops.AiModelArgs) (ops.AiModelResult, error)
	AiModelDelete(context.Context, ops.AiModelArgs) (ops.AiModelResult, error)
	AiModelList(context.Context, ops.NoArgs) (ops.AiModelList, error)
	MailWebmailSet(context.Context, ops.MailWebmailSetArgs) (ops.MailWebmailSetResult, error)
	MailWebmailLoginSet(context.Context, ops.MailWebmailLoginSetArgs) (ops.Empty, error)
	// Mail (Postfix, Dovecot, Rspamd in p-mail, contracts/nexusd-ops.md, "Mail").
	MailDomainSet(context.Context, ops.MailDomainSetArgs) (ops.MailDomainSetResult, error)
	MailDomainDelete(context.Context, ops.MailDomainRef) (ops.MailDeletionResult, error)
	MailMailboxSet(context.Context, ops.MailMailboxSetArgs) (ops.MailMailboxResult, error)
	MailMailboxDelete(context.Context, ops.MailMailboxRef) (ops.MailDeletionResult, error)
	MailPurge(context.Context, ops.MailPurgeArgs) (ops.MailPurgeResult, error)
	MailAliasSet(context.Context, ops.MailAliasSetArgs) (ops.MailAliasResult, error)
	MailAliasDelete(context.Context, ops.MailAliasDeleteArgs) (ops.Empty, error)
	MailDKIMRotate(context.Context, ops.MailDKIMRotateArgs) (ops.MailDKIM, error)
	MailQueueStatus(context.Context, ops.NoArgs) (ops.MailQueueStatusResult, error)
	MailQueueList(context.Context, ops.MailQueueListArgs) (ops.MailQueueListResult, error)
	MailQueueAction(context.Context, ops.MailQueueActionArgs) (ops.MailQueueActionResult, error)
	MailQuarantineList(context.Context, ops.MailQuarantineListArgs) (ops.MailQuarantineListResult, error)
	MailQuarantineRelease(context.Context, ops.MailQuarantineRef) (ops.MailQuarantineReleaseResult, error)
	MailQuarantineDelete(context.Context, ops.MailQuarantineRef) (ops.Empty, error)
	MailSpamStats(context.Context, ops.MailSpamStatsArgs) (ops.MailSpamStatsResult, error)
	MailSelftest(context.Context, ops.MailHostnameArgs) (ops.MailSelftestResult, error)
	MailCertSync(context.Context, ops.MailHostnameArgs) (ops.MailCertSyncResult, error)
	MailReplicationSet(context.Context, ops.MailReplicationSetArgs) (ops.MailReplicationSetResult, error)
	EdgePagesSet(context.Context, ops.EdgePagesSetArgs) (ops.EdgePagesSetResult, error)
	EdgeRouteSet(context.Context, ops.EdgeRouteSetArgs) (ops.Route, error)
	EdgeCertStatus(context.Context, ops.EdgeCertStatusArgs) (ops.EdgeCertStatusResult, error)
	EdgeCertRenew(context.Context, ops.EdgeCertRenewArgs) (ops.EdgeCertRenewResult, error)
	EdgeCertDelete(context.Context, ops.EdgeCertDeleteArgs) (ops.Empty, error)
	EdgeAcmeSet(context.Context, ops.EdgeAcmeSetArgs) (ops.EdgeAcmeSetResult, error)
	EdgeAcmeDNS01Set(context.Context, ops.EdgeAcmeDNS01SetArgs) (ops.Empty, error)
	PhpConfigSet(context.Context, ops.PhpConfigSetArgs) (ops.PhpConfigSetResult, error)
	RuntimeInstall(context.Context, ops.RuntimeInstallArgs) (ops.RuntimeInstallResult, error)
	SSHUserSet(context.Context, ops.SSHUserSetArgs) (ops.SSHUserSetResult, error)
	SSHUserDelete(context.Context, ops.SSHUserDeleteArgs) (ops.Empty, error)
	SSHGatewaySet(context.Context, ops.SSHGatewaySetArgs) (ops.SSHGatewaySetResult, error)

	// Terminal and binary file streams (tickets; see stream.go).
	Streams

	// DNS (PowerDNS in p-dns, contracts/nexusd-ops.md, "DNS").
	DNSZoneSet(context.Context, ops.DNSZoneSetArgs) (ops.DNSZoneSetResult, error)
	DNSZoneDelete(context.Context, ops.DNSZoneRef) (ops.Empty, error)
	DNSZoneStatus(context.Context, ops.DNSZoneStatusArgs) (ops.DNSZoneStatusResult, error)
	DNSRecordSet(context.Context, ops.DNSRecordSetArgs) (ops.DNSRecordResult, error)
	DNSRecordDelete(context.Context, ops.DNSRecordDeleteArgs) (ops.DNSRecordResult, error)
	DNSSecondarySet(context.Context, ops.DNSSecondarySetArgs) (ops.DNSSecondarySetResult, error)
}

// Unsupported can be embedded by a backend scaffold: every fortress
// operation it does not override answers backend.error until it is
// implemented and tested on a real host.
type Unsupported struct{}

func unsupported(what string) error {
	return ops.Errorf(ops.CodeBackend, "%s is not implemented in this backend (scaffold)", what)
}

// ImageApprovals is not implemented.
func (Unsupported) ImageApprovals(context.Context, ops.NoArgs) (ops.ImageApprovalsResult, error) {
	return ops.ImageApprovalsResult{}, unsupported("image.approvals.list")
}

// StackKeyCreate is not implemented.
func (Unsupported) StackKeyCreate(context.Context, ops.StackKeyArgs) (ops.StackKeyResult, error) {
	return ops.StackKeyResult{}, unsupported("stack.key.create")
}

// StackKeyRotate is not implemented.
func (Unsupported) StackKeyRotate(context.Context, ops.StackKeyArgs) (ops.StackKeyResult, error) {
	return ops.StackKeyResult{}, unsupported("stack.key.rotate")
}

// GitKeyCreate is not implemented.
func (Unsupported) GitKeyCreate(context.Context, ops.GitKeyArgs) (ops.GitKeyResult, error) {
	return ops.GitKeyResult{}, unsupported("git.key.create")
}

// GitKeyRotate is not implemented.
func (Unsupported) GitKeyRotate(context.Context, ops.GitKeyArgs) (ops.GitKeyResult, error) {
	return ops.GitKeyResult{}, unsupported("git.key.rotate")
}

// GitKeyDelete is not implemented.
func (Unsupported) GitKeyDelete(context.Context, ops.GitKeyArgs) (ops.Empty, error) {
	return ops.Empty{}, unsupported("git.key.delete")
}

// GitCheck is not implemented.
func (Unsupported) GitCheck(context.Context, ops.GitCheckArgs) (ops.GitCheckResult, error) {
	return ops.GitCheckResult{}, unsupported("git.check")
}

// StackKeyDelete is not implemented.
func (Unsupported) StackKeyDelete(context.Context, ops.StackKeyArgs) (ops.Empty, error) {
	return ops.Empty{}, unsupported("stack.key.delete")
}

// StackInspect is not implemented.
func (Unsupported) StackInspect(context.Context, ops.StackInspectArgs) (ops.StackInspectResult, error) {
	return ops.StackInspectResult{}, unsupported("stack.inspect")
}

// StackApprovals is not implemented.
func (Unsupported) StackApprovals(context.Context, ops.NoArgs) (ops.StackApprovalsResult, error) {
	return ops.StackApprovalsResult{}, unsupported("stack.approvals.list")
}

// ImageResolve is not implemented.
func (Unsupported) ImageResolve(context.Context, ops.ImageResolveArgs) (ops.ImageResolveResult, error) {
	return ops.ImageResolveResult{}, unsupported("image.resolve")
}

// CellClone is not implemented.
func (Unsupported) CellClone(context.Context, ops.CellCloneArgs) (ops.Cell, error) {
	return ops.Cell{}, unsupported("cell.clone")
}

// CellUpdateLimits is not implemented.
func (Unsupported) CellUpdateLimits(context.Context, ops.CellUpdateLimitsArgs) (ops.CellLimitsResult, error) {
	return ops.CellLimitsResult{}, unsupported("cell.update_limits")
}

// CellUndelete is not implemented.
func (Unsupported) CellUndelete(context.Context, ops.CellRef) (ops.Cell, error) {
	return ops.Cell{}, unsupported("cell.undelete")
}

// CellPurge is not implemented.
func (Unsupported) CellPurge(context.Context, ops.CellRef) (ops.Empty, error) {
	return ops.Empty{}, unsupported("cell.purge")
}

// CellEgressSet is not implemented.
func (Unsupported) CellEgressSet(context.Context, ops.CellEgressSetArgs) (ops.EgressResult, error) {
	return ops.EgressResult{}, unsupported("cell.egress.set")
}

// CellQuarantine is not implemented.
func (Unsupported) CellQuarantine(context.Context, ops.CellQuarantineArgs) (ops.QuarantineResult, error) {
	return ops.QuarantineResult{}, unsupported("cell.quarantine")
}

// CellCompare is not implemented.
func (Unsupported) CellCompare(context.Context, ops.CellCompareArgs) (ops.CompareResult, error) {
	return ops.CompareResult{}, unsupported("cell.compare")
}

// CellRelease is not implemented.
func (Unsupported) CellRelease(context.Context, ops.CellReleaseArgs) (ops.ReleaseResult, error) {
	return ops.ReleaseResult{}, unsupported("cell.release")
}

// SnapshotDiff is not implemented.
func (Unsupported) SnapshotDiff(context.Context, ops.SnapshotRef) (ops.SnapshotDiffResult, error) {
	return ops.SnapshotDiffResult{}, unsupported("snapshot.diff")
}

// BuildRun is not implemented.
func (Unsupported) BuildRun(context.Context, ops.BuildRunArgs) (ops.BuildResult, error) {
	return ops.BuildResult{}, unsupported("build.run")
}

// NodeBaseline is not implemented.
func (Unsupported) NodeBaseline(context.Context, ops.NoArgs) (ops.BaselineResult, error) {
	return ops.BaselineResult{}, unsupported("node.baseline")
}

// NodeIsolate is not implemented.
func (Unsupported) NodeIsolate(context.Context, ops.NodeIsolateArgs) (ops.IsolateResult, error) {
	return ops.IsolateResult{}, unsupported("node.isolate")
}

// NodeRelease is not implemented.
func (Unsupported) NodeRelease(context.Context, ops.NoArgs) (ops.NodeReleaseResult, error) {
	return ops.NodeReleaseResult{}, unsupported("node.release")
}

// PlatformCellEnsure is not implemented.
func (Unsupported) PlatformCellEnsure(context.Context, ops.PlatformCellEnsureArgs) (ops.PlatformCell, error) {
	return ops.PlatformCell{}, unsupported("platform.cell.ensure")
}

// PlatformCellStatus is not implemented.
func (Unsupported) PlatformCellStatus(context.Context, ops.PlatformCellStatusArgs) (ops.PlatformCellStatusResult, error) {
	return ops.PlatformCellStatusResult{}, unsupported("platform.cell.status")
}

// MetricsSample is not implemented.
func (Unsupported) MetricsSample(context.Context, ops.MetricsSampleArgs) (ops.MetricsSampleResult, error) {
	return ops.MetricsSampleResult{}, unsupported("metrics.sample")
}

// IngressTunnelSet is not implemented.
func (Unsupported) IngressTunnelSet(context.Context, ops.IngressTunnelSetArgs) (ops.TunnelStatus, error) {
	return ops.TunnelStatus{}, unsupported("ingress.tunnel.set")
}

// IngressTunnelStatus is not implemented.
func (Unsupported) IngressTunnelStatus(context.Context, ops.NoArgs) (ops.TunnelStatusResult, error) {
	return ops.TunnelStatusResult{}, unsupported("ingress.tunnel.status")
}

// FilesList is not implemented.
func (Unsupported) FilesList(context.Context, ops.FilesListArgs) (ops.FilesListResult, error) {
	return ops.FilesListResult{}, unsupported("files.list")
}

// FilesStat is not implemented.
func (Unsupported) FilesStat(context.Context, ops.FilesPathArgs) (ops.FilesStatResult, error) {
	return ops.FilesStatResult{}, unsupported("files.stat")
}

// FilesRead is not implemented.
func (Unsupported) FilesRead(context.Context, ops.FilesReadArgs) (ops.FilesReadResult, error) {
	return ops.FilesReadResult{}, unsupported("files.read")
}

// FilesWrite is not implemented.
func (Unsupported) FilesWrite(context.Context, ops.FilesWriteArgs) (ops.FilesWriteResult, error) {
	return ops.FilesWriteResult{}, unsupported("files.write")
}

// FilesMkdir is not implemented.
func (Unsupported) FilesMkdir(context.Context, ops.FilesMkdirArgs) (ops.Empty, error) {
	return ops.Empty{}, unsupported("files.mkdir")
}

// FilesDelete is not implemented.
func (Unsupported) FilesDelete(context.Context, ops.FilesDeleteArgs) (ops.FilesDeletedResult, error) {
	return ops.FilesDeletedResult{}, unsupported("files.delete")
}

// FilesMove is not implemented.
func (Unsupported) FilesMove(context.Context, ops.FilesMoveArgs) (ops.FilesMovedResult, error) {
	return ops.FilesMovedResult{}, unsupported("files.move")
}

// FilesCopy is not implemented.
func (Unsupported) FilesCopy(context.Context, ops.FilesCopyArgs) (ops.FilesCopiedResult, error) {
	return ops.FilesCopiedResult{}, unsupported("files.copy")
}

// FilesChmod is not implemented.
func (Unsupported) FilesChmod(context.Context, ops.FilesChmodArgs) (ops.FilesChangedResult, error) {
	return ops.FilesChangedResult{}, unsupported("files.chmod")
}

// FilesExtract is not implemented.
func (Unsupported) FilesExtract(context.Context, ops.FilesExtractArgs) (ops.FilesExtractedResult, error) {
	return ops.FilesExtractedResult{}, unsupported("files.extract")
}

// FilesCompress is not implemented.
func (Unsupported) FilesCompress(context.Context, ops.FilesCompressArgs) (ops.FilesCompressedResult, error) {
	return ops.FilesCompressedResult{}, unsupported("files.compress")
}

// DbAdminStart is not implemented.
func (Unsupported) DbAdminStart(context.Context, ops.DbAdminStartArgs) (ops.DbAdminStartResult, error) {
	return ops.DbAdminStartResult{}, unsupported("dbadmin.start")
}

// DbAdminStop is not implemented.
func (Unsupported) DbAdminStop(context.Context, ops.ServiceRef) (ops.Empty, error) {
	return ops.Empty{}, unsupported("dbadmin.stop")
}

// ResticInit is not implemented.
func (Unsupported) ResticInit(context.Context, ops.ResticInitArgs) (ops.ResticInitResult, error) {
	return ops.ResticInitResult{}, unsupported("backup.restic.init")
}

// ResticBackup is not implemented.
func (Unsupported) ResticBackup(context.Context, ops.ResticBackupArgs) (ops.ResticBackupResult, error) {
	return ops.ResticBackupResult{}, unsupported("backup.restic.backup")
}

// ResticCheck is not implemented.
func (Unsupported) ResticCheck(context.Context, ops.ResticCheckArgs) (ops.ResticCheckResult, error) {
	return ops.ResticCheckResult{}, unsupported("backup.restic.check")
}

// ResticRestore is not implemented.
func (Unsupported) ResticRestore(context.Context, ops.ResticRestoreArgs) (ops.ResticRestoreResult, error) {
	return ops.ResticRestoreResult{}, unsupported("backup.restic.restore")
}

// ResticForget is not implemented.
func (Unsupported) ResticForget(context.Context, ops.ResticForgetArgs) (ops.ResticForgetResult, error) {
	return ops.ResticForgetResult{}, unsupported("backup.restic.forget")
}

// ResticStatus is not implemented.
func (Unsupported) ResticStatus(context.Context, ops.ResticStatusArgs) (ops.ResticStatusResult, error) {
	return ops.ResticStatusResult{}, unsupported("backup.restic.status")
}

// ResticSnapshots is not implemented.
func (Unsupported) ResticSnapshots(context.Context, ops.ResticSnapshotsArgs) (ops.ResticSnapshotsResult, error) {
	return ops.ResticSnapshotsResult{}, unsupported("backup.restic.snapshots")
}

// ResticLs is not implemented.
func (Unsupported) ResticLs(context.Context, ops.ResticLsArgs) (ops.ResticLsResult, error) {
	return ops.ResticLsResult{}, unsupported("backup.restic.ls")
}

// ResticVerify is not implemented.
func (Unsupported) ResticVerify(context.Context, ops.ResticVerifyArgs) (ops.ResticVerifyResult, error) {
	return ops.ResticVerifyResult{}, unsupported("backup.restic.verify")
}

// BackupTargetTest is not implemented.
func (Unsupported) BackupTargetTest(context.Context, ops.BackupTargetTestArgs) (ops.BackupTargetTestResult, error) {
	return ops.BackupTargetTestResult{}, unsupported("backup.target.test")
}

// AiRuntimeSet is not implemented.
func (Unsupported) AiRuntimeSet(context.Context, ops.AiRuntimeSetArgs) (ops.AiRuntimeStatus, error) {
	return ops.AiRuntimeStatus{}, unsupported("ai.runtime.set")
}

// AiRuntimeStatus is not implemented.
func (Unsupported) AiRuntimeStatus(context.Context, ops.NoArgs) (ops.AiRuntimeStatus, error) {
	return ops.AiRuntimeStatus{}, unsupported("ai.runtime.status")
}

// AiModelPull is not implemented.
func (Unsupported) AiModelPull(context.Context, ops.AiModelArgs) (ops.AiModelResult, error) {
	return ops.AiModelResult{}, unsupported("ai.model.pull")
}

// AiModelDelete is not implemented.
func (Unsupported) AiModelDelete(context.Context, ops.AiModelArgs) (ops.AiModelResult, error) {
	return ops.AiModelResult{}, unsupported("ai.model.delete")
}

// AiModelList is not implemented.
func (Unsupported) AiModelList(context.Context, ops.NoArgs) (ops.AiModelList, error) {
	return ops.AiModelList{}, unsupported("ai.model.list")
}

// MailWebmailSet is not implemented.
func (Unsupported) MailWebmailSet(context.Context, ops.MailWebmailSetArgs) (ops.MailWebmailSetResult, error) {
	return ops.MailWebmailSetResult{}, unsupported("mail.webmail.set")
}

// MailWebmailLoginSet is not implemented.
func (Unsupported) MailWebmailLoginSet(context.Context, ops.MailWebmailLoginSetArgs) (ops.Empty, error) {
	return ops.Empty{}, unsupported("mail.webmail.login.set")
}

// EdgePagesSet is not implemented.
func (Unsupported) EdgePagesSet(context.Context, ops.EdgePagesSetArgs) (ops.EdgePagesSetResult, error) {
	return ops.EdgePagesSetResult{}, unsupported("edge.pages.set")
}

// CronSet is not implemented.
func (Unsupported) CronSet(context.Context, ops.CronSetArgs) (ops.CronSetResult, error) {
	return ops.CronSetResult{}, unsupported("cron.set")
}

// CronRun is not implemented.
func (Unsupported) CronRun(context.Context, ops.CronRunArgs) (ops.CronRunResult, error) {
	return ops.CronRunResult{}, unsupported("cron.run")
}

// RuntimeInstall is not implemented.
func (Unsupported) RuntimeInstall(context.Context, ops.RuntimeInstallArgs) (ops.RuntimeInstallResult, error) {
	return ops.RuntimeInstallResult{}, unsupported("runtime.install")
}

// PhpConfigSet is not implemented.
func (Unsupported) PhpConfigSet(context.Context, ops.PhpConfigSetArgs) (ops.PhpConfigSetResult, error) {
	return ops.PhpConfigSetResult{}, unsupported("php.config.set")
}

// SSHUserSet is not implemented.
func (Unsupported) SSHUserSet(context.Context, ops.SSHUserSetArgs) (ops.SSHUserSetResult, error) {
	return ops.SSHUserSetResult{}, unsupported("ssh.user.set")
}

// SSHUserDelete is not implemented.
func (Unsupported) SSHUserDelete(context.Context, ops.SSHUserDeleteArgs) (ops.Empty, error) {
	return ops.Empty{}, unsupported("ssh.user.delete")
}

// SSHGatewaySet is not implemented.
func (Unsupported) SSHGatewaySet(context.Context, ops.SSHGatewaySetArgs) (ops.SSHGatewaySetResult, error) {
	return ops.SSHGatewaySetResult{}, unsupported("ssh.gateway.set")
}

// MailDomainSet is not implemented.
func (Unsupported) MailDomainSet(context.Context, ops.MailDomainSetArgs) (ops.MailDomainSetResult, error) {
	return ops.MailDomainSetResult{}, unsupported("mail.domain.set")
}

// MailDomainDelete is not implemented.
func (Unsupported) MailDomainDelete(context.Context, ops.MailDomainRef) (ops.MailDeletionResult, error) {
	return ops.MailDeletionResult{}, unsupported("mail.domain.delete")
}

// MailMailboxSet is not implemented.
func (Unsupported) MailMailboxSet(context.Context, ops.MailMailboxSetArgs) (ops.MailMailboxResult, error) {
	return ops.MailMailboxResult{}, unsupported("mail.mailbox.set")
}

// MailMailboxDelete is not implemented.
func (Unsupported) MailMailboxDelete(context.Context, ops.MailMailboxRef) (ops.MailDeletionResult, error) {
	return ops.MailDeletionResult{}, unsupported("mail.mailbox.delete")
}

// MailPurge is not implemented.
func (Unsupported) MailPurge(context.Context, ops.MailPurgeArgs) (ops.MailPurgeResult, error) {
	return ops.MailPurgeResult{}, unsupported("mail.purge")
}

// MailAliasSet is not implemented.
func (Unsupported) MailAliasSet(context.Context, ops.MailAliasSetArgs) (ops.MailAliasResult, error) {
	return ops.MailAliasResult{}, unsupported("mail.alias.set")
}

// MailAliasDelete is not implemented.
func (Unsupported) MailAliasDelete(context.Context, ops.MailAliasDeleteArgs) (ops.Empty, error) {
	return ops.Empty{}, unsupported("mail.alias.delete")
}

// MailDKIMRotate is not implemented.
func (Unsupported) MailDKIMRotate(context.Context, ops.MailDKIMRotateArgs) (ops.MailDKIM, error) {
	return ops.MailDKIM{}, unsupported("mail.dkim.rotate")
}

// MailQueueStatus is not implemented.
func (Unsupported) MailQueueStatus(context.Context, ops.NoArgs) (ops.MailQueueStatusResult, error) {
	return ops.MailQueueStatusResult{}, unsupported("mail.queue.status")
}

// MailQueueList is not implemented.
func (Unsupported) MailQueueList(context.Context, ops.MailQueueListArgs) (ops.MailQueueListResult, error) {
	return ops.MailQueueListResult{}, unsupported("mail.queue.list")
}

// MailQueueAction is not implemented.
func (Unsupported) MailQueueAction(context.Context, ops.MailQueueActionArgs) (ops.MailQueueActionResult, error) {
	return ops.MailQueueActionResult{}, unsupported("mail.queue.action")
}

// MailQuarantineList is not implemented.
func (Unsupported) MailQuarantineList(context.Context, ops.MailQuarantineListArgs) (ops.MailQuarantineListResult, error) {
	return ops.MailQuarantineListResult{}, unsupported("mail.quarantine.list")
}

// MailQuarantineRelease is not implemented.
func (Unsupported) MailQuarantineRelease(context.Context, ops.MailQuarantineRef) (ops.MailQuarantineReleaseResult, error) {
	return ops.MailQuarantineReleaseResult{}, unsupported("mail.quarantine.release")
}

// MailQuarantineDelete is not implemented.
func (Unsupported) MailQuarantineDelete(context.Context, ops.MailQuarantineRef) (ops.Empty, error) {
	return ops.Empty{}, unsupported("mail.quarantine.delete")
}

// MailSpamStats is not implemented.
func (Unsupported) MailSpamStats(context.Context, ops.MailSpamStatsArgs) (ops.MailSpamStatsResult, error) {
	return ops.MailSpamStatsResult{}, unsupported("mail.spam.stats")
}

// MailSelftest is not implemented.
func (Unsupported) MailSelftest(context.Context, ops.MailHostnameArgs) (ops.MailSelftestResult, error) {
	return ops.MailSelftestResult{}, unsupported("mail.selftest")
}

// MailCertSync is not implemented.
func (Unsupported) MailCertSync(context.Context, ops.MailHostnameArgs) (ops.MailCertSyncResult, error) {
	return ops.MailCertSyncResult{}, unsupported("mail.cert.sync")
}

// MailReplicationSet is not implemented.
func (Unsupported) MailReplicationSet(context.Context, ops.MailReplicationSetArgs) (ops.MailReplicationSetResult, error) {
	return ops.MailReplicationSetResult{}, unsupported("mail.replication.set")
}
