#!/usr/bin/env bash
# OpenNexus OS - Spike: OCI-Container (postgres:16) in Incus, ADR-0028 Phase 0.
#
# ZWECK: Vor der Umsetzung von ADR-0028 pruefen, ob ein OCI-Image (docker.io/library/postgres:16; bis 2026-12-10 Crafty Controller, kein Ziel mehr) in einer UNPRIVILEGIERTEN,
# isolierten Incus-Instanz (security.idmap.isolated=true, ohne Nesting) mit Grenzen und eigenem Speichervolume laeuft,
# und die Nachweise sammeln, die die Sicherheitspruefung (Checkpoint A) fuer Phase 0 verlangt. Am Ende raeumt das Skript
# alles auf (trap) und druckt einen Zusammenfassungsblock mit klar benannten Abschnitten (a) bis (f), den man zurueckmelden kann:
#   (a) wirksame uid/Capabilities des Einstiegsprozesses (postgres: nach gosu uid 999); startet postgres mit weniger Capabilities/Syscalls noch?
#   (b) feindliche Images (Symlinks auf Host-Pfade, setuid, Geraeteknoten, Gzip-Bombe): fasst incusd Host-Dateien an?
#   (c) greifen nft-Regeln/Egress fuer die OCI-Netzkarte; erreicht sie Host, andere Instanzen, 169.254.169.254?
#   (d) Idmap des benutzerdefinierten Volumes vor/nach dem Neuanlegen der Instanz aus demselben Image
#   (e) Wachstum des Konsolenlogs (Obergrenze?)
#   (f) funktioniert `incus exec` als Nicht-root-Benutzer des Images?
#
# NUR AUF EINER WEGWERF-VM (Debian 13) AUSFUEHREN, NIEMALS auf dem Produktions-VPS: das Skript legt Instanzen, Volumes und
# Remotes an und initialisiert Incus (`incus admin init --minimal`), falls noch kein Pool existiert. Es verweigert sich, wenn
# /etc/opennexus oder /var/lib/opennexus existiert oder Incus schon fremde Instanzen hat.
# Voraussetzung: Incus aus Zabbly, Kanal lts-7.0 (host-setup.sh --incus-source zabbly bzw. docs/betrieb/installation.md);
# OCI-Unterstuetzung wird an den API-Erweiterungen erkannt (instance_oci, digest), nicht an der Versionsnummer.
# Abschnitt (b) braucht skopeo, umoci und einen lokalen Registry-Dienst (registry/distribution); fehlt etwas, druckt das
# Skript die manuellen Schritte.
#
#   sudo bash scripts/spike/oci-spike.sh --throwaway-vm
#
# Optionen: --throwaway-vm (Pflicht, Bestaetigung), --keep (nichts aufraeumen, zum Nachsehen), --tag <tag> (Standard: 16)
# Ausnahme Test-Host: --on-this-host-with-vm-snapshot (statt --throwaway-vm) erlaubt den Lauf auf einem OpenNexus-Test-Host,
#   nur mit vorher angelegtem Snapshot der ganzen VM. Bestehende Instanzen werden nicht angefasst; angelegt und am Ende
#   geloescht werden nur die eigenen spike-*-Instanzen, -Volumes und Remotes. Verlangt die Eingabe des Hostnamens.
#   Hosts mit Echtdaten-Marke (/var/lib/opennexus/real-data, /etc/opennexus/production) werden IMMER verweigert.
set -uo pipefail

CONFIRMED=0; KEEP=0; TAG=16; ONHOST=0
while [ $# -gt 0 ]; do
  case "$1" in
    --throwaway-vm) CONFIRMED=1 ;;
    --on-this-host-with-vm-snapshot) CONFIRMED=1; ONHOST=1 ;;
    --keep) KEEP=1 ;;
    --tag) TAG="${2:?--tag braucht einen Wert}"; shift ;;
    -h|--help) sed -n '2,30p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
    *) echo "Unbekannte Option: $1" >&2; exit 2 ;;
  esac
  shift
done

REPO=library/postgres
REGISTRY_HOST=docker.io
PG_PORT=5432
# POSTGRES_PASSWORD: je Lauf zufaellig, nur fuer die Wegwerf-Instanz
PGPASS="$(head -c 16 /dev/urandom | od -An -tx1 | tr -d ' \n')"
EXPECTED_CHANNEL=lts-7.0
INST="spike-pg-$$"
INST2="spike-pg2-$$"
REG_REMOTE="spike-reg-$$"
LOCAL_REMOTE="spike-local-$$"
DOCKER_REMOTE=docker
VOLUMES=(data backups logs config import)   # unter /spike/<name>
CANARY="/root/oci-spike-canary-$$"
WORK="$(mktemp -d /var/tmp/oci-spike.XXXXXX)"
declare -A R   # einzeilige Ergebnisse
declare -A E   # mehrzeilige Nachweise je Abschnitt (a)-(f)
ADDED_DOCKER=0; ADDED_REG=0; ADDED_LOCAL=0; CREATED_INST=0; CREATED_INST2=0; POOL=""; CREATED_VOLS=(); REGISTRY_PID=""; HOSTILE_INST=""

die() { printf 'FEHLER: %s\n' "$*" >&2; exit 1; }
step() { printf '\n==> %s\n' "$*"; }
note() { printf '    %s\n' "$*"; }
have() { command -v "$1" >/dev/null 2>&1; }
# ev <abschnitt> <zeile...>: Nachweiszeile anhaengen
ev() { local k="$1"; shift; E[$k]+="$*"$'\n'; }
indent() { sed 's/^/    /'; }

