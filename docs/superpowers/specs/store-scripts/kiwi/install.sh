#!/bin/sh
# KIWI — OpenNexus Erstinstallation (idempotent, POSIX sh, max 64 KiB)
# Reihenfolge (Vorgabe des KIWI-Betreibers, KEIN git clone des Bundles zuerst):
#   1. composer create-project symfony/skeleton   2. VCS-Repository + Bundle in die composer.json   3. composer install
#   4. Bundle registrieren   5. Kommandos des Bundles entdecken (php bin/console list core) und nutzen:
#      core:setup → core:install → core:base-install → core:npm-install → npm install + build → core:admin-create
# REPO_KIND=site (versteckte Eingabe, Standard bundle): das Repository ist eine fertige Website (bin/console), dann wird geklont.
# Läuft als unprivilegierter User "project" in der Kunden-Zelle (Store-Vorlage mit Stack: Website PHP 8.4 mit Node.js 22 + MariaDB).
# DATABASE_URL und APP_URL setzt OpenNexus selbst (aus dem Datenbank-Dienst und der Adresse der Website), niemand tippt sie ein.
# Der Datenbank-Host ist 127.0.0.1: Datenbank und Website teilen sich die Zelle, der Dienst lauscht nur lokal (ADR-0024).
# Anpassungen von OpenNexus gegenüber der Lieferung des KIWI-Teams sind mit "OpenNexus:" markiert (siehe docs/store/kiwi-entwickler-anleitung.md, Abschnitt 8).
#
# Wünsche an die Bundle-Entwickler (je Punkt gibt es unten einen funktionierenden Ersatz; Liste auch in der Entwickler-Anleitung, Abschnitt 8):
# TODO Bundle-Entwickler (1): core:admin-create nicht interaktiv: --email=<mail> --password-env=ADMIN_PASSWORD --if-not-exists
#   (Exit 0, wenn es den Benutzer schon gibt). Heute: Passwort per stdin, "schon vorhanden" wird am Text erkannt.
# TODO Bundle-Entwickler (2): core:setup und core:install lesen DATABASE_URL direkt aus der Umgebung (oder --database-url=...) und
#   ohne Rückfragen per stdin. Heute: DATABASE_URL wird zerlegt und per stdin an core:setup gegeben.
# TODO Bundle-Entwickler (3): core:status (Exit 0 = Core installiert, 1 = leer, 2 = Datenbank nicht erreichbar) und core:install
#   --if-not-installed. Heute prüft dieses Skript die Tabelle core_option selbst.
# TODO Bundle-Entwickler (4): core:health (Exit 0 = Datenbank, Schema, CoreOptions in Ordnung) für den Healthcheck. Heute: PDO + Dateien.
# TODO Bundle-Entwickler (5): Flex-Recipe, das das Bundle registriert und die Mindestkonfiguration anlegt (siehe register_bundle).
# TODO Bundle-Entwickler (6): core:build, das core:npm-install + npm install + npm run build in einem Schritt macht (mit Exit-Code).
# TODO Bundle-Entwickler (7): CoreInstallCommand::execute() gibt im Erfolgsfall "return true" zurück (= Exit-Code 1) und im Fehlerfall
#   "return false"; richtig: return Command::SUCCESS bzw. Command::FAILURE. Heute: das Skript prüft core_option und JWT-Schlüssel selbst.
set -eu

: "${GITHUB_TOKEN:?GITHUB_TOKEN fehlt}"
: "${REPO_URL:?REPO_URL fehlt}"
: "${DATABASE_URL:?DATABASE_URL fehlt (legt OpenNexus an, wenn die Datenbank zum Stack gehört)}"
: "${ADMIN_EMAIL:?ADMIN_EMAIL fehlt}"
: "${ADMIN_PASSWORD:?ADMIN_PASSWORD fehlt}"

# ---COMMON-BEGIN--- (identisch in install.sh und update.sh)
REF="${REPO_REF:-main}"
REPO_KIND="${REPO_KIND:-bundle}"
ROOT=/srv/project
DOCROOT_NAME="${DOCROOT_NAME:-public}"
COMPOSER_PHAR="$ROOT/composer.phar"
export COMPOSER_HOME="$ROOT/.composer"
export COMPOSER_NO_INTERACTION=1
export COMPOSER_MEMORY_LIMIT="${COMPOSER_MEMORY_LIMIT:-512M}"
export APP_ENV="${APP_ENV:-prod}"
export APP_DEBUG="${APP_DEBUG:-0}"
# DATABASE_URL für php-Parse / Console
export DATABASE_URL

