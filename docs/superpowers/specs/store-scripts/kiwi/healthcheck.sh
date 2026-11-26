#!/bin/sh
# KIWI — OpenNexus Healthcheck (schnell, Exit 0 = gesund)
set -eu

ROOT=/srv/project
DOCROOT_NAME="${DOCROOT_NAME:-public}"
WWW="$ROOT/www"

[ -d "$WWW" ] || { echo "Installation fehlt: $WWW" >&2; exit 1; }
[ -f "$WWW/$DOCROOT_NAME/index.php" ] || { echo "Document Root ohne index.php" >&2; exit 1; }
[ -f "$WWW/$DOCROOT_NAME/.opennexus-health" ] || { echo "Health-Datei fehlt" >&2; exit 1; }
[ -f "$WWW/.env.local" ] || { echo ".env.local fehlt" >&2; exit 1; }

# DB erreichbar?
cd "$WWW"
php bin/console dbal:run-sql "SELECT 1" --quiet >/dev/null 2>&1 \
	|| { echo "Datenbank nicht erreichbar" >&2; exit 1; }

# Optional HTTP innerhalb der Zelle (Caddy → PHP-FPM)
if command -v curl >/dev/null 2>&1; then
	curl -fsS -o /dev/null --max-time 5 "http://127.0.0.1/" \
		|| { echo "HTTP-Check fehlgeschlagen (Caddy/PHP-FPM?)" >&2; exit 1; }
fi

exit 0
