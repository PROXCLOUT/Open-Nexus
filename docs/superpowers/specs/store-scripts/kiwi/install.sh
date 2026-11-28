#!/bin/sh
# KIWI — OpenNexus Erstinstallation (idempotent, POSIX sh, max 64 KiB)
# Core-Kette (KIWI-Team): core:setup → core:install → core:base-install → core:npm-install → npm install + build → core:admin-create
# Läuft als unprivilegierter User "project" in der Kunden-Zelle (Store-Vorlage mit Stack: Website PHP 8.4 mit Node.js 22 + MariaDB).
# DATABASE_URL und APP_URL setzt OpenNexus selbst (aus dem Datenbank-Dienst und der Adresse der Website), niemand tippt sie ein.
# Anpassungen von OpenNexus gegenüber der Lieferung des KIWI-Teams sind mit "OpenNexus:" markiert (siehe docs/store/kiwi-entwickler-anleitung.md, Abschnitt 8).
set -eu

: "${GITHUB_TOKEN:?GITHUB_TOKEN fehlt}"
: "${REPO_URL:?REPO_URL fehlt}"
: "${DATABASE_URL:?DATABASE_URL fehlt (legt OpenNexus an, wenn die Datenbank zum Stack gehört)}"
: "${ADMIN_EMAIL:?ADMIN_EMAIL fehlt}"
: "${ADMIN_PASSWORD:?ADMIN_PASSWORD fehlt}"

REF="${REPO_REF:-main}"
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

# DATABASE_URL → Host/Port/Name/User/Pass (eine Zeile je Wert) für core:setup
parse_db_url() {
	php -r '
$u = getenv("DATABASE_URL");
if ($u === false || $u === "") { fwrite(STDERR, "DATABASE_URL leer\n"); exit(1); }
$p = parse_url($u);
if ($p === false) { fwrite(STDERR, "DATABASE_URL ungültig\n"); exit(1); }
echo ($p["host"] ?? "127.0.0.1"), "\n";
echo (string)($p["port"] ?? 3306), "\n";
echo ltrim($p["path"] ?? "/", "/"), "\n";
echo rawurldecode($p["user"] ?? ""), "\n";
echo rawurldecode($p["pass"] ?? ""), "\n";
'
}

# OpenNexus: Zustand der Datenbank: 0 = Core ist installiert (Tabelle core_option), 1 = leer, 2 = nicht erreichbar.
# (Ersetzt "bin/console dbal:run-sql": den Befehl gibt es mit DBAL 4 nicht mehr, und ein Verbindungsfehler wurde als "leer" gelesen.)
db_state() {
	php -r '
$p = parse_url((string) getenv("DATABASE_URL"));
if (!is_array($p)) { exit(2); }
$dsn = sprintf("mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4", $p["host"] ?? "127.0.0.1", $p["port"] ?? 3306, ltrim($p["path"] ?? "", "/"));
try { $pdo = new PDO($dsn, rawurldecode($p["user"] ?? ""), rawurldecode($p["pass"] ?? ""), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 15]); } catch (Throwable $e) { exit(2); }
try { $pdo->query("SELECT 1 FROM core_option LIMIT 1"); exit(0); } catch (Throwable $e) { exit(1); }
'
}

# OpenNexus: Das Token liegt nur während des Laufs auf der Platte (auth.json), danach nie mehr (auch nicht nach einem Fehler).
trap 'rm -f "$COMPOSER_HOME/auth.json"; rm -rf "$ROOT/src.tmp"' EXIT

# OpenNexus: sagt, WARUM git clone scheiterte (git-Meldung ohne Token), statt nur "fehlgeschlagen"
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
require_cmd git
require_cmd curl

# OpenNexus: nur https://github.com/<org>/<repo>; sonst entsteht eine kaputte Klon-URL (und ein Token in falscher Umgebung).
case "$REPO_URL" in
https://github.com/*/*) ;;
*) die "REPO_URL muss https://github.com/<org>/<repo> sein (ohne Zugangsdaten)" ;;
esac
case "$REPO_URL" in
*@*) die "REPO_URL darf keine Zugangsdaten enthalten" ;;
esac

