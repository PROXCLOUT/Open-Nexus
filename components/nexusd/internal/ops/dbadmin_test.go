package ops

import (
	"strings"
	"testing"
)

func validDbAdmin() DbAdminStartArgs {
	return DbAdminStartArgs{Cell: testCell, Service: testSvc, Tool: "adminer", SessionToken: strings.Repeat("t", 43), TTLSeconds: 3600, IdleSeconds: 900, CredentialRef: "cell-secret:" + testSvc + "/DB_PASSWORD"}
}

func TestDbAdminStartValidation(t *testing.T) {
	if err := validDbAdmin().Validate(); err != nil {
		t.Fatal(err)
	}
	bad := map[string]func(*DbAdminStartArgs){
		"tool":           func(a *DbAdminStartArgs) { a.Tool = "pgadmin" },
		"short token":    func(a *DbAdminStartArgs) { a.SessionToken = strings.Repeat("t", 31) },
		"token chars":    func(a *DbAdminStartArgs) { a.SessionToken = strings.Repeat("t", 40) + "/../" },
		"ttl too long":   func(a *DbAdminStartArgs) { a.TTLSeconds = MaxDbAdminTTLSeconds + 1 },
		"ttl zero":       func(a *DbAdminStartArgs) { a.TTLSeconds = 0 },
		"idle above ttl": func(a *DbAdminStartArgs) { a.IdleSeconds = a.TTLSeconds + 1 },
		"password ref":   func(a *DbAdminStartArgs) { a.CredentialRef = "hunter2" },
		"cell":           func(a *DbAdminStartArgs) { a.Cell = "shop" },
	}
	for name, mutate := range bad {
		a := validDbAdmin()
		mutate(&a)
		if a.Validate() == nil {
			t.Errorf("%s: accepted", name)
		}
	}
	a := validDbAdmin()
	a.TTLSeconds, a.IdleSeconds = MaxDbAdminTTLSeconds, 60
	if err := a.Validate(); err != nil {
		t.Fatalf("maximum ttl: %v", err)
	}
}

func TestDbAdminRejectsAPasswordField(t *testing.T) {
	_, e := Specs["dbadmin.start"].Decode([]byte(`{"cell":"` + testCell + `","service":"` + testSvc + `","tool":"adminer","sessionToken":"` + strings.Repeat("t", 43) + `","ttlSeconds":3600,"idleSeconds":900,"readOnly":false,"credentialRef":"cell-secret:` + testSvc + `/x","password":"secret"}`))
	if e == nil || e.Code != CodeOpInvalid {
		t.Fatalf("unknown field password must be op.invalid, got %v", e)
	}
}
