package ops

import (
	"crypto/sha256"
	"crypto/subtle"
	"encoding/base64"
	"encoding/hex"
	"net/url"
	"regexp"
	"sort"
	"strings"
	"unicode/utf8"
)

// store.script.run (ADR-0018): the second reviewed fixed-argv exception next
// to the terminal. The control plane sends the script CONTENT; nexusd checks
// the SHA-256, writes it into the cell (root-owned, read-only for the project
// user) and runs it as the unprivileged project user with a fixed argv. The
// caller never chooses argv, user or path.
const (
	MaxStoreScript       = 64 << 10 // bytes per script
	MaxStoreOutput       = 64 << 10 // bytes per stream returned
	MaxStoreEnvEntries   = 64
	MaxStoreEnvValue     = 8 << 10
	MaxStoreTimeoutSecs  = 1800
	StoreScriptDirPrefix = "/opt/opennexus/store"
	// StoreRunsDir holds the run directories of store.script.start (state of detached runs, inside the cell).
	StoreRunsDir = "/var/lib/opennexus/store-runs"
)

// StorePhases are the only phases a script can run in.
var StorePhases = map[string]bool{"install": true, "update": true, "uninstall": true, "healthcheck": true}

var (
	storeItemRe = regexp.MustCompile(`^[a-z0-9][a-z0-9._-]{0,99}$`)
	storeVerRe  = regexp.MustCompile(`^[0-9A-Za-z][0-9A-Za-z._+-]{0,39}$`)
	storeEnvRe  = regexp.MustCompile(`^[A-Z][A-Z0-9_]{0,63}$`)
	sha256Hex   = regexp.MustCompile(`^[0-9a-f]{64}$`)
	// storeEnvReserved cannot be set by an item: they change how the shell or the loader behaves.
	storeEnvReserved = map[string]bool{
		"PATH": true, "HOME": true, "IFS": true, "ENV": true, "BASH_ENV": true, "SHELL": true, "USER": true, "LOGNAME": true,
		"PWD": true, "OLDPWD": true, "SHELLOPTS": true, "PS4": true, "CDPATH": true, "GLOBIGNORE": true, "LANG": true, "LC_ALL": true,
	}
)

// StoreScriptRunArgs are the arguments of store.script.run.
type StoreScriptRunArgs struct {
	FilesBase
	ItemID         string            `json:"itemId"`
	Version        string            `json:"version"`
	Phase          string            `json:"phase"`
	Script         string            `json:"script"`
	ScriptSha256   string            `json:"scriptSha256"`
	Env            map[string]string `json:"env"`
	SecretKeys     []string          `json:"secretKeys"`
	TimeoutSeconds int               `json:"timeoutSeconds"`
	// Prepare: Node.js and allowlisted Debian packages nexusd installs as root of the cell before the script runs (install and update only).
	Prepare *StorePrepare `json:"prepare,omitempty"`
}

// Validate checks every field against a fixed pattern and the hash.
func (a StoreScriptRunArgs) Validate() error {
	if err := a.FilesBase.Validate(); err != nil {
		return err
	}
	if !storeItemRe.MatchString(a.ItemID) || strings.Contains(a.ItemID, "..") {
		return invalid("invalid itemId")
	}
	if !storeVerRe.MatchString(a.Version) || strings.Contains(a.Version, "..") {
		return invalid("invalid version")
	}
	if !StorePhases[a.Phase] {
		return invalid("phase must be install, update, uninstall or healthcheck")
	}
	if a.Script == "" || len(a.Script) > MaxStoreScript {
		return invalid("script must be 1-%d bytes", MaxStoreScript)
	}
	if !utf8.ValidString(a.Script) || strings.ContainsRune(a.Script, 0) {
		return invalid("script must be UTF-8 without NUL")
	}
	if !sha256Hex.MatchString(a.ScriptSha256) {
		return invalid("scriptSha256 must be 64 lower-case hex characters")
	}
	sum := sha256.Sum256([]byte(a.Script))
	if subtle.ConstantTimeCompare([]byte(hex.EncodeToString(sum[:])), []byte(a.ScriptSha256)) != 1 {
		return Errorf(CodeStoreScriptHash, "sha256 of the script does not match scriptSha256")
	}
	if a.TimeoutSeconds < 1 || a.TimeoutSeconds > MaxStoreTimeoutSecs {
		return invalid("timeoutSeconds must be 1-%d", MaxStoreTimeoutSecs)
	}
	if !a.Prepare.Empty() {
		if a.Phase != "install" && a.Phase != "update" {
			return invalid("prepare is only allowed for the phases install and update")
		}
		if err := a.Prepare.Validate(); err != nil {
			return err
		}
	}
	return validateStoreEnv(a.Env, a.SecretKeys)
}

