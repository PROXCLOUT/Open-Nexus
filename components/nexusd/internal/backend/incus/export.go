package incus

import (
	"archive/tar"
	"compress/gzip"
	"context"
	"crypto/rand"
	"crypto/sha256"
	"crypto/subtle"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/transfer"
)

// cell.export / cell.import / cell.clone on Incus (Q19).
//
// Export: the Incus backup API exports an instance, not a snapshot. So the
// snapshot is copied into a short-lived, stopped helper instance (nxtmp-*,
// no isolation marker: invisible to cell.list, no address, never started),
// the helper is exported (POST /backups, GET /backups/<n>/export, gzip) into
// the export directory of nexusd and removed again. The stream is hashed
// (SHA-256) while it is written and limited in size; the file is mode 0600 in
// a 0700 directory. The one-time transfer token is stored as a hash next to
// the file. Exports expire (exportTTL, 1 hour); expired files and the oldest
// files above the total quota are removed at every export/open call. The file
// is deleted once it has been streamed to the end (single use, like the fake
// backend); an interrupted transfer can be retried until it expires.
//
// Import: the stream is fetched into a temporary file (hash and size limit
// checked), the Incus tarball is validated (gzip, entries inside "backup/",
// no absolute or ".." names, index.yaml present, instance type matches the
// requested isolation), imported through the Incus import API and then
// re-labelled: new address, isolation marker, limits; deletion/quarantine
// marks and snapshot labels of the source are cleared.
//
// ADR-0017: the source of an export is only read; import and clone create new
// cells and destroy nothing, so they need no protected snapshot.

const (
	keyTemp = "user.opennexus.temp"
	tmpPref = "nxtmp-"

	defaultExportMax   = int64(8) << 30  // one export
	defaultExportTotal = int64(24) << 30 // all exports on disk
	exportTTL          = time.Hour
	maxIndexYAML       = 1 << 20
)

type exportMeta struct {
	File      string `json:"file"`
	Size      int64  `json:"size"`
	SHA256    string `json:"sha256"`
	TokenHash string `json:"tokenHash"`
	Expires   string `json:"expires"`
	Source    string `json:"source"`
	Snapshot  string `json:"snapshot"`
}

func (b *Backend) exportDir() (string, error) {
	d := b.ExportDir
	if d == "" {
		d = filepath.Join(b.NodeDir, "exports")
	}
	if err := os.MkdirAll(d, 0o700); err != nil {
		return "", err
	}
	return d, nil
}

func (b *Backend) exportLimit() int64 {
	if b.ExportMaxBytes > 0 {
		return b.ExportMaxBytes
	}
	return defaultExportMax
}

func (b *Backend) exportTotal() int64 {
	if b.ExportMaxTotal > 0 {
		return b.ExportMaxTotal
	}
	return defaultExportTotal
}

func randHex(n int) string {
	buf := make([]byte, n)
	if _, err := rand.Read(buf); err != nil {
		panic(err)
	}
	return hex.EncodeToString(buf)
}

func loadExportMeta(dir, id string) (exportMeta, error) {
	var m exportMeta
	data, err := os.ReadFile(filepath.Join(dir, id+".json"))
	if err != nil {
		return m, err
	}
	return m, json.Unmarshal(data, &m)
}

func removeExport(dir, id string) {
	_ = os.Remove(filepath.Join(dir, id+".tar.gz"))
	_ = os.Remove(filepath.Join(dir, id+".json"))
}

