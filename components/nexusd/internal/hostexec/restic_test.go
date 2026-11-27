package hostexec

import (
	"errors"
	"testing"
)

func TestResticGrammar(t *testing.T) {
	base := []string{"-r", "sftp:e2e@10.77.0.5:/backups/repo", "--password-file", "/run/nexusd/restic-1/pw"}
	with := func(rest ...string) []string { return append(append([]string{}, base...), rest...) }
	good := [][]string{
		with("init"),
		with("backup", "--json", "--tag", "cell:c-01", "--exclude", "*.tmp", "--limit-upload", "512", "/var/lib/incus/storage-pools/default/containers-snapshots/c-01/snap-1/rootfs"),
		with("check", "--read-data-subset", "5%"),
		with("restore", "1a2b3c4d:/var/lib/x/rootfs", "--target", "/var/lib/nexusd/stage/1", "--include", "/www/index.php"),
		with("forget", "--keep-daily", "7", "--prune", "--dry-run"),
		with("snapshots", "--json"),
		with("ls", "--json", "1a2b3c4d", "/www"),
		with("stats", "--json", "--mode", "raw-data"),
		with("cat", "config"),
		with("list", "locks"),
		{"-o", "sftp.command=ssh -p 22 -i /run/nexusd/restic-1/id -o UserKnownHostsFile=/run/nexusd/restic-1/kh -o StrictHostKeyChecking=yes -l e2e 10.77.0.5 -s sftp", "-r", "sftp:e2e@10.77.0.5:/r", "--password-file", "/run/x/pw", "snapshots"},
	}
	for _, g := range good {
		if err := CheckRestic(g); err != nil {
			t.Errorf("%v: %v", g, err)
		}
	}
	bad := [][]string{
		nil,
		{"snapshots"}, // no repository, no password file
		{"-r", "/repo", "snapshots"},
		{"-r", "-x", "--password-file", "/p", "snapshots"},
		{"-r", "/repo/../etc", "--password-file", "/p", "snapshots"},
		{"-r", "/repo", "--password-file", "/p", "key", "passwd"},
		{"-r", "/repo", "--password-file", "/p", "dump", "x", "/etc/passwd"},
		with("backup", "--files-from", "/etc/passwd"),
		with("backup", "/etc", "/root"),
		with("backup", "--tag", "a b"),
		with("backup", "/x/../etc"),
		with("restore", "latest", "--target", "relative"),
		with("forget", "--keep-daily", "7; id"),
		with("forget", "--unsafe-allow-remove-all"),
		with("init", "--repository-file", "/x"),
		{"-o", "sftp.command=sh -c id", "-r", "/r", "--password-file", "/p", "snapshots"},
		{"-o", "sftp.command=ssh -o ProxyCommand=id x -s sftp;id", "-r", "/r", "--password-file", "/p", "snapshots"},
		{"-o", "rclone.program=/bin/sh", "-r", "/r", "--password-file", "/p", "snapshots"},
		{"--repository-file", "/x", "snapshots"},
	}
	for _, b := range bad {
		if err := CheckRestic(b); !errors.Is(err, ErrNotAllowed) {
			t.Errorf("%v must be refused, got %v", b, err)
		}
	}
	if err := checkEnv([]string{"AWS_ACCESS_KEY_ID=x", "RESTIC_REST_PASSWORD=y"}); err != nil {
		t.Error(err)
	}
	for _, e := range []string{"LD_PRELOAD=/x", "RESTIC_PASSWORD=x", "RCLONE_CONFIG=/x", "PATH=/tmp"} {
		if checkEnv([]string{e}) == nil {
			t.Errorf("env %s must be refused", e)
		}
	}
	if Check(SSHKeyscan, []string{"-p", "22", "-t", "ed25519,ecdsa,rsa", "-T", "10", "10.77.0.5"}) != nil {
		t.Error("keyscan")
	}
	if Check(SSHKeyscan, []string{"-p", "22", "-f", "/etc/shadow", "-T", "10", "h"}) == nil {
		t.Error("keyscan -f must be refused")
	}
}

func TestClassify(t *testing.T) {
	for in, want := range map[string]string{
		"Fatal: wrong password or no key found":                                                                                         ClassWrongPassphrase,
		"Fatal: create repository at x failed: config file already exists":                                                              ClassExists,
		"Fatal: unable to open config file: Stat: stat /x: no such file or directory\nIs there a repository at the following location?": ClassNotFound,
		"dial tcp: connection refused":                                                                                                  ClassUnreachable,
		"Permission denied (publickey)":                                                                                                 ClassDenied,
	} {
		if got := classify(in); got != want {
			t.Errorf("%q: %s want %s", in, got, want)
		}
	}
}

func TestOnlyMetadataErrors(t *testing.T) {
	good := `{"message_type":"error","error":{"message":"chmod /var/lib/x/tree/var/log/journal: operation not permitted"},"during":"restore","item":"/var/log/journal"}
{"message_type":"error","error":{"message":"chmod /var/lib/x/tree/usr/bin/su: operation not permitted"},"during":"restore","item":"/usr/bin/su"}
{"message_type":"exit_error","code":1,"message":"Fatal: There were 2 errors"}
`
	if !onlyMetadataErrors(good) {
		t.Error("real restic output of the failing restore must count as metadata only")
	}
	for _, bad := range []string{
		"",
		`{"message_type":"error","error":{"message":"open /x/y: no space left on device"},"during":"restore","item":"/y"}` + "\n",
		good + `{"message_type":"error","error":{"message":"write /x/y: input/output error"},"during":"restore","item":"/y"}` + "\n",
		"Fatal: unable to open repository\n",
	} {
		if onlyMetadataErrors(bad) {
			t.Errorf("must not count as metadata only: %q", bad)
		}
	}
}