# --- helpers (inline; Spiegel von lib.sh) ---
die() { echo "$1" >&2; exit 1; }
require_cmd() { command -v "$1" >/dev/null 2>&1 || die "Befehl fehlt: $1"; }

# OpenNexus: "$" wird mit maskiert, sonst wertet Symfony Dotenv $VAR und $(befehl) in doppelten Anführungszeichen aus (MAILER_DSN mit "$" im Passwort).
env_set() {
	_key=$1; _val=$2; _file=$3
	touch "$_file"
	grep -v "^${_key}=" "$_file" >"${_file}.new" || true
	_esc=$(printf '%s' "$_val" | sed 's/\\/\\\\/g; s/"/\\"/g; s/\$/\\$/g')
	printf '%s="%s"\n' "$_key" "$_esc" >>"${_file}.new"
	mv "${_file}.new" "$_file"
}
env_set_if_missing() {
	_key=$1; _val=$2; _file=$3
	touch "$_file"
	grep -q "^${_key}=" "$_file" 2>/dev/null && return 0
	env_set "$_key" "$_val" "$_file"
}

# OpenNexus: Das Token liegt nur während des Laufs auf der Platte (auth.json), danach nie mehr (auch nicht nach einem Fehler).
trap 'rm -f "$COMPOSER_HOME/auth.json" "$ROOT/.gh.json" "$ROOT/.cmds.json" "$ROOT/.clone.err"; rm -rf "$ROOT/src.tmp"' EXIT

# OpenNexus: sagt, WARUM git clone scheiterte (git-Meldung ohne Token), statt nur "fehlgeschlagen" (nur REPO_KIND=site)
clone_failed() {
	_e=$(sed "s#x-access-token:[^@]*@#x-access-token:***@#g" "$ROOT/.clone.err" 2>/dev/null | tail -n 3)
	rm -f "$ROOT/.clone.err"
	case "$_e" in
	*"not found"*|*"Repository not found"*) _why="Repository nicht gefunden oder kein Leserecht: Token braucht Contents: Read auf $REPO_URL (bei Organisationen ggf. erst vom Org-Admin freigeben lassen)" ;;
	*"Authentication failed"*|*"Invalid username or password"*|*"403"*) _why="Token ungültig, abgelaufen oder ohne Rechte" ;;
	*"Could not resolve host"*|*"Failed to connect"*|*"timed out"*) _why="github.com nicht erreichbar: Netzfreigabe github.com:443 prüfen" ;;
	*"Remote branch"*|*"not found in upstream"*) _why="Version/Zweig $REF gibt es im Repository nicht" ;;
	*) _why="git clone fehlgeschlagen" ;;
	esac
	printf '%s\n%s\n' "$_why" "$_e" >&2
	exit 1
}
require_cmd php
require_cmd curl

# OpenNexus: nur https://github.com/<org>/<repo>; sonst entsteht eine kaputte URL (und ein Token in falscher Umgebung).
case "$REPO_URL" in
https://github.com/*/*) ;;
*) die "REPO_URL muss https://github.com/<org>/<repo> sein (ohne Zugangsdaten)" ;;
esac
case "$REPO_URL" in
*@*) die "REPO_URL darf keine Zugangsdaten enthalten" ;;
esac
case "$REPO_KIND" in
bundle|site) ;;
*) die "REPO_KIND muss bundle oder site sein" ;;
esac
SLUG=${REPO_URL#https://github.com/}; SLUG=${SLUG%/}; SLUG=${SLUG%.git}
[ "$REPO_KIND" = site ] && require_cmd git

# OpenNexus: verständliche Meldung statt eines späten composer-Fehlers (Stack: PHP 8.4 mit diesen Erweiterungen).
php -r 'exit(PHP_VERSION_ID >= 80400 ? 0 : 1);' || die "PHP 8.4 oder neuer nötig (Website des Stacks prüfen)"
for _ext in ctype iconv mbstring openssl pdo pdo_mysql json tokenizer xml dom simplexml fileinfo intl imagick sodium curl zip; do
	php -m | grep -qix "$_ext" || die "PHP-Erweiterung fehlt: $_ext (Website des Stacks prüfen)"
done

# Composer.phar + GitHub-OAuth (privates Repository).
# OpenNexus: COMPOSER_GITHUB_TOKEN (optional) gilt nur für Composer und die GitHub-API, wenn das Bundle einem anderen Besitzer gehört.
BTOKEN="${COMPOSER_GITHUB_TOKEN:-$GITHUB_TOKEN}"
mkdir -p "$COMPOSER_HOME"
# (umask nur hier: die übrigen Dateien müssen für den Webserver lesbar bleiben)
(umask 077; printf '{"github-oauth":{"github.com":"%s"}}\n' "$BTOKEN" >"$COMPOSER_HOME/auth.json")
[ -f "$COMPOSER_PHAR" ] || curl -fsSL -o "$COMPOSER_PHAR" \
	https://getcomposer.org/download/latest-stable/composer.phar \
	|| die "composer.phar Download fehlgeschlagen: getcomposer.org:443 freigeben"

# GitHub-API lesen. Das Token geht über stdin (curl -K -), nie in die Argumente. $1 = Pfad, $2 = Zieldatei, $3 = Accept; Ausgabe: HTTP-Status
gh_get() {
	_o=$(printf 'header = "Authorization: Bearer %s"\n' "$BTOKEN" \
		| curl -sS -K - -o "$2" -w '%{http_code}' --max-time 30 -H "Accept: ${3:-application/vnd.github+json}" "https://api.github.com/$1" 2>/dev/null) || true
	echo "${_o:-000}"
}
gh_why() {
	case "$1" in
	401) echo "Token ungültig oder abgelaufen" ;;
	403) echo "Token ohne Recht (Organisation: Token vom Owner freigeben lassen) oder Rate-Limit" ;;
	404) echo "Repository $SLUG nicht gefunden oder für das Token nicht sichtbar (Contents: Read auf dieses Repository)" ;;
	000) echo "api.github.com:443 nicht erreichbar (Netzfreigabe prüfen)" ;;
	*) echo "GitHub-API antwortete mit $1" ;;
	esac
}
json_field() { php -r '$j = json_decode((string) @file_get_contents($argv[1]), true); $v = $j; foreach (explode(".", $argv[2]) as $k) { $v = is_array($v) ? ($v[$k] ?? null) : null; } echo is_string($v) ? $v : "";' "$1" "$2"; }

