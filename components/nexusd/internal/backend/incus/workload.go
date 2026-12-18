package incus

import (
	"context"
	"crypto/rand"
	"crypto/tls"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"log/slog"
	"net/http"
	"path"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/defaultpages"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Workloads inside a project cell.
//
// Layout in the cell (the "environment root" is /srv/project, owned by the
// unprivileged user `project`, uid 1000; the file manager and the terminal
// never leave it):
//
//	/srv/project/www                        website document root (a real
//	                                        directory, or a symlink to a release)
//	/srv/project/.releases/<service>/<rev>  one directory per deployed revision
//	/srv/project/.releases/<service>/current  symlink to the live revision (apps)
//	/etc/opennexus/env/<service>.env        environment of an app (root, 0600)
//
// Decisions:
//   - websites (static, php): the Caddy of the cell (Debian package) serves
//     /srv/project/www on :80 (plain HTTP; the edge cell routes to it). PHP:
//     php-fpm from Debian (version as shipped), pool user `project`, socket for
//     Caddy only. One website service per cell.
//   - apps: only Node.js (runtime "auto" with a package.json): Debian nodejs,
//     `npm ci --ignore-scripts` (no install scripts), started by a systemd unit
//     `<service>.service` as user `project` with `npm start` and PORT=<port>.
//     No free-text start command exists in the contract; `scripts.start` of
//     package.json is the start command.
//   - apps with runtime binary: a prebuilt release program, downloaded in the cell, SHA-256 verified, run as a hardened systemd
//     unit (see binary.go).
//   - everything else (dockerfile/compose/image apps, catalog, php-legacy)
//     answers backend.error "not implemented".
//
// Deploy (N10): the new revision is prepared next to the live one. Apps run
// a candidate on another port first and are verified before the symlink is
// switched; after the switch the live port is verified again and the old
// revision is restored on failure. Websites switch the document-root symlink
// atomically and are verified; failure restores the previous root.

const (
	projectRoot = "/srv/project"
	baseReadyMk = "/var/lib/opennexus/base-ready"
	envDir      = "/etc/opennexus/env"
	websiteUnit = "caddy.service"
)

type svcMeta struct {
	Kind       string                `json:"kind"`
	Runtime    string                `json:"runtime"`
	Label      string                `json:"label,omitempty"`
	Port       int                   `json:"port"`
	Revision   string                `json:"revision"`
	Units      []string              `json:"units"`
	HealthPath string                `json:"healthPath"`
	HealthCode int                   `json:"healthCode,omitempty"`
	StartedAt  string                `json:"startedAt,omitempty"`
	Php        *ops.PhpDeploy        `json:"php,omitempty"`          // typed php settings of the last deploy (re-applied when the pool is rewritten)
	PhpConf    *ops.PhpConfigSetArgs `json:"phpConf,omitempty"`      // last php.config.set (kept when the pool is rewritten)
	DocRoot    string                `json:"documentRoot,omitempty"` // start directory of a website below www ("" = www itself)
	Image      *imageMeta            `json:"image,omitempty"`        // runtime image: the instance and declaration of the container service (ocisvc.go)
	Stack      *stackMeta            `json:"stack,omitempty"`        // runtime compose with stack: the instances of an operator stack (stackdeploy.go)
	StackApp   bool                  `json:"stackApp,omitempty"`     // node app of a store template stack: its code is the project directory (source.stack)
}

func (b *Backend) meta(in instance, service string) (svcMeta, bool) {
	var m svcMeta
	raw := in.Config[svcKey(service)]
	if raw == "" || json.Unmarshal([]byte(raw), &m) != nil {
		return m, false
	}
	return m, true
}

func (b *Backend) saveMeta(ctx context.Context, cell, service string, m svcMeta) error {
	return b.patchConfig(ctx, cell, map[string]string{svcKey(service): mustJSON(m)})
}

// runningCell returns the cell if it is running (workload and file ops need it).
func (b *Backend) runningCell(ctx context.Context, name string) (instance, error) {
	in, err := b.instance(ctx, name)
	if err != nil {
		return in, err
	}
	if in.Config[keyPurge] != "" {
		return in, ops.Errorf(ops.CodeCellPendingDeletion, "cell '%s' is pending deletion", name)
	}
	if in.Config[keyQuar] != "" {
		return in, ops.Errorf(ops.CodeCellQuarantined, "cell '%s' is quarantined", name)
	}
	if in.Status != "Running" {
		return in, ops.Errorf(ops.CodeBackend, "cell '%s' is not running", name)
	}
	return in, nil
}

var asProject = execOpts{User: projectUID, Group: projectUID}

func (b *Backend) test(ctx context.Context, cell, flag, p string) bool {
	r, err := b.exec(ctx, cell, []string{"/usr/bin/test", flag, p}, execOpts{})
	return err == nil && r.Code == 0
}

// ensureBase prepares a fresh cell once: network check, git/zip tools, the
// unprivileged user and the environment root.
func (b *Backend) ensureBase(ctx context.Context, cell string) error {
	if b.test(ctx, cell, "-f", baseReadyMk) {
		return nil
	}
	if err := b.waitNetwork(ctx, cell); err != nil {
		return err
	}
	apt := execOpts{Env: map[string]string{"DEBIAN_FRONTEND": "noninteractive"}}
	if _, err := b.run(ctx, cell, []string{"/usr/bin/apt-get", "-o", "DPkg::Lock::Timeout=300", "update", "-q"}, apt); err != nil {
		return err
	}
	if _, err := b.run(ctx, cell, []string{"/usr/bin/apt-get", "-o", "DPkg::Lock::Timeout=300", "install", "-y", "-q", "--no-install-recommends", "git", "ca-certificates", "zip", "unzip"}, apt); err != nil {
		return err
	}
	if r, _ := b.exec(ctx, cell, []string{"/usr/bin/getent", "passwd", "project"}, execOpts{}); r.Code != 0 {
		if _, err := b.run(ctx, cell, []string{"/usr/sbin/useradd", "-m", "-u", strconv.Itoa(projectUID), "project"}, execOpts{}); err != nil {
			return err
		}
	}
	for _, argv := range [][]string{
		// root only touches /srv/project itself (its parent /srv is root-owned, so `project` cannot swap it for a symlink);
		// .releases is created below AS `project` (a root `install -o` there would follow a symlink planted by the project user)
		{"/usr/bin/install", "-d", "-o", "project", "-g", "project", "-m", "0755", projectRoot},
		{"/usr/bin/install", "-d", "-m", "0700", envDir},
		{"/usr/bin/mkdir", "-p", path.Dir(baseReadyMk)},
		{"/usr/bin/touch", baseReadyMk},
	} {
		if _, err := b.run(ctx, cell, argv, execOpts{}); err != nil {
			return err
		}
	}
	return b.projectDirs(ctx, cell, "0755", false, projectRoot+"/.releases")
}

func (b *Backend) apt(ctx context.Context, cell string, marker string, pkgs ...string) error {
	if b.test(ctx, cell, "-f", marker) {
		return nil
	}
	env := execOpts{Env: map[string]string{"DEBIAN_FRONTEND": "noninteractive"}}
	argv := append([]string{"/usr/bin/apt-get", "-o", "DPkg::Lock::Timeout=300", "install", "-y", "-q", "--no-install-recommends"}, pkgs...)
	if _, err := b.run(ctx, cell, argv, env); err != nil {
		return err
	}
	_, err := b.run(ctx, cell, []string{"/usr/bin/touch", marker}, execOpts{})
	return err
}

func newRevision() string {
	rnd := make([]byte, 3)
	_, _ = rand.Read(rnd)
	return time.Now().UTC().Format("20060102t150405") + "-" + hex.EncodeToString(rnd)
}

// fetchSource puts the commit of ref into dir (no .git left behind).
func (b *Backend) fetchSource(ctx context.Context, cell, service, dir string, src ops.Source) error {
	if src.Private { // outside the cell, with the deploy key of the service (gitjob.go, ADR-0031)
		return b.fetchPrivate(ctx, cell, service, dir, src)
	}
	g := execOpts{User: projectUID, Group: projectUID, Cwd: projectRoot,
		Env: map[string]string{"GIT_TERMINAL_PROMPT": "0", "GIT_CONFIG_NOSYSTEM": "1"}}
	secure := []string{"-c", "protocol.allow=never", "-c", "protocol.https.allow=always", "-c", "protocol.ssh.allow=always"}
	for _, argv := range [][]string{
		{"/usr/bin/mkdir", "-p", dir},
		{"/usr/bin/git", "-C", dir, "init", "-q"},
		append(append([]string{"/usr/bin/git", "-C", dir}, secure...), "fetch", "-q", "--depth", "1", "--", src.Git, src.Ref),
		{"/usr/bin/git", "-C", dir, "checkout", "-q", "--detach", "FETCH_HEAD"},
		{"/usr/bin/rm", "-rf", "--", dir + "/.git"},
	} {
		if _, err := b.run(ctx, cell, argv, g); err != nil {
			return err
		}
	}
	return nil
}

// WorkloadDeploy deploys a website (static, php) or a Node.js app.
func (b *Backend) WorkloadDeploy(ctx context.Context, a ops.DeployArgs) (ops.DeployResult, error) {
	started := time.Now().UTC()
	in, err := b.runningCell(ctx, a.Cell)
	if err != nil {
		return ops.DeployResult{}, err
	}
	if old, ok := b.meta(in, a.Service); ok && old.Kind == "database" {
		return ops.DeployResult{}, ops.Errorf(ops.CodeArgsInvalid, "service is a database; use database.delete")
	}
	if old, ok := b.meta(in, a.Service); ok && old.Image != nil && a.Runtime != "image" {
		return ops.DeployResult{}, ops.Errorf(ops.CodeArgsInvalid, "service is a container service: delete it first")
	}
	if old, ok := b.meta(in, a.Service); ok && (old.Stack != nil) != (a.Stack != nil) {
		return ops.DeployResult{}, ops.Errorf(ops.CodeArgsInvalid, "service exists as something else (stack or not): delete it first")
	}
	hc := ops.HealthCheck{Path: "/", TimeoutSeconds: 5, ObserveSeconds: 60}
	if a.HealthCheck != nil {
		h := *a.HealthCheck
		if h.Path != "" {
			hc.Path = h.Path
		}
		hc.ExpectedStatus = h.ExpectedStatus
		if h.TimeoutSeconds > 0 {
			hc.TimeoutSeconds = h.TimeoutSeconds
		}
		if h.ObserveSeconds > 0 {
			hc.ObserveSeconds = h.ObserveSeconds
		}
	}
	var res ops.DeployResult
	switch {
	case a.Kind == "website" && (a.Runtime == "static" || a.Runtime == "php"):
		res, err = b.deployWebsite(ctx, in, a, hc)
	case a.Kind == "website":
		return ops.DeployResult{}, notImplemented("runtime " + a.Runtime + " (Debian ships no legacy PHP)")
	case a.Kind == "app" && a.Runtime == "auto":
		res, err = b.deployNode(ctx, in, a, hc)
	case a.Kind == "app" && a.Runtime == "node":
		res, err = b.deployNodeRuntime(ctx, in, a, hc)
	case a.Kind == "app" && a.Runtime == "binary":
		res, err = b.deployBinary(ctx, in, a, hc)
	case a.Kind == "app" && a.Runtime == "image":
		res, err = b.deployImage(ctx, in, a)
	case a.Kind == "app" && a.Runtime == "compose" && a.Stack != nil:
		res, err = b.deployStack(ctx, in, a)
	default:
		return ops.DeployResult{}, notImplemented("workload kind " + a.Kind + " runtime " + a.Runtime)
	}
	if err != nil {
		return ops.DeployResult{}, err
	}
	res.StartedAt = started.Format(time.RFC3339)
	res.FinishedAt = time.Now().UTC().Format(time.RFC3339)
	return res, nil
}

// ---- health -------------------------------------------------------------

// probeOnce does one GET against the workload (redirects are not followed).
func (b *Backend) probeOnce(ctx context.Context, ip string, port int, hc ops.HealthCheck) bool {
	to := time.Duration(hc.TimeoutSeconds) * time.Second
	if to <= 0 {
		to = 5 * time.Second
	}
	ctx, cancel := context.WithTimeout(ctx, to)
	defer cancel()
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, b.healthURL(ip, port, hc.Path), nil)
	if err != nil {
		return false
	}
	client := probeClient
	if hc.TLS {
		client = probeTLSClient
		req.URL.Scheme = "https"
	}
	resp, err := client.Do(req)
	if err != nil {
		return false
	}
	resp.Body.Close()
	if hc.ExpectedStatus != 0 {
		return resp.StatusCode == hc.ExpectedStatus
	}
	return resp.StatusCode >= 200 && resp.StatusCode < 400
}

