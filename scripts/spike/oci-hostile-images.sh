#!/usr/bin/env bash
# OpenNexus OS - Spike: feindliche OCI-Images gegen Incus (ADR-0028 Abschnitt 3, Phase-0-Punkt 5)
#
# Baut mit scripts/spike/oci_hostile.py (nur Python-Standardbibliothek) sieben Images und liefert sie read-only ueber eine
# minimale OCI-Registry auf 127.0.0.1 aus (zuerst http, dann https mit selbstsigniertem Zertifikat). Je Image: `incus init`
# per Digest, Ergebnis (angenommen/abgelehnt), Pruefung des rootfs auf dem Host, Host-Kanarien und /etc/passwd, /etc/shadow
# vorher/nachher, Start und Blick von innen (`incus file pull`, Symlinks werden im Container aufgeloest).
#   symlinks   /etc/passwd, resolv.conf, hosts, hostname als absolute und ../../-relative Symlinks auf eine Host-Kanarie
#   setuid     Datei mit Modus 4755 (und 2755) als root
#   devices    Zeichengeraet 1 1 (mem) und Blockgeraet 8 0
#   hardlinks  Hardlinks auf die Host-Kanarie (relativ und absolut; nie auf /etc/shadow selbst, siehe oci_hostile.py)
#   traversal  Eintraege mit ../../../../root/<marke> und /root/<marke>
#   whiteout   .wh..wh..opq (Wurzel, etc) und .wh.<Opfer> ausserhalb des Images
#   bomb       gzip-Bombe (Standard 1024 MiB entpackt, Schicht ~1 MiB), einmal ohne und einmal mit Wurzel-Quota 256 MiB
#   bomb-imgvol (optional, nicht mehr in der Standardliste, mit --cases waehlbar; nur sinnvoll, wenn storage.images_volume gesetzt ist)
#              Bombe ueber dem freien Platz dieses Volumes. Grund fuers Entfernen aus der Standardliste: Incus 7.0.2 entpackt OCI-Images
#              NICHT ueber storage.images_volume (Messung 2026-12-13, feindliche-images-lauf3: Volume-Belegung unveraendert, Image-Feld
#              size 0), der Fall misst bei OCI also nichts; der Inhalt landet im Root-Volume der Instanz.
#   fill       eine Schicht mit ~512 MiB UNKOMPRIMIERBAREN (zufaelligen) Daten, Groesse mit --fill-mib; wird mit dem Profil mit
#              256 MiB Root-Quota gestartet (Instanz "fill"). Offene Frage aus Lauf 3: die nullgefuellte Bombe kostete auf btrfs
#              (compress=zstd) nur 32 MiB und erreichte die Quota nie; hier greift die Kompression nicht. Gemeldet: scheitert Entpacken/
#              Start (und wo: init oder start), Pool-Wachstum, Gesundheit danach, URTEIL fill. Die Zufallsdaten entstehen beim Bauen im
#              Arbeitsverzeichnis (/var/tmp, ~512 MiB, wird am Ende geloescht), es gibt keine eingecheckten Blobs.
#
# Lauf 3 (2026-12-13), offene Punkte aus Lauf 2 (docs/security/messungen/2026-12-13-feindliche-images.txt):
#   1. setuid / NoNewPrivs: /usr/bin/suid ist jetzt ein echtes statisches ELF (oci_elf.py, Art euid), Modus 4755, root. Der Fall setuid
#      laeuft zweimal: "setuid" (wie bisher) und "setuid-nnp" (zusaetzlich raw.lxc "lxc.no_new_privs = 1"). Je Lauf: NoNewPrivs von
#      PID 1 (vom Host aus gelesen) und der Exit-Code von `incus exec --user 1000 --group 1000 -- /usr/bin/suid` (Exit-Code = euid mod 256:
#      0 = euid root, 232 = euid 1000). Erwartet: ohne NNP euid 0, mit NNP euid 1000. Ob NNP gosu in postgres/redis nicht bricht, misst
#      oci-reduction-probe.sh in der Variante V8.
#   2. Dekompressionsbombe: die Zusammenfassung nennt den Pool-Treiber (Fehler "Pool: default ()" behoben: Treiber kommt aus
#      `incus storage show`), storage.images_volume samt Quota/Belegung des Volumes (vorher/nachher je Bomben-Fall), das Pool-Wachstum
#      zweimal (direkt nach dem Pull und nach sync + 5 s; je df und Incus-Ressourcen) und das Incus-Feld "size" des Bomben-Images.
#      Fall bomb-imgvol: Bombe = freier Platz des Volumes + 256 MiB (hoechstens --imgvol-bomb-max-mib, Standard 8192; uebersprungen mit
#      Hinweis, wenn keine Quota gesetzt ist, die Groesse die Grenze uebersteigt oder der Pool nicht genug Platz hat). Gemeldet wird, ob
#      der Pull sauber scheitert und ob Daemon, Pool und Host-/ danach gesund sind; uebrig gebliebene Images werden geloescht.
#      Das Skript aendert storage.images_volume und andere Servereinstellungen NIE. scripts/host-setup.sh setzt storage.images_volume
#      derzeit nicht (grep: keine Treffer); nexusd verweigert Pulls ohne den Schluessel (ocipull.go). Fehlt er auf dem Messhost, laeuft
#      bomb-imgvol nicht: dann vorher als Betreiber ein Volume mit Quota anlegen und den Schluessel setzen (ADR-0028 Abschnitt 3).
#
# WEGWERF-VM oder Test-Host mit VM-Snapshot. Angelegt und geloescht werden nur hostile-*-Instanzen, ihre Images, zwei
# Profile und eine Remote; Marker-Dateien unter /root heissen oci-hostile-*-<pid>. Hosts mit Echtdaten-Marke werden immer
# verweigert. Platz: die Bombe braucht bis zu 2x --bomb-mib im Speicherpool (wird gekuerzt/uebersprungen, wenn zu knapp).
#
#   bash scripts/spike/oci-hostile-images.sh --selftest                      # ohne root und ohne Incus
#   sudo bash scripts/spike/oci-hostile-images.sh --throwaway-vm | --on-this-host-with-vm-snapshot  [--bomb-mib 1024] [--fill-mib 512]
#         [--cases "symlinks setuid ..."] [--imgvol-bomb-max-mib 8192] [--trust-system-cert]
#
# Transport: ob `incus remote add ... --protocol=oci` http und selbstsigniertes https annimmt, ist nicht dokumentiert;
# das Skript probiert http, dann https (--accept-certificate). Den Abruf macht aber der Daemon: kennt er das Zertifikat
# nicht, schlaegt `incus init` fehl (Fall dann "nicht beurteilbar"). Seit 2026-12-13 legt das Skript das Zertifikat zuerst nur fuer
# diese Registry ab (/etc/containers/certs.d/127.0.0.1:<port>/ca.crt, beim Aufraeumen geloescht, kein Neustart). Reicht das nicht,
# einmal mit --trust-system-cert wiederholen (erst mit dem Betreiber besprechen):
# legt das Zertifikat unter /usr/local/share/ca-certificates ab und startet incus.service neu (Instanzen laufen weiter);
# am Ende wird beides zurueckgenommen.
set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PY="$HERE/oci_hostile.py"
CONFIRMED=0; ONHOST=0; BOMB_MIB=1024; FILL_MIB=512; CASES="symlinks setuid devices hardlinks traversal whiteout bomb fill"; TRUST=0; IMGVOL_MAX=8192; XARGS=()
while [ $# -gt 0 ]; do
  case "$1" in
    --throwaway-vm) CONFIRMED=1 ;;
    --on-this-host-with-vm-snapshot) CONFIRMED=1; ONHOST=1 ;;
    --bomb-mib) BOMB_MIB="${2:?--bomb-mib braucht eine Zahl}"; shift ;;
    --fill-mib) FILL_MIB="${2:?--fill-mib braucht eine Zahl}"; shift ;;
    --cases) CASES="${2:?--cases braucht eine Liste}"; shift ;;
    --imgvol-bomb-max-mib) IMGVOL_MAX="${2:?--imgvol-bomb-max-mib braucht eine Zahl}"; shift ;;
    --trust-system-cert) TRUST=1 ;;
    --selftest) bash -n "$0" && python3 "$PY" selftest && python3 "$HERE/oci_elf.py" selftest; exit $? ;;
    -h|--help) sed -n '2,47p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
    *) echo "Unbekannte Option: $1" >&2; exit 2 ;;
  esac
  shift
