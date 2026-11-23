package eventlog

import (
	"os"
	"path/filepath"
	"strings"
	"sync"
	"testing"
)

func open(t *testing.T) (*Log, string) {
	t.Helper()
	p := filepath.Join(t.TempDir(), "events.log")
	l, err := Open(p, func() string { return "node_t" })
	if err != nil {
		t.Fatal(err)
	}
	return l, p
}

func ev(action string) Event {
	return Event{Severity: "info", Category: "system", Action: action, Result: "success", Actor: Actor{Type: "system", ID: "t"}}
}

func TestChainAndReopen(t *testing.T) {
	l, p := open(t)
	a, _ := l.Append(ev("a"))
	b, _ := l.Append(ev("b"))
	if a.Seq != 1 || a.PrevHash != ZeroHash || b.Seq != 2 || b.PrevHash != a.Hash || a.NodeID != "node_t" {
		t.Fatalf("%+v %+v", a, b)
	}
	l2, err := Open(p, nil)
	if err != nil {
		t.Fatal(err)
	}
	c, _ := l2.Append(ev("c"))
	if c.Seq != 3 || c.PrevHash != b.Hash {
		t.Fatalf("%+v", c)
	}
	if n, head, err := Verify(p); err != nil || n != 3 || head != c.Hash {
		t.Fatalf("%d %s %v", n, head, err)
	}
}

func TestTwoWritersKeepOneChain(t *testing.T) {
	l, p := open(t)
	other, _ := Open(p, func() string { return "node_t" })
	var wg sync.WaitGroup
	for i := 0; i < 20; i++ {
		wg.Add(1)
		go func(i int) {
			defer wg.Done()
			w := l
			if i%2 == 1 {
				w = other // a console command appending in parallel
			}
			if _, err := w.Append(ev("x")); err != nil {
				t.Error(err)
			}
		}(i)
	}
	wg.Wait()
	if n, _, err := Verify(p); err != nil || n != 20 {
		t.Fatalf("%d %v", n, err)
	}
}

func TestTornLastLineIsCut(t *testing.T) {
	l, p := open(t)
	l.Append(ev("a"))
	f, _ := os.OpenFile(p, os.O_APPEND|os.O_WRONLY, 0)
	f.WriteString(`{"seq":2,"half`)
	f.Close()
	l2, err := Open(p, nil)
	if err != nil {
		t.Fatal(err)
	}
	if e, _ := l2.Append(ev("b")); e.Seq != 2 {
		t.Fatalf("%+v", e)
	}
	if n, _, err := Verify(p); err != nil || n != 2 {
		t.Fatalf("%d %v", n, err)
	}
}

func TestTamperingIsDetected(t *testing.T) {
	l, p := open(t)
	for _, a := range []string{"a", "b", "c"} {
		l.Append(ev(a))
	}
	orig, _ := os.ReadFile(p)
	lines := strings.Split(strings.TrimRight(string(orig), "\n"), "\n")
	for name, content := range map[string]string{
		"edit":    strings.Join([]string{lines[0], strings.Replace(lines[1], `"action":"b"`, `"action":"x"`, 1), lines[2]}, "\n"),
		"delete":  strings.Join([]string{lines[0], lines[2]}, "\n"),
		"swap":    strings.Join([]string{lines[1], lines[0], lines[2]}, "\n"),
		"garbage": strings.Join([]string{lines[0], "not json", lines[2]}, "\n"),
	} {
		os.WriteFile(p, []byte(content+"\n"), 0o600)
		if _, _, err := Verify(p); err == nil {
			t.Errorf("%s not detected", name)
		} else if _, ok := err.(*BrokenError); !ok {
			t.Errorf("%s: %v", name, err)
		}
	}
}

func TestCanonicalForm(t *testing.T) {
	b, _ := Canonical(map[string]any{"b": 1, "a": "<&>", "c": map[string]any{"z": nil, "y": []int{1}}})
	if string(b) != `{"a":"<&>","b":1,"c":{"y":[1],"z":null}}` {
		t.Fatalf("%s", b)
	}
}
