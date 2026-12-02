package incus

import (
	"context"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// ADR-0024, regression tests of the default "databases are reachable locally only".

func cellConf(m *mockIncus, cell string) string {
	return string(m.files[cell+"\x00"+mariadbAccessFile])
}

// Layer 1: a fresh database listens on the loopback address only - written explicitly, not left to the distribution default.
func TestDatabaseListensOnLoopbackOnlyByDefault(t *testing.T) {
	m, b, ctx := testBackend(t)
	cell := createRunningCell(t, b, ctx)
	m.exec = dbExecMock()
	if _, err := b.DatabaseCreate(ctx, ops.DatabaseCreateArgs{Cell: cell, Service: svcDB, Engine: "mariadb", Version: "11", Database: "app"}); err != nil {
		t.Fatal(err)
	}
	conf := cellConf(m, cell)
	if !strings.Contains(conf, "bind-address = 127.0.0.1") || strings.Contains(conf, "0.0.0.0") || strings.Contains(conf, "require_secure_transport") {
		t.Errorf("mariadb must bind the loopback address by default:\n%s", conf)
	}
	// the drop-in is written before the first start, so the engine never ran on another address
	if !m.saw("systemctl restart mariadb.service") {
		t.Errorf("exec: %v", m.execLog())
	}
}

func TestPostgresListensOnLocalhostOnlyByDefault(t *testing.T) {
	m, b, ctx := testBackend(t)
	cell := createRunningCell(t, b, ctx)
	m.exec = dbExecMock()
	if _, err := b.DatabaseCreate(ctx, ops.DatabaseCreateArgs{Cell: cell, Service: svcDB, Engine: "postgres", Version: "17", Database: "app"}); err != nil {
		t.Fatal(err)
	}
	if !m.saw("listen_addresses = 'localhost'") || m.saw("listen_addresses = '*'") {
		t.Errorf("exec: %v", m.execLog())
	}
}

func TestDatabaseAccessSetMariaDB(t *testing.T) {
	m, b, ctx := testBackend(t)
	cell := createRunningCell(t, b, ctx)
	m.exec = dbExecMock()
	if _, err := b.DatabaseCreate(ctx, ops.DatabaseCreateArgs{Cell: cell, Service: svcDB, Engine: "mariadb", Version: "11", Database: "app"}); err != nil {
		t.Fatal(err)
	}
	res, err := b.DatabaseAccessSet(ctx, ops.DatabaseAccessSetArgs{Cell: cell, Service: svcDB, External: true})
	if err != nil || !res.External || !res.TLS || res.Port != 3306 {
		t.Fatalf("%+v %v", res, err)
	}
	conf := cellConf(m, cell)
	if !strings.Contains(conf, "bind-address = 0.0.0.0") || !strings.Contains(conf, "require_secure_transport = ON") {
		t.Errorf("external access needs TLS:\n%s", conf)
	}
	if !m.saw("openssl req -x509") {
		t.Errorf("no certificate: %v", m.execLog())
	}
	if _, err := b.DatabaseAccessSet(ctx, ops.DatabaseAccessSetArgs{Cell: cell, Service: svcDB, External: false}); err != nil {
		t.Fatal(err)
	}
	if conf := cellConf(m, cell); !strings.Contains(conf, "bind-address = 127.0.0.1") || strings.Contains(conf, "0.0.0.0") {
		t.Errorf("closing must restore the loopback bind:\n%s", conf)
	}
	if _, err := b.DatabaseAccessSet(ctx, ops.DatabaseAccessSetArgs{Cell: cell, Service: "s-nope0000000000000000000001", External: true}); err == nil {
		t.Error("an unknown database must be refused")
	}
}

func TestPgHbaBlockIsTLSOnlyAndIdempotent(t *testing.T) {
	base := "local all postgres peer\nhost all all 127.0.0.1/32 scram-sha-256\n"
	on := base + pgHbaBlock("app", "app")
	if !strings.Contains(on, "hostssl app app 0.0.0.0/0 scram-sha-256") || strings.Contains(strings.ReplaceAll(on, "hostssl", ""), "host app") {
		t.Errorf("only hostssl may admit non-loopback clients:\n%s", on)
	}
	if got := stripPgHbaBlock(on); got != base {
		t.Errorf("strip must restore the original:\n%q", got)
	}
	if got := stripPgHbaBlock(base); got != base {
		t.Errorf("strip without block must not change anything:\n%q", got)
	}
}

// Layer 2: no rule of the cell table ever admits another cell (or the outside) to a database port. Project cells reach
// nobody inside the bridge; only the platform cells (edge, SSH gateway) and flows marked by node.ports.set get in.
func TestCellFirewallNeverOpensDatabasePorts(t *testing.T) {
	_, b := newMock(t)
	createCell(t, b, cellA)
	createCell(t, b, "c-01h00000000000000000000002")
	rs := string(nftFake(b).Stdin[len(nftFake(b).Stdin)-1])
	for _, port := range []string{"3306", "5432", "33060"} {
		if strings.Contains(rs, port) {
			t.Errorf("the cell table must not mention database port %s:\n%s", port, rs)
		}
	}
	drop := strings.Index(rs, `oifname "`+b.Network+`" ct state new drop`)
	if drop < 0 {
		t.Fatalf("new connections into the bridge must be dropped:\n%s", rs)
	}
	for _, line := range strings.Split(rs, "\n") {
		// every accept that matches a destination inside the bridge comes from a platform address and stands before the drop
		if strings.Contains(line, "daddr "+b.Subnet.Masked().String()) && !strings.Contains(line, "saddr "+b.platformIP("edge")) && !strings.Contains(line, "saddr "+b.platformIP("ssh")) {
			t.Errorf("unexpected rule into the cell network: %s", line)
		}
	}
	// the generic per-cell egress never covers the cell network (10.0.0.0/8 is a private range)
	if !strings.Contains(rs, "ip daddr != { "+privateRanges+" } tcp dport { 80, 443 } accept") {
		t.Errorf("default egress must exclude the private ranges:\n%s", rs)
	}
}

// Layer 3: node.ports.set refuses a database forward without allowlist, without cell, to a platform cell, to a host port of
// another forward, and leads a valid one to the project cell only.
func TestNodePortsSetDatabaseForward(t *testing.T) {
	_, b := newMock(t)
	f := freshFake(b)
	ctx := context.Background()
	createCell(t, b, cellA)
	in, err := b.instance(ctx, cellA)
	if err != nil {
		t.Fatal(err)
	}
	ok := ops.PortForward{Role: "db", Proto: "tcp", HostPort: 33001, CellPort: 3306, Cell: cellA, From: []string{"203.0.113.7/32"}}
	if _, err := b.NodePortsSet(ctx, ops.NodePortsSetArgs{Forwards: []ops.PortForward{ok}}); err != nil {
		t.Fatal(err)
	}
	if rs := string(f.Stdin[len(f.Stdin)-1]); !strings.Contains(rs, "ip saddr { 203.0.113.7/32 } tcp dport 33001 ct mark set 0x6f6e dnat ip to "+in.Config[keyIP]+":3306") {
		t.Errorf("rule:\n%s", rs)
	}
	for name, bad := range map[string]ops.PortForward{
		"no allowlist":   {Role: "db", Proto: "tcp", HostPort: 33002, CellPort: 3306, Cell: cellA},
		"no cell":        {Role: "db", Proto: "tcp", HostPort: 33002, CellPort: 3306, From: []string{"203.0.113.7/32"}},
		"wrong port":     {Role: "db", Proto: "tcp", HostPort: 33002, CellPort: 22, Cell: cellA, From: []string{"203.0.113.7/32"}},
		"edge port":      {Role: "db", Proto: "tcp", HostPort: 443, CellPort: 3306, Cell: cellA, From: []string{"203.0.113.7/32"}},
		"privileged":     {Role: "db", Proto: "tcp", HostPort: 22, CellPort: 3306, Cell: cellA, From: []string{"203.0.113.7/32"}},
		"udp":            {Role: "db", Proto: "udp", HostPort: 33002, CellPort: 3306, Cell: cellA, From: []string{"203.0.113.7/32"}},
		"cell on edge":   {Role: "edge", Proto: "tcp", HostPort: 80, CellPort: 80, Cell: cellA},
		"unknown cell":   {Role: "db", Proto: "tcp", HostPort: 33002, CellPort: 3306, Cell: "c-01h0000000000000000000000z", From: []string{"203.0.113.7/32"}},
		"ipv6 allowlist": {Role: "db", Proto: "tcp", HostPort: 33002, CellPort: 3306, Cell: cellA, From: []string{"2001:db8::/32"}},
	} {
		if _, err := b.NodePortsSet(ctx, ops.NodePortsSetArgs{Forwards: []ops.PortForward{bad}}); err == nil {
			t.Errorf("%s must be refused", name)
		}
	}
	// a restored list whose cell is gone opens nothing for that forward (and does not fail the other ports)
	if err := b.RestorePorts(ctx); err != nil {
		t.Fatal(err)
	}
}

// ST-15: the SSH gateway reaches the cell network on TCP 22 only; the edge keeps every port (it proxies to any service port).
func TestSSHGatewayReachesCellsOnPort22Only(t *testing.T) {
	_, b := newMock(t)
	createCell(t, b, cellA)
	rs := string(nftFake(b).Stdin[len(nftFake(b).Stdin)-1])
	sub := b.Subnet.Masked().String()
	if !strings.Contains(rs, "ip saddr "+b.platformIP("ssh")+" ip daddr "+sub+" tcp dport 22 accept") {
		t.Errorf("p-ssh must be admitted on tcp 22:\n%s", rs)
	}
	if !strings.Contains(rs, "ip saddr "+b.platformIP("edge")+" ip daddr "+sub+" accept") {
		t.Errorf("p-edge must keep reaching every port:\n%s", rs)
	}
	for _, line := range strings.Split(rs, "\n") {
		if strings.Contains(line, "saddr "+b.platformIP("ssh")) && strings.Contains(line, "daddr "+sub) && !strings.Contains(line, "tcp dport 22 accept") {
			t.Errorf("p-ssh rule without the port limit: %s", line)
		}
	}
}

// Real host (KIWI): a database user left over from an earlier install with the same name kept its old password, because the
// bootstrap only ran CREATE USER IF NOT EXISTS; the app then got "Access denied (1045)". The password is set in every case.
func TestMariaDBCreateResetsThePasswordOfAnExistingUser(t *testing.T) {
	m, b, ctx := testBackend(t)
	cell := createRunningCell(t, b, ctx)
	m.exec = dbExecMock()
	if _, err := b.DatabaseCreate(ctx, ops.DatabaseCreateArgs{Cell: cell, Service: svcDB, Engine: "mariadb", Version: "11", Database: "app"}); err != nil {
		t.Fatal(err)
	}
	sql := string(m.files[cell+"\x00"+dbBootstrapDir+"/"+svcDB+".sql"])
	if sql == "" {
		for k, v := range m.files {
			if strings.HasPrefix(k, cell+"\x00"+dbBootstrapDir) {
				sql = string(v)
			}
		}
	}
	c, a := strings.Index(sql, "CREATE USER IF NOT EXISTS"), strings.Index(sql, "ALTER USER")
	if c < 0 || a < c || !strings.Contains(sql[a:], "IDENTIFIED BY") {
		t.Fatalf("bootstrap must set the password of an existing user:\n%s", sql)
	}
}
