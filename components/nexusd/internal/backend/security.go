package backend

import (
	"context"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// WAF, intrusion prevention and malware scan are not implemented by the
// scaffolds (incus); the fake backend implements them.

// WafConfigSet is not implemented.
func (Unsupported) WafConfigSet(context.Context, ops.WafConfigSetArgs) (ops.WafConfigSetResult, error) {
	return ops.WafConfigSetResult{}, unsupported("waf.config.set")
}

// IpsConfigSet is not implemented.
func (Unsupported) IpsConfigSet(context.Context, ops.IpsConfigSetArgs) (ops.IpsConfigSetResult, error) {
	return ops.IpsConfigSetResult{}, unsupported("ips.config.set")
}

// IpsDecisionsList is not implemented.
func (Unsupported) IpsDecisionsList(context.Context, ops.IpsDecisionsListArgs) (ops.IpsDecisionsListResult, error) {
	return ops.IpsDecisionsListResult{}, unsupported("ips.decisions.list")
}

// IpsBan is not implemented.
func (Unsupported) IpsBan(context.Context, ops.IpsBanArgs) (ops.IpsBanResult, error) {
	return ops.IpsBanResult{}, unsupported("ips.ban")
}

// IpsUnban is not implemented.
func (Unsupported) IpsUnban(context.Context, ops.IpsUnbanArgs) (ops.Empty, error) {
	return ops.Empty{}, unsupported("ips.unban")
}

// MalwareScanStart is not implemented.
func (Unsupported) MalwareScanStart(context.Context, ops.MalwareScanStartArgs) (ops.MalwareScanStartResult, error) {
	return ops.MalwareScanStartResult{}, unsupported("malware.scan.start")
}

// MalwareScanStatus is not implemented.
func (Unsupported) MalwareScanStatus(context.Context, ops.MalwareScanRef) (ops.MalwareScanStatusResult, error) {
	return ops.MalwareScanStatusResult{}, unsupported("malware.scan.status")
}

// MalwareScanReport is not implemented.
func (Unsupported) MalwareScanReport(context.Context, ops.MalwareScanReportArgs) (ops.MalwareScanReportResult, error) {
	return ops.MalwareScanReportResult{}, unsupported("malware.scan.report")
}

// MalwareScanCancel is not implemented.
func (Unsupported) MalwareScanCancel(context.Context, ops.MalwareScanRef) (ops.MalwareScanCancelResult, error) {
	return ops.MalwareScanCancelResult{}, unsupported("malware.scan.cancel")
}

// MalwareSignaturesUpdate is not implemented.
func (Unsupported) MalwareSignaturesUpdate(context.Context, ops.MalwareSignaturesUpdateArgs) (ops.MalwareSignaturesUpdateResult, error) {
	return ops.MalwareSignaturesUpdateResult{}, unsupported("malware.signatures.update")
}

// MalwareQuarantineMove is not implemented.
func (Unsupported) MalwareQuarantineMove(context.Context, ops.MalwareQuarantineMoveArgs) (ops.MalwareQuarantineMoveResult, error) {
	return ops.MalwareQuarantineMoveResult{}, unsupported("malware.quarantine.move")
}

// MalwareQuarantineRestore is not implemented.
func (Unsupported) MalwareQuarantineRestore(context.Context, ops.MalwareQuarantineRestoreArgs) (ops.MalwareQuarantineRestoreResult, error) {
	return ops.MalwareQuarantineRestoreResult{}, unsupported("malware.quarantine.restore")
}

// MalwareQuarantineDelete is not implemented.
func (Unsupported) MalwareQuarantineDelete(context.Context, ops.MalwareQuarantineRef) (ops.Empty, error) {
	return ops.Empty{}, unsupported("malware.quarantine.delete")
}
