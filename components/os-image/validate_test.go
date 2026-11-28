package osimage

// Static validation of the OS image definition. No root, no mkosi, no network.
// A passing test proves the files are consistent; it does NOT prove the image builds or boots.

import (
	"bufio"
	"encoding/json"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"testing"
)

type section map[string][]string // key -> all values (lists allowed)
type ini map[string]section

func parseINI(t *testing.T, path string) ini {
	t.Helper()
	f, err := os.Open(path)
	if err != nil {
		t.Fatal(err)
	}
	defer f.Close()
	out := ini{}
	cur := ""
	lastKey := ""
	sc := bufio.NewScanner(f)
	for n := 1; sc.Scan(); n++ {
		raw := sc.Text()
		line := strings.TrimSpace(raw)
		if line == "" || strings.HasPrefix(line, "#") || strings.HasPrefix(line, ";") {
			continue
		}
		if strings.HasPrefix(line, "[") {
			if !strings.HasSuffix(line, "]") {
				t.Fatalf("%s:%d: broken section header", path, n)
			}
			cur = line[1 : len(line)-1]
			if out[cur] == nil {
				out[cur] = section{}
			}
			lastKey = ""
			continue
		}
		if cur == "" {
			t.Fatalf("%s:%d: key outside section", path, n)
		}
		if (raw[0] == ' ' || raw[0] == '\t') && lastKey != "" { // continuation line (mkosi lists)
			out[cur][lastKey] = append(out[cur][lastKey], line)
			continue
		}
		k, v, ok := strings.Cut(line, "=")
		if !ok {
			t.Fatalf("%s:%d: no key=value: %q", path, n, line)
		}
		k, v = strings.TrimSpace(k), strings.TrimSpace(v)
		lastKey = k
		if v != "" {
			out[cur][k] = append(out[cur][k], v)
		} else if out[cur][k] == nil {
			out[cur][k] = []string{}
		}
	}
	return out
}

func (s section) one(k string) string {
	if v := s[k]; len(v) > 0 {
		return v[0]
	}
	return ""
}

func readFile(t *testing.T, p string) string {
	t.Helper()
	b, err := os.ReadFile(p)
	if err != nil {
		t.Fatal(err)
	}
	return string(b)
}

type pins struct {
	Debian struct {
		Release, Snapshot, Mirror string
	}
	SourceDateEpoch int64
	Cloudflared     struct {
		Version, KeyFingerprint string
	}
	Updates struct {
		Base     string
		Channels []string
		Tries    int `json:"triesLeft"`
	}
}

func loadPins(t *testing.T) pins {
	var p pins
	if err := json.Unmarshal([]byte(readFile(t, "pins.json")), &p); err != nil {
		t.Fatal(err)
	}
	return p
}

func TestPins(t *testing.T) {
	p := loadPins(t)
	if p.Debian.Release != "trixie" {
		t.Errorf("release %q", p.Debian.Release)
	}
	if !regexp.MustCompile(`^\d{8}T\d{6}Z$`).MatchString(p.Debian.Snapshot) {
		t.Errorf("snapshot %q is not a pinned date", p.Debian.Snapshot)
	}
	if !regexp.MustCompile(`^\d+\.\d+\.\d+$`).MatchString(p.Cloudflared.Version) {
		t.Errorf("cloudflared version not pinned: %q", p.Cloudflared.Version)
	}
	// SOURCE_DATE_EPOCH must be the snapshot date.
	want, err := exec.Command("date", "-u", "-d", p.Debian.Snapshot[:4]+"-"+p.Debian.Snapshot[4:6]+"-"+p.Debian.Snapshot[6:8], "+%s").Output()
	if err == nil {
		if got := strconv.FormatInt(p.SourceDateEpoch, 10); got != strings.TrimSpace(string(want)) {
			t.Errorf("sourceDateEpoch %s does not match snapshot day (%s)", got, strings.TrimSpace(string(want)))
		}
	}
	// same fingerprint as the dev host setup (one rule for the third-party key)
	hs := readFile(t, "../../scripts/host-setup.sh")
	if !strings.Contains(hs, `CLOUDFLARE_KEY_FPR="`+p.Cloudflared.KeyFingerprint+`"`) {
		t.Error("cloudflared key fingerprint differs from scripts/host-setup.sh")
	}
	if p.Updates.Tries != 3 {
		t.Errorf("triesLeft %d, want 3", p.Updates.Tries)
	}
}

