package nodeapp

import (
	"errors"
	"reflect"
	"strings"
	"testing"
)

func zipEntries(t *testing.T, names string, long string) []Entry {
	t.Helper()
	es, err := ParseZipListing(names, long)
	if err != nil {
		t.Fatal(err)
	}
	return es
}

const zl = "-rw-r--r--  3.0 unx     %d tx defN 24-Jan-01 12:00 %s\n"

func TestCheckRefusesUnsafeMembers(t *testing.T) {
	cases := map[string]struct{ names, long string }{
		"zip slip":     {"../evil.js\n", "-rw-r--r--  3.0 unx 10 tx defN 24-Jan-01 12:00 ../evil.js\n"},
		"absolute":     {"/etc/passwd\n", "-rw-r--r--  3.0 unx 10 tx defN 24-Jan-01 12:00 /etc/passwd\n"},
		"nested slip":  {"a/../../b\n", "-rw-r--r--  3.0 unx 10 tx defN 24-Jan-01 12:00 a/../../b\n"},
		"backslash":    {"a\\b.js\n", "-rw-r--r--  3.0 unx 10 tx defN 24-Jan-01 12:00 a\\b.js\n"},
		"symlink":      {"link\n", "lrwxrwxrwx  3.0 unx 5 tx defN 24-Jan-01 12:00 link\n"},
		"setuid":       {"su\n", "-rwsr-xr-x  3.0 unx 10 tx defN 24-Jan-01 12:00 su\n"},
		"setgid":       {"sg\n", "-rwxr-sr-x  3.0 unx 10 tx defN 24-Jan-01 12:00 sg\n"},
		"device":       {"dev\n", "crw-rw-rw-  3.0 unx 0 tx defN 24-Jan-01 12:00 dev\n"},
		"declared big": {"big\n", "-rw-r--r--  3.0 unx 2000000000 tx defN 24-Jan-01 12:00 big\n"},
	}
	for name, c := range cases {
		t.Run(name, func(t *testing.T) {
			es := zipEntries(t, c.names, c.long)
			if err := Check(es, 1000, Limits{}); !errors.Is(err, ErrUnsafe) {
				t.Fatalf("not refused: %v", err)
			}
		})
	}
}

func TestCheckBombEntryCountAndArchiveSize(t *testing.T) {
	// 900 MiB declared from 1 MiB of archive: ratio 900 > 200
	es := []Entry{{Name: "a.bin", Kind: 'f', Size: 900 << 20}}
	if err := Check(es, 1<<20, Limits{}); err == nil || !strings.Contains(err.Error(), "bomb") {
		t.Fatalf("bomb: %v", err)
	}
	if err := Check(es, 100<<20, Limits{}); err != nil {
		t.Fatalf("a plausible archive must pass: %v", err)
	}
	many := make([]Entry, 20001)
	for i := range many {
		many[i] = Entry{Name: "f", Kind: 'f'}
	}
	if err := Check(many, 1000, Limits{}); err == nil {
		t.Fatal("entry count")
	}
	if err := Check(many[:20000], 1000, Limits{}); err != nil {
		t.Fatalf("exactly the limit: %v", err)
	}
	if err := Check(es[:1], 201<<20, Limits{}); err == nil {
		t.Fatal("compressed size")
	}
	// the ceilings cannot be raised by the caller
	if got := (Limits{MaxEntries: 1 << 30, MaxArchiveBytes: 1 << 50, MaxUnpackedBytes: 1 << 60}).Resolve(); got.MaxEntries != CeilEntries || got.MaxArchiveBytes != CeilArchiveBytes || got.MaxUnpackedBytes != CeilUnpackedBytes {
		t.Fatalf("%+v", got)
	}
	if err := Check(nil, 1, Limits{}); err == nil {
		t.Fatal("empty archive")
	}
}

func TestListingsThatDisagreeAreRefused(t *testing.T) {
	// a name with a line break would shift the pairing of names and permissions
	if _, err := ParseZipListing("a\nb\n", "-rw-r--r--  3.0 unx 1 tx defN 24-Jan-01 12:00 a\n"); !errors.Is(err, ErrUnsafe) {
		t.Fatal(err)
	}
	if _, err := ParseTarListing("a\n", "-rw-r--r-- u/g 1 2024-01-01 12:00 a\n-rw-r--r-- u/g 1 2024-01-01 12:00 b\n"); !errors.Is(err, ErrUnsafe) {
		t.Fatal(err)
	}
}

