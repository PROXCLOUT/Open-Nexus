package incus

import (
	"errors"
	"reflect"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// shellSplit is the reference splitter of the tests: POSIX word splitting WITHOUT expansion, the behaviour measured for oci.entrypoint
// (quotes and backslash act, $ and ; stay literal). Inside single quotes nothing acts; inside double quotes a backslash acts only
// before $, `, ", \ ; outside quotes a backslash escapes the next character. Words are separated by space or tab.
func shellSplit(s string) ([]string, error) {
	var out []string
	var cur strings.Builder
	inWord := false
	for i := 0; i < len(s); i++ {
		c := s[i]
		switch {
		case c == ' ' || c == '\t':
			if inWord {
				out = append(out, cur.String())
				cur.Reset()
				inWord = false
			}
		case c == '\\':
			if i+1 >= len(s) {
				return nil, errors.New("trailing backslash")
			}
			i++
			cur.WriteByte(s[i])
			inWord = true
		case c == '\'':
			j := strings.IndexByte(s[i+1:], '\'')
			if j < 0 {
				return nil, errors.New("unterminated single quote")
			}
			cur.WriteString(s[i+1 : i+1+j])
			i += j + 1
			inWord = true
		case c == '"':
			i++
			for ; ; i++ {
				if i >= len(s) {
					return nil, errors.New("unterminated double quote")
				}
				if s[i] == '"' {
					break
				}
				if s[i] == '\\' && i+1 < len(s) && strings.IndexByte("$`\"\\", s[i+1]) >= 0 {
					i++
				}
				cur.WriteByte(s[i])
			}
			inWord = true
		default:
			cur.WriteByte(c)
			inWord = true
		}
	}
	if inWord {
		out = append(out, cur.String())
	}
	return out, nil
}

func TestEntrypointStringRoundTrip(t *testing.T) {
	cases := [][]string{
		{"/bin/printf", "[%s]", "a b", "c"},
		{"postgres", "-c", "max_connections=200"},
		{"sh", "-c", "echo $HOME; ls | wc -l"},
		{"app", "--name=it's", "--q=\"x\""},
		{"app", `back\slash`, `end\`, `\`},
		{"app", "$(id)", "`id`", "${X:-y}", "a;b", "a&&b", "a|b", "a>b", "*", "?", "~", "#c", "!"},
		{"app", "'", "''", "'a'", `'"'"'`},
		{"app", "  leading", "trailing  ", "in  side", "ünï", "日本語"},
		{"/usr/local/bin/redis-server", "--appendonly", "yes", "--requirepass", "p@ss:w0rd,x+y%z=1"},
	}
	for _, argv := range cases {
		s, err := entrypointString(argv, "services.x.command")
		if err != nil {
			t.Fatalf("%q: %v", argv, err)
		}
		got, err := shellSplit(s)
		if err != nil || !reflect.DeepEqual(got, argv) {
			t.Fatalf("%q -> %q -> %q (%v)", argv, s, got, err)
		}
	}
}

func TestEntrypointStringKeepsPlainWordsPlain(t *testing.T) {
	s, err := entrypointString([]string{"/bin/sleep", "3600"}, "p")
	if err != nil || s != "/bin/sleep 3600" {
		t.Fatalf("%q %v", s, err)
	}
	s, _ = entrypointString([]string{"a b"}, "p")
	if s != "'a b'" {
		t.Fatalf("%q", s)
	}
	s, _ = entrypointString([]string{"it's"}, "p")
	if s != `'it'\''s'` {
		t.Fatalf("%q", s)
	}
}

func TestEntrypointStringRefusesWhatCannotBeRepresented(t *testing.T) {
	for _, argv := range [][]string{
		nil, {},
		{"app", ""},               // an empty word may be swallowed by the splitter: refused
		{"app", "a\nb"},           // newline
		{"app", "a\tb"},           // tab
		{"app", "a\rb"},           // CR
		{"app", "a\x00b"},         // NUL
		{"app", "\x1b[31m"},       // escape
		{"app", "\x7f"},           // DEL
		{"app", "bad\xff\xfeutf"}, // not UTF-8
	} {
		_, err := entrypointString(argv, "services.x.entrypoint")
		var oe *ops.Error
		if !errors.As(err, &oe) || oe.Code != ops.CodeArgsInvalid {
			t.Fatalf("%q: want args.invalid, got %v", argv, err)
		}
	}
	long := make([]string, 300)
	for i := range long {
		long[i] = "a"
	}
	if _, err := entrypointString(long, "p"); err == nil {
		t.Fatal("more than 256 arguments accepted")
	}
	huge := []string{"app", strings.Repeat("x y", 30<<10)}
	if _, err := entrypointString(huge, "p"); err == nil {
		t.Fatal("more than 64 KiB accepted")
	}
}

func TestEffectiveCommand(t *testing.T) {
	ie, ic := []string{"docker-entrypoint.sh"}, []string{"postgres"}
	if _, ov := effectiveCommand(false, nil, false, nil, ie, ic); ov {
		t.Fatal("no override must leave the image alone")
	}
	got, ov := effectiveCommand(false, nil, true, []string{"postgres", "-c", "x=1"}, ie, ic)
	if !ov || !reflect.DeepEqual(got, []string{"docker-entrypoint.sh", "postgres", "-c", "x=1"}) {
		t.Fatalf("command only: %q", got)
	}
	got, _ = effectiveCommand(true, []string{"/app"}, false, nil, ie, ic)
	if !reflect.DeepEqual(got, []string{"/app"}) {
		t.Fatalf("entrypoint only drops the image cmd: %q", got)
	}
	got, _ = effectiveCommand(true, []string{"/app"}, true, []string{"serve"}, ie, ic)
	if !reflect.DeepEqual(got, []string{"/app", "serve"}) {
		t.Fatalf("both: %q", got)
	}
}

func FuzzEntrypointString(f *testing.F) {
	for _, s := range []string{"a b", "it's", `\`, "$x", "a;b", "'", "'\\''", "ü", "x\ny", "", "\"", "`"} {
		f.Add(s, "tail")
	}
	f.Fuzz(func(t *testing.T, a, b string) {
		argv := []string{"/bin/app", a, b}
		s, err := entrypointString(argv, "p")
		if err != nil {
			return // refused: nothing to compare
		}
		got, serr := shellSplit(s)
		if serr != nil || !reflect.DeepEqual(got, argv) {
			t.Fatalf("%q -> %q -> %q (%v)", argv, s, got, serr)
		}
	})
}
