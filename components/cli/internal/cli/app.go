// Package cli implements the nexus command line client.
package cli

import (
	"bufio"
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"io"
	"net/http"
	"os"
	"sort"
	"strings"
	"text/tabwriter"
	"time"
)

// Version is set at build time (-ldflags "-X .../internal/cli.Version=...").
var Version = "dev"

// Exit codes.
const (
	ExitOK      = 0
	ExitError   = 1
	ExitUsage   = 2
	ExitAborted = 3
	ExitJobFail = 4
)

type exitError struct {
	code int
	msg  string
}

func (e *exitError) Error() string { return e.msg }

func usageErr(msg string) error { return &exitError{ExitUsage, msg} }

// globals are the flags every command accepts.
type globals struct {
	json, yes, verbose bool
	quiet              bool
	noWait             bool
	passwordStdin      bool
	lang, server       string
	subscription       string
	project            string
	env                string
	reauth             string // password (default) or totp
}

// App holds all dependencies, so tests can inject streams, HTTP and time.
type App struct {
	Stdin  io.Reader
	Stdout io.Writer
	Stderr io.Writer
	Getenv func(string) string
	HTTP   *http.Client
	Ctx    context.Context
	// StdinTTY reports whether stdin is an interactive terminal.
	StdinTTY func() bool
	// ReadSecret reads a password without echo; nil uses the terminal.
	ReadSecret func() (string, error)
	// Sleep waits for d or until the context ends.
	Sleep func(ctx context.Context, d time.Duration)
	// PollInterval is the job poll interval; LogInterval the log follow interval.
	PollInterval time.Duration
	LogInterval  time.Duration

	cat  catalog
	lang string
	opts globals
	cfg  Config
	in   *bufio.Reader
	// reauthToken is the short-lived X-Nexus-Reauth value (POST /auth/reauth).
	reauthToken   string
	tokenOverride string
}

// NewApp wires the app to the real process environment.
func NewApp(ctx context.Context) *App {
	return &App{
		Stdin:        os.Stdin,
		Stdout:       os.Stdout,
		Stderr:       os.Stderr,
		Getenv:       os.Getenv,
		HTTP:         &http.Client{Timeout: 60 * time.Second},
		Ctx:          ctx,
		StdinTTY:     func() bool { return isTerminal(os.Stdin.Fd()) },
		Sleep:        sleepCtx,
		PollInterval: time.Second,
		LogInterval:  2 * time.Second,
	}
}

func sleepCtx(ctx context.Context, d time.Duration) {
	t := time.NewTimer(d)
	defer t.Stop()
	select {
	case <-ctx.Done():
	case <-t.C:
	}
}

func (a *App) reader() *bufio.Reader {
	if a.in == nil {
		a.in = bufio.NewReader(a.Stdin)
	}
	return a.in
}

type handler func(a *App, args []string) error

var commands map[string]handler

func init() {
	commands = map[string]handler{
		"login":         cmdLogin,
		"status":        cmdStatus,
		"dns":           cmdDNS,
		"cron":          cmdCron,
		"ssh":           cmdSSH,
		"php":           cmdPHP,
		"store":         cmdStore,
		"settings":      cmdSettings,
		"completion":    cmdCompletion,
		"deploy":        servicesDeploy,
		"logs":          servicesLogs,
		"environments":  cmdEnvs,
		"logout":        cmdLogout,
		"whoami":        cmdWhoami,
		"tokens":        cmdTokens,
		"customers":     cmdCustomers,
		"subscriptions": cmdSubscriptions,
		"projects":      cmdProjects,
		"envs":          cmdEnvs,
		"services":      cmdServices,
		"domains":       cmdDomains,
		"backups":       cmdBackups,
		"jobs":          cmdJobs,
		"notifications": cmdNotifications,
		"system":        cmdSystem,
		"audit":         cmdAudit,
		"docs":          cmdDocs,
	}
}