// validateStoreEnv checks the environment of a script and the names of its secrets.
func validateStoreEnv(env map[string]string, secretKeys []string) error {
	if len(env) > MaxStoreEnvEntries {
		return invalid("at most %d env entries", MaxStoreEnvEntries)
	}
	for k, v := range env {
		if !storeEnvRe.MatchString(k) || storeEnvReserved[k] || strings.HasPrefix(k, "LD_") || strings.HasPrefix(k, "NEXUS_") {
			return invalid("invalid or reserved env name")
		}
		if len(v) > MaxStoreEnvValue || strings.ContainsRune(v, 0) || !utf8.ValidString(v) {
			return invalid("invalid env value")
		}
	}
	if len(secretKeys) > MaxStoreEnvEntries {
		return invalid("too many secretKeys")
	}
	for _, k := range secretKeys {
		if _, ok := env[k]; !ok {
			return invalid("secretKeys must name env entries")
		}
	}
	return nil
}

// ScriptPath is where the script lives in the cell (never from the caller).
func (a StoreScriptRunArgs) ScriptPath() string {
	return StoreScriptDirPrefix + "/" + a.ItemID + "/" + a.Version + "/" + a.Phase + ".sh"
}

// SecretValues returns the values to redact from the output (non-empty only).
func (a StoreScriptRunArgs) SecretValues() []string {
	var out []string
	for _, k := range a.SecretKeys {
		if v := a.Env[k]; len(v) >= 3 {
			out = append(out, v)
		}
	}
	// longest first so that a secret holding another one is replaced as a whole
	sort.Slice(out, func(i, j int) bool { return len(out[i]) > len(out[j]) })
	return out
}

// secretForms are the usual encodings of a secret value (only those that differ from it and are long enough not to hit ordinary text).
func secretForms(v string) []string {
	b := []byte(v)
	forms := []string{
		base64.StdEncoding.EncodeToString(b), base64.RawStdEncoding.EncodeToString(b), base64.URLEncoding.EncodeToString(b), base64.RawURLEncoding.EncodeToString(b),
		hex.EncodeToString(b), strings.ToUpper(hex.EncodeToString(b)), url.QueryEscape(v), url.PathEscape(v),
	}
	var out []string
	seen := map[string]bool{v: true}
	for _, f := range forms {
		if len(f) >= 8 && !seen[f] {
			seen[f] = true
			out = append(out, f)
		}
	}
	return out
}

// StoreScriptResult is the result of store.script.run. The output is
// redacted for the secret env values and truncated to MaxStoreOutput.
type StoreScriptResult struct {
	ExitCode   int    `json:"exitCode"`
	Stdout     string `json:"stdout"`
	Stderr     string `json:"stderr"`
	Truncated  bool   `json:"truncated"`
	TimedOut   bool   `json:"timedOut"`
	DurationMs int64  `json:"durationMs"`
	ScriptPath string `json:"scriptPath"`
}

// Redact replaces every secret value in s and cuts s to its last
// MaxStoreOutput bytes (truncated reports the cut).
func Redact(s string, secrets []string) (out string, truncated bool) {
	for _, v := range secrets {
		s = strings.ReplaceAll(s, v, "***")
	}
	// The forms tools print a secret in without being asked: `curl -v` and git show it base64-coded in a header, a URL carries it
	// percent-encoded, a debug dump as hex (checkpoint 2, ST-08). A script that wants to leak a value still can; this is about accidents.
	for _, v := range secrets {
		for _, form := range secretForms(v) {
			s = strings.ReplaceAll(s, form, "***")
		}
	}
	s = ScrubTransport(s) // Authorization headers and URL credentials: "user:secret" in base64 is none of the forms above
	if len(s) > MaxStoreOutput {
		return strings.ToValidUTF8(s[len(s)-MaxStoreOutput:], ""), true
	}
	return strings.ToValidUTF8(s, "�"), false
}