// probeClient serves health probes and the cloudflared ready check: no
// redirects, no proxies, a hard timeout in addition to the caller's context.
var probeClient = &http.Client{
	Timeout:       30 * time.Second,
	CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
	Transport:     &http.Transport{Proxy: nil, MaxIdleConnsPerHost: 2, IdleConnTimeout: 30 * time.Second},
}

// probeTLSClient is probeClient for workloads that answer HTTPS (binary.tls). The certificate is not verified: the target is the
// workload itself on the cell address inside the node, usually with a self-signed certificate; nothing secret is sent.
var probeTLSClient = &http.Client{
	Timeout:       30 * time.Second,
	CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
	Transport:     &http.Transport{Proxy: nil, MaxIdleConnsPerHost: 2, IdleConnTimeout: 30 * time.Second, TLSClientConfig: &tls.Config{InsecureSkipVerify: true}}, //nolint:gosec // see above
}

// verify waits up to wait for the first success, then observes for
// observe seconds; every probe in the window must succeed.
func (b *Backend) verify(ctx context.Context, ip string, port int, hc ops.HealthCheck, wait time.Duration, observe int) (bool, int) {
	if !waitFor(ctx, wait, b.poll, func() bool { return b.probeOnce(ctx, ip, port, hc) }) {
		return false, 0
	}
	for i := 0; i < observe; i++ {
		b.sleep(time.Second)
		if !b.probeOnce(ctx, ip, port, hc) {
			return false, i
		}
	}
	return true, observe
}

