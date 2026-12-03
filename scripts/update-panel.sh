#!/usr/bin/env bash
# OpenNexus OS - Control Plane aktualisieren (nach scripts/install-panel.sh).
#
#   sudo bash scripts/update-panel.sh --dry-run --release <release.tar.gz> --pubkey <store-pubkey.pem>
#   sudo bash scripts/update-panel.sh           --release <release.tar.gz> --pubkey <store-pubkey.pem>
#
# Ablauf (ADR-0022): Release pruefen (Signatur, Hash) -> neues Release neben das alte legen -> Wartungsseite (Caddy antwortet
# 503) -> Worker und Timer anhalten -> Dump der Datenbank -> Migrationen (eine Transaktion) -> `current` umschalten,
# Konfiguration des neuen Release aktivieren, PHP-FPM neu starten -> Gesundheitspruefung -> Wartungsseite aus.
# Schlaegt etwas nach dem Umschalten fehl, geht es zurueck: altes Release; passt der alte Code nicht zum neuen Schema,
# wird der Dump von vor dem Update eingespielt (waehrend der Wartung konnte niemand schreiben). Schlaegt ein Schritt VOR dem
# Umschalten fehl (Migration), aendert sich nichts: die Transaktion wird zurueckgerollt, das alte Release laeuft weiter.
# Idempotent: ein Lauf mit dem schon aktiven Release tut nichts. Die Datenbank-Dumps landen auch auf dem Host
# (/var/backups/opennexus-panel, 0700, die letzten 5).
set -euo pipefail

REPO_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DRY_RUN=0
RELEASE=""
PUBKEY=""
KEEP=3
CELL=p-panel
APP_DIR=/opt/opennexus-panel
STATE_IN=/var/lib/opennexus-panel
HOST_DUMPS=/var/backups/opennexus-panel
DB_NAME=nexus

usage() {
  sed -n '2,17p' "$0" | sed 's/^# \{0,1\}//'
  cat <<'EOF'

Optionen:
  --release <datei>   signiertes Release (.tar.gz mit .entry.json und .entry.json.sig daneben). Pflicht.
  --pubkey <pem>      oeffentlicher Store-Schluessel. Pflicht.
  --keep <n>          so viele aeltere Releases bleiben fuer den Rueckfall liegen (Standard 3)
  --dry-run           nur anzeigen
  -h, --help
EOF
}

while [ $# -gt 0 ]; do
  case "$1" in
    --release) RELEASE="${2:?--release braucht eine Datei}"; shift ;;
    --pubkey) PUBKEY="${2:?--pubkey braucht eine PEM-Datei}"; shift ;;
    --keep) KEEP="${2:?}"; shift ;;
    --dry-run) DRY_RUN=1 ;;
    -h|--help) usage; exit 0 ;;
    *) echo "Unbekannte Option: $1" >&2; usage >&2; exit 2 ;;
  esac
  shift
done

step() { printf '\n==> %s\n' "$*"; }
note() { printf '    %s\n' "$*"; }
die()  { printf 'FEHLER: %s\n' "$*" >&2; exit 1; }
have() { command -v "$1" >/dev/null 2>&1; }
run() { printf '    + %s\n' "$*"; [ "$DRY_RUN" = 1 ] || "$@"; }
cexec() { incus exec "$CELL" -- "$@"; }
crun() { printf '    + [%s] %s\n' "$CELL" "$*"; [ "$DRY_RUN" = 1 ] || cexec "$@"; }