# Tag (v1.2.0) oder Zweig (dev-main) als Version des Pakets; ohne API-Antwort entscheidet die Schreibweise
ref_constraint() {
	_c=$(gh_get "repos/$SLUG/git/ref/tags/$REF" /dev/null)
	if [ "$_c" = 200 ]; then CONS=$REF; return; fi
	_c=$(gh_get "repos/$SLUG/branches/$REF" /dev/null)
	if [ "$_c" = 200 ]; then CONS="dev-$REF"; return; fi
	case "$REF" in
	v[0-9]*|[0-9]*) CONS=$REF ;;
	*) CONS="dev-$REF" ;;
	esac
}

# Bundle als Symfony-Anwendung aufbauen. Reihenfolge laut KIWI-Betreiber, KEIN git clone des Bundles:
#   1. composer create-project symfony/skeleton   2. VCS-Repository + require in der composer.json   3. composer install (bei Update: update nur des Bundles)
#   4. Bundle registrieren, falls Flex das nicht tat   5. danach die Kommandos des Bundles (core:*)
# $1 = Zielbaum (bei Update: Kopie der Live-Version), $2 = install | update
build_host_app() {
	_app=$1; _mode=${2:-install}
	# Version, Paketname und Symfony-Linie kommen aus der composer.json des Bundles (GitHub-API); Eingaben BUNDLE_PACKAGE / SYMFONY_VERSION gehen vor
	echo "==> composer.json des Bundles lesen ($SLUG@$REF)"
	_code=$(gh_get "repos/$SLUG/contents/composer.json?ref=$REF" "$ROOT/.gh.json" application/vnd.github.raw)
	BUNDLE_NAME="${BUNDLE_PACKAGE:-}"
	_sf=""
	if [ "$_code" = 200 ]; then
		[ -n "$BUNDLE_NAME" ] || BUNDLE_NAME=$(json_field "$ROOT/.gh.json" name)
		_sf=$(json_field "$ROOT/.gh.json" require.symfony/framework-bundle)
		[ -n "$_sf" ] || _sf=$(json_field "$ROOT/.gh.json" require.symfony/http-kernel)
	elif [ -n "$BUNDLE_NAME" ]; then
		echo "Hinweis: composer.json nicht lesbar ($(gh_why "$_code")) — es gelten BUNDLE_PACKAGE und SYMFONY_VERSION"
	else
		die "composer.json des Bundles nicht lesbar: $(gh_why "$_code")"
	fi
	rm -f "$ROOT/.gh.json"
	[ -n "$BUNDLE_NAME" ] || die "Paketname des Bundles unbekannt (composer.json ohne name; Eingabe BUNDLE_PACKAGE setzen)"
	case "$BUNDLE_NAME" in */*) ;; *) die "BUNDLE_PACKAGE muss <vendor>/<paket> sein" ;; esac
	ref_constraint
	if [ -n "${SYMFONY_VERSION:-}" ]; then
		case "$SYMFONY_VERSION" in *\**) _skel=$SYMFONY_VERSION ;; *) _skel="$SYMFONY_VERSION.*" ;; esac
	else
		_major=$(printf '%s' "$_sf" | sed -n 's/^[^0-9]*\([0-9][0-9]*\).*/\1/p')
		_skel="${_major:-8}.*"
	fi
	if [ ! -f "$_app/composer.json" ]; then
		echo "==> composer create-project symfony/skeleton:$_skel"
		php "$COMPOSER_PHAR" create-project "symfony/skeleton:$_skel" "$_app" --no-interaction --no-progress --no-scripts \
			|| die "composer create-project symfony/skeleton fehlgeschlagen: repo.packagist.org:443, github.com:443 freigeben (SYMFONY_VERSION prüfen)"
	fi
	cd "$_app"
	php "$COMPOSER_PHAR" config --no-plugins allow-plugins.symfony/flex true >/dev/null 2>&1 || true
	php "$COMPOSER_PHAR" config repositories.opennexus-bundle vcs "$REPO_URL" || die "composer config fehlgeschlagen"
	echo "==> composer.json: $BUNDLE_NAME:$CONS (VCS $REPO_URL)"
	php "$COMPOSER_PHAR" require "$BUNDLE_NAME:$CONS" --no-update --no-interaction --no-scripts \
		|| die "Bundle $BUNDLE_NAME konnte nicht in composer.json eingetragen werden"
	# --no-scripts: die Auto-Scripts (cache:clear) brauchen das registrierte Bundle und die .env.local; sie laufen danach
	if [ "$_mode" = update ]; then
		echo "==> composer update $BUNDLE_NAME"
		php "$COMPOSER_PHAR" update "$BUNDLE_NAME" --with-all-dependencies --no-interaction --no-progress --no-scripts --optimize-autoloader \
			|| die "composer update $BUNDLE_NAME fehlgeschlagen (GITHUB_TOKEN: Contents:read auf das Bundle-Repository; REPO_REF prüfen)"
	else
		echo "==> composer install"
		rm -f composer.lock
		php "$COMPOSER_PHAR" install --no-interaction --no-progress --no-scripts --optimize-autoloader \
			|| die "composer install mit $BUNDLE_NAME fehlgeschlagen (GITHUB_TOKEN: Contents:read auf das Bundle-Repository; REPO_REF prüfen)"
	fi
	register_bundle "$_app" "$BUNDLE_NAME"
}

