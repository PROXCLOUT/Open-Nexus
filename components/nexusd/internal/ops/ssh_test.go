package ops

import (
	"strings"
	"testing"
)

const testEd25519Key = "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkDzLZ0RJ3mj06D9iP6WkrHv5l0BAwEYQg8noAa"

func validSSHUserSet() SSHUserSetArgs {
	login := "deploy@myshop"
	return SSHUserSetArgs{
		Cell: testCell, Service: nil, Login: login, Username: "deploy",
		PublicKeys: []string{testEd25519Key}, PasswordHash: nil, Shell: false, Enabled: true,
	}
}

func TestSSHUserSetValidate(t *testing.T) {
	a := validSSHUserSet()
	if err := a.Validate(); err != nil {
		t.Fatal(err)
	}
	a.Login = "bad"
	if err := a.Validate(); err == nil {
		t.Fatal("expected invalid login")
	}
}

func TestSSHUserSetKeyRules(t *testing.T) {
	a := validSSHUserSet()
	a.PublicKeys = []string{"command=foo ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIGZvbw=="}
	if oe, ok := a.Validate().(*Error); !ok || oe.Code != CodeSshKeyInvalid {
		t.Fatalf("options key: %v", a.Validate())
	}
	a = validSSHUserSet()
	a.PublicKeys = []string{"from=1.2.3.4 ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIGZvbw=="}
	if oe, ok := a.Validate().(*Error); !ok || oe.Code != CodeSshKeyInvalid {
		t.Fatalf("from= key: %v", a.Validate())
	}
}

func TestSSHUserSetUsernameLogin(t *testing.T) {
	a := validSSHUserSet()
	a.Username = "other"
	if err := a.Validate(); err == nil {
		t.Fatal("username must match login prefix")
	}
}

func TestSSHUserSetRequiresAuth(t *testing.T) {
	a := validSSHUserSet()
	a.PublicKeys = nil
	a.PasswordHash = nil
	if err := a.Validate(); err == nil {
		t.Fatal("need key or password hash when enabled")
	}
	a.Enabled = false
	if err := a.Validate(); err != nil {
		t.Fatal("disabled user may have no keys")
	}
}

func TestSSHGatewaySetValidate(t *testing.T) {
	base := func() SSHGatewaySetArgs {
		return SSHGatewaySetArgs{Enabled: true, Port: 2222, AllowedKeyTypes: []string{"ed25519", "ecdsa", "rsa"}, RsaMinBits: 3072, Ftps: SSHFtps{Enabled: false}}
	}
	if err := base().Validate(); err != nil {
		t.Fatal(err)
	}
	g := base()
	g.Port = 0
	if err := g.Validate(); err == nil {
		t.Fatal("port range")
	}
	g = base()
	g.AllowedKeyTypes = nil
	if err := g.Validate(); err == nil {
		t.Fatal("need allowedKeyTypes")
	}
	g = base()
	g.RsaMinBits = 2048
	if err := g.Validate(); err == nil {
		t.Fatal("rsaMinBits")
	}
	g = base()
	g.Ftps.Enabled = true
	g.Ftps.Port = 990
	if err := g.Validate(); err != nil {
		t.Fatal(err)
	}
}

func TestSSHUserDeleteValidate(t *testing.T) {
	if err := (SSHUserDeleteArgs{Cell: testCell, Login: "deploy@myshop"}).Validate(); err != nil {
		t.Fatal(err)
	}
	if (SSHUserDeleteArgs{Cell: testCell, Login: "bad"}).Validate() == nil {
		t.Fatal("login")
	}
}

func TestSSHHostKeyFingerprintMatchesPub(t *testing.T) {
	_, pub, fp, err := EnsureEd25519HostKey("")
	if err != nil || pub == "" || fp == "" {
		t.Fatalf("%v", err)
	}
	fp2, err := SSHKeyFingerprint(pub)
	if err != nil || fp2 != fp {
		t.Fatalf("fp %q vs %q", fp, fp2)
	}
	_, pub2, fp3, err := EnsureEd25519HostKey(pub)
	if err != nil || pub2 != pub || fp3 != fp {
		t.Fatalf("reuse pub: %q %q", pub2, fp3)
	}
}

