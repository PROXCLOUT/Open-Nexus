package api

import "github.com/opennexus/opennexus-os/components/nexusd/internal/ops"

// Phase 1 of ADR-0028: a container image may only come from an operator-curated store template. The control plane refuses
// a free image field of a tenant before it reaches nexusd; nexusd checks again ("every layer holds on its own").
//
// OPEN CONTRACT POINT (reported, not decided here): the contract names no field that says "this deploy comes from a template".
// The only statement in a signed request that nexusd can trust is the actor. Until the contract defines the provenance, nexusd
// fails closed: image.resolve and workload.deploy with runtime image are accepted from the actor types "system" and
// "automation" only (the control plane's own, non-interactive paths), never from "user", "agent", "extension" or "support".
func operatorImageActor(a actor) bool { return a.typ == "system" || a.typ == "automation" }

// BC-15: root inside a cell or service (terminal.open asRoot) is an operator right. The control plane checks content.access;
// nexusd holds on its own and takes asRoot only from the actor types "support" (the operator who passed the gate) and "system",
// so a "user" call (a customer's session, a stolen token) never gets root.
func rootShellActor(a actor) bool { return a.typ == "support" || a.typ == "system" }

// rootShellOnly reports whether the call asks for root inside a cell or service.
func rootShellOnly(op string, args any) bool {
	if op != "terminal.open" {
		return false
	}
	t, ok := args.(ops.TerminalOpenArgs)
	return ok && t.AsRoot
}

// imageOperatorOnly reports whether the call needs the operator provenance.
func imageOperatorOnly(op string, args any) bool {
	switch op {
	case "image.resolve":
		return true
	case "workload.deploy":
		d, ok := args.(ops.DeployArgs)
		return ok && d.Kind == "app" && d.Runtime == "image"
	}
	return false
}
