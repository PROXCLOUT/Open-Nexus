package hostexec

import (
	"context"
	"errors"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/installer"
)

func withRoot(t *testing.T) string {
	t.Helper()
	old, oldRun := UpdateRoot, RunRoot
	UpdateRoot = filepath.Join(t.TempDir(), "update")
	RunRoot = filepath.Join(t.TempDir(), "run")
	t.Cleanup(func() { UpdateRoot, RunRoot = old, oldRun })
	return UpdateRoot
}

func TestInstallerModeAllowlist(t *testing.T) {
	r := withRoot(t)
	d := r + "/1.3.0"
	good := []struct {
		bin  string
		args []string
	}{
		{SSHKeygen, []string{"-Y", "verify", "-f", d + "/allowed_signers", "-I", "release@opennexus", "-n", "opennexus-release", "-s", d + "/SHA256SUMS.sig"}},
		{Systemctl, []string{"is-active", "opennexus-update.service"}},
		{SystemdRun, []string{"--unit=opennexus-update", "--collect", "--property=RuntimeDirectory=opennexus-update", "--property=RuntimeDirectoryMode=0700", "--property=StateDirectory=opennexus-update", "--property=StateDirectoryMode=0755", "--property=RuntimeMaxSec=2700", "--description=OpenNexus update 1.3.0", installer.NexusdBin, "update-run", "1.3.0"}},
		{RunRoot + "/install.sh", []string{"--domain", "example.com", "--ingress", "tunnel", "--version", "1.3.0", "--yes", "--lang", "en"}},
		{SSHKeygen, []string{"-Y", "verify", "-f", RunRoot + "/allowed_signers", "-I", "release@opennexus", "-n", "opennexus-release", "-s", RunRoot + "/SHA256SUMS.sig"}},
		{RunRoot + "/install.sh", []string{"--domain", "example.com", "--ingress", "direct", "--panel-port", "4200", "--approval-listen", "127.0.0.1:18730", "--approval-origin", "https://freigabe.example.com", "--allow-host-shell", "--version", "1.3.0", "--yes", "--lang", "en"}},
	}
	for _, g := range good {
		if err := Check(g.bin, g.args); err != nil {
			t.Errorf("%s %v: %v", g.bin, g.args, err)
		}
	}
	bad := []struct {
		bin  string
		args []string
	}{
		// ssh-keygen: only the verify form on our own files
		{SSHKeygen, []string{"-Y", "sign", "-f", d + "/allowed_signers", "-I", "release@opennexus", "-n", "opennexus-release", "-s", d + "/SHA256SUMS.sig"}},
		{SSHKeygen, []string{"-Y", "verify", "-f", "/etc/passwd", "-I", "release@opennexus", "-n", "opennexus-release", "-s", d + "/SHA256SUMS.sig"}},
		{SSHKeygen, []string{"-Y", "verify", "-f", d + "/allowed_signers", "-I", "root", "-n", "opennexus-release", "-s", d + "/SHA256SUMS.sig"}},
		{SSHKeygen, []string{"-Y", "verify", "-f", d + "/allowed_signers", "-I", "release@opennexus", "-n", "file", "-s", d + "/SHA256SUMS.sig"}},
		{SSHKeygen, []string{"-Y", "verify", "-f", d + "/../x/allowed_signers", "-I", "release@opennexus", "-n", "opennexus-release", "-s", d + "/SHA256SUMS.sig"}},
		{SSHKeygen, []string{"-Y", "verify", "-f", d + "/allowed_signers", "-I", "release@opennexus", "-n", "opennexus-release", "-s", r + "/1.4.0/SHA256SUMS.sig"}},
		{SSHKeygen, []string{"-t", "ed25519"}},
		{SSHKeygen, []string{"-Y", "verify", "-f", RunRoot + "/allowed_signers", "-I", "release@opennexus", "-n", "opennexus-release", "-s", d + "/SHA256SUMS.sig"}},
		{SSHKeygen, []string{"-Y", "verify", "-f", RunRoot + "/x/allowed_signers", "-I", "release@opennexus", "-n", "opennexus-release", "-s", RunRoot + "/SHA256SUMS.sig"}},
		{SystemdRun, []string{"--unit=opennexus-update", "--collect", "--property=RuntimeDirectory=opennexus-update", "--property=RuntimeDirectoryMode=0755", "--property=StateDirectory=opennexus-update", "--property=StateDirectoryMode=0755", "--property=RuntimeMaxSec=2700", "--description=OpenNexus update 1.3.0", installer.NexusdBin, "update-run", "1.3.0"}},
		{SystemdRun, []string{"--unit=opennexus-update", "--collect", "--property=RuntimeDirectory=opennexus-update", "--property=RuntimeDirectoryMode=0700", "--property=StateDirectory=opennexus-update", "--property=StateDirectoryMode=0755", "--property=RuntimeMaxSec=2700", "--property=User=nobody", "--description=OpenNexus update 1.3.0", installer.NexusdBin, "update-run", "1.3.0"}},
		// N4: version in argv forms must be strict n.n.n
		{RunRoot + "/install.sh", []string{"--domain", "example.com", "--ingress", "tunnel", "--version", "1.3", "--yes", "--lang", "en"}},
		{RunRoot + "/install.sh", []string{"--domain", "example.com", "--ingress", "tunnel", "--version", "1.3.0-rc1", "--yes", "--lang", "en"}},
		{RunRoot + "/install.sh", []string{"--domain", "example.com", "--ingress", "tunnel", "--version", "01.3.0", "--yes", "--lang", "en"}},
		{SystemdRun, []string{"--unit=opennexus-update", "--collect", "--property=RuntimeDirectory=opennexus-update", "--property=RuntimeDirectoryMode=0700", "--property=StateDirectory=opennexus-update", "--property=StateDirectoryMode=0755", "--property=RuntimeMaxSec=2700", "--description=OpenNexus update 1.3", installer.NexusdBin, "update-run", "1.3"}},
		// the per-version unit names of the old form are gone (one fixed unit)
		{Systemctl, []string{"is-active", "opennexus-update-1.3.0.service"}},
		{SystemdRun, []string{"--unit=opennexus-update-1.3.0", "--collect", "--property=RuntimeDirectory=opennexus-update", "--property=RuntimeDirectoryMode=0700", "--property=StateDirectory=opennexus-update", "--property=StateDirectoryMode=0755", "--property=RuntimeMaxSec=2700", "--description=OpenNexus update 1.3.0", installer.NexusdBin, "update-run", "1.3.0"}},
		// systemctl: only is-active of the update unit
		{Systemctl, []string{"is-active", "sshd.service"}},
		{Systemctl, []string{"start", "opennexus-update.service"}},
		{Systemctl, []string{"stop", "opennexus-update.service"}},
		// systemd-run: exactly the one form
		{SystemdRun, []string{"--unit=opennexus-update", "--collect", "--property=RuntimeDirectory=opennexus-update", "--property=RuntimeDirectoryMode=0700", "--property=StateDirectory=opennexus-update", "--property=StateDirectoryMode=0755", "--property=RuntimeMaxSec=2700", "--description=OpenNexus update 1.3.0", "/bin/true", "update-run", "1.3.0"}},
		{SystemdRun, []string{"--unit=opennexus-update", "--collect", "--property=RuntimeDirectory=opennexus-update", "--property=RuntimeDirectoryMode=0700", "--property=StateDirectory=opennexus-update", "--property=StateDirectoryMode=0755", "--property=RuntimeMaxSec=2700", "--description=OpenNexus update 1.3.0", installer.NexusdBin, "update-run", "1.4.0"}},
		{SystemdRun, []string{"--unit=sshd", "--collect", "--property=RuntimeDirectory=opennexus-update", "--property=RuntimeDirectoryMode=0700", "--property=StateDirectory=opennexus-update", "--property=StateDirectoryMode=0755", "--property=RuntimeMaxSec=2700", "--description=OpenNexus update 1.3.0", installer.NexusdBin, "update-run", "1.3.0"}},
		{SystemdRun, []string{"--unit=opennexus-update", "--collect", "--property=RuntimeDirectory=opennexus-update", "--property=RuntimeDirectoryMode=0700", "--property=StateDirectory=opennexus-update", "--property=StateDirectoryMode=0755", "--property=RuntimeMaxSec=2700", "--description=OpenNexus update 1.3.0", installer.NexusdBin, "update-run", "1.3.0", "--extra"}},
		{SystemdRun, []string{"--scope", "--unit=opennexus-update", "--collect", "--property=RuntimeDirectory=opennexus-update", "--property=RuntimeDirectoryMode=0700", "--property=StateDirectory=opennexus-update", "--property=StateDirectoryMode=0755", "--property=RuntimeMaxSec=2700", "--description=OpenNexus update 1.3.0", installer.NexusdBin, "update-run", "1.3.0"}},
		{SystemdRun, []string{"--unit=opennexus-update", "--collect", "--property=RuntimeDirectory=opennexus-update", "--property=RuntimeDirectoryMode=0700", "--property=StateDirectory=opennexus-update", "--property=StateDirectoryMode=0755", "--property=RuntimeMaxSec=2700", "--description=OpenNexus update 1.3.0", installer.NexusdBin, "update-run", "1.3.0; id"}},
		// the script: only below the update root, only the recorded option grammar
		{RunRoot + "/evil.sh", []string{"--domain", "example.com", "--ingress", "tunnel", "--version", "1.3.0", "--yes", "--lang", "en"}},
		{d + "/install.sh", []string{"--domain", "example.com", "--ingress", "tunnel", "--version", "1.3.0", "--yes", "--lang", "en"}},
		{"/tmp/1.3.0/install.sh", []string{"--domain", "example.com", "--ingress", "tunnel", "--version", "1.3.0", "--yes", "--lang", "en"}},
		{RunRoot + "/x/install.sh", []string{"--domain", "example.com", "--ingress", "tunnel", "--version", "1.3.0", "--yes", "--lang", "en"}},
		{RunRoot + "/install.sh", []string{"--domain", "example.com", "--ingress", "tunnel", "--version", "1.3.0", "--yes", "--lang", "en", "--uninstall"}},
		{RunRoot + "/install.sh", []string{"--uninstall", "--purge-data"}},
		{RunRoot + "/install.sh", []string{"--domain", "x;id.com", "--ingress", "tunnel", "--version", "1.3.0", "--yes", "--lang", "en"}},
		{RunRoot + "/install.sh", []string{"--domain", "example.com", "--ingress", "tunnel", "--panel-port", "4200", "--version", "1.3.0", "--yes", "--lang", "en"}},
		{RunRoot + "/install.sh", []string{"--domain", "example.com", "--ingress", "direct", "--version", "1.3.0", "--yes", "--lang", "en"}},
		{RunRoot + "/install.sh", []string{"--domain", "example.com", "--ingress", "tunnel", "--tunnel-token-file", "/etc/shadow", "--version", "1.3.0", "--yes", "--lang", "en"}},
		{RunRoot + "/install.sh", []string{"--domain", "example.com", "--ingress", "tunnel", "--approval-listen", "127.0.0.1:1", "--version", "1.3.0", "--yes", "--lang", "en"}},
		{RunRoot + "/install.sh", []string{"--domain", "example.com", "--ingress", "tunnel", "--version", "1.3.0", "--yes"}},
	}
	for _, b := range bad {
		if err := Check(b.bin, b.args); !errors.Is(err, ErrNotAllowed) {
			t.Errorf("must be refused: %s %v (%v)", b.bin, b.args, err)
		}
	}
}