func TestMkosiConf(t *testing.T) {
	p := loadPins(t)
	c := parseINI(t, "mkosi.conf")
	d, ct, o := c["Distribution"], c["Content"], c["Output"]
	if d.one("Distribution") != "debian" || d.one("Release") != p.Debian.Release {
		t.Error("Distribution/Release")
	}
	if d.one("Mirror") != p.Debian.Mirror || !strings.Contains(d.one("Mirror"), "snapshot.debian.org/archive/debian/"+p.Debian.Snapshot) {
		t.Errorf("Mirror %q not the pinned snapshot", d.one("Mirror"))
	}
	if d.one("Architecture") != "x86-64" {
		t.Error("Architecture")
	}
	for k, v := range map[string]string{"Bootable": "yes", "UnifiedKernelImages": "yes", "Verity": "signed", "SecureBoot": "yes", "Bootloader": "systemd-boot"} {
		if ct.one(k) != v {
			t.Errorf("[Content] %s=%q, want %q", k, ct.one(k), v)
		}
	}
	if o.one("Format") != "disk" {
		t.Error("Format=disk")
	}
	if c["Build"].one("Incremental") != "no" {
		t.Error("Incremental=no (reproducible)")
	}
	pk := map[string]bool{}
	for _, x := range ct["Packages"] {
		pk[x] = true
	}
	for _, need := range []string{"incus", "nftables", "systemd-sysupdate", "systemd-repart", "systemd-boot", "systemd-ukify", "cloudflared", "linux-image-amd64", "gnupg"} {
		if !pk[need] {
			t.Errorf("package %s missing", need)
		}
	}
	for _, bad := range []string{"openssh-server", "sudo", "docker.io", "docker-ce", "telnet", "ftp"} {
		if pk[bad] {
			t.Errorf("package %s must not be in the image (no shell access by default)", bad)
		}
	}
	// keys only at build time
	for _, k := range []string{"SecureBootKey", "SecureBootCertificate", "VerityKey", "VerityCertificate", "Password", "RootPassword"} {
		if len(ct[k]) > 0 {
			t.Errorf("%s must not be set in the repo", k)
		}
	}
	// cloudflared pin in apt preferences matches pins.json
	pref := readFile(t, "mkosi.pkgmngr/etc/apt/preferences.d/cloudflare")
	if !strings.Contains(pref, "Pin: version "+p.Cloudflared.Version+"\nPin-Priority: 1001") || !strings.Contains(pref, "Pin: origin pkg.cloudflare.com\nPin-Priority: -1") {
		t.Error("apt preferences do not pin cloudflared as in pins.json / block other packages of the third-party source")
	}
	if !strings.Contains(readFile(t, "mkosi.pkgmngr/etc/apt/sources.list.d/cloudflared.list"), "signed-by=") {
		t.Error("cloudflared source without signed-by")
	}
	// build.sh must set the epoch and take keys from the environment
	bs := readFile(t, "build.sh")
	for _, s := range []string{"SOURCE_DATE_EPOCH", "--source-date-epoch", "--secure-boot-key", "--verity-key", "keyFingerprint", "verify"} {
		if !strings.Contains(bs, s) {
			t.Errorf("build.sh lacks %q", s)
		}
	}
}

var typeGUID = map[string]string{ // x86-64
	"esp":            "c12a7328-f81f-11d2-ba4b-00a0c93ec93b",
	"usr":            "8484680c-9521-48c6-9c11-b0720656f69e",
	"usr-verity":     "77ff5f63-e7b6-4633-acf4-1565b864c0e6",
	"usr-verity-sig": "8f461b0d-14ee-4e81-9aa9-049b6fb97abd",
	"root":           "4f68bce3-e8cd-4db1-96e7-fbcaf984b709",
}

