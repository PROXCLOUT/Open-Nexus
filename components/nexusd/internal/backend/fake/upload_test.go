package fake

import (
	"archive/zip"
	"bytes"
	"io/fs"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

const upZip = "0123456789abcdef01234567.zip"

func zipOf(t *testing.T, files map[string]string, links map[string]string) []byte {
	t.Helper()
	var buf bytes.Buffer
	w := zip.NewWriter(&buf)
	for n, c := range files {
		f, _ := w.Create(n)
		f.Write([]byte(c))
	}
	for n, target := range links {
		h := &zip.FileHeader{Name: n}
		h.SetMode(fs.ModeSymlink | 0o777)
		f, _ := w.CreateHeader(h)
		f.Write([]byte(target))
	}
	w.Close()
	return buf.Bytes()
}

func stage(t *testing.T, b *Backend, data []byte) {
	t.Helper()
	tk, err := b.WorkloadUploadPrepare(ctx, ops.UploadPrepareArgs{Cell: cellA, Service: svcWeb, Name: upZip, MaxBytes: 1 << 20})
	if err != nil {
		t.Fatal(err)
	}
	if n, err := b.FileUpload(ctx, tk.Ticket, bytes.NewReader(data)); err != nil || n != int64(len(data)) {
		t.Fatalf("%d %v", n, err)
	}
}

func uploadDeploy(start []string) ops.DeployArgs {
	port := 3000
	return ops.DeployArgs{Cell: cellA, Service: svcWeb, Kind: "app", Runtime: "node", Port: &port,
		Source: &ops.Source{Upload: &ops.UploadSource{Name: upZip}},
		Node:   &ops.NodeDeploy{Version: "22", PackageManager: "npm", NodeEnv: "production", WorkingDirectory: ".", StartCommand: start}}
}

func TestUploadFlowInspectAndDeploy(t *testing.T) {
	b := newBackend(t)
	stage(t, b, zipOf(t, map[string]string{"g/apps/server/dist/server.mjs": "x", "g/package.json": `{"engines":{"node":">=22"}}`}, nil))
	r, err := b.WorkloadUploadInspect(ctx, ops.UploadInspectArgs{Cell: cellA, Service: svcWeb, Name: upZip})
	if err != nil || strings.Join(r.Start, " ") != "node apps/server/dist/server.mjs" || r.NodeHint != "22" || r.StripPrefix != "g" {
		t.Fatalf("%+v %v", r, err)
	}
	res, err := b.WorkloadDeploy(ctx, uploadDeploy(nil))
	if err != nil || res.Outcome != "switched" {
		t.Fatalf("%+v %v", res, err)
	}
	if _, err := b.WorkloadUploadInspect(ctx, ops.UploadInspectArgs{Cell: cellA, Service: svcWeb, Name: upZip}); code(err) != ops.CodeUploadMissing {
		t.Fatalf("the staged archive is consumed by the deploy: %v", err)
	}
}

func TestUploadRefusals(t *testing.T) {
	b := newBackend(t)
	stage(t, b, zipOf(t, map[string]string{"a.txt": "x"}, map[string]string{"l": "/etc/passwd"}))
	if _, err := b.WorkloadDeploy(ctx, uploadDeploy([]string{"node", "a.js"})); code(err) != ops.CodeFilesArchiveUnsafe {
		t.Fatalf("symlink: %v", err)
	}
	stage(t, b, zipOf(t, map[string]string{"README.md": "x"}, nil))
	if _, err := b.WorkloadDeploy(ctx, uploadDeploy(nil)); code(err) != ops.CodeNodeStartUndetected {
		t.Fatalf("no start: %v", err)
	}
	if _, err := b.WorkloadUploadPrepare(ctx, ops.UploadPrepareArgs{Cell: cellA, Service: svcWeb, Name: "../x.zip", MaxBytes: 1}); err == nil {
		t.Error("name is validated by the op, not by the backend; the backend must still not write outside")
	}
}
