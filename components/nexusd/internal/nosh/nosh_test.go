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

func isException(path string) bool { return strings.HasSuffix(path, execException) }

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
			if (p == "os/exec" && !isException(path)) || p == "plugin" {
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
