#!/bin/sh
# KIWI — OpenNexus Update (baut in www.tmp, schaltet erst bei Erfolg um)
# Anpassungen von OpenNexus gegenüber der Lieferung des KIWI-Teams sind mit "OpenNexus:" markiert (docs/store/kiwi-entwickler-anleitung.md, Abschnitt 8).
set -eu

: "${GITHUB_TOKEN:?GITHUB_TOKEN fehlt}"
: "${REPO_URL:?REPO_URL fehlt}"
: "${DATABASE_URL:?DATABASE_URL fehlt}"

REF="${REPO_REF:-main}"
ROOT=/srv/project
DOCROOT_NAME="${DOCROOT_NAME:-public}"
COMPOSER_PHAR="$ROOT/composer.phar"
export COMPOSER_HOME="$ROOT/.composer"
export COMPOSER_NO_INTERACTION=1
export COMPOSER_MEMORY_LIMIT="${COMPOSER_MEMORY_LIMIT:-512M}"
export APP_ENV="${APP_ENV:-prod}"
export APP_DEBUG="${APP_DEBUG:-0}"

die() { echo "$1" >&2; exit 1; }
require_cmd() { command -v "$1" >/dev/null 2>&1 || die "Befehl fehlt: $1"; }
env_set() {
	_key=$1; _val=$2; _file=$3
	touch "$_file"
	grep -v "^${_key}=" "$_file" >"${_file}.new" || true
	_esc=$(printf '%s' "$_val" | sed 's/\\/\\\\/g; s/"/\\"/g; s/\$/\\$/g')
	printf '%s="%s"\n' "$_key" "$_esc" >>"${_file}.new"
	mv "${_file}.new" "$_file"
}

# OpenNexus: das Token liegt nur während des Laufs auf der Platte
trap 'rm -f "$COMPOSER_HOME/auth.json"' EXIT

require_cmd php
require_cmd git
require_cmd curl

case "$REPO_URL" in
https://github.com/*/*) ;;
*) die "REPO_URL muss https://github.com/<org>/<repo> sein (ohne Zugangsdaten)" ;;
esac
case "$REPO_URL" in
*@*) die "REPO_URL darf keine Zugangsdaten enthalten" ;;
esac
php -r 'exit(PHP_VERSION_ID >= 80400 ? 0 : 1);' || die "PHP 8.4 oder neuer nötig (Website des Stacks prüfen)"

[ -d "$ROOT/www" ] || die "Keine bestehende Installation unter /srv/project/www — zuerst install.sh"

mkdir -p "$COMPOSER_HOME"
# OpenNexus: COMPOSER_GITHUB_TOKEN (optional) nur für Composer, wenn das Bundle einem anderen Besitzer gehört
(umask 077; printf '{"github-oauth":{"github.com":"%s"}}\n' "${COMPOSER_GITHUB_TOKEN:-$GITHUB_TOKEN}" >"$COMPOSER_HOME/auth.json")
[ -f "$COMPOSER_PHAR" ] || curl -fsSL -o "$COMPOSER_PHAR" \
	https://getcomposer.org/download/latest-stable/composer.phar \
	|| die "composer.phar Download fehlgeschlagen"

# Staging — laufende Version bleibt bis zum Schluss unangetastet
rm -rf "$ROOT/www.tmp"
git clone --depth 1 --branch "$REF" \
	"https://x-access-token:${GITHUB_TOKEN}@${REPO_URL#https://}" \
	"$ROOT/www.tmp" >/dev/null 2>&1 \
	|| die "git clone fehlgeschlagen: Token / REPO_URL / REPO_REF prüfen"
git -C "$ROOT/www.tmp" remote set-url origin "$REPO_URL"

# Secrets + Uploads aus Live-Version übernehmen (APP_SECRET / JWT behalten!)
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

cd "$ROOT/www.tmp"
php "$COMPOSER_PHAR" install --no-dev --optimize-autoloader --no-progress --prefer-dist \
	|| die "composer install fehlgeschlagen — Update abgebrochen, Live-Version unverändert"

ENVF="$ROOT/www.tmp/.env.local"
touch "$ENVF"
# DATABASE_URL aus Eingabe aktualisieren (Host kann wechseln), Secrets bleiben
env_set DATABASE_URL "$DATABASE_URL" "$ENVF"
env_set APP_ENV "$APP_ENV" "$ENVF"
env_set APP_DEBUG "$APP_DEBUG" "$ENVF"
[ -n "${APP_URL:-}" ] && env_set DEFAULT_URI "$APP_URL" "$ENVF"
[ -n "${MAILER_DSN:-}" ] && env_set MAILER_DSN "$MAILER_DSN" "$ENVF"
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

if [ "${BUILD_ASSETS:-0}" = "1" ]; then
	require_cmd node
	require_cmd npm
	npm ci 2>/dev/null || npm install \
		|| die "npm install fehlgeschlagen — Update abgebrochen"
	npm run build || die "npm run build fehlgeschlagen — Update abgebrochen"
elif [ ! -d public/build ] || [ -z "$(ls -A public/build 2>/dev/null || true)" ]; then
	echo "Warnung: public/build fehlt im neuen Release" >&2
fi

if [ ! -f config/jwt/private.pem ] || [ ! -f config/jwt/public.pem ]; then
	php bin/console lexik:jwt:generate-keypair --overwrite --no-interaction \
		|| die "JWT-Keypair fehlgeschlagen — Update abgebrochen"
fi

# Migrationen gegen Staging-Baum; bei Fehler Live unangetastet
php bin/console doctrine:migrations:migrate --no-interaction \
	|| die "Migration fehlgeschlagen — Update abgebrochen, Live-Version unverändert"

php bin/console cache:clear --env=prod --no-debug --no-warmup || die "cache:clear fehlgeschlagen — Update abgebrochen, Live-Version unverändert"
php bin/console cache:warmup --env=prod --no-debug || die "cache:warmup fehlgeschlagen — Update abgebrochen, Live-Version unverändert"
printf 'ok\n' >"$ROOT/www.tmp/$DOCROOT_NAME/.opennexus-health"

# OpenNexus: scheitert der zweite mv, kommt die alte Version zurück
cd "$ROOT"
rm -rf www.old
mv www www.old
if ! mv www.tmp www; then
	mv www.old www
	die "Umschalten fehlgeschlagen — alte Version wiederhergestellt"
fi
rm -rf www.old

echo "KIWI Update OK ($REF)"
exit 0
