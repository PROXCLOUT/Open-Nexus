package ops

import "regexp"

// Datenbank-Verwaltung im Browser (contracts/nexusd-ops.md, "dbadmin.*"):
// phpMyAdmin or Adminer runs inside the cell of the database. The session
// token is a secret: it is only passed on to the tool, never logged (the
// event log carries the resource, not the arguments). The database password
// is not an argument at all, only a reference to the secret stored in the cell.

// Limits of a dbadmin session.
const (
	MaxDbAdminTTLSeconds = 28800
	MinDbAdminTokenLen   = 32
)

var (
	dbAdminToken   = regexp.MustCompile(`^[A-Za-z0-9_-]{32,128}$`)
	dbAdminCredRef = regexp.MustCompile(`^cell-secret:[A-Za-z0-9_.-]{1,64}/[A-Za-z0-9_.-]{1,64}$`)
)

// DbAdminTools are the supported tools.
var DbAdminTools = []string{"phpmyadmin", "adminer"}

// DbAdminStartArgs are the arguments of dbadmin.start.
type DbAdminStartArgs struct {
	Cell          string `json:"cell"`
	Service       string `json:"service"`
	Tool          string `json:"tool"`
	SessionToken  string `json:"sessionToken"`
	TTLSeconds    int    `json:"ttlSeconds"`
	IdleSeconds   int    `json:"idleSeconds"`
	ReadOnly      bool   `json:"readOnly"`
	CredentialRef string `json:"credentialRef"`
}

// Validate checks names, tool, token length and charset, durations and the reference.
func (a DbAdminStartArgs) Validate() error {
	if err := (ServiceRef{Cell: a.Cell, Service: a.Service}).Validate(); err != nil {
		return err
	}
	if a.Tool != "phpmyadmin" && a.Tool != "adminer" {
		return invalid("tool must be phpmyadmin or adminer")
	}
	if !dbAdminToken.MatchString(a.SessionToken) {
		return invalid("sessionToken must be %d-128 characters of A-Z a-z 0-9 _ -", MinDbAdminTokenLen)
	}
	if a.TTLSeconds < 60 || a.TTLSeconds > MaxDbAdminTTLSeconds {
		return invalid("ttlSeconds must be 60-%d", MaxDbAdminTTLSeconds)
	}
	if a.IdleSeconds < 60 || a.IdleSeconds > a.TTLSeconds {
		return invalid("idleSeconds must be 60 up to ttlSeconds")
	}
	if !dbAdminCredRef.MatchString(a.CredentialRef) {
		return invalid("credentialRef must be cell-secret:<service>/<name>")
	}
	return nil
}

// DbAdminStartResult is the result of dbadmin.start: the port on the cell address the edge forwards to.
type DbAdminStartResult struct {
	ListenPort int    `json:"listenPort"`
	StartedAt  string `json:"startedAt"`
}

func init() {
	svc := func(a any) (string, string) { return "service", a.(DbAdminStartArgs).Service }
	def[DbAdminStartArgs]("dbadmin.start", Spec{Resource: svc})
	def[ServiceRef]("dbadmin.stop", Spec{Resource: func(a any) (string, string) { return "service", a.(ServiceRef).Service }})
}
