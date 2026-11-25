package incus

import (
	"archive/tar"
	"bytes"
	"compress/gzip"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

func exportFixture(t *testing.T) (*mockIncus, *Backend, ops.Snapshot) {
	t.Helper()
	m, b := newMock(t)
	b.ExportDir = filepath.Join(b.NodeDir, "exp")
	createCell(t, b, cellA)
	snap, err := b.SnapshotCreate(context.Background(), ops.SnapshotCreateArgs{Cell: cellA, Label: "backup"})
	if err != nil {
		t.Fatal(err)
	}
	return m, b, snap
}

// serveExports offers OpenExportStream the way the api layer does.
func serveExports(t *testing.T, b *Backend) *httptest.Server {
	t.Helper()
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		rc, size, err := b.OpenExportStream(strings.TrimPrefix(r.URL.Path, "/v1/exports/"), r.Header.Get("X-Nexus-Transfer-Token"))
		if err != nil {
			code := http.StatusNotFound
			if oe, ok := err.(*ops.Error); ok && oe.Code == ops.CodeInvalidTransfer {
				code = http.StatusUnauthorized
			}
			w.WriteHeader(code)
			return
		}
		defer rc.Close()
		w.Header().Set("Content-Length", strconv.FormatInt(size, 10))
		io.Copy(w, rc)
	}))
	t.Cleanup(srv.Close)
	return srv
}

func sha256hex(b []byte) string {
	h := sha256.Sum256(b)
	return hex.EncodeToString(h[:])
}

func TestCellExportStreamsToFileWithHash(t *testing.T) {
	m, b, snap := exportFixture(t)
	ctx := context.Background()
	res, err := b.CellExport(ctx, ops.ExportArgs{Name: cellA, SnapshotID: snap.ID})
	if err != nil {
		t.Fatal(err)
	}
	data := m.backups[m.backupPOS[0]]
	if res.SizeBytes != int64(len(data)) || len(res.SHA256) != 64 || !strings.HasPrefix(res.TransferToken, "nxxt_") {
		t.Fatalf("%+v", res)
	}
	file := filepath.Join(b.ExportDir, res.ExportID+".tar.gz")
	st, err := os.Stat(file)
	if err != nil || st.Mode().Perm() != 0o600 {
		t.Fatalf("export file: %v %v", st, err)
	}
	if d, _ := os.Stat(b.ExportDir); d.Mode().Perm() != 0o700 {
		t.Fatalf("directory mode %v", d.Mode())
	}
	// the helper copy came from the snapshot, is not a cell and is gone again
	if len(m.instances) != 1 {
		t.Fatalf("helper instance left behind: %v", len(m.instances))
	}
	cp := m.posts[len(m.posts)-1]
	src := cp["source"].(map[string]any)
	if src["type"] != "copy" || src["source"] != cellA+"/"+snap.ID {
		t.Fatalf("copy source: %v", src)
	}
	cfg := cp["config"].(map[string]any)
	if cfg[keyIsol] != "" || cfg[keyTemp] != "export" || cfg["boot.autostart"] != "false" {
		t.Fatalf("helper config: %v", cfg)
	}
	// the token is checked, the export is single use
	if _, _, err := b.OpenExportStream(res.ExportID, "nxxt_wrong"); err == nil || err.(*ops.Error).Code != ops.CodeInvalidTransfer {
		t.Fatalf("wrong token: %v", err)
	}
	if _, _, err := b.OpenExportStream("../../etc/passwd", res.TransferToken); err == nil || err.(*ops.Error).Code != ops.CodeExportNotFound {
		t.Fatalf("path id: %v", err)
	}
	rc, size, err := b.OpenExportStream(res.ExportID, res.TransferToken)
	if err != nil || size != res.SizeBytes {
		t.Fatal(err)
	}
	got, _ := io.ReadAll(rc)
	rc.Close()
	if !bytes.Equal(got, data) {
		t.Fatal("stream differs")
	}
	if _, _, err := b.OpenExportStream(res.ExportID, res.TransferToken); err == nil || err.(*ops.Error).Code != ops.CodeExportNotFound {
		t.Fatalf("replay: %v", err)
	}
	if _, err := os.Stat(file); err == nil {
		t.Fatal("file must be removed after a complete transfer")
	}
}

func TestCellExportUnknownSnapshotAndSizeLimit(t *testing.T) {
	m, b, snap := exportFixture(t)
	ctx := context.Background()
	if _, err := b.CellExport(ctx, ops.ExportArgs{Name: cellA, SnapshotID: "snap-deadbeef"}); err == nil || err.(*ops.Error).Code != ops.CodeSnapshotNotFound {
		t.Fatalf("unknown snapshot: %v", err)
	}
	b.ExportMaxBytes = 10
	if _, err := b.CellExport(ctx, ops.ExportArgs{Name: cellA, SnapshotID: snap.ID}); err == nil {
		t.Fatal("limit not enforced")
	}
	files, _ := os.ReadDir(b.ExportDir)
	if len(files) != 0 || len(m.instances) != 1 {
		t.Fatalf("leftovers: %v files, %d instances", len(files), len(m.instances))
	}
}