func partTypes(t *testing.T, dir string) map[string]int {
	files, _ := filepath.Glob(filepath.Join(dir, "*.conf"))
	if len(files) == 0 {
		t.Fatalf("no definitions in %s", dir)
	}
	n := map[string]int{}
	for _, f := range files {
		if !regexp.MustCompile(`^\d\d-[a-z0-9-]+\.conf$`).MatchString(filepath.Base(f)) {
			t.Errorf("%s: name must be NN-name.conf", f)
		}
		p := parseINI(t, f)["Partition"]
		ty := p.one("Type")
		if _, ok := typeGUID[ty]; !ok {
			t.Errorf("%s: unknown partition type %q", f, ty)
		}
		n[ty]++
		if p.one("Label") == "" {
			t.Errorf("%s: Label missing", f)
		}
	}
	return n
}

func TestRepart(t *testing.T) {
	b := partTypes(t, "mkosi.repart")
	for ty, want := range map[string]int{"esp": 1, "usr": 2, "usr-verity": 2, "usr-verity-sig": 2, "root": 1} {
		if b[ty] != want {
			t.Errorf("mkosi.repart: %d x %s, want %d", b[ty], ty, want)
		}
	}
	// slot A is populated and verity-protected, slot B is empty for sysupdate
	a := parseINI(t, "mkosi.repart/10-usr-a.conf")["Partition"]
	if a.one("Verity") != "data" || a.one("CopyFiles") != "/usr:/" {
		t.Error("usr-a must be verity data copied from /usr")
	}
	if parseINI(t, "mkosi.repart/11-usr-a-verity.conf")["Partition"].one("Verity") != "hash" ||
		parseINI(t, "mkosi.repart/12-usr-a-verity-sig.conf")["Partition"].one("Verity") != "signature" {
		t.Error("verity hash/signature definitions")
	}
	for _, f := range []string{"20-usr-b", "21-usr-b-verity", "22-usr-b-verity-sig"} {
		if parseINI(t, "mkosi.repart/"+f+".conf")["Partition"].one("Label") != "_empty" {
			t.Errorf("%s must be _empty", f)
		}
	}
	if parseINI(t, "mkosi.repart/30-root.conf")["Partition"].one("Format") != "ext4" {
		t.Error("root format")
	}
	r := partTypes(t, "rootfs/usr/lib/repart.d")
	if r["usr"] != 1 || r["usr-verity"] != 1 || r["usr-verity-sig"] != 1 || r["root"] != 1 {
		t.Errorf("runtime repart.d: %v", r)
	}
}

