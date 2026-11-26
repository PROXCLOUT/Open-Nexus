#!/bin/sh
# KIWI — OpenNexus Erstinstallation (idempotent, POSIX sh, max 64 KiB)
# Läuft als unprivilegierter User "project" in der Kunden-Zelle (Store-Vorlage mit Stack: Website PHP 8.4 + MariaDB).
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

# --- helpers (inline; mirror of lib.sh) ---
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
trap 'rm -f "$COMPOSER_HOME/auth.json"' EXIT

require_cmd php
require_cmd git
require_cmd curl

# OpenNexus: verständliche Meldung statt eines späten composer-Fehlers (Stack: PHP 8.4 mit diesen Erweiterungen).
php -r 'exit(PHP_VERSION_ID >= 80400 ? 0 : 1);' || die "PHP 8.4 oder neuer nötig (Website des Stacks prüfen)"
for _ext in ctype iconv mbstring openssl pdo pdo_mysql json tokenizer xml dom simplexml fileinfo intl imagick sodium curl zip; do
	php -m | grep -qix "$_ext" || die "PHP-Erweiterung fehlt: $_ext (Website des Stacks prüfen)"
done

# OpenNexus: nur https://github.com/<org>/<repo>; sonst entsteht eine kaputte Klon-URL (und ein Token in falscher Umgebung).
case "$REPO_URL" in
https://github.com/*/*) ;;
*) die "REPO_URL muss https://github.com/<org>/<repo> sein (ohne Zugangsdaten)" ;;
esac
case "$REPO_URL" in
*@*) die "REPO_URL darf keine Zugangsdaten enthalten" ;;
esac

# Composer.phar + GitHub-OAuth (privates core-management-bundle).
# OpenNexus: COMPOSER_GITHUB_TOKEN (optional) gilt nur für Composer, wenn das Bundle einem anderen Besitzer gehört als die Website.
mkdir -p "$COMPOSER_HOME"
# (umask nur hier: die übrigen Dateien müssen für den Webserver lesbar bleiben)
(umask 077; printf '{"github-oauth":{"github.com":"%s"}}\n' "${COMPOSER_GITHUB_TOKEN:-$GITHUB_TOKEN}" >"$COMPOSER_HOME/auth.json")
[ -f "$COMPOSER_PHAR" ] || curl -fsSL -o "$COMPOSER_PHAR" \
	https://getcomposer.org/download/latest-stable/composer.phar \
	|| die "composer.phar Download fehlgeschlagen: getcomposer.org:443 freigeben"

# Staging
rm -rf "$ROOT/www.tmp"
git clone --depth 1 --branch "$REF" \
	"https://x-access-token:${GITHUB_TOKEN}@${REPO_URL#https://}" \
	"$ROOT/www.tmp" >/dev/null 2>&1 \
	|| die "git clone fehlgeschlagen: Token / REPO_URL / REPO_REF prüfen"
git -C "$ROOT/www.tmp" remote set-url origin "$REPO_URL"

# Bestehende Secrets/Medien bei Re-Install übernehmen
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

cd "$ROOT/www.tmp"
php "$COMPOSER_PHAR" install --no-dev --optimize-autoloader --no-progress --prefer-dist \
	|| die "composer install fehlgeschlagen (GITHUB_TOKEN braucht Contents:read auf KIWI-Repo und core-management-bundle; bei anderem Besitzer COMPOSER_GITHUB_TOKEN setzen)"

# .env.local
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

mkdir -p var/cache var/log var/share public/media public/bundles config/jwt

# Optionaler Asset-Build (Standard: vorgebaut im Release unter public/build)
# OpenNexus: ohne "--omit=dev": der Build braucht die devDependencies (webpack-encore). Die Website-Zelle hat kein Node: BUILD_ASSETS=1 geht erst mit Node-Service.
if [ "${BUILD_ASSETS:-0}" = "1" ]; then
	require_cmd node
	require_cmd npm
	npm ci 2>/dev/null || npm install \
		|| die "npm install fehlgeschlagen: registry.npmjs.org:443 freigeben"
	npm run build || die "npm run build fehlgeschlagen"
elif [ ! -d public/build ] || [ -z "$(ls -A public/build 2>/dev/null || true)" ]; then
	echo "Warnung: public/build fehlt — Frontend-Assets im Release mitliefern oder BUILD_ASSETS=1" >&2
fi

# JWT (nur wenn noch nicht vorhanden)
if [ ! -f config/jwt/private.pem ] || [ ! -f config/jwt/public.pem ]; then
	php bin/console lexik:jwt:generate-keypair --overwrite --no-interaction \
		|| die "JWT-Keypair fehlgeschlagen"
fi

# Schema
php bin/console doctrine:migrations:migrate --no-interaction \
	|| die "Datenbank nicht erreichbar oder Migration fehlgeschlagen: DATABASE_URL prüfen"

# Admin (wiederholbar)
# OpenNexus: "exist" allein war zu breit ("Table ... doesn't exist" wurde als "Admin gibt es schon" verschluckt). Besser wäre ein
# nicht interaktiver Befehl mit --if-not-exists (Wunsch an das KIWI-Team).
_rc=0
_out=$(printf '%s\n%s\n' "$ADMIN_EMAIL" "$ADMIN_PASSWORD" | php bin/console core:admin-create --no-ansi 2>&1) || _rc=$?
if [ "$_rc" -ne 0 ]; then
	_low=$(printf '%s' "$_out" | tr '[:upper:]' '[:lower:]')
	case "$_low" in
	*already\ exists* | *already\ in\ use* | *duplicate\ entry* | *bereits\ vorhanden* | *gibt\ es\ bereits*) ;;
	*)
		echo "Admin-Anlage fehlgeschlagen" >&2
		echo "$_out" >&2
		exit 1
		;;
	esac
fi

# OpenNexus: Fehler hier nicht verschlucken, sonst liefert die Seite beim ersten Aufruf einen 500er.
php bin/console cache:clear --env=prod --no-debug --no-warmup || die "cache:clear fehlgeschlagen"
php bin/console cache:warmup --env=prod --no-debug || die "cache:warmup fehlgeschlagen"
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
