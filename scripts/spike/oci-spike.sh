#!/usr/bin/env bash
# OpenNexus OS - Spike: OCI-Container (Crafty Controller) in Incus, ADR-0028 Phase 0.
#
# ZWECK: Vor der Umsetzung von ADR-0028 pruefen, ob ein OCI-Image (Crafty Controller) in einer UNPRIVILEGIERTEN,
# isolierten Incus-Instanz (security.idmap.isolated=true, ohne Nesting) mit Grenzen und eigenem Speichervolume laeuft.
# Das Skript misst: Idmap, AppArmor-Profil, ob `incus exec ... /bin/sh -c true` und ein /bin/bash funktionieren,
# welche Adresse/welches Netz die Instanz bekommt und ob Port 8443 antwortet. Am Ende raeumt es alles auf (trap)
# und gibt einen kurzen Zusammenfassungsblock aus, den man zurueckmelden kann.
#
# NUR AUF EINER WEGWERF-VM (Debian 13) AUSFUEHREN, NIEMALS auf dem Produktions-VPS: das Skript legt Instanzen,
# Volumes und Remotes an und initialisiert Incus (`incus admin init --minimal`), falls noch kein Pool existiert.
# Voraussetzung: Incus >= 6.17 aus Zabbly (siehe scripts/host-setup.sh bzw. docs/betrieb/installation.md); sonst Abbruch.
#
#   sudo bash scripts/spike/oci-spike.sh --throwaway-vm
#
# Optionen: --throwaway-vm (Pflicht, Bestaetigung), --keep (nichts aufraeumen, zum Nachsehen), --tag <tag> (Standard: latest)
set -uo pipefail

CONFIRMED=0; KEEP=0; TAG=latest
while [ $# -gt 0 ]; do
  case "$1" in
    --throwaway-vm) CONFIRMED=1 ;;
    --keep) KEEP=1 ;;
    --tag) TAG="${2:?--tag braucht einen Wert}"; shift ;;
    -h|--help) sed -n '2,16p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
    *) echo "Unbekannte Option: $1" >&2; exit 2 ;;
  esac
  shift
done

REPO=crafty-controller/crafty-4
REGISTRY_HOST=registry.gitlab.com
MIN_VERSION=6.17
INST="spike-crafty-$$"
GITLAB_REMOTE="spike-gitlab-$$"
DOCKER_REMOTE=docker
VOLUMES=(servers backups logs config import)   # unter /crafty/<name>
declare -A R   # Ergebnisse fuer den Zusammenfassungsblock
ADDED_DOCKER=0; ADDED_GITLAB=0; CREATED_INST=0; POOL=""; CREATED_VOLS=()

die() { printf 'FEHLER: %s\n' "$*" >&2; exit 1; }
step() { printf '\n==> %s\n' "$*"; }
note() { printf '    %s\n' "$*"; }
have() { command -v "$1" >/dev/null 2>&1; }

cleanup() {
  local rc=$?
  trap - EXIT INT TERM
  if [ "$KEEP" = 1 ]; then
    printf '\n--keep: nichts aufgeraeumt (Instanz %s, Remote %s). Von Hand: incus delete -f %s\n' "$INST" "$GITLAB_REMOTE" "$INST"
  else
    step "Aufraeumen"
    [ "$CREATED_INST" = 1 ] && incus delete -f "$INST" >/dev/null 2>&1 && note "Instanz $INST geloescht"
    for v in "${CREATED_VOLS[@]}"; do incus storage volume delete "$POOL" "$v" >/dev/null 2>&1 && note "Volume $v geloescht"; done
    [ "$ADDED_GITLAB" = 1 ] && incus remote remove "$GITLAB_REMOTE" >/dev/null 2>&1 && note "Remote $GITLAB_REMOTE entfernt"
    [ "$ADDED_DOCKER" = 1 ] && incus remote remove "$DOCKER_REMOTE" >/dev/null 2>&1 && note "Remote $DOCKER_REMOTE entfernt"
  fi
  summary
  exit "$rc"
}

