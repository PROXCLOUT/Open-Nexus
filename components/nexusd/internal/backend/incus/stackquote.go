package incus

import (
	"strings"
	"unicode/utf8"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// oci.entrypoint is ONE string (Incus 7.0.2 has no oci.cmd). Measured 2026-12-13 (docs/security/messungen/2026-12-13-compose-spike-lauf3.txt, D):
// the value is split into words like a shell would, quotes and backslash take effect, nothing is expanded ($HOME and ";" stay
// literal), a JSON list is not understood. A compose command or entrypoint is an argument VECTOR, so nexusd must write it so that the
// splitter gives back exactly the same vector. Rules:
//
//   - an argument made only of characters that are plain in every shell-like splitter stays as it is;
//   - everything else is wrapped in single quotes, a single quote inside becomes '\'' (close, escaped quote, open): inside single
//     quotes nothing but the closing quote has a meaning, so $, ;, backslash, spaces and double quotes are literal;
//   - what cannot be represented without a guess is refused: an empty argument (whether the splitter keeps an empty word is not
//     measured, and a swallowed word would shift every later argument), control characters including newline and tab, NUL, invalid
//     UTF-8, and a vector with no argument at all.
//
// The measured forms are the plain word, the double-quoted word, the single-quoted word and the backslash-escaped space; the escaped
// single quote ('\'') rests on the same two measured rules (single quotes are literal, a backslash escapes the next character).

const (
	maxEntrypointArgs  = 256
	maxEntrypointBytes = 64 << 10
)

func plainWordByte(c byte) bool {
	switch {
	case c >= 'a' && c <= 'z', c >= 'A' && c <= 'Z', c >= '0' && c <= '9':
		return true
	}
	return strings.IndexByte("_@%+=:,./-", c) >= 0
}

// quoteArg quotes one argument; ok=false when it cannot be represented.
func quoteArg(a string) (string, bool) {
	if a == "" || !utf8.ValidString(a) {
		return "", false
	}
	plain := true
	for i := 0; i < len(a); i++ {
		c := a[i]
		if c < 0x20 || c == 0x7f {
			return "", false
		}
		if !plainWordByte(c) {
			plain = false
		}
	}
	if plain {
		return a, true
	}
	return "'" + strings.ReplaceAll(a, "'", `'\''`) + "'", true
}

// entrypointString turns an argument vector into the value of oci.entrypoint. The error is args.invalid with params.path naming the
// first argument that cannot be represented.
func entrypointString(argv []string, path string) (string, error) {
	if len(argv) == 0 || len(argv) > maxEntrypointArgs {
		return "", ops.Errorf(ops.CodeArgsInvalid, "%s: a command needs 1 to %d arguments", path, maxEntrypointArgs)
	}
	var b strings.Builder
	for i, a := range argv {
		q, ok := quoteArg(a)
		if !ok {
			e := ops.Errorf(ops.CodeArgsInvalid, "%s: argument %d cannot be passed to the container safely (empty, control character or not UTF-8)", path, i)
			e.Params = map[string]any{"path": path}
			return "", e
		}
		if i > 0 {
			b.WriteByte(' ')
		}
		b.WriteString(q)
		if b.Len() > maxEntrypointBytes {
			return "", ops.Errorf(ops.CodeArgsInvalid, "%s: the command is longer than %d bytes", path, maxEntrypointBytes)
		}
	}
	return b.String(), nil
}

// effectiveCommand is the vector the container runs. Docker semantics: an entrypoint of the compose file replaces the image's
// entrypoint AND drops the image's cmd (unless the file also gives a command); a command alone replaces the image's cmd only.
// ok=false when the file overrides neither (nothing to set, the image decides).
func effectiveCommand(hasEntry bool, entry []string, hasCmd bool, cmd, imgEntry, imgCmd []string) (argv []string, override bool) {
	if !hasEntry && !hasCmd {
		return nil, false
	}
	ep, c := imgEntry, imgCmd
	if hasEntry {
		ep, c = entry, nil
	}
	if hasCmd {
		c = cmd
	}
	return append(append([]string{}, ep...), c...), true
}
