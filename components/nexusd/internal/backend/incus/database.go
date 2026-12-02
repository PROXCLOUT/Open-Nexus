package incus

import (
	"context"
	"crypto/rand"
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

const (
	dbDataRoot     = "/var/lib/opennexus/databases"
	dbBootstrapDir = "/run/opennexus"
	markerMariaDB  = "/var/lib/opennexus/rt-mariadb"
	markerPostgres = "/var/lib/opennexus/rt-postgres"
	mariadbUnit    = "mariadb.service"
	postgresqlUnit = "postgresql.service"
)

type dbMeta struct {
	Kind         string   `json:"kind"`
	Label        string   `json:"label,omitempty"`
	Port         int      `json:"port"`
	Units        []string `json:"units"`
	StartedAt    string   `json:"startedAt,omitempty"`
	Engine       string   `json:"engine"`
	Version      string   `json:"version"`
	Database     string   `json:"database"`
	Username     string   `json:"username"`
	PasswordHash string   `json:"passwordHash,omitempty"`
	RotatedAt    string   `json:"rotatedAt,omitempty"`
	DataDir      string   `json:"dataDir,omitempty"`
}

func dbRandToken(n int) string {
	b := make([]byte, n)
	if _, err := rand.Read(b); err != nil {
		panic(err)
	}
	return base64.RawURLEncoding.EncodeToString(b)
}

func dbHashPW(p string) string {
	sum := sha256.Sum256([]byte(p))
	return hex.EncodeToString(sum[:])
}

func sqlLit(s string) string { return strings.ReplaceAll(s, "'", "''") }

func (b *Backend) loadDbMeta(in instance, service string) (dbMeta, bool) {
	var m dbMeta
	raw := in.Config[svcKey(service)]
	if raw == "" || json.Unmarshal([]byte(raw), &m) != nil || m.Kind != "database" {
		return m, false
	}
	return m, true
}

func (b *Backend) saveDbMeta(ctx context.Context, cell, service string, m dbMeta) error {
	return b.patchConfig(ctx, cell, map[string]string{svcKey(service): mustJSON(m)})
}

func (b *Backend) databaseCount(in instance) int {
	n := 0
	for k, raw := range in.Config {
		if !strings.HasPrefix(k, keySvcPre) || raw == "" {
			continue
		}
		var m dbMeta
		if json.Unmarshal([]byte(raw), &m) == nil && m.Kind == "database" {
			n++
		}
	}
	return n
}

func (b *Backend) database(ctx context.Context, cell, service string) (instance, dbMeta, error) {
	in, err := b.runningCell(ctx, cell)
	if err != nil {
		return in, dbMeta{}, err
	}
	m, ok := b.loadDbMeta(in, service)
	if !ok {
		return in, m, ops.Errorf(ops.CodeDatabaseNotFound, "database '%s' not found in cell '%s'", service, cell)
	}
	return in, m, nil
}

func dbPort(engine string) int {
	if engine == "postgres" {
		return 5432
	}
	return 3306
}

func dbMarker(engine string) string {
	if engine == "postgres" {
		return markerPostgres
	}
	return markerMariaDB
}

func dbPackages(engine string) []string {
	if engine == "postgres" {
		return []string{"postgresql"}
	}
	return []string{"mariadb-server"}
}

func dbUnit(engine string) string {
	if engine == "postgres" {
		return postgresqlUnit
	}
	return mariadbUnit
}

func dbEngineReject(engine string) error {
	switch engine {
	case "mariadb", "mysql", "postgres":
		return nil
	default:
		return ops.Errorf(ops.CodeOpInvalid, "unsupported database engine %q", engine)
	}
}

// DatabaseCreate provisions MariaDB or PostgreSQL in the cell and returns the
// generated password once.
func (b *Backend) DatabaseCreate(ctx context.Context, a ops.DatabaseCreateArgs) (ops.DatabaseCreateResult, error) {
	in, err := b.runningCell(ctx, a.Cell)
	if err != nil {
		return ops.DatabaseCreateResult{}, err
	}
	if _, ok := b.meta(in, a.Service); ok {
		return ops.DatabaseCreateResult{}, ops.Errorf(ops.CodeDatabaseExists, "service '%s' already exists in cell '%s'", a.Service, a.Cell)
	}
	if err := b.ensureBase(ctx, a.Cell); err != nil {
		return ops.DatabaseCreateResult{}, err
	}
	if err := dbEngineReject(a.Engine); err != nil {
		return ops.DatabaseCreateResult{}, err
	}
	cell := a.Cell
	engine, unit := a.Engine, dbUnit(a.Engine)
	port := dbPort(engine)
	if err := b.apt(ctx, cell, dbMarker(engine), dbPackages(engine)...); err != nil {
		return ops.DatabaseCreateResult{}, err
	}
	user := a.Database
	if len(user) > 32 {
		user = user[:32]
	}
	pw := dbRandToken(24)
	dataDir := dbDataRoot + "/" + a.Service
	if engine != "postgres" {
		// ADR-0024: explicit, not only the distribution default - the engine listens on the loopback address only
		if err := b.putMariadbAccess(ctx, cell, false); err != nil {
			return ops.DatabaseCreateResult{}, err
		}
	}
	for _, argv := range [][]string{
		{"/usr/bin/install", "-d", "-m", "0755", dataDir},
		{"/usr/bin/systemctl", "enable", unit},
		{"/usr/bin/systemctl", "restart", unit},
	} {
		if _, err := b.run(ctx, cell, argv, execOpts{}); err != nil {
			return ops.DatabaseCreateResult{}, err
		}
	}
	if engine == "postgres" {
		if _, err := b.run(ctx, cell, []string{"/usr/sbin/runuser", "-u", "postgres", "--", "/usr/bin/psql", "-c", "ALTER SYSTEM SET listen_addresses = 'localhost'"}, execOpts{}); err != nil {
			return ops.DatabaseCreateResult{}, err
		}
	}
	bootstrap := dbBootstrapDir + "/" + a.Service + ".sql"
	var sql string
	switch engine {
	case "postgres":
		sql = fmt.Sprintf("CREATE DATABASE %q;\nCREATE USER %q WITH ENCRYPTED PASSWORD '%s';\nGRANT ALL PRIVILEGES ON DATABASE %q TO %q;\n",
			a.Database, user, sqlLit(pw), a.Database, user)
	case "mariadb", "mysql":
		// ALTER USER after CREATE USER IF NOT EXISTS: a user left over from an earlier install with the same name (same cell)
		// keeps its old password otherwise, and the app gets "Access denied (1045)" – found on the real host with KIWI
		sql = fmt.Sprintf("CREATE DATABASE IF NOT EXISTS `%s`;\nCREATE USER IF NOT EXISTS '%s'@'%%' IDENTIFIED BY '%s';\nALTER USER '%s'@'%%' IDENTIFIED BY '%s';\nGRANT ALL PRIVILEGES ON `%s`.* TO '%s'@'%%';\nFLUSH PRIVILEGES;\n",
			a.Database, user, sqlLit(pw), user, sqlLit(pw), a.Database, user)
	default:
		return ops.DatabaseCreateResult{}, dbEngineReject(engine)
	}
	if err := b.putDbBootstrap(ctx, cell, bootstrap, []byte(sql), engine); err != nil {
		return ops.DatabaseCreateResult{}, err
	}
	if engine == "postgres" {
		if _, err := b.run(ctx, cell, []string{"/usr/sbin/runuser", "-u", "postgres", "--", "/usr/bin/psql", "-v", "ON_ERROR_STOP=1", "-f", bootstrap}, execOpts{}); err != nil {
			return ops.DatabaseCreateResult{}, err
		}
	} else {
		if _, err := b.run(ctx, cell, []string{"/usr/bin/mysql", "-e", "source " + bootstrap}, execOpts{}); err != nil {
			return ops.DatabaseCreateResult{}, err
		}
	}
	now := time.Now().UTC().Format(time.RFC3339)
	m := dbMeta{
		Kind: "database", Label: a.Label, Port: port, Units: []string{unit}, StartedAt: now,
		Engine: engine, Version: a.Version, Database: a.Database, Username: user,
		PasswordHash: dbHashPW(pw), DataDir: dataDir,
	}
	if err := b.saveDbMeta(ctx, cell, a.Service, m); err != nil {
		return ops.DatabaseCreateResult{}, err
	}
	if err := b.storeDbSecret(ctx, cell, a.Service, pw); err != nil {
		return ops.DatabaseCreateResult{}, err
	}
	return ops.DatabaseCreateResult{Host: a.Service, Port: port, Database: a.Database, Username: user, Password: pw}, nil
}

// DatabaseDelete stops the engine when it was the last database and removes service data.
func (b *Backend) DatabaseDelete(ctx context.Context, a ops.ServiceRef) (ops.Empty, error) {
	in, m, err := b.database(ctx, a.Cell, a.Service)
	if err != nil {
		return ops.Empty{}, err
	}
	if err := dbEngineReject(m.Engine); err != nil {
		return ops.Empty{}, err
	}
	cell := a.Cell
	bootstrap := dbBootstrapDir + "/" + a.Service + "-drop.sql"
	var sql string
	switch m.Engine {
	case "postgres":
		sql = fmt.Sprintf("DROP DATABASE IF EXISTS %q;\nDROP USER IF EXISTS %q;\n", m.Database, m.Username)
	case "mariadb", "mysql":
		sql = fmt.Sprintf("DROP DATABASE IF EXISTS `%s`;\nDROP USER IF EXISTS '%s'@'%%';\nFLUSH PRIVILEGES;\n", m.Database, m.Username)
	default:
		return ops.Empty{}, dbEngineReject(m.Engine)
	}
	if err := b.putDbBootstrap(ctx, cell, bootstrap, []byte(sql), m.Engine); err != nil {
		return ops.Empty{}, err
	}
	if m.Engine == "postgres" {
		if _, err := b.run(ctx, cell, []string{"/usr/sbin/runuser", "-u", "postgres", "--", "/usr/bin/psql", "-v", "ON_ERROR_STOP=1", "-f", bootstrap}, execOpts{}); err != nil {
			return ops.Empty{}, err
		}
	} else {
		if _, err := b.run(ctx, cell, []string{"/usr/bin/mysql", "-e", "source " + bootstrap}, execOpts{}); err != nil {
			return ops.Empty{}, err
		}
	}
	last := b.databaseCount(in) <= 1
	if last {
		for _, u := range m.Units {
			if _, err := b.run(ctx, cell, []string{"/usr/bin/systemctl", "disable", "--now", u}, execOpts{}); err != nil {
				return ops.Empty{}, err
			}
		}
	}
	if m.DataDir != "" {
		if _, err := b.run(ctx, cell, []string{"/usr/bin/rm", "-rf", "--", m.DataDir}, execOpts{}); err != nil {
			return ops.Empty{}, err
		}
	}
	for _, p := range []string{bootstrap, dbBootstrapDir + "/" + a.Service + ".sql", dbSecretPath(a.Service)} {
		_, _ = b.exec(ctx, cell, []string{"/usr/bin/rm", "-f", "--", p}, execOpts{})
	}
	return ops.Empty{}, b.patchConfig(ctx, cell, map[string]string{svcKey(a.Service): ""})
}

// DatabaseRotatePassword sets a new password and returns it once without restarting the server.
func (b *Backend) DatabaseRotatePassword(ctx context.Context, a ops.ServiceRef) (ops.RotateResult, error) {
	_, m, err := b.database(ctx, a.Cell, a.Service)
	if err != nil {
		return ops.RotateResult{}, err
	}
	if err := dbEngineReject(m.Engine); err != nil {
		return ops.RotateResult{}, err
	}
	cell := a.Cell
	pw := dbRandToken(24)
	bootstrap := dbBootstrapDir + "/" + a.Service + "-rotate.sql"
	var sql string
	switch m.Engine {
	case "postgres":
		sql = fmt.Sprintf("ALTER USER %q WITH ENCRYPTED PASSWORD '%s';\n", m.Username, sqlLit(pw))
	case "mariadb", "mysql":
		sql = fmt.Sprintf("ALTER USER '%s'@'%%' IDENTIFIED BY '%s';\nFLUSH PRIVILEGES;\n", m.Username, sqlLit(pw))
	default:
		return ops.RotateResult{}, dbEngineReject(m.Engine)
	}
	if err := b.putDbBootstrap(ctx, cell, bootstrap, []byte(sql), m.Engine); err != nil {
		return ops.RotateResult{}, err
	}
	if m.Engine == "postgres" {
		if _, err := b.run(ctx, cell, []string{"/usr/sbin/runuser", "-u", "postgres", "--", "/usr/bin/psql", "-v", "ON_ERROR_STOP=1", "-f", bootstrap}, execOpts{}); err != nil {
			return ops.RotateResult{}, err
		}
	} else {
		if _, err := b.run(ctx, cell, []string{"/usr/bin/mysql", "-e", "source " + bootstrap}, execOpts{}); err != nil {
			return ops.RotateResult{}, err
		}
	}
	now := time.Now().UTC().Format(time.RFC3339)
	m.PasswordHash, m.RotatedAt = dbHashPW(pw), now
	if err := b.saveDbMeta(ctx, cell, a.Service, m); err != nil {
		return ops.RotateResult{}, err
	}
	if err := b.storeDbSecret(ctx, cell, a.Service, pw); err != nil {
		return ops.RotateResult{}, err
	}
	_, _ = b.exec(ctx, cell, []string{"/usr/bin/rm", "-f", "--", bootstrap}, execOpts{})
	return ops.RotateResult{Password: pw, RotatedAt: now}, nil
}

// putDbBootstrap writes a one-shot SQL script below /run/opennexus. /run is a
// tmpfs and the directory does not exist in a fresh cell (real Incus answers
// the file push with 404 then), so it is created first (0711: the postgres
// user must traverse it, nobody can list it). For PostgreSQL the script is
// handed to the postgres user, because psql runs as that user.
func (b *Backend) putDbBootstrap(ctx context.Context, cell, path string, sql []byte, engine string) error {
	if _, err := b.run(ctx, cell, []string{"/usr/bin/install", "-d", "-m", "0711", dbBootstrapDir}, execOpts{}); err != nil {
		return err
	}
	if err := b.putFile(ctx, cell, path, sql, "0600", 0, 0); err != nil {
		return err
	}
	if engine == "postgres" {
		_, err := b.run(ctx, cell, []string{"/usr/bin/chown", "postgres:postgres", path}, execOpts{})
		return err
	}
	return nil
}

// The admin tools (phpMyAdmin signon, Adminer) need the password, and nexusd keeps only its hash in the instance config. So the
// clear password stays root-only inside the cell, next to the database, and is copied into the session directory when a session
// starts (Host-E2E 2026-11-25: the credentialRef file `/etc/opennexus/env/<svc>.env` never existed for a database service).
const dbSecretDir = "/var/lib/opennexus/dbsecrets"

func dbSecretPath(service string) string { return dbSecretDir + "/" + service }

func (b *Backend) storeDbSecret(ctx context.Context, cell, service, pw string) error {
	if _, err := b.run(ctx, cell, []string{"/usr/bin/install", "-d", "-m", "0700", dbSecretDir}, execOpts{}); err != nil {
		return err
	}
	return b.putFile(ctx, cell, dbSecretPath(service), []byte(pw+"\n"), "0600", 0, 0)
}
