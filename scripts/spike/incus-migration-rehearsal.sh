#!/usr/bin/env bash
# OpenNexus OS - Probe: Umstieg von Debians Incus 6.0.4 auf Zabbly lts-7.0 (ADR-0028, Phase 0, Pflicht vor jedem Produktions-Umstieg).
#
# ZWECK: Zeigen, ob vorhandene Instanzen den Wechsel des Incus-Pakets in-place ueberleben, und wie sich Einheitennamen,
# AppArmor-Profile und lxcfs verhalten. Es werden NUR schlichte Debian-Images ohne OpenNexus-Daten verwendet.
#   1. Debians Incus (6.0.x) installieren und initialisieren (falls noch nicht da)
#   2. je eine Instanz jedes relevanten Typs anlegen: Container (Standard), Container mit isolierter Idmap und Volume,
#      Container mit Nesting, privilegierter Container, VM (nur wenn /dev/kvm da ist); Markerdatei und Speichergrenze (lxcfs)
#   3. Zustand vorher festhalten (Einheiten, AppArmor, lxcfs, Idmap)
#   4. Umstieg mit der Logik von scripts/host-setup.sh (Konstanten und Funktionen werden von dort geladen, nichts doppelt gepflegt):
#      Schluessel mit Fingerabdruck-Pruefung (https), Quelle, apt-Pin, SQL-Auszug, Installation der exakten Version
#   5. Zustand nachher vergleichen, Instanzen neu starten, Zusammenfassung drucken
#
# NUR AUF EINER WEGWERF-VM (Debian 13) AUSFUEHREN. Das Skript installiert Pakete, schreibt apt-Quellen und legt Instanzen an;
# es verweigert sich, wenn /etc/opennexus oder /var/lib/opennexus existiert. Zurueck zu Debians Incus gibt es nicht (kein
# Downgrade): nach der Probe die VM verwerfen. Aufgeraeumt werden nur die angelegten Instanzen/Volumes (trap), nicht die Pakete.
#
#   sudo bash scripts/spike/incus-migration-rehearsal.sh --throwaway-vm
#
# AUSNAHME Test-Host mit VM-Snapshot: --on-this-host-with-vm-snapshot erlaubt den Lauf auf einem OpenNexus-Test-Host
# (z. B. der Entwicklungs-VM), WENN vorher ein Snapshot der ganzen VM im Hypervisor angelegt wurde. Dann ist es der echte
# Umstieg dieses Hosts (kein Rueckweg ausser Snapshot zuruecksetzen). Bestehende Instanzen werden nicht angefasst, nur
# vorher/nachher erfasst; verlangt wird die Eingabe des Hostnamens. Hosts mit Echtdaten-Marke
# (/var/lib/opennexus/real-data, /etc/opennexus/production) werden IMMER verweigert.
#
# Optionen: --throwaway-vm (Pflicht, oder --on-this-host-with-vm-snapshot), --keep (Instanzen nicht loeschen),
#           --no-vm (keine VM-Instanz anlegen)
set -uo pipefail

CONFIRMED=0; KEEP=0; WITH_VM=1; ONHOST=0
while [ $# -gt 0 ]; do
  case "$1" in
    --throwaway-vm) CONFIRMED=1 ;;
    --on-this-host-with-vm-snapshot) CONFIRMED=1; ONHOST=1; WITH_VM=0 ;;
    --keep) KEEP=1 ;;
    --no-vm) WITH_VM=0 ;;
    -h|--help) sed -n '2,31p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
    *) echo "Unbekannte Option: $1" >&2; exit 2 ;;
  esac
  shift
done

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
HS="$HERE/../host-setup.sh"
IMAGE="images:debian/13"
P="rehearsal-$$"
declare -A R
declare -A BEFORE AFTER
INSTANCES=(); VOLS=(); POOL=""
WORK="$(mktemp -d /var/tmp/incus-rehearsal.XXXXXX)"

die() { printf 'FEHLER: %s\n' "$*" >&2; exit 1; }
step() { printf '\n==> %s\n' "$*"; }
note() { printf '    %s\n' "$*"; }
have() { command -v "$1" >/dev/null 2>&1; }

