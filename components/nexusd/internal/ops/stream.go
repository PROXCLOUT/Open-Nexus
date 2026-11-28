package ops

import (
	"regexp"
	"strings"
)

// Streams (contracts/nexusd-ops.md, "Terminal" and "Dateien"): terminal.open, files.download.prepare and
// files.upload.prepare each issue a single-use ticket (60 s). The byte stream itself runs on separate endpoints of
// nexusd (GET /v1/terminal/{ticket}, GET /v1/files/{ticket}, PUT /v1/files/{ticket}), where the ticket replaces
// the signature, exactly like the export transfer token. The browser never talks to nexusd: the stream relay of the
// control plane (cmd/nexus-relay) connects both ends.

// Limits of the stream operations.
const (
	MaxDownloadBytes = 10 << 30
	MaxUploadBytes   = 2 << 30
)

var uploadName = regexp.MustCompile(`^[A-Za-z0-9._@%+=,~-][A-Za-z0-9._ @%+=,~-]{0,254}$`)

// TerminalOpenArgs are the arguments of terminal.open.
type TerminalOpenArgs struct {
	FilesBase
	Cols        int  `json:"cols"`
	Rows        int  `json:"rows"`
	MaxMinutes  int  `json:"maxMinutes"`
	IdleMinutes int  `json:"idleMinutes"`
	Record      bool `json:"record"`
	// AsRoot starts the shell as root INSIDE the cell (operators with content.access only; the control plane audits it). Default: the project user.
	AsRoot bool `json:"asRoot"`
}

// Validate checks base, size and limits.
func (a TerminalOpenArgs) Validate() error {
	if err := a.FilesBase.Validate(); err != nil {
		return err
	}
	if a.Cols < 20 || a.Cols > 500 || a.Rows < 5 || a.Rows > 200 {
		return invalid("cols must be 20-500 and rows 5-200")
	}
	if a.MaxMinutes < 1 || a.MaxMinutes > 60 || a.IdleMinutes < 1 || a.IdleMinutes > 60 {
		return invalid("maxMinutes and idleMinutes must be 1-60")
	}
	return nil
}

// TicketResult is the result of terminal.open and files.upload.prepare.
type TicketResult struct {
	Ticket    string `json:"ticket"`
	ExpiresAt string `json:"expiresAt"`
}

// FilesDownloadPrepareArgs are the arguments of files.download.prepare.
type FilesDownloadPrepareArgs struct {
	FilesBase
	Path     string `json:"path"`
	MaxBytes int64  `json:"maxBytes"`
}

// Validate checks base, path and limit.
func (a FilesDownloadPrepareArgs) Validate() error {
	if err := a.FilesBase.Validate(); err != nil {
		return err
	}
	if a.MaxBytes < 1 || a.MaxBytes > MaxDownloadBytes {
		return invalid("maxBytes must be 1..%d", MaxDownloadBytes)
	}
	return ValidFilePath(a.Path)
}

// FilesDownloadPrepareResult is the result of files.download.prepare.
type FilesDownloadPrepareResult struct {
	Ticket    string `json:"ticket"`
	Size      int64  `json:"size"`
	ExpiresAt string `json:"expiresAt"`
}

// FilesUploadPrepareArgs are the arguments of files.upload.prepare: one file `name` into the directory `dir`.
type FilesUploadPrepareArgs struct {
	FilesBase
	Dir       string `json:"dir"`
	Name      string `json:"name"`
	MaxBytes  int64  `json:"maxBytes"`
	Overwrite bool   `json:"overwrite"`
}

// Validate checks base, directory, file name (one segment, no control characters) and limit.
func (a FilesUploadPrepareArgs) Validate() error {
	if err := a.FilesBase.Validate(); err != nil {
		return err
	}
	if err := ValidFilePath(a.Dir); err != nil {
		return err
	}
	if !uploadName.MatchString(a.Name) || a.Name == "." || a.Name == ".." || strings.HasSuffix(a.Name, " ") {
		return Errorf(CodeFilesPathInvalid, "invalid file name")
	}
	if a.MaxBytes < 1 || a.MaxBytes > MaxUploadBytes {
		return invalid("maxBytes must be 1..%d", MaxUploadBytes)
	}
	return nil
}

func init() {
	def[TerminalOpenArgs]("terminal.open", Spec{Resource: cellRes(func(a any) string { return a.(TerminalOpenArgs).Cell })})
	def[FilesDownloadPrepareArgs]("files.download.prepare", Spec{Resource: cellRes(func(a any) string { return a.(FilesDownloadPrepareArgs).Cell })})
	def[FilesUploadPrepareArgs]("files.upload.prepare", Spec{
		Resource: cellRes(func(a any) string { return a.(FilesUploadPrepareArgs).Cell }),
		// an upload that replaces a file is protected like files.write with overwrite
		Protect: func(a any) string {
			if u := a.(FilesUploadPrepareArgs); u.Overwrite {
				return u.Cell
			}
			return ""
		},
	})
}