// sweepExports removes expired exports and orphaned files and, while the
// total is above the quota, the oldest ones. Returns the bytes kept.
func (b *Backend) sweepExports(dir string) int64 {
	entries, _ := os.ReadDir(dir)
	type item struct {
		id   string
		size int64
		exp  time.Time
	}
	var keep []item
	for _, e := range entries {
		id, ok := strings.CutSuffix(e.Name(), ".json")
		if !ok {
			continue
		}
		m, err := loadExportMeta(dir, id)
		exp, perr := time.Parse(time.RFC3339, m.Expires)
		if err != nil || perr != nil || time.Now().After(exp) {
			removeExport(dir, id)
			continue
		}
		keep = append(keep, item{id, m.Size, exp})
	}
	for _, e := range entries { // data files without metadata
		if id, ok := strings.CutSuffix(e.Name(), ".tar.gz"); ok {
			if _, err := os.Stat(filepath.Join(dir, id+".json")); err != nil {
				_ = os.Remove(filepath.Join(dir, e.Name()))
			}
		}
	}
	var total int64
	for _, k := range keep {
		total += k.size
	}
	for total > b.exportTotal() && len(keep) > 0 {
		oldest := 0
		for i, k := range keep {
			if k.exp.Before(keep[oldest].exp) {
				oldest = i
			}
		}
		removeExport(dir, keep[oldest].id)
		total -= keep[oldest].size
		keep = append(keep[:oldest], keep[oldest+1:]...)
	}
	return total
}

// copyInstance creates a stopped copy of an instance or one of its snapshots.
func (b *Backend) copyInstance(ctx context.Context, source, to string, cfg map[string]string, devices map[string]map[string]string) error {
	body := map[string]any{
		"name":   to,
		"source": map[string]any{"type": "copy", "source": source, "instance_only": true},
		"config": cfg,
		"start":  false,
	}
	if len(devices) > 0 {
		body["devices"] = devices
	}
	return b.do(ctx, http.MethodPost, "/1.0/instances", body, nil)
}

func (b *Backend) deleteInstance(ctx context.Context, name string) error {
	err := b.do(ctx, http.MethodDelete, "/1.0/instances/"+url.PathEscape(name), nil, nil)
	if se, ok := err.(*statusError); ok && se.status == http.StatusNotFound {
		return nil
	}
	return err
}

// stream downloads a raw Incus body into w (at most max bytes).
func (b *Backend) stream(ctx context.Context, p string, w io.Writer, max int64) (int64, error) {
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, "http://incus"+p, nil)
	if err != nil {
		return 0, err
	}
	resp, err := b.http.Do(req)
	if err != nil {
		return 0, err
	}
	defer resp.Body.Close()
	if resp.StatusCode >= 400 {
		return 0, &statusError{resp.StatusCode, fmt.Sprintf("incus GET %s: %s", p, resp.Status)}
	}
	n, err := io.Copy(w, io.LimitReader(resp.Body, max+1))
	if err != nil {
		return n, err
	}
	if n > max {
		return n, ops.Errorf(ops.CodeBackend, "export is larger than the limit of %d bytes", max)
	}
	return n, nil
}

