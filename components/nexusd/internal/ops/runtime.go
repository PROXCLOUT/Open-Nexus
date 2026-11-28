package ops

// runtime.install (contracts/nexusd-ops.md, "Laufzeiten und Pakete"): puts the PHP or Node.js runtime of a service into its cell before a
// deploy. The control plane called it for every PHP website with its own settings and for every Node.js app (RuntimeInstaller, PhpApplier)
// while nexusd did not have it (found on the first real host: `op.invalid`, status 400, in 0 ms). The checks are those of the `php` and `node`
// fields of workload.deploy, so that both ways in accept and refuse the same values.

// RuntimeSettings are the settings of a runtime: the PHP ones (engine, extensions, typed ini values) or the Node.js ones (package manager,
// commands as argument lists). Fields of the other kind are refused.
type RuntimeSettings struct {
	// PHP
	Engine            string      `json:"engine,omitempty"`
	WorkerMode        bool        `json:"workerMode,omitempty"`
	Extensions        []string    `json:"extensions,omitempty"`
	MemoryLimit       string      `json:"memoryLimit,omitempty"`
	UploadMaxFilesize string      `json:"uploadMaxFilesize,omitempty"`
	PostMaxSize       string      `json:"postMaxSize,omitempty"`
	MaxExecutionTime  int         `json:"maxExecutionTime,omitempty"`
	MaxInputVars      int         `json:"maxInputVars,omitempty"`
	Opcache           *PhpOpcache `json:"opcache,omitempty"`
	// Node.js
	PackageManager   string   `json:"packageManager,omitempty"`
	InstallCommand   []string `json:"installCommand,omitempty"`
	BuildCommand     []string `json:"buildCommand,omitempty"`
	StartCommand     []string `json:"startCommand,omitempty"`
	RequireLockfile  bool     `json:"requireLockfile,omitempty"`
	WorkingDirectory string   `json:"workingDirectory,omitempty"`
	NodeEnv          string   `json:"nodeEnv,omitempty"`
}

// RuntimeInstallArgs are the arguments of runtime.install.
type RuntimeInstallArgs struct {
	Cell     string          `json:"cell"`
	Service  string          `json:"service"`
	Kind     string          `json:"kind"` // php | node
	Version  string          `json:"version"`
	Settings RuntimeSettings `json:"settings"`
}

// RuntimeInstallResult is the result of runtime.install.
type RuntimeInstallResult struct {
	Kind    string `json:"kind"`
	Version string `json:"version"`
	// StoreDigest names what was installed: for node the pinned SHA-256 of the release archive (`sha256:…`), for php empty (the
	// packages come from the package source of the cell, not from a node store).
	StoreDigest string `json:"storeDigest"`
	Restarted   bool   `json:"restarted"`
}

// Php returns the PHP view of the settings (what workload.deploy carries as `php`).
func (a RuntimeInstallArgs) Php() PhpDeploy {
	s := a.Settings
	var oc PhpOpcache
	if s.Opcache != nil {
		oc = *s.Opcache
	}
	return PhpDeploy{
		Version: a.Version, Engine: s.Engine, WorkerMode: s.WorkerMode, Extensions: s.Extensions,
		Settings: PhpDeploySettings{MemoryLimit: s.MemoryLimit, UploadMaxFilesize: s.UploadMaxFilesize, PostMaxSize: s.PostMaxSize, MaxExecutionTime: s.MaxExecutionTime, MaxInputVars: s.MaxInputVars, Opcache: oc},
	}
}

// Node returns the Node.js view of the settings (what workload.deploy carries as `node`).
func (a RuntimeInstallArgs) Node() NodeDeploy {
	s := a.Settings
	return NodeDeploy{
		Version: a.Version, PackageManager: s.PackageManager, InstallCommand: s.InstallCommand, BuildCommand: s.BuildCommand, StartCommand: s.StartCommand,
		RequireLockfile: s.RequireLockfile, WorkingDirectory: s.WorkingDirectory, NodeEnv: s.NodeEnv,
	}
}

// Validate checks cell and service, the kind and the settings of the kind with the rules of workload.deploy.
func (a RuntimeInstallArgs) Validate() error {
	if err := (ServiceRef{Cell: a.Cell, Service: a.Service}).Validate(); err != nil {
		return err
	}
	s := a.Settings
	switch a.Kind {
	case "php":
		if s.PackageManager != "" || len(s.InstallCommand) > 0 || len(s.BuildCommand) > 0 || len(s.StartCommand) > 0 || s.RequireLockfile || s.WorkingDirectory != "" || s.NodeEnv != "" {
			return opInvalid("settings of node are not allowed for kind php")
		}
		return a.Php().Validate()
	case "node":
		if s.Engine != "" || s.WorkerMode || len(s.Extensions) > 0 || s.MemoryLimit != "" || s.UploadMaxFilesize != "" || s.PostMaxSize != "" || s.MaxExecutionTime != 0 || s.MaxInputVars != 0 || s.Opcache != nil {
			return opInvalid("settings of php are not allowed for kind node")
		}
		return a.Node().Validate()
	}
	return invalid("kind must be php or node")
}

func init() {
	def[RuntimeInstallArgs]("runtime.install", Spec{Resource: func(a any) (string, string) { return "service", a.(RuntimeInstallArgs).Service }})
}