// Run executes one invocation and returns the process exit code.
func (a *App) Run(args []string) int {
	a.cat = loadCatalog()
	a.lang = detectLang("", a.Getenv)
	a.reauthToken = ""
	cfg, err := a.loadConfig()
	if err != nil {
		fmt.Fprintln(a.Stderr, a.T("err.prefix")+": "+a.T("err.config", "error", err.Error()))
		return ExitError
	}
	a.cfg = cfg
	return a.finish(a.dispatch(args))
}

func (a *App) finish(err error) int {
	if err == nil {
		return ExitOK
	}
	var ee *exitError
	switch {
	case errors.As(err, &ee):
		if ee.msg != "" {
			if ee.code == ExitAborted {
				fmt.Fprintln(a.Stderr, ee.msg)
			} else {
				fmt.Fprintln(a.Stderr, a.T("err.prefix")+": "+ee.msg)
			}
		}
		return ee.code
	case errors.Is(err, context.Canceled):
		fmt.Fprintln(a.Stderr, a.T("confirm.aborted"))
		return ExitAborted
	}
	fmt.Fprintln(a.Stderr, a.T("err.prefix")+": "+err.Error())
	var pe *APIError
	if errors.As(err, &pe) {
		switch {
		case pe.Status == http.StatusUnauthorized && pe.Code != "mfa.invalid_code" && pe.Code != "auth.invalid_credentials":
			fmt.Fprintln(a.Stderr, a.T("err.login_hint"))
		case strings.HasPrefix(pe.Code, "approval.") || pe.Code == "serviceaccount.human_approval_required":
			fmt.Fprintln(a.Stderr, a.T("err.approval_hint"))
		}
	}
	return ExitError
}

func (a *App) dispatch(args []string) error {
	if len(args) == 0 {
		a.help(a.Stderr)
		return &exitError{ExitUsage, ""}
	}
	switch args[0] {
	case "-h", "--help", "help":
		a.help(a.Stdout)
		return nil
	case "--version", "version":
		fmt.Fprintln(a.Stdout, "nexus "+Version)
		return nil
	}
	if getAlias[args[0]] && len(args) > 1 && args[1] == "get" {
		args = append([]string{args[0], "show"}, args[2:]...)
	}
	h, ok := commands[args[0]]
	if !ok {
		return usageErr(a.T("err.unknown_command", "name", args[0]))
	}
	return h(a, args[1:])
}

func (a *App) help(w io.Writer) {
	fmt.Fprintln(w, a.T("help.usage"))
	fmt.Fprintln(w)
	names := make([]string, 0, len(commands))
	for n := range commands {
		names = append(names, n)
	}
	sort.Strings(names)
	tw := tabwriter.NewWriter(w, 0, 4, 2, ' ', 0)
	for _, n := range names {
		fmt.Fprintf(tw, "  %s\t%s\n", n, a.T("help.cmd."+n))
	}
	tw.Flush()
	fmt.Fprintln(w)
	fmt.Fprintln(w, a.T("help.flags"))
	fmt.Fprintln(w, a.T("help.env"))
}

// newFlags creates a FlagSet that already knows the global flags.
func (a *App) newFlags(name string) (*flag.FlagSet, *globals) {
	fs := flag.NewFlagSet(name, flag.ContinueOnError)
	fs.SetOutput(io.Discard)
	g := &globals{}
	fs.BoolVar(&g.json, "json", false, "")
	fs.BoolVar(&g.quiet, "quiet", false, "")
	fs.BoolVar(&g.yes, "yes", false, "")
	fs.BoolVar(&g.yes, "y", false, "")
	fs.BoolVar(&g.verbose, "verbose", false, "")
	fs.BoolVar(&g.verbose, "v", false, "")
	fs.StringVar(&g.lang, "lang", "", "")
	fs.StringVar(&g.server, "server", "", "")
	fs.StringVar(&g.project, "project", "", "")
	fs.StringVar(&g.project, "p", "", "")
	fs.StringVar(&g.subscription, "subscription", "", "")
	fs.StringVar(&g.subscription, "s", "", "")
	fs.StringVar(&g.env, "env", "", "")
	fs.StringVar(&g.env, "e", "", "")
	fs.StringVar(&g.reauth, "reauth", "password", "")
	fs.BoolVar(&g.noWait, "no-wait", false, "")
	fs.BoolVar(&g.passwordStdin, "password-stdin", false, "")
	return fs, g
}

