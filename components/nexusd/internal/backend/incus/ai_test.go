package incus

import (
	"context"
	"net/netip"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/hostexec"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// auf echtem Host ungetestet: the mock shows which commands, files, limits and firewall rules nexusd uses for p-ai.
// Ollama itself is never started by these tests.

const aiGoodSum = "b82649006cb5b54ed1237fa2d1a26a7f939a4fd03150033759acbff7ff315adf" // pinned for 0.40.18, x86_64

type aiFx struct {
	sum      string
	models   map[string]string // name -> size column
	pullFail bool
	onPull   func()
}

func (f *aiFx) exec(argv []string) (int, string) {
	switch argv[0] {
	case "/usr/bin/uname":
		return 0, "x86_64\n"
	case "sha256sum":
		return 0, f.sum + "  " + argv[len(argv)-1] + "\n"
	case "/usr/bin/systemctl":
		return 0, ""
	case aiBinary:
		switch argv[1] {
		case "list":
			out := "NAME ID SIZE MODIFIED\n"
			for n, s := range f.models {
				out += n + "    abc123def    " + s + "    2 minutes ago\n"
			}
			return 0, out
		case "ps":
			return 0, "NAME ID SIZE PROCESSOR UNTIL\nllama3.2:1b abc 2.7 GB 100% CPU 4 minutes from now\n"
		case "pull":
			if f.onPull != nil {
				f.onPull()
			}
			if f.pullFail {
				return 1, ""
			}
			f.models[argv[2]] = "1.3 GB"
		case "rm":
			delete(f.models, argv[2])
		}
	}
	return 0, ""
}

var aiArgs = ops.AiRuntimeSetArgs{Enabled: true, Limits: ops.AiLimits{MemoryMB: 2560, DiskGB: 12, CPUs: 2, KeepAliveMinutes: 5}}

func aiFixture(t *testing.T) (*mockIncus, *Backend, *aiFx, *hostexec.Fake) {
	t.Helper()
	m, b := newMock(t)
	fx := &aiFx{sum: aiGoodSum, models: map[string]string{}}
	m.exec = fx.exec
	fake := &hostexec.Fake{}
	b.Exec = fake
	b.Subnet = netip.MustParsePrefix("10.77.0.0/24")
	b.lookup = func(_ context.Context, host string) ([]netip.Addr, error) {
		switch host {
		case "registry.ollama.ai":
			return []netip.Addr{netip.MustParseAddr("198.51.100.10")}, nil
		case "dd20bb891979d25aebc8bec07b2b3bbc.r2.cloudflarestorage.com":
			return []netip.Addr{netip.MustParseAddr("198.51.100.20")}, nil
		}
		return nil, context.DeadlineExceeded
	}
	return m, b, fx, fake
}

func aiInstall(t *testing.T, b *Backend, a ops.AiRuntimeSetArgs) ops.AiRuntimeStatus {
	t.Helper()
	st, err := b.AiRuntimeSet(context.Background(), a)
	if err != nil {
		t.Fatal(err)
	}
	b.ai.wg.Wait()
	st, err = b.AiRuntimeStatus(context.Background(), ops.NoArgs{})
	if err != nil {
		t.Fatal(err)
	}
	return st
}

func lastNft(f *hostexec.Fake) string {
	for i := len(f.Calls) - 1; i >= 0; i-- {
		if f.Calls[i] == hostexec.Nft+" -f -" {
			return string(f.Stdin[i])
		}
	}
	return ""
}

func TestAiRuntimeInstallsPinnedArtifactWithLimits(t *testing.T) {
	m, b, _, fake := aiFixture(t)
	st, err := b.AiRuntimeSet(context.Background(), aiArgs)
	if err != nil || st.State != "installing" || !st.Changed {
		t.Fatalf("set returns at once: %+v %v", st, err)
	}
	b.ai.wg.Wait()
	st, _ = b.AiRuntimeStatus(context.Background(), ops.NoArgs{})
	if st.State != "ready" || st.Version != "0.40.18" || st.Address != "10.77.0.8" || st.Port != 11434 || st.Error != "" {
		t.Fatalf("status: %+v", st)
	}
	if st.Limits != aiArgs.Limits {
		t.Errorf("limits read back: %+v", st.Limits)
	}
	// Incus limits from the settings
	cfg := m.instances[aiCell]["config"].(map[string]string)
	if cfg["limits.memory"] != "2560MiB" || cfg["limits.cpu"] != "2" || cfg[keyRole] != "ai" || cfg[keyIP] != "10.77.0.8" {
		t.Errorf("config: %v", cfg)
	}
	if root := m.instances[aiCell]["expanded_devices"].(map[string]any)["root"].(map[string]string); root["size"] != "12GiB" {
		t.Errorf("root disk: %v", root)
	}
	if m.instances[aiCell]["status"] != "Running" {
		t.Error("p-ai must run")
	}
	// download inside the cell: https only, pinned URL, checksum checked, no pipe, no shell
	log := strings.Join(m.execLog(), "\n")
	for _, want := range []string{
		aiCell + " /usr/bin/curl --fail --silent --show-error --location --proto =https --tlsv1.2 --retry 3 --output " + aiArchive + " https://github.com/ollama/ollama/releases/download/v0.40.18/ollama-linux-amd64.tar.zst",
		aiCell + " sha256sum -- " + aiArchive,
		aiCell + " /usr/bin/tar --zstd -C /usr/local -xf " + aiArchive,
		aiCell + " /usr/bin/systemctl enable ollama",
	} {
		if !strings.Contains(log, want) {
			t.Errorf("missing step %q in\n%s", want, log)
		}
	}
	for _, bad := range []string{"sh -c", "bash", "| sh", "install.sh"} {
		if strings.Contains(log, bad) {
			t.Errorf("no shell/installer script: found %q", bad)
		}
	}
	unit := string(m.files[aiCell+"\x00"+aiUnitPath])
	for _, want := range []string{"OLLAMA_HOST=10.77.0.8:11434", "OLLAMA_KEEP_ALIVE=5m", "User=ollama", "ExecStart=/usr/local/bin/ollama serve", "NoNewPrivileges=true"} {
		if !strings.Contains(unit, want) {
			t.Errorf("unit lacks %q:\n%s", want, unit)
		}
	}
	if strings.Contains(unit, "0.0.0.0") {
		t.Error("Ollama listens on the cell address only")
	}
	// network: strict egress without exceptions; only p-panel reaches port 11434
	if eg := (instance{Config: cfg}).egress(); eg.Mode != "strict" || len(eg.Allow) != 0 {
		t.Errorf("egress of p-ai: %+v", eg)
	}
	nft := lastNft(fake)
	if !strings.Contains(nft, "ip saddr 10.77.0.7 ip daddr 10.77.0.8 tcp dport 11434 ct state new accept") {
		t.Errorf("the control plane cell must reach Ollama:\n%s", nft)
	}
	if strings.Count(nft, "tcp dport 11434") != 1 {
		t.Errorf("only one rule may open port 11434 by default:\n%s", nft)
	}
	if !strings.Contains(nft, `iifname "nexusbr0" ip saddr 10.77.0.8 drop`) {
		t.Errorf("p-ai has no other way out:\n%s", nft)
	}
}

func TestAiRuntimeChecksumMismatchAborts(t *testing.T) {
	m, b, fx, _ := aiFixture(t)
	fx.sum = strings.Repeat("0", 64)
	st := aiInstall(t, b, aiArgs)
	if st.State != "error" || st.Error != ops.CodeAiChecksumMismatch {
		t.Fatalf("status: %+v", st)
	}
	log := strings.Join(m.execLog(), "\n")
	if strings.Contains(log, "--zstd") || strings.Contains(log, "systemctl enable ollama") {
		t.Errorf("nothing may be unpacked or enabled after a mismatch:\n%s", log)
	}
	if !strings.Contains(log, aiCell+" /usr/bin/rm -f -- "+aiArchive) {
		t.Error("the archive must be deleted")
	}
	if _, ok := m.files[aiCell+"\x00"+aiReadyMk]; ok {
		t.Error("no ready marker")
	}
	// a model cannot be pulled into a runtime that is not ready
	if _, err := b.AiModelPull(context.Background(), ops.AiModelArgs{Name: "llama3.2:1b"}); err == nil || err.(*ops.Error).Code != ops.CodeAiRuntimeNotReady {
		t.Errorf("pull: %v", err)
	}
}

func TestAiRuntimeSetIsIdempotentAndAppliesLimits(t *testing.T) {
	m, b, _, _ := aiFixture(t)
	aiInstall(t, b, aiArgs)
	curls := strings.Count(strings.Join(m.execLog(), "\n"), "/usr/bin/curl")
	st, err := b.AiRuntimeSet(context.Background(), aiArgs)
	if err != nil || st.State != "ready" || st.Changed {
		t.Fatalf("second set changes nothing: %+v %v", st, err)
	}
	a := aiArgs
	a.Limits = ops.AiLimits{MemoryMB: 3072, DiskGB: 20, CPUs: 3, KeepAliveMinutes: 30}
	st, err = b.AiRuntimeSet(context.Background(), a)
	if err != nil || st.State != "ready" || !st.Changed || st.Limits != a.Limits {
		t.Fatalf("new limits: %+v %v", st, err)
	}
	cfg := m.instances[aiCell]["config"].(map[string]string)
	if cfg["limits.memory"] != "3072MiB" || cfg["limits.cpu"] != "3" {
		t.Errorf("config: %v", cfg)
	}
	if root := m.instances[aiCell]["expanded_devices"].(map[string]any)["root"].(map[string]string); root["size"] != "20GiB" {
		t.Errorf("root disk: %v", root)
	}
	if !strings.Contains(string(m.files[aiCell+"\x00"+aiUnitPath]), "OLLAMA_KEEP_ALIVE=30m") {
		t.Error("the keep-alive time must reach the unit")
	}
	if strings.Count(strings.Join(m.execLog(), "\n"), "/usr/bin/curl") != curls {
		t.Error("nothing is downloaded again")
	}
}

func TestAiRuntimeUnknownVersionAndCells(t *testing.T) {
	_, b, _, fake := aiFixture(t)
	a := aiArgs
	a.Version = "9.9.9"
	if _, err := b.AiRuntimeSet(context.Background(), a); err == nil || err.(*ops.Error).Code != ops.CodeAiVersionUnknown {
		t.Errorf("only pinned versions: %v", err)
	}
	a = aiArgs
	a.AllowCells = []string{cellA}
	if _, err := b.AiRuntimeSet(context.Background(), a); err == nil {
		t.Error("an allowed cell must exist")
	}
	createCell(t, b, cellA)
	aiInstall(t, b, a)
	nft := lastNft(fake)
	ip := b.platformIP("ai")
	if strings.Count(nft, "daddr "+ip+" tcp dport 11434") != 2 {
		t.Errorf("control plane and the named project cell:\n%s", nft)
	}
	// default: no project cell
	a.AllowCells = nil
	if _, err := b.AiRuntimeSet(context.Background(), a); err != nil {
		t.Fatal(err)
	}
	if strings.Count(lastNft(fake), "tcp dport 11434") != 1 {
		t.Errorf("without allowCells only the control plane:\n%s", lastNft(fake))
	}
}

func TestAiModelPullOpensRegistryOnlyDuringThePull(t *testing.T) {
	m, b, fx, fake := aiFixture(t)
	aiInstall(t, b, aiArgs)
	var egressDuring, hostsDuring string
	fx.onPull = func() { // runs inside the mock while `ollama pull` executes
		egressDuring = m.instances[aiCell]["config"].(map[string]string)[keyEgress]
		hostsDuring = string(m.files[aiCell+"\x00"+aiHosts])
	}
	r, err := b.AiModelPull(context.Background(), ops.AiModelArgs{Name: "llama3.2:1b"})
	if err != nil || r.State != "pulling" {
		t.Fatalf("pull: %+v %v", r, err)
	}
	b.ai.wg.Wait()
	for _, want := range []string{"198.51.100.10:443", "198.51.100.20:443"} {
		if !strings.Contains(egressDuring, want) {
			t.Errorf("egress during the pull lacks %s: %s", want, egressDuring)
		}
	}
	if strings.Contains(egressDuring, ":80") || strings.Count(egressDuring, ":443") != 2 {
		t.Errorf("only the registry hosts on 443: %s", egressDuring)
	}
	if !strings.Contains(hostsDuring, "198.51.100.10 registry.ollama.ai") || !strings.Contains(hostsDuring, "198.51.100.20 dd20bb891979d25aebc8bec07b2b3bbc.r2.cloudflarestorage.com") {
		t.Errorf("registry addresses pinned in /etc/hosts: %q", hostsDuring)
	}
	// afterwards closed again
	cfg := m.instances[aiCell]["config"].(map[string]string)
	if eg := (instance{Config: cfg}).egress(); eg.Mode != "strict" || len(eg.Allow) != 0 {
		t.Errorf("egress after the pull: %+v", eg)
	}
	if strings.Contains(string(m.files[aiCell+"\x00"+aiHosts]), "registry.ollama.ai") {
		t.Error("pins removed after the pull")
	}
	if strings.Contains(lastNft(fake), "198.51.100") {
		t.Error("the firewall is closed after the pull")
	}
	var sawOpen bool
	for _, s := range fake.Stdin {
		sawOpen = sawOpen || strings.Contains(string(s), "198.51.100.10")
	}
	if !sawOpen {
		t.Error("the firewall must have opened the registry during the pull")
	}
	if !m.saw(aiCell+" "+aiBinary+" pull llama3.2:1b") || m.execOptsHave(t, "OLLAMA_HOST", "10.77.0.8:11434") == false {
		t.Error("fixed argv and the Ollama address as environment")
	}
	list, err := b.AiModelList(context.Background(), ops.NoArgs{})
	if err != nil || len(list.Models) != 1 || list.Models[0].Name != "llama3.2:1b" || list.Models[0].State != "ready" || !list.Models[0].Loaded || list.Models[0].SizeBytes != 1_300_000_000 {
		t.Fatalf("list: %+v %v", list, err)
	}
	st, _ := b.AiRuntimeStatus(context.Background(), ops.NoArgs{})
	if len(st.LoadedModels) != 1 || st.LoadedModels[0] != "llama3.2:1b" {
		t.Errorf("loaded: %v", st.LoadedModels)
	}
	if _, err := b.AiModelDelete(context.Background(), ops.AiModelArgs{Name: "llama3.2:1b"}); err != nil {
		t.Fatal(err)
	}
	if _, err := b.AiModelDelete(context.Background(), ops.AiModelArgs{Name: "llama3.2:1b"}); err == nil || err.(*ops.Error).Code != ops.CodeAiModelNotFound {
		t.Errorf("delete twice: %v", err)
	}
}

func TestAiModelPullFailureIsReportedAndClosesEgress(t *testing.T) {
	m, b, fx, _ := aiFixture(t)
	aiInstall(t, b, aiArgs)
	fx.pullFail = true
	if _, err := b.AiModelPull(context.Background(), ops.AiModelArgs{Name: "nope"}); err != nil {
		t.Fatal(err)
	}
	b.ai.wg.Wait()
	list, _ := b.AiModelList(context.Background(), ops.NoArgs{})
	if len(list.Models) != 1 || list.Models[0].State != "failed" || list.Models[0].Error != "ai.model_pull_failed" {
		t.Fatalf("list: %+v", list)
	}
	if eg := (instance{Config: m.instances[aiCell]["config"].(map[string]string)}).egress(); len(eg.Allow) != 0 {
		t.Errorf("closed after a failed pull: %+v", eg)
	}
}

func TestAiRuntimeRemoveDeletesTheCell(t *testing.T) {
	m, b, _, fake := aiFixture(t)
	aiInstall(t, b, aiArgs)
	a := aiArgs
	a.Enabled = false
	st, err := b.AiRuntimeSet(context.Background(), a)
	if err != nil || st.State != "absent" {
		t.Fatalf("remove: %+v %v", st, err)
	}
	if _, ok := m.instances[aiCell]; ok {
		t.Error("p-ai must be gone")
	}
	if strings.Contains(lastNft(fake), "11434") {
		t.Error("the firewall rule goes with the cell")
	}
	// removing again is fine
	if st, err = b.AiRuntimeSet(context.Background(), a); err != nil || st.State != "absent" {
		t.Errorf("remove twice: %+v %v", st, err)
	}
}

// execOptsHave reports whether an exec carried the environment variable with that value.
func (m *mockIncus) execOptsHave(t *testing.T, key, val string) bool {
	t.Helper()
	for _, o := range m.execOpts {
		if env, ok := o["environment"].(map[string]any); ok && env[key] == val {
			return true
		}
	}
	return false
}

func TestAiModelNamesAreStrict(t *testing.T) {
	for _, ok := range []string{"llama3.2:1b", "qwen2.5-coder:7b-instruct-q4_K_M", "library/llama3.2", "mistral"} {
		if !ops.ValidAiModel(ok) {
			t.Errorf("%q must be valid", ok)
		}
	}
	for _, bad := range []string{"", "-rf", "a b", "a;b", "x$(id)", "evil.example.com/x", "evil.example.com:443/x:1", "../x", "a/b/c", "UPPER", "a:", "a\nb", "http://x/y", "a`b`"} {
		if ops.ValidAiModel(bad) {
			t.Errorf("%q must be refused", bad)
		}
	}
}