// ---- websites -------------------------------------------------------------

func (b *Backend) deployWebsite(ctx context.Context, in instance, a ops.DeployArgs, hc ops.HealthCheck) (ops.DeployResult, error) {
	cell := a.Cell
	if err := b.ensureBase(ctx, cell); err != nil {
		return ops.DeployResult{}, err
	}
	pkgs := []string{"caddy"}
	units := []string{websiteUnit}
	phpVer := ""
	if a.Runtime == "php" {
		pkgs = append(pkgs, phpBasePackages...)
	}
	if err := b.apt(ctx, cell, "/var/lib/opennexus/rt-"+a.Runtime, pkgs...); err != nil {
		return ops.DeployResult{}, err
	}
	if a.Php != nil {
		if err := b.installPhpExtensions(ctx, cell, *a.Php); err != nil {
			return ops.DeployResult{}, err
		}
	}
	if a.Runtime == "php" {
		if err := b.installComposer(ctx, cell); err != nil {
			return ops.DeployResult{}, err
		}
	}
	if a.Php != nil && a.Php.Node != "" {
		if err := b.installNodeTools(ctx, cell, a.Php.Node); err != nil {
			return ops.DeployResult{}, err
		}
	}
	rev := newRevision()
	docroot := projectRoot + "/www"
	prevTarget, hadLink := "", false
	if r, _ := b.exec(ctx, cell, []string{"/usr/bin/readlink", docroot}, execOpts{}); r.Code == 0 {
		prevTarget, hadLink = strings.TrimSpace(string(r.Stdout)), true
	}
	hadDir := !hadLink && b.test(ctx, cell, "-d", docroot)
	var relDir string
	if a.Source != nil {
		relDir = projectRoot + "/.releases/" + a.Service + "/" + rev
		if err := b.fetchSource(ctx, cell, a.Service, relDir, *a.Source); err != nil {
			return ops.DeployResult{}, err
		}
	} else if !hadLink && !hadDir {
		// An empty website gets no placeholder file: the Caddyfile below shows the default page "empty-site"
		// for directory requests without an index, and the owner's own index.* wins as soon as it exists.
		if _, err := b.run(ctx, cell, []string{"/usr/bin/mkdir", "-p", docroot}, asProject); err != nil {
			return ops.DeployResult{}, err
		}
	}
	if err := b.putEmptySite(ctx, cell); err != nil {
		return ops.DeployResult{}, err
	}
	if a.Runtime == "php" {
		var err error
		if phpVer, err = b.phpPool(ctx, cell, a.Env, a.Php, nil); err != nil {
			return ops.DeployResult{}, err
		}
		if a.Php != nil && a.Php.Version != phpMinor(phpVer) {
			return ops.DeployResult{}, ops.Errorf(ops.CodeRuntimeVersionUnavailable, "php %s is not in the node store (the cell has %s)", a.Php.Version, phpVer)
		}
		units = append(units, "php"+phpVer+"-fpm.service")
	}
	caddyfile := defaultpages.WebsiteCaddyfile(ops.WebsiteRoot(docroot, normalizeDocRoot(a.DocumentRoot)), a.Runtime == "php")
	if err := b.putFile(ctx, cell, "/etc/caddy/Caddyfile", []byte(caddyfile), "0644", 0, 0); err != nil {
		return ops.DeployResult{}, err
	}
	// switch the document root
	if relDir != "" {
		if hadDir {
			if _, err := b.run(ctx, cell, []string{"/usr/bin/mv", "-T", docroot, projectRoot + "/.releases/" + a.Service + "/pre-" + rev}, asProject); err != nil {
				return ops.DeployResult{}, err
			}
			prevTarget, hadLink = projectRoot+"/.releases/"+a.Service+"/pre-"+rev, true
		}
		if err := b.relink(ctx, cell, docroot, relDir); err != nil {
			return ops.DeployResult{}, err
		}
	}
	for _, u := range units {
		if _, err := b.run(ctx, cell, []string{"/usr/bin/systemctl", "enable", u}, execOpts{}); err != nil {
			return ops.DeployResult{}, err
		}
		if _, err := b.run(ctx, cell, []string{"/usr/bin/systemctl", "restart", u}, execOpts{}); err != nil {
			return ops.DeployResult{}, err
		}
	}
	port := 80
	ok, observed := b.verify(ctx, in.Config[keyIP], port, hc, b.wait, hc.ObserveSeconds)
	if !ok && relDir != "" && hadLink {
		_ = b.relink(ctx, cell, docroot, prevTarget) // roll back to the previous root
		for _, u := range units {
			_, _ = b.exec(ctx, cell, []string{"/usr/bin/systemctl", "restart", u}, execOpts{})
		}
	}
	m := svcMeta{Kind: "website", Runtime: a.Runtime, Label: a.Label, Port: port, Revision: rev, Units: units,
		HealthPath: hc.Path, HealthCode: hc.ExpectedStatus, StartedAt: time.Now().UTC().Format(time.RFC3339), Php: a.Php, DocRoot: normalizeDocRoot(a.DocumentRoot)}
	if !ok {
		if old, had := b.meta(in, a.Service); had {
			m = old
		}
		if err := b.saveMeta(ctx, cell, a.Service, m); err != nil {
			return ops.DeployResult{}, err
		}
		return ops.DeployResult{Revision: m.Revision, Outcome: "rolled_back", Verified: false, ObservedFor: observed}, nil
	}
	if err := b.saveMeta(ctx, cell, a.Service, m); err != nil {
		return ops.DeployResult{}, err
	}
	return ops.DeployResult{Revision: rev, Outcome: "switched", Verified: true, ObservedFor: observed}, nil
}

