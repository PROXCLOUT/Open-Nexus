package ops

import (
	"regexp"
	"strings"
)

// store.script.start / .status / .cancel: the asynchronous form of store.script.run (ADR-0018, addendum).
//
// A script (composer install + npm build) can run for many minutes, longer than one HTTP operation may last
// (opTimeout 140 s, server WriteTimeout 150 s). start launches it DETACHED in the cell and returns at once; the
// control plane polls status. The run is addressed by a runId the caller chooses (one per job step): a second
// start with the same runId and the same script attaches to the run instead of starting the script again, so a
// retried job step cannot run an installer twice. The state lives in the cell (run directory), not in nexusd's
// memory: it survives a nexusd restart. The same fixed argv, the same project user, the same redaction as `run`.
const (
	// StoreRunLostError is the error of a run whose process vanished without an exit file (cell restarted, process killed).
	StoreRunLostError = "store.script_lost"
	// StoreRunCancelledError is the error of a run ended by store.script.cancel.
	StoreRunCancelledError = "store.script_cancelled"

	CodeStoreRunNotFound = "store.run_not_found"
	CodeStoreRunConflict = "store.run_conflict"
)

var storeRunIDRe = regexp.MustCompile(`^[a-z0-9][a-z0-9-]{7,63}$`)

// ValidStoreRunID checks a run id.
func ValidStoreRunID(s string) error {
	if !storeRunIDRe.MatchString(s) {
		return invalid("runId must be 8-64 characters of a-z, 0-9 and -")
	}
	return nil
}

// StoreScriptStartArgs are the arguments of store.script.start: those of store.script.run plus the run id.
type StoreScriptStartArgs struct {
	StoreScriptRunArgs
	RunID string `json:"runId"`
}

// Validate checks the run arguments and the run id.
func (a StoreScriptStartArgs) Validate() error {
	if err := a.StoreScriptRunArgs.Validate(); err != nil {
		return err
	}
	return ValidStoreRunID(a.RunID)
}

// StoreScriptStartResult is the result of store.script.start.
type StoreScriptStartResult struct {
	RunID string `json:"runId"`
	// State is "running" or "finished" (an attach can hit a run that is already over).
	State string `json:"state"`
	// Attached is true when the run existed already and the script was NOT started again.
	Attached   bool   `json:"attached"`
	ScriptPath string `json:"scriptPath"`
}

// StoreScriptStatusArgs are the arguments of store.script.status. Env and SecretKeys carry the values to redact
// from the output (the output stays unredacted in the cell, nexusd keeps no secrets of its own).
type StoreScriptStatusArgs struct {
	Cell       string            `json:"cell"`
	RunID      string            `json:"runId"`
	Env        map[string]string `json:"env"`
	SecretKeys []string          `json:"secretKeys"`
}

// Validate checks cell, run id and the redaction values.
func (a StoreScriptStatusArgs) Validate() error {
	if err := ValidName(a.Cell); err != nil {
		return err
	}
	if err := ValidStoreRunID(a.RunID); err != nil {
		return err
	}
	return validateStoreEnv(a.Env, a.SecretKeys)
}

// SecretValues returns the values to redact (as for store.script.run).
func (a StoreScriptStatusArgs) SecretValues() []string {
	return StoreScriptRunArgs{Env: a.Env, SecretKeys: a.SecretKeys}.SecretValues()
}

// StoreScriptRunRef addresses one run (store.script.cancel).
type StoreScriptRunRef struct {
	Cell  string `json:"cell"`
	RunID string `json:"runId"`
}

// Validate checks cell and run id.
func (a StoreScriptRunRef) Validate() error {
	if err := ValidName(a.Cell); err != nil {
		return err
	}
	return ValidStoreRunID(a.RunID)
}

// StoreScriptStatusResult is the result of store.script.status. While the run is going, ExitCode is 0 and the
// output is the tail so far (the control plane shows it as progress). A finished run whose process vanished
// without an exit file has Error "store.script_lost" (and ExitCode -1).
type StoreScriptStatusResult struct {
	RunID      string `json:"runId"`
	State      string `json:"state"` // running | finished
	ExitCode   int    `json:"exitCode"`
	Stdout     string `json:"stdout"`
	Stderr     string `json:"stderr"`
	Truncated  bool   `json:"truncated"`
	TimedOut   bool   `json:"timedOut"`
	DurationMs int64  `json:"durationMs"`
	ScriptPath string `json:"scriptPath"`
	Error      string `json:"error,omitempty"`
}

// StoreScriptCancelResult is the result of store.script.cancel.
type StoreScriptCancelResult struct {
	RunID string `json:"runId"`
	// Cancelled is true when a running script was stopped, false when the run had already finished.
	Cancelled bool `json:"cancelled"`
}

// StoreRunDir is the run directory in the cell (never from the caller: built from the validated run id).
func StoreRunDir(runID string) string { return StoreRunsDir + "/" + strings.ToLower(runID) }

func init() {
	run := func(a any) (string, string) {
		switch r := a.(type) {
		case StoreScriptStartArgs:
			return "cell", r.Cell
		case StoreScriptStatusArgs:
			return "cell", r.Cell
		}
		return "cell", a.(StoreScriptRunRef).Cell
	}
	// Async: none of them holds the global operation lock while it talks to the cell. Only start is ever slow
	// (writes the script, one exec); the script itself runs detached and for as long as timeoutSeconds allows.
	def[StoreScriptStartArgs]("store.script.start", Spec{
		Async:    true,
		Resource: run,
		Protect: func(a any) string { // ADR-0017: a protected snapshot before uninstall
			if r := a.(StoreScriptStartArgs); r.Phase == "uninstall" {
				return r.Cell
			}
			return ""
		},
	})
	def[StoreScriptStatusArgs]("store.script.status", Spec{Async: true, Resource: run})
	def[StoreScriptRunRef]("store.script.cancel", Spec{Async: true, Resource: run})
	readOnly["store.script.status"] = true
}
