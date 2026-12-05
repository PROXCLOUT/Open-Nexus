package registry

import (
	"context"
	"crypto/tls"
	"encoding/json"
	"fmt"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// fakeRegistry is an https registry (httptest, no real network) serving one image. No test here touches the network.
type fakeRegistry struct {
	srv                  *httptest.Server
	index                []byte
	manifest, config     []byte
	manifestD, configD   string
	indexD               string
	needToken            bool
	realm                string // overrides the realm of the challenge
	blobRedirect         string // if set, the config blob redirects there
	hits                 int
	tamper               bool // serves other manifest bytes than the digest says
	bigManifest          bool
	layerSize            int64
	layers               int
	arch                 string
	configJSON           string
	tokenHits, blobsSeen int
}

func newFake(t *testing.T) *fakeRegistry {
	f := &fakeRegistry{layerSize: 1000, layers: 2, arch: "amd64"}
	f.build()
	f.srv = httptest.NewTLSServer(http.HandlerFunc(f.serve))
	t.Cleanup(f.srv.Close)
	return f
}

func (f *fakeRegistry) build() {
	cfg := f.configJSON
	if cfg == "" {
		cfg = fmt.Sprintf(`{"architecture":%q,"os":"linux","config":{"User":"1000","Entrypoint":["/run.sh"],"Cmd":["--x"],"Env":["A=b"],"ExposedPorts":{"8443/tcp":{}},"Volumes":{"/data":{}},"Labels":{"k":"v"}}}`, f.arch)
	}
	f.config = []byte(cfg)
	f.configD = sum(f.config)
	var layers []map[string]any
	for i := 0; i < f.layers; i++ {
		layers = append(layers, map[string]any{"mediaType": "application/vnd.oci.image.layer.v1.tar+gzip", "digest": "sha256:" + strings.Repeat(fmt.Sprintf("%x", i%16), 64), "size": f.layerSize})
	}
	f.manifest, _ = json.Marshal(map[string]any{"schemaVersion": 2, "mediaType": "application/vnd.oci.image.manifest.v1+json",
		"config": map[string]any{"mediaType": "application/vnd.oci.image.config.v1+json", "digest": f.configD, "size": len(f.config)}, "layers": layers})
	f.manifestD = sum(f.manifest)
	f.index, _ = json.Marshal(map[string]any{"schemaVersion": 2, "mediaType": "application/vnd.oci.image.index.v1+json", "manifests": []map[string]any{
		{"digest": "sha256:" + strings.Repeat("e", 64), "size": 1, "platform": map[string]string{"os": "linux", "architecture": "s390x"}},
		{"digest": f.manifestD, "size": len(f.manifest), "platform": map[string]string{"os": "linux", "architecture": "amd64"}},
	}})
	f.indexD = sum(f.index)
}

func (f *fakeRegistry) serve(w http.ResponseWriter, r *http.Request) {
	f.hits++
	if r.URL.Path == "/token" {
		f.tokenHits++
		if r.URL.Query().Get("scope") != "repository:team/app:pull" {
			http.Error(w, "scope", 400)
			return
		}
		fmt.Fprint(w, `{"token":"t0k3n"}`)
		return
	}
	if f.needToken && r.Header.Get("Authorization") != "Bearer t0k3n" {
		realm := f.realm
		if realm == "" {
			realm = f.srv.URL + "/token"
		}
		w.Header().Set("Www-Authenticate", fmt.Sprintf(`Bearer realm=%q,service="registry.test",scope="repository:evil:push"`, realm))
		w.WriteHeader(401)
		return
	}
	switch {
	case strings.HasSuffix(r.URL.Path, "/manifests/latest"), strings.HasSuffix(r.URL.Path, "/manifests/"+f.indexD):
		w.Header().Set("Docker-Content-Digest", f.indexD)
		w.Write(f.index)
	case strings.HasSuffix(r.URL.Path, "/manifests/"+f.manifestD):
		if f.bigManifest {
			w.Write(make([]byte, 5<<20))
			return
		}
		if f.tamper {
			w.Write([]byte(`{"schemaVersion":2}`))
			return
		}
		w.Write(f.manifest)
	case strings.Contains(r.URL.Path, "/blobs/"+f.configD):
		f.blobsSeen++
		if f.blobRedirect != "" && r.URL.Query().Get("r") == "" {
			http.Redirect(w, r, f.blobRedirect, http.StatusFound)
			return
		}
		w.Write(f.config)
	default:
		http.NotFound(w, r)
	}
}

func (f *fakeRegistry) client(t *testing.T) *Client {
	c := New([]string{"registry.test"})
	pool := f.srv.Client().Transport.(*http.Transport).TLSClientConfig.RootCAs
	c.tr = &http.Transport{TLSClientConfig: &tls.Config{RootCAs: pool}, DisableKeepAlives: true} // the test server lives on loopback
	c.endpoints = map[string]string{"registry.test": f.srv.URL}
	c.extraHosts = map[string]bool{"127.0.0.1": true}
	return c
}

func ref(tag, digest string) ops.ImageRef {
	return ops.ImageRef{Registry: "registry.test", Repo: "team/app", Tag: tag, Digest: digest}
}

func code(err error) string {
	if oe, ok := err.(*ops.Error); ok {
		return oe.Code
	}
	return fmt.Sprint(err)
}

func TestResolveTagThroughIndexAndBearer(t *testing.T) {
	f := newFake(t)
	f.needToken = true
	img, err := f.client(t).Resolve(context.Background(), ref("latest", ""))
	if err != nil {
		t.Fatal(err)
	}
	if img.Ref.Digest != f.indexD || img.OS != "linux" || img.Arch != "amd64" || img.User != "1000" || img.Layers != 2 ||
		img.Compressed != 2000+int64(len(f.config)) || len(img.ExposedPorts) != 1 || img.Volumes[0] != "/data" || img.Entrypoint[0] != "/run.sh" {
		t.Fatalf("image: %+v", img)
	}
	if f.tokenHits != 1 {
		t.Errorf("the anonymous token is fetched once, got %d", f.tokenHits)
	}
}

func TestRegistryOutsideAllowlistRefusedBeforeAnyRequest(t *testing.T) {
	f := newFake(t)
	c := f.client(t)
	_, err := c.Resolve(context.Background(), ops.ImageRef{Registry: "evil.example.net", Repo: "a/b", Tag: "latest"})
	if code(err) != ops.CodeImageRegistryForbidden || f.hits != 0 {
		t.Fatalf("%v hits=%d", err, f.hits)
	}
}

func TestTokenRealmOutsideTheRegistryRefused(t *testing.T) {
	f := newFake(t)
	f.needToken, f.realm = true, "https://evil.example.net/token"
	if _, err := f.client(t).Resolve(context.Background(), ref("latest", "")); code(err) != ops.CodeImageRegistryForbidden {
		t.Fatalf("a realm on another host: %v", err)
	}
	f.realm = "http://127.0.0.1/token"
	if _, err := f.client(t).Resolve(context.Background(), ref("latest", "")); code(err) != ops.CodeImageRegistryForbidden {
		t.Fatalf("a plain http realm: %v", err)
	}
}

func TestRedirectOutsideTheRegistryHostsRefused(t *testing.T) {
	f := newFake(t)
	f.blobRedirect = "https://evil.example.net/blob"
	if _, err := f.client(t).Resolve(context.Background(), ref("latest", "")); code(err) != ops.CodeImageRegistryForbidden {
		t.Fatalf("%v", err)
	}
	f.blobRedirect = "http://127.0.0.1/blob" // downgrade to http
	if _, err := f.client(t).Resolve(context.Background(), ref("latest", "")); code(err) != ops.CodeImageRegistryForbidden {
		t.Fatalf("%v", err)
	}
	f.blobRedirect = f.srv.URL + "/v2/team/app/blobs/" + f.configD + "?r=1" // inside the registry: fine
	if _, err := f.client(t).Resolve(context.Background(), ref("latest", "")); err != nil {
		t.Fatalf("a redirect inside the registry's hosts is allowed: %v", err)
	}
}

func TestPlainHTTPEndpointRefused(t *testing.T) {
	c := New([]string{"registry.test"})
	c.endpoints = map[string]string{"registry.test": "http://registry.test"}
	if _, err := c.Resolve(context.Background(), ref("latest", "")); code(err) != ops.CodeImagePullFailed {
		t.Fatalf("%v", err)
	}
}

func TestResponseSizeLimit(t *testing.T) {
	f := newFake(t)
	f.bigManifest = true
	if _, err := f.client(t).Resolve(context.Background(), ref("", f.indexD)); code(err) != ops.CodeImagePullFailed {
		t.Fatalf("a manifest over the limit: %v", err)
	}
}

func TestRequestBudget(t *testing.T) {
	f := newFake(t)
	c := f.client(t)
	c.Limits.Requests = 2 // index + manifest; the config blob is the third
	if _, err := c.Resolve(context.Background(), ref("latest", "")); code(err) != ops.CodeImagePullFailed {
		t.Fatalf("%v", err)
	}
}

func TestSizeAndLayerLimitsBeforeThePull(t *testing.T) {
	f := newFake(t)
	f.layerSize = ops.MaxImageCompressedBytes
	f.build()
	if _, err := f.client(t).Resolve(context.Background(), ref("latest", "")); code(err) != ops.CodeImageTooLarge {
		t.Fatalf("compressed size: %v", err)
	}
	f = newFake(t)
	f.layers = ops.MaxImageLayers + 1
	f.build()
	if _, err := f.client(t).Resolve(context.Background(), ref("latest", "")); code(err) != ops.CodeImageTooLarge {
		t.Fatalf("layer count: %v", err)
	}
	if f.blobsSeen != 0 {
		t.Error("the limits are checked before the config blob is read")
	}
}

func TestDigestOfManifestIsVerified(t *testing.T) {
	f := newFake(t)
	f.tamper = true
	if _, err := f.client(t).Resolve(context.Background(), ref("", f.indexD)); code(err) != ops.CodeImageDigestMismatch {
		t.Fatalf("%v", err)
	}
}

func TestPlatformMismatch(t *testing.T) {
	f := newFake(t)
	f.arch = "arm64"
	f.build()
	if _, err := f.client(t).Resolve(context.Background(), ref("latest", "")); code(err) != ops.CodeImageUnsupportedPlatform {
		t.Fatalf("%v", err)
	}
	f = newFake(t)
	c := f.client(t)
	c.arch = "riscv64"
	if _, err := c.Resolve(context.Background(), ref("latest", "")); code(err) != ops.CodeImageUnsupportedPlatform {
		t.Fatalf("no matching entry in the index: %v", err)
	}
}

func TestImageConfigWithControlCharactersRefused(t *testing.T) {
	f := newFake(t)
	f.configJSON = `{"architecture":"amd64","os":"linux","config":{"User":"root","Entrypoint":["/run.sh\u001b[2J"]}}`
	f.build()
	if _, err := f.client(t).Resolve(context.Background(), ref("latest", "")); code(err) != ops.CodeArgsInvalid {
		t.Fatalf("%v", err)
	}
	f = newFake(t)
	f.configJSON = `{"architecture":"amd64","os":"linux","config":{"Labels":{"a":"b\nc"}}}`
	f.build()
	if _, err := f.client(t).Resolve(context.Background(), ref("latest", "")); code(err) != ops.CodeArgsInvalid {
		t.Fatalf("labels: %v", err)
	}
}

func TestNoProxyAndNoInternalAddresses(t *testing.T) {
	t.Setenv("HTTPS_PROXY", "http://127.0.0.1:9")
	if New(ops.DefaultRegistryAllowlist).tr.Proxy != nil {
		t.Fatal("the registry client never uses a proxy")
	}
	for _, a := range []string{"127.0.0.1:443", "10.77.0.2:443", "192.168.1.1:443", "169.254.169.254:80", "100.64.0.1:443", "[::1]:443", "0.0.0.0:443"} {
		if refuseInternal("tcp", a, nil) == nil {
			t.Errorf("%s must be refused at dial time", a)
		}
	}
	if refuseInternal("tcp", "93.184.216.34:443", nil) != nil {
		t.Error("a public address is fine")
	}
}

// BC-11: ranges netip does not call private, IPv4 inside IPv6, NAT64.
func TestNoInternalAddressesBeyondThePrivateRanges(t *testing.T) {
	for _, a := range []string{"0.1.2.3:443", "100.127.255.254:443", "[::ffff:100.64.0.1]:443", "[::ffff:10.0.0.1]:443", "[::ffff:127.0.0.1]:443",
		"198.18.0.1:443", "198.19.255.255:443", "192.0.0.8:443", "240.0.0.1:443", "255.255.255.255:443", "[64:ff9b::a00:1]:443", "[64:ff9b::7f00:1]:443",
		"[fd00::1]:443", "[fe80::1]:443", "[2002:a00:1::1]:443", "224.0.0.1:443", "[::]:443"} {
		if refuseInternal("tcp", a, nil) == nil {
			t.Errorf("%s must be refused at dial time", a)
		}
	}
	for _, a := range []string{"93.184.216.34:443", "[2606:2800:220:1:248:1893:25c8:1946]:443", "[::ffff:93.184.216.34]:443", "1.1.1.1:443"} {
		if err := refuseInternal("tcp", a, nil); err != nil {
			t.Errorf("%s is a public address: %v", a, err)
		}
	}
}

// BC-11: WorkingDir and StopSignal of the image are checked for control characters like the rest of the configuration.
func TestImageWorkingDirAndStopSignalAreChecked(t *testing.T) {
	for _, cfg := range []string{`{"WorkingDir":"/app\u0000x"}`, `{"WorkingDir":"/a\nb"}`, `{"StopSignal":"SIGTERM\u001b[2J"}`} {
		f := newFake(t)
		f.configJSON = `{"architecture":"amd64","os":"linux","config":` + cfg + `}`
		f.build()
		if _, err := f.client(t).Resolve(context.Background(), ref("latest", "")); code(err) != ops.CodeArgsInvalid {
			t.Errorf("%s: %v", cfg, err)
		}
	}
}
