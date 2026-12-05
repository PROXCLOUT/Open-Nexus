// Package nosh holds the N4 build test: nexusd never starts a process and
// never calls a shell.
package nosh

import (
	"go/ast"
	"go/parser"
	"go/token"
	"io/fs"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"testing"
)

// execException is the single reviewed place that may import os/exec and
// start a process: the allowlist runner (see internal/hostexec). Everything
// else stays forbidden; TestHostexecIsNarrow pins the exception itself.
var execException = filepath.Join("internal", "hostexec", "run.go")

// shellLiteralException is the single reviewed file that may name the
// interpreter of a CELL (not the host): store.script.run, ADR-0018. It is the
// second exception next to the terminal; TestStoreScriptIsNarrow pins it.
var shellLiteralException = filepath.Join("internal", "backend", "incus", "storescript.go")

// terminalLiteralException is the reviewed file that names the login shell of the web terminal (a shell INSIDE the
// cell, started through the Incus exec websocket with a fixed argv; contract "Terminal"). TestTerminalIsNarrow pins it.
var terminalLiteralException = filepath.Join("internal", "backend", "incus", "terminal.go")

// hostShellException is the THIRD reviewed exception (ADR-0027, break-glass system terminal): the one file that starts a
// root login shell ON THE HOST, on a PTY, with a fixed argument vector and environment. TestHostShellIsNarrow pins it.
var hostShellException = filepath.Join("internal", "hostshell", "pty_linux.go")

// installerShellException is the FOURTH reviewed exception (installer mode, contract "Systemupdate im Installer-Modus"): the one
// file that names the interpreter of the verified install.sh. Debian mounts /run noexec, so the root-only copy in RunRoot is run as
// `/bin/bash <RunRoot>/install.sh <checked args>`; run.go does that only for IsInstallerScript. TestInstallerShellIsNarrow pins it.
var installerShellException = filepath.Join("internal", "hostexec", "installer.go")

func isException(path string) bool { return strings.HasSuffix(path, execException) }

func isHostShell(path string) bool { return strings.HasSuffix(path, hostShellException) }

// TestNoShellAnywhere parses every Go source of the module (tests included)
// and fails on os/exec, process-starting calls and shell command strings.
func TestNoShellAnywhere(t *testing.T) {
	root := filepath.Join("..", "..")
	fset := token.NewFileSet()
	files := 0
	err := filepath.WalkDir(root, func(path string, d fs.DirEntry, err error) error {
		if err != nil || d.IsDir() || !strings.HasSuffix(path, ".go") || strings.HasSuffix(path, "nosh_test.go") {
			return err
		}
		files++
		f, err := parser.ParseFile(fset, path, nil, 0)
		if err != nil {
			return err
		}
		for _, imp := range f.Imports {
			p, _ := strconv.Unquote(imp.Path.Value)
			if (p == "os/exec" && !isException(path) && !isHostShell(path)) || p == "plugin" {
				t.Errorf("%s imports %s", path, p)
			}
		}
		ast.Inspect(f, func(n ast.Node) bool {
			switch x := n.(type) {
			case *ast.SelectorExpr:
				if id, ok := x.X.(*ast.Ident); ok {
					call := id.Name + "." + x.Sel.Name
					switch call {
					case "os.StartProcess", "syscall.Exec", "syscall.ForkExec", "syscall.StartProcess", "exec.Command", "exec.CommandContext":
						if isException(path) && call == "exec.CommandContext" {
							return true
						}
						if isHostShell(path) && call == "exec.Command" {
							return true // pinned by TestHostShellIsNarrow
						}
						t.Errorf("%s: %s", fset.Position(x.Pos()), call)
					}
				}
			case *ast.BasicLit:
				if strings.HasSuffix(path, "_test.go") {
					return true // hostile test inputs are allowed
				}
				if x.Kind == token.STRING {
					s, _ := strconv.Unquote(x.Value)
					for _, bad := range []string{"sh -c", "bash -c", "/bin/sh", "/bin/bash", "cmd /c"} {
						if bad == "/bin/sh" && strings.HasSuffix(path, shellLiteralException) && s == "/bin/sh" {
							continue
						}
						if bad == "/bin/sh" && strings.HasSuffix(path, terminalLiteralException) && s == "/bin/sh" {
							continue // the fallback shell of a container service (TestTerminalIsNarrow pins the only place)
						}
						if bad == "/bin/bash" && strings.HasSuffix(path, terminalLiteralException) && s == "/bin/bash" {
							continue
						}
						if bad == "/bin/bash" && strings.HasSuffix(path, installerShellException) && s == "/bin/bash" {
							continue
						}
						if bad == "/bin/bash" && isHostShell(path) && s == "/bin/bash" {
							continue
						}
						if strings.Contains(s, bad) {
							t.Errorf("%s: string literal contains %q", fset.Position(x.Pos()), bad)
						}
					}
				}
			}
			return true
		})
		return nil
	})
	if err != nil {
		t.Fatal(err)
	}
	if files < 20 {
		t.Fatalf("scanned only %d files: wrong root?", files)
	}
}