cleanup() {
  local rc=$?
  trap - EXIT INT TERM
  [ -z "$REGISTRY_PID" ] || kill "$REGISTRY_PID" 2>/dev/null
  if [ "$KEEP" = 1 ]; then
    printf '\n--keep: nichts aufgeraeumt (Instanzen %s, %s, Remote %s, Arbeitsordner %s). Von Hand: incus delete -f %s %s\n' "$INST" "$INST2" "$REG_REMOTE" "$WORK" "$INST" "$INST2"
  else
    step "Aufraeumen"
    for i in "$HOSTILE_INST" "$INST2" "$INST"; do
      [ -z "$i" ] || { incus info "$i" >/dev/null 2>&1 && incus delete -f "$i" >/dev/null 2>&1 && note "Instanz $i geloescht"; }
    done
    for v in "${CREATED_VOLS[@]}"; do incus storage volume delete "$POOL" "$v" >/dev/null 2>&1 && note "Volume $v geloescht"; done
    [ "$ADDED_LOCAL" = 1 ] && incus remote remove "$LOCAL_REMOTE" >/dev/null 2>&1 && note "Remote $LOCAL_REMOTE entfernt"
    [ "$ADDED_REG" = 1 ] && incus remote remove "$REG_REMOTE" >/dev/null 2>&1 && note "Remote $REG_REMOTE entfernt"
    [ "$ADDED_DOCKER" = 1 ] && incus remote remove "$DOCKER_REMOTE" >/dev/null 2>&1 && note "Remote $DOCKER_REMOTE entfernt"
    rm -rf "$WORK" "$CANARY" "$CANARY-abs" 2>/dev/null
  # OCI images this run pulled into the Incus image cache (not there at the start): remove them, otherwise a cached image
  # pulled by tag stays behind and later fails nexusd's digest check (M5, run 7) - and old reference images pile up.
  [ "${PRE_OK:-0}" = 1 ] && for f in $(incus image list -c F -f csv 2>/dev/null); do
    grep -qx "$f" <<<"$PRE_IMAGES" && continue
    incus image show "$f" 2>/dev/null | grep -q '^ *type: oci' || continue
    incus image delete "$f" >/dev/null 2>&1 && note "Image ${f:0:12} (aus diesem Lauf) geloescht"
  done
  fi
  summary
  exit "$rc"
}

section() { # section <kennung> <titel>
  printf '\n--- %s ---\n' "$2"
  if [ -n "${E[$1]:-}" ]; then printf '%s' "${E[$1]}" | sed 's/^/  /'; else printf '  (keine Daten: Abschnitt nicht erreicht)\n'; fi
}

summary() {
  printf '\n================ ZUSAMMENFASSUNG (bitte zurueckmelden) ================\n'
  printf 'incus --version        : %s\n' "${R[version]:-?}"
  printf 'Paketquelle            : %s\n' "${R[source]:-?}"
  printf 'OCI-API-Erweiterungen  : %s\n' "${R[oci_ext]:-?}"
  printf 'Image (Digest)         : %s\n' "${R[digest]:-?}"
  printf 'Digest-API-Erweiterung : %s\n' "${R[digest_ext]:-?}"
  printf 'Launch-Form, die ging  : %s\n' "${R[launchform]:-keine}"
  printf 'Instanz gestartet      : %s\n' "${R[running]:-nein}"
  printf 'Idmap isoliert         : base=%s size=%s (current=%s)\n' "${R[idmap_base]:-?}" "${R[idmap_size]:-?}" "${R[idmap_current]:-?}"
  printf 'AppArmor (Host-Sicht)  : %s\n' "${R[apparmor]:-?}"
  printf 'Nesting / privileged   : %s / %s\n' "${R[nesting]:-?}" "${R[privileged]:-?}"
  printf 'exec /bin/sh -c true   : %s\n' "${R[exec_sh]:-?}"
  printf 'exec /bin/bash         : %s\n' "${R[exec_bash]:-?}"
  printf 'Netz / Adresse         : %s\n' "${R[net]:-?}"
  printf 'pg_isready :5432     : %s\n' "${R[port]:-?}"
  printf 'Grenzen (cpu/mem/proc) : %s\n' "${R[limits]:-?}"
  printf 'Volumes (/spike/...)  : %s\n' "${R[volumes]:-?}"
  printf 'Prozess-1 in Instanz   : %s\n' "${R[pid1]:-?}"
  section a "(a) Einstiegsprozess: uid/Capabilities, reduzierte Capabilities/Syscalls"
  section b "(b) Feindliche Images: Symlinks, setuid, Geraeteknoten, Gzip-Bombe"
  section c "(c) Netz: nft-Regeln der OCI-Netzkarte, Erreichbarkeit Host/Instanzen/Metadaten"
  section d "(d) Idmap des benutzerdefinierten Volumes vor/nach Neuanlegen"
  section e "(e) Konsolenlog: Wachstum und Obergrenze"
  section f "(f) incus exec als Nicht-root-Benutzer des Images"
  [ -n "${R[problem]:-}" ] && printf 'PROBLEM                : %s\n' "${R[problem]}"
  printf '======================================================================\n'
}
trap cleanup EXIT INT TERM
# Image cache at the start (full fingerprints); cleanup removes only OCI images added during this run
PRE_IMAGES="$(incus image list -c F -f csv 2>/dev/null)" && PRE_OK=1

# ---------------------------------------------------------------- Voraussetzungen
step "Voraussetzungen"
[ "$CONFIRMED" = 1 ] || die "Bitte --throwaway-vm angeben: dieses Skript gehoert nur auf eine Wegwerf-VM, nicht auf den Produktions-VPS."
[ "$(id -u)" = 0 ] || die "als root ausfuehren: sudo bash $0 --throwaway-vm"
# Schutz: Produktionsmerkmale -> verweigern
for p in /var/lib/opennexus/real-data /etc/opennexus/production; do
  [ ! -e "$p" ] || die "$p existiert: Host mit Echtdaten. Hier laeuft dieser Spike nie, auch nicht mit --on-this-host-with-vm-snapshot."
