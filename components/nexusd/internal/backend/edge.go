package backend

import (
	"context"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Edge certificates and ACME are implemented by the incus backend only.

// EdgeRouteSet is not implemented.
func (Unsupported) EdgeRouteSet(context.Context, ops.EdgeRouteSetArgs) (ops.Route, error) {
	return ops.Route{}, unsupported("edge.route.set")
}

// EdgeCertStatus is not implemented.
func (Unsupported) EdgeCertStatus(context.Context, ops.EdgeCertStatusArgs) (ops.EdgeCertStatusResult, error) {
	return ops.EdgeCertStatusResult{}, unsupported("edge.cert.status")
}

// EdgeCertRenew is not implemented.
func (Unsupported) EdgeCertRenew(context.Context, ops.EdgeCertRenewArgs) (ops.EdgeCertRenewResult, error) {
	return ops.EdgeCertRenewResult{}, unsupported("edge.cert.renew")
}

// EdgeCertDelete is not implemented.
func (Unsupported) EdgeCertDelete(context.Context, ops.EdgeCertDeleteArgs) (ops.Empty, error) {
	return ops.Empty{}, unsupported("edge.cert.delete")
}

// EdgeAcmeSet is not implemented.
func (Unsupported) EdgeAcmeSet(context.Context, ops.EdgeAcmeSetArgs) (ops.EdgeAcmeSetResult, error) {
	return ops.EdgeAcmeSetResult{}, unsupported("edge.acme.set")
}

// EdgeAcmeDNS01Set is not implemented.
func (Unsupported) EdgeAcmeDNS01Set(context.Context, ops.EdgeAcmeDNS01SetArgs) (ops.Empty, error) {
	return ops.Empty{}, unsupported("edge.acme.dns01.set")
}
