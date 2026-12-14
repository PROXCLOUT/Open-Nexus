package backend

import (
	"context"
	"io"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// TerminalSession is the PTY of a terminal: bytes in both directions (binary frames of the WebSocket), Resize for
// the JSON `resize` frame. Close ends the process in the cell.
type TerminalSession interface {
	io.ReadWriteCloser
	Resize(cols, rows int) error
}

// TerminalLimits are the limits nexusd itself enforces on the session (`closed` frame with `reason`).
type TerminalLimits struct {
	MaxDuration time.Duration
	Idle        time.Duration
}

// Download is a file to stream to the control plane.
type Download struct {
	Body io.ReadCloser
	Size int64
	Name string
}

// Streams are the operations around byte streams (contracts/nexusd-ops.md: terminal.open, files.download.prepare,
// files.upload.prepare) and the redemption of their tickets by the stream endpoints of the api package. A ticket
// works once; the endpoints answer a bad ticket with auth.invalid_transfer_token (401).
type Streams interface {
	TerminalOpen(context.Context, ops.TerminalOpenArgs) (ops.TicketResult, error)
	FilesDownloadPrepare(context.Context, ops.FilesDownloadPrepareArgs) (ops.FilesDownloadPrepareResult, error)
	FilesUploadPrepare(context.Context, ops.FilesUploadPrepareArgs) (ops.TicketResult, error)
	TerminalAttach(ctx context.Context, ticket string) (TerminalSession, TerminalLimits, error)
	FileDownload(ctx context.Context, ticket string) (Download, error)
	// FileUpload stores at most the announced number of bytes of body and returns the size written.
	FileUpload(ctx context.Context, ticket string, body io.Reader) (int64, error)
}

// TerminalOpen is not implemented.
func (Unsupported) TerminalOpen(context.Context, ops.TerminalOpenArgs) (ops.TicketResult, error) {
	return ops.TicketResult{}, unsupported("terminal.open")
}

// FilesDownloadPrepare is not implemented.
func (Unsupported) FilesDownloadPrepare(context.Context, ops.FilesDownloadPrepareArgs) (ops.FilesDownloadPrepareResult, error) {
	return ops.FilesDownloadPrepareResult{}, unsupported("files.download.prepare")
}

// FilesUploadPrepare is not implemented.
func (Unsupported) FilesUploadPrepare(context.Context, ops.FilesUploadPrepareArgs) (ops.TicketResult, error) {
	return ops.TicketResult{}, unsupported("files.upload.prepare")
}

// TerminalAttach is not implemented.
func (Unsupported) TerminalAttach(context.Context, string) (TerminalSession, TerminalLimits, error) {
	return nil, TerminalLimits{}, unsupported("terminal")
}

// FileDownload is not implemented.
func (Unsupported) FileDownload(context.Context, string) (Download, error) {
	return Download{}, unsupported("file download")
}

// FileUpload is not implemented.
func (Unsupported) FileUpload(context.Context, string, io.Reader) (int64, error) {
	return 0, unsupported("file upload")
}

// WorkloadUploadPrepare is not implemented.
func (Unsupported) WorkloadUploadPrepare(context.Context, ops.UploadPrepareArgs) (ops.TicketResult, error) {
	return ops.TicketResult{}, unsupported("workload.upload.prepare")
}

// WorkloadUploadInspect is not implemented.
func (Unsupported) WorkloadUploadInspect(context.Context, ops.UploadInspectArgs) (ops.UploadInspectResult, error) {
	return ops.UploadInspectResult{}, unsupported("workload.upload.inspect")
}