// CellExport exports the state captured by a snapshot (see the file comment).
func (b *Backend) CellExport(ctx context.Context, a ops.ExportArgs) (ops.ExportResult, error) {
	if cell, err := b.instance(ctx, a.Name); err != nil {
		return ops.ExportResult{}, err
	} else if err := b.refuseWithServices(cell, "the export"); err != nil {
		return ops.ExportResult{}, err
	}
	if err := b.checkSnapshot(ctx, ops.SnapshotRef{Cell: a.Name, ID: a.SnapshotID}); err != nil {
		return ops.ExportResult{}, err
	}
	dir, err := b.exportDir()
	if err != nil {
		return ops.ExportResult{}, err
	}
	if b.sweepExports(dir) >= b.exportTotal() {
		return ops.ExportResult{}, ops.Errorf(ops.CodeBackend, "the export directory is full; unfinished exports expire after %s", exportTTL)
	}
	tmp := tmpPref + randHex(6)
	cfg := map[string]string{keyIsol: "", keyIP: "", keyRole: "", keyTemp: "export", "boot.autostart": "false"}
	if err := b.copyInstance(ctx, a.Name+"/"+a.SnapshotID, tmp, cfg, nil); err != nil {
		return ops.ExportResult{}, err
	}
	// the helper is removed in any case (a fresh context: the caller's may be gone)
	defer func() {
		c, cancel := context.WithTimeout(context.Background(), 2*time.Minute)
		defer cancel()
		_ = b.deleteInstance(c, tmp)
	}()
	bp := "/1.0/instances/" + url.PathEscape(tmp) + "/backups"
	err = b.do(ctx, http.MethodPost, bp, map[string]any{
		"name": "export", "instance_only": true, "optimized_storage": false, "compression_algorithm": "gzip",
	}, nil)
	if err != nil {
		return ops.ExportResult{}, err
	}
	id, token := "exp-"+randHex(9), "nxxt_"+randHex(24)
	file := filepath.Join(dir, id+".tar.gz")
	f, err := os.OpenFile(file, os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0o600)
	if err != nil {
		return ops.ExportResult{}, err
	}
	h := sha256.New()
	n, err := b.stream(ctx, bp+"/export/export", io.MultiWriter(f, h), b.exportLimit())
	if cerr := f.Close(); err == nil {
		err = cerr
	}
	if err == nil && n == 0 {
		err = ops.Errorf(ops.CodeBackend, "Incus returned an empty export")
	}
	if err != nil {
		_ = os.Remove(file)
		return ops.ExportResult{}, err
	}
	sum := hex.EncodeToString(h.Sum(nil))
	th := sha256.Sum256([]byte(token))
	exp := time.Now().Add(exportTTL).UTC().Format(time.RFC3339)
	meta, _ := json.Marshal(exportMeta{File: filepath.Base(file), Size: n, SHA256: sum, TokenHash: hex.EncodeToString(th[:]), Expires: exp, Source: a.Name, Snapshot: a.SnapshotID})
	if err := os.WriteFile(filepath.Join(dir, id+".json"), meta, 0o600); err != nil {
		_ = os.Remove(file)
		return ops.ExportResult{}, err
	}
	return ops.ExportResult{ExportID: id, SizeBytes: n, SHA256: sum, TransferToken: token, ExpiresAt: exp}, nil
}

// OpenExport is the in-memory variant of the transfer; exports of this
// backend can be larger than memory, the api layer prefers OpenExportStream.
func (b *Backend) OpenExport(id, token string) ([]byte, error) {
	rc, size, err := b.OpenExportStream(id, token)
	if err != nil {
		return nil, err
	}
	defer rc.Close()
	return io.ReadAll(io.LimitReader(rc, size))
}

type exportReader struct {
	f        *os.File
	dir, id  string
	complete bool
}

func (r *exportReader) Read(p []byte) (int, error) {
	n, err := r.f.Read(p)
	if err == io.EOF {
		r.complete = true
	}
	return n, err
}

// Close removes the export once it was read to the end (single use).
func (r *exportReader) Close() error {
	err := r.f.Close()
	if r.complete {
		removeExport(r.dir, r.id)
	}
	return err
}

func validExportID(id string) bool {
	if !strings.HasPrefix(id, "exp-") || len(id) > 64 {
		return false
	}
	for _, c := range id[4:] {
		if !(c >= '0' && c <= '9' || c >= 'a' && c <= 'z' || c >= 'A' && c <= 'Z' || c == '-' || c == '_') {
			return false
		}
	}
	return true
}

// OpenExportStream returns the export file for GET /v1/exports/{id}. The
// transfer token is checked in constant time against the stored hash.
func (b *Backend) OpenExportStream(id, token string) (io.ReadCloser, int64, error) {
	dir, err := b.exportDir()
	if err != nil {
		return nil, 0, err
	}
	b.sweepExports(dir)
	if !validExportID(id) { // never build a path from a foreign string
		return nil, 0, ops.Errorf(ops.CodeExportNotFound, "export '%s' not found or expired", id)
	}
	m, err := loadExportMeta(dir, id)
	if err != nil {
		return nil, 0, ops.Errorf(ops.CodeExportNotFound, "export '%s' not found or expired", id)
	}
	got := sha256.Sum256([]byte(token))
	want, _ := hex.DecodeString(m.TokenHash)
	if subtle.ConstantTimeCompare(got[:], want) != 1 {
		return nil, 0, ops.Errorf(ops.CodeInvalidTransfer, "invalid transfer token")
	}
	f, err := os.Open(filepath.Join(dir, id+".tar.gz"))
	if err != nil {
		return nil, 0, ops.Errorf(ops.CodeExportNotFound, "export '%s' not found or expired", id)
	}
	return &exportReader{f: f, dir: dir, id: id}, m.Size, nil
}

