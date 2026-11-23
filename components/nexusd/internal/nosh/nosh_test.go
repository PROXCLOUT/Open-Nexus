// Package nosh holds the N4 build test: nexusd never starts a process and
// never calls a shell.
package nosh

import (
	"go/ast"
	"go/parser"
	"go/token"
	"io/fs"
	"path/filepath"
	"strconv"
	"strings"
	"testing"
)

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
			if p == "os/exec" || p == "plugin" {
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