# Trägt die Bundle-Klasse in config/bundles.php ein, falls Flex (Recipe) das nicht getan hat.
# TODO Bundle-Entwickler: Flex-Recipe (oder Symfony-Bundle-Konfiguration per Prepend) mitliefern, das die Bundle-Klasse registriert
# UND die Mindestkonfiguration anlegt (doctrine, security/Firewall, lexik_jwt, nelmio_cors, Routen); sonst muss dieses Skript raten.
register_bundle() {
	php -r '
$app = $argv[1]; $pkg = $argv[2];
$dir = "$app/vendor/$pkg/src";
$class = null;
foreach (glob("$dir/*Bundle.php") ?: [] as $f) {
	$s = (string) file_get_contents($f);
	if (preg_match("/^namespace\s+([^;]+);/m", $s, $ns) && preg_match("/^(?:final\s+|abstract\s+)?class\s+(\w+Bundle)\b/m", $s, $c)) { $class = $ns[1] . "\\" . $c[1]; break; }
}
if ($class === null) { fwrite(STDERR, "Bundle-Klasse nicht gefunden (src/*Bundle.php)\n"); exit(1); }
$file = "$app/config/bundles.php";
$body = (string) file_get_contents($file);
if (str_contains($body, $class . "::class")) { exit(0); }
$line = "    \\" . $class . "::class => [\"all\" => true],\n";
$new = preg_replace("/\n\];\s*$/", "\n" . rtrim($line, "\n") . "\n];\n", $body, 1, $n);
if ($n !== 1) { fwrite(STDERR, "config/bundles.php nicht lesbar\n"); exit(1); }
file_put_contents($file, $new);
' "$1" "$2" || die "Bundle konnte nicht registriert werden (config/bundles.php): Rückfrage an das KIWI-Team"
}