// validateBackupTar checks the head of an Incus backup tarball (gzip) and
// returns the instance type recorded in backup/index.yaml.
func validateBackupTar(r io.Reader) (typ string, err error) {
	bad := func(format string, a ...any) error {
		return ops.Errorf(ops.CodeArgsInvalid, "export is not a valid cell backup: "+format, a...)
	}
	gz, err := gzip.NewReader(r)
	if err != nil {
		return "", bad("not gzip")
	}
	tr := tar.NewReader(gz)
	for i := 0; i < 64; i++ {
		h, err := tr.Next()
		if err != nil {
			return "", bad("no index.yaml")
		}
		n := h.Name
		if strings.HasPrefix(n, "/") || strings.Contains(n, "..") || !strings.HasPrefix(n, "backup/") {
			return "", bad("unexpected entry name")
		}
		if h.Typeflag == tar.TypeSymlink || h.Typeflag == tar.TypeLink {
			if strings.HasPrefix(h.Linkname, "/") || strings.Contains(h.Linkname, "..") {
				return "", bad("link leaves the backup")
			}
		}
		if n != "backup/index.yaml" {
			continue
		}
		data, err := io.ReadAll(io.LimitReader(tr, maxIndexYAML))
		if err != nil {
			return "", bad("index.yaml unreadable")
		}
		if !strings.Contains(string(data), "name:") {
			return "", bad("index.yaml without instance name")
		}
		typ = "container"
		for _, line := range strings.Split(string(data), "\n") {
			if t, ok := strings.CutPrefix(strings.TrimSpace(line), "type:"); ok {
				if v := strings.TrimSpace(t); v == "virtual-machine" || v == "container" {
					typ = v
				}
			}
		}
		return typ, nil
	}
	return "", bad("index.yaml not found")
}

// postBackup uploads a backup tarball to the Incus import API.
func (b *Backend) postBackup(ctx context.Context, name string, f *os.File, size int64) error {
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, "http://incus/1.0/instances", f)
	if err != nil {
		return err
	}
	req.ContentLength = size
	req.Header.Set("Content-Type", "application/octet-stream")
	req.Header.Set("X-Incus-name", name)
	resp, err := b.http.Do(req)
	if err != nil {
		return err
	}
	defer resp.Body.Close()
	var env envelope
	if err := json.NewDecoder(io.LimitReader(resp.Body, 1<<20)).Decode(&env); err != nil {
		return fmt.Errorf("incus import: %s", resp.Status)
	}
	if resp.StatusCode >= 400 || env.Type == "error" {
		return &statusError{resp.StatusCode, "incus import: " + env.Error}
	}
	if env.Type == "async" {
		_, err = b.waitOperation(ctx, env.Operation)
	}
	return err
}

// cellDevices are the devices of a project container: root disk and the
// filtered, port-isolated NIC on the cell bridge.
func (b *Backend) cellDevices(ip string, lim ops.Limits) map[string]map[string]string {
	nic := map[string]string{"type": "nic", "network": b.Network, "name": "eth0", "ipv4.address": ip, "security.port_isolation": "true"}
	for k, v := range nicFilters {
		nic[k] = v
	}
	return map[string]map[string]string{
		"root": {"type": "disk", "path": "/", "pool": b.Pool, "size": fmt.Sprintf("%dGiB", lim.DiskGB)},
		"eth0": nic,
	}
}

