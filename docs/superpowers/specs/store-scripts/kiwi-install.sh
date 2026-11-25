#!/bin/sh
# Store-Vorlage "KIWI" (lokal, privat): privates GitHub-Repository per Deploy-Token klonen und nach /srv/project/www legen.
# Eingaben: GITHUB_TOKEN (Passwort-Feld, nie ausgeben), REPO_URL (https://github.com/<org>/<repo>), REPO_REF (Standard main),
# DATABASE_URL (Passwort-Feld, optional). Egress: github.com:443 (und, falls das Repo es braucht, repo.packagist.org:443).
set -eu
: "${GITHUB_TOKEN:?GITHUB_TOKEN fehlt (Deploy-Token mit Lesezugriff auf das Repository)}" "${REPO_URL:?REPO_URL fehlt}"
REF="${REPO_REF:-main}"
ROOT=/srv/project
rm -rf "$ROOT/www.tmp"
# das Token steht nur in der Umgebung dieses Prozesses; die Ausgabe wird von nexusd geschwaerzt
git clone --depth 1 --branch "$REF" "https://x-access-token:${GITHUB_TOKEN}@${REPO_URL#https://}" "$ROOT/www.tmp" >/dev/null 2>&1 || { echo "git clone fehlgeschlagen (Token oder Repository pruefen)" >&2; exit 1; }
git -C "$ROOT/www.tmp" remote set-url origin "$REPO_URL"
rm -rf "$ROOT/www.old"
[ -e "$ROOT/www" ] && mv "$ROOT/www" "$ROOT/www.old"
mv "$ROOT/www.tmp" "$ROOT/www"
rm -rf "$ROOT/www.old"
[ -n "${DATABASE_URL:-}" ] && printf 'DATABASE_URL=%s\n' "$DATABASE_URL" > "$ROOT/www/.env.local"
printf 'ok\n' > "$ROOT/www/.opennexus-health"