# Kommandos des Bundles entdecken (nach composer install, im Projekt): welche core:* gibt es, welche Optionen haben sie
discover_core() {
	php bin/console list core --format=json --no-ansi >"$ROOT/.cmds.json" 2>/dev/null \
		|| die "bin/console list schlägt fehl: Bundle nicht registriert oder Konfiguration unvollständig (php bin/console list --no-ansi)"
	CORE_CMDS=$(php -r '$j = json_decode((string) file_get_contents($argv[1]), true); foreach (($j["commands"] ?? []) as $c) { echo $c["name"], "\n"; }' "$ROOT/.cmds.json")
	[ -n "$CORE_CMDS" ] || die "Das Bundle bringt keine Kommandos im Namensraum core: (php bin/console list core). Rückfrage an das KIWI-Team"
	echo "Kommandos des Bundles: $(printf '%s' "$CORE_CMDS" | tr '\n' ' ')"
}
has_cmd() { printf '%s\n' "$CORE_CMDS" | grep -qx "$1"; }
has_opt() { php bin/console help "$1" --format=json --no-ansi 2>/dev/null | php -r '$j = json_decode(stream_get_contents(STDIN), true); exit(isset($j["definition"]["options"][$argv[1]]) ? 0 : 1);' "$2"; }

# OpenNexus: Zustand der Datenbank: 0 = Core ist installiert (Tabelle core_option), 1 = leer, 2 = nicht erreichbar (später nochmal),
# 3 = Zugang/Datenbank falsch oder Host nicht auflösbar (nochmal probieren hilft nicht). Die Meldung (ohne Passwort) geht auf stdout.
# (Ersetzt "bin/console dbal:run-sql": den Befehl gibt es mit DBAL 4 nicht mehr, und ein Verbindungsfehler wurde als "leer" gelesen.)
db_probe() {
	php -r '
$p = parse_url((string) getenv("DATABASE_URL"));
if (!is_array($p) || !isset($p["host"])) { echo "DATABASE_URL nicht lesbar"; exit(3); }
$dsn = sprintf("mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4", $p["host"], $p["port"] ?? 3306, ltrim($p["path"] ?? "", "/"));
try { $pdo = new PDO($dsn, rawurldecode($p["user"] ?? ""), rawurldecode($p["pass"] ?? ""), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]); }
catch (Throwable $e) {
	$m = preg_replace("/\s+/", " ", $e->getMessage());
	$c = (string) $e->getCode();
	if (preg_match("/getaddrinfo|Name or service|resolve/i", $m)) { echo $m, " (Host \"", $p["host"], "\" nicht auflösbar: in der Zelle 127.0.0.1 nehmen)"; exit(3); }
	echo $m;
	exit(preg_match("/\[(1044|1045|1049)\]/", $m) || in_array($c, ["1044", "1045", "1049"], true) ? 3 : 2);
}
try { $pdo->query("SELECT 1 FROM core_option LIMIT 1"); exit(0); } catch (Throwable $e) { exit(1); }
'
}
# Wartet bis zu 60 s auf die Datenbank (sie startet u. U. gerade noch), mit klarer Ausgabe je Versuch.
wait_db() {
	_t=$(php -r '$p = parse_url((string) getenv("DATABASE_URL")); echo ($p["host"] ?? "?"), ":", ($p["port"] ?? 3306), "/", ltrim($p["path"] ?? "", "/"), " als ", rawurldecode($p["user"] ?? "?");')
	echo "==> Datenbank prüfen: $_t"
	_i=0
	while :; do
		_rc=0
		_msg=$(db_probe) || _rc=$?
		case "$_rc" in
		0|1) DB_STATE=$_rc; return 0 ;;
		3) die "Datenbank nicht nutzbar: $_msg. DATABASE_URL prüfen (Host, Zugang, Datenbankname)" ;;
		esac
		_i=$((_i + 1))
		[ "$_i" -ge 30 ] && die "Datenbank nicht erreichbar nach 60 s: $_msg. DATABASE_URL prüfen (Host, Zugang, Datenbankname)"
		echo "Datenbank noch nicht erreichbar (Versuch $_i/30): $_msg — warte 2 s"
		sleep 2
	done
}