summary() {
  printf '\n================ ZUSAMMENFASSUNG (bitte zurueckmelden) ================\n'
  printf 'incus --version        : %s\n' "${R[version]:-?}"
  printf 'Paketquelle            : %s\n' "${R[source]:-?}"
  printf 'Image (Digest)         : %s\n' "${R[digest]:-?}"
  printf 'Launch-Form, die ging  : %s\n' "${R[launchform]:-keine}"
  printf 'Instanz gestartet      : %s\n' "${R[running]:-nein}"
  printf 'Idmap isoliert         : base=%s size=%s (current=%s)\n' "${R[idmap_base]:-?}" "${R[idmap_size]:-?}" "${R[idmap_current]:-?}"
  printf 'AppArmor (Host-Sicht)  : %s\n' "${R[apparmor]:-?}"
  printf 'Nesting / privileged   : %s / %s\n' "${R[nesting]:-?}" "${R[privileged]:-?}"
  printf 'exec /bin/sh -c true   : %s\n' "${R[exec_sh]:-?}"
  printf 'exec /bin/bash         : %s\n' "${R[exec_bash]:-?}"
  printf 'Netz / Adresse         : %s\n' "${R[net]:-?}"
  printf 'Port 8443 (curl -k)    : %s\n' "${R[port]:-?}"
  printf 'Grenzen (cpu/mem/proc) : %s\n' "${R[limits]:-?}"
  printf 'Volumes (/crafty/...)  : %s\n' "${R[volumes]:-?}"
  printf 'Prozess-1 in Instanz   : %s\n' "${R[pid1]:-?}"
  [ -n "${R[problem]:-}" ] && printf 'PROBLEM                : %s\n' "${R[problem]}"
  printf '======================================================================\n'
}
trap cleanup EXIT INT TERM

# ---------------------------------------------------------------- Voraussetzungen
step "Voraussetzungen"
[ "$CONFIRMED" = 1 ] || die "Bitte --throwaway-vm angeben: dieses Skript gehoert nur auf eine Wegwerf-VM, nicht auf den Produktions-VPS."
[ "$(id -u)" = 0 ] || die "als root ausfuehren: sudo bash $0 --throwaway-vm"
# Schutz: Produktionsmerkmale -> verweigern
for p in /var/lib/opennexus /etc/opennexus /var/lib/opennexus/real-data; do
  [ ! -e "$p" ] || die "$p existiert: das sieht nach einem OpenNexus-Host aus. Dieser Spike laeuft nur auf einer Wegwerf-VM."
done
have incus || die "incus fehlt. Installation aus Zabbly: siehe docs/betrieb/installation.md (Abschnitt Incus aus Zabbly)."
have curl || die "curl fehlt (apt-get install curl)"
. /etc/os-release
[ "${ID:-}" = debian ] && [ "${VERSION_ID:-}" = 13 ] || note "Hinweis: gedacht fuer Debian 13 (gefunden: ${PRETTY_NAME:-?})"

VER="$(incus --version 2>/dev/null | head -n1 | awk '{print $1}')"
R[version]="$VER"
dpkg --compare-versions "${VER:-0}" ge "$MIN_VERSION" || die "incus --version = '${VER:-?}', gebraucht wird >= $MIN_VERSION (Zabbly-Paket). Abbruch."
PKGVER="$(dpkg-query -W -f='${Version}' incus 2>/dev/null || true)"
if [[ "$PKGVER" =~ -debian[0-9]+-[0-9]{12}$ ]]; then
  R[source]="Zabbly (Paketversion $PKGVER)"
else
  R[source]="NICHT Zabbly (Paketversion '${PKGVER:-?}')"; die "Das Incus-Paket stammt nicht aus Zabbly (Version '${PKGVER:-?}'). Abbruch."
fi
note "Incus $VER aus Zabbly ($PKGVER)"
incus admin waitready --timeout 60 || die "Incus-Daemon antwortet nicht"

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
    || note "Remote '$DOCKER_REMOTE' ging nicht (fuer Crafty nicht noetig)"
fi
# Crafty liegt auf registry.gitlab.com, nicht auf Docker Hub: eigene Remote dafuer
incus remote add "$GITLAB_REMOTE" "https://$REGISTRY_HOST" --protocol=oci && ADDED_GITLAB=1 || die "Remote fuer $REGISTRY_HOST konnte nicht angelegt werden"
note "Remote '$GITLAB_REMOTE' ($REGISTRY_HOST) hinzugefuegt"

# ---------------------------------------------------------------- Digest zur Laufzeit aufloesen
step "Digest von $REGISTRY_HOST/$REPO:$TAG aufloesen"
DIGEST=""
if have skopeo; then
  DIGEST="$(skopeo inspect --no-tags --format '{{.Digest}}' "docker://$REGISTRY_HOST/$REPO:$TAG" 2>/dev/null || true)"
  [ -z "$DIGEST" ] || note "ueber skopeo"