step "Voraussetzungen pruefen"
[ "$DRY_RUN" = 1 ] || [ "$(id -u)" = 0 ] || die "als root ausfuehren: sudo bash $0 ..."
for t in jq openssl tar sha256sum; do have "$t" || die "$t fehlt"; done
[ "$DRY_RUN" = 1 ] || have incus || die "incus fehlt"
[ -n "$RELEASE" ] && [ -n "$PUBKEY" ] || die "--release und --pubkey sind Pflicht"
case "$KEEP" in ''|*[!0-9]*) die "--keep muss eine Zahl sein" ;; esac
[ -f "$RELEASE" ] && [ -f "${RELEASE%.tar.gz}.entry.json" ] && [ -f "${RELEASE%.tar.gz}.entry.json.sig" ] || die "Release, .entry.json und .entry.json.sig muessen nebeneinander liegen"
NEXUS_STORE_PUBKEY="$PUBKEY" bash "$REPO_DIR/scripts/build-panel-release.sh" verify "$RELEASE" || die "Release ist nicht vertrauenswuerdig: nichts veraendert"
ENTRY="${RELEASE%.tar.gz}.entry.json"
NEW_NAME="$(jq -er .directory "$ENTRY")"
NEW_VERSION="$(jq -er .version "$ENTRY")"
NEW_IN="$APP_DIR/releases/$NEW_NAME"
OLD_IN=""
if [ "$DRY_RUN" = 0 ]; then
  [ "$(incus list "$CELL" -c s --format csv 2>/dev/null)" = RUNNING ] || die "$CELL laeuft nicht (scripts/install-panel.sh?)"
  OLD_IN="$(cexec readlink -f "$APP_DIR/current")" || die "es ist noch nichts installiert ($APP_DIR/current fehlt): scripts/install-panel.sh"
  if [ "$OLD_IN" = "$NEW_IN" ]; then note "Release $NEW_VERSION ist schon aktiv: nichts zu tun"; exit 0; fi
  note "aktiv: $(basename "$OLD_IN")  ->  neu: $NEW_NAME"
else
  note "TROCKENLAUF: neu waere $NEW_NAME"
fi

MAINT="$STATE_IN/maintenance"
maintenance_on=0
stopped=0
DUMP=""

# --------------------------------------------------------------------------
# Rueckfall: nur NACH dem Umschalten noetig (vorher aendert sich nichts am laufenden Release)
# --------------------------------------------------------------------------
health() { # Gesundheitspruefung gegen den Schleifen-Port 8081 (ohne Wartungsseite)
  local i
  for i in $(seq 1 30); do
    if [ "$(cexec curl -fsS --max-time 5 http://127.0.0.1:8081/api/v1/health 2>/dev/null || true)" = '{"ok":true}' ] \
      && cexec nexus-console dbal:run-sql --force-fetch "SELECT 1" >/dev/null 2>&1 \
      && cexec systemctl is-active --quiet opennexus-worker; then
      return 0
    fi
    sleep 2
  done
  return 1
}

start_all() {
  cexec systemctl restart php8.4-fpm opennexus-worker.service
  cexec systemctl start opennexus-tick-fast.timer opennexus-tick-slow.timer opennexus-backup.timer opennexus-digest.timer opennexus-pgdump.timer
}

switch_to() { # <release-dir>
  cexec ln -sfn "$1" "$APP_DIR/current.new"
  cexec mv -T "$APP_DIR/current.new" "$APP_DIR/current"
}

rollback() {
  printf '\nFEHLER: %s\nRueckfall auf %s ...\n' "$1" "$(basename "$OLD_IN")" >&2
  switch_to "$OLD_IN"
  cexec bash "$OLD_IN/deploy/activate.sh" "$OLD_IN" >/dev/null || true
  cexec nexus-console cache:warmup --no-interaction >/dev/null 2>&1 || true
  start_all || true
  if health; then
    cexec rm -f "$MAINT"
    die "$1 - das alte Release $(basename "$OLD_IN") laeuft wieder (Wartungsseite aus)"
  fi
  # der alte Code passt nicht zum neuen Schema: Dump von vor dem Update einspielen (waehrend der Wartung wurde nichts geschrieben)
  printf 'Das alte Release antwortet nicht: spiele den Dump %s ein ...\n' "$DUMP" >&2
  cexec systemctl stop opennexus-worker.service || true
  cexec runuser -u postgres -- psql -v ON_ERROR_STOP=1 -qc "DROP DATABASE IF EXISTS $DB_NAME WITH (FORCE)" || true
  cexec runuser -u postgres -- psql -v ON_ERROR_STOP=1 -qc "CREATE DATABASE $DB_NAME OWNER \"nexus-cp\" ENCODING 'UTF8' TEMPLATE template0" || true
  cexec runuser -u nexus-cp -- env PGHOST=/var/run/postgresql pg_restore --no-owner --dbname="$DB_NAME" "$DUMP" || true
  start_all || true
  if health; then
    cexec rm -f "$MAINT"
    die "$1 - Datenbank aus $DUMP wiederhergestellt, altes Release $(basename "$OLD_IN") laeuft wieder"
  fi
  die "$1 - der Rueckfall ist fehlgeschlagen. Wartungsseite bleibt an. Dump: $DUMP ($CELL), Kopie auf dem Host: $HOST_DUMPS. Logs: incus exec $CELL -- journalctl -u php8.4-fpm -u caddy -u opennexus-worker -n 100"
}