// normalizeDocRoot stores "." and "" alike (the web root itself) as "".
func normalizeDocRoot(s string) string {
	if s == "." {
		return ""
	}
	return s
}

// relink atomically points link at target (ln -sfn to a temp name, mv -T).
func (b *Backend) relink(ctx context.Context, cell, link, target string) error {
	tmp := link + ".new"
	if _, err := b.run(ctx, cell, []string{"/usr/bin/ln", "-sfn", target, tmp}, asProject); err != nil {
		return err
	}
	_, err := b.run(ctx, cell, []string{"/usr/bin/mv", "-T", tmp, link}, asProject)
	return err
}

// phpBasePackages is the PHP set of every php website (Debian's current PHP; the extensions of the base set are in it).
var phpBasePackages = []string{"php-fpm", "php-cli", "php-mysql", "php-xml", "php-mbstring", "php-curl", "php-gd", "php-zip", "php-intl"}

// installPhpExtensions refuses what the base cannot do (worker mode) and installs the extensions beyond the base set: one marker per
// package set, so that a repeat deploy or runtime.install does not call apt again.
func (b *Backend) installPhpExtensions(ctx context.Context, cell string, php ops.PhpDeploy) error {
	if php.WorkerMode {
		return notImplemented("php.workerMode (FrankenPHP is not part of the Debian base; php-fpm only)")
	}
	if extra := phpExtraPackages(php.Extensions); len(extra) > 0 {
		return b.apt(ctx, cell, "/var/lib/opennexus/rt-php-ext-"+strings.Join(extra, "+"), extra...)
	}
	return nil
}

// phpInstalledVersion is the PHP minor version Debian installed in the cell (the directory below /etc/php).
func (b *Backend) phpInstalledVersion(ctx context.Context, cell string) (string, error) {
	r, err := b.run(ctx, cell, []string{"/usr/bin/find", "/etc/php", "-mindepth", "1", "-maxdepth", "1", "-type", "d", "-printf", "%f\\n"}, execOpts{})
	if err != nil {
		return "", err
	}
	ver := strings.TrimSpace(strings.Split(strings.TrimSpace(string(r.Stdout)), "\n")[0])
	if ver == "" || strings.ContainsAny(ver, "/ \t") {
		return "", ops.Errorf(ops.CodeBackend, "cannot determine the PHP version")
	}
	return ver, nil
}

