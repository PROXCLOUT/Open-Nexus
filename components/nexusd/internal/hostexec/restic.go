package hostexec

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"regexp"
	"strings"
	"time"
)

// restic and ssh-keyscan (Q22): backups to external targets run the host's restic.
//
// This is a reviewed exception like cloudflared (ADR-0016, addendum 2026-11-26): restic needs credentials in
// its environment and a variable argv (repository, tags, excludes), so it cannot be one of the fixed shapes of
// `allow`. CheckRestic is therefore a small grammar: global options, ONE verb, and for every following word
// either a literal flag or a value that matches the pattern of the flag before it. A word that matches no rule
// is refused; there is no shell, no free text, no option that runs a program except the ssh command line that
// nexusd builds itself (sftp.command, pattern below), and no `-r` value that starts with "-".
const (
	Restic     = "/usr/bin/restic"
	SSHKeyscan = "/usr/bin/ssh-keyscan"
)

// ResticRunner runs the allowlisted restic with the given environment (credentials, passphrase file path).
// stdout is returned on success; on failure the error carries the exit code and a secret-free stderr class
// (ResticClass); the raw stderr never leaves this package.
type ResticRunner interface {
	RunRestic(ctx context.Context, args, env []string, limit time.Duration) ([]byte, error)
}

// ResticError is a failed restic run.
type ResticError struct {
	Exit  int
	Class string // see classify
	// MetadataOnly: every error restic reported was a refused chmod/chown (the unit's RestrictSUIDSGID forbids setuid/setgid bits); the data is complete.
	MetadataOnly bool
	Detail       string // last lines of stderr for the operator log (ClassOther only; lines that could carry credentials are dropped)
}

func (e *ResticError) Error() string {
	return fmt.Sprintf("restic failed (exit %d, %s)", e.Exit, e.Class)
}

var reMetaErr = regexp.MustCompile(`^(chmod|lchown|chown|fchmodat|fchownat) [^:]+: operation not permitted$`)

// onlyMetadataErrors reports whether stderr holds at least one restic error line (`--json` or plain) and all of them are refused chmod/chown calls.
func onlyMetadataErrors(stderr string) bool {
	n := 0
	for _, l := range strings.Split(stderr, "\n") {
		l = strings.TrimSpace(l)
		if l == "" {
			continue
		}
		var m struct {
			Type  string `json:"message_type"`
			Error struct {
				Message string `json:"message"`
			} `json:"error"`
		}
		if json.Unmarshal([]byte(l), &m) != nil {
			return false
		}
		switch m.Type {
		case "error":
			if !reMetaErr.MatchString(m.Error.Message) {
				return false
			}
			n++
		case "exit_error": // "Fatal: There were N errors": the summary of the same errors
		default:
			return false
		}
	}
	return n > 0
}

// stderrDetail keeps the last three non-empty stderr lines (at most 600 bytes) without anything that looks like a credential.
func stderrDetail(stderr string) string {
	var keep []string
	for _, l := range strings.Split(stderr, "\n") {
		l = strings.TrimSpace(l)
		low := strings.ToLower(l)
		if l == "" || strings.Contains(low, "password") || strings.Contains(low, "secret") || strings.Contains(low, "aws_") || strings.Contains(low, "key") {
			continue
		}
		keep = append(keep, l)
	}
	if len(keep) > 3 {
		keep = keep[len(keep)-3:]
	}
	d := strings.Join(keep, " | ")
	if len(d) > 600 {
		d = d[:600]
	}
	return d
}

// Classes of a restic failure.
const (
	ClassWrongPassphrase = "wrong_passphrase"
	ClassNotFound        = "repository_not_found"
	ClassExists          = "repository_exists"
	ClassLocked          = "locked"
	ClassUnreachable     = "unreachable"
	ClassDenied          = "denied"
	ClassOther           = "other"
)

func classify(stderr string) string {
	s := strings.ToLower(stderr)
	switch {
	case strings.Contains(s, "wrong password") || strings.Contains(s, "no key found"):
		return ClassWrongPassphrase
	case strings.Contains(s, "already initialized") || strings.Contains(s, "already exists") && strings.Contains(s, "config"):
		return ClassExists
	case strings.Contains(s, "is there a repository") || strings.Contains(s, "does not exist") || strings.Contains(s, "no such file"):
		return ClassNotFound
	case strings.Contains(s, "unable to create lock") || strings.Contains(s, "repository is already locked"):
		return ClassLocked
	case strings.Contains(s, "permission denied") || strings.Contains(s, "access denied") || strings.Contains(s, "forbidden") || strings.Contains(s, "host key verification"):
		return ClassDenied
	case strings.Contains(s, "connection refused") || strings.Contains(s, "no route") || strings.Contains(s, "timeout") || strings.Contains(s, "no such host") || strings.Contains(s, "connection reset"):
		return ClassUnreachable
	}
	return ClassOther
}

