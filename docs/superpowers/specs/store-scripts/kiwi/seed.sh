#!/bin/sh
# Legt den Store-Eintrag "KIWI" als Entwurf an (oder aktualisiert ihn): store-item.json + die vier Skripte dieses Ordners.
# Die Skripte werden unverändert als Text übergeben; die Prüfsumme (SHA-256) bildet die Control Plane daraus, nexusd prüft sie bei jedem Lauf.
#
# Aufruf (Manager):
#   PANEL_URL=https://panel.example.org PANEL_TOKEN=<Bearer-Token aus POST /auth/login> \
#   REPO_URL=https://github.com/<Besitzer>/<Repository> REPO_REF=<Tag> sh seed.sh
# REPO_URL (https, ohne Zugangsdaten) und REPO_REF (Tag, Zweig oder Commit; Standard main) ersetzen den Platzhalter in store-item.json
# (Eingabe REPO_URL/REPO_REF und source.git). Beide Felder sind für Kunden und Betreiber unsichtbar (`hidden`); der Server nimmt immer den Standardwert.
# Existiert der Eintrag (Standard-ID local.kiwi, oder als erstes Argument eine andere ID) schon, wird er als NEUE Version umgewandelt
# (PATCH mit kind=template + Stack; Versionen sind unveränderlich, die alte Version bleibt in der Historie). Sonst wird er neu angelegt.
# Es wird nichts veröffentlicht: danach im Panel unter "Store verwalten" prüfen, Testlauf, veröffentlichen (Bestätigung bleibt beim Menschen).
set -eu
: "${PANEL_URL:?PANEL_URL fehlt}" "${PANEL_TOKEN:?PANEL_TOKEN fehlt}" "${REPO_URL:?REPO_URL fehlt (https://github.com/<Besitzer>/<Repository>)}"
REPO_REF=${REPO_REF:-main}
case "$REPO_URL" in https://*@*|https://*" "*) echo "REPO_URL: ohne Zugangsdaten angeben" >&2; exit 1 ;; https://*) ;; *) echo "REPO_URL muss mit https:// beginnen" >&2; exit 1 ;; esac
DIR=$(cd "$(dirname "$0")" && pwd)
command -v jq >/dev/null 2>&1 || { echo "jq fehlt" >&2; exit 1; }
ID=${1:-local.kiwi}

BODY=$(jq --arg url "$REPO_URL" --arg ref "$REPO_REF" \
	--rawfile i "$DIR/install.sh" --rawfile u "$DIR/update.sh" --rawfile x "$DIR/uninstall.sh" --rawfile h "$DIR/healthcheck.sh" \
	'.source.git = {url: $url, ref: $ref}
	 | .inputs |= map(if .key == "REPO_URL" then .default = $url elif .key == "REPO_REF" then .default = $ref else . end)
	 | . + {scripts: {install: $i, update: $u, uninstall: $x, healthcheck: $h}}' "$DIR/store-item.json")

STATUS=$(curl -sS -o /dev/null -w '%{http_code}' "$PANEL_URL/api/v1/system/store/items/$ID" -H "Authorization: Bearer $PANEL_TOKEN" || true)
if [ "$STATUS" = 200 ]; then
	# vorhandener Eintrag (z. B. der alte local.kiwi als Erweiterung): neue Version, Art wird Vorlage (der Slug ist fest)
	printf '%s' "$BODY" | jq 'del(.slug)' | curl -fsS -X PATCH "$PANEL_URL/api/v1/system/store/items/$ID" \
		-H "Authorization: Bearer $PANEL_TOKEN" -H 'Content-Type: application/json' --data-binary @- | jq '{id, kind, headVersion, versionCreated}'
else
	printf '%s' "$BODY" | curl -fsS -X POST "$PANEL_URL/api/v1/system/store/items" \
		-H "Authorization: Bearer $PANEL_TOKEN" -H 'Content-Type: application/json' --data-binary @- | jq '{id, kind, headVersion}'
fi
