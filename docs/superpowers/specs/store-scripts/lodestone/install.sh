#!/bin/sh
# Lodestone Dashboard — OpenNexus Installation (POSIX sh, wiederholbar, max 64 KiB)
# Läuft als Skript des Stacks der Vorlage "Lodestone" (Quelle binary): in der Zelle der Website, als unprivilegierter Benutzer "project",
# NACH dem Anlegen der Website und VOR dem Start des Lodestone Core. Das Dashboard ist kein Release-Anhang, sondern wird aus dem
# öffentlichen Quelltext gebaut (statischer Next.js-Export, Ordner dashboard/ des Repositories):
#   1. flacher Klon des Tags über https, 2. Commit prüfen (muss genau dem festgelegten entsprechen, sonst Abbruch),
#   3. npm ci (inklusive postinstall = patch-package), 4. npm run build (= next build && next export),
#   5. out/ atomar als Dokumentenwurzel der Website veröffentlichen, 6. Bauverzeichnis und Caches entfernen.
# Das Skript kennt keine Eingaben und keine Geheimnisse. Es startet keine Hintergrundprozesse und schreibt nur unter /srv/project.
# Der Build braucht rund 2 bis 3 GB Arbeitsspeicher der Zelle; der Core läuft bei der Erstinstallation noch nicht.
# Die Datei update.sh ist bis auf diese Kopfzeilen gleich (Installation und Update sind derselbe wiederholbare Ablauf).
set -eu

# ---COMMON-BEGIN--- (identisch in install.sh und update.sh)
# Festgelegte Quelle: Tag UND Commit. Ein verschobener oder untergeschobener Tag bricht ab. Neue Version = beide Werte ändern.
LODESTONE_REPO="https://github.com/Lodestone-Team/lodestone"
LODESTONE_TAG="v0.5.1"
LODESTONE_COMMIT="c9ebd069341d57748540ae0b0104de1c752f96f6"
# Obergrenze des JavaScript-Speichers (MB) für den Build; die Zelle hat 4096 MB
NODE_HEAP_MB=2560

ROOT=/srv/project
SRC="$ROOT/lodestone-src"
NEW="$ROOT/www.tmp"
OLD="$ROOT/www.old"
LIVE="$ROOT/www"
LOG="$ROOT/.lodestone-build.log"
export npm_config_cache="$ROOT/.lodestone-npm-cache"
export GIT_TERMINAL_PROMPT=0
export NEXT_TELEMETRY_DISABLED=1
export npm_config_update_notifier=false
export CI=1

die() { echo "$1" >&2; exit 1; }
require_cmd() { command -v "$1" >/dev/null 2>&1 || die "Befehl fehlt: $1"; }

# Bauverzeichnis, Caches und Protokoll gehen immer weg (auch bei Fehlern); die veröffentlichte Seite bleibt
trap 'rm -rf "$SRC" "$NEW" "$npm_config_cache" "$LOG"' EXIT

# Ausgabe in eine Datei, bei einem Fehler nur die letzten Zeilen auf stderr (kein Fortschrittsrauschen im Auftragsprotokoll)
quiet() {
	_what=$1
	shift
	"$@" >"$LOG" 2>&1 || {
		echo "$_what fehlgeschlagen:" >&2
		tail -n 25 "$LOG" >&2
		exit 1
	}
}

require_cmd git
require_cmd node
require_cmd npm
_major=$(node -p 'process.versions.node.split(".")[0]')
[ "$_major" -ge 20 ] || die "Node.js 20 oder neuer nötig (gefunden: $(node -v)); der Stack der Vorlage legt Node.js 22 an"
# ---COMMON-END---

rm -rf "$SRC" "$NEW"

# 1. Flacher Klon genau dieses Tags
quiet "Klonen von $LODESTONE_REPO ($LODESTONE_TAG)" \
	git clone --quiet --depth 1 --branch "$LODESTONE_TAG" -c advice.detachedHead=false "$LODESTONE_REPO" "$SRC"

# 2. Der Tag muss auf genau dem festgelegten Commit stehen
_head=$(git -C "$SRC" rev-parse HEAD)
[ "$_head" = "$LODESTONE_COMMIT" ] || die "Abbruch: Tag $LODESTONE_TAG zeigt auf $_head, erwartet $LODESTONE_COMMIT. Es wurde nichts gebaut oder veröffentlicht."
[ -f "$SRC/dashboard/package-lock.json" ] || die "Abbruch: dashboard/package-lock.json fehlt im geprüften Commit"
cd "$SRC/dashboard"

# 3. Das Dashboard meldet sich im Produktionsbau bei Google Analytics. Das wollen wir bei unseren Kunden nicht:
#    die Zeile, die es startet, wird vor dem Build entfernt (ohne Start tut ReactGA nichts).
_ga="if (process.env.NODE_ENV === 'production') ReactGA.initialize(TRACKING_ID);"
grep -qF "$_ga" pages/_app.tsx || die "Abbruch: pages/_app.tsx im geprüften Commit hat die erwartete Analytics-Zeile nicht"
grep -vF "$_ga" pages/_app.tsx >pages/_app.tsx.new
mv pages/_app.tsx.new pages/_app.tsx

# 4. Abhängigkeiten exakt nach package-lock.json. --legacy-peer-deps wie im Dockerfile des Projekts; Skripte bleiben AN,
#    denn "postinstall" ist patch-package (die Dateien in patches/ gehören zum Build). Dev-Abhängigkeiten werden für den Build gebraucht.
quiet "npm ci" npm ci --legacy-peer-deps --include=dev --no-audit --no-fund --no-progress --loglevel=error

# 5. Build: next build && next export, Ergebnis in out/
export NODE_OPTIONS="--max-old-space-size=$NODE_HEAP_MB"
quiet "npm run build" npm run build --silent
[ -f out/index.html ] || die "Build ohne out/index.html (next export hat keine Seite erzeugt)"

# 6. Veröffentlichen: Gesundheitsdatei, Rückfall für direkte Aufrufe von Unterseiten (Single-Page-App), dann atomar umschalten.
#    index.php liefert index.html für jeden Pfad, den es als Datei nicht gibt (die Website ist eine PHP-Website; Aufrufe von
#    /irgendwo landen sonst bei "nicht gefunden").
printf 'ok\n' >out/.opennexus-health
cat >out/index.php <<'PHP'
<?php
// Single-Page-App: jeder Pfad ohne eigene Datei lädt die Oberfläche
header('Content-Type: text/html; charset=utf-8');
readfile(__DIR__ . '/index.html');
PHP
mv out "$NEW"
cd "$ROOT"
rm -rf "$OLD"
[ -e "$LIVE" ] && mv "$LIVE" "$OLD"
if ! mv "$NEW" "$LIVE"; then
	[ -e "$OLD" ] && mv "$OLD" "$LIVE"
	die "Umschalten fehlgeschlagen; die bisherige Seite bleibt"
fi
rm -rf "$OLD"
echo "Lodestone Dashboard $LODESTONE_TAG veröffentlicht (Commit $LODESTONE_COMMIT)"