var errHelp = &exitError{ExitOK, ""}

// parse allows flags before and after positional arguments.
func (a *App) parse(fs *flag.FlagSet, g *globals, args []string) ([]string, error) {
	var pos []string
	for {
		if err := fs.Parse(args); err != nil {
			if errors.Is(err, flag.ErrHelp) {
				a.help(a.Stdout)
				return nil, errHelp
			}
			return nil, usageErr(err.Error())
		}
		args = fs.Args()
		if len(args) == 0 {
			break
		}
		pos = append(pos, args[0])
		args = args[1:]
	}
	a.opts = *g
	a.lang = detectLang(g.lang, a.Getenv)
	return pos, nil
}

// need checks the positional argument count.
func (a *App) need(pos []string, min, max int, usage string) error {
	if len(pos) < min || len(pos) > max {
		return usageErr("usage: nexus " + usage)
	}
	return nil
}

// sub splits "group sub args…"; it returns the sub name or "" if absent / a flag.
func sub(args []string) (string, []string) {
	if len(args) == 0 || strings.HasPrefix(args[0], "-") {
		return "", args
	}
	return args[0], args[1:]
}

// ---- output helpers ----

// emitJSON writes the raw API JSON (indented) to stdout.
func (a *App) emitJSON(raw []byte) {
	var buf bytes.Buffer
	if json.Indent(&buf, raw, "", "  ") != nil {
		a.Stdout.Write(raw)
		fmt.Fprintln(a.Stdout)
		return
	}
	buf.WriteByte('\n')
	a.Stdout.Write(buf.Bytes())
}

func (a *App) emitValue(v any) {
	b, _ := json.Marshal(v)
	a.emitJSON(b)
}

// table prints header keys (catalog keys) and rows with aligned columns.
func (a *App) table(header []string, rows [][]string) {
	if len(rows) == 0 {
		fmt.Fprintln(a.Stdout, a.T("list.empty"))
		return
	}
	tw := tabwriter.NewWriter(a.Stdout, 0, 4, 2, ' ', 0)
	h := make([]string, len(header))
	for i, k := range header {
		h[i] = strings.ToUpper(a.T("col." + k))
	}
	fmt.Fprintln(tw, strings.Join(h, "\t"))
	for _, r := range rows {
		for i := range r {
			r[i] = clean(r[i])
		}
		fmt.Fprintln(tw, strings.Join(r, "\t"))
	}
	tw.Flush()
}

func (a *App) kv(pairs ...[2]string) {
	tw := tabwriter.NewWriter(a.Stdout, 0, 4, 2, ' ', 0)
	for _, p := range pairs {
		fmt.Fprintf(tw, "%s\t%s\n", a.T("col."+p[0])+":", clean(p[1]))
	}
	tw.Flush()
}

// clean replaces control characters (terminal escape injection via API data).
func clean(s string) string {
	return strings.Map(func(r rune) rune {
		if r == '\t' {
			return ' '
		}
		if r < 0x20 || r == 0x7f || (r >= 0x80 && r < 0xa0) {
			return '�'
		}
		return r
	}, s)
}

func parseTime(s string) (time.Time, bool) {
	if len(s) < 10 {
		return time.Time{}, false
	}
	t, err := time.Parse(time.RFC3339, s)
	return t, err == nil
}

func formatTime(t time.Time) string { return t.Local().Format("2006-01-02 15:04:05") }

// when formats an API timestamp in local time ("" stays empty).
func when(s string) string {
	if t, ok := parseTime(s); ok {
		return formatTime(t)
	}
	return s
}

func humanSize(n int64) string {
	const unit = 1024
	if n < unit {
		return fmt.Sprintf("%d B", n)
	}
	div, exp := int64(unit), 0
	for m := n / unit; m >= unit; m /= unit {
		div *= unit
		exp++
	}
	return fmt.Sprintf("%.1f %ciB", float64(n)/float64(div), "KMGTPE"[exp])
}

func yesNo(a *App, b bool) string {
	if b {
		return a.T("val.yes")
	}
	return a.T("val.no")
}
