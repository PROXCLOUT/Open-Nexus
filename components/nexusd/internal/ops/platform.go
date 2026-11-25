package ops

import (
	"net/url"
	"regexp"
	"strconv"
)

// Plattform-Zellen und Ingress (contracts/nexusd-ops.md, "Plattform-Zellen und
// Hosting-Operationen"). Implemented by the incus backend: platform.cell.ensure
// (edge fully, mail as bare cell, ssh via OpenSSH in p-ssh, dns PowerDNS in p-dns),
// platform.cell.status, ingress.tunnel.set, ingress.tunnel.status.

// Error codes of this section.
const (
	CodePlatformRoleInvalid   = "platform.role_invalid"
	CodePlatformCellProtected = "platform.cell_protected"
	CodeIngressOrigin         = "ingress.origin_forbidden"
	CodeFilesPathInvalid      = "files.path_invalid"
	CodeFilesPathDenied       = "files.path_denied"
	CodeFilesNotFound         = "files.not_found"
	CodeFilesConflict         = "files.conflict"
	CodeFilesExists           = "files.exists"
	CodeFilesTooLarge         = "files.too_large"
	CodeFilesNotText          = "files.not_text"
	CodeFilesArchiveUnsafe    = "files.archive_unsafe"
	CodeFilesModeInvalid      = "files.mode_invalid"
)

var (
	platformVersion = regexp.MustCompile(`^[0-9A-Za-z][0-9A-Za-z._+-]{0,63}$`)
	tunnelToken     = regexp.MustCompile(`^[A-Za-z0-9_=-]+$`)
)

// PlatformRoles are the roles of p-<role> cells.
var PlatformRoles = map[string]bool{"edge": true, "dns": true, "mail": true, "ssh": true, "scan": true, "panel": true}

// PlatformCellEnsureArgs are the arguments of platform.cell.ensure.
type PlatformCellEnsureArgs struct {
	Role    string `json:"role"`
	Version string `json:"version"`
	Image   struct {
		Digest string `json:"digest"`
	} `json:"image"`
	Limits *Limits `json:"limits"`
}

// Validate checks role, version, digest and optional limits.
func (a PlatformCellEnsureArgs) Validate() error {
	if !PlatformRoles[a.Role] {
		return Errorf(CodePlatformRoleInvalid, "role must be edge, dns, mail, ssh, scan or panel")
	}
	if !platformVersion.MatchString(a.Version) {
		return invalid("invalid version")
	}
	if !imgDigest.MatchString(a.Image.Digest) {
		return invalid("image.digest must be sha256:<64 hex>")
	}
	if a.Limits != nil {
		return a.Limits.Validate()
	}
	return nil
}

// PlatformCell is the result of platform.cell.ensure.
type PlatformCell struct {
	Cell        string `json:"cell"` // p-<role>
	Role        string `json:"role"`
	Version     string `json:"version"`
	ImageDigest string `json:"imageDigest"`
	State       string `json:"state"`
	Changed     bool   `json:"changed"`
	Restarted   bool   `json:"restarted"`
}

// PlatformCellStatusArgs are the arguments of platform.cell.status.
type PlatformCellStatusArgs struct {
	Role string `json:"role"`
}

// Validate checks the optional role.
func (a PlatformCellStatusArgs) Validate() error {
	if a.Role != "" && !PlatformRoles[a.Role] {
		return Errorf(CodePlatformRoleInvalid, "role must be edge, dns, mail, ssh, scan or panel")
	}
	return nil
}

// PlatformCellState is one entry of platform.cell.status.
type PlatformCellState struct {
	Cell      string `json:"cell"`
	Role      string `json:"role"`
	Version   string `json:"version"`
	State     string `json:"state"`
	Health    string `json:"health"`
	Restarts  int    `json:"restarts"`
	StartedAt string `json:"startedAt"`
}

// PlatformCellStatusResult is the result of platform.cell.status.
type PlatformCellStatusResult struct {
	Cells []PlatformCellState `json:"cells"`
}

// IngressTunnelSetArgs are the arguments of ingress.tunnel.set.
type IngressTunnelSetArgs struct {
	Enabled     bool   `json:"enabled"`
	TunnelToken string `json:"tunnelToken"`
	OriginURL   string `json:"originUrl"`
}

// OriginPort parses originUrl (http://127.0.0.1:<port> or http://[::1]:<port>).
func (a IngressTunnelSetArgs) OriginPort() (int, error) {
	u, err := url.Parse(a.OriginURL)
	if err != nil || u.Scheme != "http" || u.User != nil || (u.Path != "" && u.Path != "/") || u.RawQuery != "" || u.Fragment != "" ||
		(u.Hostname() != "127.0.0.1" && u.Hostname() != "::1") {
		return 0, Errorf(CodeIngressOrigin, "originUrl must be http://127.0.0.1:<port> (loopback only)")
	}
	p, perr := strconv.Atoi(u.Port())
	if perr != nil || p < 1 || p > 65535 || !digits.MatchString(u.Port()) {
		return 0, Errorf(CodeIngressOrigin, "originUrl needs a port")
	}
	if p < MinOriginPort || p > MaxOriginPort { // B-26: no arbitrary loopback port of the host
		return 0, Errorf(CodeIngressOrigin, "originUrl port must be %d-%d", MinOriginPort, MaxOriginPort)
	}
	return p, nil
}

// The tunnel origin is a loopback port in this range (the control plane uses
// 18080); the host firewall lets the cloudflared user reach nothing else on
// loopback (B-12).
const (
	MinOriginPort = 18000
	MaxOriginPort = 18999
)

// Validate checks origin and token.
func (a IngressTunnelSetArgs) Validate() error {
	if _, err := a.OriginPort(); err != nil {
		return err
	}
	if a.TunnelToken != "" && (len(a.TunnelToken) < 20 || len(a.TunnelToken) > 2048 || !tunnelToken.MatchString(a.TunnelToken)) {
		return invalid("invalid tunnelToken")
	}
	return nil
}

// TunnelStatus is the result of ingress.tunnel.set and the state part of
// ingress.tunnel.status.
type TunnelStatus struct {
	Enabled     bool   `json:"enabled"`
	State       string `json:"state"` // connected | connecting | stopped | error
	Connections int    `json:"connections"`
	Version     string `json:"version"`
}

// TunnelStatusResult is the result of ingress.tunnel.status.
type TunnelStatusResult struct {
	State           string  `json:"state"`
	Connections     int     `json:"connections"`
	Version         string  `json:"version"`
	LastConnectedAt *string `json:"lastConnectedAt"`
}

func init() {
	def[PlatformCellEnsureArgs]("platform.cell.ensure", Spec{Resource: func(a any) (string, string) { return "cell", "p-" + a.(PlatformCellEnsureArgs).Role }})
	def[PlatformCellStatusArgs]("platform.cell.status", Spec{Resource: resNode})
	def[IngressTunnelSetArgs]("ingress.tunnel.set", Spec{Resource: resNode})
	def[NoArgs]("ingress.tunnel.status", Spec{Resource: resNode})
}