// TestSSHGatewayIsNarrow pins ADR-0023: the forwarding script of p-ssh is a fixed file (embedded, not a Go string);
// the only dynamic part is the client's command, which is handed over as ONE quoted argument and never interpreted
// locally; the Match blocks with ForceCommand are rendered in exactly one place.
func TestSSHGatewayIsNarrow(t *testing.T) {
	src, err := os.ReadFile(filepath.Join("..", "..", "internal", "backend", "incus", "sshforward.sh"))
	if err != nil {
		t.Fatal(err)
	}
	s := string(src)
	for _, bad := range []string{"eval", "sh -c", "bash -c", "$(", "ProxyCommand", "PermitLocalCommand", " -L ", " -R ", " -D "} {
		if strings.Contains(s, bad) {
			t.Errorf("sshforward.sh must not contain %q", bad)
		}
	}
	if strings.Count(s, "exec /usr/bin/ssh") != 1 {
		t.Error("exactly one ssh start (in ssh_cell), always through the fixed option list")
	}
	for _, must := range []string{
		`"project@$ip" "$orig"`, "-o StrictHostKeyChecking=yes", "-o BatchMode=yes", "-o ClearAllForwardings=yes",
		`-i "$lib/gateway_key"`, "-F /dev/null", `case $mode in shell | sftp) ;; *) exit 2 ;; esac`,
		"-o EscapeChar=none", // checkpoint 2 (ST-10): no "~" escapes of the inner client (command line, forwardings) for the customer who types into it
	} {
		if !strings.Contains(s, must) {
			t.Errorf("sshforward.sh lost a pinned line: %s", must)
		}
	}
	err = filepath.WalkDir(filepath.Join("..", ".."), func(path string, d fs.DirEntry, err error) error {
		if err != nil || d.IsDir() || !strings.HasSuffix(path, ".go") || strings.HasSuffix(path, "_test.go") {
			return err
		}
		b, _ := os.ReadFile(path)
		if strings.Contains(string(b), "ForceCommand") && !strings.HasSuffix(path, filepath.Join("internal", "ops", "sshgateway.go")) {
			t.Errorf("%s renders ForceCommand: only ops/sshgateway.go may", path)
		}
		return nil
	})
	if err != nil {
		t.Fatal(err)
	}
}

// TestHostexecIsNarrow: the exception file starts exactly one kind of process
// (exec.CommandContext), only after hostexec.Check, and never names a shell.
func TestHostexecIsNarrow(t *testing.T) {
	src, err := os.ReadFile(filepath.Join("..", "..", execException))
	if err != nil {
		t.Fatal(err)
	}
	s := string(src)
	if strings.Count(s, "exec.CommandContext(") != 1 || !strings.Contains(s, "Check(bin, args)") {
		t.Fatal("run.go must contain exactly one exec.CommandContext call, guarded by Check")
	}
	if strings.Index(s, "Check(bin, args)") > strings.Index(s, "exec.CommandContext(") {
		t.Fatal("the allowlist check must come before the process start")
	}
}

