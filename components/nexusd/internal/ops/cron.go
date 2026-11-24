package ops

import (
	"regexp"
	"sort"
	"strconv"
	"strings"
	"unicode/utf8"
)

// Cron jobs of a cell (contracts/nexusd-ops.md, "Cron"). nexusd never runs a
// command on the host: `cron.set` writes the crontab (/etc/cron.d/nexus) of
// the cell, the cron daemon INSIDE the cell executes it as the unprivileged
// project user. `cron.run` triggers one stored job through the same
// in-cell daemon wrapper ("run now"); the caller sends only the job id, never a
// command.
const (
	MaxCronJobs         = 100
	MaxCronCommand      = 2000
	MaxCronTimeoutSecs  = 3600
	MinCronIntervalMins = 5
	MaxCronOutputTail   = 8 << 10
)

var (
	cronIDRe    = regexp.MustCompile(`^[A-Za-z0-9]{8,32}$`)
	cronZoneRe  = regexp.MustCompile(`^[A-Za-z][A-Za-z0-9_+/-]{0,63}$`)
	cronFieldRe = regexp.MustCompile(`^[0-9*/,-]{1,60}$`)
)

// CodeCronNotFound answers cron.run for an unknown job (404).
const CodeCronNotFound = "cron.not_found"

// CronJob is one entry of the crontab.
type CronJob struct {
	ID             string  `json:"id"`
	Schedule       string  `json:"schedule"` // 5 fields: minute hour day-of-month month day-of-week
	Timezone       string  `json:"timezone"` // IANA name
	Command        string  `json:"command"`  // executed by `/bin/sh -c` inside the cell
	Service        *string `json:"service"`  // working directory = root of this service; null = environment root
	Enabled        bool    `json:"enabled"`
	TimeoutSeconds int     `json:"timeoutSeconds"`
}

// CronSetArgs are the arguments of cron.set: the complete list of jobs of the cell.
type CronSetArgs struct {
	Cell string    `json:"cell"`
	Jobs []CronJob `json:"jobs"`
}

// Validate checks the cell and every job.
func (a CronSetArgs) Validate() error {
	if err := ValidName(a.Cell); err != nil {
		return err
	}
	if len(a.Jobs) > MaxCronJobs {
		return invalid("at most %d cron jobs", MaxCronJobs)
	}
	seen := map[string]bool{}
	for _, j := range a.Jobs {
		if err := j.Validate(); err != nil {
			return err
		}
		if seen[j.ID] {
			return invalid("duplicate cron job id")
		}
		seen[j.ID] = true
	}
	return nil
}

// Validate checks id, schedule, timezone, command, service and timeout.
func (j CronJob) Validate() error {
	if !cronIDRe.MatchString(j.ID) {
		return invalid("cron job id must be 8-32 letters or digits")
	}
	if err := ValidCronSchedule(j.Schedule); err != nil {
		return err
	}
	if !cronZoneRe.MatchString(j.Timezone) || strings.Contains(j.Timezone, "..") {
		return invalid("invalid timezone")
	}
	if j.Command == "" || len(j.Command) > MaxCronCommand || !utf8.ValidString(j.Command) {
		return invalid("command must be 1-%d characters of UTF-8", MaxCronCommand)
	}
	for _, r := range j.Command {
		if r < 0x20 || r == 0x7f {
			return invalid("command must not contain control characters or newlines")
		}
	}
	if j.Service != nil {
		if err := ValidService(*j.Service); err != nil {
			return err
		}
	}
	if j.TimeoutSeconds < 1 || j.TimeoutSeconds > MaxCronTimeoutSecs {
		return invalid("timeoutSeconds must be 1-%d", MaxCronTimeoutSecs)
	}
	return nil
}

var cronRanges = [5][2]int{{0, 59}, {0, 23}, {1, 31}, {1, 12}, {0, 7}}