// The real runner starts the verified script directly (no shell) with exactly the recorded vector, HOME=/root, output to the unit's journal.
func TestInstallerScriptRunsWithExactArgv(t *testing.T) {
	withRoot(t)
	if err := os.MkdirAll(RunRoot, 0o700); err != nil {
		t.Fatal(err)
	}
	out := filepath.Join(t.TempDir(), "argv")
	script := "#!/usr/bin/env bash\nprintf '%s\\n' \"$@\" >" + out + "\necho \"HOME=$HOME\" >" + out + ".env\n"
	bin := RunRoot + "/install.sh"
	if err := os.WriteFile(bin, []byte(script), 0o700); err != nil {
		t.Fatal(err)
	}
	conf, err := installer.ParseConf([]byte("DOMAIN=example.com\nINGRESS=direct\nPANEL_PORT=4200\nRELEASE_BASE=https://github.com/PROXCLOUT/Open-Nexus/releases/download\n"))
	if err != nil {
		t.Fatal(err)
	}
	if _, err := (Exec{}).Run(context.Background(), bin, conf.Args("1.3.0"), nil); err != nil {
		t.Fatal(err)
	}
	got, _ := os.ReadFile(out)
	want := "--domain\nexample.com\n--ingress\ndirect\n--panel-port\n4200\n--version\n1.3.0\n--yes\n--lang\nen\n"
	if string(got) != want {
		t.Errorf("argv:\n%q\nwant:\n%q", got, want)
	}
	if env, _ := os.ReadFile(out + ".env"); string(env) != "HOME=/root\n" {
		t.Errorf("the installer needs HOME=/root: %q", env)
	}
	// a failing script surfaces as an error
	_ = os.WriteFile(bin, []byte("#!/usr/bin/env bash\nexit 3\n"), 0o700)
	if _, err := (Exec{}).Run(context.Background(), bin, conf.Args("1.3.0"), nil); err == nil || !strings.Contains(err.Error(), "exit status 3") {
		t.Errorf("exit code: %v", err)
	}
}