// TestStoreScriptIsNarrow: the one place that names a shell has the fixed
// argv, a root-owned 0755 script, the project user and never root.
func TestStoreScriptIsNarrow(t *testing.T) {
	src, err := os.ReadFile(filepath.Join("..", "..", shellLiteralException))
	if err != nil {
		t.Fatal(err)
	}
	s := string(src)
	if strings.Count(s, `scriptShell = "/bin/sh"`) != 1 {
		t.Fatal("exactly one mention of the shell")
	}
	for _, must := range []string{
		`argv := []string{"/usr/bin/timeout", "-k", "10", strconv.Itoa(a.TimeoutSeconds), scriptShell, "-eu", path}`,
		`execOpts{User: projectUID, Group: projectUID, Cwd: cwd, Env: a.Env}`,
		`"0755", 0, 0)`,
	} {
		if !strings.Contains(s, must) {
			t.Errorf("storescript.go lost a pinned line: %s", must)
		}
	}
	if strings.Count(s, "b.exec(ctx, a.Cell, argv") != 1 || strings.Contains(s, "hostexec") {
		t.Error("the script runs once, inside the cell, never through hostexec")
	}
}

// TestStoreScriptStartIsNarrow: the detached form (store.script.start) launches the embedded runner with a fixed argv,
// as the project user, once; the runner is a fixed file that names the enforced timeout and never evaluates input.
func TestStoreScriptStartIsNarrow(t *testing.T) {
	src, err := os.ReadFile(filepath.Join("..", "..", "internal", "backend", "incus", "storerun.go"))
	if err != nil {
		t.Fatal(err)
	}
	s := string(src)
	for _, must := range []string{
		`argv := []string{"/usr/bin/setsid", "-f", scriptShell, "-c", storeRunner, "sh", dir, strconv.Itoa(a.TimeoutSeconds), scriptShell, path}`,
		`execOpts{User: projectUID, Group: projectUID, Cwd: cwd, Env: a.Env}`,
		`//go:embed storerun.sh`,
	} {
		if !strings.Contains(s, must) {
			t.Errorf("storerun.go lost a pinned line: %s", must)
		}
	}
	if strings.Count(s, "b.exec(ctx, a.Cell, argv, execOpts{User: projectUID") != 1 || strings.Contains(s, "hostexec") || strings.Contains(s, `"/bin/sh"`) {
		t.Error("the script starts once, inside the cell, never through hostexec; the interpreter is named in storescript.go only")
	}
	sh, err := os.ReadFile(filepath.Join("..", "..", "internal", "backend", "incus", "storerun.sh"))
	if err != nil {
		t.Fatal(err)
	}
	r := string(sh)
	if !strings.Contains(r, `/usr/bin/timeout -k 10 "$t" "$interp" -eu "$p"`) {
		t.Error("storerun.sh lost the enforced timeout")
	}
	for _, bad := range []string{"eval", "source ", "$(" + "$", "sh -c", "bash -c", "`"} {
		if strings.Contains(r, bad) {
			t.Errorf("storerun.sh must not contain %q", bad)
		}
	}
}