func TestSysupdate(t *testing.T) {
	files, _ := filepath.Glob("rootfs/usr/lib/sysupdate.d/*.transfer")
	if len(files) != 4 {
		t.Fatalf("want 4 transfers (usr, verity, verity-sig, uki), got %d", len(files))
	}
	chans := loadPins(t).Updates.Channels
	feed := readFile(t, "../../contracts/update-feed.md")
	for _, c := range chans {
		if !strings.Contains(feed, "`"+c+"`") {
			t.Errorf("channel %s not in contracts/update-feed.md", c)
		}
	}
	if strings.Join(chans, ",") != "stable,candidate,edge" {
		t.Errorf("channels %v", chans)
	}
	seenTypes := map[string]bool{}
	for _, f := range files {
		x := parseINI(t, f)
		tr, src, tg := x["Transfer"], x["Source"], x["Target"]
		if tr.one("Verify") != "yes" {
			t.Errorf("%s: Verify=yes required (signed source)", f)
		}
		if tr.one("ProtectVersion") != "%A" {
			t.Errorf("%s: ProtectVersion=%%A (never overwrite the running version)", f)
		}
		if src.one("Type") != "url-file" || !strings.HasPrefix(src.one("Path"), "https://") {
			t.Errorf("%s: source must be https url-file", f)
		}
		if !strings.HasSuffix(src.one("Path"), "/stable") {
			t.Errorf("%s: default channel must be stable", f)
		}
		sp, tp := src.one("MatchPattern"), tg.one("MatchPattern")
		if !strings.Contains(sp, "@v") || !strings.Contains(tp, "@v") {
			t.Errorf("%s: patterns need @v", f)
		}
		if n, _ := strconv.Atoi(tg.one("InstancesMax")); n != 2 {
			t.Errorf("%s: InstancesMax must be 2 (current + next/previous)", f)
		}
		if strings.HasSuffix(f, "20-uki.transfer") {
			if tg.one("Type") != "regular-file" || tg.one("Path") != "/EFI/Linux" || tg.one("PathRelativeTo") != "boot" {
				t.Errorf("%s: UKI target", f)
			}
			if tg.one("TriesLeft") != "3" || tg.one("TriesDone") != "0" || !strings.Contains(tp, "+@l") {
				t.Errorf("%s: boot counting (tries=3) missing", f)
			}
			continue
		}
		if tg.one("Type") != "partition" || tg.one("Path") != "auto" {
			t.Errorf("%s: partition target", f)
		}
		ty := tg.one("MatchPartitionType")
		if _, ok := typeGUID[ty]; !ok {
			t.Errorf("%s: partition type %q", f, ty)
		}
		seenTypes[ty] = true
		if !strings.HasPrefix(tp, ty+"_@v") {
			t.Errorf("%s: target pattern %q must start with %s_@v (matches repart labels)", f, tp, ty)
		}
		if !strings.Contains(sp, "@u") {
			t.Errorf("%s: partition source needs @u", f)
		}
	}
	for _, ty := range []string{"usr", "usr-verity", "usr-verity-sig"} {
		if !seenTypes[ty] {
			t.Errorf("no transfer for %s", ty)
		}
	}
	// channel drop-ins: exactly the three channels, https, correct path
	for _, c := range chans {
		x := parseINI(t, "rootfs/usr/lib/opennexus/channels/"+c+".conf")
		if got := x["Source"].one("Path"); got != loadPins(t).Updates.Base+"/"+c {
			t.Errorf("channel %s path %q", c, got)
		}
	}
	m, _ := filepath.Glob("rootfs/usr/lib/opennexus/channels/*.conf")
	if len(m) != 3 {
		t.Errorf("%d channel files, want 3", len(m))
	}
}

func TestUnits(t *testing.T) {
	nx := parseINI(t, "rootfs/usr/lib/systemd/system/nexusd.service")
	svc := nx["Service"]
	for _, k := range []string{"NoNewPrivileges=true", "ProtectSystem=strict", "ProtectHome=true", "PrivateTmp=true", "ProtectKernelModules=true",
		"ProtectKernelTunables=true", "ProtectControlGroups=true", "RestrictNamespaces=true", "RestrictRealtime=true", "RestrictSUIDSGID=true",
		"LockPersonality=true", "SystemCallArchitectures=native"} {
		kk, vv, _ := strings.Cut(k, "=")
		if svc.one(kk) != vv {
			t.Errorf("nexusd.service: %s missing", k)
		}
	}
	if !strings.Contains(svc.one("RestrictAddressFamilies"), "AF_UNIX") || strings.Contains(svc.one("RestrictAddressFamilies"), "AF_PACKET") {
		t.Error("RestrictAddressFamilies")
	}
	if strings.Contains(svc.one("ReadWritePaths"), "/etc/opennexus") {
		t.Error("nexusd must not be able to write /etc/opennexus (approvers)")
	}
	if !strings.Contains(strings.Join(svc["ExecStart"], " "), "--backend incus") {
		t.Error("nexusd backend")
	}
	fw := readFile(t, "rootfs/usr/lib/systemd/system/opennexus-cell-firewall.service")
	if !regexp.MustCompile(`(?m)^Before=.*\bincus\.service\b`).MatchString(fw) || !strings.Contains(fw, "RequiredBy=incus.service") || strings.Contains(fw, "ConditionPathExists") {
		t.Error("cell firewall must run before incus, be required by it, and fail closed")
	}
	if !strings.Contains(readFile(t, "rootfs/usr/lib/systemd/system/incus.service.d/10-opennexus-cell-firewall.conf"), "nft list table inet opennexus") {
		t.Error("incus drop-in")
	}
	// boot-complete -> health gate -> bless-boot
	bc := readFile(t, "rootfs/usr/lib/systemd/system/boot-complete.target.d/10-opennexus.conf")
	if !strings.Contains(bc, "Requires=opennexus-health-gate.service") || !strings.Contains(bc, "After=opennexus-health-gate.service") {
		t.Error("boot-complete.target must depend on the health gate")
	}
	gate := readFile(t, "rootfs/usr/libexec/opennexus/health-gate")
	for _, s := range []string{"nexusd.service", "incus.service", "opennexus-cell-firewall.service", "nft list table inet opennexus", "LoaderBootCountPath", "reboot"} {
		if !strings.Contains(gate, s) {
			t.Errorf("health-gate lacks %q", s)
		}
	}
	preset := readFile(t, "rootfs/usr/lib/systemd/system-preset/50-opennexus.preset")
	for _, s := range []string{"enable systemd-bless-boot.service", "enable opennexus-health-gate.service", "enable opennexus-cell-firewall.service", "enable systemd-sysupdate.timer", "disable ssh.service"} {
		if !strings.Contains(preset, s) {
			t.Errorf("preset lacks %q", s)
		}
	}
	// every unit named in the preset exists (ours)
	for _, l := range strings.Split(preset, "\n") {
		if f := strings.Fields(l); len(f) == 2 && strings.HasPrefix(f[1], "opennexus-") || len(f) == 2 && f[1] == "nexusd.service" {
			if _, err := os.Stat("rootfs/usr/lib/systemd/system/" + f[1]); err != nil {
				t.Errorf("preset names missing unit %s", f[1])
			}
		}
	}
}