# Ausnahme Test-Host: ausdrueckliche Bestaetigung mit dem Hostnamen (nicht per Pipe/Skript)
confirm_onhost() {
  local h answer
  h="$(hostname)"
  printf '\n!!! ACHTUNG: Lauf auf DIESEM Host (%s), nicht auf einer Wegwerf-VM.\n' "$h"
  printf '    Das ist der echte Umstieg von Incus auf Zabbly %s. Zurueck geht es NUR ueber den VM-Snapshot im Hypervisor.\n' "${ZABBLY_CHANNEL:-lts}"
  printf '    Bestehende Instanzen werden nicht geloescht oder neu gestartet; Panel und Websites koennen kurz ausfallen.\n'
  [ -t 0 ] || die "--on-this-host-with-vm-snapshot braucht ein Terminal fuer die Bestaetigung."
  printf '    Snapshot der ganzen VM angelegt? Zum Fortfahren den Hostnamen eingeben: '
  read -r answer
  [ "$answer" = "$h" ] || die "Bestaetigung nicht erhalten, nichts veraendert."
}

cleanup() {
  local rc=$?
  trap - EXIT INT TERM
  if [ "$KEEP" = 1 ]; then
    printf '\n--keep: nichts aufgeraeumt (Instanzen: %s)\n' "${INSTANCES[*]:-keine}"
  else
    step "Aufraeumen (nur Instanzen und Volumes dieser Probe; Pakete und apt-Quelle bleiben)"
    for i in "${INSTANCES[@]}"; do incus delete -f "$i" >/dev/null 2>&1 && note "Instanz $i geloescht"; done
    for v in "${VOLS[@]}"; do incus storage volume delete "$POOL" "$v" >/dev/null 2>&1 && note "Volume $v geloescht"; done
  fi
  rm -rf "$WORK"
  summary
  exit "$rc"
}

# Zustand erfassen: snapshot <before|after>
snapshot() {
  local w="$1" i out
  local -n S="$([ "$w" = before ] && echo BEFORE || echo AFTER)"
  S[version]="$(incus --version 2>&1 | head -n1)"
  S[pkg]="$(dpkg-query -W -f='${Version}' incus 2>/dev/null)"
  S[units]="$(systemctl list-unit-files 'incus*' --no-legend 2>/dev/null | awk '{print $1":"$2}' | tr '\n' ' ')"
  S[active]="$(for u in incus.service incus.socket incus-startup.service; do printf '%s=%s ' "$u" "$(systemctl is-active "$u" 2>&1)"; done)"
  S[lxcfs]="$(pgrep -a lxcfs 2>/dev/null | head -n2 | tr '\n' ';')"
  S[lxcfs_unit]="$(systemctl is-active lxcfs.service 2>&1) / $(systemctl list-unit-files 'lxcfs*' --no-legend 2>/dev/null | awk '{print $1}' | tr '\n' ' ')"
  S[aa]="$(aa-status 2>/dev/null | grep -E 'incus' | sed 's/^ *//' | sort | tr '\n' ';' | cut -c1-600)"
  S[list]="$(incus list --format csv -c ns4t 2>/dev/null | tr '\n' ';')"
  for i in "${INSTANCES[@]}"; do
    out="idmap.base=$(incus config get "$i" volatile.idmap.base 2>/dev/null)"
    out+=" idmap.next=$(incus config get "$i" volatile.idmap.next 2>/dev/null | cut -c1-80)"
    out+=" marker=$(incus exec "$i" -- cat /root/marker 2>&1 | head -n1)"
    out+=" meminfo=$(incus exec "$i" -- sh -c 'grep MemTotal /proc/meminfo' 2>&1 | head -n1)"
    S[inst_$i]="$out"
  done
}