fi
if [ -z "$DIGEST" ]; then
  # Registry-API (anonymes Pull-Token), Digest der Index-/Manifest-Antwort
  TOKEN="$(curl -fsSL "https://gitlab.com/jwt/auth?service=container_registry&scope=repository:$REPO:pull" 2>/dev/null | sed -n 's/.*"token":"\([^"]*\)".*/\1/p')"
  if [ -n "$TOKEN" ]; then
    DIGEST="$(curl -fsSI -H "Authorization: Bearer $TOKEN" \
      -H 'Accept: application/vnd.oci.image.index.v1+json, application/vnd.docker.distribution.manifest.list.v2+json, application/vnd.oci.image.manifest.v1+json, application/vnd.docker.distribution.manifest.v2+json' \
      "https://$REGISTRY_HOST/v2/$REPO/manifests/$TAG" 2>/dev/null | tr -d '\r' | awk 'tolower($1)=="docker-content-digest:"{print $2}')"
    [ -z "$DIGEST" ] || note "ueber die Registry-API"
  fi
fi
if [ -z "$DIGEST" ]; then
  # Rueckfall: Incus selbst (Feldname je Version verschieden)
  DIGEST="$(incus image info "$GITLAB_REMOTE:$REPO:$TAG" 2>/dev/null | awk -F': ' '/[Ff]ingerprint|[Dd]igest/{print $2; exit}')"
  [ -z "$DIGEST" ] || note "ueber incus image info"
fi
[[ "$DIGEST" =~ ^(sha256:)?[0-9a-f]{64}$ ]] || { R[problem]="Digest nicht aufloesbar ('$DIGEST')"; die "Digest nicht aufloesbar: '${DIGEST:-leer}'"; }
DIGEST="sha256:${DIGEST#sha256:}"
R[digest]="$REGISTRY_HOST/$REPO@$DIGEST"
printf '    Digest: %s\n' "$DIGEST"

# ---------------------------------------------------------------- Volumes und Instanz
step "Volumes (benutzerdefiniert, eines je Pfad unter /crafty)"
for v in "${VOLUMES[@]}"; do
  vn="spike-$$-$v"
  incus storage volume create "$POOL" "$vn" >/dev/null || die "Volume $vn konnte nicht angelegt werden"
  CREATED_VOLS+=("$vn")
done
R[volumes]="${#CREATED_VOLS[@]} angelegt (${VOLUMES[*]})"

step "Instanz $INST starten (unprivilegiert, idmap isoliert, kein Nesting, mit Grenzen)"
COMMON=(-c security.idmap.isolated=true -c security.privileged=false -c limits.cpu=2 -c limits.memory=1GiB -c limits.processes=512)
LAUNCHED=0
# Namensform fuer den Digest-Pin ist je nach Incus-Version leicht anders: erst ohne Tag, dann mit Tag
for form in "$GITLAB_REMOTE:$REPO@$DIGEST" "$GITLAB_REMOTE:$REPO:$TAG@$DIGEST"; do
  note "versuche: incus init $form"
  if incus init "$form" "$INST" "${COMMON[@]}" 2>"/tmp/oci-spike-$$.err"; then R[launchform]="$form"; LAUNCHED=1; CREATED_INST=1; break; fi
  sed 's/^/      | /' "/tmp/oci-spike-$$.err"
done
rm -f "/tmp/oci-spike-$$.err"
[ "$LAUNCHED" = 1 ] || { R[problem]="incus init mit Digest schlug in beiden Namensformen fehl"; die "Instanz konnte nicht angelegt werden"; }
for i in "${!VOLUMES[@]}"; do
  incus config device add "$INST" "v-${VOLUMES[$i]}" disk pool="$POOL" source="${CREATED_VOLS[$i]}" path="/crafty/${VOLUMES[$i]}" >/dev/null || die "Volume ${VOLUMES[$i]} nicht eingebunden"
done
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

IP=""
for _ in $(seq 1 60); do
  IP="$(incus list "$INST" -c 4 -f csv 2>/dev/null | sed -n 's/^\([0-9.]*\) .*/\1/p' | head -n1)"
  [ -n "$IP" ] && break; sleep 1
done
NETWORK="$(incus config device get "$INST" eth0 network 2>/dev/null || true)"
[ -n "$NETWORK" ] || NETWORK="$(incus profile device get default eth0 network 2>/dev/null || true)"
R[net]="Netz ${NETWORK:-?}, Adresse ${IP:-keine}"
if [ -n "$IP" ]; then
  CODE=000
  for _ in $(seq 1 24); do   # Crafty braucht beim ersten Start etwas
    CODE="$(curl -k -sS -o /dev/null -w '%{http_code}' --max-time 5 "https://$IP:8443/" 2>/dev/null || echo 000)"
    [ "$CODE" != 000 ] && break; sleep 5
  done
  if [ "$CODE" = 000 ]; then R[port]="keine Antwort nach 2 Minuten"; else R[port]="HTTP $CODE"; fi
else
  R[port]="nicht geprueft (keine Adresse)"
fi
step "Letzte Zeilen des Instanz-Logs"
incus info --show-log "$INST" 2>&1 | tail -8 | sed 's/^/    | /'
