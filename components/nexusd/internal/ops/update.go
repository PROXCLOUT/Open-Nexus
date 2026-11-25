package ops

// system.update.apply errors of the Incus backend.
const (
	CodeUpdateUnsupportedHost = "update.unsupported_host" // not running on the OpenNexus OS image (no A/B slots): nothing is touched (409)
	CodeUpdateInProgress      = "update.in_progress"      // another version is being staged, or this one still is: call again (409)
)

func init() {
	securityStatus[CodeUpdateUnsupportedHost] = 409
	securityStatus[CodeUpdateInProgress] = 409
}