# Node-Build der Assets (Encore). OpenNexus: Node.js 22 bringt der Stack mit (Website-Option node).
build_assets() {
	_why=$1
	if command -v npm >/dev/null 2>&1; then
		command -v node >/dev/null 2>&1 && node -e 'const [a,b]=process.versions.node.split(".").map(Number); process.exit(a>22||(a===22&&b>=18)?0:1)' \
			|| die "Node.js 22.18 oder neuer nötig (Encore): Stack der Vorlage prüfen"
		echo "==> npm install + build"
		# OpenNexus: npm 10 stürzt nach core:base-install/core:npm-install (Peer-Konflikte, halbes node_modules) manchmal ab
		# ("Cannot read properties of null (reading 'edgesOut')"). Zweiter Versuch mit frischem node_modules und
		# --legacy-peer-deps; scheitert auch der, steht die echte npm-Meldung im Protokoll (nicht pauschal "Netzwerk").
		if ! npm install --no-audit --no-fund; then
			echo "Hinweis: npm install fehlgeschlagen, zweiter Versuch mit frischem node_modules und --legacy-peer-deps"
			rm -rf node_modules package-lock.json
			npm install --no-audit --no-fund --legacy-peer-deps \
				|| die "npm install fehlgeschlagen (Meldung oben; bei ECONNREFUSED/ETIMEDOUT/ENOTFOUND: registry.npmjs.org:443 freigeben)"
		fi
		npm install sass-loader sass --save-dev --no-audit --no-fund --legacy-peer-deps 2>/dev/null || true
		npm run build || die "npm run build fehlgeschlagen"
	elif [ "${BUILD_ASSETS:-0}" = "1" ]; then
		die "BUILD_ASSETS=1 gesetzt, aber npm/node fehlt in der Zelle"
	elif [ ! -d public/build ] || [ -z "$(ls -A public/build 2>/dev/null || true)" ]; then
		die "public/build fehlt und kein npm in der Zelle — Node bereitstellen oder Release mit public/build taggen"
	else
		echo "npm nicht vorhanden — vorgebautes public/build wird verwendet"
	fi
}

# .env.local (OpenNexus-Secrets; überschreibt .env zur Laufzeit) im Baum $1
write_env_local() {
	ENVF="$1/.env.local"
	touch "$ENVF"
	env_set DATABASE_URL "$DATABASE_URL" "$ENVF"
	env_set APP_ENV "$APP_ENV" "$ENVF"
	env_set APP_DEBUG "$APP_DEBUG" "$ENVF"
	if [ -n "${APP_URL:-}" ]; then
		env_set DEFAULT_URI "$APP_URL" "$ENVF"
	elif [ -n "${DEFAULT_URI:-}" ]; then
		env_set DEFAULT_URI "$DEFAULT_URI" "$ENVF"
	fi
	if [ -n "${MAILER_DSN:-}" ]; then
		env_set MAILER_DSN "$MAILER_DSN" "$ENVF"
	else
		env_set_if_missing MAILER_DSN "null://null" "$ENVF"
	fi
	[ -n "${CORS_ALLOW_ORIGIN:-}" ] && env_set CORS_ALLOW_ORIGIN "$CORS_ALLOW_ORIGIN" "$ENVF"
	if [ -n "${AI_API_KEY:-}" ]; then
		env_set AI_API_KEY "$AI_API_KEY" "$ENVF"
		[ -n "${AI_PROVIDER:-}" ] && env_set AI_PROVIDER "$AI_PROVIDER" "$ENVF"
		[ -n "${AI_MODEL:-}" ] && env_set AI_MODEL "$AI_MODEL" "$ENVF"
	fi
	grep -q '^APP_SECRET=.\+' "$ENVF" 2>/dev/null \
		|| env_set APP_SECRET "$(php -r 'echo bin2hex(random_bytes(16));')" "$ENVF"
	grep -q '^JWT_PASSPHRASE=.\+' "$ENVF" 2>/dev/null \
		|| env_set JWT_PASSPHRASE "$(php -r 'echo bin2hex(random_bytes(32));')" "$ENVF"
	return 0
}

# Zustand der Live-Version (Secrets, JWT, Medien) in den Baum $1 übernehmen
carry_state() {
	[ -d "$ROOT/www" ] || return 0
	[ -f "$ROOT/www/.env.local" ] && cp "$ROOT/www/.env.local" "$1/.env.local"
	for _d in config/jwt public/media var/share; do
		if [ -d "$ROOT/www/$_d" ]; then
			mkdir -p "$1/$_d"
			cp -a "$ROOT/www/$_d/." "$1/$_d/" 2>/dev/null || true
		fi
	done
	return 0
}
# ---COMMON-END---

# Staging: der neue Baum entsteht in www.tmp, die alte Version bleibt bis zum Umschalten liegen
rm -rf "$ROOT/www.tmp" "$ROOT/src.tmp"

