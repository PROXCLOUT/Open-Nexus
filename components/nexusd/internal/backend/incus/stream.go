package incus

import (
	"context"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"path"
	"strconv"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/backend"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ticket"
)

// Byte streams of the real path (terminal, binary download and upload). nexusd issues single-use tickets with the
// signed ops terminal.open, files.download.prepare and files.upload.prepare; the stream endpoints of the api package
// redeem them. Files move through the Incus file API of the cell, never through the host file system; the same path
// rules as the file manager apply (resolution inside the cell, below the root of the service, system paths denied).
//
// auf echtem Host ungetestet: tested against the Incus mock (file API, exec websocket).

func (b *Backend) tickets() *ticket.Store {
	b.ticketOnce.Do(func() { b.ticketStore = ticket.New() })
	return b.ticketStore
}

func badTicket() error { return ops.Errorf(ops.CodeInvalidTransfer, "invalid or used ticket") }

func (b *Backend) issue(kind string, data any) (string, string, error) {
	t, exp, ok := b.tickets().Issue(kind, data)
	if !ok {
		return "", "", ops.Errorf(ops.CodeBackend, "too many open stream tickets")
	}
	return t, exp.UTC().Format(time.RFC3339), nil
}

type downloadTicket struct {
	cell, abs, name string
	size            int64
}

type uploadTicket struct {
	cell, dir, name string
	max             int64
	overwrite       bool
}

// FilesDownloadPrepare checks the file (regular, below the root, within the size limit) and issues the ticket.
func (b *Backend) FilesDownloadPrepare(ctx context.Context, a ops.FilesDownloadPrepareArgs) (ops.FilesDownloadPrepareResult, error) {
	root, err := b.filesRoot(ctx, a.FilesBase)
	if err != nil {
		return ops.FilesDownloadPrepareResult{}, err
	}
	abs, err := b.resolve(ctx, a.Cell, root, a.Path, true)
	if err != nil {
		return ops.FilesDownloadPrepareResult{}, err
	}
	e, err := b.mustStat(ctx, a.Cell, abs, a.Path)
	if err != nil {
		return ops.FilesDownloadPrepareResult{}, err
	}
	if e.typ != "f" {
		return ops.FilesDownloadPrepareResult{}, ops.Errorf(ops.CodeFilesPathInvalid, "'%s' is not a regular file (pack directories with files.compress)", a.Path)
	}
	if e.size > a.MaxBytes {
		return ops.FilesDownloadPrepareResult{}, ops.Errorf(ops.CodeFilesTooLarge, "'%s' is larger than %d bytes", a.Path, a.MaxBytes)
	}
	t, exp, err := b.issue("download", downloadTicket{cell: a.Cell, abs: abs, name: path.Base(a.Path), size: e.size})
	return ops.FilesDownloadPrepareResult{Ticket: t, Size: e.size, ExpiresAt: exp}, err
}

type limitedBody struct {
	io.Reader
	io.Closer
}

// FileDownload streams the file of the ticket out of the cell.
func (b *Backend) FileDownload(ctx context.Context, tk string) (backend.Download, error) {
	v, ok := b.tickets().Redeem("download", tk)
	if !ok {
		return backend.Download{}, badTicket()
	}
	t := v.(downloadTicket)
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, "http://incus/1.0/instances/"+url.PathEscape(t.cell)+"/files?path="+url.QueryEscape(t.abs), nil)
	if err != nil {
		return backend.Download{}, err
	}
	resp, err := b.http.Do(req)
	if err != nil {
		return backend.Download{}, err
	}
	if resp.StatusCode >= 400 {
		resp.Body.Close()
		if resp.StatusCode == http.StatusNotFound {
			return backend.Download{}, ops.Errorf(ops.CodeFilesNotFound, "the file is gone")
		}
		return backend.Download{}, fmt.Errorf("incus GET file: %s", resp.Status)
	}
	// never more than announced: Content-Length of the answer to the control plane must match
	return backend.Download{Body: limitedBody{io.LimitReader(resp.Body, t.size), resp.Body}, Size: t.size, Name: t.name}, nil
}

