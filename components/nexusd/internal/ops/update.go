package ops

// system.update.apply errors of the Incus backend.
const (
	CodeUpdateUnsupportedHost = "update.unsupported_host" // not running on the OpenNexus OS image (no A/B slots): nothing is touched (409)
	CodeUpdateInProgress      = "update.in_progress"      // another version is being staged, or this one still is: call again (409)
	CodeUpdateDowngrade       = "update.downgrade"        // installer mode: the version is older than the installed one (422)
	CodeUpdateVerifyFailed    = "update.verify_failed"    // installer mode: signature or hash of the download is wrong, nothing was run (422)
	CodeUpdateDownload        = "update.download_failed"  // installer mode: the release files could not be fetched (502)
)

func init() {
	securityStatus[CodeUpdateUnsupportedHost] = 409
	securityStatus[CodeUpdateInProgress] = 409
	securityStatus[CodeUpdateDowngrade] = 422
	securityStatus[CodeUpdateVerifyFailed] = 422
	securityStatus[CodeUpdateDownload] = 502
}