summary() {
  printf '\n================ ZUSAMMENFASSUNG (bitte zurueckmelden) ================\n'
  printf 'Version vorher / nachher : %s (%s) -> %s (%s)\n' "${BEFORE[version]:-?}" "${BEFORE[pkg]:-?}" "${AFTER[version]:-?}" "${AFTER[pkg]:-?}"
  printf 'Pin-Version (host-setup) : %s, Kanal %s\n' "${ZABBLY_INCUS_VERSION:-?}" "${ZABBLY_CHANNEL:-?}"
  printf 'SQL-Auszug vorher        : %s\n' "${R[dump]:-keiner}"
  printf '\n--- Einheitennamen ---\n  vorher : %s\n  nachher: %s\n  aktiv vorher : %s\n  aktiv nachher: %s\n' "${BEFORE[units]:-?}" "${AFTER[units]:-?}" "${BEFORE[active]:-?}" "${AFTER[active]:-?}"
  printf '  incus.service / incus-startup.service vorhanden: %s\n' "${R[unitnames]:-?}"
  printf '\n--- AppArmor-Profile (incus*) ---\n  vorher : %s\n  nachher: %s\n' "${BEFORE[aa]:-?}" "${AFTER[aa]:-?}"
  printf '  Profil laufender Container nachher: %s\n' "${R[aa_proc]:-?}"
  printf '\n--- lxcfs ---\n  vorher : %s | %s\n  nachher: %s | %s\n' "${BEFORE[lxcfs]:-?}" "${BEFORE[lxcfs_unit]:-?}" "${AFTER[lxcfs]:-?}" "${AFTER[lxcfs_unit]:-?}"
  printf '  (je Instanz unten: meminfo mit Speichergrenze 256MiB vor/nach = lxcfs-Sicht)\n'
  printf '\n--- Instanzen ueberlebt? ---\n  vorher : %s\n  nachher: %s\n' "${BEFORE[list]:-?}" "${AFTER[list]:-?}"
  local i
  for i in "${INSTANCES[@]}"; do
    printf '  %s\n    vorher : %s\n    nachher: %s\n' "$i" "${BEFORE[inst_$i]:-?}" "${AFTER[inst_$i]:-?}"
  done
  printf '  Neustart (stop/start) nachher: %s\n' "${R[restart]:-?}"
  printf '  Instanzen liefen waehrend des Paketwechsels weiter: %s\n' "${R[kept_running]:-?}"
  if [ "$ONHOST" = 1 ]; then
    printf '\n--- Bestehende Instanzen dieses Hosts (nicht angefasst) ---\n  vorher : %s\n  nachher: %s\n  Ergebnis: %s\n' "${R[existing_before]:-?}" "${R[existing_after]:-?}" "${R[existing_ok]:-?}"
    printf '  Hinweis: kuenftige host-setup.sh-Laeufe brauchen --incus-source zabbly (kein Rueckweg zu Debians Incus).\n'
  fi
  printf '\n--- OCI-Faehigkeit nachher ---\n  API-Erweiterungen: %s\n' "${R[oci_ext]:-?}"
  [ -n "${R[problem]:-}" ] && printf '\nPROBLEM: %s\n' "${R[problem]}"
  printf '======================================================================\n'
}
trap cleanup EXIT INT TERM

# ---------------------------------------------------------------- Voraussetzungen
step "Voraussetzungen"
[ "$CONFIRMED" = 1 ] || die "Bitte --throwaway-vm angeben: dieses Skript gehoert nur auf eine Wegwerf-VM."
[ "$(id -u)" = 0 ] || die "als root ausfuehren: sudo bash $0 --throwaway-vm"
for p in /var/lib/opennexus/real-data /etc/opennexus/production; do
  [ ! -e "$p" ] || die "$p existiert: Host mit Echtdaten. Hier laeuft diese Probe nie, auch nicht mit --on-this-host-with-vm-snapshot."
done
if [ "$ONHOST" = 1 ]; then
  confirm_onhost
else
  for p in /etc/opennexus /var/lib/opennexus; do
    [ ! -e "$p" ] || die "$p existiert: das sieht nach einem OpenNexus-Host aus. Diese Probe laeuft nur auf einer Wegwerf-VM (Ausnahme: --on-this-host-with-vm-snapshot, nur mit VM-Snapshot)."
  done
fi
. /etc/os-release
[ "${ID:-}" = debian ] && [ "${VERSION_ID:-}" = 13 ] || die "nur Debian 13 (gefunden: ${PRETTY_NAME:-?})"
[ -r "$HS" ] || die "$HS nicht lesbar (aus dem Repo starten)"
[ ! -e /etc/apt/preferences.d/zabbly-incus ] || die "Zabbly ist hier schon eingerichtet: es gibt keinen Rueckweg zu Debians Incus. Frische VM verwenden."
[ -d /run/systemd/system ] || die "systemd laeuft nicht"

# Konstanten und Funktionen aus host-setup.sh laden (eine Quelle der Wahrheit)
eval "$(sed -n -e '/^ZABBLY_KEY_FPR=/p;/^ZABBLY_CHANNEL=/p;/^ZABBLY_INCUS_VERSION=/p;/^ZABBLY_PINNED_PKGS=/p;/^INCUS_MIN_VERSION=/p' "$HS")"
fn() { awk -v n="$1" '$0 ~ "^"n"\\(\\)" {p=1; print; if ($0 !~ /\{$/) exit; next} p {print} p && /^}/ {exit}' "$HS"; }
for f in zabbly_apt_preferences zabbly_apt_source zabbly_key_check incus_oci_ok incus_dropin_check; do
  eval "$(fn "$f")"
done
APT_PREFS=/etc/apt/preferences.d/zabbly-incus
[ -n "${ZABBLY_INCUS_VERSION:-}" ] && [ -n "${ZABBLY_CHANNEL:-}" ] || die "Konstanten aus host-setup.sh nicht geladen"
note "Pin: $ZABBLY_INCUS_VERSION, Kanal $ZABBLY_CHANNEL"

