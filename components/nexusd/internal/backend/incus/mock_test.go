package incus

import (
	"archive/tar"
	"bytes"
	"compress/gzip"
	"context"
	"encoding/json"
	"fmt"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/edgebuild"
	"io"
	"net"
	"net/http"
	"net/http/httptest"
	"net/netip"
	"os"
	"path"
	"path/filepath"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/hostexec"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/modblock"
)

// mockIncus is a small stateful imitation of the Incus REST API over a unix
// socket: instances, state, exec with recorded output, files, images,
// snapshots. It is as faithful as the Incus documentation allows; it is not
// Incus (no real host was available while writing this).
type mockIncus struct {
	mu        sync.Mutex
	t         *testing.T
	instances map[string]map[string]any // name -> {name,status,type,config,expanded_devices,created_at}
	posts     []map[string]any          // bodies of POST /1.0/instances
	imagePost int
	imageFP   string // fingerprint a pull resolves to (default fp-debian13-…)
	images    map[string]bool
	files     map[string][]byte // cell + "\x00" + path
	// strictDirs (nil = off): real Incus answers a file push into a missing directory with 404; the directory
	// exists only if listed here or created with `install -d` (key cell + "\x00" + dir)
	strictDirs map[string]bool
	fileHdr    map[string]http.Header
	busy       map[string]bool // cell+"\x00"+path of files that answer "text file busy" to a write until they are deleted
	execs      [][]string
	execOpts   []map[string]any
	snaps      map[string][]string
	outputs    map[string]string
	nextOp     int
	puts       []map[string]any
	startFails func(in map[string]any) string // optional: the error of a start (e.g. a proxy device that cannot listen)
	opm        map[string]any
	states     map[string]map[string]any // GET .../state per instance (metrics)
	poolRes    map[string]any            // GET /1.0/storage-pools/<pool>/resources
	backups    map[string][]byte         // instance + "/" + backup name -> tarball served by .../backups/<n>/export
	backupPOS  []string                  // "<instance>/<name>" in creation order
	imported   []byte                    // body of the last raw import (POST /1.0/instances, octet-stream)
	importCfg  map[string]string
	// exec decides code and stdout for an argv (default: 0, "")
	exec func(argv []string) (int, string)
	// ws serves the exec websockets (/1.0/operations/<id>/websocket); it runs without the mock lock
	ws func(w http.ResponseWriter, r *http.Request)
	// OCI and volumes (ADR-0028): extensions are the API extensions of GET /1.0, serverCfg its config; ociPulls records the bodies
	// of OCI image pulls; ociDigest overrides the digest a pulled image reports; ociSize is its unpacked size
	extensions  []string
	serverCfg   map[string]string
	ociPulls    []map[string]any
	ociDigest   string
	ociSize     int64
	ociUID      string            // oci.uid of instances made from a pulled image (default 1000; "" -> 1000, "x" = not numeric)
	ociID       string            // overrides the id property of a pulled image
	ociNoDigest bool              // a pulled image carries no digest property (only the update source alias)
	imagesVol   map[string]any    // the custom volume behind storage.images_volume ("images"): {name, config}
	poolAfter   map[string]any    // pool resources after an OCI pull (the growth of the used space)
	onDelete    func(name string) // called (under the mock lock) when an instance is deleted
	// onStart is called (under the mock lock) after an instance started: a test plays the job of a throw-away instance by writing
	// m.files and setting in["status"] = "Stopped"
	onStart   func(name string, in map[string]any)
	pullGate  chan struct{} // an OCI pull blocks until it is closed (runs outside the mock lock)
	imageMeta map[string]map[string]any
	volumes   map[string]map[string]any // custom volume name -> {name, config}
	volSnaps  map[string][]string
	console   map[string]string         // instance -> console log
	networks  map[string]map[string]any // managed networks (stack bridges): name -> {name, config}
	netPosts  []map[string]any          // bodies of POST /1.0/networks
	headType  map[string]string         // cell + "\x00" + path -> X-Incus-Type of a HEAD (default "file")
	// sock and caddySock let a test start a second Backend against the same mock (a restart of nexusd)
	sock, caddySock string
}