func TestExportRetentionSweep(t *testing.T) {
	_, b, snap := exportFixture(t)
	ctx := context.Background()
	first, err := b.CellExport(ctx, ops.ExportArgs{Name: cellA, SnapshotID: snap.ID})
	if err != nil {
		t.Fatal(err)
	}
	// make it expire
	mp := filepath.Join(b.ExportDir, first.ExportID+".json")
	meta, _ := loadExportMeta(b.ExportDir, first.ExportID)
	meta.Expires = time.Now().Add(-time.Minute).UTC().Format(time.RFC3339)
	data, _ := json.Marshal(meta)
	os.WriteFile(mp, data, 0o600)
	os.WriteFile(filepath.Join(b.ExportDir, "exp-orphan.tar.gz"), []byte("x"), 0o600)
	if _, _, err := b.OpenExportStream(first.ExportID, first.TransferToken); err == nil || err.(*ops.Error).Code != ops.CodeExportNotFound {
		t.Fatalf("expired: %v", err)
	}
	if left, _ := os.ReadDir(b.ExportDir); len(left) != 0 {
		t.Fatalf("expired files and orphans must be removed: %v", left)
	}
	// total quota: the oldest export goes first
	b.ExportMaxTotal = 1500
	var ids []string
	for i := 0; i < 3; i++ {
		r, err := b.CellExport(ctx, ops.ExportArgs{Name: cellA, SnapshotID: snap.ID})
		if err != nil {
			t.Fatal(err)
		}
		ids = append(ids, r.ExportID)
		b.ExportMaxTotal = r.SizeBytes*2 + 10
	}
	b.sweepExports(b.ExportDir)
	var kept int
	for _, id := range ids {
		if _, err := os.Stat(filepath.Join(b.ExportDir, id+".json")); err == nil {
			kept++
		}
	}
	if kept != 2 {
		t.Fatalf("quota keeps 2 exports, kept %d", kept)
	}
}

func TestCellImportRoundTrip(t *testing.T) {
	m, b, snap := exportFixture(t)
	ctx := context.Background()
	res, err := b.CellExport(ctx, ops.ExportArgs{Name: cellA, SnapshotID: snap.ID})
	if err != nil {
		t.Fatal(err)
	}
	srv := serveExports(t, b)
	m.importCfg = map[string]string{keyProtPre + "snap-1": "2030-01-01T00:00:00Z"}
	c, err := b.CellImport(ctx, ops.ImportArgs{
		Name: cellB, Label: "Kopie", Isolation: "standard", Limits: lim,
		From: ops.ImportFrom{Address: strings.TrimPrefix(srv.URL, "http://"), ExportID: res.ExportID, TransferToken: res.TransferToken, SHA256: res.SHA256},
	})
	if err != nil {
		t.Fatal(err)
	}
	if c.Name != cellB || c.State != "running" || c.Label != "Kopie" || c.Isolation != "standard" {
		t.Fatalf("%+v", c)
	}
	cfg := m.instances[cellB]["config"].(map[string]string)
	if cfg[keyPurge] != "" || cfg[keyProtPre+"snap-1"] != "" || cfg[keyIP] == "10.77.0.99" || cfg[keyIP] == "" {
		t.Fatalf("source marks must not carry over: %v", cfg)
	}
	nic := m.instances[cellB]["expanded_devices"].(map[string]any)["eth0"].(map[string]string)
	if nic["ipv4.address"] != cfg[keyIP] || nic["security.port_isolation"] != "true" || nic["security.mac_filtering"] != "true" {
		t.Fatalf("nic: %v", nic)
	}
	if !bytes.Equal(m.imported, m.backups[m.backupPOS[0]]) {
		t.Fatal("the uploaded body differs from the export")
	}
	// importing over an existing name is refused before anything is fetched
	if _, err := b.CellImport(ctx, ops.ImportArgs{Name: cellB, Label: "x", Isolation: "standard", Limits: lim, From: ops.ImportFrom{Address: "127.0.0.1:1", ExportID: "exp-x", TransferToken: "nxxt_x", SHA256: res.SHA256}}); err == nil || err.(*ops.Error).Code != ops.CodeCellExists {
		t.Fatalf("existing: %v", err)
	}
}

