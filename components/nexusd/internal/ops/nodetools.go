package ops

import "sort"

// NodeRelease is one pinned Node.js release for build scripts of a PHP website (`php.node` of workload.deploy).
// The SHA-256 sums are those of https://nodejs.org/dist/v<Version>/SHASUMS256.txt for the .tar.xz archives; nexusd
// downloads exactly this URL over HTTPS and refuses anything with a different sum.
type NodeRelease struct {
	Version string
	// SHA256 by Debian architecture name (dpkg --print-architecture).
	SHA256 map[string]string
}

// NodeToolsArch maps Debian architecture names to the names in the file names of nodejs.org.
var NodeToolsArch = map[string]string{"amd64": "x64", "arm64": "arm64"}

// NodeToolsReleases holds the offered major versions. Raising a version means changing this table (and its test) after
// checking the sums against the signed SHASUMS256.txt.asc of nodejs.org.
var NodeToolsReleases = map[string]NodeRelease{
	"22": {Version: "22.23.5", SHA256: map[string]string{
		"amd64": "cdeb8670a0c81f51b4dc4ac61919f9b1ad917b304bf8221eb939570663d240f8",
		"arm64": "2babb9eb5264860d540849f4b064a6fbdebcdc323657d9d382ce23d313fd5e09",
	}},
	"24": {Version: "24.22.3", SHA256: map[string]string{
		"amd64": "4f2b175a6d53a5c617a80dba2676238a0688cef28c6da4eba35c7d844e66fcfb",
		"arm64": "6e51a2ada00f0011cc266f65d98922b403d7ad88f809ca2aa615a5fe1ce6e86c",
	}},
}

// NodeToolsMajors lists the offered majors, sorted.
func NodeToolsMajors() []string {
	out := make([]string, 0, len(NodeToolsReleases))
	for k := range NodeToolsReleases {
		out = append(out, k)
	}
	sort.Strings(out)
	return out
}