# OpenNexus: verständliche Meldung statt eines späten composer-Fehlers (Stack: PHP 8.4 mit diesen Erweiterungen).
php -r 'exit(PHP_VERSION_ID >= 80400 ? 0 : 1);' || die "PHP 8.4 oder neuer nötig (Website des Stacks prüfen)"
for _ext in ctype iconv mbstring openssl pdo pdo_mysql json tokenizer xml dom simplexml fileinfo intl imagick sodium curl zip; do
	php -m | grep -qix "$_ext" || die "PHP-Erweiterung fehlt: $_ext (Website des Stacks prüfen)"
done

# Composer.phar + GitHub-OAuth (privates Repository).
# OpenNexus: COMPOSER_GITHUB_TOKEN (optional) gilt nur für Composer, wenn das Bundle einem anderen Besitzer gehört als das Repository.
mkdir -p "$COMPOSER_HOME"
# (umask nur hier: die übrigen Dateien müssen für den Webserver lesbar bleiben)
(umask 077; printf '{"github-oauth":{"github.com":"%s"}}\n' "${COMPOSER_GITHUB_TOKEN:-$GITHUB_TOKEN}" >"$COMPOSER_HOME/auth.json")
[ -f "$COMPOSER_PHAR" ] || curl -fsSL -o "$COMPOSER_PHAR" \
	https://getcomposer.org/download/latest-stable/composer.phar \
	|| die "composer.phar Download fehlgeschlagen: getcomposer.org:443 freigeben"

# OpenNexus: Das Repository kann eine fertige Website (bin/console) oder nur das Core-Management-Bundle sein (privates Bundle-Repository).
# Ein Bundle bekommt eine Symfony-Anwendung drumherum (composer create-project symfony/skeleton + require des Bundles per VCS-Repository).
# Nur Lesen von composer.json des geklonten Repositorys (JSON), nichts davon wird ausgeführt.
json_field() { php -r '$j = json_decode((string) @file_get_contents($argv[1]), true); $v = $j; foreach (explode(".", $argv[2]) as $k) { $v = is_array($v) ? ($v[$k] ?? null) : null; } echo is_string($v) ? $v : "";' "$1" "$2"; }

# Zielbaum $1 (leer oder bestehend): Bundle als Anwendung aufbauen. $2 = geklontes Bundle-Repository.
build_host_app() {
	_app=$1; _src=$2
	BUNDLE_NAME=$(json_field "$_src/composer.json" name)
	[ -n "$BUNDLE_NAME" ] || die "composer.json des Repositorys ohne Paketnamen"
	# Tag (v1.2.0) oder Zweig (dev-main) als Version des Pakets
	if git -C "$_src" show-ref --verify --quiet "refs/tags/$REF"; then _cons=$REF; else _cons="dev-$REF"; fi
	# Symfony-Linie des Bundles (z. B. ^8.1 -> 8.*), damit das Skelett passt
	_sf=$(json_field "$_src/composer.json" require.symfony/framework-bundle)
	[ -n "$_sf" ] || _sf=$(json_field "$_src/composer.json" require.symfony/http-kernel)
	_major=$(printf '%s' "$_sf" | sed -n 's/^[^0-9]*\([0-9][0-9]*\).*/\1/p')
	if [ ! -f "$_app/composer.json" ]; then
		echo "==> composer create-project symfony/skeleton${_major:+ (${_major}.*)}"
		php "$COMPOSER_PHAR" create-project "symfony/skeleton${_major:+:${_major}.*}" "$_app" --no-interaction --no-progress --no-scripts \
			|| die "composer create-project symfony/skeleton fehlgeschlagen: repo.packagist.org:443, github.com:443 freigeben"
	fi
	cd "$_app"
	php "$COMPOSER_PHAR" config repositories.opennexus-bundle vcs "$REPO_URL" \
		|| die "composer config fehlgeschlagen"
	php "$COMPOSER_PHAR" config --no-plugins allow-plugins.symfony/flex true >/dev/null 2>&1 || true
	# Reihenfolge wie vom KIWI-Betreiber vorgegeben: 1. Symfony-Projekt (oben), 2. Bundle per VCS in composer.json eintragen,
	# 3. composer install
	echo "==> composer.json: $BUNDLE_NAME:$_cons (VCS $REPO_URL)"
	php "$COMPOSER_PHAR" require "$BUNDLE_NAME:$_cons" --no-update --no-interaction \
		|| die "Bundle $BUNDLE_NAME konnte nicht in composer.json eingetragen werden"
	echo "==> composer install"
	rm -f composer.lock
	php "$COMPOSER_PHAR" install --no-interaction --no-progress --optimize-autoloader \
		|| die "composer install mit $BUNDLE_NAME fehlgeschlagen (GITHUB_TOKEN: Contents:read auf das Bundle-Repository; REPO_REF prüfen)"
	register_bundle "$_app" "$BUNDLE_NAME"
}

