#!/bin/sh
# Store-Vorlage "Contao" (lokal, oeffentlich): Contao Managed Edition per Composer nach /srv/project/www.
# Die Website der Umgebung braucht das Startverzeichnis "public" (documentRoot beim Anlegen).
# Eingaben (Umgebungsvariablen): CONTAO_VERSION (Standard 5.3.*), DATABASE_URL (Passwort-Feld, mysql://user:pass@host:3306/db),
# ADMIN_EMAIL, ADMIN_PASSWORD (Passwort-Feld). Egress: getcomposer.org:443, repo.packagist.org:443, github.com:443, codeload.github.com:443.
set -eu
: "${DATABASE_URL:?DATABASE_URL fehlt}" "${ADMIN_EMAIL:?}" "${ADMIN_PASSWORD:?}"
ROOT=/srv/project
APP=$ROOT/www
TMP=$ROOT/contao.tmp
export COMPOSER_HOME=$ROOT/.composer COMPOSER_NO_INTERACTION=1 COMPOSER_MEMORY_LIMIT=-1
mkdir -p "$COMPOSER_HOME" "$APP"
if [ ! -f "$ROOT/composer.phar" ]; then
  curl -fsSL -o "$ROOT/composer.phar" https://getcomposer.org/download/latest-stable/composer.phar
fi
if [ ! -f "$APP/composer.json" ]; then
  rm -rf "$TMP"
  php "$ROOT/composer.phar" create-project "contao/managed-edition:${CONTAO_VERSION:-5.3.*}" "$TMP" --no-dev --no-progress
  cp -a "$TMP"/. "$APP"/
  rm -rf "$TMP"
fi
cd "$APP"
# .env.local enthaelt schon APP_SECRET (contao-setup): nur DATABASE_URL ersetzen
touch .env.local
grep -v '^DATABASE_URL=' .env.local > .env.local.new || true
printf 'DATABASE_URL=%s\n' "$DATABASE_URL" >> .env.local.new
mv .env.local.new .env.local
grep -q '^APP_SECRET=' .env.local || printf 'APP_SECRET=%s\n' "$(php -r 'echo bin2hex(random_bytes(16));')" >> .env.local
php vendor/bin/contao-console contao:migrate --no-interaction
php vendor/bin/contao-console contao:user:create --username=admin --name=Administrator --email="$ADMIN_EMAIL" --password="$ADMIN_PASSWORD" --admin --no-interaction || true
printf 'ok\n' > "$APP/public/.opennexus-health"