// FilesUploadPrepare checks the target directory and issues the ticket.
func (b *Backend) FilesUploadPrepare(ctx context.Context, a ops.FilesUploadPrepareArgs) (ops.TicketResult, error) {
	root, err := b.filesRoot(ctx, a.FilesBase)
	if err != nil {
		return ops.TicketResult{}, err
	}
	dir, err := b.resolve(ctx, a.Cell, root, a.Dir, true)
	if err != nil {
		return ops.TicketResult{}, err
	}
	if ops.DeniedFilePath(path.Join(a.Dir, a.Name)) {
		return ops.TicketResult{}, ops.Errorf(ops.CodeFilesPathDenied, "path is not accessible")
	}
	d, err := b.mustStat(ctx, a.Cell, dir, a.Dir)
	if err != nil {
		return ops.TicketResult{}, err
	}
	if d.typ != "d" {
		return ops.TicketResult{}, ops.Errorf(ops.CodeFilesPathInvalid, "'%s' is not a directory", a.Dir)
	}
	if e, exists, err := b.statOne(ctx, a.Cell, dir+"/"+a.Name); err != nil {
		return ops.TicketResult{}, err
	} else if exists && (e.typ != "f" || !a.Overwrite) {
		if e.typ != "f" {
			return ops.TicketResult{}, ops.Errorf(ops.CodeFilesPathInvalid, "'%s' is not a regular file", a.Name)
		}
		return ops.TicketResult{}, ops.Errorf(ops.CodeFilesExists, "'%s' already exists", a.Name)
	}
	t, exp, err := b.issue("upload", uploadTicket{cell: a.Cell, dir: dir, name: a.Name, max: a.MaxBytes, overwrite: a.Overwrite})
	return ops.TicketResult{Ticket: t, ExpiresAt: exp}, err
}

var errUploadTooLarge = errors.New("upload exceeds the limit")

// capReader fails the stream as soon as more than max bytes arrive.
type capReader struct {
	r      io.Reader
	max, n int64
	over   bool
}

func (c *capReader) Read(p []byte) (int, error) {
	n, err := c.r.Read(p)
	c.n += int64(n)
	if c.n > c.max {
		c.over = true
		return n, errUploadTooLarge
	}
	return n, err
}

// FileUpload streams the body into a temporary file next to the target (Incus file API, as the project user) and
// renames it into place; an interrupted or oversized upload leaves nothing behind.
func (b *Backend) FileUpload(ctx context.Context, tk string, body io.Reader) (int64, error) {
	v, ok := b.tickets().Redeem("upload", tk)
	if !ok {
		return 0, badTicket()
	}
	t := v.(uploadTicket)
	target := t.dir + "/" + t.name
	tmp := fmt.Sprintf("%s/.nexus-upload-%d", t.dir, time.Now().UnixNano())
	hdr := map[string]string{
		"Content-Type": "application/octet-stream", "X-Incus-type": "file", "X-Incus-mode": "0644",
		"X-Incus-uid": strconv.Itoa(projectUID), "X-Incus-gid": strconv.Itoa(projectUID), "X-Incus-write": "overwrite",
	}
	cr := &capReader{r: body, max: t.max}
	_, err := b.request(ctx, http.MethodPost, "/1.0/instances/"+url.PathEscape(t.cell)+"/files?path="+url.QueryEscape(tmp), cr, hdr)
	cleanup := func() {
		_, _ = b.exec(context.WithoutCancel(ctx), t.cell, []string{"/usr/bin/rm", "-f", "--", tmp}, asProject)
	}
	if err != nil {
		cleanup()
		if cr.over {
			return 0, ops.Errorf(ops.CodeFilesTooLarge, "the file is larger than %d bytes", t.max)
		}
		return 0, mapNotFound(err, ops.CodeFilesNotFound, "target directory does not exist")
	}
	if !t.overwrite && b.test(ctx, t.cell, "-e", target) {
		cleanup()
		return 0, ops.Errorf(ops.CodeFilesExists, "'%s' already exists", t.name)
	}
	if _, err := b.run(ctx, t.cell, []string{"/usr/bin/mv", "-f", "-T", "--", tmp, target}, asProject); err != nil {
		cleanup()
		return 0, err
	}
	return cr.n, nil
}