# ---------------------------------------------------------------- 1. Debians Incus
step "1. Debians Incus"
export DEBIAN_FRONTEND=noninteractive
if ! have incus; then
  apt-get update -q && apt-get install -y -q --no-install-recommends incus dnsmasq-base apparmor nftables btrfs-progs curl gnupg ca-certificates || die "Installation von Debians incus schlug fehl"
fi
have curl && have gpg || apt-get install -y -q --no-install-recommends curl gnupg ca-certificates || die "curl/gnupg fehlen"
CUR="$(dpkg-query -W -f='${Version}' incus 2>/dev/null)"
[[ "$CUR" =~ -debian[0-9]+-[0-9]{12}$ ]] && die "Incus stammt schon aus Zabbly ($CUR): frische VM mit Debians Incus noetig."
note "Debians Incus $CUR ($(incus --version))"
case "$CUR" in 6.0.4*) ;; *) note "Hinweis: erwartet wird 6.0.4, gefunden $CUR" ;; esac
systemctl enable --now incus.socket incus.service >/dev/null 2>&1
incus admin waitready --timeout 60 || die "Incus-Daemon antwortet nicht"
if [ "$ONHOST" = 1 ]; then
  EXISTING_BEFORE="$(incus list --all-projects --format csv -c n,s 2>/dev/null | sort | tr '\n' ' ')"
  R[existing_before]="$EXISTING_BEFORE"
  note "bestehende Instanzen (werden nicht angefasst): $EXISTING_BEFORE"
else
  [ -z "$(incus list --format csv -c n 2>/dev/null)" ] || die "Incus hat schon Instanzen: keine frische VM."
fi
incus storage list -f csv 2>/dev/null | grep -q . || incus admin init --minimal || die "incus admin init --minimal schlug fehl"
POOL="$(incus storage list -f csv -c n | head -n1)"
[ -n "$POOL" ] || die "kein Speicherpool"

# ---------------------------------------------------------------- 2. Instanzen
step "2. Instanzen (schlichte Debian-Images, keine OpenNexus-Daten)"
mk() { # make <suffix> <incus-init-Argumente...>
  local name="$P-$1"; shift
  if incus init "$IMAGE" "$name" "$@" >"$WORK/$name.log" 2>&1; then INSTANCES+=("$name"); note "angelegt: $name ($*)"; else note "NICHT angelegt: $name: $(tr '\n' ' ' <"$WORK/$name.log" | cut -c1-200)"; return 1; fi
}
mk plain -c limits.memory=256MiB
mk isolated -c security.idmap.isolated=true -c limits.memory=256MiB
mk nesting -c security.nesting=true -c limits.memory=256MiB
mk privileged -c security.privileged=true -c limits.memory=256MiB
if [ "$WITH_VM" = 1 ] && [ -e /dev/kvm ]; then mk vm --vm -c limits.memory=1GiB || true; elif [ "$WITH_VM" = 1 ]; then note "keine /dev/kvm: VM-Instanz uebersprungen"; fi
# Volume an die isolierte Instanz
VOLS+=("$P-vol"); incus storage volume create "$POOL" "$P-vol" >/dev/null && incus config device add "$P-isolated" data disk pool="$POOL" source="$P-vol" path=/data >/dev/null 2>&1
for i in "${INSTANCES[@]}"; do incus start "$i" >/dev/null 2>&1 || note "Start schlug fehl: $i"; done
sleep 15
for i in "${INSTANCES[@]}"; do
  incus exec "$i" -- sh -c "echo marker-$i > /root/marker; [ -d /data ] && echo daten-$i > /data/probe; true" >/dev/null 2>&1
done
RUNNING_BEFORE="$(incus list --format csv -c ns | grep -c RUNNING)"
snapshot before
note "vorher: ${BEFORE[list]}"

