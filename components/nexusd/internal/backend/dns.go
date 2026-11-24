package backend

import (
	"context"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// DNSZoneSet is not implemented.
func (Unsupported) DNSZoneSet(context.Context, ops.DNSZoneSetArgs) (ops.DNSZoneSetResult, error) {
	return ops.DNSZoneSetResult{}, unsupported("dns.zone.set")
}

// DNSZoneDelete is not implemented.
func (Unsupported) DNSZoneDelete(context.Context, ops.DNSZoneRef) (ops.Empty, error) {
	return ops.Empty{}, unsupported("dns.zone.delete")
}

// DNSZoneStatus is not implemented.
func (Unsupported) DNSZoneStatus(context.Context, ops.DNSZoneStatusArgs) (ops.DNSZoneStatusResult, error) {
	return ops.DNSZoneStatusResult{}, unsupported("dns.zone.status")
}

// DNSRecordSet is not implemented.
func (Unsupported) DNSRecordSet(context.Context, ops.DNSRecordSetArgs) (ops.DNSRecordResult, error) {
	return ops.DNSRecordResult{}, unsupported("dns.record.set")
}

// DNSRecordDelete is not implemented.
func (Unsupported) DNSRecordDelete(context.Context, ops.DNSRecordDeleteArgs) (ops.DNSRecordResult, error) {
	return ops.DNSRecordResult{}, unsupported("dns.record.delete")
}

// DNSSecondarySet is not implemented.
func (Unsupported) DNSSecondarySet(context.Context, ops.DNSSecondarySetArgs) (ops.DNSSecondarySetResult, error) {
	return ops.DNSSecondarySetResult{}, unsupported("dns.secondary.set")
}
