package incus

import (
	"context"
	"encoding/json"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

func testCronJobs(service *string) []ops.CronJob {
	return []ops.CronJob{
		{ID: "job00000001", Schedule: "*/15 * * * *", Timezone: "Europe/Berlin", Command: "php artisan schedule:run && echo 'ok'", Service: service, Enabled: true, TimeoutSeconds: 120},
		{ID: "job00000002", Schedule: "0 3 * * *", Timezone: "UTC", Command: "backup.sh", Enabled: false, TimeoutSeconds: 600},
	}
}

func TestCronSetWritesTheCellsCrontab(t *testing.T) {
	m, b := newMock(t)
	ctx := context.Background()
	createCell(t, b, cellA)
	m.instances[cellA]["config"].(map[string]string)[svcKey(svcA)] = `{"kind":"website","port":80,"units":["caddy.service"]}`
	m.exec = func(argv []string) (int, string) {
		if argv[0] == "/usr/bin/test" && argv[len(argv)-1] == cronMarker {
			return 1, ""
		}
		if argv[0] == "/usr/bin/realpath" {
			return 0, argv[len(argv)-1] + "\n"
		}
		return 0, ""
	}
	svc := svcA
	res, err := b.CronSet(ctx, ops.CronSetArgs{Cell: cellA, Jobs: testCronJobs(&svc)})
	if err != nil || res.Installed != 2 || res.Active != 1 {
		t.Fatalf("%+v %v", res, err)
	}
	tab := string(m.files[cellA+"\x00/etc/cron.d/nexus"])
	if tab != ops.RenderCrontab(testCronJobs(&svc)) || !strings.Contains(tab, "*/15 * * * * project nexus-cron job00000001 120 Europe/Berlin -- 'php artisan schedule:run && echo '\\''ok'\\'''") {
		t.Errorf("crontab:\n%s", tab)
	}
	if !strings.Contains(tab, "#0 3 * * * project nexus-cron job00000002") {
		t.Errorf("a disabled job is a comment:\n%s", tab)
	}
	if h := m.fileHdr[cellA+"\x00/etc/cron.d/nexus"]; h.Get("X-Incus-uid") != "0" || h.Get("X-Incus-mode") != "0644" {
		t.Errorf("the crontab must be root-owned: %v", h)
	}
	wrapper := string(m.files[cellA+"\x00/usr/local/bin/nexus-cron"])
	if !strings.Contains(wrapper, "timeout -k 10") || m.fileHdr[cellA+"\x00/usr/local/bin/nexus-cron"].Get("X-Incus-mode") != "0755" {
		t.Errorf("wrapper: %q", wrapper)
	}
	if got := string(m.files[cellA+"\x00/etc/nexus-cron/cwd.d/job00000001"]); got != "/srv/project/www\n" {
		t.Errorf("service job runs in the root of its service: %q", got)
	}
	if got := string(m.files[cellA+"\x00/etc/nexus-cron/cwd.d/job00000002"]); got != "/srv/project\n" {
		t.Errorf("environment job: %q", got)
	}
	var stored []ops.CronJob
	if err := json.Unmarshal(m.files[cellA+"\x00/etc/nexus-cron/jobs.json"], &stored); err != nil || len(stored) != 2 {
		t.Errorf("stored jobs: %v %v", stored, err)
	}
	if !m.saw("apt-get -o DPkg::Lock::Timeout=300 install -y -q --no-install-recommends cron") || !m.saw("systemctl enable cron.service") || !m.saw("systemctl start cron.service") {
		t.Errorf("the cron daemon of the cell must run: %v", m.execLog())
	}
	// an unknown service is refused before anything is written
	other := "s-00000000000000000000000000"
	m.files = map[string][]byte{}
	if _, err := b.CronSet(ctx, ops.CronSetArgs{Cell: cellA, Jobs: testCronJobs(&other)}); err == nil {
		t.Error("unknown service")
	}
	if len(m.files) != 0 {
		t.Errorf("nothing may be written for an unknown service: %v", m.files)
	}
	// an empty list removes crontab and stored state
	if _, err := b.CronSet(ctx, ops.CronSetArgs{Cell: cellA}); err != nil || !m.saw("rm -rf -- /etc/cron.d/nexus /etc/nexus-cron") {
		t.Errorf("empty list: %v %v", err, m.execLog())
	}
}

func TestCronRunUsesTheStoredJobOnly(t *testing.T) {
	m, b := newMock(t)
	ctx := context.Background()
	createCell(t, b, cellA)
	if _, err := b.CronRun(ctx, ops.CronRunArgs{Cell: cellA, JobID: "job00000001"}); err == nil || err.(*ops.Error).Code != ops.CodeCronNotFound {
		t.Fatalf("nothing stored yet: %v", err)
	}
	if _, err := b.CronSet(ctx, ops.CronSetArgs{Cell: cellA, Jobs: testCronJobs(nil)}); err != nil {
		t.Fatal(err)
	}
	m.execs, m.execOpts = nil, nil
	m.exec = func(argv []string) (int, string) { return 3, "hello\n" }
	r, err := b.CronRun(ctx, ops.CronRunArgs{Cell: cellA, JobID: "job00000001"})
	if err != nil || r.ExitCode != 3 || r.Output != "hello\n" || r.StartedAt == "" {
		t.Fatalf("%+v %v", r, err)
	}
	if len(m.execs) != 1 {
		t.Fatalf("one process: %v", m.execLog())
	}
	want := []string{cellA, "/usr/local/bin/nexus-cron", "job00000001", "120", "Europe/Berlin", "--", "php artisan schedule:run && echo 'ok'"}
	if strings.Join(m.execs[0], "\x00") != strings.Join(want, "\x00") {
		t.Errorf("fixed argument vector, the command as ONE argument: %q", m.execs[0])
	}
	if o := m.execOpts[0]; o["user"] != float64(projectUID) || o["group"] != float64(projectUID) {
		t.Errorf("as the project user, never root: %v", o)
	}
	if _, err := b.CronRun(ctx, ops.CronRunArgs{Cell: cellA, JobID: "job99999999"}); err == nil || err.(*ops.Error).Code != ops.CodeCronNotFound {
		t.Errorf("unknown job: %v", err)
	}
	// 124 (timeout) is a result, not an error
	m.exec = func([]string) (int, string) { return 124, "" }
	if r, err := b.CronRun(ctx, ops.CronRunArgs{Cell: cellA, JobID: "job00000002"}); err != nil || r.ExitCode != 124 {
		t.Errorf("%+v %v", r, err)
	}
}