// phpPool writes the php-fpm pool (user project, socket for Caddy) and
// returns the PHP version that Debian installed.
func (b *Backend) phpPool(ctx context.Context, cell string, env ops.Env, php *ops.PhpDeploy, conf *ops.PhpConfigSetArgs) (string, error) {
	ver, err := b.phpInstalledVersion(ctx, cell)
	if err != nil {
		return "", err
	}
	var sb strings.Builder
	if conf != nil { // the settings of the last php.config.set win over those of the deploy
		sb.WriteString(phpConfigPool(*conf, ""))
	} else {
		sb.WriteString("[opennexus]\nuser = project\ngroup = project\nlisten = /run/php/opennexus.sock\nlisten.owner = caddy\nlisten.group = caddy\nlisten.mode = 0660\n")
		sb.WriteString("pm = ondemand\npm.max_children = 8\nclear_env = yes\n")
		if php != nil {
			s := php.Settings
			sb.WriteString(phpPoolSettings(s))
		}
	}
	keys := make([]string, 0, len(env.Flat))
	for k := range env.Flat {
		keys = append(keys, k)
	}
	sort.Strings(keys)
	for _, k := range keys {
		v := env.Flat[k]
		if strings.ContainsAny(v, "\"\\$`\n\r\x00") {
			return "", ops.Errorf(ops.CodeArgsInvalid, "env value of %s contains characters PHP-FPM cannot take safely (\" \\ $ ` newline)", k)
		}
		fmt.Fprintf(&sb, "env[%s] = \"%s\"\n", k, v)
	}
	if err := b.putFile(ctx, cell, "/etc/php/"+ver+"/fpm/pool.d/opennexus.conf", []byte(sb.String()), "0600", 0, 0); err != nil {
		return "", err
	}
	return ver, nil
}

// phpPoolSettings are the typed values of a deploy as admin values of the pool (fixed keys; the values were
// validated against the php.config.set allowlist, so no line can be injected).
func phpPoolSettings(s ops.PhpDeploySettings) string {
	flag := func(v bool) string {
		if v {
			return "1"
		}
		return "0"
	}
	var sb strings.Builder
	for _, kv := range [][2]string{
		{"memory_limit", s.MemoryLimit}, {"upload_max_filesize", s.UploadMaxFilesize}, {"post_max_size", s.PostMaxSize},
		{"max_execution_time", strconv.Itoa(s.MaxExecutionTime)}, {"max_input_vars", strconv.Itoa(s.MaxInputVars)},
		{"opcache.enable", flag(s.Opcache.Enabled)}, {"opcache.validate_timestamps", flag(s.Opcache.ValidateTimestamps)},
	} {
		fmt.Fprintf(&sb, "php_admin_value[%s] = %s\n", kv[0], kv[1])
	}
	return sb.String()
}

// phpMinor turns "8.4" or "8.4.15" into "8.4".
func phpMinor(v string) string {
	parts := strings.SplitN(v, ".", 3)
	if len(parts) < 2 {
		return v
	}
	return parts[0] + "." + parts[1]
}

// phpExtraPackages maps allowlisted extensions to Debian packages that the base set does not have (sorted, unique).
// Extensions compiled into php-common (opcache, sodium) and those of the base set need nothing.
func phpExtraPackages(exts []string) []string {
	pkg := map[string]string{
		"bcmath": "php-bcmath", "pgsql": "php-pgsql", "pdo_pgsql": "php-pgsql", "redis": "php-redis",
		"imagick": "php-imagick", "apcu": "php-apcu",
	}
	set := map[string]bool{}
	for _, e := range exts {
		if p, ok := pkg[e]; ok {
			set[p] = true
		}
	}
	out := make([]string, 0, len(set))
	for p := range set {
		out = append(out, p)
	}
	sort.Strings(out)
	return out
}

// ---- Node.js apps ---------------------------------------------------------

func unitName(service string) string { return service + ".service" }