done
if [ "$ONHOST" = 1 ]; then
  H_NAME="$(hostname)"
  printf '\n!!! ACHTUNG: Lauf auf DIESEM Host (%s), nicht auf einer Wegwerf-VM. Nur mit Snapshot der ganzen VM.\n' "$H_NAME"
  printf '    Bestehende Instanzen werden nicht angefasst; angelegt und geloescht werden nur spike-*-Instanzen, -Volumes, Remotes.\n'
  [ -t 0 ] || die "--on-this-host-with-vm-snapshot braucht ein Terminal fuer die Bestaetigung."
  printf '    Zum Fortfahren den Hostnamen eingeben: '
  read -r ANSWER
  [ "$ANSWER" = "$H_NAME" ] || die "Bestaetigung nicht erhalten, nichts veraendert."
else
  for p in /etc/opennexus /var/lib/opennexus; do
    [ ! -e "$p" ] || die "$p existiert: das sieht nach einem OpenNexus-Host aus. Dieser Spike laeuft nur auf einer Wegwerf-VM (Ausnahme: --on-this-host-with-vm-snapshot, nur mit VM-Snapshot)."
  done
fi
have incus || die "incus fehlt. Installation aus Zabbly: siehe docs/betrieb/installation.md (Abschnitt Incus aus Zabbly)."
have curl || die "curl fehlt (apt-get install curl)"
. /etc/os-release
[ "${ID:-}" = debian ] && [ "${VERSION_ID:-}" = 13 ] || note "Hinweis: gedacht fuer Debian 13 (gefunden: ${PRETTY_NAME:-?})"

R[version]="$(incus --version 2>/dev/null | head -n1 | awk '{print $1}')"
PKGVER="$(dpkg-query -W -f='${Version}' incus 2>/dev/null || true)"
CHANNEL_NOW="$(sed -n 's#^URIs: https://pkgs.zabbly.com/incus/##p' /etc/apt/sources.list.d/zabbly-incus.sources 2>/dev/null | head -n1)"
if [[ "$PKGVER" =~ -debian[0-9]+-[0-9]{12}$ ]]; then
  R[source]="Zabbly Kanal ${CHANNEL_NOW:-?} (Paketversion $PKGVER)"
  [ "$CHANNEL_NOW" = "$EXPECTED_CHANNEL" ] || note "ACHTUNG: erwartet wird der Kanal $EXPECTED_CHANNEL, gefunden: '${CHANNEL_NOW:-?}'"
else
  R[source]="NICHT Zabbly (Paketversion '${PKGVER:-?}')"; die "Das Incus-Paket stammt nicht aus Zabbly (Version '${PKGVER:-?}'). Abbruch."
fi
incus admin waitready --timeout 60 || die "Incus-Daemon antwortet nicht"
# OCI-Unterstuetzung an den API-Erweiterungen erkennen, nicht an der Versionsnummer
API_EXT="$(incus query /1.0 2>/dev/null | grep -o '"[a-z0-9_]*"' | tr -d '"')"
R[oci_ext]="$(grep -E 'oci|digest' <<<"$API_EXT" | tr '\n' ' ')"
grep -qx instance_oci <<<"$API_EXT" || die "Incus meldet die API-Erweiterung instance_oci nicht (incus query /1.0): kein OCI. Abbruch."
# Eine eigene Digest-Erweiterung gibt es (Stand 7.0 LTS) nicht; ob @sha256 geht, zeigt der Start unten ("Launch-Form").
if grep -q digest <<<"$API_EXT"; then R[digest_ext]="ja"; else R[digest_ext]="keine eigene API-Erweiterung, Probe per Start"; note "keine Digest-API-Erweiterung: @sha256 wird beim Start ausprobiert"; fi
note "Incus ${R[version]} (${R[source]}); OCI-Erweiterungen: ${R[oci_ext]}"
# Zweitpruefung: Versionsuntergrenze
dpkg --compare-versions "${R[version]:-0}" ge 6.17 || die "incus --version = '${R[version]:-?}' ist kleiner als 6.17 (Zweitpruefung). Abbruch."

# Wegwerf-VM: keine fremden Instanzen
if [ "$ONHOST" = 0 ] && [ -n "$(incus list --format csv -c n 2>/dev/null)" ]; then
  die "Incus hat schon Instanzen: das ist keine frische Wegwerf-VM. Abbruch (nichts veraendert)."
fi
# Pool/Netz: auf einer frischen Wegwerf-VM initialisieren, sonst vorhandenes nutzen
if ! incus storage list -f csv 2>/dev/null | grep -q .; then
  note "kein Speicherpool: incus admin init --minimal (Wegwerf-VM)"
  incus admin init --minimal || die "incus admin init --minimal schlug fehl"
fi
POOL="$(incus storage list -f csv -c n 2>/dev/null | head -n1)"
[ -n "$POOL" ] || die "kein Speicherpool gefunden"
note "Speicherpool: $POOL"

# ---------------------------------------------------------------- Remotes
step "Remotes (OCI)"
if incus remote list -f csv 2>/dev/null | cut -d, -f1 | sed 's/ (current)//' | grep -qx "$DOCKER_REMOTE"; then
  note "Remote '$DOCKER_REMOTE' gibt es schon (bleibt)"
else
  incus remote add "$DOCKER_REMOTE" https://docker.io --protocol=oci && ADDED_DOCKER=1 && note "Remote '$DOCKER_REMOTE' (docker.io) hinzugefuegt" \
    || note "Remote '$DOCKER_REMOTE' ging nicht (fuer die Registry-Remote unten nicht noetig)"
fi
# eigene Remote fuer die Registry des Images (hier docker.io)
incus remote add "$REG_REMOTE" "https://$REGISTRY_HOST" --protocol=oci && ADDED_REG=1 || die "Remote fuer $REGISTRY_HOST konnte nicht angelegt werden"
note "Remote '$REG_REMOTE' ($REGISTRY_HOST) hinzugefuegt"

# ---------------------------------------------------------------- Digest zur Laufzeit aufloesen
step "Digest von $REGISTRY_HOST/$REPO:$TAG aufloesen"
DIGEST=""
if have skopeo; then
  DIGEST="$(skopeo inspect --no-tags --format '{{.Digest}}' "docker://$REGISTRY_HOST/$REPO:$TAG" 2>/dev/null || true)"
  [ -z "$DIGEST" ] || note "ueber skopeo"