if [ "$REPO_KIND" = site ]; then
	# Fertige Website (bin/console im Repository): der Klon ist die Anwendung
	git clone --depth 1 --branch "$REF" \
		"https://x-access-token:${GITHUB_TOKEN}@${REPO_URL#https://}" \
		"$ROOT/src.tmp" >/dev/null 2>"$ROOT/.clone.err" \
		|| clone_failed
	git -C "$ROOT/src.tmp" remote set-url origin "$REPO_URL"
	[ -f "$ROOT/src.tmp/bin/console" ] || die "REPO_KIND=site, aber das Repository hat kein bin/console (für ein Bundle REPO_KIND=bundle)"
	mv "$ROOT/src.tmp" "$ROOT/www.tmp"
	cd "$ROOT/www.tmp"
	php "$COMPOSER_PHAR" install --no-dev --optimize-autoloader --no-progress --prefer-dist \
		|| die "composer install fehlgeschlagen (GITHUB_TOKEN braucht Contents:read auf das Repository und das Bundle; bei anderem Besitzer COMPOSER_GITHUB_TOKEN setzen)"
else
	build_host_app "$ROOT/www.tmp" install
fi
carry_state "$ROOT/www.tmp"
cd "$ROOT/www.tmp"
write_env_local "$ROOT/www.tmp"

mkdir -p var/cache var/log var/share public/media public/bundles config/jwt \
	templates/components templates/sections templates/pages templates/default templates/error_success \
	src/Twig/Components src/Twig/Sections

# Auto-Scripts des Skeletts (cache:clear, assets:install): erst jetzt, mit registriertem Bundle und .env.local; ein Fehler hier ist nicht fatal,
# die Kommandos des Bundles unten melden einen echten Konfigurationsfehler selbst
php "$COMPOSER_PHAR" run-script auto-scripts --no-interaction >/dev/null 2>&1 || echo "Hinweis: composer auto-scripts melden einen Fehler (wird unten von den Bundle-Kommandos genauer gemeldet)"

discover_core

# Bereits installiert? (Re-Lauf idempotent). Wartet bis zu 60 s auf die Datenbank.
wait_db
if [ "$DB_STATE" -eq 0 ]; then
	FRESH=0
	echo "Bestehende Core-Installation erkannt — setup/install/base überspringen, Admin/NPM nachziehen"
else
	FRESH=1
fi

# =============================================================================
# Core-Installationskette (Kommandos des Bundles, oben entdeckt)
#   1. core:setup          DB in .env + Verzeichnisse
#   2. core:install        DB anlegen, Schema, CoreOptions, JWT
#   3. core:base-install   Basis-Assets/Templates/Src aus Bundle (+ npm install)
#   4. core:npm-install    package.json Bundle ↔ Projekt mergen
#   5. npm install/build   Production-Assets
#   6. core:admin-create   Super-Admin
# Fehlt ein Kommando, das nur Komfort ist (setup, base-install, npm-install), wird es mit Hinweis übersprungen;
# fehlt core:install oder core:admin-create, bricht die Installation mit der Liste der vorhandenen Kommandos ab.
# =============================================================================
core_optional() {
	_c=$1; shift
	if has_cmd "$_c"; then
		echo "==> $_c"
		"$@" || die "$_c fehlgeschlagen"
	else
		echo "Hinweis: Das Bundle hat kein Kommando $_c — übersprungen"
	fi
}

if [ "$FRESH" -eq 1 ]; then
	# (1) TODO Bundle-Entwickler: core:setup soll DATABASE_URL aus der Umgebung lesen. Bis dahin: Zugang per stdin, aus DATABASE_URL zerlegt.
	if has_cmd core:setup; then
		echo "==> core:setup"
		php -r '
$p = parse_url((string) getenv("DATABASE_URL"));
echo ($p["host"] ?? "127.0.0.1"), "\n", (string)($p["port"] ?? 3306), "\n", ltrim($p["path"] ?? "/", "/"), "\n", rawurldecode($p["user"] ?? ""), "\n", rawurldecode($p["pass"] ?? ""), "\n";
' | php bin/console core:setup --no-ansi || die "core:setup fehlgeschlagen: DATABASE_URL prüfen"
		# .env.local erneut setzen (core:setup schreibt nur .env; local bleibt Source of Truth)
		env_set DATABASE_URL "$DATABASE_URL" "$ENVF"
	else
		echo "Hinweis: Das Bundle hat kein Kommando core:setup — übersprungen (DATABASE_URL steht in .env.local)"
	fi
	has_cmd core:install || die "Das Bundle hat kein Kommando core:install (vorhanden: $(printf '%s' "$CORE_CMDS" | tr '\n' ' ')). Rückfrage an das KIWI-Team"
	echo "==> core:install"
	# OpenNexus: core:install endet im Bundle (CoreInstallCommand) mit "return true" statt Command::SUCCESS, also mit Exit-Code 1,
	# auch wenn alles geklappt hat. Daher das Ergebnis selbst prüfen: Tabelle core_option vorhanden und JWT-Schlüssel erzeugt.
	if ! php bin/console core:install --no-ansi; then
		_rc=0; db_probe >/dev/null || _rc=$?
		[ "$_rc" -eq 0 ] && [ -f config/jwt/private.pem ] && [ -f config/jwt/public.pem ] \
			|| die "core:install fehlgeschlagen (Datenbank/Schema/CoreOptions)"
		echo "Hinweis: core:install meldet Exit-Code ungleich 0, Datenbank (core_option) und JWT-Schlüssel sind aber vorhanden: weiter"
	fi
	core_optional core:base-install php bin/console core:base-install --no-ansi
