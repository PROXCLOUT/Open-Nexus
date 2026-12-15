package incus

import (
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/compose"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

func parseStackT(t *testing.T, src string) *compose.Stack {
	t.Helper()
	res, err := compose.Parse(src)
	if err != nil {
		t.Fatal(err)
	}
	if err := res.Err(); err != nil {
		t.Fatal(err)
	}
	return res.Stack
}

func TestStackEnvPrecedenceAndInterpolation(t *testing.T) {
	st := parseStackT(t, tCompose)
	app := st.Service("app")
	env, _, err := stackEnv(app, map[string]string{"DB_PASSWORD": "pw", "EXTRA": "x"})
	if err != nil {
		t.Fatal(err)
	}
	if env["DATABASE_URL"] != "postgres://app:pw@db:5432/app" || env["EXTRA"] != "x" {
		t.Errorf("env: %v", env)
	}
	// the server's own environment is never read
	t.Setenv("DB_PASSWORD", "from-the-host")
	env, _, _ = stackEnv(app, nil)
	if strings.Contains(env["DATABASE_URL"], "from-the-host") {
		t.Errorf("host environment leaked: %v", env)
	}
	// the file's environment wins over the variable set of the same name
	db := st.Service("db")
	env, _, _ = stackEnv(db, map[string]string{"POSTGRES_PASSWORD": "set-value", "DB_PASSWORD": "file-value"})
	if env["POSTGRES_PASSWORD"] != "file-value" {
		t.Errorf("precedence: %v", env)
	}
}

func TestStackUserAlwaysHasAnExplicitGroup(t *testing.T) {
	gid := 33
	if u, g := stackUser(nil, "999"); u != nil || g != nil {
		t.Error("no user: the image decides")
	}
	u, g := stackUser(&compose.User{UID: 1000}, "")
	if *u != 1000 || *g != 1000 {
		t.Errorf("uid only: %d:%d (a missing group would run with gid 0)", *u, *g)
	}
	u, g = stackUser(&compose.User{UID: 1000, GID: &gid}, "")
	if *u != 1000 || *g != 33 {
		t.Errorf("uid:gid: %d:%d", *u, *g)
	}
	u, g = stackUser(&compose.User{UID: 999}, "999:70")
	if *u != 999 || *g != 70 {
		t.Errorf("the image's own group for the same uid: %d:%d", *u, *g)
	}
}

func TestStackOrderPutsDependenciesFirst(t *testing.T) {
	st := parseStackT(t, tCompose)
	order := stackOrder(st)
	pos := map[string]int{}
	for i, n := range order {
		pos[n] = i
	}
	if len(order) != 3 || pos["app"] < pos["db"] || pos["app"] < pos["redis"] {
		t.Errorf("order %v", order)
	}
}

func TestStackMountsReadOnlyAndSizes(t *testing.T) {
	st := parseStackT(t, strings.Replace(tCompose, "pgdata:/var/lib/postgresql/data", "pgdata:/var/lib/postgresql/data:ro", 1))
	att, vols, err := stackMounts(st.Service("db"), map[string]int{"pgdata": 3})
	if err != nil || len(att) != 1 || !att[0].ReadOnly || vols[0].SizeGB != 3 {
		t.Fatalf("%+v %+v %v", att, vols, err)
	}
	if _, _, err := stackMounts(st.Service("db"), map[string]int{}); err == nil {
		t.Error("a volume without a size must be refused")
	}
}

func TestStackHealthPrefersTheOperatorsCheck(t *testing.T) {
	st := parseStackT(t, tCompose)
	db := st.Service("db")
	ext, hc := stackHealthOf(db, ops.StackServiceSpec{})
	if ext != nil || hc == nil || hc.Test[0] != "CMD" && hc.Test[0] != "pg_isready" {
		t.Errorf("exec check of the file: %+v %+v", ext, hc)
	}
	ext, hc = stackHealthOf(db, ops.StackServiceSpec{Health: &ops.StackHealth{TCP: 5432}})
	if ext == nil || ext.TCP != 5432 || hc != nil {
		t.Errorf("the operator's check wins: %+v %+v", ext, hc)
	}
}

func TestStackDNSRecordsIncludeAliases(t *testing.T) {
	st := &compose.Stack{Services: []*compose.Service{{Name: "db", Aliases: []string{"postgres"}}, {Name: "app"}}}
	recs, err := stackDNSRecords(st, map[string]string{"db": "10.80.0.34", "app": "10.80.0.35"})
	if err != nil || len(recs) != 3 {
		t.Fatalf("%v %v", recs, err)
	}
	if _, err := stackDNSRecords(st, map[string]string{"db": "10.80.0.34"}); err == nil {
		t.Error("a service without an address must be an error")
	}
}

func TestStackEnvReportsVariablesThatAreNotProvided(t *testing.T) {
	st := parseStackT(t, `services:
  app:
    image: nginx:1
    environment:
      A: "${SET_VALUE}"
      B: "${SET_EMPTY}"
      C: "${NOT_SET:-fallback}"
      D: "x-${GONE}-${ALSO_GONE}"
      E: "${SET_VALUE}"
`)
	env, missing, err := stackEnv(st.Service("app"), map[string]string{"SET_VALUE": "v", "SET_EMPTY": ""})
	if err != nil {
		t.Fatal(err)
	}
	if strings.Join(missing, ",") != "GONE,ALSO_GONE" {
		t.Errorf("missing: %v (a default, a value and an explicit empty value are all provided)", missing)
	}
	if env["A"] != "v" || env["B"] != "" || env["C"] != "fallback" {
		t.Errorf("env: %v", env)
	}
}
