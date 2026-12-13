package stackregistry

import (
	"archive/tar"
	"bytes"
	"compress/gzip"
	"crypto/sha256"
	"crypto/tls"
	"crypto/x509"
	"encoding/hex"
	"encoding/json"
	"io"
	"net/http"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

const tStack = "st-01jabcdefghjkmnpqrstvwxyz0"

func sum(b []byte) string { h := sha256.Sum256(b); return "sha256:" + hex.EncodeToString(h[:]) }

func layerTar(files map[string]string) []byte {
	var b bytes.Buffer
	tw := tar.NewWriter(&b)
	for n, c := range files {
		_ = tw.WriteHeader(&tar.Header{Name: n, Typeflag: tar.TypeReg, Mode: 0o644, Size: int64(len(c))})
		_, _ = io.WriteString(tw, c)
	}
	tw.Close()
	return b.Bytes()
}

func gz(b []byte) []byte {
	var o bytes.Buffer
	w := gzip.NewWriter(&o)
	_, _ = w.Write(b)
	w.Close()
	return o.Bytes()
}

// dockerArchive writes a docker-format archive: layer i is gzip when gzMask[i], else a plain tar.
func dockerArchive(t *testing.T, layers [][]byte, gzMask []bool, mutate func(cfg map[string]any)) string {
	t.Helper()
	var diffs []string
	var files = map[string][]byte{}
	var names []string
	for i, l := range layers {
		diffs = append(diffs, sum(l))
		n := hex.EncodeToString([]byte{byte(i)}) + ".tar"
		data := l
		if gzMask[i] {
			n += ".gz"
			data = gz(l)
		}
		files[n] = data
		names = append(names, n)
	}
	cfg := map[string]any{"architecture": "amd64", "os": "linux",
		"config": map[string]any{"User": "1000", "Entrypoint": []string{"/app/run"}, "Cmd": []string{"--serve"}, "ExposedPorts": map[string]any{"8080/tcp": map[string]any{}}},
		"rootfs": map[string]any{"type": "layers", "diff_ids": diffs}}
	if mutate != nil {
		mutate(cfg)
	}
	cb, _ := json.Marshal(cfg)
	cn := strings.TrimPrefix(sum(cb), "sha256:") + ".json"
	mb, _ := json.Marshal([]map[string]any{{"Config": cn, "RepoTags": []string{"x:1"}, "Layers": names}})
	p := filepath.Join(t.TempDir(), "out.tar")
	f, _ := os.Create(p)
	tw := tar.NewWriter(f)
	put := func(n string, b []byte) {
		_ = tw.WriteHeader(&tar.Header{Name: n, Typeflag: tar.TypeReg, Mode: 0o644, Size: int64(len(b))})
		_, _ = tw.Write(b)
	}
	put("manifest.json", mb)
	put(cn, cb)
	for _, n := range names {
		put(n, files[n])
	}
	tw.Close()
	f.Close()
	return p
}

func openStore(t *testing.T) *Store {
	t.Helper()
	s, err := Open(filepath.Join(t.TempDir(), "registry"))
	if err != nil {
		t.Fatal(err)
	}
	return s
}

func TestImportComputesTheDigestFromTheBlobs(t *testing.T) {
	s := openStore(t)
	l1 := layerTar(map[string]string{"app/run": "#!/bin/sh"})
	l2 := layerTar(map[string]string{"etc/x": "y"})
	p := dockerArchive(t, [][]byte{l1, l2}, []bool{false, true}, nil)
	c, err := s.ImportDockerArchive(p, DefaultLimits)
	if err != nil {
		t.Fatal(err)
	}
	// the manifest blob hashes to the digest nexusd reports
	mb, err := os.ReadFile(s.BlobPath(c.Digest))
	if err != nil || sum(mb) != c.Digest {
		t.Fatalf("the digest is not the hash of the manifest: %v", err)
	}
	var m ociManifest
	if err := json.Unmarshal(mb, &m); err != nil || m.MediaType != mtManifest || len(m.Layers) != 2 || m.Config.MediaType != mtConfig {
		t.Fatalf("%+v %v", m, err)
	}
	for i, l := range m.Layers {
		blob, _ := os.ReadFile(s.BlobPath(l.Digest))
		if sum(blob) != l.Digest || int64(len(blob)) != l.Size {
			t.Fatalf("layer %d blob does not match its descriptor", i)
		}
		zr, err := gzip.NewReader(bytes.NewReader(blob))
		if err != nil {
			t.Fatal(err)
		}
		raw, _ := io.ReadAll(zr)
		if sum(raw) != sum([][]byte{l1, l2}[i]) {
			t.Fatalf("layer %d content changed", i)
		}
	}
	if c.Layers != 2 || c.Config.User != "1000" || strings.Join(c.Config.Entrypoint, " ") != "/app/run" || len(c.Config.ExposedPorts) != 1 || c.Unpacked != int64(len(l1)+len(l2)) {
		t.Fatalf("%+v", c)
	}
	// the same archive again gives the same layer digests and manifest (deterministic)
	c2, err := s.ImportDockerArchive(p, DefaultLimits)
	if err != nil || c2.Digest != c.Digest {
		t.Fatalf("not deterministic: %v %v", c2.Digest, err)
	}
}

func TestImportRefusals(t *testing.T) {
	s := openStore(t)
	l := layerTar(map[string]string{"a": "b"})
	code := func(err error) string {
		if oe, ok := err.(*ops.Error); ok {
			return oe.Code
		}
		return ""
	}
	if _, err := s.ImportDockerArchive(dockerArchive(t, [][]byte{l}, []bool{false}, func(c map[string]any) { c["os"] = "windows" }), DefaultLimits); err == nil {
		t.Error("a windows image must be refused")
	}
	if _, err := s.ImportDockerArchive(dockerArchive(t, [][]byte{l}, []bool{false}, func(c map[string]any) {
		c["rootfs"] = map[string]any{"type": "layers", "diff_ids": []string{sum([]byte("other"))}}
	}), DefaultLimits); err == nil || !strings.Contains(err.Error(), "diff_id") {
		t.Errorf("a diff_id that does not match must be refused: %v", err)
	}
	if _, err := s.ImportDockerArchive(dockerArchive(t, [][]byte{l, l, l}, []bool{false, false, false}, nil), Limits{MaxCompressed: 1 << 30, MaxUnpacked: 1 << 30, MaxLayers: 2}); code(err) != ops.CodeImageTooLarge {
		t.Errorf("layers: %v", err)
	}
	big := layerTar(map[string]string{"big": strings.Repeat("A", 100000)})
	if _, err := s.ImportDockerArchive(dockerArchive(t, [][]byte{big}, []bool{false}, nil), Limits{MaxCompressed: 1 << 30, MaxUnpacked: 50000, MaxLayers: 5}); code(err) != ops.CodeImageTooLarge {
		t.Errorf("unpacked: %v", err)
	}
	rnd := make([]byte, 200000)
	for i := range rnd {
		rnd[i] = byte(i*7919 + i/13)
	}
	if _, err := s.ImportDockerArchive(dockerArchive(t, [][]byte{layerTar(map[string]string{"r": string(rnd)})}, []bool{true}, nil), Limits{MaxCompressed: 1000, MaxUnpacked: 1 << 30, MaxLayers: 5}); code(err) != ops.CodeImageTooLarge {
		t.Errorf("compressed: %v", err)
	}
	// not a docker archive
	p := filepath.Join(t.TempDir(), "x.tar")
	f, _ := os.Create(p)
	tar.NewWriter(f).Close()
	f.Close()
	if _, err := s.ImportDockerArchive(p, DefaultLimits); err == nil {
		t.Error("an archive without manifest.json must be refused")
	}
}

func addImage(t *testing.T, s *Store, service string, layers ...string) Image {
	t.Helper()
	var ls [][]byte
	var mask []bool
	for _, l := range layers {
		ls = append(ls, layerTar(map[string]string{"f": l}))
		mask = append(mask, false)
	}
	c, err := s.ImportDockerArchive(dockerArchive(t, ls, mask, nil), DefaultLimits)
	if err != nil {
		t.Fatal(err)
	}
	img := Image{Stack: tStack, Service: service, Commit: strings.Repeat("a", 40), Repo: RepoName(tStack, service), Digest: c.Digest, Key: "k-" + layers[0], Blobs: c.Blobs}
	if err := s.Add(img); err != nil {
		t.Fatal(err)
	}
	return img
}

func TestStoreBindingFindPrune(t *testing.T) {
	s := openStore(t)
	a := addImage(t, s, "app", "one")
	b := addImage(t, s, "app", "two")
	if !s.Has(tStack, a.Digest) || s.Has("st-0000000000000000000000000z", a.Digest) || !s.HasDigest(b.Digest) || s.HasDigest(sum([]byte("x"))) {
		t.Fatal("binding to the stack")
	}
	if im, ok := s.FindBuild(tStack, "app", "k-two"); !ok || im.Digest != b.Digest {
		t.Fatal("a finished build is found by its key")
	}
	if _, ok := s.FindBuild(tStack, "db", "k-two"); ok {
		t.Fatal("another service")
	}
	// the index survives a restart
	s2, err := Open(s.Dir())
	if err != nil || !s2.Has(tStack, b.Digest) {
		t.Fatalf("reopen: %v", err)
	}
	if imgs, _, _ := s.Prune(tStack, map[string]bool{b.Digest: true}); imgs != 0 {
		t.Fatal("an image built a moment ago must survive a prune (a deploy may still need it)")
	}
	s.now = func() time.Time { return time.Now().Add(time.Hour) }
	imgs, blobs, err := s.Prune(tStack, map[string]bool{b.Digest: true})
	if err != nil || imgs != 1 || blobs == 0 {
		t.Fatalf("prune: %d %d %v", imgs, blobs, err)
	}
	if s.Has(tStack, a.Digest) || !s.Has(tStack, b.Digest) {
		t.Fatal("prune kept the wrong image")
	}
	if _, err := os.Stat(s.BlobPath(a.Digest)); err == nil {
		t.Fatal("the manifest blob of the pruned image must be gone")
	}
	for _, bl := range b.Blobs {
		if _, err := os.Stat(s.BlobPath(bl)); err != nil {
			t.Fatalf("a blob of the kept image was removed: %v", err)
		}
	}
	if err := s.DeleteStack(tStack); err != nil || len(s.Images()) != 0 {
		t.Fatalf("delete stack: %v", err)
	}
	if err := s.Add(Image{Stack: "x", Service: "app", Repo: "x/app", Digest: a.Digest}); err == nil {
		t.Fatal("an invalid record must be refused")
	}
}

type testServer struct {
	*Server
	client *http.Client
}

func startServer(t *testing.T, s *Store) testServer {
	t.Helper()
	srv, err := Listen(s, "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { srv.Close() })
	// the client trusts ONLY the certificate nexusd wrote (the certs.d situation)
	pemBytes, err := os.ReadFile(CAPath(s.Dir()))
	if err != nil {
		t.Fatal(err)
	}
	pool := x509.NewCertPool()
	if !pool.AppendCertsFromPEM(pemBytes) {
		t.Fatal("no certificate")
	}
	return testServer{srv, &http.Client{Transport: &http.Transport{TLSClientConfig: &tls.Config{RootCAs: pool, MinVersion: tls.VersionTLS13}}}}
}

func (ts testServer) do(t *testing.T, method, path string) (int, string, http.Header) {
	t.Helper()
	req, _ := http.NewRequest(method, "https://"+ts.Addr+path, strings.NewReader(""))
	resp, err := ts.client.Do(req)
	if err != nil {
		t.Fatal(err)
	}
	defer resp.Body.Close()
	b, _ := io.ReadAll(resp.Body)
	return resp.StatusCode, string(b), resp.Header
}

func TestServerServesBuiltImagesByDigestOnly(t *testing.T) {
	s := openStore(t)
	img := addImage(t, s, "app", "one")
	ts := startServer(t, s)
	repo := "/v2/" + img.Repo

	if code, _, h := ts.do(t, "GET", "/v2/"); code != 200 || h.Get("Docker-Distribution-API-Version") != "registry/2.0" {
		t.Fatalf("ping: %d", code)
	}
	code, body, h := ts.do(t, "GET", repo+"/manifests/"+img.Digest)
	if code != 200 || sum([]byte(body)) != img.Digest || h.Get("Docker-Content-Digest") != img.Digest || h.Get("Content-Type") != mtManifest {
		t.Fatalf("manifest: %d %v", code, h)
	}
	if code, _, _ := ts.do(t, "HEAD", repo+"/manifests/"+img.Digest); code != 200 {
		t.Fatalf("head: %d", code)
	}
	var m ociManifest
	_ = json.Unmarshal([]byte(body), &m)
	for _, d := range []string{m.Config.Digest, m.Layers[0].Digest} {
		code, b, _ := ts.do(t, "GET", repo+"/blobs/"+d)
		if code != 200 || sum([]byte(b)) != d {
			t.Fatalf("blob %s: %d", d, code)
		}
	}
	// refused: a tag, the catalog, the tag list, an unknown digest, another repository, a blob of another repository, writes, a query
	for _, p := range []string{repo + "/manifests/latest", repo + "/manifests/1", "/v2/_catalog", repo + "/tags/list",
		repo + "/manifests/" + sum([]byte("nope")), "/v2/st-0000000000000000000000000z/app/manifests/" + img.Digest, "/v2/library/busybox/manifests/" + img.Digest,
		repo + "/manifests/" + img.Digest + "?x=1", "/v2/../etc/passwd", repo + "/blobs/" + sum([]byte("nope"))} {
		if code, _, _ := ts.do(t, "GET", p); code != 404 {
			t.Errorf("GET %s must be 404, got %d", p, code)
		}
	}
	for _, mth := range []string{"POST", "PUT", "PATCH", "DELETE"} {
		if code, _, _ := ts.do(t, mth, repo+"/blobs/uploads/"); code != http.StatusMethodNotAllowed {
			t.Errorf("%s must be refused, got %d", mth, code)
		}
	}
	// a blob of one repository is not served under another repository name
	other := addImageFor(t, s, "st-02jabcdefghjkmnpqrstvwxyz0", "app", "zzz")
	if code, _, _ := ts.do(t, "GET", "/v2/"+other.Repo+"/blobs/"+img.Blobs[0]); code != 404 {
		t.Errorf("cross repository blob: %d", code)
	}
}

func addImageFor(t *testing.T, s *Store, stack, service, layer string) Image {
	t.Helper()
	c, err := s.ImportDockerArchive(dockerArchive(t, [][]byte{layerTar(map[string]string{"f": layer})}, []bool{false}, nil), DefaultLimits)
	if err != nil {
		t.Fatal(err)
	}
	img := Image{Stack: stack, Service: service, Repo: RepoName(stack, service), Digest: c.Digest, Blobs: c.Blobs, Key: "k"}
	if err := s.Add(img); err != nil {
		t.Fatal(err)
	}
	return img
}

func TestTLSIsSelfSignedForOneLoopbackIPAndRenews(t *testing.T) {
	dir := t.TempDir()
	now := time.Now()
	f, err := EnsureTLS(dir, "127.0.0.1:5810", now)
	if err != nil {
		t.Fatal(err)
	}
	pemBytes, _ := os.ReadFile(f.CA)
	if !certOK(pemBytes, []byte{127, 0, 0, 1}, now) || certOK(pemBytes, []byte{127, 0, 0, 2}, now) || certOK(pemBytes, []byte{127, 0, 0, 1}, now.Add(380*24*time.Hour)) {
		t.Fatal("the certificate is for exactly one IP and must be renewed before it ends")
	}
	if fi, err := os.Stat(f.Key); err != nil || fi.Mode().Perm() != 0o600 {
		t.Fatalf("the key must be 0600: %v %v", fi, err)
	}
	// kept while valid
	if _, err := EnsureTLS(dir, "127.0.0.1:5810", now); err != nil {
		t.Fatal(err)
	}
	again, _ := os.ReadFile(f.CA)
	if !bytes.Equal(again, pemBytes) {
		t.Fatal("a valid certificate is kept")
	}
	// renewed when the address changes or the end is near
	if _, err := EnsureTLS(dir, "127.0.0.2:5810", now); err != nil {
		t.Fatal(err)
	}
	if renewed, _ := os.ReadFile(f.CA); bytes.Equal(renewed, pemBytes) {
		t.Fatal("a certificate for another IP must be replaced")
	}
	for _, bad := range []string{"0.0.0.0:5810", "10.0.0.1:5810", "example.com:5810", "127.0.0.1"} {
		if _, err := EnsureTLS(t.TempDir(), bad, now); err == nil {
			t.Errorf("%s must be refused", bad)
		}
	}
}