func TestNoSecrets(t *testing.T) {
	priv := regexp.MustCompile(`-----BEGIN [A-Z ]*PRIVATE KEY-----`)
	sus := regexp.MustCompile(`(?i)(password|secret|api[_-]?token)\s*[:=]\s*['"]?[A-Za-z0-9+/=_-]{12,}`)
	filepath.Walk(".", func(p string, info os.FileInfo, err error) error {
		if err != nil || info.IsDir() {
			if info != nil && info.IsDir() && (info.Name() == "build" || info.Name() == "keyrings") {
				return filepath.SkipDir
			}
			return nil
		}
		ext := strings.ToLower(filepath.Ext(p))
		if ext == ".key" || ext == ".pem" || ext == ".p12" || ext == ".pfx" || ext == ".gpg" || ext == ".asc" {
			t.Errorf("%s: key material has no place in the repo", p)
		}
		if strings.HasSuffix(p, "_test.go") {
			return nil
		}
		b, _ := os.ReadFile(p)
		if priv.Match(b) || sus.Match(b) {
			t.Errorf("%s looks like it contains a secret", p)
		}
		return nil
	})
}

func TestShellSyntax(t *testing.T) {
	scripts := []string{"build.sh", "installer/rescue-install.sh"}
	m, _ := filepath.Glob("rootfs/usr/libexec/opennexus/*")
	scripts = append(scripts, m...)
	for _, s := range scripts {
		if out, err := exec.Command("bash", "-n", s).CombinedOutput(); err != nil {
			t.Errorf("bash -n %s: %v\n%s", s, err, out)
		}
		if info, _ := os.Stat(s); info == nil || info.Mode()&0o111 == 0 {
			t.Errorf("%s not executable", s)
		}
		if !strings.HasPrefix(readFile(t, s), "#!/bin/bash\n") {
			t.Errorf("%s: shebang", s)
		}
	}
	if p, err := exec.LookPath("shellcheck"); err == nil {
		for _, s := range scripts {
			if out, err := exec.Command(p, "-S", "warning", s).CombinedOutput(); err != nil {
				t.Logf("shellcheck %s (informational):\n%s", s, out)
			}
		}
	}
}

func TestFirstbootNeverEmitsPrivateKeys(t *testing.T) {
	iss := readFile(t, "rootfs/usr/libexec/opennexus/issue")
	if strings.Contains(iss, "node.key") || strings.Contains(iss, "PRIVATE") {
		t.Error("issue banner must only use public data")
	}
}