// clearedConfig blanks what of a source cell must not carry over to a copy:
// deletion/quarantine marks, snapshot labels and protections.
func clearedConfig(src map[string]string) map[string]string {
	out := map[string]string{keyPurge: "", keyQuar: "", keyTemp: ""}
	for k := range src {
		if strings.HasPrefix(k, keyLabelPre) || strings.HasPrefix(k, keyProtPre) {
			out[k] = ""
		}
	}
	return out
}

// CellImport pulls an export from the source node and creates the cell.
func (b *Backend) CellImport(ctx context.Context, a ops.ImportArgs) (ops.Cell, error) {
	if _, err := b.instance(ctx, a.Name); err == nil {
		return ops.Cell{}, ops.Errorf(ops.CodeCellExists, "cell '%s' already exists", a.Name)
	} else if oe, ok := err.(*ops.Error); !ok || oe.Code != ops.CodeCellNotFound {
		return ops.Cell{}, err
	}
	dir, err := b.exportDir()
	if err != nil {
		return ops.Cell{}, err
	}
	b.sweepExports(dir)
	f, err := os.CreateTemp(dir, "import-*.part")
	if err != nil {
		return ops.Cell{}, err
	}
	defer os.Remove(f.Name())
	defer f.Close()
	if err := transfer.FetchTo(ctx, a.From, &http.Client{Timeout: 30 * time.Minute}, f, b.exportLimit()); err != nil {
		return ops.Cell{}, err
	}
	size, err := f.Seek(0, io.SeekCurrent)
	if err != nil {
		return ops.Cell{}, err
	}
	if _, err := f.Seek(0, io.SeekStart); err != nil {
		return ops.Cell{}, err
	}
	typ, err := validateBackupTar(f)
	if err != nil {
		return ops.Cell{}, err
	}
	if (typ == "virtual-machine") != (a.Isolation != "standard") {
		return ops.Cell{}, ops.Errorf(ops.CodeArgsInvalid, "the export is a %s but isolation '%s' was requested", typ, a.Isolation)
	}
	if _, err := f.Seek(0, io.SeekStart); err != nil {
		return ops.Cell{}, err
	}
	ip, err := b.allocIP(ctx)
	if err != nil {
		return ops.Cell{}, err
	}
	if err := b.postBackup(ctx, a.Name, f, size); err != nil {
		return ops.Cell{}, err
	}
	in, err := b.instance(ctx, a.Name)
	if err != nil {
		return ops.Cell{}, err
	}
	cfg := clearedConfig(in.Config)
	for k, v := range map[string]string{
		keyIsol: a.Isolation, keyCellName: a.Label, keyIP: ip, keyEgress: "", "boot.autostart": "true", keyAutoPrio: "10", keyAutoDelay: "1",
		"limits.cpu": strconv.Itoa(a.Limits.CPU), "limits.memory": fmt.Sprintf("%dMiB", a.Limits.MemoryMB),
		"security.idmap.isolated": "true", "security.guestapi": "false",
	} {
		cfg[k] = v
	}
	if err := b.do(ctx, http.MethodPatch, "/1.0/instances/"+url.PathEscape(a.Name), map[string]any{"config": cfg, "devices": b.cellDevices(ip, a.Limits)}, nil); err != nil {
		_ = b.deleteInstance(context.WithoutCancel(ctx), a.Name) // never leave a half-labelled cell
		return ops.Cell{}, err
	}
	return b.CellStart(ctx, ops.CellRef{Name: a.Name})
}

