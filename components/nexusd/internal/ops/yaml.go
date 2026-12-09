package ops

import (
	"fmt"
	"strings"
)

// A deliberately small YAML reader for Compose files (stdlib only). It
// supports block mappings and sequences, plain/quoted scalars, single-line
// flow sequences and mappings, block scalars (| and >) and comments. It
// refuses what it cannot interpret with certainty (anchors, aliases, tags,
// merge keys, duplicate keys, tabs, multi-document files): fail closed, the
// result is args.invalid and never "no violation".

type yline struct {
	indent int
	text   string
	no     int
}

type yamlParser struct {
	lines []yline
	pos   int
}

// ParseYAML is parseYAML for other packages (internal/compose, ADR-0030): the same fail-closed reader, so a Compose file is read
// the same way by compose.check, the deploy of a catalog app and the strict stack model.
func ParseYAML(src string) (any, error) { return parseYAML(src) }

// parseYAML parses a document into map[string]any, []any and string values.
func parseYAML(src string) (any, error) {
	p := &yamlParser{}
	for i, raw := range strings.Split(strings.ReplaceAll(src, "\r\n", "\n"), "\n") {
		if strings.ContainsRune(raw, '\t') && strings.TrimLeft(raw, " ") != strings.TrimLeft(raw, " \t") {
			return nil, fmt.Errorf("line %d: tab indentation", i+1)
		}
		t := stripComment(raw)
		if strings.TrimSpace(t) == "" {
			continue
		}
		trim := strings.TrimLeft(t, " ")
		if i == 0 || len(p.lines) == 0 {
			if strings.TrimRight(trim, " ") == "---" {
				continue
			}
		}
		if strings.HasPrefix(trim, "---") || strings.HasPrefix(trim, "...") {
			if len(trim) == 3 || trim[3] == ' ' {
				return nil, fmt.Errorf("line %d: multiple documents are not supported", i+1)
			}
		}
		p.lines = append(p.lines, yline{indent: len(t) - len(trim), text: strings.TrimRight(trim, " "), no: i + 1})
	}
	if len(p.lines) == 0 {
		return map[string]any{}, nil
	}
	v, err := p.block(p.lines[0].indent)
	if err != nil {
		return nil, err
	}
	if p.pos < len(p.lines) {
		return nil, fmt.Errorf("line %d: unexpected indentation", p.lines[p.pos].no)
	}
	return v, nil
}

// stripComment removes a trailing comment (# at line start or after a space,
// outside quotes).
func stripComment(s string) string {
	var q byte
	for i := 0; i < len(s); i++ {
		c := s[i]
		switch {
		case q != 0:
			if c == q {
				q = 0
			} else if c == '\\' && q == '"' {
				i++
			}
		case c == '"' || c == '\'':
			if i == 0 || s[i-1] == ' ' || s[i-1] == '[' || s[i-1] == '{' || s[i-1] == ',' || s[i-1] == ':' || s[i-1] == '-' {
				q = c
			}
		case c == '#' && (i == 0 || s[i-1] == ' '):
			return s[:i]
		}
	}
	return s
}

func isSeqItem(t string) bool { return t == "-" || strings.HasPrefix(t, "- ") }

func (p *yamlParser) block(indent int) (any, error) {
	if p.pos >= len(p.lines) {
		return nil, nil
	}
	if isSeqItem(p.lines[p.pos].text) {
		return p.sequence(indent)
	}
	return p.mapping(indent)
}