func TestCellImportRejectsBadStreams(t *testing.T) {
	_, b := newMock(t)
	b.ExportDir = filepath.Join(b.NodeDir, "exp")
	ctx := context.Background()
	var body []byte
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) { w.Write(body) }))
	t.Cleanup(srv.Close)
	args := func() ops.ImportArgs {
		sum := sha256hex(body)
		return ops.ImportArgs{Name: cellB, Label: "x", Isolation: "standard", Limits: lim,
			From: ops.ImportFrom{Address: strings.TrimPrefix(srv.URL, "http://"), ExportID: "exp-abc123", TransferToken: "nxxt_abc", SHA256: sum}}
	}
	tarOf := func(name string, typ string) []byte {
		var buf bytes.Buffer
		gz := gzip.NewWriter(&buf)
		tw := tar.NewWriter(gz)
		idx := []byte("name: x\ncontainer:\n  type: " + typ + "\n")
		tw.WriteHeader(&tar.Header{Name: name, Mode: 0o644, Size: int64(len(idx))})
		tw.Write(idx)
		tw.Close()
		gz.Close()
		return buf.Bytes()
	}
	cases := map[string][]byte{
		"not gzip":       []byte("plain text"),
		"dotdot":         tarOf("backup/../../etc/cron.d/x", "container"),
		"outside backup": tarOf("etc/passwd", "container"),
		"no index":       tarOf("backup/other", "container"),
		"vm vs standard": tarOf("backup/index.yaml", "virtual-machine"),
	}
	for name, c := range cases {
		body = c
		if _, err := b.CellImport(ctx, args()); err == nil {
			t.Errorf("%s: accepted", name)
		}
	}
	// hash mismatch
	body = tarOf("backup/index.yaml", "container")
	a := args()
	a.From.SHA256 = strings.Repeat("0", 64)
	if _, err := b.CellImport(ctx, a); err == nil {
		t.Error("hash mismatch accepted")
	}
	if left, _ := filepath.Glob(filepath.Join(b.ExportDir, "import-*")); len(left) != 0 {
		t.Errorf("temporary files left: %v", left)
	}
}

func TestCellCloneFromSnapshot(t *testing.T) {
	m, b, snap := exportFixture(t)
	ctx := context.Background()
	src := m.instances[cellA]["config"].(map[string]string)
	src[keyPurge] = "x"
	src[keyLabelPre+snap.ID] = "backup"
	src[keyEgress] = `{"mode":"strict","allow":["a.example.com:443"]}`
	src[svcKey("s-db")] = mustJSON(dbMeta{Kind: "database", Engine: "mariadb", Database: "d", Username: "u", Units: []string{"mariadb.service"}, DataDir: "/var/lib/nexus-db/s-db"})
	m.exec = func(argv []string) (int, string) {
		if argv[0] == "/usr/bin/test" && argv[2] == envDir {
			return 0, ""
		}
		return 0, ""
	}
	c, err := b.CellClone(ctx, ops.CellCloneArgs{Name: cellB, Label: "Staging", From: struct {
		Cell       string `json:"cell"`
		SnapshotID string `json:"snapshotId"`
	}{cellA, snap.ID}})
	if err != nil {
		t.Fatal(err)
	}
	if c.Name != cellB || c.Label != "Staging" || c.State != "running" || c.Isolation != "standard" {
		t.Fatalf("%+v", c)
	}
	cfg := m.instances[cellB]["config"].(map[string]string)
	if cfg[keyPurge] != "" || cfg[keyLabelPre+snap.ID] != "" || cfg[keyIP] == "" || cfg[keyIP] == src[keyIP] {
		t.Fatalf("config: %v", cfg)
	}
	if cfg[svcKey("s-db")] != "" {
		t.Fatalf("database service must be dropped without copyData: %v", cfg[svcKey("s-db")])
	}
	if !m.saw("find " + envDir + " -mindepth 1 -type f -delete") {
		t.Fatalf("secrets (env files) must be removed: %v", m.execLog())
	}
	if _, err := b.CellClone(ctx, ops.CellCloneArgs{Name: cellB, Label: "x", From: struct {
		Cell       string `json:"cell"`
		SnapshotID string `json:"snapshotId"`
	}{cellA, snap.ID}}); err == nil || err.(*ops.Error).Code != ops.CodeCellExists {
		t.Fatalf("existing: %v", err)
	}
	if _, err := b.CellClone(ctx, ops.CellCloneArgs{Name: "c-01h00000000000000000000009", Label: "x", From: struct {
		Cell       string `json:"cell"`
		SnapshotID string `json:"snapshotId"`
	}{cellA, "snap-00000000"}}); err == nil || err.(*ops.Error).Code != ops.CodeSnapshotNotFound {
		t.Fatalf("unknown snapshot: %v", err)
	}
}