// TestTerminalIsNarrow: the web terminal names the login shell exactly once, with the fixed argv `-l`, the project
// user (never root) and a fixed environment; nothing of the caller reaches the vector, user or environment.
func TestTerminalIsNarrow(t *testing.T) {
	src, err := os.ReadFile(filepath.Join("..", "..", terminalLiteralException))
	if err != nil {
		t.Fatal(err)
	}
	s := string(src)
	if strings.Count(s, `const terminalShell = "/bin/bash"`) != 1 {
		t.Fatal("exactly one mention of the shell")
	}
	for _, must := range []string{
		`"command": []string{terminalShell, "-l"},`,
		`uid, home := projectUID, "/home/project"`,
		`uid, home = 0, "/root"`,
		`"environment": map[string]string{"TERM": "xterm-256color", "HOME": home, "LANG": "C.UTF-8",`,
		`"user": uid, "group": uid, "cwd": t.cwd,`,
		// container services (ADR-0028 Phase 2): one fallback literal, two fixed vectors, identity from the instance config
		`const serviceShellFallback = "/bin/sh"`,
		`cmd = []string{terminalShell, "-l"}`,
		`cmd = []string{serviceShellFallback}`,
		`"user": uid, "group": gid, "cwd": cwd,`,
		`uid, gid, cwd, err := serviceIdentity(in, asRoot)`, // an unreadable oci.uid is an error, never root (BC-08)
	} {
		if !strings.Contains(s, must) {
			t.Errorf("terminal.go lost a pinned line: %s", must)
		}
	}
	if strings.Count(s, `"/bin/sh"`) != 1 || strings.Count(s, `"/bin/bash"`) != 1 {
		t.Error("each shell literal appears exactly once")
	}
	for _, bad := range []string{`"-c"`, `"--command"`, "a.Args", "a.Shell", "a.Cwd", "a.Environment"} { // no caller input in the vector
		if strings.Contains(s, bad) {
			t.Errorf("terminal.go must not contain %s", bad)
		}
	}
	for _, bad := range []string{"hostexec", "b.exec(", "b.run(", "a.Env", "a.Command", "a.User"} {
		if strings.Contains(s, bad) {
			t.Errorf("terminal.go must not use %s: the shell is started only through the exec websocket", bad)
		}
	}
}

// wpLiteralException is the one reviewed file that names the WP-CLI binary (WordPress toolkit, wp.*): the program runs
// INSIDE the cell as the project user with an argument vector that passed ops.WpCheck (a fixed allowlist of
// subcommands); nothing of the caller is a command. TestWordpressIsNarrow pins it.
var wpLiteralException = filepath.Join("internal", "backend", "incus", "wordpress.go")

// TestWordpressIsNarrow: the WP-CLI binary is named in exactly one file and exactly once; that file builds the vector
// from the binary, `--path=` and the allowlisted arguments, checks the allowlist BEFORE the start, runs as the project
// user in the installation directory and neither uses a shell nor the host runner.
func TestWordpressIsNarrow(t *testing.T) {
	root := filepath.Join("..", "..")
	err := filepath.WalkDir(root, func(path string, d fs.DirEntry, err error) error {
		if err != nil || d.IsDir() || !strings.HasSuffix(path, ".go") || strings.HasSuffix(path, "_test.go") || strings.HasSuffix(path, wpLiteralException) {
			return err
		}
		src, err := os.ReadFile(path)
		if err != nil {
			return err
		}
		if strings.Contains(string(src), "/usr/local/bin/wp") {
			t.Errorf("%s names the WP-CLI binary: only %s may", path, wpLiteralException)
		}
		return nil
	})
	if err != nil {
		t.Fatal(err)
	}
	src, err := os.ReadFile(filepath.Join(root, wpLiteralException))
	if err != nil {
		t.Fatal(err)
	}
	s := string(src)
	if strings.Count(s, `"/usr/local/bin/wp"`) != 1 || strings.Count(s, `const wpBinary = "/usr/local/bin/wp"`) != 1 {
		t.Fatal("exactly one mention of the binary")
	}
	for _, must := range []string{
		`if !ops.WpCheck(args) || ops.ValidWpPath(path) != nil {`,
		`argv := append([]string{wpBinary, "--path=" + path}, args...)`,
		`b.exec(ctx, cell, argv, execOpts{User: projectUID, Group: projectUID, Cwd: path})`,
	} {
		if !strings.Contains(s, must) {
			t.Errorf("wordpress.go lost a pinned line: %s", must)
		}
	}
	if strings.Count(s, "wpBinary") != 2 { // the constant and its one use in the vector
		t.Error("the binary constant is used exactly once")
	}
	if strings.Index(s, "ops.WpCheck(args)") > strings.Index(s, "b.exec(ctx, cell, argv") {
		t.Error("the allowlist check must come before the process start")
	}
	for _, bad := range []string{"hostexec", "/bin/sh", "/bin/bash", "sh -c", "\"eval\"", "\"shell\"", "\"--exec", "\"--require", "\"db\""} {
		if strings.Contains(s, bad) {
			t.Errorf("wordpress.go must not contain %s", bad)
		}
	}
}

