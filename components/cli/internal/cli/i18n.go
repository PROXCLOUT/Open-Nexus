package cli

import (
	"embed"
	"encoding/json"
	"fmt"
	"sort"
	"strconv"
	"strings"
)

//go:embed messages_*.json
var messagesFS embed.FS

// Supported languages; en is complete and the fallback for everything else.
var languages = []string{"de", "en", "fr", "es"}

const fallbackLang = "en"

type catalog map[string]map[string]string

func loadCatalog() catalog {
	c := catalog{}
	for _, l := range languages {
		b, err := messagesFS.ReadFile("messages_" + l + ".json")
		if err != nil {
			panic(err)
		}
		m := map[string]string{}
		if err := json.Unmarshal(b, &m); err != nil {
			panic("messages_" + l + ".json: " + err.Error())
		}
		c[l] = m
	}
	return c
}

// detectLang picks the language: --lang, NEXUS_LANG, LC_ALL, LANG; else en.
func detectLang(flagValue string, getenv func(string) string) string {
	for _, v := range []string{flagValue, getenv("NEXUS_LANG"), getenv("LC_ALL"), getenv("LANG")} {
		if l := normalizeLang(v); l != "" {
			return l
		}
		if v != "" && v != "C" && v != "POSIX" {
			// a set but unsupported language ends the search: fall back to en
			return fallbackLang
		}
	}
	return fallbackLang
}

// normalizeLang maps "de_DE.UTF-8", "FR", "es-ES" to a supported code, else "".
func normalizeLang(v string) string {
	v = strings.ToLower(strings.TrimSpace(v))
	if len(v) < 2 {
		return ""
	}
	if len(v) > 2 && v[2] != '_' && v[2] != '-' && v[2] != '.' && v[2] != '@' {
		return ""
	}
	for _, l := range languages {
		if v[:2] == l {
			return l
		}
	}
	return ""
}

func formatValue(v any) string {
	switch x := v.(type) {
	case string:
		return x
	case float64:
		return strconv.FormatFloat(x, 'f', -1, 64)
	case nil:
		return ""
	case map[string]any, []any:
		b, _ := json.Marshal(x)
		return string(b)
	default:
		return fmt.Sprint(x)
	}
}

// lookup returns the message for key in the active language, then en.
func (a *App) lookup(key string) (string, bool) {
	if s, ok := a.cat[a.lang][key]; ok {
		return s, true
	}
	if s, ok := a.cat[fallbackLang][key]; ok {
		return s, true
	}
	return "", false
}

func interpolate(s string, params map[string]any) string {
	if !strings.Contains(s, "{") {
		return s
	}
	for k, v := range params {
		s = strings.ReplaceAll(s, "{"+k+"}", formatValue(v))
	}
	return s
}

// T translates a CLI message; kv are alternating parameter names and values.
func (a *App) T(key string, kv ...any) string {
	s, ok := a.lookup(key)
	if !ok {
		return key
	}
	params := map[string]any{}
	for i := 0; i+1 < len(kv); i += 2 {
		params[fmt.Sprint(kv[i])] = kv[i+1]
	}
	return interpolate(s, params)
}

// Render renders a server key with params from the catalog; unknown keys
// become "key name=value ..." so nothing is lost.
func (a *App) Render(key string, params map[string]any) string {
	if s, ok := a.lookup(key); ok {
		p := map[string]any{}
		for k, v := range params {
			p[k] = v
			// ISO timestamps are shown in local time
			if sv, isStr := v.(string); isStr {
				if t, ok := parseTime(sv); ok {
					p[k] = formatTime(t)
				}
			}
		}
		return interpolate(s, p)
	}
	if len(params) == 0 {
		return key
	}
	names := make([]string, 0, len(params))
	for k := range params {
		names = append(names, k)
	}
	sort.Strings(names)
	parts := []string{key}
	for _, k := range names {
		parts = append(parts, k+"="+formatValue(params[k]))
	}
	return strings.Join(parts, " ")
}