func newMock(t *testing.T) (*mockIncus, *Backend) {
	t.Helper()
	m := &mockIncus{t: t, instances: map[string]map[string]any{}, images: map[string]bool{}, files: map[string][]byte{},
		fileHdr: map[string]http.Header{}, snaps: map[string][]string{}, outputs: map[string]string{}, opm: map[string]any{}}
	dir, err := os.MkdirTemp("", "nxinc")
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { os.RemoveAll(dir) })
	sock := filepath.Join(dir, "u.sock")
	ln, err := net.Listen("unix", sock)
	if err != nil {
		t.Fatal(err)
	}
	srv := &http.Server{Handler: http.HandlerFunc(m.serve)}
	go srv.Serve(ln)
	t.Cleanup(func() { srv.Close() })

	m.sock, m.caddySock = sock, "unix:"+filepath.Join(dir, "caddy.sock")
	b := New(sock, "unix:"+filepath.Join(dir, "caddy.sock"))
	b.NodeDir = dir
	useBuiltCaddy(t, b, dir)
	// a sound host for kernel.modules_blocked (BC-39): block file complete, nothing loaded, nothing built in, no exception
	var conf strings.Builder
	for _, mod := range modblock.Required(nil) {
		conf.WriteString("install " + mod + " /bin/false\n")
	}
	b.ModprobeBlockPath = filepath.Join(dir, "blocklist.conf")
	b.ProcModulesPath = filepath.Join(dir, "proc-modules")
	b.ModulesBuiltinPath = filepath.Join(dir, "modules.builtin")
	b.KmodExceptionsPath = filepath.Join(dir, "kmod-exceptions")
	for p, c := range map[string]string{b.ModprobeBlockPath: conf.String(), b.ProcModulesPath: "veth 28672 0 - Live 0x0\n", b.ModulesBuiltinPath: "kernel/net/ipv4/tcp.ko\n"} {
		if err := os.WriteFile(p, []byte(c), 0o600); err != nil {
			t.Fatal(err)
		}
	}
	b.CloudflaredDir = filepath.Join(dir, "cloudflared")
	b.Exec = &hostexec.Fake{}
	b.lookup = func(_ context.Context, host string) ([]netip.Addr, error) {
		if host == "api.example.com" {
			return []netip.Addr{netip.MustParseAddr("203.0.113.7")}, nil
		}
		return nil, fmt.Errorf("no such host")
	}
	b.sleep = func(time.Duration) {}
	b.wait, b.poll = 50*time.Millisecond, 5*time.Millisecond
	return m, b
}

// withExpanded is what Incus adds on GET: expanded_config (own keys over the profiles'; the mock has no profile keys unless a test
// sets "expanded_config" itself) and the profile list (nexusd's instances carry none; a test may set "profiles").
func withExpanded(in map[string]any) map[string]any {
	out := map[string]any{}
	for k, v := range in {
		out[k] = v
	}
	if _, ok := out["expanded_config"]; !ok {
		exp := map[string]string{}
		if c, ok := in["config"].(map[string]string); ok {
			for k, v := range c {
				exp[k] = v
			}
		}
		out["expanded_config"] = exp
	}
	if _, ok := out["profiles"]; !ok {
		out["profiles"] = []string{}
	}
	return out
}

func sync_(w http.ResponseWriter, meta any) {
	w.Header().Set("Content-Type", "application/json")
	json.NewEncoder(w).Encode(map[string]any{"type": "sync", "status": "Success", "status_code": 200, "metadata": meta})
}

func fail(w http.ResponseWriter, code int, msg string) {
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(code)
	json.NewEncoder(w).Encode(map[string]any{"type": "error", "error": msg, "error_code": code})
}

func (m *mockIncus) async(w http.ResponseWriter, opMeta any) {
	m.nextOp++
	id := fmt.Sprintf("op%d", m.nextOp)
	m.opMeta(id, opMeta)
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(202)
	json.NewEncoder(w).Encode(map[string]any{"type": "async", "status": "Operation created", "status_code": 100,
		"operation": "/1.0/operations/" + id, "metadata": map[string]any{"id": id, "metadata": opMeta}})
}

func (m *mockIncus) opMeta(id string, meta any) { m.opm[id] = meta }

