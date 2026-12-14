package ops

import "regexp"

// Uploaded Node.js apps (contracts/nexusd-ops.md, "Hochgeladene Node-Apps"): the browser sends an archive through the ticket
// and relay stream of the file manager into a fixed staging directory of the cell; workload.deploy then unpacks it.

// CodeNodeStartUndetected: the start command was neither given nor found in the release (400). params.candidates lists files
// that could be meant.
const CodeNodeStartUndetected = "runtime.start_undetected"

// CodeUploadMissing: the staged archive does not exist (any more) (404).
const CodeUploadMissing = "upload.not_found"

// MaxUploadStageBytes is the ceiling of the ticket of workload.upload.prepare (the archive limit of nodeapp).
const MaxUploadStageBytes = 1 << 30

var uploadStageNameRe = regexp.MustCompile(`^[a-f0-9]{24}\.(zip|tar\.gz|tgz)$`)

// UploadPrepareArgs are the arguments of workload.upload.prepare: a ticket for ONE archive in the staging directory of the service.
type UploadPrepareArgs struct {
	Cell     string `json:"cell"`
	Service  string `json:"service"`
	Name     string `json:"name"`
	MaxBytes int64  `json:"maxBytes"`
}

// Validate checks cell, service, name and limit.
func (a UploadPrepareArgs) Validate() error {
	if err := ValidName(a.Cell); err != nil {
		return err
	}
	if err := ValidService(a.Service); err != nil {
		return err
	}
	if !uploadStageNameRe.MatchString(a.Name) {
		return invalid("name must be <24 hex>.zip, .tar.gz or .tgz")
	}
	if a.MaxBytes < 1 || a.MaxBytes > MaxUploadStageBytes {
		return invalid("maxBytes must be 1..%d", MaxUploadStageBytes)
	}
	return nil
}

// UploadInspectArgs are the arguments of workload.upload.inspect: read-only look into a staged archive.
type UploadInspectArgs struct {
	Cell    string        `json:"cell"`
	Service string        `json:"service"`
	Name    string        `json:"name"`
	Limits  *UploadLimits `json:"limits,omitempty"`
}

// Validate checks cell, service, name and limits.
func (a UploadInspectArgs) Validate() error {
	return UploadPrepareArgs{Cell: a.Cell, Service: a.Service, Name: a.Name, MaxBytes: 1}.Validate()
}

// UploadInspectResult is what the archive holds, as far as the start of the app is concerned. Nothing was unpacked.
type UploadInspectResult struct {
	Format          string   `json:"format"` // zip | tar.gz
	Entries         int      `json:"entries"`
	UnpackedBytes   int64    `json:"unpackedBytes"`
	ArchiveBytes    int64    `json:"archiveBytes"`
	StripPrefix     string   `json:"stripPrefix"` // the single top-level folder that is removed ("" = none)
	Start           []string `json:"start"`       // detected start command (null if none)
	StartSource     string   `json:"startSource"` // packageStart | packageMain | wellKnown | distServer | ambiguous | none
	Candidates      []string `json:"candidates"`  // files that could be the entry
	NodeHint        string   `json:"nodeHint"`    // lowest offered Node.js major that satisfies engines.node ("" = none)
	HasPackageJSON  bool     `json:"hasPackageJson"`
	HasDependencies bool     `json:"hasDependencies"` // dependencies of package.json (an install runs only then)
}

func init() {
	def[UploadPrepareArgs]("workload.upload.prepare", Spec{Resource: func(a any) (string, string) { return "service", a.(UploadPrepareArgs).Service }})
	def[UploadInspectArgs]("workload.upload.inspect", Spec{Resource: func(a any) (string, string) { return "service", a.(UploadInspectArgs).Service }})
}