# ---------------------------------------------------------------- 4. Umstieg mit der Logik von host-setup.sh
step "4. Umstieg auf Zabbly $ZABBLY_CHANNEL ($ZABBLY_INCUS_VERSION)"
DUMP="/root/incus-sql-vor-umstieg-$(date +%Y%m%d-%H%M%S).sql"
(umask 077; incus admin sql global .dump >"$DUMP") && [ -s "$DUMP" ] || die "SQL-Auszug fehlgeschlagen"
R[dump]="$DUMP ($(stat -c %s "$DUMP") Bytes)"
ZKEYRING=/usr/share/keyrings/zabbly-incus.asc
curl -fsSL --proto '=https' --tlsv1.2 -o "$WORK/key.asc" https://pkgs.zabbly.com/key.asc || die "key.asc nicht ladbar"
zabbly_key_check "$WORK/key.asc" || die "Fingerabdruck des Zabbly-Schluessels stimmt nicht (erwartet $ZABBLY_KEY_FPR)"
install -m 0644 "$WORK/key.asc" "$ZKEYRING"
zabbly_apt_preferences >"$APT_PREFS"; chmod 0644 "$APT_PREFS"
zabbly_apt_source "${VERSION_CODENAME}" "$(dpkg --print-architecture)" >/etc/apt/sources.list.d/zabbly-incus.sources
apt-get update -q || die "apt-get update schlug fehl"
note "apt-Richtlinie:"; apt-cache policy incus | sed 's/^/    | /'
apt-get install -y -q --no-install-recommends "${ZABBLY_PINNED_PKGS[@]/%/=$ZABBLY_INCUS_VERSION}" || { R[problem]="Installation der exakten Version schlug fehl"; die "apt-get install fehlgeschlagen"; }
systemctl daemon-reload
RUNNING_NOW="$(incus list --format csv -c ns 2>/dev/null | grep -c RUNNING)"
R[kept_running]="$RUNNING_NOW von $RUNNING_BEFORE liefen direkt nach dem Wechsel noch"
incus admin waitready --timeout 120 || { R[problem]="Daemon antwortet nicht nach dem Wechsel"; die "Incus-Daemon antwortet nicht (journalctl -u incus)"; }
[ "$(dpkg-query -W -f='${Version}' incus)" = "$ZABBLY_INCUS_VERSION" ] || die "installierte Version ist nicht der Pin"
if _msg="$(incus_dropin_check 0)"; then R[unitnames]="ja (incus.service, incus-startup.service)"; else R[unitnames]="NEIN: $_msg"; R[problem]="Einheiten fehlen nach dem Wechsel: $_msg"; fi
if incus_oci_ok; then R[oci_ext]="instance_oci und digest vorhanden"; else R[oci_ext]="FEHLT"; fi
R[oci_ext]+=" ($(incus query /1.0 | grep -o '"[a-z0-9_]*"' | tr -d '"' | grep -E 'oci|digest' | tr '\n' ' '))"

# ---------------------------------------------------------------- 5. nachher
step "5. Zustand nachher"
sleep 10
snapshot after
FIRST_RUNNING="$(incus list --format csv -c n,s | awk -F, '$2=="RUNNING"{print $1; exit}')"
if [ -n "$FIRST_RUNNING" ]; then
  PID="$(incus info "$FIRST_RUNNING" 2>/dev/null | awk '/^PID:/{print $2}')"
  [ -z "$PID" ] || R[aa_proc]="$FIRST_RUNNING: $(cat "/proc/$PID/attr/current" 2>&1)"
fi
RESTART_OK=0; RESTART_ALL=0
for i in "${INSTANCES[@]}"; do
  RESTART_ALL=$((RESTART_ALL + 1))
  if incus stop "$i" --timeout 60 >/dev/null 2>&1 && incus start "$i" >/dev/null 2>&1; then RESTART_OK=$((RESTART_OK + 1)); else note "Neustart fehlgeschlagen: $i"; fi
done
R[restart]="$RESTART_OK von $RESTART_ALL"
sleep 10
for i in "${INSTANCES[@]}"; do AFTER[restart_$i]="$(incus exec "$i" -- cat /root/marker 2>&1 | head -n1)"; done
if [ "$ONHOST" = 1 ]; then
  # Bestehende Instanzen: jede, die vorher lief, muss nachher laufen (eigene Probe-Instanzen ausgenommen)
  sleep 20
  R[existing_after]="$(incus list --all-projects --format csv -c n,s 2>/dev/null | sort | tr '\n' ' ')"
  MISSING=""
  for e in ${R[existing_before]}; do
    case "$e" in *,RUNNING) n="${e%,RUNNING}"; tr ' ' '\n' <<<"${R[existing_after]}" | grep -qxF "$n,RUNNING" || MISSING+="$n " ;; esac
  done
  if [ -n "$MISSING" ]; then R[existing_ok]="NEIN, laufen nicht mehr: $MISSING"; R[problem]="${R[problem]:+${R[problem]}; }bestehende Instanzen laufen nicht mehr: $MISSING"
  else R[existing_ok]="ja, alle vorher laufenden Instanzen laufen"; fi
fi
note "fertig; Zusammenfassung folgt"