func envFile(env ops.Env) (string, error) {
	keys := make([]string, 0, len(env.Flat))
	for k := range env.Flat {
		keys = append(keys, k)
	}
	sort.Strings(keys)
	var sb strings.Builder
	for _, k := range keys {
		v := env.Flat[k]
		if strings.ContainsAny(v, "\n\r\x00") {
			return "", ops.Errorf(ops.CodeArgsInvalid, "env value of %s must not contain newlines", k)
		}
		v = strings.NewReplacer(`\`, `\\`, `"`, `\"`).Replace(v)
		fmt.Fprintf(&sb, "%s=\"%s\"\n", k, v)
	}
	return sb.String(), nil
}

func unitFile(service, wd string, port int) string {
	return fmt.Sprintf(`[Unit]
Description=OpenNexus workload %s
After=network.target

[Service]
User=project
Group=project
WorkingDirectory=%s
EnvironmentFile=-%s/%s.env
Environment=PORT=%d
Environment=NODE_ENV=production
ExecStart=/usr/bin/npm start --silent
Restart=on-failure
RestartSec=2
NoNewPrivileges=true
PrivateTmp=true
ProtectSystem=full

[Install]
WantedBy=multi-user.target
`, service, wd, envDir, service, port)
}

func (b *Backend) deployNode(ctx context.Context, in instance, a ops.DeployArgs, hc ops.HealthCheck) (ops.DeployResult, error) {
	cell, svc, port := a.Cell, a.Service, *a.Port
	if err := b.ensureBase(ctx, cell); err != nil {
		return ops.DeployResult{}, err
	}
	if err := b.apt(ctx, cell, "/var/lib/opennexus/rt-node", "nodejs", "npm"); err != nil {
		return ops.DeployResult{}, err
	}
	envBody, err := envFile(a.Env)
	if err != nil {
		return ops.DeployResult{}, err
	}
	rev := newRevision()
	base := projectRoot + "/.releases/" + svc
	relDir := base + "/" + rev
	current := base + "/current"
	if err := b.fetchSource(ctx, cell, a.Service, relDir, *a.Source); err != nil {
		return ops.DeployResult{}, err
	}
	if !b.test(ctx, cell, "-f", relDir+"/package.json") {
		return ops.DeployResult{}, ops.Errorf(ops.CodeArgsInvalid, "no package.json in the repository: only Node.js apps are supported for runtime auto")
	}
	install := []string{"/usr/bin/npm", "install", "--ignore-scripts", "--no-audit", "--no-fund"}
	if b.test(ctx, cell, "-f", relDir+"/package-lock.json") {
		install = []string{"/usr/bin/npm", "ci", "--ignore-scripts", "--no-audit", "--no-fund"}
	}
	if _, err := b.run(ctx, cell, install, execOpts{User: projectUID, Group: projectUID, Cwd: relDir, Env: map[string]string{"HOME": "/home/project"}}); err != nil {
		return ops.DeployResult{}, err
	}
	if err := b.putFile(ctx, cell, envDir+"/"+svc+".env", []byte(envBody), "0600", 0, 0); err != nil {
		return ops.DeployResult{}, err
	}
	unit := unitName(svc)
	if err := b.putFile(ctx, cell, "/etc/systemd/system/"+unit, []byte(unitFile(svc, current, port)), "0644", 0, 0); err != nil {
		return ops.DeployResult{}, err
	}
	sc := func(args ...string) error {
		_, err := b.run(ctx, cell, append([]string{"/usr/bin/systemctl"}, args...), execOpts{})
		return err
	}
	if err := sc("daemon-reload"); err != nil {
		return ops.DeployResult{}, err
	}
	prev := ""
	if r, _ := b.exec(ctx, cell, []string{"/usr/bin/readlink", current}, execOpts{}); r.Code == 0 {
		prev = strings.TrimSpace(string(r.Stdout))
	}
	m := svcMeta{Kind: "app", Runtime: "auto", Label: a.Label, Port: port, Revision: rev, Units: []string{unit},
		HealthPath: hc.Path, HealthCode: hc.ExpectedStatus}
	fail := func(observed int) (ops.DeployResult, error) {
		old, had := b.meta(in, svc)
		if had {
			m = old
		}
		if err := b.saveMeta(ctx, cell, svc, m); err != nil {
			return ops.DeployResult{}, err
		}
		return ops.DeployResult{Revision: m.Revision, Outcome: "rolled_back", Verified: false, ObservedFor: observed}, nil
	}
	// 1. candidate next to the live revision (skipped for exclusive volumes)
	if !a.ExclusiveVolume {
		cand := svc + "-cand"
		candPort := 40000 + port%20000
		if candPort == port {
			candPort++
		}
		if err := b.putFile(ctx, cell, "/etc/systemd/system/"+cand+".service", []byte(unitFile(svc, relDir, candPort)), "0644", 0, 0); err != nil {
			return ops.DeployResult{}, err
		}
		if err := sc("daemon-reload"); err != nil {
			return ops.DeployResult{}, err
		}
		_ = sc("start", cand+".service")
		ok, observed := b.verify(ctx, in.Config[keyIP], candPort, hc, b.wait, hc.ObserveSeconds)
		_, _ = b.exec(ctx, cell, []string{"/usr/bin/systemctl", "stop", cand + ".service"}, execOpts{})
		_, _ = b.exec(ctx, cell, []string{"/usr/bin/rm", "-f", "--", "/etc/systemd/system/" + cand + ".service"}, execOpts{})
		_, _ = b.exec(ctx, cell, []string{"/usr/bin/systemctl", "daemon-reload"}, execOpts{})
		if !ok {
			return fail(observed)
		}
	}
	// 2. switch and verify the live port
	if a.ExclusiveVolume {
		_, _ = b.exec(ctx, cell, []string{"/usr/bin/systemctl", "stop", unit}, execOpts{})
	}
	if err := b.relink(ctx, cell, current, relDir); err != nil {
		return ops.DeployResult{}, err
	}
	if err := sc("enable", unit); err != nil {
		return ops.DeployResult{}, err
	}
	if err := sc("restart", unit); err != nil {
		return ops.DeployResult{}, err
	}
	ok, observed := b.verify(ctx, in.Config[keyIP], port, hc, b.wait, 0)
	if !ok {
		if prev != "" {
			_ = b.relink(ctx, cell, current, prev)
			_, _ = b.exec(ctx, cell, []string{"/usr/bin/systemctl", "restart", unit}, execOpts{})
		} else {
			_, _ = b.exec(ctx, cell, []string{"/usr/bin/systemctl", "stop", unit}, execOpts{})
		}
		return fail(observed)
	}
	m.StartedAt = time.Now().UTC().Format(time.RFC3339)
	if err := b.saveMeta(ctx, cell, svc, m); err != nil {
		return ops.DeployResult{}, err
	}
	restarts := b.restarts(ctx, cell, unit)
	return ops.DeployResult{Revision: rev, Outcome: "switched", Verified: true, ObservedFor: hc.ObserveSeconds, Restarts: restarts}, nil
}

// ---- status, logs, lifecycle ----------------------------------------------

func (b *Backend) show(ctx context.Context, cell, unit string) map[string]string {
	r, _ := b.exec(ctx, cell, []string{"/usr/bin/systemctl", "show", "-p", "ActiveState", "-p", "NRestarts", "-p", "ActiveEnterTimestamp", unit}, execOpts{})
	out := map[string]string{}
	for _, l := range strings.Split(string(r.Stdout), "\n") {
		if k, v, ok := strings.Cut(l, "="); ok {
			out[k] = strings.TrimSpace(v)
		}
	}
	return out
}

func (b *Backend) restarts(ctx context.Context, cell, unit string) int {
	n, _ := strconv.Atoi(b.show(ctx, cell, unit)["NRestarts"])
	return n
}

func (b *Backend) service(ctx context.Context, cell, service string) (instance, svcMeta, error) {
	in, err := b.runningCell(ctx, cell)
	if err != nil {
		return in, svcMeta{}, err
	}
	m, ok := b.meta(in, service)
	if !ok {
		return in, m, ops.Errorf(ops.CodeServiceNotFound, "service '%s' not found in cell '%s'", service, cell)
	}
	return in, m, nil
}

// notAStack is the answer for composeService on a service that is not a stack.
func notAStack(service string) error {
	return ops.Errorf(ops.CodeArgsInvalid, "service '%s' is not a stack: composeService does not apply", service)
}

// WorkloadStatus maps systemd state and a quick health probe.
func (b *Backend) WorkloadStatus(ctx context.Context, a ops.ServiceRef) (ops.WorkloadStatus, error) {
	in, m, err := b.service(ctx, a.Cell, a.Service)
	if err != nil {
		return ops.WorkloadStatus{}, err
	}
	if m.Stack != nil {
		return b.stackStatus(ctx, b.stackHandleOf(in, a.Service, m), a.ComposeService)
	}
	if a.ComposeService != "" {
		return ops.WorkloadStatus{}, notAStack(a.Service)
	}
	if m.Image != nil {
		h, err := b.imageHandle(ctx, in, a.Service, m)
		if err != nil {
			return ops.WorkloadStatus{}, err
		}
		return b.imageStatus(ctx, h), nil
	}
	return b.status(ctx, in, a, m), nil
}

func (b *Backend) status(ctx context.Context, in instance, a ops.ServiceRef, m svcMeta) ops.WorkloadStatus {
	st := ops.WorkloadStatus{Service: a.Service, Label: m.Label, Kind: m.Kind, State: "stopped", Health: "unknown", Revision: m.Revision, StartedAt: m.StartedAt}
	main := b.show(ctx, a.Cell, m.Units[0])
	st.Restarts, _ = strconv.Atoi(main["NRestarts"])
	switch main["ActiveState"] {
	case "active":
		st.State = "running"
		if b.probeOnce(ctx, in.Config[keyIP], m.Port, ops.HealthCheck{Path: m.HealthPath, ExpectedStatus: m.HealthCode, TimeoutSeconds: 2}) {
			st.Health = "healthy"
		} else {
			st.Health = "unhealthy"
		}
	case "activating", "reloading":
		st.State = "starting"
	case "failed":
		st.State = "failed"
		st.Health = "unhealthy"
	}
	return st
}

func (b *Backend) systemctl(ctx context.Context, cell string, m svcMeta, verb string) error {
	for _, u := range m.Units {
		if _, err := b.run(ctx, cell, []string{"/usr/bin/systemctl", verb, u}, execOpts{}); err != nil {
			return err
		}
	}
	return nil
}

// WorkloadStart starts the units of a service.
func (b *Backend) WorkloadStart(ctx context.Context, a ops.ServiceRef) (ops.WorkloadStatus, error) {
	return b.lifecycle(ctx, a, "start")
}

// WorkloadStop stops the units of a service.
func (b *Backend) WorkloadStop(ctx context.Context, a ops.ServiceRef) (ops.WorkloadStatus, error) {
	return b.lifecycle(ctx, a, "stop")
}

func (b *Backend) lifecycle(ctx context.Context, a ops.ServiceRef, verb string) (ops.WorkloadStatus, error) {
	in, m, err := b.service(ctx, a.Cell, a.Service)
	if err != nil {
		return ops.WorkloadStatus{}, err
	}
	if m.Stack != nil {
		return b.stackLifecycle(ctx, b.stackHandleOf(in, a.Service, m), a.ComposeService, verb)
	}
	if a.ComposeService != "" {
		return ops.WorkloadStatus{}, notAStack(a.Service)
	}
	if m.Image != nil {
		h, err := b.imageHandle(ctx, in, a.Service, m)
		if err != nil {
			return ops.WorkloadStatus{}, err
		}
		return b.imageLifecycle(ctx, h, verb)
	}
	if err := b.systemctl(ctx, a.Cell, m, verb); err != nil {
		return ops.WorkloadStatus{}, err
	}
	return b.status(ctx, in, a, m), nil
}

// WorkloadRestart restarts; with env the complete environment is replaced
// first (no new revision).
func (b *Backend) WorkloadRestart(ctx context.Context, a ops.RestartArgs) (ops.WorkloadStatus, error) {
	in, m, err := b.service(ctx, a.Cell, a.Service)
	if err != nil {
		return ops.WorkloadStatus{}, err
	}
	if m.Stack != nil {
		return b.stackRestart(ctx, b.stackHandleOf(in, a.Service, m), a)
	}
	if a.ComposeService != "" {
		return ops.WorkloadStatus{}, notAStack(a.Service)
	}
	if m.Image != nil {
		h, err := b.imageHandle(ctx, in, a.Service, m)
		if err != nil {
			return ops.WorkloadStatus{}, err
		}
		return b.imageRestart(ctx, h, a)
	}
	if a.Env != nil {
		switch m.Kind {
		case "app":
			body, err := envFile(*a.Env)
			if err != nil {
				return ops.WorkloadStatus{}, err
			}
			if err := b.putFile(ctx, a.Cell, envDir+"/"+a.Service+".env", []byte(body), "0600", 0, 0); err != nil {
				return ops.WorkloadStatus{}, err
			}
		case "website":
			if m.Runtime == "php" {
				if _, err := b.phpPool(ctx, a.Cell, *a.Env, m.Php, m.PhpConf); err != nil {
					return ops.WorkloadStatus{}, err
				}
			}
		}
	}
	if m.Kind == "website" {
		if a.DocumentRoot != nil {
			m.DocRoot = normalizeDocRoot(*a.DocumentRoot)
		}
		// The Caddyfile and the empty-site pages are rendered again on every restart: a changed documentRoot takes
		// effect, and a cell deployed before the default page existed is healed. (Caddy runs with `admin off`, so
		// the change is applied by the restart of the unit, a second at most.)
		if err := b.putEmptySite(ctx, a.Cell); err != nil {
			return ops.WorkloadStatus{}, err
		}
		cf := defaultpages.WebsiteCaddyfile(ops.WebsiteRoot(projectRoot+"/www", m.DocRoot), m.Runtime == "php")
		if err := b.putFile(ctx, a.Cell, "/etc/caddy/Caddyfile", []byte(cf), "0644", 0, 0); err != nil {
			return ops.WorkloadStatus{}, err
		}
		if a.DocumentRoot != nil {
			if err := b.saveMeta(ctx, a.Cell, a.Service, m); err != nil {
				return ops.WorkloadStatus{}, err
			}
		}
	} else if a.DocumentRoot != nil {
		return ops.WorkloadStatus{}, ops.Errorf(ops.CodeOpInvalid, "documentRoot is only allowed for websites")
	}
	if err := b.systemctl(ctx, a.Cell, m, "restart"); err != nil {
		return ops.WorkloadStatus{}, err
	}
	return b.status(ctx, in, ops.ServiceRef{Cell: a.Cell, Service: a.Service}, m), nil
}

// WorkloadLogs reads the journal of the service's main unit.
func (b *Backend) WorkloadLogs(ctx context.Context, a ops.LogsArgs) (ops.LogsResult, error) {
	in, m, err := b.service(ctx, a.Cell, a.Service)
	if err != nil {
		return ops.LogsResult{}, err
	}
	if m.Stack != nil {
		return b.stackLogs(ctx, b.stackHandleOf(in, a.Service, m), a.ComposeService, a.Lines)
	}
	if a.ComposeService != "" {
		return ops.LogsResult{}, notAStack(a.Service)
	}
	if m.Image != nil {
		h, err := b.imageHandle(ctx, in, a.Service, m)
		if err != nil {
			return ops.LogsResult{}, err
		}
		return b.imageLogs(ctx, h, a.Lines)
	}
	r, err := b.run(ctx, a.Cell, []string{"/usr/bin/journalctl", "-u", m.Units[0], "-n", strconv.Itoa(a.Lines), "-o", "json", "--no-pager"}, execOpts{})
	if err != nil {
		return ops.LogsResult{}, err
	}
	return ops.LogsResult{Lines: parseJournal(r.Stdout)}, nil
}

// parseJournal turns `journalctl -o json` (one object per line) into log lines.
func parseJournal(data []byte) []ops.LogLine {
	lines := []ops.LogLine{}
	for _, l := range strings.Split(string(data), "\n") {
		if strings.TrimSpace(l) == "" {
			continue
		}
		var e struct {
			TS       string          `json:"__REALTIME_TIMESTAMP"`
			Message  json.RawMessage `json:"MESSAGE"`
			Priority string          `json:"PRIORITY"`
		}
		if json.Unmarshal([]byte(l), &e) != nil {
			continue
		}
		text := ""
		if json.Unmarshal(e.Message, &text) != nil { // binary messages come as byte arrays
			var bs []byte
			var ints []int
			if json.Unmarshal(e.Message, &ints) == nil {
				for _, i := range ints {
					bs = append(bs, byte(i))
				}
			}
			text = string(bs)
		}
		us, _ := strconv.ParseInt(e.TS, 10, 64)
		stream := "stdout"
		if p, _ := strconv.Atoi(e.Priority); e.Priority != "" && p <= 3 {
			stream = "stderr"
		}
		lines = append(lines, ops.LogLine{Time: time.UnixMicro(us).UTC().Format(time.RFC3339Nano), Stream: stream, Text: text})
	}
	return lines
}

// WorkloadDelete stops and removes a service; purgeData also removes its files.
func (b *Backend) WorkloadDelete(ctx context.Context, a ops.WorkloadDeleteArgs) (ops.Empty, error) {
	in, m, err := b.service(ctx, a.Cell, a.Service)
	if err != nil {
		return ops.Empty{}, err
	}
	if m.Stack != nil {
		return ops.Empty{}, b.stackDelete(ctx, b.stackHandleOf(in, a.Service, m), a.ComposeService, a.PurgeData)
	}
	if a.ComposeService != "" {
		return ops.Empty{}, notAStack(a.Service)
	}
	if m.Image != nil {
		h, err := b.imageHandle(ctx, in, a.Service, m)
		if err != nil {
			return ops.Empty{}, err
		}
		return ops.Empty{}, b.imageDelete(ctx, h, a.PurgeData)
	}
	for _, u := range m.Units {
		_, _ = b.exec(ctx, a.Cell, []string{"/usr/bin/systemctl", "disable", "--now", u}, execOpts{})
	}
	if m.Kind == "app" {
		for _, p := range []string{"/etc/systemd/system/" + unitName(a.Service), envDir + "/" + a.Service + ".env"} {
			_, _ = b.exec(ctx, a.Cell, []string{"/usr/bin/rm", "-f", "--", p}, execOpts{})
		}
		_, _ = b.exec(ctx, a.Cell, []string{"/usr/bin/systemctl", "daemon-reload"}, execOpts{})
	}
	if a.PurgeData {
		paths := []string{projectRoot + "/.releases/" + a.Service}
		if m.Kind == "website" {
			paths = append(paths, projectRoot+"/www")
		}
		if m.Runtime == "binary" {
			paths = append(paths, dataRoot+"/"+a.Service) // the persistent data directory of a binary app
		}
		for _, p := range paths {
			if _, err := b.run(ctx, a.Cell, []string{"/usr/bin/rm", "-rf", "--", p}, asProject); err != nil {
				return ops.Empty{}, err
			}
		}
	}
	// the deploy key of a private repository goes with the service (ADR-0031); the control plane asks git.key.delete as well, so a
	// failure here must not keep the service alive
	if err := b.gitKeyStore(a.Cell).Delete(a.Service); err != nil {
		slog.Error("the deploy key of a deleted service could not be removed", "cell", a.Cell, "service", a.Service, "err", err)
	}
	return ops.Empty{}, b.patchConfig(ctx, a.Cell, map[string]string{svcKey(a.Service): ""})
}