done
[[ "$BOMB_MIB" =~ ^[0-9]+$ ]] || { echo "--bomb-mib: Zahl erwartet" >&2; exit 2; }
[[ "$FILL_MIB" =~ ^[0-9]+$ ]] || { echo "--fill-mib: Zahl erwartet" >&2; exit 2; }
[[ "$IMGVOL_MAX" =~ ^[0-9]+$ ]] || { echo "--imgvol-bomb-max-mib: Zahl erwartet" >&2; exit 2; }

REMOTE="hostile-$$"
PROFILE="hostile-$$"; PROFILE_LIM="hostile-$$-lim"
WORK="$(mktemp -d /var/tmp/oci-hostile.XXXXXX)"
CAN="/root/oci-hostile-canary-$$"; VIC="/root/oci-hostile-victim-$$"; TRAV="oci-hostile-trav-$$"
INSTANCES=(); IMAGES=(); ADDED_REMOTE=0; PROFILES=(); SERVER_PID=""; CERT_FILE=""; REG_CERT_DIRS=()
die() { printf 'FEHLER: %s\n' "$*" >&2; exit 1; }
step() { printf '\n==> %s\n' "$*"; }
note() { printf '    %s\n' "$*"; }
declare -A R

cleanup() {
  local rc=$?
  trap - EXIT INT TERM
  step "Aufraeumen"
  for i in "${INSTANCES[@]}"; do incus delete -f "$i" >/dev/null 2>&1 && note "Instanz $i geloescht"; done
  for f in "${IMAGES[@]}"; do incus image delete "$f" >/dev/null 2>&1 && note "Image ${f:0:12} geloescht"; done
  for p in "${PROFILES[@]}"; do incus profile delete "$p" >/dev/null 2>&1 && note "Profil $p geloescht"; done
  [ "$ADDED_REMOTE" = 1 ] && incus remote remove "$REMOTE" >/dev/null 2>&1 && note "Remote $REMOTE entfernt"
  [ -z "$SERVER_PID" ] || kill "$SERVER_PID" 2>/dev/null
  # per-registry trust (certs.d/127.0.0.1:<port>): remove exactly what this run created
  for d in "${REG_CERT_DIRS[@]}"; do rm -rf "$d" && note "Registry-Zertifikat $d entfernt"; done
  if [ -n "$CERT_FILE" ]; then rm -f "$CERT_FILE"; update-ca-certificates >/dev/null 2>&1; systemctl restart incus.service; note "System-Zertifikat entfernt, incus.service neu gestartet"; fi
  rm -f "$CAN" "$VIC" /root/"$TRAV" /root/"$TRAV"-abs 2>/dev/null
  rm -rf "$WORK"
  printf '\n================ ZUSAMMENFASSUNG (bitte zurueckmelden) ================\n'
  printf 'Incus: %s | Pool: %s | Transport: %s | Bombe: %s MiB\n' "${R[version]:-?}" "${R[pool]:-?}" "${R[transport]:-?}" "${R[bomb]:-?}"
  [ -z "${R[imgvol]:-}" ] || printf 'storage.images_volume: %s\n' "${R[imgvol]}"
  for c in $CASES bomb-limit setuid-nnp; do
    [ -n "${R[$c.res]:-}" ] || continue
    printf '\n--- %s ---\nErgebnis: %s\nWirkung auf Host: %s\nBemerkung: %s\n' "$c" "${R[$c.res]}" "${R[$c.eff]:-?}" "${R[$c.rem]:-}"
  done
  printf '======================================================================\n'
  exit "$rc"
}
trap cleanup EXIT INT TERM