func TestTarListing(t *testing.T) {
	long := "drwxr-xr-x u/g 0 2024-01-01 12:00 app/\n" +
		"-rw-r--r-- u/g 12 2024-01-01 12:00 app/server.mjs\n" +
		"lrwxrwxrwx u/g 0 2024-01-01 12:00 app/l -> /etc\n"
	es, err := ParseTarListing("app/\napp/server.mjs\napp/l\n", long)
	if err != nil {
		t.Fatal(err)
	}
	if es[1].Kind != 'f' || es[1].Size != 12 || es[2].Kind != 'l' {
		t.Fatalf("%+v", es)
	}
	if err := Check(es, 100, Limits{}); !errors.Is(err, ErrUnsafe) {
		t.Fatal("symlink in tar")
	}
	hard := "hrw-r--r-- u/g 0 2024-01-01 12:00 b link to a\n"
	hes, err := ParseTarListing("b\n", hard)
	if err != nil || hes[0].Kind != 'h' {
		t.Fatalf("%+v %v", hes, err)
	}
}

func TestStripPrefix(t *testing.T) {
	d := func(n string) Entry { return Entry{Name: n, Kind: 'd'} }
	f := func(n string) Entry { return Entry{Name: n, Kind: 'f'} }
	if got := StripPrefix([]Entry{d("app/"), f("app/server.mjs"), f("__MACOSX/app/._x")}); got != "app" {
		t.Errorf("single folder: %q", got)
	}
	if got := StripPrefix([]Entry{f("server.mjs"), f("package.json")}); got != "" {
		t.Errorf("flat: %q", got)
	}
	if got := StripPrefix([]Entry{f("a/x"), f("b/y")}); got != "" {
		t.Errorf("two folders: %q", got)
	}
	if got := StripPrefix([]Entry{f("only.js")}); got != "" {
		t.Errorf("a single file is not a folder: %q", got)
	}
	if got := StripPrefix([]Entry{f("./app/x.js"), f("./app/y.js")}); got != "app" {
		t.Errorf("dot prefix: %q", got)
	}
	files := Files([]Entry{d("app/"), f("app/server.mjs"), f("app/dist/a.js")})
	if !reflect.DeepEqual(files, []string{"dist/a.js", "server.mjs"}) {
		t.Errorf("%v", files)
	}
}