# --------------------------------------------------------------------------
# 1. neues Release neben das alte
# --------------------------------------------------------------------------
step "Release $NEW_VERSION in die Zelle"
if [ "$DRY_RUN" = 0 ] && cexec test -f "$NEW_IN/.complete"; then
  note "liegt schon da"
else
  run incus file push --create-dirs --mode 0644 --uid 0 --gid 0 "$RELEASE" "$CELL$APP_DIR/releases/incoming/$(basename "$RELEASE")"
  crun tar -xzf "$APP_DIR/releases/incoming/$(basename "$RELEASE")" -C "$APP_DIR/releases" --no-same-owner
  crun rm -f "$APP_DIR/releases/incoming/$(basename "$RELEASE")"
  crun install -d -m 0750 -o nexus-cp -g nexus-cp "$NEW_IN/components/control-plane/var"
  crun touch "$NEW_IN/.complete"
fi

# --------------------------------------------------------------------------
# 2. Wartungsseite, Worker und Timer anhalten
# --------------------------------------------------------------------------
step "Wartungsseite an, Worker und Timer anhalten"
crun runuser -u nexus-cp -- touch "$MAINT"
maintenance_on=1
crun systemctl stop opennexus-tick-fast.timer opennexus-tick-slow.timer opennexus-backup.timer opennexus-digest.timer opennexus-pgdump.timer
crun systemctl stop opennexus-worker.service opennexus-tick-fast.service opennexus-tick-slow.service opennexus-backup.service opennexus-digest.service
stopped=1

# --------------------------------------------------------------------------
# 3. Dump (Sicherheitsnetz): erst jetzt, die Wartungsseite ist an und der Worker steht, es wird nichts mehr geschrieben
# --------------------------------------------------------------------------
step "Dump der Datenbank vor dem Update"
DUMP="$STATE_IN/dumps/pre-update-$(date -u +%Y%m%dT%H%M%SZ).dump"
if [ "$DRY_RUN" = 1 ]; then
  note "wuerde $DUMP schreiben und nach $HOST_DUMPS kopieren"
else
  # das Skript der NEUEN Version: ein Fehler im alten Dump-Skript (v0.1.12: Aufraeumen ohne Treffer) soll ein Update nicht
  # blockieren; pg_dump selbst haengt nicht vom Schema ab
  cexec runuser -u nexus-cp -- "$NEW_IN/deploy/pg-dump.sh" "$DUMP" || die "Dump fehlgeschlagen: nichts veraendert"
  run install -d -m 0700 -o root -g root "$HOST_DUMPS"
  incus file pull "$CELL$DUMP" "$HOST_DUMPS/$(basename "$DUMP")" && chmod 0600 "$HOST_DUMPS/$(basename "$DUMP")"
  # shellcheck disable=SC2012
  { ls -1t "$HOST_DUMPS"/pre-update-*.dump 2>/dev/null || true; } | tail -n +6 | while read -r old; do rm -f -- "$old"; done
  note "Kopie auf dem Host: $HOST_DUMPS/$(basename "$DUMP")"
fi