func (p *yamlParser) sequence(indent int) (any, error) {
	out := []any{}
	for p.pos < len(p.lines) {
		l := p.lines[p.pos]
		if l.indent != indent || !isSeqItem(l.text) {
			if l.indent > indent {
				return nil, fmt.Errorf("line %d: unexpected indentation", l.no)
			}
			break
		}
		rest := strings.TrimLeft(strings.TrimPrefix(l.text, "-"), " ")
		if rest == "" {
			p.pos++
			if p.pos < len(p.lines) && p.lines[p.pos].indent > indent {
				v, err := p.block(p.lines[p.pos].indent)
				if err != nil {
					return nil, err
				}
				out = append(out, v)
			} else {
				out = append(out, "")
			}
			continue
		}
		if _, _, ok := splitKey(rest); ok && !strings.HasPrefix(rest, "[") && !strings.HasPrefix(rest, "{") {
			// "- key: value": the mapping starts at the column after "- ".
			p.lines[p.pos] = yline{indent: indent + (len(l.text) - len(rest)), text: rest, no: l.no}
			v, err := p.mapping(p.lines[p.pos].indent)
			if err != nil {
				return nil, err
			}
			out = append(out, v)
			continue
		}
		p.pos++
		v, err := scalarOrFlow(rest, l.no)
		if err != nil {
			return nil, err
		}
		out = append(out, v)
	}
	return out, nil
}

func (p *yamlParser) mapping(indent int) (any, error) {
	out := map[string]any{}
	for p.pos < len(p.lines) {
		l := p.lines[p.pos]
		if l.indent < indent {
			break
		}
		if l.indent > indent {
			return nil, fmt.Errorf("line %d: unexpected indentation", l.no)
		}
		if isSeqItem(l.text) {
			break
		}
		key, val, ok := splitKey(l.text)
		if !ok {
			return nil, fmt.Errorf("line %d: expected 'key: value'", l.no)
		}
		if key == "<<" {
			return nil, fmt.Errorf("line %d: merge keys are not supported", l.no)
		}
		if _, dup := out[key]; dup {
			return nil, fmt.Errorf("line %d: duplicate key %q", l.no, key)
		}
		p.pos++
		switch {
		case val == "":
			if p.pos < len(p.lines) && (p.lines[p.pos].indent > indent ||
				(p.lines[p.pos].indent == indent && isSeqItem(p.lines[p.pos].text))) {
				v, err := p.block(p.lines[p.pos].indent)
				if err != nil {
					return nil, err
				}
				out[key] = v
			} else {
				out[key] = ""
			}
		case val[0] == '|' || val[0] == '>':
			var parts []string
			for p.pos < len(p.lines) && p.lines[p.pos].indent > indent {
				parts = append(parts, p.lines[p.pos].text)
				p.pos++
			}
			sep := "\n"
			if val[0] == '>' {
				sep = " "
			}
			out[key] = strings.Join(parts, sep)
		default:
			v, err := scalarOrFlow(val, l.no)
			if err != nil {
				return nil, err
			}
			out[key] = v
		}
	}
	return out, nil
}

// splitKey splits "key: value" (key possibly quoted).
func splitKey(t string) (key, val string, ok bool) {
	if t == "" {
		return "", "", false
	}
	if t[0] == '"' || t[0] == '\'' {
		end := closingQuote(t)
		if end < 0 || end+1 >= len(t) || t[end+1] != ':' || (end+2 < len(t) && t[end+2] != ' ') {
			return "", "", false
		}
		k, err := unquote(t[:end+1])
		if err != nil {
			return "", "", false
		}
		return k, strings.TrimLeft(t[end+2:], " "), true
	}
	for i := 0; i < len(t); i++ {
		if t[i] == ':' && (i+1 == len(t) || t[i+1] == ' ') {
			return strings.TrimSpace(t[:i]), strings.TrimLeft(t[i+1:], " "), true
		}
		if t[i] == '[' || t[i] == '{' {
			return "", "", false
		}
	}
	return "", "", false
}

func closingQuote(t string) int {
	q := t[0]
	for i := 1; i < len(t); i++ {
		if t[i] == '\\' && q == '"' {
			i++
			continue
		}
		if t[i] == q {
			if q == '\'' && i+1 < len(t) && t[i+1] == '\'' {
				i++
				continue
			}
			return i
		}
	}
	return -1
}

