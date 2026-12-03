package ops

import (
	"net/url"
	"regexp"
	"strings"
)

// BinaryDeploy is the `binary` field of workload.deploy (kind app, runtime binary; null otherwise): a prebuilt release program that
// nexusd downloads from a fixed https URL INTO THE CELL, verifies by SHA-256 and runs as a long-running systemd unit of the
// unprivileged user `project` (contracts/nexusd-ops.md, "Laufzeit binary"). There is no shell anywhere: `Args` is an argument
// list that becomes the argv of the unit.
type BinaryDeploy struct {
	URL        string   `json:"url"`
	SHA256     string   `json:"sha256"`
	Archive    string   `json:"archive"`    // none | tar.gz | zip ("" = none)
	Entrypoint string   `json:"entrypoint"` // path of the executable inside the archive; for archive none the name the file gets ("" = "app")
	Args       []string `json:"args"`
	// TLS: the program answers HTTPS (self-signed is fine: the probe goes to the cell address inside the node). Only the health
	// probe is affected; routing is the edge's business.
	TLS bool `json:"tls"`
}

// Limits of a binary block.
const (
	MaxBinaryURL  = 500
	MaxBinaryArgs = 64
	MaxBinaryArg  = 512
)

var binaryEntry = regexp.MustCompile(`^[A-Za-z0-9._+-]+(/[A-Za-z0-9._+-]+){0,9}$`)

// ArchiveKind returns the archive kind with the default applied.
func (b BinaryDeploy) ArchiveKind() string {
	if b.Archive == "" {
		return "none"
	}
	return b.Archive
}

// EntryPath returns the entrypoint with the default applied (relative, validated).
func (b BinaryDeploy) EntryPath() string {
	if b.Entrypoint == "" {
		return "app"
	}
	return b.Entrypoint
}

// Validate checks the typed binary settings: https only, a mandatory SHA-256, no path escape, no control characters (C0 and DEL) in arguments.
func (b BinaryDeploy) Validate() error {
	u, err := url.Parse(b.URL)
	if err != nil || len(b.URL) > MaxBinaryURL || u.Scheme != "https" || u.Hostname() == "" || u.User != nil ||
		strings.HasPrefix(b.URL, "-") || strings.ContainsAny(b.URL, " \t\\'\"`$;|&<>") || strings.ContainsFunc(b.URL, func(r rune) bool { return r < 0x20 || r == 0x7f }) {
		return invalid("binary.url must be an https URL without credentials")
	}
	if !hexSHA256.MatchString(b.SHA256) {
		return invalid("binary.sha256 must be 64 lower-case hex digits")
	}
	switch b.ArchiveKind() {
	case "none", "tar.gz", "zip":
	default:
		return invalid("binary.archive must be none, tar.gz or zip")
	}
	if b.Entrypoint == "" && b.ArchiveKind() != "none" {
		return invalid("binary.entrypoint is required for an archive")
	}
	if e := b.EntryPath(); !binaryEntry.MatchString(e) || len(e) > 200 || strings.Contains(e, "..") || strings.HasPrefix(e, "./") {
		return invalid("binary.entrypoint must be a relative path inside the archive")
	}
	if b.ArchiveKind() == "none" && strings.Contains(b.EntryPath(), "/") {
		return invalid("binary.entrypoint is a plain file name without archive")
	}
	if len(b.Args) > MaxBinaryArgs {
		return invalid("binary.args has too many entries (max %d)", MaxBinaryArgs)
	}
	for _, a := range b.Args {
		if len(a) > MaxBinaryArg || strings.ContainsFunc(a, func(r rune) bool { return r < 0x20 || r == 0x7f }) {
			return invalid("invalid argument in binary.args")
		}
	}
	return nil
}