else
	# Update-Pfad innerhalb Re-Install: Schema nachziehen ohne CoreOptions zu duplizieren
	echo "==> Schema nachziehen (bestehende Installation)"
	if [ -d migrations ] && [ -n "$(ls migrations/*.php 2>/dev/null || true)" ]; then
		php bin/console doctrine:migrations:migrate --no-interaction --no-ansi \
			|| die "Migration fehlgeschlagen: DATABASE_URL prüfen"
	else
		php bin/console doctrine:schema:update --force --no-ansi \
			|| die "Schema-Update fehlgeschlagen: DATABASE_URL prüfen"
	fi
	if [ ! -f config/jwt/private.pem ] || [ ! -f config/jwt/public.pem ]; then
		php bin/console lexik:jwt:generate-keypair --overwrite --no-interaction \
			|| die "JWT-Keypair fehlgeschlagen"
	fi
fi

core_optional core:npm-install php bin/console core:npm-install --no-ansi
build_assets install

# Admin. (1) TODO Bundle-Entwickler: --email / --password-env / --if-not-exists. Nutzt das Bundle sie schon, wird nicht mehr per stdin gefüttert.
has_cmd core:admin-create || die "Das Bundle hat kein Kommando core:admin-create (vorhanden: $(printf '%s' "$CORE_CMDS" | tr '\n' ' ')). Rückfrage an das KIWI-Team"
echo "==> core:admin-create"
_rc=0
if has_opt core:admin-create --password-env && has_opt core:admin-create --email; then
	_ine=""
	has_opt core:admin-create --if-not-exists && _ine="--if-not-exists"
	_out=$(ADMIN_PASSWORD="$ADMIN_PASSWORD" php bin/console core:admin-create --no-ansi --no-interaction --email="$ADMIN_EMAIL" --password-env=ADMIN_PASSWORD $_ine 2>&1) || _rc=$?
else
	# OpenNexus: "exist" allein war zu breit ("Table ... doesn't exist" wurde als "Admin gibt es schon" verschluckt)
	_out=$(printf '%s\n%s\n' "$ADMIN_EMAIL" "$ADMIN_PASSWORD" | php bin/console core:admin-create --no-ansi 2>&1) || _rc=$?
fi
if [ "$_rc" -ne 0 ]; then
	_low=$(printf '%s' "$_out" | tr '[:upper:]' '[:lower:]')
	case "$_low" in
	*already\ exists* | *already\ in\ use* | *duplicate\ entry* | *bereits\ vorhanden* | *gibt\ es\ bereits*)
		echo "Admin existiert bereits — OK"
		;;
	*)
		echo "core:admin-create fehlgeschlagen" >&2
		echo "$_out" >&2
		exit 1
		;;
	esac
else
	echo "Admin angelegt: $ADMIN_EMAIL"
fi

# (4) TODO Bundle-Entwickler: core:health. Bis dahin prüft healthcheck.sh Datei, Datenbank (PDO) und HTTP.
# OpenNexus: Fehler hier nicht verschlucken, sonst liefert die Seite beim ersten Aufruf einen 500er.
php bin/console cache:clear --env=prod --no-debug --no-warmup || die "cache:clear fehlgeschlagen"
php bin/console cache:warmup --env=prod --no-debug || die "cache:warmup fehlgeschlagen"
mkdir -p "$ROOT/www.tmp/$DOCROOT_NAME"
printf 'ok\n' >"$ROOT/www.tmp/$DOCROOT_NAME/.opennexus-health"

# Umschalten. OpenNexus: scheitert der zweite mv, kommt die alte Version zurück (vorher: Seite weg).
cd "$ROOT"
rm -rf www.old
[ -e www ] && mv www www.old
if ! mv www.tmp www; then
	[ -e www.old ] && mv www.old www
	die "Umschalten fehlgeschlagen"
fi
rm -rf www.old

echo "KIWI Installation OK"
exit 0