# --------------------------------------------------------------------------
# 4. Migrationen mit dem NEUEN Code (alles oder nichts: PostgreSQL kann DDL in einer Transaktion zurueckrollen)
# --------------------------------------------------------------------------
step "Cache waermen und migrieren (neues Release, noch nicht aktiv)"
if [ "$DRY_RUN" = 1 ]; then
  note "wuerde NEXUS_RELEASE=$NEW_IN nexus-console cache:warmup und doctrine:migrations:migrate --all-or-nothing ausfuehren"
else
  mig_ok=1
  cexec env NEXUS_RELEASE="$NEW_IN" nexus-console cache:warmup --no-interaction || mig_ok=0
  [ "$mig_ok" = 1 ] && { cexec env NEXUS_RELEASE="$NEW_IN" nexus-console doctrine:migrations:migrate --no-interaction --allow-no-migration --all-or-nothing || mig_ok=0; }
  if [ "$mig_ok" = 0 ]; then
    # nichts wurde umgeschaltet, die Migration ist zurueckgerollt: das alte Release wieder starten
    printf '\nFEHLER: Cache oder Migration des neuen Release fehlgeschlagen; das alte Release %s laeuft weiter.\n' "$(basename "$OLD_IN")" >&2
    start_all || true
    cexec rm -f "$MAINT" || true
    exit 1
  fi
fi

# --------------------------------------------------------------------------
# 5. Umschalten
# --------------------------------------------------------------------------
step "Umschalten auf $NEW_NAME"
if [ "$DRY_RUN" = 1 ]; then
  note "wuerde current auf $NEW_IN legen, deploy/activate.sh ausfuehren, PHP-FPM und Worker starten, Gesundheit pruefen, Wartungsseite aus"
else
  switch_to "$NEW_IN"
  cexec bash "$NEW_IN/deploy/activate.sh" "$NEW_IN" || rollback "Aktivierung der Konfiguration fehlgeschlagen"
  cexec nexus-console cache:warmup --no-interaction || rollback "cache:warmup fehlgeschlagen"
  start_all || rollback "Dienste starten fehlgeschlagen"
  step "Gesundheitspruefung"
  health || rollback "Gesundheitspruefung des neuen Release fehlgeschlagen"
  note "Control Plane $NEW_VERSION antwortet, Datenbank und Worker laufen"
  cexec rm -f "$MAINT"
  maintenance_on=0
  # auch ueber den Hauptport (ohne Wartungsseite)
  [ "$(cexec curl -fsS --max-time 5 http://127.0.0.1/api/v1/health 2>/dev/null || true)" = '{"ok":true}' ] || note "WARNUNG: Port 80 in der Zelle antwortet nicht wie erwartet (Wartungsseite? Caddy?)"
fi

# --------------------------------------------------------------------------
# 6. aufraeumen: aeltere Releases (das aktive und das vorherige bleiben immer)
# --------------------------------------------------------------------------
step "Alte Releases aufraeumen (behalte $KEEP aeltere)"
if [ "$DRY_RUN" = 1 ]; then
  note "wuerde alle bis auf $KEEP aeltere Releases ausser dem aktiven und dem vorherigen loeschen"
else
  mapfile -t all < <(cexec bash -c 'ls -1dt '"$APP_DIR"'/releases/opennexus-panel-* 2>/dev/null')
  keep=0
  for d in "${all[@]}"; do
    [ "$d" = "$NEW_IN" ] && continue
    keep=$((keep + 1))
    if [ "$keep" -gt "$KEEP" ] && [ "$d" != "$OLD_IN" ]; then
      case "$d" in "$APP_DIR"/releases/opennexus-panel-*) cexec rm -rf -- "$d"; note "entfernt: $(basename "$d")" ;; esac
    fi
  done
fi
echo
echo "Control Plane $NEW_VERSION ist aktiv. Rueckfall von Hand: incus exec $CELL -- ln -sfn $OLD_IN $APP_DIR/current && systemctl restart php8.4-fpm opennexus-worker"
: "$maintenance_on" "$stopped"