func TestDetectOrder(t *testing.T) {
	pkg := func(s string) []byte { return []byte(s) }
	cases := []struct {
		name   string
		files  []string
		pkg    []byte
		want   []string
		source string
	}{
		{"scripts.start wins", []string{"server.js", "package.json"}, pkg(`{"scripts":{"start":"node x.js"},"main":"server.js"}`), []string{"npm", "start"}, "packageStart"},
		{"main", []string{"lib/run.mjs", "server.js"}, pkg(`{"main":"./lib/run.mjs"}`), []string{"node", "lib/run.mjs"}, "packageMain"},
		{"main missing file falls through", []string{"server.js"}, pkg(`{"main":"nope.js"}`), []string{"node", "server.js"}, "wellKnown"},
		{"main is no script", []string{"data.json"}, pkg(`{"main":"data.json"}`), nil, "none"},
		{"exports string", []string{"e.cjs"}, pkg(`{"exports":"./e.cjs"}`), []string{"node", "e.cjs"}, "packageMain"},
		{"exports dot", []string{"e.js"}, pkg(`{"exports":{".":"./e.js"}}`), []string{"node", "e.js"}, "packageMain"},
		{"mjs before js", []string{"server.js", "server.mjs"}, nil, []string{"node", "server.mjs"}, "wellKnown"},
		{"name order", []string{"index.js", "server.js"}, nil, []string{"node", "server.js"}, "wellKnown"},
		{"root before dist", []string{"dist/server.mjs", "app.js"}, nil, []string{"node", "app.js"}, "wellKnown"},
		{"dist before build", []string{"build/server.js", "dist/server.js"}, nil, []string{"node", "dist/server.js"}, "wellKnown"},
		{"game bundle", []string{"apps/server/dist/server.mjs", "README.md"}, nil, []string{"node", "apps/server/dist/server.mjs"}, "wellKnown"},
		{"single dist server elsewhere", []string{"services/game/dist/server.cjs"}, nil, []string{"node", "services/game/dist/server.cjs"}, "distServer"},
		{"two dist servers are ambiguous", []string{"a/dist/server.js", "b/dist/server.js"}, nil, nil, "ambiguous"},
		{"node_modules skipped", []string{"node_modules/x/dist/server.js"}, nil, nil, "none"},
		{"too deep", []string{"a/b/c/d/dist/server.js"}, nil, nil, "none"},
		{"nothing", []string{"README.md"}, nil, nil, "none"},
	}
	for _, c := range cases {
		t.Run(c.name, func(t *testing.T) {
			d := Detect(c.files, c.pkg)
			if !reflect.DeepEqual(d.Start, c.want) || d.Source != c.source {
				t.Fatalf("%v %s, want %v %s", d.Start, d.Source, c.want, c.source)
			}
		})
	}
	d := Detect([]string{"a/dist/server.js", "b/dist/server.js", "x.txt"}, nil)
	if !reflect.DeepEqual(d.Candidates, []string{"a/dist/server.js", "b/dist/server.js"}) {
		t.Errorf("candidates %v", d.Candidates)
	}
}

func TestDetectPackageFacts(t *testing.T) {
	d := Detect([]string{"server.js"}, []byte(`{"engines":{"node":">=22"},"dependencies":{"ws":"1"}}`))
	if !d.HasPackageJSON || !d.HasDependencies || d.NodeHint != "22" {
		t.Fatalf("%+v", d)
	}
	d = Detect([]string{"server.js"}, []byte(`{"devDependencies":{"esbuild":"1"}}`))
	if d.HasDependencies {
		t.Fatal("devDependencies are not installed for a prebuilt app")
	}
	if d = Detect([]string{"server.js"}, []byte(`not json`)); d.HasPackageJSON {
		t.Fatal("broken package.json")
	}
	if d = Detect([]string{"server.js"}, nil); d.HasPackageJSON {
		t.Fatal("no package.json")
	}
}

func TestNodeHint(t *testing.T) {
	for in, want := range map[string]string{
		">=20": "20", ">=22": "22", "^22.0.0": "22", "22.x": "22", "20 || 22": "20", ">=18 <22": "20", ">=23": "24", "<20": "", "": "", "1.0 - 2.0": "", "24": "24", "~22.1.0": "22",
	} {
		if got := NodeHint(in); got != want {
			t.Errorf("%q: %q, want %q", in, got, want)
		}
	}
}

func TestValidateStart(t *testing.T) {
	ok := [][]string{{"node", "apps/server/dist/server.mjs"}, {"npm", "start"}, {"npx", "serve", "dist"}, {"node", "--max-old-space-size=180", "server.js"}}
	for _, a := range ok {
		if err := ValidateStart(a); err != nil {
			t.Errorf("%v: %v", a, err)
		}
	}
	bad := [][]string{
		nil, {}, {"sh", "-c", "x"}, {"bash"}, {"/usr/bin/node", "a.js"}, {"node"}, {"node", "-e", "1"}, {"node", "--eval", "1"},
		{"node", "/etc/x.js"}, {"node", "../x.js"}, {"node", "a/../../x.js"}, {"node", "a.js;rm"}, {"node", "a b"}, {"node", "$(x).js"},
		{"node", "a.js", "&&", "ls"}, {"node", "`x`"}, {"npm", "start|cat"}, {"node", "a\nb"},
	}
	for _, a := range bad {
		if err := ValidateStart(a); err == nil {
			t.Errorf("%q accepted", a)
		}
	}
	if len(ok) == 0 || StartScript([]string{"node", "--x=1", "s.js"}) != "s.js" {
		t.Error("StartScript")
	}
}