// The first real panel update failed with "fork/exec /run/opennexus-update/install.sh: permission denied": Debian mounts /run
// noexec. The verified copy must therefore run through bash and must not need the execute bit.
func TestInstallerScriptRunsWithoutExecuteBit(t *testing.T) {
	withRoot(t)
	if err := os.MkdirAll(RunRoot, 0o700); err != nil {
		t.Fatal(err)
	}
	marker := filepath.Join(t.TempDir(), "ran")
	script := "#!/usr/bin/env bash\nprintf '%s|' \"$0\" \"$@\" >" + marker + "\n"
	if err := os.WriteFile(RunRoot+"/install.sh", []byte(script), 0o600); err != nil {
		t.Fatal(err)
	}
	args := []string{"--domain", "example.com", "--ingress", "tunnel", "--version", "1.3.0", "--yes", "--lang", "en"}
	if _, err := (Exec{}).Run(context.Background(), RunRoot+"/install.sh", args, nil); err != nil {
		t.Fatalf("install.sh without execute bit: %v", err)
	}
	got, err := os.ReadFile(marker)
	if err != nil {
		t.Fatal(err)
	}
	if want := RunRoot + "/install.sh|" + strings.Join(args, "|") + "|"; string(got) != want {
		t.Fatalf("got %q, want %q", got, want)
	}
}