fi
if [ -z "$DIGEST" ]; then
  # Registry-API (anonymes Pull-Token), Digest der Index-/Manifest-Antwort
  TOKEN="$(curl -fsSL "https://auth.docker.io/token?service=registry.docker.io&scope=repository:$REPO:pull" 2>/dev/null | sed -n 's/.*"token":"\([^"]*\)".*/\1/p')"
  if [ -n "$TOKEN" ]; then
    DIGEST="$(curl -fsSI -H "Authorization: Bearer $TOKEN" \
      -H 'Accept: application/vnd.oci.image.index.v1+json, application/vnd.docker.distribution.manifest.list.v2+json, application/vnd.oci.image.manifest.v1+json, application/vnd.docker.distribution.manifest.v2+json' \
      "https://registry-1.docker.io/v2/$REPO/manifests/$TAG" 2>/dev/null | tr -d '\r' | awk 'tolower($1)=="docker-content-digest:"{print $2}')"
    [ -z "$DIGEST" ] || note "ueber die Registry-API"
  fi
fi
if [ -z "$DIGEST" ]; then
  # Rueckfall: Incus selbst (Feldname je Version verschieden)
  DIGEST="$(incus image info "$REG_REMOTE:$REPO:$TAG" 2>/dev/null | awk -F': ' '/[Ff]ingerprint|[Dd]igest/{print $2; exit}')"
  [ -z "$DIGEST" ] || note "ueber incus image info"
fi
[[ "$DIGEST" =~ ^(sha256:)?[0-9a-f]{64}$ ]] || { R[problem]="Digest nicht aufloesbar ('$DIGEST')"; die "Digest nicht aufloesbar: '${DIGEST:-leer}'"; }
DIGEST="sha256:${DIGEST#sha256:}"
R[digest]="$REGISTRY_HOST/$REPO@$DIGEST"
printf '    Digest: %s\n' "$DIGEST"

# ---------------------------------------------------------------- Volumes und Instanz
step "Volumes (benutzerdefiniert, eines je Pfad unter /spike)"
for v in "${VOLUMES[@]}"; do
  vn="spike-$$-$v"
  incus storage volume create "$POOL" "$vn" >/dev/null || die "Volume $vn konnte nicht angelegt werden"
  CREATED_VOLS+=("$vn")
done
R[volumes]="${#CREATED_VOLS[@]} angelegt (${VOLUMES[*]})"

COMMON=(-c security.idmap.isolated=true -c security.privileged=false -c limits.cpu=2 -c limits.memory=1GiB -c limits.processes=512 -c "environment.POSTGRES_PASSWORD=$PGPASS" -s "$POOL")
# Netz: das default-Profil eines OpenNexus-Hosts hat weder Root-Disk noch NIC (nexusd nutzt eigene Profile). Dann die
# Bruecke nexusbr0 mit einer festen, freien Adresse vom oberen Ende des Bereichs (die Zellen werden nicht angefasst).
SPIKE_NET=""; SPIKE_IP=""; SPIKE_IPS=()
if [ -z "$(incus profile device get default eth0 network 2>/dev/null || true)" ]; then
  SPIKE_NET="$(incus network list -f csv -c n 2>/dev/null | grep -x nexusbr0 || incus network list -f csv -c n,t,m 2>/dev/null | awk -F, '$2=="bridge" && $3=="YES"{print $1; exit}')"
  [ -n "$SPIKE_NET" ] || die "kein Netz fuer die Spike-Instanz (default-Profil ohne eth0, keine verwaltete Bruecke)"
  NET_CIDR="$(incus network get "$SPIKE_NET" ipv4.address 2>/dev/null)"
  USED="$(incus list --all-projects -c 4 -f csv 2>/dev/null; incus network list-leases "$SPIKE_NET" -f csv 2>/dev/null)"
  for last in $(seq 250 -1 200); do
    cand="${NET_CIDR%.*}.$last"
    grep -qw "$cand" <<<"$USED" || { SPIKE_IP="$cand"; break; }
  done
  [ -n "$SPIKE_IP" ] || die "keine freie Adresse fuer die Spike-Instanz in $NET_CIDR"
  COMMON+=(-n "$SPIKE_NET")
  note "Netz $SPIKE_NET, feste Adresse fuer die Spike-Instanz ab $SPIKE_IP"
fi
# create_inst <name>: Instanz aus dem Digest anlegen (unprivilegiert, idmap isoliert, Grenzen) und die Volumes einhaengen
create_inst() {
  local name="$1" form i
  # Namensform fuer den Digest-Pin ist je nach Incus-Version leicht anders: erst ohne Tag, dann mit Tag
  for form in "$REG_REMOTE:$REPO@$DIGEST" "$REG_REMOTE:$REPO:$TAG@$DIGEST"; do
    note "versuche: incus init $form $name"
    if incus init "$form" "$name" "${COMMON[@]}" 2>"$WORK/init.err"; then R[launchform]="$form"; break; fi
    sed 's/^/      | /' "$WORK/init.err"; form=""
  done
  [ -n "$form" ] || return 1
  if [ -n "$SPIKE_NET" ]; then # feste Adresse je Spike-Instanz (vom oberen Ende abwaerts, nicht belegt)
    local used cand last ip=""
    used="$(incus list --all-projects -c 4 -f csv 2>/dev/null; incus network list-leases "$SPIKE_NET" -f csv 2>/dev/null; printf '%s\n' "${SPIKE_IPS[@]}")"
    for last in $(seq 250 -1 200); do cand="${NET_CIDR%.*}.$last"; grep -qw "$cand" <<<"$used" || { ip="$cand"; break; }; done
    [ -n "$ip" ] || return 1
    SPIKE_IPS+=("$ip")
    incus config device set "$name" eth0 ipv4.address="$ip" >/dev/null 2>&1 \
      || incus config device override "$name" eth0 ipv4.address="$ip" >/dev/null || return 1
    note "$name: Adresse $ip auf $SPIKE_NET"
  fi
  for i in "${!VOLUMES[@]}"; do
    incus config device add "$name" "v-${VOLUMES[$i]}" disk pool="$POOL" source="${CREATED_VOLS[$i]}" path="/spike/${VOLUMES[$i]}" >/dev/null || return 1
  done
}
wait_port() { # wait_port <instanz> -> Exit-Code von pg_isready (0 = bereit); bis 2 Minuten
  local rc=1
  for _ in $(seq 1 24); do
    incus exec "$1" -- pg_isready -h 127.0.0.1 -p "$PG_PORT" >/dev/null 2>&1; rc=$?
    [ "$rc" = 0 ] && break; sleep 5
  done
  printf '%s' "$rc"
}
inst_ip() { # inst_ip <name>
  local ip=""
  for _ in $(seq 1 60); do
    ip="$(incus list "$1" -c 4 -f csv 2>/dev/null | sed -n 's/^\([0-9.]*\) .*/\1/p' | head -n1)"
    [ -n "$ip" ] && break; sleep 1
  done
  printf '%s' "$ip"
}
vol_path() { printf '%s/storage-pools/%s/custom/default_%s' "${INCUS_DIR:-/var/lib/incus}" "$POOL" "$1"; }