func (m *mockIncus) serve(w http.ResponseWriter, r *http.Request) {
	if m.ws != nil && strings.HasSuffix(r.URL.Path, "/websocket") {
		m.ws(w, r)
		return
	}
	if g := m.pullGate; g != nil && r.URL.Path == "/1.0/images" && r.Method == "POST" {
		<-g
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	p := r.URL.Path
	switch {
	case p == "/1.0":
		sync_(w, map[string]any{"api_extensions": m.extensions, "config": m.serverCfg})
	case strings.HasPrefix(p, "/1.0/storage-pools/") && strings.Contains(p, "/volumes/custom"):
		m.volumePath(w, r, p)
	case p == "/1.0/networks" || strings.HasPrefix(p, "/1.0/networks/"):
		m.networkPath(w, r, p)
	case strings.HasPrefix(p, "/1.0/operations/") && strings.HasSuffix(p, "/wait"):
		id := strings.TrimSuffix(strings.TrimPrefix(p, "/1.0/operations/"), "/wait")
		meta := m.opm[id]
		sync_(w, map[string]any{"status_code": 200, "metadata": meta})
	case strings.HasPrefix(p, "/1.0/storage-pools/") && strings.HasSuffix(p, "/resources"):
		if m.poolRes == nil {
			fail(w, 404, "Storage pool not found")
			return
		}
		sync_(w, m.poolRes)
	case p == "/1.0/images" && r.Method == "POST":
		m.imagePost++
		fp := "fp-debian13-0123456789abcdef"
		if m.imageFP != "" {
			fp = m.imageFP
		}
		var body map[string]any
		json.NewDecoder(r.Body).Decode(&body)
		if src, _ := body["source"].(map[string]any); src["protocol"] == "oci" {
			m.ociPulls = append(m.ociPulls, body)
			if m.poolAfter != nil {
				m.poolRes = m.poolAfter
			}
			_, digest, _ := strings.Cut(fmt.Sprint(src["alias"]), "@")
			fp = "fp-oci-" + strings.TrimPrefix(digest, "sha256:")[:16]
			if m.ociDigest != "" {
				digest = m.ociDigest
			}
			size := m.ociSize
			if size == 0 {
				size = 100 << 20
			}
			if m.imageMeta == nil {
				m.imageMeta = map[string]map[string]any{}
			}
			repo, _, _ := strings.Cut(fmt.Sprint(src["alias"]), "@")
			props := map[string]string{"id": repo + "@" + digest} // as measured on Incus 7.0.2: "<repo>@sha256:<hex>"
			if m.ociID != "" {
				props["id"] = m.ociID
			}
			if m.ociNoDigest {
				props = map[string]string{}
			}
			m.imageMeta[fp] = map[string]any{"fingerprint": fp, "size": size, "properties": props, "update_source": map[string]any{"alias": fmt.Sprint(src["alias"])}}
		}
		m.images[fp] = true
		m.async(w, map[string]any{"fingerprint": fp})
	case strings.HasPrefix(p, "/1.0/images/"):
		fp := strings.TrimPrefix(p, "/1.0/images/")
		switch {
		case !m.images[fp]:
			fail(w, 404, "not found")
		case r.Method == "DELETE":
			delete(m.images, fp)
			delete(m.imageMeta, fp)
			m.async(w, nil)
		case m.imageMeta[fp] != nil:
			sync_(w, m.imageMeta[fp])
		default:
			sync_(w, map[string]any{})
		}
	case p == "/1.0/instances" && r.Method == "POST" && r.Header.Get("Content-Type") == "application/octet-stream":
		data, _ := io.ReadAll(r.Body)
		m.imported = data
		name := r.Header.Get("X-Incus-name")
		cfg := map[string]string{"user.opennexus.isolation": "standard", "user.opennexus.ip": "10.77.0.99", "user.opennexus.purge_after": "x"}
		for k, v := range m.importCfg {
			cfg[k] = v
		}
		m.instances[name] = map[string]any{"name": name, "status": "Stopped", "type": "container", "config": cfg,
			"expanded_devices": map[string]any{}, "devices": map[string]any{}, "created_at": time.Now().UTC().Format(time.RFC3339)}
		m.async(w, nil)
	case p == "/1.0/instances" && r.Method == "POST":
		var body map[string]any
		json.NewDecoder(r.Body).Decode(&body)
		m.posts = append(m.posts, body)
		name := body["name"].(string)
		cfg := map[string]string{}
		expanded := map[string]any{}
		if src, ok := body["source"].(map[string]any); ok && src["type"] == "copy" {
			from, _, _ := strings.Cut(src["source"].(string), "/")
			orig, found := m.instances[from]
			if !found {
				fail(w, 404, "Instance not found")
				return
			}
			for k, v := range orig["config"].(map[string]string) {
				cfg[k] = v
			}
			for k, v := range orig["expanded_devices"].(map[string]any) {
				expanded[k] = v
			}
		}
		if src, ok := body["source"].(map[string]any); ok && strings.HasPrefix(fmt.Sprint(src["fingerprint"]), "fp-oci-") { // what Incus derives from the image
			uid := "1000"
			if m.ociUID != "" {
				uid = m.ociUID
			}
			cfg["oci.uid"], cfg["oci.gid"], cfg["oci.cwd"] = uid, uid, "/"
		}
		for k, v := range body["config"].(map[string]any) {
			cfg[k] = v.(string)
		}
		if d, ok := body["devices"].(map[string]any); ok {
			for dev, spec := range d {
				e := map[string]string{}
				for k, v := range spec.(map[string]any) {
					e[k] = v.(string)
				}
				expanded[dev] = e
			}
		}
		m.instances[name] = map[string]any{"name": name, "status": "Stopped", "type": body["type"], "config": cfg,
			"expanded_devices": expanded, "devices": body["devices"], "created_at": time.Now().UTC().Format(time.RFC3339)}
		m.async(w, nil)
	case p == "/1.0/instances" && r.Method == "GET":
		list := []any{}
		for _, in := range m.instances {
			list = append(list, withExpanded(in))
		}
		sync_(w, list)
	case strings.HasPrefix(p, "/1.0/instances/"):
		m.instancePath(w, r, strings.TrimPrefix(p, "/1.0/instances/"))
	default:
		fail(w, 404, "no such mock route: "+r.Method+" "+p)
	}
}

func (m *mockIncus) instancePath(w http.ResponseWriter, r *http.Request, rest string) {
	name, sub, _ := strings.Cut(rest, "/")
	in, ok := m.instances[name]
	if !ok {
		fail(w, 404, "Instance not found")
		return
	}
	switch {
	case sub == "" && r.Method == "GET":
		sync_(w, withExpanded(in))
	case sub == "" && r.Method == "PATCH":
		var body map[string]map[string]any
		json.NewDecoder(r.Body).Decode(&body)
		cfg := in["config"].(map[string]string)
		for k, v := range body["config"] {
			cfg[k] = v.(string)
		}
		for dev, spec := range body["devices"] { // a device is replaced as a whole, like Incus does on PATCH
			e := map[string]string{}
			for k, v := range spec.(map[string]any) {
				e[k] = v.(string)
			}
			in["expanded_devices"].(map[string]any)[dev] = e
		}
		m.async(w, nil)
	case sub == "" && r.Method == "PUT":
		var body map[string]any
		json.NewDecoder(r.Body).Decode(&body)
		if _, restore := body["restore"]; restore { // snapshot restore: no config change in the mock
			m.puts = append(m.puts, body)
			m.async(w, nil)
			return
		}
		cfg := map[string]string{}
		for k, v := range body["config"].(map[string]any) {
			cfg[k] = v.(string)
		}
		in["config"] = cfg
		in["devices"] = body["devices"]
		if devs, ok := body["devices"].(map[string]any); ok { // no profile devices in the mock: expanded = own devices
			exp := map[string]any{}
			for k, v := range devs {
				e := map[string]string{}
				for kk, vv := range v.(map[string]any) {
					e[kk] = fmt.Sprint(vv)
				}
				exp[k] = e
			}
			in["expanded_devices"] = exp
		}
		m.puts = append(m.puts, body)
		m.async(w, nil)
	case sub == "" && r.Method == "DELETE":
		if m.onDelete != nil {
			m.onDelete(name)
		}
		delete(m.instances, name)
		m.async(w, nil)
	case sub == "state" && r.Method == "GET":
		st := m.states[name]
		if st == nil {
			st = map[string]any{}
		}
		sync_(w, st)
	case sub == "state" && r.Method == "PUT":
		var body map[string]any
		json.NewDecoder(r.Body).Decode(&body)
		switch body["action"] {
		case "start", "unfreeze":
			if m.startFails != nil {
				if err := m.startFails(in); err != "" { // like Incus: a device that cannot start keeps the cell stopped
					http.Error(w, err, http.StatusInternalServerError)
					return
				}
			}
			in["status"] = "Running"
			if m.onStart != nil {
				m.onStart(name, in)
			}
		case "freeze":
			in["status"] = "Frozen"
		default:
			in["status"] = "Stopped"
		}
		m.async(w, nil)
	case sub == "exec" && r.Method == "POST":
		var body map[string]any
		json.NewDecoder(r.Body).Decode(&body)
		var argv []string
		for _, a := range body["command"].([]any) {
			argv = append(argv, a.(string))
		}
		m.execs = append(m.execs, append([]string{name}, argv...))
		m.execOpts = append(m.execOpts, body)
		if m.strictDirs != nil && len(argv) > 2 && (argv[0] == "/usr/bin/install" && argv[1] == "-d" || argv[0] == "/usr/bin/mkdir" && argv[1] == "-p") {
			for _, a := range argv[2:] {
				if strings.HasPrefix(a, "/") {
					m.strictDirs[name+"\x00"+a] = true
				}
			}
		}
		if body["wait-for-websocket"] == true {
			m.async(w, map[string]any{"fds": map[string]string{"0": "secret-data", "control": "secret-control"}})
			return
		}
		code, out := 0, ""
		if m.exec != nil {
			code, out = m.exec(argv)
		}
		key := fmt.Sprintf("/1.0/instances/%s/logs/exec-output/o%d", name, len(m.execs))
		m.outputs[key+".stdout"] = out
		m.outputs[key+".stderr"] = ""
		m.async(w, map[string]any{"return": code, "output": map[string]string{"1": key + ".stdout", "2": key + ".stderr"}})
	case strings.HasPrefix(sub, "logs/exec-output/"):
		key := "/1.0/instances/" + name + "/" + sub
		if r.Method == "DELETE" {
			delete(m.outputs, key)
			sync_(w, nil)
			return
		}
		io.WriteString(w, m.outputs[key])
	case sub == "files":
		key := name + "\x00" + r.URL.Query().Get("path")
		if r.Method == "DELETE" {
			delete(m.busy, key) // unlinking a running binary works
			delete(m.files, key)
			delete(m.fileHdr, key)
			sync_(w, nil)
			return
		}
		if r.Method == "POST" {
			if m.strictDirs != nil && !m.strictDirs[name+"\x00"+path.Dir(r.URL.Query().Get("path"))] {
				fail(w, 404, "Not Found")
				return
			}
			data, _ := io.ReadAll(r.Body)
			if m.busy[key] && r.Header.Get("X-Incus-type") == "file" {
				fail(w, 500, `sftp: "open `+r.URL.Query().Get("path")+`: text file busy" (SSH_FX_FAILURE)`) // a running binary
				return
			}
			if _, exists := m.files[key]; exists && r.Header.Get("X-Incus-type") == "symlink" {
				fail(w, 500, `sftp: "symlink `+string(data)+" "+r.URL.Query().Get("path")+`: file exists" (SSH_FX_FAILURE)`) // like the real file API
				return
			}
			m.files[key] = data
			m.fileHdr[key] = r.Header.Clone()
			sync_(w, nil)
			return
		}
		if r.Method == "HEAD" {
			if _, ok := m.files[key]; !ok {
				w.WriteHeader(404)
				return
			}
			typ := m.headType[key]
			if typ == "" {
				typ = "file"
			}
			w.Header().Set("X-Incus-Type", typ)
			w.WriteHeader(200)
			return
		}
		if d, ok := m.files[key]; ok {
			w.Write(d)
			return
		}
		fail(w, 404, "not found")
	case sub == "console" && r.Method == "GET":
		io.WriteString(w, m.console[name])
	case sub == "backups" && r.Method == "POST":
		var body map[string]any
		json.NewDecoder(r.Body).Decode(&body)
		key := name + "/" + body["name"].(string)
		m.backupPOS = append(m.backupPOS, key)
		if m.backups == nil {
			m.backups = map[string][]byte{}
		}
		m.backups[key] = m.backupTar(name)
		m.async(w, nil)
	case strings.HasPrefix(sub, "backups/") && strings.HasSuffix(sub, "/export") && r.Method == "GET":
		bn := strings.TrimSuffix(strings.TrimPrefix(sub, "backups/"), "/export")
		data, ok := m.backups[name+"/"+bn]
		if !ok {
			fail(w, 404, "Backup not found")
			return
		}
		w.Header().Set("Content-Type", "application/octet-stream")
		w.Write(data)
	case sub == "snapshots" && r.Method == "POST":
		var body map[string]any
		json.NewDecoder(r.Body).Decode(&body)
		for _, s := range m.snaps[name] {
			if s == body["name"].(string) {
				fail(w, 409, "Snapshot already exists")
				return
			}
		}
		m.snaps[name] = append(m.snaps[name], body["name"].(string))
		m.async(w, nil)
	case strings.HasPrefix(sub, "snapshots/") && r.Method == "DELETE":
		id := strings.TrimPrefix(sub, "snapshots/")
		kept := []string{}
		for _, s := range m.snaps[name] {
			if s != id {
				kept = append(kept, s)
			}
		}
		m.snaps[name] = kept
		m.async(w, nil)
	case strings.HasPrefix(sub, "snapshots") && r.Method == "GET":
		list := []any{}
		for _, s := range m.snaps[name] {
			list = append(list, map[string]any{"name": name + "/" + s, "created_at": time.Now().UTC().Format(time.RFC3339), "size": 1})
		}
		sync_(w, list)
	default:
		fail(w, 404, "no such mock instance route: "+r.Method+" "+sub)
	}
}

// execLog returns "cell argv..." lines.
func (m *mockIncus) execLog() []string {
	out := make([]string, len(m.execs))
	for i, e := range m.execs {
		out[i] = strings.Join(e, " ")
	}
	return out
}

func (m *mockIncus) saw(sub string) bool {
	for _, l := range m.execLog() {
		if strings.Contains(l, sub) {
			return true
		}
	}
	return false
}

// healthServer answers GET with the given status and returns a URL builder.
func healthServer(t *testing.T, status *int) func(string, int, string) string {
	t.Helper()
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) { w.WriteHeader(*status) }))
	t.Cleanup(srv.Close)
	return func(_ string, _ int, p string) string { return srv.URL + p }
}

