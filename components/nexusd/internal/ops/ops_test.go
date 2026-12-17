package ops

import (
	"strings"
	"testing"
	"time"
)

const (
	testCell = "c-01h00000000000000000000001"
	testSvc  = "s-01h00000000000000000000001"
)

func TestValidName(t *testing.T) {
	// N14: cells are c-<ulid>, services s-<ulid>; display names never address anything.
	ok := map[string]bool{
		testCell:                        true,
		"c-" + strings.Repeat("0", 26):  true,
		"c-01h0000000000000000000000":   false, // 25 chars
		"c-01h000000000000000000000001": false, // 27 chars
		"c-01H00000000000000000000001":  false, // upper case
		"c-01i00000000000000000000001":  false, // i is not Crockford base32
		"c-01l00000000000000000000001":  false,
		"c-01o00000000000000000000001":  false,
		"c-01u00000000000000000000001":  false,
		"p-shop":                        false, // old display-name style
		"shop":                          false,
		testSvc:                         false, // a service id is not a cell id
		"":                              false,
		"c-":                            false,
		" " + testCell:                  false,
		testCell + "\n":                 false,
	}
	for s, want := range ok {
		if (ValidName(s) == nil) != want {
			t.Errorf("cell %q: want ok=%v", s, want)
		}
	}
	for s, want := range map[string]bool{testSvc: true, testCell: false, "web": false, "s-" + strings.Repeat("z", 26): true} {
		if (ValidService(s) == nil) != want {
			t.Errorf("service %q: want ok=%v", s, want)
		}
	}
}

func TestLabel(t *testing.T) {
	for s, want := range map[string]bool{"": true, "Mein Shop (live)": false, "Mein Shop": true, "a_b-c.d 1": true,
		strings.Repeat("x", 64): true, strings.Repeat("x", 65): false, "a;b": false, "a\nb": false, "ä": false} {
		if (ValidLabel(s) == nil) != want {
			t.Errorf("%q: want ok=%v", s, want)
		}
	}
}

func TestNewULIDMatchesNamePatterns(t *testing.T) {
	now := time.Now()
	a, b := NewCellName(now), NewServiceName(now)
	if ValidName(a) != nil || ValidService(b) != nil {
		t.Fatalf("%s %s", a, b)
	}
	u1 := NewULID(time.UnixMilli(1000), nil)
	u2 := NewULID(time.UnixMilli(2000), nil)
	if len(u1) != 26 || u1 >= u2 || u1[0] > '7' {
		t.Fatalf("ULIDs must sort by time: %s %s", u1, u2)
	}
}

func TestDeploySource(t *testing.T) {
	cases := []struct {
		git, ref string
		ok       bool
	}{
		{"https://github.com/x/y.git", "main", true},
		{"ssh://git@host/x.git", "v1.0", true},
		{"file:///etc", "main", false},
		{"ext::sh -c id", "main", false},
		{"/srv/x", "main", false},
		{"-u", "main", false},
		{"https:///x", "main", false},
		{"https://h/x.git", "-x", false},
		{"https://h/x.git", "a..b", false},
		{"https://h/x.git", "a b", false},
		{"https://h/x.git", "a\x01", false},
		{"https://h/x.git;id", "main", false},
		{"https://h/x.git", "$(id)", false},
		{"https://h/x.git", "a`b", false},
	}
	for _, c := range cases {
		a := DeployArgs{Cell: testCell, Service: testSvc, Kind: "website", Runtime: "static", Source: &Source{Git: c.git, Ref: c.ref}}
		if (a.Validate() == nil) != c.ok {
			t.Errorf("%q %q: want ok=%v", c.git, c.ref, c.ok)
		}
	}
}

func TestEnvForms(t *testing.T) {
	dec := func(raw string) (any, *Error) { return Specs["workload.restart"].Decode([]byte(raw)) }
	base := `{"cell":"` + testCell + `","service":"` + testSvc + `","env":`
	if _, e := dec(base + `{"A":"1"}}`); e != nil {
		t.Fatal(e)
	}
	if _, e := dec(base + `{"web":{"A":"1"}}}`); e != nil {
		t.Fatal(e)
	}
	if _, e := dec(base + `{"A":"1","web":{"B":"2"}}}`); e == nil {
		t.Fatal("mixed env forms must be rejected")
	}
	if _, e := dec(base + `{"bad key":"1"}}`); e == nil {
		t.Fatal("invalid env key")
	}
	// nested env is only for compose apps in workload.deploy
	d := `{"cell":"` + testCell + `","service":"` + testSvc + `","kind":"website","runtime":"static","env":{"web":{"A":"1"}}}`
	if _, e := Specs["workload.deploy"].Decode([]byte(d)); e == nil {
		t.Fatal("nested env on a website")
	}
	d = `{"cell":"` + testCell + `","service":"` + testSvc + `","kind":"app","runtime":"compose","source":{"git":"https://h/x.git","ref":"main"},"port":80,"env":{"web":{"A":"1"}}}`
	if _, e := Specs["workload.deploy"].Decode([]byte(d)); e != nil {
		t.Fatal(e)
	}
}

