package cli

import (
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"sync"
	"testing"
)

// A tiny reader for the YAML subset of contracts/openapi.yaml: it only needs
// the path keys (two spaces indent), the HTTP method keys (four spaces) and
// the operationId lines (six spaces) below the top-level `paths:` key.

type contractOp struct {
	ID, Method, Path string
	re               *regexp.Regexp
}

var (
	contractOnce sync.Once
	contractOps  []contractOp
	contractErr  error
)

var (
	rePath   = regexp.MustCompile(`^  (/\S*):\s*$`)
	reMethod = regexp.MustCompile(`^    (get|put|post|delete|patch):\s*(#.*)?$`)
	reOpID   = regexp.MustCompile(`^      operationId:\s*([A-Za-z0-9_]+)\s*$`)
)

func loadContract() ([]contractOp, error) {
	contractOnce.Do(func() {
		p := filepath.Join("..", "..", "..", "..", "contracts", "openapi.yaml")
		b, err := os.ReadFile(p)
		if err != nil {
			contractErr = err
			return
		}
		inPaths := false
		var path, method string
		for _, line := range strings.Split(string(b), "\n") {
			if strings.HasPrefix(line, "paths:") {
				inPaths = true
				continue
			}
			if inPaths && line != "" && line[0] != ' ' && line[0] != '#' {
				inPaths = false // next top-level key (components:)
			}
			if !inPaths {
				continue
			}
			if m := rePath.FindStringSubmatch(line); m != nil {
				path, method = m[1], ""
			} else if m := reMethod.FindStringSubmatch(line); m != nil {
				method = strings.ToUpper(m[1])
			} else if m := reOpID.FindStringSubmatch(line); m != nil && path != "" && method != "" {
				pat := regexp.QuoteMeta(path)
				pat = regexp.MustCompile(`\\\{[^}]+\\\}`).ReplaceAllString(pat, `[^/]+`)
				contractOps = append(contractOps, contractOp{m[1], method, path, regexp.MustCompile("^" + pat + "$")})
			}
		}
	})
	return contractOps, contractErr
}

// matchContract finds the operation a concrete request resolves to.
func matchContract(ops []contractOp, method, path string) *contractOp {
	var best *contractOp
	for i := range ops {
		op := &ops[i]
		if op.Method != method || !op.re.MatchString(path) {
			continue
		}
		// literal paths beat templates (/backup-policies/available-targets vs /{id})
		if best == nil || strings.Count(op.Path, "{") < strings.Count(best.Path, "{") {
			best = op
		}
	}
	return best
}

func TestContractReaderFindsOperations(t *testing.T) {
	ops, err := loadContract()
	if err != nil {
		t.Fatal(err)
	}
	if len(ops) < 500 {
		t.Fatalf("contract reader found only %d operations", len(ops))
	}
}

// TestCommandTableMatchesContract fails when the contract drops or renames an
// operation (or changes its method or path) that a CLI command calls.
func TestCommandTableMatchesContract(t *testing.T) {
	ops, err := loadContract()
	if err != nil {
		t.Fatal(err)
	}
	byID := map[string]contractOp{}
	for _, o := range ops {
		byID[o.ID] = o
	}
	resolved := 0
	for _, c := range commandTable {
		for _, r := range c.Ops {
			o, ok := byID[r.ID]
			switch {
			case !ok:
				t.Errorf("command %q: operationId %s is not in the contract", c.Name, r.ID)
			case o.Method != r.Method || o.Path != r.Path:
				t.Errorf("command %q: %s is %s %s in the contract, the table says %s %s", c.Name, r.ID, o.Method, o.Path, r.Method, r.Path)
			}
		}
		if len(c.Ops) > 0 {
			resolved++
		}
	}
	t.Logf("%d commands in the table, %d call the API and all resolve", len(commandTable), resolved)
}

// TestCommandTableMatchesDispatch keeps the table and the handlers in step.
func TestCommandTableMatchesDispatch(t *testing.T) {
	inTable := map[string]bool{}
	for _, c := range commandTable {
		inTable[strings.Fields(c.Name)[0]] = true
	}
	for name := range commands {
		if !inTable[name] && name != "environments" {
			t.Errorf("command %q has no row in commandTable", name)
		}
	}
	for name := range inTable {
		if _, ok := commands[name]; !ok && name != "version" {
			t.Errorf("table row %q has no handler", name)
		}
	}
}

// TestReadmeListsEveryCommand: README table rows start with the command name.
func TestReadmeListsEveryCommand(t *testing.T) {
	b, err := os.ReadFile(filepath.Join("..", "..", "README.md"))
	if err != nil {
		t.Fatal(err)
	}
	readme := string(b)
	for _, c := range commandTable {
		if !strings.Contains(readme, "`"+c.Name) && !strings.Contains(readme, c.Name+" ") {
			t.Errorf("README does not mention command %q", c.Name)
		}
	}
}