func TestSSHGatewayUserMatchLoginLocal(t *testing.T) {
	a := validSSHUserSet()
	m := SSHGatewayUserMatch(a, "10.77.0.10", "/srv/project/www")
	if !strings.Contains(m, "Match User deploy_at_myshop") || !strings.Contains(m, "ForceCommand "+SSHForwardScript+" sftp 10.77.0.10 /srv/project/www") {
		t.Fatalf("%q", m)
	}
	if strings.Contains(m, "Chroot") {
		t.Fatalf("the gateway has no chroot: %q", m)
	}
	a.Shell = true
	m = SSHGatewayUserMatch(a, "10.77.0.10", "/srv/project")
	if !strings.Contains(m, SSHForwardScript+" shell 10.77.0.10 /srv/project") {
		t.Fatalf("shell match: %q", m)
	}
	a.PublicKeys, a.PasswordHash = nil, nil
	m = SSHGatewayUserMatch(a, "10.77.0.10", "/srv/project")
	if !strings.Contains(m, "PasswordAuthentication no") || !strings.Contains(m, "PubkeyAuthentication no") {
		t.Fatalf("no credentials, no way in: %q", m)
	}
}

func TestSSHAccountFiles(t *testing.T) {
	h := "$6$salt$abcdefghijklmnop"
	accts := []SSHGatewayAccount{
		{SSHUserSetArgs: SSHUserSetArgs{Login: "a@x", PasswordHash: &h}, Local: "a_at_x", UID: 20001},
		{SSHUserSetArgs: SSHUserSetArgs{Login: "b@x"}, Local: "b_at_x", UID: 20002},
	}
	if got := SSHAccountPasswd(accts); got != "a_at_x:x:20001:20000:opennexus login:/:/usr/bin/dash\nb_at_x:x:20002:20000:opennexus login:/:/usr/bin/dash\n" {
		t.Fatalf("passwd %q", got)
	}
	if got := SSHAccountShadow(accts); !strings.HasPrefix(got, "a_at_x:"+h+":") || !strings.Contains(got, "\nb_at_x:*:") {
		t.Fatalf("shadow %q", got)
	}
}

func TestSSHPasswordHashCannotBreakOutOfTheShadowLine(t *testing.T) {
	for _, bad := range []string{"$6$salt$abcdefghijklmnop:0:0", "$6$salt$abcdef\nroot:x", "$6$salt$abc def ghijklmn"} {
		a := validSSHUserSet()
		a.PasswordHash = &bad
		if a.Validate() == nil {
			t.Errorf("hash %q must be refused", bad)
		}
	}
}

func TestSSHFingerprint(t *testing.T) {
	fp, err := SSHKeyFingerprint(testEd25519Key)
	if err != nil {
		t.Fatal(err)
	}
	if !strings.HasPrefix(fp, "SHA256:") {
		t.Fatalf("fingerprint %q", fp)
	}
	_, err = SSHKeyFingerprint("ssh-rsa AAAAB3NzaC1yc2EAAAADAQABAAABgQC7vbqajDhA")
	if oe, ok := err.(*Error); !ok || oe.Code != CodeSshKeyInvalid {
		t.Fatalf("short rsa: %v", err)
	}
}

func TestSSHDecodeRejectsUnknownField(t *testing.T) {
	_, e := Specs["ssh.user.set"].Decode([]byte(`{"cell":"` + testCell + `","login":"deploy@x","username":"deploy","publicKeys":[],"shell":false,"enabled":true,"secret":"x"}`))
	if e == nil || e.Code != CodeOpInvalid {
		t.Fatalf("unknown field: %v", e)
	}
}