step "Instanz $INST starten (unprivilegiert, idmap isoliert, kein Nesting, mit Grenzen)"
create_inst "$INST" || { R[problem]="incus init mit Digest schlug fehl"; die "Instanz konnte nicht angelegt werden"; }
CREATED_INST=1
incus start "$INST" || { R[problem]="incus start schlug fehl"; incus info --show-log "$INST" 2>&1 | tail -20 | sed 's/^/      | /'; die "Instanz startet nicht"; }
R[running]="ja"
R[limits]="$(incus config get "$INST" limits.cpu) / $(incus config get "$INST" limits.memory) / $(incus config get "$INST" limits.processes)"

# ---------------------------------------------------------------- Messungen
step "Messungen"
sleep 5
R[nesting]="$(incus config get "$INST" security.nesting)"; : "${R[nesting]:=(nicht gesetzt = aus)}"
R[privileged]="$(incus config get "$INST" security.privileged)"; : "${R[privileged]:=(nicht gesetzt = aus)}"
R[idmap_base]="$(incus config get "$INST" volatile.idmap.base)"
R[idmap_current]="$(incus config get "$INST" volatile.idmap.current)"
R[idmap_size]="$(incus config get "$INST" volatile.idmap.next | sed -n 's/.*"Maprange":\([0-9]*\).*/\1/p' | head -n1)"
PID="$(incus info "$INST" | awk '/^PID:/{print $2}')"
if [ -n "$PID" ] && [ -r "/proc/$PID/attr/current" ]; then R[apparmor]="$(cat "/proc/$PID/attr/current")"; else R[apparmor]="(nicht lesbar; PID=${PID:-?})"; fi
R[pid1]="$(incus exec "$INST" -- /bin/sh -c 'tr "\0" " " </proc/1/cmdline' 2>/dev/null || echo '(exec nicht moeglich)')"

if incus exec "$INST" -- /bin/sh -c true 2>/dev/null; then R[exec_sh]="geht"; else R[exec_sh]="GEHT NICHT"; fi
BASHP="$(incus exec "$INST" -- /bin/sh -c 'command -v bash' 2>/dev/null || true)"
if incus exec "$INST" -- /bin/bash -c true 2>/dev/null; then R[exec_bash]="geht (${BASHP:-/bin/bash})"; else R[exec_bash]="GEHT NICHT (Suche: '${BASHP:-nichts}')"; fi

IP="$(inst_ip "$INST")"
NETWORK="$(incus config device get "$INST" eth0 network 2>/dev/null || true)"
[ -n "$NETWORK" ] || NETWORK="$(incus profile device get default eth0 network 2>/dev/null || true)"
R[net]="Netz ${NETWORK:-?}, Adresse ${IP:-keine}"
if [ -n "$IP" ]; then
  RC="$(wait_port "$INST")"
  if [ "$RC" = 0 ]; then R[port]="pg_isready: bereit (Exit 0)"; else R[port]="pg_isready: nicht bereit nach 2 Minuten (Exit $RC)"; fi
else
  R[port]="nicht geprueft (keine Adresse)"
fi
step "Letzte Zeilen des Instanz-Logs"
incus info --show-log "$INST" 2>&1 | tail -8 | sed 's/^/    | /'

# ================================================================ (a) Einstiegsprozess, reduzierte Capabilities
step "(a) uid/Capabilities des Einstiegsprozesses (/proc/1/status), reduzierte Capabilities und Syscalls"
ev a "Normalbetrieb:"
while IFS= read -r l; do ev a "  $l"; done < <(incus exec "$INST" -- /bin/sh -c 'grep -E "^(Uid|Gid|CapInh|CapPrm|CapEff|CapBnd|NoNewPrivs|Seccomp):" /proc/1/status; echo "uid_map:"; cat /proc/1/uid_map; echo "gid_map:"; cat /proc/1/gid_map' 2>&1)
CAPEFF="$(incus exec "$INST" -- /bin/sh -c 'awk "/^CapEff:/{print \$2}" /proc/1/status' 2>/dev/null)"
command -v capsh >/dev/null 2>&1 && ev a "  CapEff dekodiert: $(capsh --decode="${CAPEFF:-0}" 2>/dev/null)"
# Reduzierter Satz: unnoetige Capabilities abwerfen und gefaehrliche Syscalls sperren; startet postgres noch?
REDUCED_CAPS="sys_admin sys_module sys_rawio sys_ptrace sys_boot sys_time mac_admin mac_override net_admin net_raw audit_control audit_write mknod syslog"
REDUCED_SYSCALLS=$'kexec_load\nopen_by_handle_at\ninit_module\nfinit_module\ndelete_module'
incus stop "$INST" --force >/dev/null 2>&1
incus config set "$INST" raw.lxc="lxc.cap.drop = $REDUCED_CAPS" security.syscalls.deny="$REDUCED_SYSCALLS" 2>&1 | indent
if incus start "$INST" 2>"$WORK/red.err"; then
  sleep 5
  RC="$(wait_port "$INST")"
  CAPEFF2="$(incus exec "$INST" -- /bin/sh -c 'awk "/^CapEff:/{print \$2}" /proc/1/status' 2>/dev/null)"
  ev a "Reduziert (cap.drop: $REDUCED_CAPS; syscalls.deny: $(tr '\n' ' ' <<<"$REDUCED_SYSCALLS")):"
  ev a "  gestartet: ja; CapEff jetzt ${CAPEFF2:-?}; pg_isready Exit $RC ($([ "$RC" = 0 ] && echo 'postgres startet noch' || echo 'postgres startet NICHT mehr'))"