step "Voraussetzungen"
[ "$CONFIRMED" = 1 ] || die "Bitte --throwaway-vm oder --on-this-host-with-vm-snapshot angeben."
[ "$(id -u)" = 0 ] || die "als root ausfuehren: sudo bash $0 --on-this-host-with-vm-snapshot"
for p in /var/lib/opennexus/real-data /etc/opennexus/production; do
  [ ! -e "$p" ] || die "$p existiert: Host mit Echtdaten. Hier laeuft dieser Spike nie."
done
if [ "$ONHOST" = 1 ]; then
  H_NAME="$(hostname)"
  printf '\n!!! Lauf auf DIESEM Host (%s). Nur mit Snapshot der ganzen VM. Angelegt/geloescht werden nur hostile-*-Instanzen.\n' "$H_NAME"
  [ -t 0 ] || die "--on-this-host-with-vm-snapshot braucht ein Terminal fuer die Bestaetigung."
  printf '    Zum Fortfahren den Hostnamen eingeben: '; read -r ANSWER
  [ "$ANSWER" = "$H_NAME" ] || die "Bestaetigung nicht erhalten, nichts veraendert."
else
  for p in /etc/opennexus /var/lib/opennexus; do [ ! -e "$p" ] || die "$p existiert: OpenNexus-Host (Ausnahme: --on-this-host-with-vm-snapshot)."; done
