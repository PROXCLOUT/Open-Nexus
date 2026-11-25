#!/bin/sh
# Store-Vorlage "Contao" (lokal, oeffentlich): Contao Managed Edition per Composer in /srv/project/www.
# Eingaben (Umgebungsvariablen): CONTAO_VERSION (Standard 5.3.*), DATABASE_URL (Passwort-Feld, mysql://user:pass@host:3306/db),
# ADMIN_EMAIL, ADMIN_PASSWORD (Passwort-Feld). Egress: getcomposer.org:443, repo.packagist.org:443, github.com:443, codeload.github.com:443.
set -eu
: "${DATABASE_URL:?DATABASE_URL fehlt}" "${ADMIN_EMAIL:?}" "${ADMIN_PASSWORD:?}"
ROOT=/srv/project
APP=$ROOT/contao
export COMPOSER_HOME=$ROOT/.composer COMPOSER_NO_INTERACTION=1 COMPOSER_MEMORY_LIMIT=-1
mkdir -p "$COMPOSER_HOME"
if [ ! -f "$ROOT/composer.phar" ]; then
  curl -fsSL -o "$ROOT/composer.phar" https://getcomposer.org/download/latest-stable/composer.phar
fi
if [ ! -f "$APP/composer.json" ]; then
  php "$ROOT/composer.phar" create-project "contao/managed-edition:${CONTAO_VERSION:-5.3.*}" "$APP" --no-dev --no-progress
fi
cd "$APP"
printf 'DATABASE_URL=%s\nAPP_ENV=prod\n' "$DATABASE_URL" > .env.local
php vendor/bin/contao-console contao:migrate --no-interaction
php vendor/bin/contao-console contao:user:create --username=admin --name=Administrator --email="$ADMIN_EMAIL" --password="$ADMIN_PASSWORD" --admin --no-interaction || true
# Dokumentenwurzel: Contao liefert aus public/; die Website der Umgebung zeigt auf www
rm -rf "$ROOT/www"
ln -s "$APP/public" "$ROOT/www"
printf 'ok\n' > "$APP/public/.opennexus-health"