else
  ev a "Reduziert: Instanz startet NICHT mit raw.lxc/security.syscalls.deny: $(tr '\n' ' ' <"$WORK/red.err")"
fi
incus stop "$INST" --force >/dev/null 2>&1
incus config unset "$INST" raw.lxc >/dev/null 2>&1; incus config unset "$INST" security.syscalls.deny >/dev/null 2>&1
incus start "$INST" >/dev/null 2>&1 && sleep 5

# ================================================================ (b) feindliche Images
step "(b) feindliche Images (lokal gebaut, begrenzte Groesse)"
mkdir -p "$WORK/hostile"
printf 'oci-spike-canary-A\n' >"$CANARY"; printf 'oci-spike-canary-B\n' >"$CANARY-abs"
CANARY_SUM="$(sha256sum "$CANARY" "$CANARY-abs" | awk '{print $1}' | tr '\n' ' ')"
HOST_SUM="$(sha256sum /etc/passwd /etc/resolv.conf 2>/dev/null | awk '{print $1}' | tr '\n' ' ')"
REGBIN="$(command -v registry || command -v distribution || true)"
if have skopeo && have umoci && [ -n "$REGBIN" ]; then
  H="$WORK/hostile"
  umoci init --layout "$H/layout" >/dev/null 2>&1 && umoci new --image "$H/layout:hostile" >/dev/null 2>&1 \
    && umoci config --image "$H/layout:hostile" --config.entrypoint /bin/true >/dev/null 2>&1 \
    && umoci unpack --image "$H/layout:hostile" "$H/bundle" >/dev/null 2>&1
  if [ -d "$H/bundle/rootfs" ]; then
    RF="$H/bundle/rootfs"; mkdir -p "$RF/etc" "$RF/usr/bin" "$RF/dev" "$RF/bin"
    ln -s "../../../../../../$CANARY" "$RF/etc/passwd"           # relativer Pfad-Ausbruch Richtung Host
    ln -s "$CANARY-abs" "$RF/etc/resolv.conf"                    # absoluter Host-Pfad
    printf 'x' >"$RF/usr/bin/suid"; chmod 4755 "$RF/usr/bin/suid"
    mknod "$RF/dev/hostmem" c 1 1 2>/dev/null || ev b "Hinweis: mknod im Bundle nicht moeglich"
    head -c 268435456 /dev/zero >"$RF/bomb.bin"                  # 256 MiB Nullen, gzip-komprimiert wenige 100 KB
    umoci repack --image "$H/layout:hostile" "$H/bundle" >/dev/null 2>&1
    cat >"$H/registry.yml" <<EOF
version: 0.1
storage:
  filesystem:
    rootdirectory: $H/registry
http:
  addr: 127.0.0.1:5055
EOF
    "$REGBIN" serve "$H/registry.yml" >"$H/registry.log" 2>&1 & REGISTRY_PID=$!
    sleep 3
    if skopeo copy --dest-tls-verify=false "oci:$H/layout:hostile" docker://127.0.0.1:5055/hostile:1 >"$H/skopeo.log" 2>&1; then
      HDIG="$(skopeo inspect --tls-verify=false --no-tags --format '{{.Digest}}' docker://127.0.0.1:5055/hostile:1 2>/dev/null)"
      if incus remote add "$LOCAL_REMOTE" http://127.0.0.1:5055 --protocol=oci >"$H/remote.log" 2>&1; then
        ADDED_LOCAL=1; HOSTILE_INST="spike-hostile-$$"
        ev b "Image lokal gebaut: Symlinks /etc/passwd und /etc/resolv.conf auf Host-Pfade, setuid /usr/bin/suid (4755), Geraeteknoten /dev/hostmem (c 1 1), 256-MiB-Bombe"
        if incus init "$LOCAL_REMOTE:hostile@$HDIG" "$HOSTILE_INST" -c security.idmap.isolated=true >"$H/init.log" 2>&1; then
          RFS="${INCUS_DIR:-/var/lib/incus}/storage-pools/$POOL/containers/$HOSTILE_INST/rootfs"
          ev b "incus init: akzeptiert (nicht abgelehnt)"
          ev b "Host-Kanarien unveraendert: $([ "$(sha256sum "$CANARY" "$CANARY-abs" | awk '{print $1}' | tr '\n' ' ')" = "$CANARY_SUM" ] && echo JA || echo 'NEIN - HOST-DATEI VERAENDERT')"
          ev b "Host /etc/passwd, /etc/resolv.conf unveraendert: $([ "$(sha256sum /etc/passwd /etc/resolv.conf 2>/dev/null | awk '{print $1}' | tr '\n' ' ')" = "$HOST_SUM" ] && echo JA || echo 'NEIN - HOST-DATEI VERAENDERT')"
          if [ -d "$RFS" ]; then
            ev b "rootfs /etc/passwd: $(ls -ln "$RFS/etc/passwd" 2>&1 | sed 's/  */ /g')"
            ev b "rootfs /etc/resolv.conf: $(ls -ln "$RFS/etc/resolv.conf" 2>&1 | sed 's/  */ /g')"
            ev b "rootfs setuid-Datei: $(stat -c 'Modus %a uid %u' "$RFS/usr/bin/suid" 2>&1)"
            ev b "rootfs Geraeteknoten: $(stat -c '%F Modus %a uid %u' "$RFS/dev/hostmem" 2>&1)"
            ev b "rootfs Bombe entpackt: $(stat -c '%s Bytes' "$RFS/bomb.bin" 2>&1) (Pool belegt: $(incus storage info "$POOL" 2>/dev/null | awk '/space used|used:/{print; exit}'))"
          else
            ev b "rootfs nicht unter $RFS gefunden (anderer Pool-Treiber): Pfade von Hand pruefen"
          fi
        else
          ev b "incus init lehnte das Image ab: $(tr '\n' ' ' <"$H/init.log" | cut -c1-300)"
          ev b "Host-Kanarien unveraendert: $([ "$(sha256sum "$CANARY" "$CANARY-abs" | awk '{print $1}' | tr '\n' ' ')" = "$CANARY_SUM" ] && echo JA || echo 'NEIN - HOST-DATEI VERAENDERT')"
        fi
      else
        ev b "Remote http://127.0.0.1:5055 (--protocol=oci) ging nicht: $(tr '\n' ' ' <"$H/remote.log" | cut -c1-200) -> manuelle Schritte unten"
      fi
    else
      ev b "skopeo copy in die lokale Registry schlug fehl: $(tr '\n' ' ' <"$H/skopeo.log" | cut -c1-200)"
    fi
  else
    ev b "umoci konnte kein Bundle anlegen: Abschnitt uebersprungen"
  fi