# Trägt die Bundle-Klasse in config/bundles.php ein, falls Flex (Recipe) das nicht getan hat.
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

# Staging: das Repository liegt zuerst in src.tmp
rm -rf "$ROOT/www.tmp" "$ROOT/src.tmp"
git clone --depth 1 --branch "$REF" \
	"https://x-access-token:${GITHUB_TOKEN}@${REPO_URL#https://}" \
	"$ROOT/src.tmp" >/dev/null 2>"$ROOT/.clone.err" \
	|| clone_failed
git -C "$ROOT/src.tmp" remote set-url origin "$REPO_URL"

# Re-Install: Secrets/Medien behalten (wird nach dem Aufbau des Baums eingespielt)
carry_state() {
	if [ -d "$ROOT/www" ]; then
		[ -f "$ROOT/www/.env.local" ] && cp "$ROOT/www/.env.local" "$ROOT/www.tmp/.env.local"
		if [ -d "$ROOT/www/config/jwt" ]; then
			mkdir -p "$ROOT/www.tmp/config/jwt"
			cp -a "$ROOT/www/config/jwt/." "$ROOT/www.tmp/config/jwt/" 2>/dev/null || true
		fi
		if [ -d "$ROOT/www/public/media" ]; then
			mkdir -p "$ROOT/www.tmp/public/media"
			cp -a "$ROOT/www/public/media/." "$ROOT/www.tmp/public/media/" 2>/dev/null || true
		fi
		if [ -d "$ROOT/www/var/share" ]; then
			mkdir -p "$ROOT/www.tmp/var/share"
			cp -a "$ROOT/www/var/share/." "$ROOT/www.tmp/var/share/" 2>/dev/null || true
		fi
	fi
}

if [ -f "$ROOT/src.tmp/bin/console" ]; then
	# Fertige Website: der Klon ist die Anwendung
	mv "$ROOT/src.tmp" "$ROOT/www.tmp"
	carry_state
	cd "$ROOT/www.tmp"
	php "$COMPOSER_PHAR" install --no-dev --optimize-autoloader --no-progress --prefer-dist \
		|| die "composer install fehlgeschlagen (GITHUB_TOKEN braucht Contents:read auf das Repository und das Bundle; bei anderem Besitzer COMPOSER_GITHUB_TOKEN setzen)"
else
	# OpenNexus: nur das Bundle (privates Repository): Symfony-Anwendung drumherum bauen
	[ -f "$ROOT/src.tmp/composer.json" ] || die "Das Repository enthält weder bin/console (Website) noch composer.json (Bundle)"
	echo "Repository ohne bin/console — es wird als Bundle behandelt und in eine Symfony-Anwendung eingebaut"
	build_host_app "$ROOT/www.tmp" "$ROOT/src.tmp"
	carry_state
	rm -rf "$ROOT/src.tmp"
	cd "$ROOT/www.tmp"