// Operations drift guard (same values as scripts/host-setup.sh): restart policy, OOM protection, relay, host shell as its own unit.
func TestOperationsUnits(t *testing.T) {
	const U = "rootfs/usr/lib/systemd/system/"
	nx := parseINI(t, U+"nexusd.service")
	if nx["Service"].one("Restart") != "always" || nx["Service"].one("OOMScoreAdjust") != "-900" || nx["Unit"].one("StartLimitIntervalSec") != "0" {
		t.Error("nexusd.service: Restart=always, OOMScoreAdjust=-900, StartLimitIntervalSec=0 (like host-setup.sh)")
	}
	if strings.Contains(readFile(t, U+"nexusd.service"), "allow-host-shell") {
		t.Error("nexusd.service must not hard-wire --allow-host-shell (NEXUSD_ALLOW_HOST_SHELL in nexusd.env switches it on)")
	}
	cf := parseINI(t, U+"cloudflared.service")
	if cf["Service"].one("Restart") != "always" || cf["Service"].one("MemoryMax") == "" {
		t.Error("cloudflared.service: Restart=always and a memory limit")
	}
	rl := readFile(t, U+"nexus-relay.service")
	for _, s := range []string{"User=nexus-relay", "ProtectSystem=strict", "IPAddressDeny=any", "MemoryMax=512M", "--listen 127.0.0.1:7720", "/etc/nexus-relay/trusted-keys.pem"} {
		if !strings.Contains(rl, s) {
			t.Errorf("nexus-relay.service lacks %q", s)
		}
	}
	if !strings.Contains(readFile(t, "rootfs/usr/lib/systemd/system-preset/50-opennexus.preset"), "enable nexus-relay.service") {
		t.Error("preset must enable nexus-relay.service")
	}
	if !strings.Contains(readFile(t, "rootfs/usr/lib/sysusers.d/opennexus.conf"), "nexus-relay") {
		t.Error("sysusers: user nexus-relay")
	}
	// ADR-0027: the host shell is a separate, unsandboxed unit pair that is shipped but NOT enabled by the preset
	hs := readFile(t, U+"opennexus-hostshell@.service")
	if !strings.Contains(hs, "nexusd hostshell-helper") || !strings.Contains(hs, "StandardInput=socket") {
		t.Error("opennexus-hostshell@.service must run `nexusd hostshell-helper` on the accepted socket")
	}
	for _, sandbox := range []string{"ProtectSystem", "PrivateTmp", "NoNewPrivileges", "ProtectHome", "RestrictNamespaces"} {
		if strings.Contains(hs, sandbox) {
			t.Errorf("opennexus-hostshell@.service is the root shell: %s would make it a restricted shell", sandbox)
		}
	}
	so := readFile(t, U+"opennexus-hostshell.socket")
	if !strings.Contains(so, "SocketMode=0600") || !strings.Contains(so, "MaxConnections=1") || !strings.Contains(so, "Accept=yes") {
		t.Error("opennexus-hostshell.socket: 0600, one connection, Accept=yes")
	}
	if strings.Contains(readFile(t, "rootfs/usr/lib/systemd/system-preset/50-opennexus.preset"), "hostshell") {
		t.Error("the host shell must stay off by default (not in the preset)")
	}
	for _, f := range []string{"rootfs/usr/lib/sysctl.d/90-opennexus.conf", "rootfs/usr/lib/systemd/journald.conf.d/10-opennexus.conf", U + "incus.service.d/20-opennexus-oom.conf", "rootfs/usr/lib/opennexus/opennexus.env"} {
		if _, err := os.Stat(f); err != nil {
			t.Errorf("missing %s", f)
		}
	}
	bs := readFile(t, "build.sh")
	for _, s := range []string{"scripts/opennexus.sh", "opennexus.bash-completion", "main.version"} {
		if !strings.Contains(bs, s) {
			t.Errorf("build.sh stage lacks %q", s)
		}
	}
	mk := readFile(t, "mkosi.conf")
	for _, s := range []string{"restic", "openssh-client"} {
		if !strings.Contains(mk, s) {
			t.Errorf("mkosi.conf: package %s (backups use the host restic, like host-setup.sh)", s)
		}
	}
}