// backupTar builds a minimal Incus backup tarball (gzip) of an instance.
func (m *mockIncus) backupTar(name string) []byte {
	var buf bytes.Buffer
	gz := gzip.NewWriter(&buf)
	tw := tar.NewWriter(gz)
	idx := []byte("name: " + name + "\ncontainer:\n  name: " + name + "\n  type: container\n")
	tw.WriteHeader(&tar.Header{Name: "backup/index.yaml", Mode: 0o644, Size: int64(len(idx))})
	tw.Write(idx)
	tw.WriteHeader(&tar.Header{Name: "backup/container/rootfs/hello", Mode: 0o644, Size: 5})
	tw.Write([]byte("hello"))
	tw.Close()
	gz.Close()
	return buf.Bytes()
}

// volumePath serves the custom volumes of the storage pool: list, create, read, patch, delete, snapshots.
func (m *mockIncus) volumePath(w http.ResponseWriter, r *http.Request, p string) {
	rest := p[strings.Index(p, "/volumes/custom")+len("/volumes/custom"):]
	rest = strings.TrimPrefix(rest, "/")
	if m.volumes == nil {
		m.volumes, m.volSnaps = map[string]map[string]any{}, map[string][]string{}
	}
	name, sub, _ := strings.Cut(rest, "/")
	switch {
	case name == "" && r.Method == "GET":
		list := []any{}
		for _, v := range m.volumes {
			list = append(list, v)
		}
		sync_(w, list)
	case name == "" && r.Method == "POST":
		var body map[string]any
		json.NewDecoder(r.Body).Decode(&body)
		cfg := map[string]string{}
		for k, v := range body["config"].(map[string]any) {
			cfg[k] = fmt.Sprint(v)
		}
		m.volumes[body["name"].(string)] = map[string]any{"name": body["name"], "type": "custom", "config": cfg}
		sync_(w, nil)
	case name == "images" && m.imagesVol != nil && r.Method == "GET":
		sync_(w, m.imagesVol)
	case m.volumes[name] == nil:
		fail(w, 404, "Storage volume not found")
	case sub == "" && r.Method == "GET":
		sync_(w, m.volumes[name])
	case sub == "" && r.Method == "PATCH":
		var body map[string]map[string]any
		json.NewDecoder(r.Body).Decode(&body)
		cfg := m.volumes[name]["config"].(map[string]string)
		for k, v := range body["config"] {
			cfg[k] = fmt.Sprint(v)
		}
		sync_(w, nil)
	case sub == "" && r.Method == "DELETE":
		delete(m.volumes, name)
		sync_(w, nil)
	case sub == "snapshots" && r.Method == "POST":
		var body map[string]any
		json.NewDecoder(r.Body).Decode(&body)
		sn := body["name"].(string)
		for _, s := range m.volSnaps[name] {
			if s == sn {
				fail(w, 409, "already exists")
				return
			}
		}
		m.volSnaps[name] = append(m.volSnaps[name], sn)
		sync_(w, nil)
	default:
		fail(w, 404, "no such mock volume route: "+r.Method+" "+p)
	}
}