var (
	reRepo    = regexp.MustCompile(`^[A-Za-z0-9/][A-Za-z0-9._:/@+=%\[\]-]{0,699}$`)
	reOptSFTP = regexp.MustCompile(`^sftp\.command=ssh [A-Za-z0-9 ._:/=@,+-]{1,500} -s sftp$`)
	reOptS3   = regexp.MustCompile(`^s3\.(bucket-lookup=(path|dns)|region=[A-Za-z0-9-]{1,40}|storage-class=[A-Z0-9_]{1,40})$`)
	reOptPack = regexp.MustCompile(`^(sftp|s3|rest|local)\.connections=[0-9]{1,2}$`)
	rePath    = regexp.MustCompile(`^/[A-Za-z0-9._/@+=,:-]{0,900}$`)
	reSnap    = regexp.MustCompile(`^([0-9a-f]{8,64}|latest)(:/[A-Za-z0-9._/@+=,:-]{0,900})?$`)
	reTag     = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9._:-]{0,63}$`)
	reGlob    = regexp.MustCompile(`^[A-Za-z0-9._/*?@+=-]{1,200}$`)
	reInt     = regexp.MustCompile(`^[0-9]{1,9}$`)
	rePct     = regexp.MustCompile(`^[0-9]{1,3}(\.[0-9])?%$`)
	reHost    = regexp.MustCompile(`^[A-Za-z0-9]([A-Za-z0-9.-]{0,251}[A-Za-z0-9])?$`)
	rePort    = regexp.MustCompile(`^[0-9]{1,5}$`)
)

// resticVerbs maps a verb to its literal flags (no value) and value flags (flag -> pattern); positionals are
// matched against `pos`.
var resticVerbs = map[string]struct {
	flags map[string]bool
	vals  map[string]*regexp.Regexp
	pos   *regexp.Regexp
	npos  int // maximum positionals
}{
	"init":      {flags: map[string]bool{}, vals: map[string]*regexp.Regexp{}, npos: 0},
	"backup":    {flags: map[string]bool{}, vals: map[string]*regexp.Regexp{"--tag": reTag, "--exclude": reGlob, "--limit-upload": reInt, "--limit-download": reInt, "--host": reTag}, pos: rePath, npos: 1},
	"check":     {flags: map[string]bool{"--read-data": true}, vals: map[string]*regexp.Regexp{"--read-data-subset": rePct}, npos: 0},
	"restore":   {flags: map[string]bool{}, vals: map[string]*regexp.Regexp{"--target": rePath, "--include": rePath}, pos: reSnap, npos: 1},
	"forget":    {flags: map[string]bool{"--prune": true, "--dry-run": true}, vals: map[string]*regexp.Regexp{"--keep-hourly": reInt, "--keep-daily": reInt, "--keep-weekly": reInt, "--keep-monthly": reInt, "--keep-yearly": reInt}, npos: 0},
	"stats":     {flags: map[string]bool{}, vals: map[string]*regexp.Regexp{"--mode": regexp.MustCompile(`^(raw-data|restore-size)$`)}, npos: 0},
	"snapshots": {flags: map[string]bool{}, vals: map[string]*regexp.Regexp{"--tag": reTag}, pos: reSnap, npos: 1},
	"ls":        {flags: map[string]bool{}, vals: map[string]*regexp.Regexp{}, pos: regexp.MustCompile(`^(([0-9a-f]{8,64}|latest)(:/[A-Za-z0-9._/@+=,:-]{0,900})?|/[A-Za-z0-9._/@+=,:-]{0,900})$`), npos: 2},
	"cat":       {npos: 1, pos: regexp.MustCompile(`^config$`)},
	"list":      {npos: 1, pos: regexp.MustCompile(`^locks$`)},
}

// CheckRestic reports whether args are an allowed restic argv.
func CheckRestic(args []string) error {
	bad := func(why string) error { return fmt.Errorf("%w: restic: %s", ErrNotAllowed, why) }
	i := 0
	// global options before the verb
	for i < len(args) {
		a := args[i]
		switch a {
		case "--json", "-q", "--quiet", "--no-lock":
			i++
			continue
		case "-r":
			if i+1 >= len(args) || !reRepo.MatchString(args[i+1]) || strings.Contains(args[i+1], "..") {
				return bad("repository")
			}
			i += 2
			continue
		case "-o":
			if i+1 >= len(args) || !(reOptSFTP.MatchString(args[i+1]) || reOptS3.MatchString(args[i+1]) || reOptPack.MatchString(args[i+1])) {
				return bad("option")
			}
			i += 2
			continue
		case "--password-file":
			if i+1 >= len(args) || !rePath.MatchString(args[i+1]) || strings.Contains(args[i+1], "..") {
				return bad("password file")
			}
			i += 2
			continue
		}
		break
	}
	if i >= len(args) {
		return bad("no verb")
	}
	v, ok := resticVerbs[args[i]]
	if !ok {
		return bad("verb")
	}
	if args[i] == "init" || args[i] == "backup" || args[i] == "check" || args[i] == "restore" || args[i] == "forget" || args[i] == "stats" || args[i] == "snapshots" || args[i] == "ls" || args[i] == "cat" || args[i] == "list" {
		// every verb needs -r and --password-file before it (a repository is never taken from the environment)
		hasR, hasP := false, false
		for _, a := range args[:i] {
			hasR = hasR || a == "-r"
			hasP = hasP || a == "--password-file"
		}
		if !hasR || !hasP {
			return bad("repository and password file are required")
		}
	}
	i++
	npos := 0
	for i < len(args) {
		a := args[i]
		if v.flags[a] {
			i++
			continue
		}
		if re, ok := v.vals[a]; ok {
			if i+1 >= len(args) || !re.MatchString(args[i+1]) || strings.Contains(args[i+1], "..") {
				return bad("value of " + a)
			}
			i += 2
			continue
		}
		if a == "--json" || a == "-q" {
			i++
			continue
		}
		if v.pos != nil && v.pos.MatchString(a) && !strings.Contains(a, "..") && npos < v.npos {
			npos++
			i++
			continue
		}
		return bad("argument")
	}
	return nil
}

// resticEnvKeys are the environment variables the caller may set (the credentials of the target types).
var resticEnvKeys = regexp.MustCompile(`^(AWS_ACCESS_KEY_ID|AWS_SECRET_ACCESS_KEY|AWS_DEFAULT_REGION|RESTIC_REST_USERNAME|RESTIC_REST_PASSWORD|RESTIC_CACHE_DIR|HOME)=`)

func checkEnv(env []string) error {
	for _, e := range env {
		if !resticEnvKeys.MatchString(e) {
			return fmt.Errorf("%w: restic env", ErrNotAllowed)
		}
	}
	return nil
}

// RunRestic runs restic through the one process starter (run.go) with the checked extra environment.
func (e Exec) RunRestic(ctx context.Context, args, env []string, limit time.Duration) ([]byte, error) {
	if limit <= 0 || limit > 6*time.Hour {
		limit = 30 * time.Minute
	}
	out, stderr, err := e.start(ctx, Restic, args, nil, env, limit)
	if err != nil {
		code := -1
		var ee *exitCode
		if errors.As(err, &ee) {
			code = ee.code
		}
		c := classify(string(stderr))
		re := &ResticError{Exit: code, Class: c, MetadataOnly: c == ClassOther && onlyMetadataErrors(string(stderr))}
		if c == ClassOther {
			re.Detail = stderrDetail(string(stderr))
		}
		return out, re
	}
	return out, nil
}

// ResticCall is one recorded call of the fake.
type ResticCall struct {
	Args, Env []string
}

// RunRestic records the call after the same checks as Exec and answers with Script (nil: empty success).
func (f *Fake) RunRestic(_ context.Context, args, env []string, _ time.Duration) ([]byte, error) {
	if err := CheckRestic(args); err != nil {
		return nil, err
	}
	if err := checkEnv(env); err != nil {
		return nil, err
	}
	f.Restic = append(f.Restic, ResticCall{Args: append([]string(nil), args...), Env: append([]string(nil), env...)})
	if f.Script != nil {
		return f.Script(args)
	}
	return nil, nil
}
