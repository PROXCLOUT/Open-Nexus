package main

import (
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"sync"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/imageapproval"
)

func cliArgs(t *testing.T) (file string, base []string) {
	t.Helper()
	file = filepath.Join(t.TempDir(), "etc", "approved-images")
	return file, []string{"--file", file, "--state-dir", t.TempDir(), "--owner-uid", strconv.Itoa(os.Geteuid())}
}

// BC-23: approve shows name and digest, says where to compare, asks for the end of the digest; --yes skips it; no input is a refusal.
func TestImagesApproveAsksForConfirmation(t *testing.T) {
	file, base := cliArgs(t)
	uid := os.Geteuid()
	key := "ghcr.io/x/y@" + cliDigest
	args := append([]string{"approve", key}, base...)

	out, err := imagesRunIn(t, uid, "", args...) // no terminal input
	if err == nil || !strings.Contains(err.Error(), "--yes") {
		t.Fatalf("no input must refuse: %v", err)
	}
	for _, want := range []string{"ghcr.io/x/y", cliDigest, "second source", "skopeo inspect", "NOT a trusted source"} {
		if !strings.Contains(out, want) {
			t.Errorf("prompt lacks %q:\n%s", want, out)
		}
	}
	if _, err := imagesRunIn(t, uid, "aaaaaaaa\n", args...); err == nil {
		t.Fatal("a wrong confirmation must refuse")
	}
	if l := imageapproval.Load(file, imageapproval.Policy{UID: uid}); l.State == imageapproval.StateOK && len(l.Entries) != 0 {
		t.Fatal("nothing may be written without confirmation")
	}
	if _, err := imagesRunIn(t, uid, "cccccccc\n", args...); err != nil {
		t.Fatalf("the last eight characters confirm: %v", err)
	}
	if l := imageapproval.Load(file, imageapproval.Policy{UID: uid}); len(l.Entries) != 1 {
		t.Fatalf("approved: %+v", l)
	}
	key2 := "ghcr.io/x/z@" + cliDigest // --yes for scripts
	if _, err := imagesRunIn(t, uid, "", append([]string{"approve", key2, "--yes"}, base...)...); err != nil {
		t.Fatalf("--yes: %v", err)
	}
}

// BC-22c: revoke says honestly whether nexusd runs.
func TestImagesRevokeReportsWhetherNexusdRuns(t *testing.T) {
	_, base := cliArgs(t)
	uid := os.Geteuid()
	key := "ghcr.io/x/y@" + cliDigest
	old := nexusdState
	defer func() { nexusdState = old }()
	for state, want := range map[string]string{"active": "nexusd is running", "inactive": "NOT running", "unknown": "could not find out"} {
		nexusdState = func() string { return state }
		if _, err := imagesRun(t, uid, append([]string{"approve", key}, base...)...); err != nil {
			t.Fatal(err)
		}
		out, err := imagesRun(t, uid, append([]string{"revoke", key}, base...)...)
		if err != nil || !strings.Contains(out, want) {
			t.Errorf("%s: %q %v", state, out, err)
		}
	}
}

// BC-27: a long comment is refused (one long line would make nexusd refuse the whole list), control characters and a dirty SUDO_USER
// are cleaned, concurrent runs lose nothing, and a list nexusd would refuse is not edited.
func TestImagesListHardening(t *testing.T) {
	file, base := cliArgs(t)
	uid := os.Geteuid()
	key := func(n string) string { return "ghcr.io/x/" + n + "@" + cliDigest }

	if _, err := imagesRun(t, uid, append([]string{"approve", key("a"), "--comment", strings.Repeat("x", 201)}, base...)...); err == nil {
		t.Fatal("a 201 character comment must be refused")
	}
	if _, err := os.Stat(file); err == nil {
		t.Fatal("nothing may be written after the refusal")
	}
	t.Setenv("SUDO_USER", "eve\n"+key("evil")+" # pwned\x1b[31m")
	if _, err := imagesRun(t, uid, append([]string{"approve", key("a"), "--comment", "ok\x07 \u202e#\nghcr.io/x/evil@" + cliDigest}, base...)...); err != nil {
		t.Fatal(err)
	}
	if _, err := imagesRun(t, uid, append([]string{"approve", key("b")}, base...)...); err != nil {
		t.Fatal(err)
	}
	data, _ := os.ReadFile(file)
	if strings.Count(string(data), "\n") != 3 || strings.ContainsAny(string(data), "\x1b\x07") {
		t.Errorf("injected text reached the list:\n%q", data)
	}
	l := imageapproval.Load(file, imageapproval.Policy{UID: uid})
	if l.State != imageapproval.StateOK || len(l.Entries) != 2 || l.Approved("ghcr.io/x/evil", cliDigest) {
		t.Fatalf("list: %+v", l)
	}
	var wg sync.WaitGroup // concurrent runs: every approval survives
	for i := 0; i < 12; i++ {
		wg.Add(1)
		go func(i int) {
			defer wg.Done()
			if _, err := imagesRun(t, uid, append([]string{"approve", key("c" + strconv.Itoa(i))}, base...)...); err != nil {
				t.Error(err)
			}
		}(i)
	}
	wg.Wait()
	if l := imageapproval.Load(file, imageapproval.Policy{UID: uid}); len(l.Entries) != 14 {
		t.Errorf("a concurrent run lost a change: %d entries", len(l.Entries))
	}
	if m, _ := filepath.Glob(filepath.Join(filepath.Dir(file), ".approved-images-*")); len(m) != 0 {
		t.Errorf("temporary files left: %v", m)
	}
	if err := os.WriteFile(file, []byte(key("a")+" # "+strings.Repeat("x", 70<<10)+"\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	if _, err := imagesRun(t, uid, append([]string{"approve", key("z")}, base...)...); err == nil {
		t.Error("a list nexusd would refuse is not edited")
	}
}

func TestCleanUser(t *testing.T) {
	if got := cleanUser("al.ice-1_\n# x " + strings.Repeat("y", 100)); strings.ContainsAny(got, " #\n") || len(got) > 64 {
		t.Errorf("%q", got)
	}
}