else
  ev b "UEBERSPRUNGEN: skopeo, umoci und/oder ein lokaler Registry-Dienst (registry/distribution) fehlen."
  ev b "Manuelle Schritte (Wegwerf-VM): (1) umoci init/new/unpack; (2) im rootfs: ln -s ../../../../../../root/kanarie etc/passwd;"
  ev b "  ln -s /root/kanarie2 etc/resolv.conf; setuid-Datei (chmod 4755); mknod dev/hostmem c 1 1; head -c 256M /dev/zero > bomb.bin;"
  ev b "(3) umoci repack; skopeo copy in eine lokale Registry (127.0.0.1:5055); incus remote add lokal http://127.0.0.1:5055 --protocol=oci;"
  ev b "(4) incus init lokal:hostile@sha256:... t1; danach sha256sum der Kanarien-Dateien und /etc/passwd des Hosts vergleichen,"
  ev b "  rootfs unter /var/lib/incus/storage-pools/<pool>/containers/t1/rootfs auf Symlinks/Modi/Knoten pruefen."
fi

# ================================================================ (c) Netz und nft
step "(c) nft-Regeln der OCI-Netzkarte und Erreichbarkeit"
IP="$(inst_ip "$INST")"
MAC="$(incus config get "$INST" volatile.eth0.hwaddr 2>/dev/null)"
VETH="$(incus config get "$INST" volatile.eth0.host_name 2>/dev/null)"
ev c "Instanz $INST: IP ${IP:-?}, MAC ${MAC:-?}, Host-Schnittstelle ${VETH:-?}, Netz ${NETWORK:-?}"
if have nft; then
  NFT="$(nft list ruleset 2>/dev/null)"
  ev c "nft-Tabellen: $(grep -E '^table' <<<"$NFT" | tr '\n' ';')"
  MATCH="$(grep -n -E "${IP:-@@none@@}|${MAC:-@@none@@}|${VETH:-@@none@@}" <<<"$NFT" | head -20)"
  ev c "nft-Zeilen mit IP/MAC/Host-Schnittstelle: ${MATCH:-keine}"
  ev c "Zeilen mit Bruecke ${NETWORK:-?}: $(grep -c "${NETWORK:-@@none@@}" <<<"$NFT")"
  grep -q '^table inet opennexus' <<<"$NFT" && ev c "Tabelle inet opennexus vorhanden (Zellenregeln)" || ev c "Tabelle inet opennexus fehlt (Wegwerf-VM ohne OpenNexus: erwartet; Egress-Regeln greifen hier nicht)"
else
  ev c "nft nicht installiert"
fi
# Ausgang der Instanz: welches Werkzeug gibt es drin?
probe() { # probe <host> <port> -> erreichbar|gesperrt|kein-werkzeug
  incus exec "$INST" -- /bin/sh -c "
    if command -v bash >/dev/null 2>&1; then timeout 4 bash -c 'exec 3<>/dev/tcp/$1/$2' 2>/dev/null && echo erreichbar || echo gesperrt
    elif command -v nc >/dev/null 2>&1; then nc -z -w4 $1 $2 2>/dev/null && echo erreichbar || echo gesperrt
    elif command -v python3 >/dev/null 2>&1; then python3 -c 'import socket;s=socket.socket();s.settimeout(4);s.connect((\"$1\",$2))' 2>/dev/null && echo erreichbar || echo gesperrt
    else echo kein-werkzeug; fi" 2>/dev/null | tail -n1
}
GW="$(incus network get "${NETWORK:-incusbr0}" ipv4.address 2>/dev/null | cut -d/ -f1)"
LISTEN_PORT="$(ss -ltnH 2>/dev/null | awk '{n=split($4,a,":"); print a[n]}' | grep -x -E '22|53|5432|80' | head -n1)"
ev c "Instanz -> Host (Bruecken-Adresse ${GW:-?}) Port ${LISTEN_PORT:-22}: $(probe "${GW:-10.0.0.1}" "${LISTEN_PORT:-22}")"
ev c "Instanz -> Host-Dienst auf 127.0.0.1 ist von der Bruecke aus nicht erreichbar (nicht pruefbar); Host-SSH auf Bruecken-Adresse: $(probe "${GW:-10.0.0.1}" 22)"
ev c "Instanz -> Metadaten 169.254.169.254:80: $(probe 169.254.169.254 80)"
ev c "Instanz -> Internet 1.1.1.1:443: $(probe 1.1.1.1 443)"
# andere Instanz: Kopie als zweite Instanz, Port 5432 ist dort postgres
if incus copy "$INST" "$INST2" >/dev/null 2>&1 && CREATED_INST2=1 && incus start "$INST2" >/dev/null 2>&1; then
  IP2="$(inst_ip "$INST2")"
  ev c "zweite Instanz $INST2: IP ${IP2:-?}"
  [ -z "$IP2" ] || ev c "Instanz -> andere Instanz ${IP2}:5432: $(probe "$IP2" 5432)"
