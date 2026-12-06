package ops

import (
	"net/netip"
	"regexp"
	"strings"
)

// Admission of worker nodes on the main server (ADR-0029, MN-20). These operations exist only on the main server (MainOnly refuses them on a
// worker) and are implemented by the API handler itself, not by a backend: they change nexusd's own list of admitted nodes, which is the only
// source the relay takes targets and pinned keys from.

// Codes of the node admission and of the relay path.
const (
	CodeNodeNotAdmitted     = "node.not_admitted"
	CodeNodePinMismatch     = "node.pin_mismatch"
	CodeNodeAddressInvalid  = "node.address_invalid"
	CodeNodeJoinProofFailed = "node.join_proof_failed"
	CodeNodeUnreachable     = "node.unreachable"
)

var (
	admitNodeIDRe = regexp.MustCompile(`^[A-Za-z0-9_-]{3,64}$`)
	fingerprintRe = regexp.MustCompile(`^[0-9a-f]{64}$`)
)

func validNodeAddress(a string) error {
	ap, err := netip.ParseAddrPort(a)
	if err != nil || ap.Port() != 7701 || ap.Addr().Zone() != "" {
		return Errorf(CodeNodeAddressInvalid, "address must be <IP>:7701")
	}
	return nil
}

// NodeAdmitArgs are the arguments of node.admit.
type NodeAdmitArgs struct {
	NodeID      string   `json:"nodeId"`
	Address     string   `json:"address"`
	Fingerprint string   `json:"fingerprint"`
	Keys        []string `json:"keys"`
}

// Validate checks the shapes; the key parse, the fingerprint comparison and the address rules (bridge) run in the handler.
func (a NodeAdmitArgs) Validate() error {
	if !admitNodeIDRe.MatchString(a.NodeID) {
		return invalid("nodeId is malformed")
	}
	if err := validNodeAddress(a.Address); err != nil {
		return err
	}
	if !fingerprintRe.MatchString(a.Fingerprint) {
		return invalid("fingerprint must be 64 lower-case hex characters")
	}
	if n := len(a.Keys); n < 1 || n > 8 {
		return invalid("keys: 1 to 8 PEM public keys")
	}
	for _, k := range a.Keys {
		if len(k) > 4096 || !strings.HasPrefix(k, "-----BEGIN PUBLIC KEY-----") {
			return invalid("keys must be PEM PUBLIC KEY blocks")
		}
	}
	return nil
}

// AdmitTarget is the approval target of node.admit: the passkey signature covers exactly this node, this key set and this address.
func (a NodeAdmitArgs) AdmitTarget() string {
	return "node/" + a.NodeID + "/" + a.Fingerprint + "/" + a.Address
}

// NodeAdmitResult is the result of node.admit.
type NodeAdmitResult struct {
	NodeID      string `json:"nodeId"`
	Fingerprint string `json:"fingerprint"`
	AdmittedAt  string `json:"admittedAt"`
}

// NodeRevokeArgs are the arguments of node.revoke.
type NodeRevokeArgs struct {
	NodeID string `json:"nodeId"`
}

// Validate implements the strict decoding contract.
func (a NodeRevokeArgs) Validate() error {
	if !admitNodeIDRe.MatchString(a.NodeID) {
		return invalid("nodeId is malformed")
	}
	return nil
}

// NodeRevokeResult is the result of node.revoke.
type NodeRevokeResult struct {
	NodeID    string `json:"nodeId"`
	RevokedAt string `json:"revokedAt"`
}

// AdmittedNode is one entry of node.admitted.list.
type AdmittedNode struct {
	NodeID      string `json:"nodeId"`
	Address     string `json:"address"`
	Fingerprint string `json:"fingerprint"`
	AdmittedAt  string `json:"admittedAt"`
}

// NodeAdmittedListResult is the result of node.admitted.list.
type NodeAdmittedListResult struct {
	Nodes []AdmittedNode `json:"nodes"`
}

// NodeJoinExpectArgs are the arguments of node.join.expect: the control plane announces the address of a node that is about to join, so that
// the relay may ask exactly this address for the join proof (never an address that arrives with a relay call).
type NodeJoinExpectArgs struct {
	NodeID     string `json:"nodeId"`
	Address    string `json:"address"`
	TTLSeconds int    `json:"ttlSeconds"`
}

// Validate implements the strict decoding contract.
func (a NodeJoinExpectArgs) Validate() error {
	if !admitNodeIDRe.MatchString(a.NodeID) {
		return invalid("nodeId is malformed")
	}
	if err := validNodeAddress(a.Address); err != nil {
		return err
	}
	if a.TTLSeconds < 60 || a.TTLSeconds > 3600 {
		return invalid("ttlSeconds: 60 to 3600")
	}
	return nil
}

// NodeJoinExpectResult is the result of node.join.expect.
type NodeJoinExpectResult struct {
	NodeID    string `json:"nodeId"`
	ExpiresAt string `json:"expiresAt"`
}

func init() {
	def[NodeAdmitArgs]("node.admit", Spec{
		Resource: func(a any) (string, string) { return "node", a.(NodeAdmitArgs).NodeID },
		Target:   func(a any) string { return a.(NodeAdmitArgs).AdmitTarget() },
	})
	def[NodeRevokeArgs]("node.revoke", Spec{Resource: func(a any) (string, string) { return "node", a.(NodeRevokeArgs).NodeID }})
	def[NoArgs]("node.admitted.list", Spec{Resource: resNode})
	def[NodeJoinExpectArgs]("node.join.expect", Spec{Resource: func(a any) (string, string) { return "node", a.(NodeJoinExpectArgs).NodeID }})
}