fi

# --- .env.local (OpenNexus-Secrets; überschreibt .env zur Laufzeit) ---
ENVF="$ROOT/www.tmp/.env.local"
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

mkdir -p var/cache var/log var/share public/media public/bundles config/jwt \
	templates/components templates/sections templates/pages templates/default templates/error_success \
	src/Twig/Components src/Twig/Sections

# Bereits installiert? (Re-Lauf idempotent)
_rc=0
db_state || _rc=$?
case "$_rc" in
0) FRESH=0; echo "Bestehende Core-Installation erkannt — setup/install/base überspringen, Admin/NPM nachziehen" ;;
1) FRESH=1 ;;
*) die "Datenbank nicht erreichbar: DATABASE_URL prüfen (Host, Zugang, Datenbankname)" ;;
esac

# =============================================================================
# Core-Installationskette (offiziell)
#   1. core:setup          DB in .env + Verzeichnisse
#   2. core:install        DB anlegen, Schema, CoreOptions, JWT
#   3. core:base-install   Basis-Assets/Templates/Src aus Bundle (+ npm install)
#   4. core:npm-install    package.json Bundle ↔ Projekt mergen
#   5. npm install/build   Production-Assets
#   6. core:admin-create   Super-Admin
# =============================================================================

if [ "$FRESH" -eq 1 ]; then
	echo "==> core:setup"
	parse_db_url | php bin/console core:setup --no-ansi \
		|| die "core:setup fehlgeschlagen: DATABASE_URL prüfen"
	# .env.local erneut setzen (core:setup schreibt nur .env; local bleibt Source of Truth)
	env_set DATABASE_URL "$DATABASE_URL" "$ENVF"

	echo "==> core:install"
	php bin/console core:install --no-ansi \
		|| die "core:install fehlgeschlagen (Datenbank/Schema/CoreOptions)"

	echo "==> core:base-install"
	php bin/console core:base-install --no-ansi \
		|| die "core:base-install fehlgeschlagen (Basis-Assets aus Bundle)"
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

echo "==> core:npm-install"
php bin/console core:npm-install --no-ansi \
	|| die "core:npm-install fehlgeschlagen"

# npm packages + production build
# OpenNexus: Node.js 22 bringt der Stack mit (Website-Option node, nexusd installiert es aus dem offiziellen Tarball mit fester Prüfsumme).
if command -v npm >/dev/null 2>&1; then
	command -v node >/dev/null 2>&1 && node -e 'const [a,b]=process.versions.node.split(".").map(Number); process.exit(a>22||(a===22&&b>=18)?0:1)' \
		|| die "Node.js 22.18 oder neuer nötig (Encore): Stack der Vorlage prüfen"
	echo "==> npm install + build"
	npm install || die "npm install fehlgeschlagen: registry.npmjs.org:443 freigeben"
	npm install sass-loader sass --save-dev 2>/dev/null || true
	npm run build || die "npm run build fehlgeschlagen"
elif [ "${BUILD_ASSETS:-0}" = "1" ]; then
	die "BUILD_ASSETS=1 gesetzt, aber npm/node fehlt in der Zelle"
elif [ ! -d public/build ] || [ -z "$(ls -A public/build 2>/dev/null || true)" ]; then
	die "public/build fehlt und kein npm in der Zelle — Node bereitstellen oder Release mit public/build taggen"
else
	echo "npm nicht vorhanden — vorgebautes public/build wird verwendet"
fi

echo "==> core:admin-create"
# OpenNexus: "exist" allein war zu breit ("Table ... doesn't exist" wurde als "Admin gibt es schon" verschluckt). Besser wäre ein
# nicht interaktiver Befehl mit --if-not-exists (Wunsch an das KIWI-Team).
_rc=0
_out=$(printf '%s\n%s\n' "$ADMIN_EMAIL" "$ADMIN_PASSWORD" | php bin/console core:admin-create --no-ansi 2>&1) || _rc=$?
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