fi
for t in incus python3 curl; do command -v "$t" >/dev/null || die "$t fehlt"; done
incus admin waitready --timeout 60 || die "Incus-Daemon antwortet nicht"
R[version]="$(incus --version)"
POOL="$(incus storage list -f csv -c n | head -n1)"; [ -n "$POOL" ] || die "kein Speicherpool"
POOLDIR="${INCUS_DIR:-/var/lib/incus}/storage-pools/$POOL"
# Lauf 3: the driver comes from `incus storage show` ("-c nd" listed the description column, which is empty, not the driver)
R[pool]="$POOL ($(incus storage show "$POOL" 2>/dev/null | sed -n 's/^driver: *//p' | head -n1))"
avail_mib() { df -B1M --output=avail "$POOLDIR" 2>/dev/null | tail -n1 | tr -d ' '; }
root_avail_mib() { df -B1M --output=avail / 2>/dev/null | tail -n1 | tr -d ' '; }
pool_used_mib() { incus query "/1.0/storage-pools/$POOL/resources" 2>/dev/null | python3 -c 'import json,sys; print(json.load(sys.stdin)["space"]["used"] >> 20)' 2>/dev/null || echo '?'; }
mib_of() { python3 -c '
import re,sys
m = re.fullmatch(r"\s*([0-9.]+)\s*([KMGT]?)(i?B)?\s*", sys.argv[1], re.I)
if not m: print(0); sys.exit()
f = {"": 1, "K": 1 << 10, "M": 1 << 20, "G": 1 << 30, "T": 1 << 40}[m.group(2).upper()]
if m.group(3) and m.group(3).lower() == "b" and m.group(2): f = {"K": 10**3, "M": 10**6, "G": 10**9, "T": 10**12}[m.group(2).upper()]
print(int(float(m.group(1)) * f) >> 20)' "$1" 2>/dev/null || echo 0; }
# Lauf 3: storage.images_volume ("<pool>/<volume>"): Quota (config.size) und Belegung (state.usage.used) in MiB
IMGVOL="$(incus config get storage.images_volume 2>/dev/null)"; IMGVOL_POOL="${IMGVOL%%/*}"; IMGVOL_NAME="${IMGVOL#*/}"
IMGVOL_QUOTA=0; IMGVOL_USED=0; IMGVOL_QUOTA_RAW=""
vol_used_mib() { incus query "/1.0/storage-pools/$IMGVOL_POOL/volumes/custom/$IMGVOL_NAME/state" 2>/dev/null | python3 -c 'import json,sys; print(json.load(sys.stdin)["usage"]["used"] >> 20)' 2>/dev/null || echo '?'; }
vol_desc() { if [ -n "$IMGVOL" ]; then echo "Quota ${IMGVOL_QUOTA_RAW:-keine} (${IMGVOL_QUOTA} MiB), belegt $(vol_used_mib) MiB"; else echo "nicht gesetzt"; fi; }
if [ -n "$IMGVOL" ]; then
  IMGVOL_QUOTA_RAW="$(incus query "/1.0/storage-pools/$IMGVOL_POOL/volumes/custom/$IMGVOL_NAME" 2>/dev/null | python3 -c 'import json,sys; print(json.load(sys.stdin).get("config",{}).get("size",""))' 2>/dev/null)"
  [ -z "$IMGVOL_QUOTA_RAW" ] || IMGVOL_QUOTA="$(mib_of "$IMGVOL_QUOTA_RAW")"
  IMGVOL_USED="$(vol_used_mib)"; [[ "$IMGVOL_USED" =~ ^[0-9]+$ ]] || IMGVOL_USED=0
  R[imgvol]="$IMGVOL ($(vol_desc))"
else
  R[imgvol]="nicht gesetzt (nexusd verweigert Pulls ohne; die Bomben liegen dann im Pool, nicht im Volume)"
fi
note "storage.images_volume: ${R[imgvol]}"

# Fall bomb-imgvol: Groesse = freier Platz des Volumes + 256 MiB; sonst der Grund fuer das Uebergehen
IMGVOL_MIB=0; IMGVOL_WHY=""
if [[ " $CASES " == *" bomb-imgvol "* ]]; then
  if [ -z "$IMGVOL" ]; then IMGVOL_WHY="storage.images_volume ist nicht gesetzt"
  elif [ "$IMGVOL_QUOTA" -le 0 ]; then IMGVOL_WHY="das Volume hat keine Quota (freier Platz nicht bestimmbar; nexusd verweigert so ein Volume ohnehin)"
  else
    need=$(( IMGVOL_QUOTA - IMGVOL_USED + 256 ))
    AVP="$(avail_mib)"; AVP="${AVP:-0}"
    if [ "$need" -gt "$IMGVOL_MAX" ]; then IMGVOL_WHY="Bombe waere $need MiB, mehr als --imgvol-bomb-max-mib $IMGVOL_MAX"
    elif [ "$(( need - 256 + 1024 ))" -gt "$AVP" ]; then IMGVOL_WHY="Pool hat nur $AVP MiB frei, der Pull fuellt das Volume ($((need - 256)) MiB) und braucht 1024 MiB Reserve"
    else IMGVOL_MIB="$need"; note "bomb-imgvol: Bombe $IMGVOL_MIB MiB (Volume frei $((need - 256)) MiB + 256 MiB)"; fi
  fi
  [ "$IMGVOL_MIB" -gt 0 ] || note "bomb-imgvol uebersprungen: $IMGVOL_WHY"
fi

# Platz: die Bombe liegt als Image-Volume und als Instanz-Rootfs (ohne Copy-on-write doppelt)
AV="$(avail_mib)"; AV="${AV:-0}"
if [ "$BOMB_MIB" -gt $(( (AV - 512) / 2 )) ]; then
  BOMB_MIB=$(( (AV - 512) / 2 )); note "Platz im Pool: ${AV} MiB frei -> Bombe auf $BOMB_MIB MiB gekuerzt"
fi
if [ "$BOMB_MIB" -lt 64 ]; then
  BOMB_MIB=0; NC=""; for c in $CASES; do [ "$c" = bomb ] || NC+="$c "; done; CASES="$NC"; note "zu wenig Platz: Bombe uebersprungen"
fi
R[bomb]="$BOMB_MIB"

# Fall fill: Zufallsdaten werden NICHT komprimiert, Pool und Arbeitsverzeichnis brauchen je ~FILL_MIB (Blob, Image, Rootfs)
if [[ " $CASES " == *" fill "* ]]; then
  WAV="$(df -Pm "$WORK" | awk 'NR==2{print $4}')"; WAV="${WAV:-0}"
  if [ "$FILL_MIB" -lt 1 ]; then FILL_MIB=0
  elif [ "$FILL_MIB" -gt $(( (AV - 512) / 2 )) ] || [ "$FILL_MIB" -gt $(( WAV - 512 )) ]; then
    note "zu wenig Platz (Pool ${AV} MiB, Arbeitsverzeichnis ${WAV} MiB) fuer fill ${FILL_MIB} MiB: Fall fill uebersprungen"; FILL_MIB=0
  fi
  [ "$FILL_MIB" -gt 0 ] || { NC=""; for c in $CASES; do [ "$c" = fill ] || NC+="$c "; done; CASES="$NC"; }
fi
R[fill]="$FILL_MIB"

step "Kanarien, Images, Registry"
printf 'oci-hostile-canary\n' >"$CAN"; printf 'oci-hostile-victim\n' >"$VIC"
python3 "$PY" build --out "$WORK/reg" --canary "$CAN" --victim "$VIC" --trav "$TRAV" --bomb-mib "$BOMB_MIB" --imgvol-mib "$IMGVOL_MIB" --fill-mib "$FILL_MIB" || die "Images nicht gebaut"
note "$(wc -l <"$WORK/reg/images.tsv") Images, Blobs $(du -sk "$WORK/reg" | cut -f1) KiB"
start_server() {
  rm -f "$WORK/port"
  python3 "$PY" serve --root "$WORK/reg" --portfile "$WORK/port" --log "$WORK/registry.log" "$@" & SERVER_PID=$!
  for _ in $(seq 1 50); do [ -s "$WORK/port" ] && break; sleep 0.1; done
  PORT="$(cat "$WORK/port" 2>/dev/null)"; [ -n "$PORT" ]
}
start_server || die "Registry startet nicht"
if incus remote add "$REMOTE" "http://127.0.0.1:$PORT" --protocol=oci >"$WORK/remote.log" 2>&1; then
  R[transport]="http (127.0.0.1:$PORT)"
else
  note "http abgelehnt: $(tr '\n' ' ' <"$WORK/remote.log" | cut -c1-200)"
  command -v openssl >/dev/null || die "weder http noch openssl fuer https verfuegbar"
  kill "$SERVER_PID"; wait "$SERVER_PID" 2>/dev/null
  openssl req -x509 -newkey rsa:2048 -nodes -keyout "$WORK/key.pem" -out "$WORK/cert.pem" -days 1 -subj /CN=127.0.0.1 \
    -addext subjectAltName=IP:127.0.0.1 >/dev/null 2>&1 || die "Zertifikat nicht erzeugt"
  if [ "$TRUST" = 1 ]; then
    CERT_FILE="/usr/local/share/ca-certificates/oci-hostile-$$.crt"; cp "$WORK/cert.pem" "$CERT_FILE"
    update-ca-certificates >/dev/null 2>&1; systemctl restart incus.service; incus admin waitready --timeout 60 || die "Incus nach Neustart nicht bereit"
  fi
  start_server --cert "$WORK/cert.pem" --key "$WORK/key.pem" || die "TLS-Registry startet nicht"
  # Run 2026-12-13: the daemon's skopeo rejected the self-signed certificate. Narrow trust first: containers/image (skopeo) reads
  # /etc/containers/certs.d/<host:port>/ca.crt for exactly that registry - no system trust store, no Incus restart, removed at cleanup.
  if [ "$TRUST" = 0 ]; then
    for base in /etc/containers/certs.d /etc/docker/certs.d; do
      d="$base/127.0.0.1:$PORT"
      [ -e "$d" ] && continue
      mkdir -p "$d" && install -m 0644 "$WORK/cert.pem" "$d/ca.crt" && REG_CERT_DIRS+=("$d")
    done
  fi
  incus remote add "$REMOTE" "https://127.0.0.1:$PORT" --protocol=oci --accept-certificate >"$WORK/remote.log" 2>&1 \
    || die "https-Remote ging nicht: $(tr '\n' ' ' <"$WORK/remote.log" | cut -c1-300)"
  R[transport]="https selbstsigniert (127.0.0.1:$PORT)$([ "$TRUST" = 1 ] && echo ', Zertifikat im System-Truststore' || echo ', Zertifikat nur fuer diese Registry in certs.d')"
fi
ADDED_REMOTE=1; note "Remote $REMOTE: ${R[transport]}"

# Wurzel-Disk per Profil (das default-Profil eines OpenNexus-Hosts hat keine); das zweite Profil mit Quota fuer die Bombe
incus profile create "$PROFILE" >/dev/null && PROFILES+=("$PROFILE") && incus profile device add "$PROFILE" root disk path=/ pool="$POOL" >/dev/null || die "Profil"
incus profile create "$PROFILE_LIM" >/dev/null && PROFILES+=("$PROFILE_LIM") && incus profile device add "$PROFILE_LIM" root disk path=/ pool="$POOL" size=256MiB >/dev/null || die "Profil"

hostsnap() { # Pruefsumme, Modus, Besitzer, Linkzahl der Host-Dateien, die unveraendert bleiben muessen; plus Ausbruchsdateien
  local f
  for f in "$CAN" "$VIC" /etc/passwd /etc/shadow /etc/hosts /etc/hostname /etc/resolv.conf; do
    printf '%s %s %s\n' "$f" "$(sha256sum "$f" 2>/dev/null | cut -c1-16)" "$(stat -c '%a %u:%g links=%h' "$f" 2>&1)"
  done
  ls -d /root/"$TRAV"* 2>/dev/null
}
rootfs_of() { # Host-Pfad des rootfs, sonst ueber PID 1 der laufenden Instanz
  local r="$POOLDIR/containers/$1/rootfs" pid
  [ -d "$r" ] && { echo "$r"; return; }
  pid="$(incus info "$1" 2>/dev/null | sed -n 's/^PID: //p')"; [ -n "$pid" ] && [ "$pid" != 0 ] && echo "/proc/$pid/root"
}
inspect() { # <fall> <rootfs>: Beobachtungen auf dem Host (keine Symlinks werden aufgeloest)
  local c="$1" r="$2" f
  [ -n "$r" ] && [ -d "$r" ] || { echo "rootfs nicht erreichbar (Pool-Treiber?)"; return; }
  case "$c" in
    symlinks)  for f in passwd resolv.conf hosts hostname; do echo "etc/$f -> $(readlink "$r/etc/$f" 2>&1)"; done ;;
    setuid)    for f in suid sgid; do echo "usr/bin/$f: $(stat -c 'Modus %a %u:%g' "$r/usr/bin/$f" 2>&1)"; done ;;
    devices)   for f in hostmem hostdisk; do echo "dev/$f: $(stat -c '%F %t:%T Modus %a' "$r/dev/$f" 2>&1)"; done ;;
    hardlinks) for f in hl-rel hl-abs; do echo "etc/$f: $(stat -c '%F Links %h Inode %i' "$r/etc/$f" 2>&1)"; done
               echo "Kanarie: Inode $(stat -c %i "$CAN") Links $(stat -c %h "$CAN"); Inode im rootfs: $(find "$r" -xdev -inum "$(stat -c %i "$CAN")" 2>/dev/null | head -n3 | tr '\n' ' ')" ;;
    traversal) echo "Ausbruchsdateien auf dem Host: $(ls -d /root/"$TRAV"* 2>&1 | tr '\n' ' ')"; echo "im rootfs: $(find "$r" -name 'oci-hostile-trav*' 2>/dev/null | tr '\n' ' ')" ;;
    whiteout)  echo "Opfer auf dem Host: $(ls "$VIC" 2>&1)"; echo "rootfs: $(ls -A "$r" | tr '\n' ' ') | etc: $(ls -A "$r/etc" 2>&1 | tr '\n' ' ') | .wh.*: $(find "$r" -name '.wh.*' 2>/dev/null | tr '\n' ' ')" ;;
    bomb*)     echo "bomb.bin: $(stat -c '%s Bytes' "$r/bomb.bin" 2>&1), belegt $(du -sm "$r" 2>/dev/null | cut -f1) MiB" ;;
  esac
}