// networkPath imitates /1.0/networks (managed bridges of the stacks): list, create, get, patch (config merge), delete.
func (m *mockIncus) networkPath(w http.ResponseWriter, r *http.Request, p string) {
	if m.networks == nil {
		m.networks = map[string]map[string]any{}
	}
	name := strings.TrimPrefix(strings.TrimPrefix(p, "/1.0/networks"), "/")
	switch {
	case name == "" && r.Method == "GET":
		list := []any{}
		for _, n := range m.networks {
			list = append(list, n)
		}
		sync_(w, list)
	case name == "" && r.Method == "POST":
		var body map[string]any
		json.NewDecoder(r.Body).Decode(&body)
		n := fmt.Sprint(body["name"])
		if m.networks[n] != nil {
			fail(w, 409, "already exists")
			return
		}
		cfg := map[string]string{}
		if c, ok := body["config"].(map[string]any); ok {
			for k, v := range c {
				cfg[k] = fmt.Sprint(v)
			}
		}
		m.networks[n] = map[string]any{"name": n, "type": "bridge", "managed": true, "config": cfg}
		m.netPosts = append(m.netPosts, body)
		sync_(w, nil)
	case m.networks[name] == nil:
		fail(w, 404, "Network not found")
	case r.Method == "GET":
		sync_(w, m.networks[name])
	case r.Method == "PATCH":
		var body map[string]map[string]any
		json.NewDecoder(r.Body).Decode(&body)
		cfg := m.networks[name]["config"].(map[string]string)
		for k, v := range body["config"] {
			cfg[k] = fmt.Sprint(v)
		}
		sync_(w, nil)
	case r.Method == "DELETE":
		delete(m.networks, name)
		sync_(w, nil)
	default:
		fail(w, 404, "no such mock network route: "+r.Method+" "+p)
	}
}

// useBuiltCaddy gives the backend a hash-matching fake edge Caddy: provisioning the edge needs one (no Debian fallback).
func useBuiltCaddy(t *testing.T, b *Backend, dir string) {
	t.Helper()
	bin := filepath.Join(dir, "edge-caddy")
	if err := os.WriteFile(bin, []byte("\x7fELF pretend caddy"), 0o755); err != nil {
		t.Fatal(err)
	}
	sum, size, err := edgebuild.FileSHA256(bin)
	if err != nil {
		t.Fatal(err)
	}
	b.CaddyBinary = bin
	b.CaddyEntry = &edgebuild.Entry{Schema: 1, Kind: "platform-binary", Name: "opennexus-edge-caddy", Role: "edge", InstallPath: "/usr/local/bin/caddy", GOOS: "linux", GOARCH: "amd64",
		SHA256: sum, Size: size, Caddy: "v2.11.9", WAF: "v2.6.2", DNSCloudflare: "v0.2.4", Coraza: "v3.8.1", CRS: "4.25.0", Toolchain: "1.27.4"}
}
