package installer

import (
	"os"
	"path/filepath"
	"strings"
	"syscall"
	"testing"
)

const goodConf = "# c\nDOMAIN=example.com\nINGRESS=direct\nPANEL_PORT=4200\nAPPROVAL_LISTEN=127.0.0.1:18730\nAPPROVAL_ORIGIN=https://freigabe.example.com\nALLOW_HOST_SHELL=1\nRELEASE_BASE=https://github.com/PROXCLOUT/Open-Nexus/releases/download\n"

func TestConfAndArgs(t *testing.T) {
	c, err := ParseConf([]byte(goodConf))
	if err != nil {
		t.Fatal(err)
	}
	got := strings.Join(c.Args("1.3.0"), " ")
	want := "--domain example.com --ingress direct --panel-port 4200 --approval-listen 127.0.0.1:18730 --approval-origin https://freigabe.example.com --allow-host-shell --version 1.3.0 --yes --lang en"
	if got != want {
		t.Errorf("%s", got)
	}
	if c.ReleaseURL("1.3.0") != "https://github.com/PROXCLOUT/Open-Nexus/releases/download/v1.3.0" {
		t.Errorf("%s", c.ReleaseURL("1.3.0"))
	}
	tun, err := ParseConf([]byte("DOMAIN=a.example.org\nINGRESS=tunnel\nRELEASE_BASE=https://github.com/o/r/releases/download\n"))
	if err != nil || strings.Join(tun.Args("2.0.0"), " ") != "--domain a.example.org --ingress tunnel --version 2.0.0 --yes --lang en" {
		t.Errorf("%v %v", tun.Args("2.0.0"), err)
	}
}

func TestConfRefusesBadRecords(t *testing.T) {
	for name, body := range map[string]string{
		"domain injection": strings.Replace(goodConf, "example.com\n", "example.com;id\n", 1),
		"uppercase":        strings.Replace(goodConf, "DOMAIN=example.com", "DOMAIN=Example.com", 1),
		"ingress":          strings.Replace(goodConf, "INGRESS=direct", "INGRESS=both", 1),
		"port low":         strings.Replace(goodConf, "4200", "80", 1),
		"port text":        strings.Replace(goodConf, "4200", "4x00", 1),
		"tunnel with port": strings.Replace(goodConf, "INGRESS=direct", "INGRESS=tunnel", 1),
		"half approval":    strings.Replace(goodConf, "APPROVAL_ORIGIN=https://freigabe.example.com\n", "", 1),
		"http origin":      strings.Replace(goodConf, "https://freigabe", "http://freigabe", 1),
		"shell no page":    "DOMAIN=example.com\nINGRESS=tunnel\nALLOW_HOST_SHELL=1\nRELEASE_BASE=https://github.com/o/r/releases/download\n",
		"base host":        strings.Replace(goodConf, "github.com", "github.com.evil.example", 1),
		"base dotdot":      strings.Replace(goodConf, "PROXCLOUT/Open-Nexus", "../x", 1),
		"base missing":     strings.Replace(goodConf, "RELEASE_BASE=https://github.com/PROXCLOUT/Open-Nexus/releases/download\n", "", 1),
		"duplicate":        goodConf + "DOMAIN=other.com\n",
		"unknown key":      goodConf + "TUNNEL_TOKEN=secret\n",
		"no equals":        goodConf + "garbage\n",
		"shell flag":       strings.Replace(goodConf, "ALLOW_HOST_SHELL=1", "ALLOW_HOST_SHELL=yes", 1),
	} {
		if _, err := ParseConf([]byte(body)); err == nil {
			t.Errorf("%s accepted", name)
		}
	}
}

func TestCompareAndInstalledVersion(t *testing.T) {
	for _, c := range []struct {
		a, b string
		want int
	}{{"1.2.0", "1.2.0", 0}, {"1.10.0", "1.9.0", 1}, {"1.2.9", "1.3.0", -1}, {"2.0.0", "1.99.99", 1}, {"0.1.3", "0.1.4", -1}} {
		if got := Compare(c.a, c.b); got != c.want {
			t.Errorf("%s %s: %d", c.a, c.b, got)
		}
	}
	d := t.TempDir()
	link := filepath.Join(d, "current")
	_ = os.Symlink("/opt/opennexus-os/releases/0.1.3", link)
	if v, ok := InstalledVersion(link); !ok || v != "0.1.3" {
		t.Errorf("%q %v", v, ok)
	}
	_ = os.Remove(link)
	_ = os.Symlink("/opt/opennexus-os/releases/0.1.3-rc1", link)
	if _, ok := InstalledVersion(link); ok {
		t.Error("pre-release dir is not a plain version")
	}
}

func TestStatusRoundTrip(t *testing.T) {
	root := filepath.Join(t.TempDir(), "u")
	if _, ok := ReadStatus(root); ok {
		t.Fatal("empty")
	}
	if err := WriteStatus(root, Status{State: StateRunning, Version: "1.3.0", StartedAt: "x"}); err != nil {
		t.Fatal(err)
	}
	if s, ok := ReadStatus(root); !ok || s.State != StateRunning {
		t.Errorf("%+v", s)
	}
	_ = os.WriteFile(filepath.Join(root, "status.json"), []byte(`{"state":"bogus","version":"1.3.0"}`), 0o600)
	if _, ok := ReadStatus(root); ok {
		t.Error("unknown state")
	}
}

func TestWriteStatusDoesNotFollowTmpSymlink(t *testing.T) {
	root := t.TempDir()
	victim := filepath.Join(t.TempDir(), "victim")
	_ = os.WriteFile(victim, []byte("keep"), 0o600)
	if err := os.Symlink(victim, filepath.Join(root, "status.json.tmp")); err != nil {
		t.Fatal(err)
	}
	if err := WriteStatus(root, Status{State: StateRunning, Version: "1.3.0", StartedAt: "x"}); err != nil {
		t.Fatal(err)
	}
	if b, _ := os.ReadFile(victim); string(b) != "keep" {
		t.Errorf("clobbered: %q", b)
	}
}

func TestReadSafeRefusesSymlinkFifoOversize(t *testing.T) {
	d := t.TempDir()
	_ = os.WriteFile(filepath.Join(d, "f"), []byte("0123456789"), 0o600)
	_ = os.Symlink(filepath.Join(d, "f"), filepath.Join(d, "l"))
	if err := syscall.Mkfifo(filepath.Join(d, "p"), 0o600); err != nil {
		t.Fatal(err)
	}
	if b, err := ReadSafe(filepath.Join(d, "f"), 10); err != nil || len(b) != 10 {
		t.Errorf("regular: %v", err)
	}
	for name, limit := range map[string]int64{"f": 9, "l": 100, "p": 100} {
		if _, err := ReadSafe(filepath.Join(d, name), limit); err == nil {
			t.Errorf("%s accepted", name)
		}
	}
}