func unquote(t string) (string, error) {
	if len(t) < 2 || t[len(t)-1] != t[0] {
		return "", fmt.Errorf("unterminated quote")
	}
	in := t[1 : len(t)-1]
	if t[0] == '\'' {
		return strings.ReplaceAll(in, "''", "'"), nil
	}
	var b strings.Builder
	for i := 0; i < len(in); i++ {
		if in[i] != '\\' {
			b.WriteByte(in[i])
			continue
		}
		i++
		if i >= len(in) {
			return "", fmt.Errorf("bad escape")
		}
		switch in[i] {
		case 'n':
			b.WriteByte('\n')
		case 't':
			b.WriteByte('\t')
		case '"', '\\', '/':
			b.WriteByte(in[i])
		default:
			return "", fmt.Errorf("unsupported escape")
		}
	}
	return b.String(), nil
}

// scalarOrFlow parses a value on one line.
func scalarOrFlow(v string, no int) (any, error) {
	switch v[0] {
	case '&', '*', '!':
		return nil, fmt.Errorf("line %d: anchors, aliases and tags are not supported", no)
	case '[', '{':
		f := &flow{s: v}
		out, err := f.value()
		if err != nil {
			return nil, fmt.Errorf("line %d: %v", no, err)
		}
		f.skip()
		if f.i != len(f.s) {
			return nil, fmt.Errorf("line %d: trailing characters after flow collection", no)
		}
		return out, nil
	case '"', '\'':
		end := closingQuote(v)
		if end != len(v)-1 {
			return nil, fmt.Errorf("line %d: malformed quoted scalar", no)
		}
		s, err := unquote(v)
		if err != nil {
			return nil, fmt.Errorf("line %d: %v", no, err)
		}
		return s, nil
	}
	return v, nil
}

type flow struct {
	s string
	i int
}

func (f *flow) skip() {
	for f.i < len(f.s) && f.s[f.i] == ' ' {
		f.i++
	}
}

func (f *flow) value() (any, error) {
	f.skip()
	if f.i >= len(f.s) {
		return nil, fmt.Errorf("unexpected end of flow collection")
	}
	switch f.s[f.i] {
	case '[':
		f.i++
		out := []any{}
		for {
			f.skip()
			if f.i < len(f.s) && f.s[f.i] == ']' {
				f.i++
				return out, nil
			}
			v, err := f.value()
			if err != nil {
				return nil, err
			}
			out = append(out, v)
			f.skip()
			if f.i < len(f.s) && f.s[f.i] == ',' {
				f.i++
			} else if f.i >= len(f.s) || f.s[f.i] != ']' {
				return nil, fmt.Errorf("malformed flow sequence")
			}
		}
	case '{':
		f.i++
		out := map[string]any{}
		for {
			f.skip()
			if f.i < len(f.s) && f.s[f.i] == '}' {
				f.i++
				return out, nil
			}
			k, err := f.value()
			if err != nil {
				return nil, err
			}
			ks, ok := k.(string)
			if !ok {
				return nil, fmt.Errorf("flow mapping key must be a scalar")
			}
			f.skip()
			if f.i >= len(f.s) || f.s[f.i] != ':' {
				return nil, fmt.Errorf("flow mapping expects ':'")
			}
			f.i++
			v, err := f.value()
			if err != nil {
				return nil, err
			}
			if _, dup := out[ks]; dup {
				return nil, fmt.Errorf("duplicate key %q", ks)
			}
			out[ks] = v
			f.skip()
			if f.i < len(f.s) && f.s[f.i] == ',' {
				f.i++
			} else if f.i >= len(f.s) || f.s[f.i] != '}' {
				return nil, fmt.Errorf("malformed flow mapping")
			}
		}
	case '"', '\'':
		end := closingQuote(f.s[f.i:])
		if end < 0 {
			return nil, fmt.Errorf("unterminated quote")
		}
		s, err := unquote(f.s[f.i : f.i+end+1])
		f.i += end + 1
		return s, err
	case '&', '*', '!':
		return nil, fmt.Errorf("anchors, aliases and tags are not supported")
	}
	start := f.i
	for f.i < len(f.s) && !strings.ContainsRune(",]}", rune(f.s[f.i])) {
		if f.s[f.i] == ':' && (f.i+1 >= len(f.s) || f.s[f.i+1] == ' ') {
			break
		}
		f.i++
	}
	return strings.TrimSpace(f.s[start:f.i]), nil
}
