// Package tlspolicy is the one place that decides the TLS floor of every TLS endpoint nexusd and nexus-relay own.
//
// TLS 1.3 minimum, X25519MLKEM768 (hybrid post-quantum key exchange) first. Where both ends are ours the hybrid group is the
// only one offered (hybridOnly); towards third parties (public registries, browsers) X25519 stays as fallback.
package tlspolicy

import "crypto/tls"

func curves(hybridOnly bool) []tls.CurveID {
	if hybridOnly {
		return []tls.CurveID{tls.X25519MLKEM768}
	}
	return []tls.CurveID{tls.X25519MLKEM768, tls.X25519}
}

// Server returns a server config with the TLS floor; certificates are added by the caller.
func Server(hybridOnly bool) *tls.Config {
	return &tls.Config{MinVersion: tls.VersionTLS13, CurvePreferences: curves(hybridOnly)}
}

// Client returns a client config with the TLS floor; RootCAs/ServerName are the caller's business.
func Client(hybridOnly bool) *tls.Config {
	return &tls.Config{MinVersion: tls.VersionTLS13, CurvePreferences: curves(hybridOnly)}
}