// cronField expands one field to its sorted values.
func cronField(field string, lo, hi int) ([]int, bool) {
	if !cronFieldRe.MatchString(field) {
		return nil, false
	}
	set := map[int]bool{}
	for _, part := range strings.Split(field, ",") {
		step := 1
		if i := strings.IndexByte(part, '/'); i >= 0 {
			s, err := strconv.Atoi(part[i+1:])
			if err != nil || s < 1 {
				return nil, false
			}
			step, part = s, part[:i]
		}
		from, to := lo, hi
		switch {
		case part == "*":
		case strings.Contains(part, "-"):
			a, b, _ := strings.Cut(part, "-")
			x, e1 := strconv.Atoi(a)
			y, e2 := strconv.Atoi(b)
			if e1 != nil || e2 != nil || x > y {
				return nil, false
			}
			from, to = x, y
		default:
			x, err := strconv.Atoi(part)
			if err != nil {
				return nil, false
			}
			from, to = x, x
			if step != 1 {
				to = hi
			}
		}
		if from < lo || to > hi {
			return nil, false
		}
		for v := from; v <= to; v += step {
			set[v] = true
		}
	}
	out := make([]int, 0, len(set))
	for v := range set {
		out = append(out, v)
	}
	sort.Ints(out)
	return out, len(out) > 0
}

// ValidCronSchedule accepts 5 numeric fields (lists, ranges, steps, `*`; no
// names, no `@` macros) and refuses schedules that fire more often than every
// MinCronIntervalMins minutes.
func ValidCronSchedule(s string) error {
	fields := strings.Fields(s)
	if len(fields) != 5 || len(s) > 200 {
		return invalid("schedule needs 5 fields")
	}
	var minutes []int
	for i, f := range fields {
		v, ok := cronField(f, cronRanges[i][0], cronRanges[i][1])
		if !ok {
			return invalid("invalid schedule field %d", i+1)
		}
		if i == 0 {
			minutes = v
		}
	}
	for i := range minutes {
		next := minutes[(i+1)%len(minutes)]
		gap := next - minutes[i]
		if gap <= 0 {
			gap += 60
		}
		if len(minutes) > 1 && gap < MinCronIntervalMins {
			return invalid("schedule fires more often than every %d minutes", MinCronIntervalMins)
		}
	}
	return nil
}

// RenderCrontab renders the /etc/cron.d/nexus file: header and one line per job (disabled jobs as comment). Every line goes
// through the in-cell wrapper `nexus-cron <id> <timeout> <tz> -- <command>`: it sets the timezone, enforces the timeout and
// records the run; the command is passed as ONE shell-quoted argument.
func RenderCrontab(jobs []CronJob) string {
	var b strings.Builder
	b.WriteString("# managed by nexusd (cron.set); do not edit\nPATH=/usr/local/bin:/usr/bin:/bin\n")
	for _, j := range jobs {
		b.WriteString("# " + j.ID + "\n")
		line := j.Schedule + " project nexus-cron " + j.ID + " " + strconv.Itoa(j.TimeoutSeconds) + " " + j.Timezone + " -- " + shellQuote(j.Command) + "\n"
		if !j.Enabled {
			line = "#" + line
		}
		b.WriteString(line)
	}
	return b.String()
}

func shellQuote(s string) string { return "'" + strings.ReplaceAll(s, "'", `'\''`) + "'" }

// CronSetResult is the result of cron.set.
type CronSetResult struct {
	Installed int `json:"installed"` // jobs written
	Active    int `json:"active"`    // of them enabled
}

// CronRunArgs are the arguments of cron.run.
type CronRunArgs struct {
	Cell  string `json:"cell"`
	JobID string `json:"jobId"`
}

// Validate checks cell and job id.
func (a CronRunArgs) Validate() error {
	if err := ValidName(a.Cell); err != nil {
		return err
	}
	if !cronIDRe.MatchString(a.JobID) {
		return invalid("invalid job id")
	}
	return nil
}

// CronRunResult is the result of cron.run.
type CronRunResult struct {
	ExitCode   int    `json:"exitCode"` // 124 = timeout
	DurationMs int    `json:"durationMs"`
	Output     string `json:"output"` // last MaxCronOutputTail bytes of stdout+stderr
	StartedAt  string `json:"startedAt"`
}

func init() {
	cell := func(get func(any) string) func(any) (string, string) {
		return func(a any) (string, string) { return "cell", get(a) }
	}
	def[CronSetArgs]("cron.set", Spec{Resource: cell(func(a any) string { return a.(CronSetArgs).Cell })})
	def[CronRunArgs]("cron.run", Spec{Resource: cell(func(a any) string { return a.(CronRunArgs).Cell })})
}