// TestHostShellIsNarrow pins ADR-0027: the host shell file starts exactly one process (exec.Command), with the literal
// argument vector ["/bin/bash","-l"] and a literal environment; nothing of an argument reaches it, and no other file of
// the module may name the root home or call hostshell.Start.
func TestHostShellIsNarrow(t *testing.T) {
	src, err := os.ReadFile(filepath.Join("..", "..", hostShellException))
	if err != nil {
		t.Fatal(err)
	}
	s := string(src)
	if strings.Count(s, "exec.Command(") != 1 || !strings.Contains(s, `exec.Command(hostShell, "-l")`) {
		t.Fatal("pty_linux.go must contain exactly one exec.Command call with the fixed vector (hostShell, \"-l\")")
	}
	if !strings.Contains(s, `hostShell = "/bin/bash"`) || !strings.Contains(s, "cmd.Env = []string{") {
		t.Fatal("fixed shell path and literal environment are pinned")
	}
	for _, bad := range []string{"os.Getenv", "os.Environ", "cmd.Args =", "cmd.Path =", "cols)+", "Sprintf"} {
		if strings.Contains(s, bad) {
			t.Errorf("pty_linux.go must not contain %q: no caller input may reach the process", bad)
		}
	}
	// Start takes only the window size; no string parameter
	if !strings.Contains(s, "func Start(cols, rows int) (Process, error)") {
		t.Error("Start must take nothing but the window size")
	}
	err = filepath.WalkDir(filepath.Join("..", ".."), func(path string, d fs.DirEntry, err error) error {
		if err != nil || d.IsDir() || !strings.HasSuffix(path, ".go") || strings.HasSuffix(path, "_test.go") || strings.HasSuffix(path, hostShellException) {
			return err
		}
		b, _ := os.ReadFile(path)
		if strings.Contains(strings.ReplaceAll(string(b), "hostshell.StartFunc", ""), "hostshell.Start") {
			t.Errorf("%s starts the host shell: only hostshell.New defaults to it", path)
		}
		return nil
	})
	if err != nil {
		t.Fatal(err)
	}
}

func TestInstallerShellIsNarrow(t *testing.T) {
	read := func(p string) string {
		b, err := os.ReadFile(filepath.Join("..", "..", p))
		if err != nil {
			t.Fatal(err)
		}
		return string(b)
	}
	inst := read(installerShellException)
	if strings.Count(inst, `"/bin/bash"`) != 1 || !strings.Contains(inst, `const Bash = "/bin/bash"`) {
		t.Fatal("installer.go: exactly one mention of the interpreter, as const Bash")
	}
	run := read(execException)
	if strings.Count(run, "Bash") != 1 {
		t.Fatal("run.go: Bash is used exactly once")
	}
	if !strings.Contains(run, "if IsInstallerScript(bin) {\n\t\t// /run is mounted noexec") ||
		!strings.Contains(run, "name, argv = Bash, append([]string{bin}, args...)") {
		t.Error("run.go: bash runs only the checked installer script (bin), never a command string")
	}
	for _, f := range []string{"internal/hostexec/hostexec.go", "internal/hostexec/restic.go", "internal/hostexec/verify.go"} {
		if strings.Contains(read(f), "Bash") {
			t.Errorf("%s must not use Bash", f)
		}
	}
}
