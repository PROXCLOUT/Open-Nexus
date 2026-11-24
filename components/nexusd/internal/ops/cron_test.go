package ops

import (
	"strings"
	"testing"
)

func TestValidCronSchedule(t *testing.T) {
	for _, ok := range []string{"*/5 * * * *", "0 3 * * 1", "15,45 * * * *", "0 0 1 1 *", "*/15 9-17 * * 1-5", "0 */2 * * *", "30 4 1,15 * 0"} {
		if err := ValidCronSchedule(ok); err != nil {
			t.Errorf("%q: %v", ok, err)
		}
	}
	for _, bad := range []string{"", "* * * * *", "*/2 * * * *", "0,3 * * * *", "*/7 * * * *", "60 * * * *", "0 24 * * *", "0 0 0 * *", "0 0 * 13 *", "@daily", "0 0 * * mon", "0 0 * *", "0 0 * * * *", "5-1 * * * *", "0 0 */0 * *", "$(id) * * * *"} {
		if err := ValidCronSchedule(bad); err == nil {
			t.Errorf("%q must be refused", bad)
		}
	}
}

func TestCronJobValidate(t *testing.T) {
	good := CronJob{ID: "abcdefgh12", Schedule: "0 3 * * *", Timezone: "Europe/Berlin", Command: "php artisan queue:work --stop-when-empty", Enabled: true, TimeoutSeconds: 60}
	if err := good.Validate(); err != nil {
		t.Fatal(err)
	}
	for name, mut := range map[string]func(*CronJob){
		"id":       func(j *CronJob) { j.ID = "x" },
		"newline":  func(j *CronJob) { j.Command = "ls\nrm -rf /" },
		"empty":    func(j *CronJob) { j.Command = "" },
		"long":     func(j *CronJob) { j.Command = strings.Repeat("a", MaxCronCommand+1) },
		"zone":     func(j *CronJob) { j.Timezone = "../../etc" },
		"timeout":  func(j *CronJob) { j.TimeoutSeconds = 0 },
		"service":  func(j *CronJob) { s := "nope"; j.Service = &s },
		"schedule": func(j *CronJob) { j.Schedule = "* * * * *" },
	} {
		j := good
		mut(&j)
		if err := j.Validate(); err == nil {
			t.Errorf("%s must be refused", name)
		}
	}
}

func TestRenderCrontabQuotes(t *testing.T) {
	out := RenderCrontab([]CronJob{{ID: "abcdefgh12", Schedule: "0 3 * * *", Timezone: "UTC", Command: "echo '$(id)'", Enabled: true, TimeoutSeconds: 30}})
	if !strings.Contains(out, `-- 'echo '\''$(id)'\'''`+"\n") {
		t.Fatalf("command not quoted:\n%s", out)
	}
}
