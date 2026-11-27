package incus

import (
	"context"
	"encoding/json"
	"fmt"
	"log/slog"
	"net/http"
	"net/netip"
	"net/url"
	"sort"
	"strconv"
	"strings"
	"sync"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// p-ai: the local AI runtime (Ollama) runs in a platform cell (ADR-0026, ADR-0014), never on the host. nexusd is the
// only privileged process; the control plane only sends ai.* operations.
//
//   - Installation: Debian packages curl, ca-certificates and zstd in the cell, then the official Ollama release artifact
//     from github.com/ollama/ollama is downloaded INTO the cell (fixed argv, no pipe, no installer script), its SHA-256 is
//     compared with the checksum pinned in nexusd for that version and architecture (mismatch: the file is deleted, the
//     installation aborts with ai.checksum_mismatch, nothing is unpacked), unpacked to /usr/local and run as the unprivileged
//     user "ollama" by a systemd unit in the cell. No curl|sh.
//   - Limits come from the operator settings: limits.memory, limits.cpu and the root disk size of the instance, the keep-alive
//     time as OLLAMA_KEEP_ALIVE in the unit.
//   - Network: Ollama listens only on the address of p-ai (.8). The nft ruleset (egress.go) lets p-panel (the control plane)
//     open connections to <p-ai>:11434 and nothing else; project cells only when the operator names them in allowCells. The
//     host reaches the bridge address directly (control plane in development).
//   - Egress of p-ai is "strict" with an empty allow list. Only while ai.model.pull runs, nexusd opens exactly the registry
//     hosts (aiRegistryHosts, port 443) as IP rules, pins their addresses in the cell's /etc/hosts (the strict mode has no
//     DNS), and closes both again when the pull ends.
//
// UNTESTED on a real host (auf echtem Host ungetestet): the steps are checked against the Incus mock.

const (
	aiCell     = "p-ai"
	aiBase     = "/var/lib/opennexus-ai"
	aiReadyMk  = aiBase + "/ready"
	aiArchive  = aiBase + "/ollama.tar.zst"
	aiBinary   = "/usr/local/bin/ollama"
	aiUnitPath = "/etc/systemd/system/ollama.service"
	aiUser     = "ollama"
	aiModels   = "/var/lib/ollama/models"
	aiHosts    = "/etc/hosts"
	keyAIKeep  = "user.opennexus.ai.keepalive"
	keyAIAllow = "user.opennexus.ai.allow"
	aiPullMax  = 6 * time.Hour
)

// aiRegistryHosts are the hosts a model pull needs: the Ollama registry and the object store its blob URLs redirect to
// (checked 2026-11-26: registry.ollama.ai answers 307 to dd20bb891979d25aebc8bec07b2b3bbc.r2.cloudflarestorage.com, Cloudflare R2).
var aiRegistryHosts = []string{"registry.ollama.ai", "dd20bb891979d25aebc8bec07b2b3bbc.r2.cloudflarestorage.com"}

// ollamaArtifact is one pinned release file. The checksums are the SHA-256 digests GitHub shows for the release assets.
type ollamaArtifact struct{ File, SHA256 string }

// ollamaReleases lists the versions nexusd installs: version -> `uname -m` -> artifact.
var ollamaReleases = map[string]map[string]ollamaArtifact{
	"0.40.18": {
		"x86_64":  {"ollama-linux-amd64.tar.zst", "b82649006cb5b54ed1237fa2d1a26a7f939a4fd03150033759acbff7ff315adf"},
		"aarch64": {"ollama-linux-arm64.tar.zst", "63f01dae3b65641866991e75e2aecb7aed8a4041f4c2c3c7d92862c5a47ebed6"},
	},
}

// ollamaURL is the release download address; the version and file name come from the pinned table only.
func ollamaURL(version, file string) string {
	return "https://github.com/ollama/ollama/releases/download/v" + version + "/" + file
}

// aiRuntime is the in-memory state of the background work (installation, model pulls).
type aiRuntime struct {
	mu         sync.Mutex
	wg         sync.WaitGroup // tests wait for the background goroutines
	installing bool
	err        string
	pulls      map[string]*aiPull
}

type aiPull struct {
	State string // pulling | failed
	Err   string
}

func aiUnit(ip string, keepAlive int) string {
	ka := strconv.Itoa(keepAlive) + "m"
	if keepAlive == 0 {
		ka = "0"
	}
	return fmt.Sprintf(`[Unit]
Description=Ollama (OpenNexus p-ai)
After=network-online.target

[Service]
ExecStart=%s serve
User=%s
Group=%s
Environment=HOME=/var/lib/ollama
Environment=OLLAMA_HOST=%s:%d
Environment=OLLAMA_MODELS=%s
Environment=OLLAMA_KEEP_ALIVE=%s
Environment=OLLAMA_MAX_LOADED_MODELS=1
Environment=OLLAMA_NUM_PARALLEL=1
NoNewPrivileges=true
PrivateTmp=true
Restart=always
RestartSec=3

[Install]
WantedBy=multi-user.target
`, aiBinary, aiUser, aiUser, ip, ops.AiPort, aiModels, ka)
}

func (b *Backend) aiOllama(ip string) execOpts {
	return execOpts{Env: map[string]string{"OLLAMA_HOST": fmt.Sprintf("%s:%d", ip, ops.AiPort)}}
}

// AiRuntimeSet creates, updates or removes p-ai. Creating returns at once with state "installing": the download is
// larger than one operation may last, so it runs in the background (watch ai.runtime.status).
func (b *Backend) AiRuntimeSet(ctx context.Context, a ops.AiRuntimeSetArgs) (ops.AiRuntimeStatus, error) {
	in, err := b.instance(ctx, aiCell)
	exists := err == nil
	if err != nil {
		if oe, ok := err.(*ops.Error); !ok || oe.Code != ops.CodeCellNotFound {
			return ops.AiRuntimeStatus{}, err
		}
	}
	if !a.Enabled {
		if !exists {
			return b.aiStatus(ctx)
		}
		return b.aiRemove(ctx, in)
	}
	version := a.Version
	if version == "" {
		version = ops.AiRuntimeVersion
	}
	if _, ok := ollamaReleases[version]; !ok {
		return ops.AiRuntimeStatus{}, ops.Errorf(ops.CodeAiVersionUnknown, "ollama version %s is not pinned in this nexusd", version)
	}
	for _, c := range a.AllowCells {
		if _, err := b.instance(ctx, c); err != nil {
			return ops.AiRuntimeStatus{}, err
		}
	}
	allow := append([]string{}, a.AllowCells...)
	sort.Strings(allow)
	extra := map[string]string{keyPlatVersion: version, keyAIKeep: strconv.Itoa(a.Limits.KeepAliveMinutes), keyAIAllow: mustJSON(allow)}
	changed := false
	if !exists {
		if err := b.createInstance(ctx, instanceSpec{
			Name: aiCell, Label: "platform ai", Role: "ai", IP: b.platformIP("ai"), Extra: extra,
			Limits: ops.Limits{CPU: a.Limits.CPUs, MemoryMB: a.Limits.MemoryMB, DiskGB: a.Limits.DiskGB},
		}); err != nil {
			return ops.AiRuntimeStatus{}, err
		}
		changed = true
		if in, err = b.instance(ctx, aiCell); err != nil {
			return ops.AiRuntimeStatus{}, err
		}
	} else {
		ch, err := b.aiApplyLimits(ctx, in, a, extra)
		if err != nil {
			return ops.AiRuntimeStatus{}, err
		}
		changed = ch
	}
	if in.Status != "Running" {
		if _, err := b.action(ctx, aiCell, "start"); err != nil {
			return ops.AiRuntimeStatus{}, err
		}
		changed = true
	}
	if err := b.applyNft(ctx); err != nil {
		return ops.AiRuntimeStatus{}, err
	}
	ready := b.aiReady(ctx, version)
	switch {
	case ready:
		// a changed keep-alive time is in the unit: rewrite it and restart only when it differs
		if ch, err := b.aiWriteUnit(ctx, in.Config[keyIP], a.Limits.KeepAliveMinutes); err != nil {
			return ops.AiRuntimeStatus{}, err
		} else if ch {
			changed = true
		}
	default:
		b.ai.mu.Lock()
		if !b.ai.installing {
			b.ai.installing, b.ai.err = true, ""
			b.ai.wg.Add(1)
			go b.aiProvision(version, in.Config[keyIP], a.Limits.KeepAliveMinutes)
		}
		b.ai.mu.Unlock()
		changed = true
	}
	st, err := b.aiStatus(ctx)
	st.Changed = changed
	return st, err
}

// aiApplyLimits brings limits, keep-alive and the allowed cells of an existing p-ai up to date.
func (b *Backend) aiApplyLimits(ctx context.Context, in instance, a ops.AiRuntimeSetArgs, extra map[string]string) (bool, error) {
	cfg := map[string]string{
		"limits.cpu": strconv.Itoa(a.Limits.CPUs), "limits.memory": fmt.Sprintf("%dMiB", a.Limits.MemoryMB),
	}
	size := fmt.Sprintf("%dGiB", a.Limits.DiskGB)
	changed := in.Config["limits.cpu"] != cfg["limits.cpu"] || in.Config["limits.memory"] != cfg["limits.memory"] || in.ExpandedDevices["root"]["size"] != size
	for k, v := range extra {
		if k != keyPlatVersion && in.Config[k] != v {
			changed = true
		}
		cfg[k] = v
	}
	if in.Config[keyPlatVersion] != extra[keyPlatVersion] {
		changed = true
	}
	if !changed {
		return false, nil
	}
	root := map[string]string{}
	for k, v := range in.ExpandedDevices["root"] {
		root[k] = v
	}
	root["size"] = size
	err := b.do(ctx, http.MethodPatch, "/1.0/instances/"+url.PathEscape(aiCell), map[string]any{"config": cfg, "devices": map[string]any{"root": root}}, nil)
	return true, err
}

// aiRemove stops and deletes p-ai with its models. The models can be pulled again; the settings stay in the control plane.
func (b *Backend) aiRemove(ctx context.Context, in instance) (ops.AiRuntimeStatus, error) {
	if in.Status != "Stopped" {
		if _, err := b.action(ctx, aiCell, "stop"); err != nil {
			return ops.AiRuntimeStatus{}, err
		}
	}
	if err := b.do(ctx, http.MethodDelete, "/1.0/instances/"+url.PathEscape(aiCell), nil, nil); err != nil {
		return ops.AiRuntimeStatus{}, err
	}
	b.ai.mu.Lock()
	b.ai.err, b.ai.pulls = "", nil
	b.ai.mu.Unlock()
	if err := b.applyNft(ctx); err != nil {
		return ops.AiRuntimeStatus{}, err
	}
	st, err := b.aiStatus(ctx)
	st.Changed = true
	return st, err
}

func (b *Backend) aiReady(ctx context.Context, version string) bool {
	cur, err := b.readFile(ctx, aiCell, aiReadyMk)
	return err == nil && strings.TrimSpace(string(cur)) == version
}

// aiWriteUnit writes the unit and (re)starts Ollama when the unit changed; reports whether it did.
func (b *Backend) aiWriteUnit(ctx context.Context, ip string, keepAlive int) (bool, error) {
	want := aiUnit(ip, keepAlive)
	if cur, err := b.readFile(ctx, aiCell, aiUnitPath); err == nil && string(cur) == want {
		return false, nil
	}
	if err := b.putFile(ctx, aiCell, aiUnitPath, []byte(want), "0644", 0, 0); err != nil {
		return false, err
	}
	for _, argv := range [][]string{
		{"/usr/bin/systemctl", "daemon-reload"},
		{"/usr/bin/systemctl", "enable", "ollama"},
		{"/usr/bin/systemctl", "restart", "ollama"},
	} {
		if _, err := b.run(ctx, aiCell, argv, execOpts{}); err != nil {
			return false, err
		}
	}
	return true, nil
}

// aiProvision installs Ollama in p-ai (background). The outcome is the ready marker or b.ai.err.
func (b *Backend) aiProvision(version, ip string, keepAlive int) {
	defer b.ai.wg.Done()
	ctx, cancel := context.WithTimeout(context.Background(), 90*time.Minute)
	defer cancel()
	code := ""
	if err := b.aiInstall(ctx, version, ip, keepAlive); err != nil {
		code = ops.CodeAiProvisionFailed
		if oe, ok := err.(*ops.Error); ok {
			code = oe.Code
		}
	}
	b.ai.mu.Lock()
	b.ai.installing, b.ai.err = false, code
	b.ai.mu.Unlock()
}

func (b *Backend) aiInstall(ctx context.Context, version, ip string, keepAlive int) error {
	art, err := b.aiArtifact(ctx, version)
	if err != nil {
		return err
	}
	if err := b.waitNetwork(ctx, aiCell); err != nil {
		return err
	}
	env := execOpts{Env: map[string]string{"DEBIAN_FRONTEND": "noninteractive"}}
	for _, argv := range [][]string{
		{"/usr/bin/apt-get", "-o", "DPkg::Lock::Timeout=300", "update", "-q"},
		{"/usr/bin/apt-get", "-o", "DPkg::Lock::Timeout=300", "install", "-y", "-q", "--no-install-recommends", "ca-certificates", "curl", "zstd"},
		{"/usr/bin/mkdir", "-p", aiBase, aiModels},
	} {
		if _, err := b.run(ctx, aiCell, argv, env); err != nil {
			return err
		}
	}
	// download into the cell: https only, no installer script, no pipe
	if _, err := b.run(ctx, aiCell, []string{"/usr/bin/curl", "--fail", "--silent", "--show-error", "--location", "--proto", "=https", "--tlsv1.2",
		"--retry", "3", "--output", aiArchive, ollamaURL(version, art.File)}, execOpts{}); err != nil {
		return err
	}
	r, err := b.run(ctx, aiCell, []string{"sha256sum", "--", aiArchive}, execOpts{})
	if err != nil {
		return err
	}
	if f := strings.Fields(string(r.Stdout)); len(f) == 0 || !strings.EqualFold(f[0], art.SHA256) {
		_, _ = b.exec(ctx, aiCell, []string{"/usr/bin/rm", "-f", "--", aiArchive}, execOpts{})
		return ops.Errorf(ops.CodeAiChecksumMismatch, "the Ollama %s archive does not match the pinned SHA-256; nothing was installed", version)
	}
	for _, argv := range [][]string{
		{"/usr/bin/tar", "--zstd", "-C", "/usr/local", "-xf", aiArchive},
		{"/usr/bin/rm", "-f", "--", aiArchive},
	} {
		if _, err := b.run(ctx, aiCell, argv, execOpts{}); err != nil {
			return err
		}
	}
	// useradd exits 9 when the user exists (second run)
	if r, err := b.exec(ctx, aiCell, []string{"/usr/sbin/useradd", "--system", "--user-group", "--home-dir", "/var/lib/ollama", "--shell", "/usr/sbin/nologin", aiUser}, execOpts{}); err != nil || (r.Code != 0 && r.Code != 9) {
		return ops.Errorf(ops.CodeAiProvisionFailed, "create the user %s in %s failed", aiUser, aiCell)
	}
	if _, err := b.run(ctx, aiCell, []string{"/usr/bin/chown", "-R", aiUser + ":" + aiUser, "/var/lib/ollama"}, execOpts{}); err != nil {
		return err
	}
	if _, err := b.aiWriteUnit(ctx, ip, keepAlive); err != nil {
		return err
	}
	if !waitFor(ctx, 60*time.Second, time.Second, func() bool {
		r, err := b.exec(ctx, aiCell, []string{aiBinary, "list"}, b.aiOllama(ip))
		return err == nil && r.Code == 0
	}) {
		return ops.Errorf(ops.CodeAiProvisionFailed, "Ollama does not answer on %s:%d", ip, ops.AiPort)
	}
	// from now on p-ai has no way out except while a model is pulled
	if err := b.aiEgress(ctx, nil); err != nil {
		return err
	}
	return b.putFile(ctx, aiCell, aiReadyMk, []byte(version+"\n"), "0644", 0, 0)
}

// aiArtifact picks the pinned artifact of the cell's architecture.
func (b *Backend) aiArtifact(ctx context.Context, version string) (ollamaArtifact, error) {
	r, err := b.run(ctx, aiCell, []string{"/usr/bin/uname", "-m"}, execOpts{})
	if err != nil {
		return ollamaArtifact{}, err
	}
	arch := strings.TrimSpace(string(r.Stdout))
	art, ok := ollamaReleases[version][arch]
	if !ok {
		return ollamaArtifact{}, ops.Errorf(ops.CodeAiVersionUnknown, "ollama %s has no pinned artifact for %q", version, arch)
	}
	return art, nil
}

// aiEgress sets the egress of p-ai: strict with the given allow list (nil: nothing) and re-applies the ruleset.
func (b *Backend) aiEgress(ctx context.Context, allow []string) error {
	if allow == nil {
		allow = []string{}
	}
	if err := b.patchConfig(ctx, aiCell, map[string]string{keyEgress: mustJSON(ops.Egress{Mode: "strict", Allow: allow})}); err != nil {
		return err
	}
	return b.applyNft(ctx)
}

// aiStatus assembles ai.runtime.status.
func (b *Backend) aiStatus(ctx context.Context) (ops.AiRuntimeStatus, error) {
	st := ops.AiRuntimeStatus{State: "absent", Port: ops.AiPort, LoadedModels: []string{}, AllowCells: []string{}}
	in, err := b.instance(ctx, aiCell)
	if err != nil {
		if oe, ok := err.(*ops.Error); ok && oe.Code == ops.CodeCellNotFound {
			return st, nil
		}
		return st, err
	}
	st.Version, st.Address = in.Config[keyPlatVersion], in.Config[keyIP]
	st.Limits.CPUs, _ = strconv.Atoi(in.Config["limits.cpu"])
	st.Limits.KeepAliveMinutes, _ = strconv.Atoi(in.Config[keyAIKeep])
	st.Limits.MemoryMB = int(parseSize(in.Config["limits.memory"]) >> 20)
	st.Limits.DiskGB = int(parseSize(in.ExpandedDevices["root"]["size"]) >> 30)
	_ = json.Unmarshal([]byte(in.Config[keyAIAllow]), &st.AllowCells)
	if st.AllowCells == nil {
		st.AllowCells = []string{}
	}
	b.ai.mu.Lock()
	installing, ierr := b.ai.installing, b.ai.err
	b.ai.mu.Unlock()
	switch {
	case installing:
		st.State = "installing"
	case ierr != "":
		st.State, st.Error = "error", ierr
	case in.Status != "Running":
		st.State = "stopped"
	case !b.aiReady(ctx, st.Version):
		st.State, st.Error = "error", ops.CodeAiProvisionFailed // an installation that nexusd no longer runs (restart): set again
	default:
		st.State = "ready"
		if r, err := b.exec(ctx, aiCell, []string{"/usr/bin/systemctl", "is-active", "--quiet", "ollama"}, execOpts{}); err != nil || r.Code != 0 {
			st.State = "stopped"
		}
	}
	if in.Status == "Running" {
		var s incusState
		if err := b.do(ctx, http.MethodGet, "/1.0/instances/"+url.PathEscape(aiCell)+"/state", nil, &s); err == nil {
			st.MemoryUsedMB = int(s.Memory.Usage >> 20)
			st.DiskUsedGB = float64(s.Disk["root"].Usage>>20) / 1024
		}
		if st.State == "ready" {
			for _, m := range b.aiLoaded(ctx, st.Address) {
				st.LoadedModels = append(st.LoadedModels, m)
			}
		}
	}
	return st, nil
}

// AiRuntimeStatus reports state, versions, use and the loaded models (read only).
func (b *Backend) AiRuntimeStatus(ctx context.Context, _ ops.NoArgs) (ops.AiRuntimeStatus, error) {
	return b.aiStatus(ctx)
}

// aiTable runs `ollama list|ps` and returns the first column and the size of each row.
func (b *Backend) aiTable(ctx context.Context, ip, sub string) map[string]int64 {
	out := map[string]int64{}
	r, err := b.exec(ctx, aiCell, []string{aiBinary, sub}, b.aiOllama(ip))
	if err != nil || r.Code != 0 {
		return out
	}
	for i, line := range strings.Split(string(r.Stdout), "\n") {
		f := strings.Fields(line)
		if i == 0 || len(f) < 1 || !ops.ValidAiModel(f[0]) {
			continue
		}
		var size int64
		if len(f) >= 4 {
			size = parseOllamaSize(f[2], f[3])
		}
		out[f[0]] = size
	}
	return out
}

func (b *Backend) aiLoaded(ctx context.Context, ip string) []string {
	var names []string
	for n := range b.aiTable(ctx, ip, "ps") {
		names = append(names, n)
	}
	sort.Strings(names)
	return names
}

// parseOllamaSize reads "1.3 GB" (decimal units, as `ollama list` prints them).
func parseOllamaSize(num, unit string) int64 {
	f, err := strconv.ParseFloat(num, 64)
	if err != nil {
		return 0
	}
	mult := map[string]float64{"B": 1, "KB": 1e3, "MB": 1e6, "GB": 1e9, "TB": 1e12}[unit]
	return int64(f * mult)
}

// aiRunning returns the address of p-ai when the runtime is ready, ai.runtime_not_ready otherwise.
func (b *Backend) aiRunning(ctx context.Context) (string, error) {
	st, err := b.aiStatus(ctx)
	if err != nil {
		return "", err
	}
	if st.State != "ready" {
		return "", ops.Errorf(ops.CodeAiRuntimeNotReady, "the local AI runtime is %s", st.State)
	}
	return st.Address, nil
}

// AiModelList lists the models in p-ai with the pulls nexusd knows of.
func (b *Backend) AiModelList(ctx context.Context, _ ops.NoArgs) (ops.AiModelList, error) {
	ip, err := b.aiRunning(ctx)
	if err != nil {
		return ops.AiModelList{}, err
	}
	loaded := b.aiTable(ctx, ip, "ps")
	res := ops.AiModelList{Models: []ops.AiModel{}}
	seen := map[string]bool{}
	b.ai.mu.Lock()
	pulls := map[string]aiPull{}
	for n, p := range b.ai.pulls {
		pulls[n] = *p
	}
	b.ai.mu.Unlock()
	for n, size := range b.aiTable(ctx, ip, "list") {
		_, l := loaded[n]
		res.Models = append(res.Models, ops.AiModel{Name: n, State: "ready", SizeBytes: size, Loaded: l})
		seen[n] = true
	}
	for n, p := range pulls {
		if p.State == "pulling" || !seen[n] {
			res.Models = append(res.Models, ops.AiModel{Name: n, State: p.State, Error: p.Err})
		}
	}
	sort.Slice(res.Models, func(i, j int) bool { return res.Models[i].Name < res.Models[j].Name })
	return res, nil
}

// AiModelPull starts the download of a model in the background (one at a time) and returns at once.
func (b *Backend) AiModelPull(ctx context.Context, a ops.AiModelArgs) (ops.AiModelResult, error) {
	ip, err := b.aiRunning(ctx)
	if err != nil {
		return ops.AiModelResult{}, err
	}
	b.ai.mu.Lock()
	for n, p := range b.ai.pulls {
		if p.State == "pulling" {
			b.ai.mu.Unlock()
			if n == a.Name {
				return ops.AiModelResult{Name: a.Name, State: "pulling"}, nil // the same request again: idempotent
			}
			return ops.AiModelResult{}, ops.Errorf(ops.CodeAiModelBusy, "another model is being pulled")
		}
	}
	if b.ai.pulls == nil {
		b.ai.pulls = map[string]*aiPull{}
	}
	b.ai.pulls[a.Name] = &aiPull{State: "pulling"}
	b.ai.wg.Add(1)
	b.ai.mu.Unlock()
	go b.aiPull(a.Name, ip)
	return ops.AiModelResult{Name: a.Name, State: "pulling"}, nil
}

func (b *Backend) aiPull(name, ip string) {
	defer b.ai.wg.Done()
	ctx, cancel := context.WithTimeout(context.Background(), aiPullMax)
	defer cancel()
	err := b.aiPullRun(ctx, name, ip)
	b.ai.mu.Lock()
	defer b.ai.mu.Unlock()
	if err != nil {
		// background work has no caller to return the error to: log it (scrubbed), otherwise the operator only sees
		// "ai.model_pull_failed" (found on the first real host)
		slog.Warn("ai model pull failed", "model", name, "error", ops.Scrub(err.Error()))
		b.ai.pulls[name] = &aiPull{State: "failed", Err: "ai.model_pull_failed"}
		return
	}
	delete(b.ai.pulls, name)
}

// aiPullRun opens exactly the registry hosts, runs `ollama pull` in the cell and always closes them again.
func (b *Backend) aiPullRun(ctx context.Context, name, ip string) error {
	var allow, hosts []string
	for _, h := range aiRegistryHosts {
		addrs, err := b.lookup(ctx, h)
		if err != nil {
			return err
		}
		for _, a := range addrs {
			if a.Is4() {
				allow = append(allow, a.String()+":443")
				hosts = append(hosts, a.String()+" "+h)
			}
		}
	}
	if len(allow) == 0 {
		return fmt.Errorf("no address for the registry hosts")
	}
	defer func() {
		cctx, cancel := context.WithTimeout(context.Background(), 30*time.Second)
		defer cancel()
		_ = b.aiEgress(cctx, nil)
		_ = b.aiHostsSet(cctx, nil)
	}()
	if err := b.aiHostsSet(ctx, hosts); err != nil {
		return err
	}
	if err := b.aiEgress(ctx, allow); err != nil {
		return err
	}
	_, err := b.run(ctx, aiCell, []string{aiBinary, "pull", name}, b.aiOllama(ip))
	return err
}

const (
	aiHostsBegin = "# opennexus-ai-begin"
	aiHostsEnd   = "# opennexus-ai-end"
)

// aiHostsSet replaces the block of pinned registry addresses in the cell's /etc/hosts (nil removes it).
func (b *Backend) aiHostsSet(ctx context.Context, lines []string) error {
	cur, _ := b.readFile(ctx, aiCell, aiHosts)
	var keep []string
	skip := false
	for _, l := range strings.Split(string(cur), "\n") {
		switch {
		case l == aiHostsBegin:
			skip = true
		case l == aiHostsEnd:
			skip = false
		case !skip && l != "":
			keep = append(keep, l)
		}
	}
	if len(lines) > 0 {
		keep = append(keep, aiHostsBegin)
		keep = append(keep, lines...)
		keep = append(keep, aiHostsEnd)
	}
	return b.putFile(ctx, aiCell, aiHosts, []byte(strings.Join(keep, "\n")+"\n"), "0644", 0, 0)
}

// AiModelDelete removes a model from p-ai.
func (b *Backend) AiModelDelete(ctx context.Context, a ops.AiModelArgs) (ops.AiModelResult, error) {
	ip, err := b.aiRunning(ctx)
	if err != nil {
		return ops.AiModelResult{}, err
	}
	b.ai.mu.Lock()
	p := b.ai.pulls[a.Name]
	busy := p != nil && p.State == "pulling"
	delete(b.ai.pulls, a.Name)
	b.ai.mu.Unlock()
	if busy {
		return ops.AiModelResult{}, ops.Errorf(ops.CodeAiModelBusy, "the model is being pulled")
	}
	if _, ok := b.aiTable(ctx, ip, "list")[a.Name]; !ok {
		return ops.AiModelResult{}, ops.Errorf(ops.CodeAiModelNotFound, "model '%s' is not in p-ai", a.Name)
	}
	if _, err := b.run(ctx, aiCell, []string{aiBinary, "rm", a.Name}, b.aiOllama(ip)); err != nil {
		return ops.AiModelResult{}, err
	}
	return ops.AiModelResult{Name: a.Name, State: "deleted"}, nil
}

// aiRules are the extra nft lines for p-ai (egress.go): the control plane cell and the project cells the operator named
// may open connections to <p-ai>:11434, nobody else.
func (b *Backend) aiRules(all []instance) []string {
	for _, in := range all {
		if in.Name != aiCell {
			continue
		}
		ai, err := netip.ParseAddr(in.Config[keyIP])
		if err != nil {
			return nil
		}
		rules := []string{fmt.Sprintf("ip saddr %s ip daddr %s tcp dport %d ct state new accept", b.platformIP("panel"), ai, ops.AiPort)}
		var allow []string
		_ = json.Unmarshal([]byte(in.Config[keyAIAllow]), &allow)
		for _, name := range allow {
			for _, c := range all {
				if c.Name != name {
					continue
				}
				if ip, err := netip.ParseAddr(c.Config[keyIP]); err == nil {
					rules = append(rules, fmt.Sprintf("ip saddr %s ip daddr %s tcp dport %d ct state new accept", ip, ai, ops.AiPort))
				}
			}
		}
		return rules
	}
	return nil
}
