package fake

import (
	"archive/tar"
	"archive/zip"
	"compress/gzip"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"io"
	"io/fs"
	"os"
	"path"
	"path/filepath"
	"strings"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/nodeapp"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Uploaded Node.js apps in the fake backend: the archive lands in <cell>/.uploads/<service>/ of the sandbox (outside the roots of
// the file manager) and is read with the standard library, never unpacked. The rules are those of the Incus backend (nodeapp).

func (b *Backend) stageDir(cell, service string) string {
	return filepath.Join(b.dir, "cells", cell, ".uploads", service)
}

// WorkloadUploadPrepare issues the ticket for the archive.
func (b *Backend) WorkloadUploadPrepare(_ context.Context, a ops.UploadPrepareArgs) (ops.TicketResult, error) {
	if err := a.Validate(); err != nil { // the name becomes a path: the backend does not rely on the caller having validated
		return ops.TicketResult{}, err
	}
	b.mu.Lock()
	defer b.mu.Unlock()
	if _, err := b.active(a.Cell); err != nil {
		return ops.TicketResult{}, err
	}
	dir := b.stageDir(a.Cell, a.Service)
	if err := os.MkdirAll(dir, 0o750); err != nil {
		return ops.TicketResult{}, ops.Errorf(ops.CodeBackend, "sandbox: %v", err)
	}
	t, exp, err := b.issue("upload", uploadTicket{dir: dir, name: a.Name, max: a.MaxBytes, overwrite: true})
	return ops.TicketResult{Ticket: t, ExpiresAt: exp}, err
}

// WorkloadUploadInspect reads the staged archive.
func (b *Backend) WorkloadUploadInspect(_ context.Context, a ops.UploadInspectArgs) (ops.UploadInspectResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if _, err := b.active(a.Cell); err != nil {
		return ops.UploadInspectResult{}, err
	}
	var lim nodeapp.Limits
	if a.Limits != nil {
		lim = nodeapp.Limits{MaxArchiveBytes: a.Limits.MaxArchiveBytes, MaxUnpackedBytes: a.Limits.MaxUnpackedBytes, MaxEntries: a.Limits.MaxEntries}
	}
	return inspectArchive(filepath.Join(b.stageDir(a.Cell, a.Service), a.Name), a.Name, lim)
}

func inspectArchive(file, name string, lim nodeapp.Limits) (ops.UploadInspectResult, error) {
	fi, err := os.Stat(file)
	if err != nil || !fi.Mode().IsRegular() {
		return ops.UploadInspectResult{}, ops.Errorf(ops.CodeUploadMissing, "the uploaded archive does not exist (any more)")
	}
	format, _ := nodeapp.Format(name)
	var es []nodeapp.Entry
	var pkg []byte
	if format == "zip" {
		es, pkg, err = readZip(file)
	} else {
		es, pkg, err = readTarGz(file)
	}
	if err != nil {
		return ops.UploadInspectResult{}, ops.Errorf(ops.CodeFilesArchiveUnsafe, "the archive cannot be read")
	}
	if err := nodeapp.Check(es, fi.Size(), lim); err != nil {
		return ops.UploadInspectResult{}, ops.Errorf(ops.CodeFilesArchiveUnsafe, "%v", err)
	}
	strip := nodeapp.StripPrefix(es)
	files := nodeapp.Files(es)
	d := nodeapp.Detect(files, pkg)
	var total int64
	for _, e := range es {
		total += e.Size
	}
	return ops.UploadInspectResult{Format: format, Entries: len(es), UnpackedBytes: total, ArchiveBytes: fi.Size(), StripPrefix: strip,
		Start: d.Start, StartSource: d.Source, Candidates: nonNil(d.Candidates), NodeHint: d.NodeHint, HasPackageJSON: d.HasPackageJSON, HasDependencies: d.HasDependencies}, nil
}

func nonNil(s []string) []string {
	if s == nil {
		return []string{}
	}
	return s
}

func isPackageJSON(name, strip string) bool {
	c := nodeapp.Clean(name)
	if strip != "" {
		c = strings.TrimPrefix(c, strip+"/")
	}
	return c == "package.json"
}

func readZip(file string) ([]nodeapp.Entry, []byte, error) {
	r, err := zip.OpenReader(file)
	if err != nil {
		return nil, nil, err
	}
	defer r.Close()
	var es []nodeapp.Entry
	for _, f := range r.File {
		e := nodeapp.Entry{Name: f.Name, Kind: 'f', Size: int64(f.UncompressedSize64)}
		m := f.Mode()
		switch {
		case m&fs.ModeSymlink != 0:
			e.Kind = 'l'
		case m.IsDir():
			e.Kind = 'd'
		case m&(fs.ModeDevice|fs.ModeNamedPipe|fs.ModeSocket|fs.ModeCharDevice) != 0:
			e.Kind = 'x'
		}
		e.Setuid = m&(fs.ModeSetuid|fs.ModeSetgid) != 0
		es = append(es, e)
	}
	strip := nodeapp.StripPrefix(es)
	for _, f := range r.File {
		if isPackageJSON(f.Name, strip) && f.UncompressedSize64 <= 1<<20 {
			rc, err := f.Open()
			if err != nil {
				return nil, nil, err
			}
			b, err := io.ReadAll(io.LimitReader(rc, 1<<20))
			rc.Close()
			return es, b, err
		}
	}
	return es, nil, nil
}

func readTarGz(file string) ([]nodeapp.Entry, []byte, error) {
	f, err := os.Open(file)
	if err != nil {
		return nil, nil, err
	}
	defer f.Close()
	gz, err := gzip.NewReader(f)
	if err != nil {
		return nil, nil, err
	}
	var es []nodeapp.Entry
	var raw = map[string][]byte{}
	tr := tar.NewReader(gz)
	for {
		h, err := tr.Next()
		if errors.Is(err, io.EOF) {
			break
		}
		if err != nil {
			return nil, nil, err
		}
		e := nodeapp.Entry{Name: h.Name, Kind: 'f', Size: h.Size, Setuid: h.Mode&0o6000 != 0}
		switch h.Typeflag {
		case tar.TypeDir:
			e.Kind = 'd'
		case tar.TypeSymlink:
			e.Kind = 'l'
		case tar.TypeLink:
			e.Kind = 'h'
		case tar.TypeChar, tar.TypeBlock, tar.TypeFifo:
			e.Kind = 'x'
		}
		es = append(es, e)
		if path.Base(nodeapp.Clean(h.Name)) == "package.json" && h.Size <= 1<<20 && e.Kind == 'f' {
			raw[h.Name], _ = io.ReadAll(io.LimitReader(tr, 1<<20))
		}
	}
	strip := nodeapp.StripPrefix(es)
	for n, b := range raw {
		if isPackageJSON(n, strip) {
			return es, b, nil
		}
	}
	return es, nil, nil
}

// checkUploadDeploy is the part of workload.deploy for source.upload: the archive is inspected, the digest compared, the start command
// validated or detected. The staged file is removed after a successful deploy by the caller.
func (b *Backend) checkUploadDeploy(a ops.DeployArgs) (string, error) {
	u := a.Source.Upload
	file := filepath.Join(b.stageDir(a.Cell, a.Service), u.Name)
	var lim nodeapp.Limits
	if u.Limits != nil {
		lim = nodeapp.Limits{MaxArchiveBytes: u.Limits.MaxArchiveBytes, MaxUnpackedBytes: u.Limits.MaxUnpackedBytes, MaxEntries: u.Limits.MaxEntries}
	}
	res, err := inspectArchive(file, u.Name, lim)
	if err != nil {
		return "", err
	}
	if u.SHA256 != "" {
		data, err := os.ReadFile(file)
		if err != nil {
			return "", ops.Errorf(ops.CodeUploadMissing, "the uploaded archive does not exist (any more)")
		}
		sum := sha256.Sum256(data)
		if hex.EncodeToString(sum[:]) != u.SHA256 {
			return "", ops.Errorf(ops.CodeTransferIntegrity, "the uploaded archive does not match the SHA-256")
		}
	}
	start := []string(nil)
	if a.Node != nil {
		start = a.Node.StartCommand
	}
	if len(start) == 0 {
		if len(res.Start) == 0 {
			e := ops.Errorf(ops.CodeNodeStartUndetected, "no start command given and none found in the archive")
			e.Params = map[string]any{"candidates": res.Candidates}
			return "", e
		}
		start = res.Start
	}
	return strings.Join(start, " "), nil
}

func (b *Backend) dropStaged(a ops.DeployArgs) {
	_ = os.Remove(filepath.Join(b.stageDir(a.Cell, a.Service), a.Source.Upload.Name))
}