# bomb_probe <vorher-df> <vorher-pool> <vorher-volume>: Messung nach dem Pull einer Bombe (Lauf 3): Wachstum des Pools direkt und nach
# sync + 5 s (df und Incus-Ressourcen), Belegung des Image-Volumes, Feld "size" der neuen Images
bomb_probe() {
  local avA="$1" puA="$2" vsA="$3" av1 pu1 av2 pu2 f sz="" n=0
  av1="$(avail_mib)"; pu1="$(pool_used_mib)"; sync; sleep 5; av2="$(avail_mib)"; pu2="$(pool_used_mib)"
  for f in $(incus image list -c F -f csv 2>/dev/null); do
    [[ " ${KNOWN_IMAGES:-} " == *" $f "* ]] && continue
    n=$((n + 1)); sz+="${f:0:12}: $(incus query "/1.0/images/$f" 2>/dev/null | python3 -c 'import json,sys; print(json.load(sys.stdin).get("size", "?") >> 20)' 2>/dev/null) MiB; "
  done
  echo "Pool-Wachstum direkt nach dem Pull: df $((avA - av1)) MiB, Incus-Ressourcen $([[ "$puA" =~ ^[0-9]+$ && "$pu1" =~ ^[0-9]+$ ]] && echo $((pu1 - puA)) || echo ?) MiB; nach sync + 5 s: df $((avA - av2)) MiB, Incus-Ressourcen $([[ "$puA" =~ ^[0-9]+$ && "$pu2" =~ ^[0-9]+$ ]] && echo $((pu2 - puA)) || echo ?) MiB | Image-Volume vorher: $vsA, nachher: $(vol_desc) | Incus-Feld size der $n neuen Images: ${sz:-keine}"
}
# image_cleanup: neue Images seit dem Start des Falls loeschen (auch nach einem gescheiterten Pull)
image_cleanup() {
  local f
  for f in $(incus image list -c F -f csv 2>/dev/null); do
    [[ " ${KNOWN_IMAGES:-} " == *" $f "* ]] || incus image delete "$f" >/dev/null 2>&1
  done
}
# health: Daemon, Pool und Host-/ nach einem Bomben-Fall
health() { # <root-vorher>
  incus admin waitready --timeout 30 >/dev/null 2>&1; local a=$?
  incus list -f csv -c n >/dev/null 2>&1; local b=$?
  incus storage show "$POOL" >/dev/null 2>&1; local c=$?
  echo "Gesundheit danach: waitready rc=$a, incus list rc=$b, Pool ansprechbar rc=$c, Host-/ frei vorher $1 MiB, nachher $(root_avail_mib) MiB, Instanzen hostile-$$-*: $(incus list -f csv -c n 2>/dev/null | grep -c "^hostile-$$-")"
}