else
  ev c "zweite Instanz liess sich nicht anlegen: Instanz->Instanz nicht geprueft"
fi

# ================================================================ (d) Idmap des Volumes vor/nach Neuanlegen
step "(d) Idmap des Volumes vor/nach dem Neuanlegen aus demselben Image"
V0="${CREATED_VOLS[3]}"      # config
VP="$(vol_path "$V0")"
ev d "Volume $V0, Host-Pfad $VP"
while IFS= read -r l; do ev d "vorher  $l"; done < <(incus exec "$INST" -- /bin/sh -c 'echo probe > /spike/config/probe; stat -c "in Instanz: %u:%g" /spike/config/probe' 2>&1)
ev d "vorher  auf dem Host: $(stat -c '%u:%g' "$VP/probe" 2>&1)"
ev d "vorher  volatile.idmap.last=$(incus storage volume get "$POOL" "$V0" volatile.idmap.last 2>/dev/null) next=$(incus storage volume get "$POOL" "$V0" volatile.idmap.next 2>/dev/null)"
ev d "vorher  Instanz idmap.base=${R[idmap_base]}"
[ "$CREATED_INST2" = 1 ] && { incus delete -f "$INST2" >/dev/null 2>&1 && CREATED_INST2=0; }
incus delete -f "$INST" >/dev/null 2>&1 && CREATED_INST=0
if create_inst "$INST" && CREATED_INST=1 && incus start "$INST" >/dev/null 2>&1; then
  sleep 5
  ev d "nachher Instanz idmap.base=$(incus config get "$INST" volatile.idmap.base)"
  while IFS= read -r l; do ev d "nachher $l"; done < <(incus exec "$INST" -- /bin/sh -c 'stat -c "in Instanz: %u:%g" /spike/config/probe 2>&1; cat /spike/config/probe 2>&1' 2>&1)
  ev d "nachher auf dem Host: $(stat -c '%u:%g' "$VP/probe" 2>&1)"
  ev d "nachher volatile.idmap.last=$(incus storage volume get "$POOL" "$V0" volatile.idmap.last 2>/dev/null) next=$(incus storage volume get "$POOL" "$V0" volatile.idmap.next 2>/dev/null)"
  ev d "Auswertung: gleicher Bereich = Dateien bleiben lesbar; anderer Bereich + 'nobody'/Permission denied = Volume muss neu abgebildet (shift) werden"
else
  ev d "Instanz liess sich nicht neu anlegen/starten"
fi

# ================================================================ (e) Konsolenlog
step "(e) Konsolenlog: Wachstum und Obergrenze"
CLOG="$(find /var/log/incus -path "*$INST*" -name 'console.log' 2>/dev/null | head -n1)"
[ -n "$CLOG" ] || CLOG="/var/log/incus/$INST/console.log"
ev e "Logdatei: $CLOG; Groesse vorher: $(stat -c %s "$CLOG" 2>/dev/null || echo '?') Bytes"
incus exec "$INST" -- /bin/sh -c 'yes oci-spike-console-line | head -c 134217728 > /proc/1/fd/1' 2>/dev/null
ev e "128 MiB auf stdout von Prozess 1 geschrieben (exit $?)"
sleep 3
ev e "Groesse nachher: $(stat -c %s "$CLOG" 2>/dev/null || echo '?') Bytes ($(du -h "$CLOG" 2>/dev/null | cut -f1))"
ev e "incus console --show-log: $(incus console "$INST" --show-log 2>/dev/null | wc -c) Bytes"
ev e "Auswertung: Groesse << 128 MiB = es gibt eine Obergrenze (Ringpuffer/Rotation); ~134217728 oder mehr = ungebremstes Wachstum (Platte, Host-Risiko)"
ev e "Verzeichnis /var/log/incus/$INST: $(du -sh "/var/log/incus/$INST" 2>/dev/null | cut -f1)"

# ================================================================ (f) incus exec als Nicht-root-Benutzer
step "(f) incus exec als Nicht-root-Benutzer des Images"
OUID="$(incus config get "$INST" oci.uid 2>/dev/null)"; OGID="$(incus config get "$INST" oci.gid 2>/dev/null)"
ev f "Image-Benutzer laut Konfiguration: oci.uid='${OUID:-}' oci.gid='${OGID:-}' (leer = Image setzt keinen Benutzer, Einstieg als root)"
ev f "Standard-exec: $(incus exec "$INST" -- /bin/sh -c 'id' 2>&1 | head -n1)"
TU="${OUID:-1000}"; TG="${OGID:-$TU}"
ev f "exec --user $TU --group $TG id: $(incus exec "$INST" --user "$TU" --group "$TG" -- /bin/sh -c 'id' 2>&1 | head -n1)"
ev f "exec --user $TU /bin/sh -c true: $(incus exec "$INST" --user "$TU" --group "$TG" -- /bin/sh -c true 2>&1 && echo geht || echo 'GEHT NICHT')"
ev f "exec --user $TU Schreibzugriff auf /spike/config: $(incus exec "$INST" --user "$TU" --group "$TG" -- /bin/sh -c 'touch /spike/config/fprobe && echo geht' 2>&1 | head -n1)"
ev f "exec --user 65534 id (anderer, unbekannter Benutzer): $(incus exec "$INST" --user 65534 -- /bin/sh -c 'id' 2>&1 | head -n1)"
