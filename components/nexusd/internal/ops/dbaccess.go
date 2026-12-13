package ops

// database.access.set (ADR-0024): opens or closes the network listener of a database service INSIDE its cell.
//
// Default (and after `external:false`): the engine listens on the loopback address only (MariaDB `bind-address=127.0.0.1`,
// PostgreSQL `listen_addresses='localhost'`). With `external:true` it listens on all cell addresses and TLS becomes mandatory
// for every non-loopback connection. That alone publishes NOTHING: the cell firewall still drops every new connection into a
// project cell, only `node.ports.set` (role `db`, mandatory source allowlist) lets marked flows in.

// DatabaseAccessSetArgs are the arguments of database.access.set.
type DatabaseAccessSetArgs struct {
	Cell     string `json:"cell"`
	Service  string `json:"service"`
	External bool   `json:"external"`
}

// Validate checks cell and service names.
func (a DatabaseAccessSetArgs) Validate() error {
	return ServiceRef{Cell: a.Cell, Service: a.Service}.Validate()
}

// DatabaseAccessSetResult reports the state the engine is in now.
type DatabaseAccessSetResult struct {
	External bool `json:"external"`
	Port     int  `json:"port"`
	TLS      bool `json:"tls"`
}

func init() {
	def[DatabaseAccessSetArgs]("database.access.set", Spec{Resource: func(a any) (string, string) { return "service", a.(DatabaseAccessSetArgs).Service }})
}