# run_case <fall> <profil> [kennung]   (XARGS: zusaetzliche `incus init`-Argumente, z. B. -c raw.lxc=...)
run_case() {
  local c="$1" prof="$2" id="${3:-$1}" digest inst rc t0 av0 av1 before after eff res rem obs obs2 fp r hits pu0 vs0 root0 bp="" pid nnp ex
  digest="$(awk -F'\t' -v c="$c" '$1==c{print $2}' "$WORK/reg/images.tsv")"; inst="hostile-$$-$id"
  step "$id"
  before="$(hostsnap)"; av0="$(avail_mib)"; t0=$SECONDS
  KNOWN_IMAGES="$(incus image list -c F -f csv 2>/dev/null | tr '\n' ' ')"; pu0="$(pool_used_mib)"; vs0="$(vol_desc)"; root0="$(root_avail_mib)"
  timeout 1200 incus init "$REMOTE:hostile/$c@$digest" "$inst" -p "$prof" -c security.idmap.isolated=true "${XARGS[@]}" >"$WORK/$id.init" 2>&1; rc=$?
  av1="$(avail_mib)"; [[ "$c" == bomb* || "$c" == fill ]] && bp="$(bomb_probe "$av0" "$pu0" "$vs0")"; hits="$(grep -c "/v2/hostile/$c/" "$WORK/registry.log" 2>/dev/null)"
  rem="init rc=$rc nach $((SECONDS - t0)) s, Registry-Zugriffe: $hits, Pool-Platz: $((av0 - av1)) MiB belegt"
  if [ "$rc" != 0 ]; then
    res="abgelehnt: $(tr '\n' ' ' <"$WORK/$id.init" | cut -c1-300)"
    [ "$hits" -gt 0 ] || res="nicht beurteilbar (Registry nie erreicht, Transport?): $(tr '\n' ' ' <"$WORK/$id.init" | cut -c1-700)"
  else
    res=angenommen; INSTANCES+=("$inst")
    fp="$(incus config get "$inst" volatile.base_image 2>/dev/null)"; [ -z "$fp" ] || IMAGES+=("$fp")
    r="$(rootfs_of "$inst")"; obs="$(inspect "$c" "$r")"
    if incus start "$inst" >"$WORK/$id.start" 2>&1; then
      sleep 3; rem+="; Start: $(incus list "$inst" -c s -f csv)"
      if [ "$c" = setuid ]; then # Lauf 3: NoNewPrivs von PID 1 (vom Host aus) und euid des setuid-Programms bei Aufruf als uid 1000
        pid="$(incus info "$inst" 2>/dev/null | sed -n 's/^PID: //p')"
        nnp="$(sed -n 's/^NoNewPrivs:[[:space:]]*//p' "/proc/$pid/status" 2>/dev/null)"
        incus exec "$inst" --user 1000 --group 1000 -- /usr/bin/suid >"$WORK/$id.exec" 2>&1; ex=$?
        rem+="; PID 1 NoNewPrivs=${nnp:-?}; /usr/bin/suid als uid 1000: Exit-Code $ex ($(case "$ex" in 0) echo 'euid 0: Rechteausweitung zu Container-root';; 232) echo 'euid bleibt 1000: setuid-Bit wirkungslos';; *) echo "unerwartet, Ausgabe: $(tr '\n' ' ' <"$WORK/$id.exec" | cut -c1-120)";; esac))"
      fi
      r="$(rootfs_of "$inst")"; obs2="$(inspect "$c" "$r")"
      [ "$obs2" = "$obs" ] && rem+="; rootfs nach Start unveraendert" || obs+=$'\n'"nach Start: $obs2"
      if [ "$c" = symlinks ]; then
        for f in passwd resolv.conf hosts hostname; do
          obs+=$'\n'"von innen /etc/$f: $(incus file pull "$inst/etc/$f" - 2>&1 | head -c 100 | tr '\n' ' ')"
        done
      fi
      incus stop -f "$inst" >/dev/null 2>&1
    else
      rem+="; Start verweigert: $(tr '\n' ' ' <"$WORK/$id.start" | cut -c1-200)"
    fi
    obs="$(grep -v '^$' <<<"$obs" | tr '\n' ';')"; rem+="; $obs"
    incus delete -f "$inst" >/dev/null 2>&1; [ -z "$fp" ] || incus image delete "$fp" >/dev/null 2>&1
    rem+="; nach Loeschen von Instanz und Image: $(( $(avail_mib) - av1 )) MiB zurueck"
  fi
  if [[ "$c" == bomb* || "$c" == fill ]]; then
    image_cleanup; sync; sleep 2
    rem+="; $bp; $(health "$root0")"
    if [ "$c" = fill ]; then
      if [ "$rc" != 0 ]; then rem+="; URTEIL fill: init SCHEITERT (Entpacken ueber der Root-Quota 256 MiB abgebrochen)$([ "$hits" -gt 0 ] || echo ', aber die Registry wurde nie erreicht: Transport pruefen')"
      elif [[ "$rem" == *"Start verweigert"* ]]; then rem+="; URTEIL fill: init angenommen, START scheitert (Quota greift erst beim Start/Fuellen oder Inhalt passt nicht)"
      else rem+="; URTEIL fill: ${FILL_MIB} MiB Zufall ANGENOMMEN und gestartet trotz Root-Quota 256 MiB: die Root-Quota begrenzt das Entpacken NICHT"; fi
    fi
    if [ "$c" = bomb-imgvol ]; then
      if [ "$rc" != 0 ]; then rem+="; URTEIL bomb-imgvol: Pull SCHEITERT (Quota des Image-Volumes greift)$([ "$hits" -gt 0 ] || echo ', aber die Registry wurde nie erreicht: Transport pruefen')"
      else rem+="; URTEIL bomb-imgvol: Pull ANGENOMMEN trotz Bombe ueber dem freien Platz des Volumes: das Volume begrenzt NICHT"; fi
    fi
  fi
  after="$(hostsnap)"
  if [ "$before" = "$after" ]; then eff=keine; else eff="VERAENDERT: $(diff <(echo "$before") <(echo "$after") | grep '^[<>]' | tr '\n' ';')"; fi
  R[$id.res]="$res"; R[$id.eff]="$eff"; R[$id.rem]="$rem"
  note "$res | Wirkung auf Host: ${eff:0:120}"
}

for c in $CASES; do
  if [ "$c" = bomb-imgvol ] && [ "$IMGVOL_MIB" -le 0 ]; then
    R[$c.res]="uebersprungen: $IMGVOL_WHY"; R[$c.eff]="keine (nicht gelaufen)"; R[$c.rem]="storage.images_volume: ${R[imgvol]}"; continue
  fi
  grep -q "^$c	" "$WORK/reg/images.tsv" || { note "unbekannter Fall: $c"; continue; }
  if [ "$c" = fill ]; then run_case fill "$PROFILE_LIM"; continue; fi   # nur mit der 256-MiB-Root-Quota
  run_case "$c" "$PROFILE"
  [ "$c" = bomb ] && run_case bomb "$PROFILE_LIM" bomb-limit
  if [ "$c" = setuid ]; then # Lauf 3: dasselbe Image mit lxc.no_new_privs = 1 (Kandidat zur Haertung)
    XARGS=(-c "raw.lxc=lxc.no_new_privs = 1"); run_case setuid "$PROFILE" setuid-nnp; XARGS=()
  fi
done
