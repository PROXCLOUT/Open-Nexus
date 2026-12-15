package compose

import (
	"errors"
	"strings"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// The MVP stack of ADR-0030 section 10: app (own Dockerfile) + postgres:16 + redis:7.
const mvpStack = `
name: shop
services:
  app:
    build:
      context: ./app
      dockerfile: Dockerfile
      args:
        NODE_ENV: production
    command: ["node", "server.js", "--port", "8080"]
    environment:
      DATABASE_URL: postgres://app:${DB_PASSWORD}@db:5432/app
      REDIS_HOST: redis
      LOG_LEVEL: ${LOG_LEVEL:-info}
      PRICE: "5$$"
    env_file: .env
    ports:
      - "8080:8080"
    depends_on:
      db:
        condition: service_healthy
      redis:
        condition: service_started
    restart: unless-stopped
    user: "1000:1000"
    working_dir: /srv/app
    deploy:
      resources:
        limits:
          cpus: "1.5"
          memory: 512m
    stop_grace_period: 20s
    stop_signal: SIGTERM
    labels:
      traefik.enable: "true"
  db:
    image: postgres:16
    environment:
      - POSTGRES_PASSWORD=${DB_PASSWORD}
      - POSTGRES_USER=app
      - PGTZ
    volumes:
      - pgdata:/var/lib/postgresql/data
    expose: ["5432"]
    healthcheck:
      test: ["CMD", "pg_isready", "-U", "app"]
      interval: 10s
      timeout: 5s
      retries: 5
      start_period: 30s
    mem_limit: 1g
    networks:
      backend:
        aliases: [postgres]
  redis:
    image: docker.io/library/redis:7@sha256:` + digest + `
    restart: always
    volumes:
      - type: volume
        source: redisdata
        target: /data
        read_only: false
    networks: [backend]
    container_name: redis
volumes:
  pgdata:
  redisdata: {}
networks:
  backend:
x-opennexus:
  volumes:
    pgdata: {size: "10GiB"}
  services:
    app:
      health: {http: /health, port: 8080}
      web: {port: 8080}
x-shared: {anything: goes}
`

const digest = "a3ed95caeb02ffe68cdd9fd84406680ae93d633cb16422d00e8a7c22955b46d4"

func mustParse(t *testing.T, spec string) *Result {
	t.Helper()
	r, err := Parse(spec)
	if err != nil {
		t.Fatalf("Parse: %v", err)
	}
	return r
}

func TestMVPStack(t *testing.T) {
	r := mustParse(t, mvpStack)
	if !r.OK() {
		t.Fatalf("violations: %+v", r.Violations)
	}
	st := r.Stack
	if got := strings.Join(st.StartOrder, ","); got != "db,redis,app" {
		t.Fatalf("start order %s", got)
	}
	if st.Network != "backend" {
		t.Fatalf("network %q", st.Network)
	}
	app := st.Service("app")
	if app.Build == nil || app.Build.Context != "app" || app.Build.Dockerfile != "Dockerfile" || app.Build.Args["NODE_ENV"] != "production" || app.ImageRef != nil {
		t.Fatalf("build %+v", app.Build)
	}
	if strings.Join(app.Command, " ") != "node server.js --port 8080" || !app.HasCommand || app.HasEntry {
		t.Fatalf("command %v", app.Command)
	}
	if app.CPUs != 1.5 || app.MemoryBytes != 512<<20 || app.StopGrace != 20*time.Second || app.StopSignal != "SIGTERM" || app.Restart != "unless-stopped" {
		t.Fatalf("limits %+v", app)
	}
	if app.User == nil || app.User.UID != 1000 || app.User.GID == nil || *app.User.GID != 1000 || app.WorkingDir != "/srv/app" {
		t.Fatalf("user %+v", app.User)
	}
	if len(app.EnvFiles) != 1 || app.EnvFiles[0] != ".env" {
		t.Fatalf("env files %v", app.EnvFiles)
	}
	if app.Health == nil || app.Health.HTTPPath != "/health" || app.Health.Port != 8080 || app.WebPort != 8080 {
		t.Fatalf("x-opennexus %+v", app.Health)
	}
	if len(app.Ports) != 1 || app.Ports[0].ContainerFrom != 8080 || app.Ports[0].HostFrom != 8080 || app.Ports[0].Internal {
		t.Fatalf("ports %+v", app.Ports)
	}
	db := st.Service("db")
	if db.ImageRef == nil || db.ImageRef.Registry != "docker.io" || db.ImageRef.Repo != "library/postgres" || db.ImageRef.Tag != "16" {
		t.Fatalf("image %+v", db.ImageRef)
	}
	if db.Healthcheck == nil || strings.Join(db.Healthcheck.Test, " ") != "pg_isready -U app" || db.Healthcheck.Retries != 5 || db.Healthcheck.Interval != 10*time.Second {
		t.Fatalf("healthcheck %+v", db.Healthcheck)
	}
	if db.MemoryBytes != 1<<30 || len(db.Aliases) != 1 || db.Aliases[0] != "postgres" {
		t.Fatalf("db %+v", db)
	}
	var pgtz *EnvVar
	for i := range db.Environment {
		if db.Environment[i].Name == "PGTZ" {
			pgtz = &db.Environment[i]
		}
	}
	if pgtz == nil || !pgtz.Ref {
		t.Fatalf("list form without = is a reference to the stack variable: %+v", db.Environment)
	}
	redis := st.Service("redis")
	if redis.ImageRef.Digest != "sha256:"+digest || redis.Mounts[0].Volume != "redisdata" || redis.Mounts[0].Path != "/data" {
		t.Fatalf("redis %+v", redis)
	}
	for _, v := range st.Volumes {
		switch v.Name {
		case "pgdata":
			if v.SizeGB != 10 || !v.SizeSet || v.UsedBy != "db" {
				t.Fatalf("pgdata %+v", v)
			}
		case "redisdata":
			if v.SizeGB != DefaultVolumeSizeGB || v.SizeSet || v.UsedBy != "redis" {
				t.Fatalf("redisdata %+v", v)
			}
		}
	}
	ign := strings.Join(st.Ignored, ",")
	for _, want := range []string{"name", "services.app.labels", "services.redis.container_name", "x-shared"} {
		if !strings.Contains(ign, want) {
			t.Fatalf("ignored %v misses %s", st.Ignored, want)
		}
	}
	if res := r.CheckResult(); !res.OK || len(res.Violations) != 0 {
		t.Fatalf("check result %+v", res)
	}
	if r.Err() != nil {
		t.Fatal("no error expected")
	}
}

// Every key of ADR-0030 3.2 on its own: policy.violation with the right rule id and path, decided by nexusd alone (AT-03).
func TestRefusedKeys(t *testing.T) {
	cases := []struct {
		name, svc, rule, path string
	}{
		{"privileged", "    privileged: true\n", RuleNoPrivileged, "services.a.privileged"},
		{"cap_add", "    cap_add: [NET_ADMIN]\n", RuleNoAddedCaps, "services.a.cap_add"},
		{"network_mode host", "    network_mode: host\n", RuleNoHostNetwork, "services.a.network_mode"},
		{"network_mode service", "    network_mode: \"service:b\"\n", RuleNoHostNetwork, "services.a.network_mode"},
		{"pid", "    pid: host\n", RuleHostNamespace, "services.a.pid"},
		{"ipc", "    ipc: host\n", RuleHostNamespace, "services.a.ipc"},
		{"uts", "    uts: host\n", RuleHostNamespace, "services.a.uts"},
		{"userns_mode", "    userns_mode: host\n", RuleHostNamespace, "services.a.userns_mode"},
		{"cgroup", "    cgroup: host\n", RuleHostNamespace, "services.a.cgroup"},
		{"devices", "    devices: [\"/dev/fuse:/dev/fuse\"]\n", RuleNoHostMounts, "services.a.devices"},
		{"device_cgroup_rules", "    device_cgroup_rules: [\"c 1:3 mr\"]\n", RuleNoHostMounts, "services.a.device_cgroup_rules"},
		{"gpus", "    gpus: all\n", RuleNoHostMounts, "services.a.gpus"},
		{"bind absolute", "    volumes: [\"/etc:/host-etc\"]\n", RuleNoHostMounts, "services.a.volumes[0]"},
		{"bind relative", "    volumes: [\"./conf:/etc/x:ro\"]\n", RuleNoHostMounts, "services.a.volumes[0]"},
		{"docker socket", "    volumes: [\"/var/run/docker.sock:/var/run/docker.sock\"]\n", RuleNoHostMounts, "services.a.volumes[0]"},
		{"bind long", "    volumes:\n      - type: bind\n        source: /srv\n        target: /srv\n", RuleNoHostMounts, "services.a.volumes[0]"},
		{"tmpfs mount", "    volumes:\n      - type: tmpfs\n        target: /tmp\n", RuleNoHostMounts, "services.a.volumes[0]"},
		{"volumes_from", "    volumes_from: [b]\n", RuleNoHostMounts, "services.a.volumes_from"},
		{"tmpfs", "    tmpfs: /run\n", RuleNoHostMounts, "services.a.tmpfs"},
		{"security_opt", "    security_opt: [\"seccomp:unconfined\"]\n", RuleSecurityOverride, "services.a.security_opt"},
		{"sysctls", "    sysctls: {net.core.somaxconn: \"1024\"}\n", RuleSecurityOverride, "services.a.sysctls"},
		{"ulimits", "    ulimits: {nofile: \"65535\"}\n", RuleSecurityOverride, "services.a.ulimits"},
		{"oom_kill_disable", "    oom_kill_disable: true\n", RuleSecurityOverride, "services.a.oom_kill_disable"},
		{"oom_score_adj", "    oom_score_adj: -500\n", RuleSecurityOverride, "services.a.oom_score_adj"},
		{"cgroup_parent", "    cgroup_parent: x\n", RuleSecurityOverride, "services.a.cgroup_parent"},
		{"runtime", "    runtime: runc\n", RuleSecurityOverride, "services.a.runtime"},
		{"isolation", "    isolation: default\n", RuleSecurityOverride, "services.a.isolation"},
		{"storage_opt", "    storage_opt: {size: 1G}\n", RuleSecurityOverride, "services.a.storage_opt"},
		{"shm_size", "    shm_size: 1g\n", RuleSecurityOverride, "services.a.shm_size"},
		{"extra_hosts", "    extra_hosts: [\"x:1.2.3.4\"]\n", RuleNetworkOverride, "services.a.extra_hosts"},
		{"dns", "    dns: 8.8.8.8\n", RuleNetworkOverride, "services.a.dns"},
		{"dns_search", "    dns_search: example.com\n", RuleNetworkOverride, "services.a.dns_search"},
		{"dns_opt", "    dns_opt: [use-vc]\n", RuleNetworkOverride, "services.a.dns_opt"},
		{"mac_address", "    mac_address: 02:42:ac:11:65:43\n", RuleNetworkOverride, "services.a.mac_address"},
		{"hostname", "    hostname: x\n", RuleNetworkOverride, "services.a.hostname"},
		{"domainname", "    domainname: x\n", RuleNetworkOverride, "services.a.domainname"},
		{"links", "    links: [b]\n", RuleNetworkOverride, "services.a.links"},
		{"external_links", "    external_links: [b]\n", RuleNetworkOverride, "services.a.external_links"},
		{"ipv4_address", "    networks:\n      n:\n        ipv4_address: 10.0.0.5\n", RuleNetworkOverride, "services.a.networks.n.ipv4_address"},
		{"two networks", "    networks: [n, m]\n", RuleNetworkOverride, "services.a.networks"},
		{"platform arm", "    platform: linux/arm64\n", RulePlatform, "services.a.platform"},
		{"replicas", "    deploy:\n      replicas: 3\n", RuleReplicas, "services.a.deploy.replicas"},
		{"scale", "    scale: 2\n", RuleReplicas, "services.a.scale"},
		{"secrets", "    secrets: [s]\n", RuleUnsupportedKey, "services.a.secrets"},
		{"configs", "    configs: [c]\n", RuleUnsupportedKey, "services.a.configs"},
		{"profiles", "    profiles: [debug]\n", RuleUnsupportedKey, "services.a.profiles"},
		{"extends", "    extends: {service: b}\n", RuleUnsupportedKey, "services.a.extends"},
		{"cap_drop", "    cap_drop: [ALL]\n", RuleUnsupportedKey, "services.a.cap_drop"},
		{"read_only", "    read_only: true\n", RuleUnsupportedKey, "services.a.read_only"},
		{"unknown key", "    frobnicate: 1\n", RuleUnsupportedKey, "services.a.frobnicate"},
		{"service x-", "    x-foo: 1\n", RuleUnsupportedKey, "services.a.x-foo"},
		{"deploy restart_policy", "    deploy:\n      restart_policy: {condition: any}\n", RuleUnsupportedKey, "services.a.deploy.restart_policy"},
		{"reservations", "    deploy:\n      resources:\n        reservations: {memory: 1g}\n", RuleUnsupportedKey, "services.a.deploy.resources.reservations"},
		{"command string", "    command: npm start\n", RuleCommandString, "services.a.command"},
		{"entrypoint string", "    entrypoint: /docker-entrypoint.sh\n", RuleCommandString, "services.a.entrypoint"},
		{"healthcheck shell", "    healthcheck:\n      test: [\"CMD-SHELL\", \"curl -f localhost || exit 1\"]\n", RuleHealthcheckShell, "services.a.healthcheck.test"},
		{"healthcheck string", "    healthcheck:\n      test: curl -f localhost\n", RuleHealthcheckShell, "services.a.healthcheck.test"},
		{"healthcheck start_interval", "    healthcheck:\n      test: [\"CMD\", \"true\"]\n      start_interval: 1s\n", RuleUnsupportedKey, "services.a.healthcheck.start_interval"},
		{"public db port", "    ports: [\"5432:5432\"]\n", RuleNoPublicDB, "services.a.ports[0]"},
		{"public db range", "    ports: [\"6000-6400:6000-6400\"]\n", RuleNoPublicDB, "services.a.ports[0]"},
		{"interpolation image tag", "    environment: {A: b}\n    working_dir: /x/${DIR}\n", RuleInterpolation, "services.a.working_dir"},
		{"interpolation command", "    command: [\"echo\", \"$HOME\"]\n", RuleInterpolation, "services.a.command[1]"},
		{"interpolation env form", "    environment: {A: \"$HOME\"}\n", RuleInterpolation, "services.a.environment.A"},
		{"interpolation env error form", "    environment: {A: \"${B:?missing}\"}\n", RuleInterpolation, "services.a.environment.A"},
		{"depends_on completed", "    depends_on:\n      b:\n        condition: service_completed_successfully\n", RuleUnsupportedKey, "services.a.depends_on.b.condition"},
		{"depends_on restart", "    depends_on:\n      b:\n        restart: true\n", RuleUnsupportedKey, "services.a.depends_on.b.restart"},
	}
	for _, c := range cases {
		t.Run(c.name, func(t *testing.T) {
			spec := "services:\n  a:\n    image: nginx:1.27\n" + c.svc + "  b:\n    image: redis:7\nnetworks:\n  n:\n"
			r := mustParse(t, spec)
			if r.OK() {
				t.Fatal("expected a violation")
			}
			found := false
			for _, v := range r.Violations {
				found = found || v.Rule == c.rule && v.Path == c.path
			}
			if !found {
				t.Fatalf("want %s at %s, got %+v", c.rule, c.path, r.Violations)
			}
			var e *ops.Error
			if !errors.As(r.Err(), &e) || e.Code != ops.CodePolicyViolation {
				t.Fatalf("Err() = %v", r.Err())
			}
			rules, _ := e.Params["rules"].([]string)
			if strings.Join(rules, ",") == "" || !strings.Contains(strings.Join(rules, ","), c.rule) {
				t.Fatalf("params.rules %v", e.Params["rules"])
			}
		})
	}
}

func TestRefusedTopLevelAndBuild(t *testing.T) {
	cases := []struct{ name, spec, rule, path string }{
		{"include", "include: [other.yaml]\nservices:\n  a:\n    image: nginx\n", RuleUnsupportedKey, "include"},
		{"top secrets", "secrets:\n  s:\n    file: ./s\nservices:\n  a:\n    image: nginx\n", RuleUnsupportedKey, "secrets"},
		{"top configs", "configs:\n  c:\n    file: ./c\nservices:\n  a:\n    image: nginx\n", RuleUnsupportedKey, "configs"},
		{"volume driver", "services:\n  a:\n    image: nginx\nvolumes:\n  v:\n    driver: local\n", RuleUnsupportedKey, "volumes.v.driver"},
		{"volume external", "services:\n  a:\n    image: nginx\nvolumes:\n  v:\n    external: true\n", RuleUnsupportedKey, "volumes.v.external"},
		{"volume device", "services:\n  a:\n    image: nginx\nvolumes:\n  v:\n    driver_opts:\n      type: none\n      o: bind\n      device: /srv\n", RuleNoHostMounts, "volumes.v.driver_opts.device"},
		{"two networks", "services:\n  a:\n    image: nginx\nnetworks:\n  n:\n  m:\n", RuleNetworkOverride, "networks"},
		{"network driver", "services:\n  a:\n    image: nginx\nnetworks:\n  n:\n    driver: host\n", RuleNetworkOverride, "networks.n.driver"},
		{"network external", "services:\n  a:\n    image: nginx\nnetworks:\n  n:\n    external: true\n", RuleNetworkOverride, "networks.n.external"},
		{"network ipam", "services:\n  a:\n    image: nginx\nnetworks:\n  n:\n    ipam: {driver: default}\n", RuleNetworkOverride, "networks.n.ipam"},
		{"build network", "services:\n  a:\n    build:\n      context: .\n      network: host\n", RuleBuildOverride, "services.a.build.network"},
		{"build ssh", "services:\n  a:\n    build:\n      context: .\n      ssh: [default]\n", RuleBuildOverride, "services.a.build.ssh"},
		{"build secrets", "services:\n  a:\n    build:\n      context: .\n      secrets: [s]\n", RuleBuildOverride, "services.a.build.secrets"},
		{"build additional_contexts", "services:\n  a:\n    build:\n      context: .\n      additional_contexts: {x: /srv}\n", RuleBuildOverride, "services.a.build.additional_contexts"},
		{"build extra_hosts", "services:\n  a:\n    build:\n      context: .\n      extra_hosts: [\"x:1.2.3.4\"]\n", RuleBuildOverride, "services.a.build.extra_hosts"},
		{"build privileged", "services:\n  a:\n    build:\n      context: .\n      privileged: true\n", RuleBuildOverride, "services.a.build.privileged"},
		{"build entitlements", "services:\n  a:\n    build:\n      context: .\n      entitlements: [network.host]\n", RuleBuildOverride, "services.a.build.entitlements"},
		{"build remote context", "services:\n  a:\n    build: https://github.com/o/r.git\n", RuleBuildOverride, "services.a.build"},
		{"build git context", "services:\n  a:\n    build:\n      context: git@github.com:o/r.git\n", RuleBuildOverride, "services.a.build.context"},
		{"build escaping context", "services:\n  a:\n    build: ../other\n", RuleBuildOverride, "services.a.build"},
		{"build absolute context", "services:\n  a:\n    build: /srv/app\n", RuleBuildOverride, "services.a.build"},
		{"build escaping dockerfile", "services:\n  a:\n    build:\n      context: app\n      dockerfile: ../../Dockerfile\n", RuleBuildOverride, "services.a.build.dockerfile"},
		{"build inline", "services:\n  a:\n    build:\n      dockerfile_inline: FROM scratch\n", RuleUnsupportedKey, "services.a.build.dockerfile_inline"},
		{"volume shared", "services:\n  a:\n    image: nginx\n    volumes: [\"v:/a\"]\n  b:\n    image: nginx\n    volumes: [\"v:/b:ro\"]\nvolumes:\n  v:\n", RuleVolumeShared, "services.b.volumes[0]"},
		{"cycle", "services:\n  a:\n    image: nginx\n    depends_on: [b]\n  b:\n    image: nginx\n    depends_on: [a]\n", RuleDependencyCycle, "services.a.depends_on"},
		{"self cycle", "services:\n  a:\n    image: nginx\n    depends_on: [a]\n", RuleDependencyCycle, "services.a.depends_on"},
		{"x-opennexus unknown", "services:\n  a:\n    image: nginx\nx-opennexus:\n  backup: {}\n", RuleUnsupportedKey, "x-opennexus.backup"},
		{"x-opennexus service dump", "services:\n  a:\n    image: nginx\nx-opennexus:\n  services:\n    a:\n      backup: {dump: [pg_dumpall]}\n", RuleUnsupportedKey, "x-opennexus.services.a.backup"},
		{"interpolation in key", "services:\n  a:\n    image: nginx\nvolumes:\n  \"${V}\":\n", RuleInterpolation, "volumes.${V}"},
		{"interpolation in plain key", "services:\n  a:\n    image: nginx\nvolumes:\n  v$V:\n", RuleInterpolation, "volumes.v$V"},
		{"interpolation in image", "services:\n  a:\n    image: nginx:${TAG}\n", RuleInterpolation, "services.a.image"},
	}
	for _, c := range cases {
		t.Run(c.name, func(t *testing.T) {
			r := mustParse(t, c.spec)
			found := false
			for _, v := range r.Violations {
				found = found || v.Rule == c.rule && v.Path == c.path
			}
			if !found {
				t.Fatalf("want %s at %s, got %+v", c.rule, c.path, r.Violations)
			}
		})
	}
}

// Malformed values and limits are args.invalid (or a specific code), never "no violation".
func TestInvalid(t *testing.T) {
	many := "services:\n"
	for i := 0; i <= MaxServices; i++ {
		many += "  s" + string(rune('a'+i)) + ":\n    image: nginx\n"
	}
	cases := []struct{ name, spec, code string }{
		{"empty", "", ops.CodeArgsInvalid},
		{"anchor", "services:\n  a: &x\n    image: nginx\n  b: *x\n", ops.CodeArgsInvalid},
		{"merge key", "services:\n  a:\n    <<: {image: nginx}\n", ops.CodeArgsInvalid},
		{"duplicate key", "services:\n  a:\n    image: nginx\n    image: redis\n", ops.CodeArgsInvalid},
		{"tabs", "services:\n\ta:\n\t\timage: nginx\n", ops.CodeArgsInvalid},
		{"tag", "services:\n  a:\n    image: !!str nginx\n", ops.CodeArgsInvalid},
		{"two documents", "services:\n  a:\n    image: nginx\n---\nservices: {}\n", ops.CodeArgsInvalid},
		{"no services", "volumes: {}\n", ops.CodeArgsInvalid},
		{"too many services", many, ops.CodeArgsInvalid},
		{"service name", "services:\n  Web_App:\n    image: nginx\n", ops.CodeArgsInvalid},
		{"no image no build", "services:\n  a:\n    restart: always\n", ops.CodeArgsInvalid},
		{"registry forbidden", "services:\n  a:\n    image: registry.example.com/x/y:1\n", ops.CodeImageRegistryForbidden},
		{"registry with port", "services:\n  a:\n    image: localhost:5000/x\n", ops.CodeArgsInvalid},
		{"bad digest", "services:\n  a:\n    image: nginx@sha256:abc\n", ops.CodeArgsInvalid},
		{"user name", "services:\n  a:\n    image: nginx\n    user: www-data\n", ops.CodeArgsInvalid},
		{"uid too large", "services:\n  a:\n    image: nginx\n    user: \"70000\"\n", ops.CodeArgsInvalid},
		{"working_dir relative", "services:\n  a:\n    image: nginx\n    working_dir: app\n", ops.CodeArgsInvalid},
		{"anonymous volume", "services:\n  a:\n    image: nginx\n    volumes: [\"/data\"]\n", ops.CodeArgsInvalid},
		{"undeclared volume", "services:\n  a:\n    image: nginx\n    volumes: [\"v:/data\"]\n", ops.CodeArgsInvalid},
		{"volume path proc", "services:\n  a:\n    image: nginx\n    volumes: [\"v:/proc/x\"]\nvolumes:\n  v:\n", ops.CodeVolumeInvalid},
		{"volume path relative", "services:\n  a:\n    image: nginx\n    volumes: [\"v:data\"]\nvolumes:\n  v:\n", ops.CodeVolumeInvalid},
		{"volume overlap", "services:\n  a:\n    image: nginx\n    volumes: [\"v:/a\", \"w:/a/b\"]\nvolumes:\n  v:\n  w:\n", ops.CodeVolumeInvalid},
		{"volume twice", "services:\n  a:\n    image: nginx\n    volumes: [\"v:/a\", \"v:/b\"]\nvolumes:\n  v:\n", ops.CodeArgsInvalid},
		{"mount option z", "services:\n  a:\n    image: nginx\n    volumes: [\"v:/a:z\"]\nvolumes:\n  v:\n", ops.CodeArgsInvalid},
		{"env name", "services:\n  a:\n    image: nginx\n    environment: {lower: x}\n", ops.CodeArgsInvalid},
		{"env newline", "services:\n  a:\n    image: nginx\n    environment: {A: \"x\\ny\"}\n", ops.CodeArgsInvalid},
		{"env duplicate", "services:\n  a:\n    image: nginx\n    environment: [A=1, A=2]\n", ops.CodeArgsInvalid},
		{"port proto", "services:\n  a:\n    image: nginx\n    ports: [\"80/sctp\"]\n", ops.CodeArgsInvalid},
		{"port ipv6", "services:\n  a:\n    image: nginx\n    ports: [\"[::1]:80:80\"]\n", ops.CodeArgsInvalid},
		{"port zero", "services:\n  a:\n    image: nginx\n    ports: [\"0\"]\n", ops.CodeArgsInvalid},
		{"port range mismatch", "services:\n  a:\n    image: nginx\n    ports: [\"8000-8001:9000-9005\"]\n", ops.CodeArgsInvalid},
		{"expose host", "services:\n  a:\n    image: nginx\n    expose: [\"80:80\"]\n", ops.CodeArgsInvalid},
		{"depends unknown", "services:\n  a:\n    image: nginx\n    depends_on: [b]\n", ops.CodeArgsInvalid},
		{"healthy without check", "services:\n  a:\n    image: nginx\n    depends_on:\n      b: {condition: service_healthy}\n  b:\n    image: nginx\n", ops.CodeArgsInvalid},
		{"healthcheck interval", "services:\n  a:\n    image: nginx\n    healthcheck:\n      test: [\"CMD\", \"true\"]\n      interval: 100ms\n", ops.CodeArgsInvalid},
		{"healthcheck retries", "services:\n  a:\n    image: nginx\n    healthcheck:\n      test: [\"CMD\", \"true\"]\n      retries: 0\n", ops.CodeArgsInvalid},
		{"healthcheck no test", "services:\n  a:\n    image: nginx\n    healthcheck:\n      interval: 10s\n", ops.CodeArgsInvalid},
		{"healthcheck CMD alone", "services:\n  a:\n    image: nginx\n    healthcheck:\n      test: [\"CMD\"]\n", ops.CodeArgsInvalid},
		{"restart", "services:\n  a:\n    image: nginx\n    restart: sometimes\n", ops.CodeArgsInvalid},
		{"stop grace", "services:\n  a:\n    image: nginx\n    stop_grace_period: 5m\n", ops.CodeArgsInvalid},
		{"stop signal", "services:\n  a:\n    image: nginx\n    stop_signal: SIGKILL\n", ops.CodeArgsInvalid},
		{"memory tiny", "services:\n  a:\n    image: nginx\n    mem_limit: 1k\n", ops.CodeArgsInvalid},
		{"memory huge", "services:\n  a:\n    image: nginx\n    mem_limit: 999999999g\n", ops.CodeArgsInvalid},
		{"memory differ", "services:\n  a:\n    image: nginx\n    mem_limit: 1g\n    deploy:\n      resources:\n        limits: {memory: 2g}\n", ops.CodeArgsInvalid},
		{"cpus", "services:\n  a:\n    image: nginx\n    cpus: \"128\"\n", ops.CodeArgsInvalid},
		{"cpus nan", "services:\n  a:\n    image: nginx\n    cpus: NaN\n", ops.CodeArgsInvalid},
		{"alias clash", "services:\n  a:\n    image: nginx\n    networks:\n      n:\n        aliases: [b]\n  b:\n    image: nginx\nnetworks:\n  n:\n", ops.CodeArgsInvalid},
		{"undeclared network", "services:\n  a:\n    image: nginx\n    networks: [front]\n", ops.CodeArgsInvalid},
		{"x-opennexus size", "services:\n  a:\n    image: nginx\nvolumes:\n  v:\nx-opennexus:\n  volumes:\n    v: {size: 10TB}\n", ops.CodeArgsInvalid},
		{"x-opennexus unknown volume", "services:\n  a:\n    image: nginx\nx-opennexus:\n  volumes:\n    v: {size: 1G}\n", ops.CodeArgsInvalid},
		{"x-opennexus health both", "services:\n  a:\n    image: nginx\nx-opennexus:\n  services:\n    a:\n      health: {http: /h, port: 80, tcp: 80}\n", ops.CodeArgsInvalid},
		{"build arg without value", "services:\n  a:\n    build:\n      context: .\n      args: [TOKEN]\n", ops.CodeArgsInvalid},
		{"env_file escaping", "services:\n  a:\n    image: nginx\n    env_file: ../secrets.env\n", ops.CodeArgsInvalid},
		{"env_file absolute", "services:\n  a:\n    image: nginx\n    env_file: /etc/shadow\n", ops.CodeArgsInvalid},
		{"not a mapping", "- a\n- b\n", ops.CodeArgsInvalid},
		{"service not a mapping", "services:\n  a: nginx\n", ops.CodeArgsInvalid},
		{"too large", "services:\n  a:\n    image: nginx\n" + strings.Repeat("#", MaxSpecBytes), ops.CodeArgsInvalid},
		{"nul", "services:\n  a:\n    image: \"nginx\x00\"\n", ops.CodeArgsInvalid},
	}
	for _, c := range cases {
		t.Run(c.name, func(t *testing.T) {
			r, err := Parse(c.spec)
			var e *ops.Error
			if !errors.As(err, &e) || e.Code != c.code {
				t.Fatalf("want %s, got err=%v result=%+v", c.code, err, r)
			}
			if r != nil {
				t.Fatal("a result together with an error")
			}
		})
	}
}

// Supported but less common forms.
func TestAccepted(t *testing.T) {
	cases := []struct{ name, spec string }{
		{"loopback db port", "services:\n  db:\n    image: postgres:16\n    ports: [\"127.0.0.1:5432:5432\"]\n"},
		{"loopback db port long", "services:\n  db:\n    image: postgres:16\n    ports:\n      - target: 5432\n        published: \"5432\"\n        host_ip: 127.0.0.1\n        mode: host\n"},
		{"empty entrypoint", "services:\n  a:\n    image: nginx\n    entrypoint: []\n"},
		{"healthcheck none", "services:\n  a:\n    image: nginx\n    healthcheck:\n      test: [\"NONE\"]\n"},
		{"healthcheck disable", "services:\n  a:\n    image: nginx\n    healthcheck:\n      disable: true\n"},
		{"privileged false", "services:\n  a:\n    image: nginx\n    privileged: false\n"},
		{"cap_add empty", "services:\n  a:\n    image: nginx\n    cap_add: []\n"},
		{"platform amd64", "services:\n  a:\n    image: nginx\n    platform: linux/amd64\n"},
		{"replicas one", "services:\n  a:\n    image: nginx\n    deploy:\n      replicas: 1\n"},
		{"on-failure n", "services:\n  a:\n    image: nginx\n    restart: on-failure:5\n"},
		{"user uid only", "services:\n  a:\n    image: nginx\n    user: \"101\"\n"},
		{"build string", "services:\n  a:\n    build: .\n"},
		{"build and image", "services:\n  a:\n    build: ./app\n    image: myapp:dev\n"},
		{"ghcr", "services:\n  a:\n    image: ghcr.io/owner/app:1.2.3\n"},
		{"default network", "services:\n  a:\n    image: nginx\n    networks: [default]\n"},
		{"env_file list", "services:\n  a:\n    image: nginx\n    env_file:\n      - path: ./app.env\n        required: false\n      - common.env\n"},
		{"version ignored", "version: \"3.9\"\nservices:\n  a:\n    image: nginx\n"},
		{"tcp health", "services:\n  r:\n    image: redis:7\nx-opennexus:\n  services:\n    r:\n      health: {tcp: 6379}\n"},
		{"depends healthy via x-opennexus", "services:\n  a:\n    image: nginx\n    depends_on:\n      r: {condition: service_healthy}\n  r:\n    image: redis:7\nx-opennexus:\n  services:\n    r:\n      health: {tcp: 6379}\n"},
		{"expose db port", "services:\n  db:\n    image: mariadb:11\n    expose: [3306]\n"},
		{"udp port", "services:\n  a:\n    image: nginx\n    ports: [\"53:53/udp\"]\n"},
		{"volume labels", "services:\n  a:\n    image: nginx\n    volumes: [\"v:/data\"]\nvolumes:\n  v:\n    labels: {a: b}\n"},
	}
	for _, c := range cases {
		t.Run(c.name, func(t *testing.T) {
			r := mustParse(t, c.spec)
			if !r.OK() {
				t.Fatalf("violations %+v", r.Violations)
			}
		})
	}
}

func TestInterpolate(t *testing.T) {
	vars := map[string]string{"A": "1", "EMPTY": ""}
	lookup := func(k string) (string, bool) { v, ok := vars[k]; return v, ok }
	cases := []struct{ in, out string }{
		{"plain", "plain"},
		{"${A}", "1"},
		{"x${A}y", "x1y"},
		{"${B}", ""},
		{"${B:-def}", "def"},
		{"${EMPTY:-def}", "def"},
		{"${A:-def}", "1"},
		{"cost $$5", "cost $5"},
		{"${A}${A}", "11"},
	}
	for _, c := range cases {
		got, err := Interpolate(c.in, lookup)
		if err != nil || got != c.out {
			t.Errorf("Interpolate(%q) = %q, %v; want %q", c.in, got, err, c.out)
		}
	}
	for _, bad := range []string{"$A", "${A", "${A:?x}", "${A-x}", "${A:+x}", "${A:-${B}}", "$", "x$", "${}", "${1A}"} {
		if _, err := Interpolate(bad, lookup); err == nil {
			t.Errorf("Interpolate(%q) must fail", bad)
		}
	}
}

func TestViolationsAreCollected(t *testing.T) {
	r := mustParse(t, "services:\n  a:\n    image: nginx\n    privileged: true\n    cap_add: [ALL]\n    pid: host\n    secrets: [x]\n")
	if got := strings.Join(r.Rules(), ","); got != "compose.host_namespace,compose.no_added_caps,compose.no_privileged,compose.unsupported_key" {
		t.Fatalf("rules %s", got)
	}
	res := r.CheckResult()
	if res.OK || len(res.Violations) != 4 {
		t.Fatalf("check result %+v", res)
	}
	for _, v := range res.Violations {
		if v.Service != "a" {
			t.Fatalf("service of %+v", v)
		}
	}
}

func TestCheckMatchesParse(t *testing.T) {
	res, err := Check(mvpStack)
	if err != nil || !res.OK {
		t.Fatalf("Check: %+v %v", res, err)
	}
	if _, err := Check("services: [\n"); err == nil {
		t.Fatal("unreadable must be an error")
	}
}

func TestInterpolateStrictReportsOnlyNamesWithoutDefaultThatAreNotProvided(t *testing.T) {
	vars := map[string]string{"A": "1", "EMPTY": ""}
	look := func(n string) (string, bool) { v, ok := vars[n]; return v, ok }
	out, missing, err := InterpolateStrict("${A}-${EMPTY}-${D:-def}-${GONE}-$$", look)
	if err != nil || out != "1--def--$" || len(missing) != 1 || missing[0] != "GONE" {
		t.Fatalf("%q %v %v", out, missing, err)
	}
	// the plain form keeps its documented behaviour: unknown is empty
	if out, err := Interpolate("${GONE}x", look); err != nil || out != "x" {
		t.Fatalf("%q %v", out, err)
	}
	if _, _, err := InterpolateStrict("${A", look); err == nil {
		t.Fatal("an unterminated reference is an error")
	}
}
