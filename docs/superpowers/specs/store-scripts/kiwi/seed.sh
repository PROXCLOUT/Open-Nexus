#!/bin/sh
# Legt den Store-Eintrag "KIWI" als Entwurf an (oder aktualisiert ihn): store-item.json + die vier Skripte dieses Ordners.
# Die Skripte werden unverändert als Text übergeben; die Prüfsumme (SHA-256) bildet die Control Plane daraus, nexusd prüft sie bei jedem Lauf.
#
# Aufruf (Betreiber):  PANEL_URL=https://panel.example.org PANEL_TOKEN=<Bearer-Token aus POST /auth/login> sh seed.sh [local.kiwi]
# Vorher in store-item.json REPO_URL (Eingabe und source.git.url) auf das echte KIWI-Repository setzen.
# Danach im Panel unter "Store verwalten" prüfen, einen Testlauf machen und veröffentlichen (Bestätigung bleibt beim Menschen).
set -eu
: "${PANEL_URL:?PANEL_URL fehlt}" "${PANEL_TOKEN:?PANEL_TOKEN fehlt}"
DIR=$(cd "$(dirname "$0")" && pwd)
command -v jq >/dev/null 2>&1 || { echo "jq fehlt" >&2; exit 1; }

BODY=$(jq --rawfile i "$DIR/install.sh" --rawfile u "$DIR/update.sh" --rawfile x "$DIR/uninstall.sh" --rawfile h "$DIR/healthcheck.sh" \
	'. + {scripts: {install: $i, update: $u, uninstall: $x, healthcheck: $h}}' "$DIR/store-item.json")

if [ $# -ge 1 ]; then
	# vorhandener Eintrag: neue Version der codewirksamen Felder (der Slug ist fest)
	printf '%s' "$BODY" | jq 'del(.slug)' | curl -fsS -X PATCH "$PANEL_URL/api/v1/system/store/items/$1" \
		-H "Authorization: Bearer $PANEL_TOKEN" -H 'Content-Type: application/json' --data-binary @- | jq '{id, headVersion, versionCreated}'
else
	printf '%s' "$BODY" | curl -fsS -X POST "$PANEL_URL/api/v1/system/store/items" \
		-H "Authorization: Bearer $PANEL_TOKEN" -H 'Content-Type: application/json' --data-binary @- | jq '{id, headVersion}'
fi