// CellClone creates a new cell from a snapshot of another one (Incus copy
// from "<cell>/<snapshot>"). The copy gets its own address, label, limits and
// the isolation marker; deletion marks and snapshot labels of the source do
// not carry over. Secrets are not part of a clone: the service environment
// files are removed, and without copyData the database services (their data
// directories) are dropped. The copy is started when it is ready.
func (b *Backend) CellClone(ctx context.Context, a ops.CellCloneArgs) (ops.Cell, error) {
	src, err := b.instance(ctx, a.From.Cell)
	if err != nil {
		return ops.Cell{}, err
	}
	if err := b.refuseWithServices(src, "the clone"); err != nil {
		return ops.Cell{}, err
	}
	if err := b.checkSnapshot(ctx, ops.SnapshotRef{Cell: a.From.Cell, ID: a.From.SnapshotID}); err != nil {
		return ops.Cell{}, err
	}
	if _, err := b.instance(ctx, a.Name); err == nil {
		return ops.Cell{}, ops.Errorf(ops.CodeCellExists, "cell '%s' already exists", a.Name)
	} else if oe, ok := err.(*ops.Error); !ok || oe.Code != ops.CodeCellNotFound {
		return ops.Cell{}, err
	}
	if src.Type == "virtual-machine" || src.Config[keyIsol] == "" {
		return ops.Cell{}, ops.Errorf(ops.CodeArgsInvalid, "only project containers can be cloned")
	}
	lim := src.cell().Limits
	if a.Limits != nil {
		lim = *a.Limits
	}
	ip, err := b.allocIP(ctx)
	if err != nil {
		return ops.Cell{}, err
	}
	cfg := clearedConfig(src.Config)
	for k, v := range map[string]string{
		keyCellName: a.Label, keyIP: ip, keyIsol: src.Config[keyIsol], "boot.autostart": "true", keyAutoPrio: "10", keyAutoDelay: "1",
		"limits.cpu": strconv.Itoa(lim.CPU), "limits.memory": fmt.Sprintf("%dMiB", lim.MemoryMB),
	} {
		cfg[k] = v
	}
	if err := b.copyInstance(ctx, a.From.Cell+"/"+a.From.SnapshotID, a.Name, cfg, b.cellDevices(ip, lim)); err != nil {
		return ops.Cell{}, err
	}
	fail := func(err error) (ops.Cell, error) {
		_ = b.deleteInstance(context.WithoutCancel(ctx), a.Name)
		return ops.Cell{}, err
	}
	if _, err := b.CellStart(ctx, ops.CellRef{Name: a.Name}); err != nil {
		return fail(err)
	}
	if b.test(ctx, a.Name, "-d", envDir) {
		if _, err := b.run(ctx, a.Name, []string{"/usr/bin/find", envDir, "-mindepth", "1", "-type", "f", "-delete"}, execOpts{}); err != nil {
			return fail(err)
		}
	}
	if !a.CopyData {
		in, err := b.instance(ctx, a.Name)
		if err != nil {
			return fail(err)
		}
		for k := range in.Config {
			svc, ok := strings.CutPrefix(k, keySvcPre)
			if !ok {
				continue
			}
			if dm, isDB := b.loadDbMeta(in, svc); isDB {
				// the copy has just booted: the engine (a systemd unit) is often not listening yet, and the drop would die with
				// "ERROR 2002 Can't connect to local server through socket" (real host, KIWI clone)
				b.waitDbReady(ctx, a.Name, dm.Engine)
				if _, err := b.DatabaseDelete(ctx, ops.ServiceRef{Cell: a.Name, Service: svc}); err != nil {
					return fail(err)
				}
			}
		}
	}
	in, err := b.instance(ctx, a.Name)
	if err != nil {
		return ops.Cell{}, err
	}
	return in.cell(), nil
}

// dbReadyMax bounds the wait for a database engine to accept connections after a cell has been (re)started.
const dbReadyMax = 30 * time.Second

// waitDbReady polls until the engine of the cell answers (mariadb: mysqladmin ping, postgres: pg_isready) or dbReadyMax
// has passed. It never fails: when the engine does not come up, the following statement reports the real error.
func (b *Backend) waitDbReady(ctx context.Context, cell, engine string) bool {
	argv := []string{"/usr/bin/mysqladmin", "ping"}
	if engine == "postgres" {
		argv = []string{"/usr/bin/pg_isready", "-q"}
	}
	return waitFor(ctx, dbReadyMax, b.poll, func() bool {
		r, err := b.exec(ctx, cell, argv, execOpts{})
		return err == nil && r.Code == 0
	})
}