func TestEveryOpHasASpec(t *testing.T) {
	want := []string{"host.info", "host.health", "node.baseline", "node.activate", "cell.create", "cell.clone", "cell.update_limits", "cell.delete",
		"cell.undelete", "cell.purge", "cell.purge_now", "cell.start", "cell.stop", "cell.list", "cell.egress.set", "cell.quarantine", "cell.compare",
		"cell.release", "route.set", "route.delete", "route.list", "snapshot.create", "snapshot.list", "snapshot.diff", "snapshot.restore",
		"snapshot.delete", "cell.export", "cell.import", "cell.import.prepare", "build.run", "compose.check", "workload.deploy", "workload.logs", "workload.start",
		"workload.stop", "workload.restart", "workload.status", "workload.delete", "database.create", "database.delete",
		"database.rotate_password", "node.info", "metrics.sample", "node.isolate", "node.release", "node.decommission", "host.keys.rotate", "system.update.apply",
		// hosting stack (contract: platform cells, ingress, files)
		"platform.cell.ensure", "platform.cell.status", "ingress.tunnel.set", "ingress.tunnel.status", "files.list", "files.stat",
		"files.read", "files.write", "files.mkdir", "files.delete", "files.move", "files.copy", "files.chmod", "files.extract", "files.compress",
		// ADR-0018
		"store.script.run", "store.script.start", "store.script.status", "store.script.cancel"}
	want = append(want, "cron.set", "cron.run")
	want = append(want, "dbadmin.start", "dbadmin.stop") // database administration in the browser
	want = append(want, "waf.config.set", "ips.config.set", "ips.decisions.list", "ips.ban", "ips.unban", "malware.scan.start", "malware.scan.status",
		"malware.scan.report", "malware.scan.cancel", "malware.signatures.update", "malware.quarantine.move", "malware.quarantine.restore",
		"malware.quarantine.delete") // security operations (ADR-0016)
	want = append(want, "wp.inventory", "wp.update", "wp.maintenance", "wp.hardening", "wp.admin.reset_password", "wp.search_replace")       // WordPress toolkit (WP-CLI)
	want = append(want, "edge.pages.set")                                                                                                    // default pages of the edge
	want = append(want, "edge.route.set", "edge.cert.status", "edge.cert.renew", "edge.cert.delete", "edge.acme.set", "edge.acme.dns01.set") // certificates and ACME of the edge
	want = append(want, "php.config.set")                                                                                                    // PHP settings and graceful FPM reload
	want = append(want, "runtime.install")                                                                                                   // PHP or Node.js runtime into the cell
	want = append(want, "backup.restic.init", "backup.restic.backup", "backup.restic.check", "backup.restic.restore", "backup.restic.forget",
		"backup.restic.status", "backup.restic.snapshots", "backup.restic.ls", "backup.restic.verify", "backup.target.test") // restic
	want = append(want, "image.resolve", "image.approvals.list")                                                                                                                                // registry metadata and the read-only list of approved images (BC-04)
	want = append(want, "stack.key.create", "stack.key.rotate", "stack.key.delete", "stack.approvals.list", "stack.inspect", "git.key.create", "git.key.rotate", "git.key.delete", "git.check") // deploy keys and the read-only list of approved stacks (ADR-0030)
	// for container services (ADR-0028)
	want = append(want, "ssh.user.set", "ssh.user.delete", "ssh.gateway.set")
	want = append(want, "node.admit", "node.revoke", "node.admitted.list", "node.join.expect")                      // ADR-0029 admission of workers
	want = append(want, "node.ports.set", "inventory.collect", "wp.clone")                                          // Q21
	want = append(want, "port.set", "port.delete", "port.list")                                                     // public ports of services
	want = append(want, "database.access.set")                                                                      // ADR-0024
	want = append(want, "ai.runtime.set", "ai.runtime.status", "ai.model.pull", "ai.model.delete", "ai.model.list") // local AI in p-ai (ADR-0026)
	want = append(want, "mail.webmail.set", "mail.webmail.login.set")                                               // webmail, calendar and contacts in the mail cell (ADR-0020)
	want = append(want, "mail.domain.set", "mail.domain.delete", "mail.mailbox.set", "mail.mailbox.delete", "mail.purge", "mail.purge_now", "mail.alias.set", "mail.alias.delete", "mail.dkim.rotate",
		"mail.queue.status", "mail.queue.list", "mail.queue.action", "mail.quarantine.list", "mail.quarantine.release", "mail.quarantine.delete", "mail.spam.stats",
		"mail.selftest", "mail.cert.sync", "mail.replication.set") // Postfix, Dovecot, Rspamd in p-mail
	want = append(want, "terminal.open", "files.download.prepare", "files.upload.prepare")                                                // byte streams (tickets)
	want = append(want, "workload.upload.prepare", "workload.upload.inspect")                                                             // uploaded Node.js apps
	want = append(want, "dns.zone.set", "dns.zone.delete", "dns.zone.status", "dns.record.set", "dns.record.delete", "dns.secondary.set") // PowerDNS in p-dns
	for _, n := range want {
		if _, ok := Specs[n]; !ok {
			t.Errorf("op %s has no spec", n)
		}
	}
	if len(Specs) != len(want) {
		t.Errorf("%d specs, %d ops in the contract", len(Specs), len(want))
	}
	// second signature and rate limit follow the contract list
	approval := map[string]bool{"cell.purge": true, "snapshot.delete": true, "node.decommission": true, "host.keys.rotate": true, "node.admit": true, "backup.restic.forget": true, "mail.purge": true, "cell.purge_now": true, "mail.purge_now": true}
	for n, s := range Specs {
		if (s.Target != nil) != approval[n] {
			t.Errorf("%s: approval mismatch", n)
		}
	}
}
