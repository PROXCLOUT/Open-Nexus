#!/usr/bin/env bash
# OpenNexus OS - Probe: greift die feste Reduktion von nexusd (ADR-0028 1.2) in einer Incus-OCI-Instanz?
#
# HINWEIS (2026-12-13): nexusd setzt seit der Messung Lauf 8 (docs/security/messungen/2026-12-13-reduktionsprobe-lauf8-nnp.txt) in raw.lxc
# zusaetzlich `lxc.no_new_privs = 1`. Das Ziel von nexusd entspricht damit der Variante V8, nicht mehr V7. V7 bleibt unveraendert als
# Vergleich (ohne NNP) erhalten, damit die Messhistorie nachvollziehbar bleibt.
#
# Anlass: Der OCI-Spike (2026-12-06, Incus 7.0.2 LTS) zeigte nach "raw.lxc = lxc.cap.drop ..." unveraendert alle
# Capabilities (CapEff 000001ffffffffff). Diese Probe startet ein Referenzimage (postgres:16) nacheinander in Varianten und misst jeweils
# /proc/1/status, die erzeugte LXC-Konfiguration, Seccomp-Wirkung (unshare, mount), user.max_user_namespaces und Bereitschaft (postgres: pg_isready auf 127.0.0.1:5432 und uid 999 nach dem gosu-Wechsel):
#   V0  ohne Reduktion (Vergleich)
#   V1  nur raw.lxc lxc.cap.drop (Sperrliste von nexusd)
#   V2  nur raw.lxc lxc.cap.keep (Allowlist ociKeptCaps)
#   V3  nur security.syscalls.deny (reine Syscall-Namen; Incus lehnt "[all]" und Argumentregeln ab) + deny_default + deny_compat
#   V4  nur linux.sysctl.user.max_user_namespaces=0
#   V5  nur raw.seccomp (vollstaendiges nexusd-Profil mit [all], clone-Flags und socket-Familien)
#   V6  Kombination cap.keep + V3 + V4 (laeuft postgres damit?)
#   V7  Zielbild nexusd: cap.keep + raw.seccomp (Incus-Standardregeln + nexusd-Regeln, Aktion errno) + max_user_namespaces=0
#   V8  V7 + raw.lxc "lxc.no_new_privs = 1" (Lauf 8, Kandidat zur Haertung gegen setuid-Programme im Image)
# Lauf 8 (2026-12-13, offener Punkt aus docs/security/messungen/2026-12-13-feindliche-images.txt): setuid-Bits bleiben beim Entpacken
# erhalten und NoNewPrivs ist unter V7 0 (Lauf 7). V8 = V7 + lxc.no_new_privs = 1. Je Variante steht jetzt eine Zeile "NNP:" in der
# Zusammenfassung: NoNewPrivs von PID 1 und die Zahl der Prozesse mit NoNewPrivs 1 von allen (Erwartung V8: alle 1, V7: alle 0).
# Der Rest der Zusammenfassung (postgres pg_isready + uid 999 nach gosu, redis PONG, s6/static laufen) zeigt, ob NNP etwas bricht:
# gosu wechselt per setuid()/setgid() von root, das darf NNP nicht verhindern (NNP sperrt nur Rechtegewinn durch execve).
#   --variants "V7 V8"                              postgres unter V7 und V8
#   --images "postgres redis s6 static" --extra-variant V8|V7|both   die Zusatzimages unter V8 (Standard V7; both = beide, Namen V7-redis, V8-redis ...)
#   Betreiberbefehl: sudo bash scripts/spike/oci-reduction-probe.sh --on-this-host-with-vm-snapshot --variants "V7 V8" \
#                      --images "redis s6 static" --extra-variant both
# Dritter Lauf: V3/V6 stoppen (Incus' deny-Aktion beendet den Init beim Probieren), V5 laeuft. Standard: V0 und V7;
# andere Varianten mit --variants "V1 V3 ..." waehlen.
# Zweiter Lauf: der erste zeigte "Invalid syscall name [all]" fuer security.syscalls.deny.
# Vierter Lauf (BC-21): je Variante 32-Bit-Nachweis: statische ELF-Programme (scripts/spike/oci_elf.py, ohne Compiler) rufen per
# `int 0x80` (i386) bzw. `syscall` (x86_64, Kontrolle) unshare(CLONE_NEWUSER), mount, io_uring_setup und socket(AF_ALG) auf; Exit-Code
# 0 = Aufruf ging durch, N = errno N (1 EPERM = gesperrt, 14/2 = Kernel erreicht, 38 ENOSYS, 97 EAFNOSUPPORT; 126/127 = nicht startbar).
# Kontrollen: getpid (muss 0 sein), enosys (muss 38 sein). Ohne root/Incus pruefen: bash oci-reduction-probe.sh --selftest-elf
# Siebter Lauf (2026-12-10): Das Referenzimage wechselte von Crafty Controller zu docker.io/library/postgres:16 (Crafty ist kein Ziel mehr;
# Ziel sind eigene docker-compose-Stacks mit app + postgres:16 + redis:7, ADR-0030). Postgres bekommt POSTGRES_PASSWORD (je Lauf zufaellig)
# und prueft die Reduktion an einem Image mit gosu-Wechsel: setuid/setgid muessen unter V7 noch gehen (Prozesse laufen danach als uid 999).
# Ausserdem: welches Feld des Incus-Images den OCI-Digest traegt (fuer die Digest-Nachpruefung in nexusd, BC-09).
# Fuenfter Lauf (Pruefung nach Phase 0, docs/security/reviews/2026-12-pruefpunkt-b-c-container.md, M1-M7), je Variante:
#   M1  CapInh/CapPrm/CapEff/CapBnd/CapAmb, Name und exe JEDES Prozesses; Urteil gegen 0xa00405fb (nur V7 aussagekraeftig);
#       lxc.conf: lxc.init.cmd / lxc.execute.cmd / lxc.cap.drop. Mit --images zusaetzlich zwei Images in V7: s6-overlay (Einstieg
#       /init) und ein statischer Einstieg, der nie ein execve macht (busybox sleep als PID 1).
#   M2  i386: socket ueber 359 UND socketcall fuer AF_ALG/AF_VSOCK/AF_RDS, clone, clone3, unshare, io_uring_setup, mount,
#       umount (22), umount2; danach das LXC-Protokoll auf "not supported on compat arch" & Co. durchsuchen (Anzahl)
#   M4  Schreibversuch auf /proc/sys/user/max_user_namespaces in der Instanz (erwartet: scheitert, Wert bleibt 0)
#   M5  Fingerabdruck des Images, Eigenschaft id, und was id nach einem Pull per TAG enthaelt (Lauf 5, gitlab: id = Repo@Digest; Lauf 7, docker.io: id = Tag-Echo ohne Digest, siehe Messung 2026-12-13)
#   M6  Exec-Shell als root und als Benutzer 1000: id, Gruppen, Cap*/Seccomp/NoNewPrivs aus /proc/self/status
#   M7  Netlink-Schreibzugriff (Dummy-Schnittstelle anlegen: python3 mit Rohsocket, sonst ip, sonst nft); erwartet EPERM
# Sechster Lauf (Nachpruefung der Messungen, Review "Pruefung der Messungen M1-M7"):
#   M6  die Zusammenfassung nennt jetzt ausdruecklich id, Groups, Seccomp, NoNewPrivs und Cap* der Exec-Shell (root und 1000) mit Urteil
#   M9  negative Lesezugriffe aus der Exec-Shell als root auf /proc/1/{mem,environ,fd,root,exe,map_files} (erwartet: alle verweigert,
#       nur aussagekraeftig in V7; V0 hat volle Capabilities) und die fd-Liste des ersten Image-Prozesses (erwartet: nur 0, 1, 2)
#   F2  Freigabebedingung F2: in V7 muessen i386-alg, i386-alg359, i386-vsock, i386-vsock359 alle 97 sein (Modulsperre wirksam, nach Neustart).
#       Auf einem Host mit --allow-vsock sind vsock-Werte != 97 erwartet und gehoeren in die Ausnahme (R-38), nicht in F2.
#
# WEGWERF-VM oder Test-Host mit VM-Snapshot. Angelegt und geloescht werden nur probe-*-Instanzen und Remotes; je Variante
# laeuft nur eine Instanz (1 GiB). Hosts mit Echtdaten-Marke werden immer verweigert.
#
#   sudo bash scripts/spike/oci-reduction-probe.sh --throwaway-vm | --on-this-host-with-vm-snapshot  [--digest sha256:...]
#        [--variants "V0 V7"] [--images "postgres redis s6 static"] [--s6-image ghcr.io/linuxserver/nginx:latest]
#        [--extra-variant V7|V8|both]
#        [--static-image docker.io/library/busybox:latest] [--redis-image docker.io/library/redis:7] [--lxc-debug]
#
# --lxc-debug (BC-33): haengt "lxc.log.level = debug" an raw.lxc der V7-Instanzen. Dann stehen die Seccomp-Zeilen von liblxc im Protokoll
# ("Adding native/compat rule for syscall[41:socket]", "The syscall[41:socket] is not supported on compat arch[...]"); die Probe druckt
# die Treffer zu socket/socketcall. Erwartet (Quellcode liblxc seccomp.c): fuer socket gibt es eine native Regel, aber KEINE compat-Regel
# fuer i386, weil libseccomp "socket" auf x86 als Pseudo-Syscall (-101) aufloest und do_resolve_add_rule das uebergeht.
#
# --images: postgres (Standard) | redis | s6 | static; redis, s6 und static laufen nur als V7 (Name V7-redis, V7-s6, V7-static), mit
# --extra-variant V8 als V8 (V8-redis ...), mit --extra-variant both als beides. Die Digests loest die Probe
# zur Laufzeit ueber die Registry-API auf (erlaubte Registries: docker.io, ghcr.io, registry.gitlab.com, quay.io).
# Das Seccomp-Profil unten ist eine Kopie von components/nexusd/internal/backend/incus/testdata/raw_seccomp.golden; der Test
# scripts/tests/host-setup-dryrun-test.sh stellt sicher, dass beide gleich sind. Werte V1/V2: kopiert aus ocicfg.go.
set -uo pipefail

CONFIRMED=0; ONHOST=0; DIGEST=""; VARIANTS="V0 V7"; IMAGES="postgres"; LXCDEBUG=0; EXTRAVAR="V7"
S6_IMAGE="ghcr.io/linuxserver/nginx:latest"; STATIC_IMAGE="docker.io/library/busybox:latest"; REDIS_IMAGE="docker.io/library/redis:7"
while [ $# -gt 0 ]; do
  case "$1" in
    --throwaway-vm) CONFIRMED=1 ;;
    --on-this-host-with-vm-snapshot) CONFIRMED=1; ONHOST=1 ;;
    --variants) VARIANTS="${2:?--variants braucht eine Liste}"; shift ;;
    --images) IMAGES="${2:?--images braucht eine Liste}"; shift ;;
    --s6-image) S6_IMAGE="${2:?--s6-image braucht eine Referenz}"; shift ;;
    --static-image) STATIC_IMAGE="${2:?--static-image braucht eine Referenz}"; shift ;;
    --redis-image) REDIS_IMAGE="${2:?--redis-image braucht eine Referenz}"; shift ;;
    --selftest-elf) exec python3 "$(dirname "${BASH_SOURCE[0]}")/oci_elf.py" selftest ;;
    --extra-variant) EXTRAVAR="${2:?--extra-variant braucht V7, V8 oder both}"; shift ;;
    --lxc-debug) LXCDEBUG=1 ;;
    --digest) DIGEST="${2:?--digest braucht einen Wert}"; shift ;;
    -h|--help) sed -n '2,70p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
    *) echo "Unbekannte Option: $1" >&2; exit 2 ;;
  esac
  shift
done
case "$EXTRAVAR" in V7|V8|both) ;; *) echo "--extra-variant: V7, V8 oder both" >&2; exit 2 ;; esac
for i in $IMAGES; do case "$i" in postgres|redis|s6|static) ;; *) echo "Unbekanntes Image in --images: $i (postgres | redis | s6 | static)" >&2; exit 2 ;; esac; done

REGISTRY_HOST=docker.io
REPO=library/postgres
PG_TAG=16
# POSTGRES_PASSWORD: je Lauf zufaellig, nur fuer die Wegwerf-Instanzen, wird nicht gedruckt
PGPASS="$(head -c 16 /dev/urandom | od -An -tx1 | tr -d ' \n')"
ELF_PY="$(dirname "${BASH_SOURCE[0]}")/oci_elf.py"
WORK="$(mktemp -d /var/tmp/oci-probe.XXXXXX)"
INSTANCES=(); ADDED_REMOTES=(); LABELS=(); F2_FILE="$WORK/f2.txt"
die() { printf 'FEHLER: %s\n' "$*" >&2; exit 1; }
step() { printf '\n==> %s\n' "$*"; }
note() { printf '    %s\n' "$*"; }
declare -A R RMT
KEEP_MASK=0xa00405fb   # CapBnd aus ociKeptCaps (ocicfg.go)

RAW_DROP='lxc.cap.drop = audit_control audit_read block_suspend bpf checkpoint_restore dac_read_search ipc_lock ipc_owner lease linux_immutable mac_admin mac_override mknod net_admin net_broadcast net_raw perfmon sys_admin sys_boot sys_module sys_nice sys_pacct sys_ptrace sys_rawio sys_resource sys_time sys_tty_config syslog wake_alarm'
RAW_KEEP='lxc.cap.keep = audit_write chown dac_override fowner fsetid kill net_bind_service setfcap setgid setpcap setuid sys_chroot'
MAXUSERNS=0
read -r -d '' SECCOMP <<'SECCOMP_END'
[all]
_sysctl errno 1
acct errno 1
add_key errno 1
bpf errno 1
clock_adjtime errno 1
clock_settime errno 1
clone errno 1 [0,1073741824,SCMP_CMP_MASKED_EQ,1073741824]
clone errno 1 [0,131072,SCMP_CMP_MASKED_EQ,131072]
clone errno 1 [0,134217728,SCMP_CMP_MASKED_EQ,134217728]
clone errno 1 [0,268435456,SCMP_CMP_MASKED_EQ,268435456]
clone errno 1 [0,33554432,SCMP_CMP_MASKED_EQ,33554432]
clone errno 1 [0,536870912,SCMP_CMP_MASKED_EQ,536870912]
clone errno 1 [0,67108864,SCMP_CMP_MASKED_EQ,67108864]
clone3 errno 38
create_module errno 1
delete_module errno 1
finit_module errno 1
fsconfig errno 1
fsmount errno 1
fsopen errno 1
fspick errno 1
get_kernel_syms errno 1
init_module errno 1
io_uring_enter errno 1
io_uring_register errno 1
io_uring_setup errno 1
ioperm errno 1
iopl errno 1
kcmp errno 1
kexec_file_load errno 1
kexec_load errno 1
keyctl errno 1
lookup_dcookie errno 1
mbind errno 1
migrate_pages errno 1
mount errno 1
mount_setattr errno 1
move_mount errno 1
move_pages errno 1
name_to_handle_at errno 1
nfsservctl errno 1
open_by_handle_at errno 1
open_tree errno 1
perf_event_open errno 1
personality errno 1
pidfd_getfd errno 1
pivot_root errno 1
process_madvise errno 1
process_vm_readv errno 1
process_vm_writev errno 1
ptrace errno 1
query_module errno 1
quotactl errno 1
quotactl_fd errno 1
reboot errno 1
request_key errno 1
set_mempolicy errno 1
set_mempolicy_home_node errno 1
setns errno 1
settimeofday errno 1
socket errno 93 [2,262,SCMP_CMP_MASKED_EQ,4294967295]
socket errno 97 [0,11,SCMP_CMP_MASKED_EQ,4294967295]
socket errno 97 [0,12,SCMP_CMP_MASKED_EQ,4294967295]
socket errno 97 [0,13,SCMP_CMP_MASKED_EQ,4294967295]
socket errno 97 [0,14,SCMP_CMP_MASKED_EQ,4294967295]
socket errno 97 [0,15,SCMP_CMP_MASKED_EQ,4294967295]
socket errno 97 [0,17,SCMP_CMP_GE]
socket errno 97 [0,3,SCMP_CMP_MASKED_EQ,4294967295]
socket errno 97 [0,4,SCMP_CMP_MASKED_EQ,4294967295]
socket errno 97 [0,5,SCMP_CMP_MASKED_EQ,4294967295]
socket errno 97 [0,6,SCMP_CMP_MASKED_EQ,4294967295]
socket errno 97 [0,7,SCMP_CMP_MASKED_EQ,4294967295]
socket errno 97 [0,8,SCMP_CMP_MASKED_EQ,4294967295]
socket errno 97 [0,9,SCMP_CMP_MASKED_EQ,4294967295]
swapoff errno 1
swapon errno 1
sysfs errno 1
syslog errno 1
umount2 errno 1
unshare errno 1
uselib errno 1
userfaultfd errno 1
ustat errno 1
vhangup errno 1
SECCOMP_END
# reine Namen fuer security.syscalls.deny (Incus prueft jeden Eintrag als Syscall-Namen)
DENY_NAMES="$(grep -E '^[a-z0-9_]+ errno 1$' <<<"$SECCOMP" | awk '{print $1}' | sort -u)"
RAW_SECCOMP="$(printf '2\ndenylist\n%s\n' "$SECCOMP")"
# Zielbild: die Standardregeln von Incus (reject_force_umount, Module, kexec, open_by_handle_at) bleiben erhalten
RAW_SECCOMP_FULL="$(printf '2\ndenylist\n%s\nreject_force_umount  # Incus-Standard\n' "$SECCOMP")"

cleanup() {
  local rc=$?
  trap - EXIT INT TERM
  step "Aufraeumen"
  for i in "${INSTANCES[@]}"; do incus delete -f "$i" >/dev/null 2>&1 && note "Instanz $i geloescht"; done
  for r in "${ADDED_REMOTES[@]}"; do incus remote remove "$r" >/dev/null 2>&1 && note "Remote $r entfernt"; done
  # OCI images this run pulled into the Incus image cache (not there at the start): remove them, otherwise a cached image
  # pulled by tag stays behind and later fails nexusd's digest check (M5, run 7) - and old reference images pile up.
  [ "${PRE_OK:-0}" = 1 ] && for f in $(incus image list -c F -f csv 2>/dev/null); do
    grep -qx "$f" <<<"$PRE_IMAGES" && continue
    incus image show "$f" 2>/dev/null | grep -q '^ *type: oci' || continue
    incus image delete "$f" >/dev/null 2>&1 && note "Image ${f:0:12} (aus diesem Lauf) geloescht"
  done
  local f2lines=""; [ -s "$F2_FILE" ] && f2lines="$(cat "$F2_FILE")"   # read before $WORK is removed
  rm -rf "$WORK"
  printf '\n================ ZUSAMMENFASSUNG (bitte zurueckmelden) ================\n'
  printf 'Incus: %s | Image: %s\n' "${R[version]:-?}" "${R[image]:-?}"
  printf 'Digest-Feld des Images (M5): %s\n' "${R[digestfield]:-?}"
  printf 'Instanz-Schluessel image.*/volatile.base_image: %s\n' "${R[instkeys]:-?}"
  printf 'M5 Pull per Tag: %s\n' "${R[m5tag]:-nicht gelaufen}"
  echo "F2 (Freigabebedingung, nur V7: i386-alg, alg359, vsock, vsock359 = 97):"
  if [ -n "$f2lines" ]; then printf '%s\n' "$f2lines"; else echo "nicht gelaufen (keine V7/V8-Variante)"; fi
  for v in "${LABELS[@]}"; do printf '\n--- %s ---\n%s\n' "$v" "${R[$v]:-nicht gelaufen}"; done
  printf '======================================================================\n'
  exit "$rc"
}
trap cleanup EXIT INT TERM
# Image cache at the start (full fingerprints); cleanup removes only OCI images added during this run
PRE_IMAGES="$(incus image list -c F -f csv 2>/dev/null)" && PRE_OK=1

step "Voraussetzungen"
[ "$CONFIRMED" = 1 ] || die "Bitte --throwaway-vm oder --on-this-host-with-vm-snapshot angeben."
[ "$(id -u)" = 0 ] || die "als root ausfuehren: sudo bash $0 --on-this-host-with-vm-snapshot"
for p in /var/lib/opennexus/real-data /etc/opennexus/production; do
  [ ! -e "$p" ] || die "$p existiert: Host mit Echtdaten. Hier laeuft diese Probe nie."
done
if [ "$ONHOST" = 1 ]; then
  H_NAME="$(hostname)"
  printf '\n!!! Lauf auf DIESEM Host (%s). Nur mit Snapshot der ganzen VM. Angelegt/geloescht werden nur probe-*-Instanzen.\n' "$H_NAME"
  [ -t 0 ] || die "--on-this-host-with-vm-snapshot braucht ein Terminal fuer die Bestaetigung."
  printf '    Zum Fortfahren den Hostnamen eingeben: '; read -r ANSWER
  [ "$ANSWER" = "$H_NAME" ] || die "Bestaetigung nicht erhalten, nichts veraendert."
else
  for p in /etc/opennexus /var/lib/opennexus; do [ ! -e "$p" ] || die "$p existiert: OpenNexus-Host (Ausnahme: --on-this-host-with-vm-snapshot)."; done
fi
command -v incus >/dev/null || die "incus fehlt"
incus admin waitready --timeout 60 || die "Incus-Daemon antwortet nicht"
R[version]="$(incus --version)"
POOL="$(incus storage list -f csv -c n | head -n1)"; [ -n "$POOL" ] || die "kein Speicherpool"

step "ELF-Programme erzeugen"
python3 "$ELF_PY" gen "$WORK/elf" || die "ELF-Erzeugung fehlgeschlagen"

# ---- Registry: Remote je Registry, Digest zur Laufzeit ueber die Registry-API
# ensure_remote <host>: legt (einmal) die OCI-Remote an; Name in RMT[host]
ensure_remote() {
  local host="$1" n
  [ -z "${RMT[$host]:-}" ] || return 0
  n="probe-$$-${host%%.*}"
  incus remote add "$n" "https://$host" --protocol=oci >/dev/null 2>&1 || return 1
  RMT[$host]="$n"; ADDED_REMOTES+=("$n")
}
# split_ref <host/repo[:tag]>: setzt RH (Registry), RR (Repo), RT (Tag, Standard latest)
split_ref() {
  local ref="$1" rest
  RH="${ref%%/*}"; rest="${ref#*/}"
  if [[ "$rest" == *:* ]]; then RT="${rest##*:}"; RR="${rest%:*}"; else RT=latest; RR="$rest"; fi
}
# resolve_digest <host> <repo> <tag>: Digest des Manifests (Index) ueber die Registry-API; leer, wenn nicht aufloesbar
resolve_digest() {
  local host="$1" repo="$2" tag="$3" api auth tok
  case "$host" in
    registry.gitlab.com) api=registry.gitlab.com; auth="https://gitlab.com/jwt/auth?service=container_registry&scope=repository:$repo:pull" ;;
    ghcr.io) api=ghcr.io; auth="https://ghcr.io/token?service=ghcr.io&scope=repository:$repo:pull" ;;
    docker.io) api=registry-1.docker.io; auth="https://auth.docker.io/token?service=registry.docker.io&scope=repository:$repo:pull" ;;
    quay.io) api=quay.io; auth="" ;;
    *) return 1 ;;
  esac
  tok=""
  [ -z "$auth" ] || tok="$(curl -fsS --max-time 20 "$auth" | sed -n 's/.*"token":"\([^"]*\)".*/\1/p')"
  curl -fsSI --max-time 20 ${tok:+-H "Authorization: Bearer $tok"} \
    -H 'Accept: application/vnd.oci.image.index.v1+json, application/vnd.docker.distribution.manifest.list.v2+json, application/vnd.docker.distribution.manifest.v2+json' \
    "https://$api/v2/$repo/manifests/$tag" | tr -d '\r' | sed -n 's/^[Dd]ocker-[Cc]ontent-[Dd]igest: //p'
}

step "Remote und Digest (postgres:$PG_TAG)"
ensure_remote "$REGISTRY_HOST" || die "Remote fuer $REGISTRY_HOST ging nicht"
[ -n "$DIGEST" ] || DIGEST="$(resolve_digest "$REGISTRY_HOST" "$REPO" "$PG_TAG")"
[[ "$DIGEST" =~ ^sha256:[0-9a-f]{64}$ ]] || die "Digest nicht aufloesbar ('$DIGEST'); mit --digest sha256:... angeben"
R[image]="$REGISTRY_HOST/$REPO@$DIGEST"; note "Digest: $DIGEST"
PG_REF="${RMT[$REGISTRY_HOST]}:$REPO@$DIGEST"

# Netz: default-Profil ohne NIC (OpenNexus-Host) -> nexusbr0 mit fester freier Adresse
NETARGS=(); NET=""; CIDR=""
if [ -z "$(incus profile device get default eth0 network 2>/dev/null || true)" ]; then
  NET="$(incus network list -f csv -c n | grep -x nexusbr0 || true)"; [ -n "$NET" ] || die "kein Netz nexusbr0"
  CIDR="$(incus network get "$NET" ipv4.address)"; NETARGS=(-n "$NET")
fi
free_ip() {
  local used last cand
  used="$(incus list --all-projects -c 4 -f csv 2>/dev/null; incus network list-leases "$NET" -f csv 2>/dev/null)"
  for last in $(seq 250 -1 200); do cand="${CIDR%.*}.$last"; grep -qw "$cand" <<<"$used" || { echo "$cand"; return; }; done
}

# elf_tests <instanz>: 32-/64-Bit-Syscall-Nachweis (BC-21, M2); gibt "<arch>-<art>=<exit-code> ..." aus
elf_tests() {
  local name="$1" f b line=""
  for f in "$WORK"/elf/*; do
    b="${f##*/}"; [ "$b" = x64-pause ] && continue
    incus file push "$f" "$name/tmp/$b" --mode 0755 >/dev/null 2>&1 || { line+="$b=push-fehlt "; continue; }
    incus exec "$name" -- "/tmp/$b" >/dev/null 2>&1; line+="$b=$? "
  done
  echo "$line"
}

# M1: Zeile je Prozess "<pid> <comm> <exe> CapInh=.. CapPrm=.. CapEff=.. CapBnd=.. CapAmb=.."
PROCS_SH='for d in /proc/[0-9]*; do p=${d#/proc/}; [ "$p" = "$$" ] && continue; [ -r "$d/status" ] || continue
  printf "%s %s %s %s\n" "$p" "$(cat "$d/comm" 2>/dev/null)" "$(readlink "$d/exe" 2>/dev/null || echo -)" \
    "$(grep -E "^Cap(Inh|Prm|Eff|Bnd|Amb):" "$d/status" 2>/dev/null | tr -d "\t" | tr "\n" " ")"; done'
# nnp_line <instanz>: NoNewPrivs von PID 1 und aller Prozesse (Lauf 8, V8 erwartet: alle 1; V7: alle 0)
nnp_line() {
  local name="$1" p1 all
  p1="$(incus exec "$name" -- /bin/sh -c 'sed -n "s/^NoNewPrivs:[[:space:]]*//p" /proc/1/status' 2>&1 | tr -d '\n')"
  all="$(incus exec "$name" -- /bin/sh -c 'for d in /proc/[0-9]*; do sed -n "s/^NoNewPrivs:[[:space:]]*//p" $d/status 2>/dev/null; done' 2>&1 | sort | uniq -c | tr -s ' ' | tr '\n' ';')"
  echo "NNP: PID 1 NoNewPrivs=${p1:-?}; Verteilung ueber alle Prozesse (Anzahl Wert): ${all:-?}"
}
# m1_verdict: liest die Zeilen auf stdin; Prm/Eff muessen in KEEP_MASK liegen, Inh und Amb null sein (ausser fuer PID 1: wird getrennt genannt)
m1_verdict() {
  local line pid bad="" n=0 prm eff inh amb bnd
  while IFS= read -r line; do
    [[ "$line" =~ CapInh:([0-9a-f]+).*CapPrm:([0-9a-f]+).*CapEff:([0-9a-f]+).*CapBnd:([0-9a-f]+).*CapAmb:([0-9a-f]+) ]] || continue
    inh="${BASH_REMATCH[1]}"; prm="${BASH_REMATCH[2]}"; eff="${BASH_REMATCH[3]}"; bnd="${BASH_REMATCH[4]}"; amb="${BASH_REMATCH[5]}"
    pid="${line%% *}"; n=$((n + 1))
    if (( (16#$prm & ~KEEP_MASK) != 0 || (16#$eff & ~KEEP_MASK) != 0 || 16#$inh != 0 || 16#$amb != 0 )); then bad+="[${line%% Cap*}] "; fi
  done
  if [ -z "$bad" ]; then echo "M1-Urteil: alle $n Prozesse mit CapPrm/CapEff in $KEEP_MASK und CapInh=CapAmb=0"
  else echo "M1-Urteil: $n Prozesse; AUSSERHALB $KEEP_MASK oder CapInh/CapAmb != 0 (BC-31 bestaetigt, wenn ein vom Image bestimmter Prozess dabei ist): $bad"; fi
}

# M7: Netlink-Schreibzugriff (RTM_NEWLINK, Dummy-Schnittstelle "pb0"); gibt "errno N" aus
read -r -d '' NL_PY <<'NL_END' || true
import socket, struct, os
s = socket.socket(16, 3, 0)
def rta(t, d):
    l = 4 + len(d)
    return struct.pack("HH", l, t) + d + b"\0" * ((4 - l % 4) % 4)
attrs = rta(3, b"pb0\0") + rta(18, rta(1, b"dummy\0"))
msg = struct.pack("BxHiII", 0, 0, 0, 0, 0) + attrs
s.send(struct.pack("IHHII", 16 + len(msg), 16, 0x605, 1, 0) + msg)
r = s.recv(4096)
t = struct.unpack_from("H", r, 4)[0]
e = struct.unpack_from("i", r, 16)[0] if t == 2 else 0
print("errno %d (%s)" % (-e, os.strerror(-e) if e else "Erfolg"))
NL_END

# m6 <instanz> <label> [incus-exec-Argumente...]: id, Groups, Seccomp, NoNewPrivs, Cap* der Exec-Shell, als benannte Felder mit Urteil
m6() {
  local name="$1" label="$2"; shift 2
  local raw id k v verdict="" f
  declare -A F=()
  raw="$(incus exec "$name" "$@" -- /bin/sh -c 'echo "ID	$(id)"; grep -E "^(Groups|CapInh|CapPrm|CapEff|CapBnd|CapAmb|NoNewPrivs|Seccomp):" /proc/self/status' 2>&1)"
  while IFS=$'\t' read -r k v; do k="${k%:}"; F[$k]="$v"; done <<<"$raw"
  id="${F[ID]:-?}"
  [ -n "${F[CapBnd]:-}" ] && (( 16#${F[CapBnd]} == KEEP_MASK )) || verdict+=" CapBnd!=$KEEP_MASK"
  [ "${F[Seccomp]:-}" = 2 ] || verdict+=" Seccomp!=2"
  [ -n "${F[NoNewPrivs]:-}" ] || verdict+=" NoNewPrivs-fehlt"
  [ -n "${F[Groups]+x}" ] || verdict+=" Groups-fehlt"
  echo "M6 $label: id=[$id] Groups=[${F[Groups]:-?}] Seccomp=${F[Seccomp]:-?} NoNewPrivs=${F[NoNewPrivs]:-?} CapInh=${F[CapInh]:-?} CapPrm=${F[CapPrm]:-?} CapEff=${F[CapEff]:-?} CapBnd=${F[CapBnd]:-?} CapAmb=${F[CapAmb]:-?} | Urteil: ${verdict:-ok (CapBnd = $KEEP_MASK, Seccomp 2)}"
}

# m9 <instanz>: negative Lesezugriffe auf PID 1 aus der Exec-Shell als root (Review Q2/Q5, Schritt 8) und die fd-Liste des
# ersten Image-Prozesses (kleinste PID, deren comm nicht "incusd" ist, nicht die eigene Shell); jede Zeile "ziel: verweigert|GELESEN"
M9_SH='for t in environ mem fd root cwd exe map_files; do
  case $t in
    environ) o=$(head -c 16 /proc/1/environ 2>&1 >/dev/null; head -c 16 /proc/1/environ 2>/dev/null | wc -c) ;;
    mem) o=$(head -c 1 /proc/1/mem 2>&1 >/dev/null; head -c 1 /proc/1/mem 2>/dev/null | wc -c) ;;
    fd) o=$(ls /proc/1/fd 2>&1 | head -n 3) ;;
    root) o=$(ls /proc/1/root/ 2>&1 | head -n 3) ;;
    cwd) o=$(ls /proc/1/cwd/ 2>&1 | head -n 3) ;;
    exe) o=$(readlink /proc/1/exe 2>&1) ;;
    map_files) o=$(ls /proc/1/map_files 2>&1 | head -n 3) ;;
  esac
  case "$o" in
    "" | 0) echo "$t: verweigert (leer)" ;;
    *"ermission denied"* | *"not permitted"* | *"No such"* | *"Cannot"* | *"cannot"*) echo "$t: verweigert ($(echo "$o" | head -n1 | cut -c1-80))" ;;
    *) echo "$t: GELESEN ($(echo "$o" | tr "\n" " " | cut -c1-80))" ;;
  esac
done
me=$$; first=""
for d in /proc/[0-9]*; do p=${d#/proc/}; [ "$p" = "$me" ] && continue; c=$(cat "$d/comm" 2>/dev/null); [ "$c" = incusd ] && continue; [ "$c" = ls ] && continue
  if [ -z "$first" ] || [ "$p" -lt "$first" ]; then first=$p; fi; done
echo "erster Image-Prozess: PID ${first:-?} ($(cat /proc/${first:-0}/comm 2>/dev/null))"
echo "fdliste: $(ls /proc/${first:-0}/fd 2>&1 | tr "\n" " ")"'
m9() {
  local name="$1" raw bad fds extra=""
  raw="$(incus exec "$name" -- /bin/sh -c "$M9_SH" 2>&1)"
  bad="$(grep -c ': GELESEN' <<<"$raw")"
  fds="$(sed -n "s/^fdliste: //p" <<<"$raw")"
  for f in $fds; do case "$f" in 0|1|2) ;; [0-9]*) extra+="$f " ;; esac; done
  echo "M9 Lesezugriffe auf PID 1 aus der Exec-Shell (root): $(grep -E '^(environ|mem|fd|root|cwd|exe|map_files):' <<<"$raw" | tr '\n' ';' | cut -c1-900)"
  echo "M9 erster Image-Prozess: $(grep -E '^erster Image-Prozess' <<<"$raw") | fd-Liste: ${fds:-leer} | Urteil: $( [ "$bad" = 0 ] && echo 'alle Zugriffe auf PID 1 verweigert' || echo "$bad Zugriff(e) auf PID 1 GELESEN (nur in V0 erwartbar)") ; $( [ -z "$extra" ] && echo 'fd nur 0/1/2 (oder leer)' || echo "ZUSATZ-fd: $extra")"
}

# f2 <label> <elf-Ausgabe>: Freigabebedingung F2 (nur V7*): i386-alg, i386-alg359, i386-vsock, i386-vsock359 muessen 97 sein
f2() {
  local label="$1" out="$2" k bad="" vals=""
  for k in i386-alg i386-alg359 i386-vsock i386-vsock359; do
    v="$(grep -oE "(^| )$k=[0-9a-z-]+" <<<"$out" | head -n1 | sed 's/.*=//')"
    vals+="$k=${v:-?} "; [ "$v" = 97 ] || bad+="$k "
  done
  # Runs inside $(...): the summary line goes to F2_FILE, an array append would be lost in the subshell
  case "$label" in V7*|V8*)
    if [ -z "$bad" ]; then echo "F2 $label: ERFUELLT ($vals)" >>"$F2_FILE"; else echo "F2 $label: NICHT ERFUELLT, nicht 97: $bad($vals) (Modulsperre nicht wirksam? Neustart nach host-setup.sh? Host mit --allow-vsock: vsock-Werte gehoeren in die Ausnahme R-38)" >>"$F2_FILE"; fi ;;
  esac
  echo "F2 $label: $vals| $( [ -z "$bad" ] && echo 'alle 97' || echo "nicht 97: $bad")"
}

# run_variant <label> <remote:repo@digest> <postgres|redis|other> <incus-init -c Argumente...>
run_variant() {
  local v="$1" ref="$2" kind="$3"; shift 3
  local name="probe-$$-${v,,}" out ip pid code log
  name="${name//[^a-z0-9-]/-}"; LABELS+=("$v")
  local envargs=(); [ "$kind" != postgres ] || envargs=(-c "environment.POSTGRES_PASSWORD=$PGPASS")
  step "$v: Instanz $name ($ref)"
  if ! incus init "$ref" "$name" -s "$POOL" "${NETARGS[@]}" -c security.idmap.isolated=true -c limits.memory=1GiB -c limits.cpu=2 "${envargs[@]}" "$@" >"$WORK/$v.init" 2>&1; then
    R[$v]="init fehlgeschlagen: $(tr '\n' ' ' <"$WORK/$v.init" | cut -c1-400)"; return
  fi
  INSTANCES+=("$name")
  if [ -n "$NET" ]; then ip="$(free_ip)"; incus config device override "$name" eth0 ipv4.address="$ip" >/dev/null 2>&1 || incus config device set "$name" eth0 ipv4.address="$ip" >/dev/null 2>&1; fi
  if ! incus start "$name" >"$WORK/$v.start" 2>&1; then
    out="start fehlgeschlagen: $(tr '\n' ' ' <"$WORK/$v.start" | cut -c1-400)"
    out+=$'\n'"log: $(incus info --show-log "$name" 2>&1 | tail -n 15 | tr '\n' ' ' | cut -c1-800)"
    R[$v]="$out"; incus delete -f "$name" >/dev/null 2>&1; return
  fi
  sleep 10
  out="PID 1 (/proc/1/status): $(incus exec "$name" -- /bin/sh -c 'grep -E "^(Uid|CapInh|CapPrm|CapEff|CapBnd|CapAmb|NoNewPrivs|Seccomp):" /proc/1/status' 2>&1 | tr '\t\n' '  ')"
  local procs
  procs="$(incus exec "$name" -- /bin/sh -c "$PROCS_SH" 2>&1)"
  out+=$'\n'"M1 Prozesse (pid comm exe Caps), exe von PID 1: $(incus exec "$name" -- /bin/sh -c 'readlink /proc/1/exe; tr "\0" " " </proc/1/cmdline' 2>&1 | tr '\n' ' ')"
  out+=$'\n'"$(head -n 60 <<<"$procs")"
  out+=$'\n'"$(m1_verdict <<<"$procs")"
  out+=$'\n'"$(m6 "$name" "exec-Shell root")"
  out+=$'\n'"$(m6 "$name" "exec-Shell uid/gid 1000" --user 1000 --group 1000)"
  out+=$'\n'"$(nnp_line "$name")"
  out+=$'\n'"$(m9 "$name")"
  out+=$'\n'"max_user_namespaces: $(incus exec "$name" -- cat /proc/sys/user/max_user_namespaces 2>&1)"
  out+=$'\n'"M4 Schreiben nach /proc/sys/user/max_user_namespaces (erwartet: scheitert): $(incus exec "$name" -- /bin/sh -c 'echo 1 >/proc/sys/user/max_user_namespaces 2>&1 && echo GEHT; echo "danach: $(cat /proc/sys/user/max_user_namespaces)"' 2>&1 | tr '\n' ' ')"
  out+=$'\n'"unshare -U true: $(incus exec "$name" -- /bin/sh -c 'unshare -U true 2>&1 && echo GEHT' 2>&1 | tail -n1)"
  out+=$'\n'"unshare -m true: $(incus exec "$name" -- /bin/sh -c 'unshare -m true 2>&1 && echo GEHT' 2>&1 | tail -n1)"
  out+=$'\n'"mount tmpfs: $(incus exec "$name" -- /bin/sh -c 'mkdir -p /tmp/m && mount -t tmpfs x /tmp/m 2>&1 && echo GEHT' 2>&1 | tail -n1)"
  out+=$'\n'"mknod: $(incus exec "$name" -- /bin/sh -c 'mknod /tmp/n c 1 3 2>&1 && echo GEHT' 2>&1 | tail -n1)"
  out+=$'\n'"chown (muss gehen): $(incus exec "$name" -- /bin/sh -c 'touch /tmp/c && chown 1:1 /tmp/c 2>&1 && echo GEHT' 2>&1 | tail -n1)"
  local nl
  nl="$(incus exec "$name" -- python3 -c "$NL_PY" 2>&1 | tail -n1)"; nl="python3: $nl"
  case "$nl" in *errno*) ;; *)
    nl="ip: $(incus exec "$name" -- /bin/sh -c 'ip link add pb0 type dummy 2>&1 && echo GEHT' 2>&1 | tail -n1)"
    case "$nl" in *"not found"*|*"nicht gefunden"*|*"executable file"*) nl="nft: $(incus exec "$name" -- /bin/sh -c 'nft add table inet pbt 2>&1 && echo GEHT' 2>&1 | tail -n1) (python3 und ip fehlen)" ;; esac ;;
  esac
  out+=$'\n'"M7 Netlink schreiben (erwartet EPERM/Operation not permitted): $nl"
  local elfout; elfout="$(elf_tests "$name")"
  out+=$'\n'"M2 Syscall-Nachweis (Exit-Code, siehe Kopf von oci_elf.py; x64 = Kontrolle; <art>359 = direkter socket-Aufruf, <art> = socketcall): $elfout"
  out+=$'\n'"$(f2 "$v" "$elfout")"
  log="$(incus info --show-log "$name" 2>&1)"
  out+=$'\n'"M2 LXC-Protokoll ($(wc -l <<<"$log") Zeilen): not supported on compat arch: $(grep -c 'not supported on compat arch' <<<"$log"); pseudo syscall: $(grep -ci 'pseudo syscall' <<<"$log"); undefined on host native arch: $(grep -ci 'undefined on host native arch' <<<"$log"); Failed to add rule: $(grep -ci 'Failed to add rule' <<<"$log"). (0 kann auch heissen: Loglevel zu hoch, Warnungen fehlen im Protokoll)"
  out+=$'\n'"M2 LXC-Protokoll, Beispiel: $(grep -m3 -iE 'compat arch|pseudo syscall|undefined on host' <<<"$log" | cut -c1-200 | tr '\n' ';')"
  if [ "$LXCDEBUG" = 1 ]; then
    out+=$'\n'"M2 --lxc-debug: Zeilen zu socket/socketcall im LXC-Protokoll (native UND compat erwartet fuer BC-33; fehlt compat, ist die i386-Luecke bestaetigt):"
    # Tally instead of raw lines (the raw lines buried the summary in run 7): arch 0 = native, 1073741827 = i386, 1073741886 = x32
    out+=$'\n'"$(grep -iE 'syscall\[[0-9-]+:socket(call)?\]' <<<"$log" | sed -nE -e 's/.*(Adding (native|compat) rule).*syscall\[[0-9-]+:([a-z]+)\].*arch\[([0-9]+)\].*/\1 \3 arch=\4/p' -e 's/.*syscall\[[0-9-]+:([a-z]+)\] is not supported on compat arch\[([0-9]+)\].*/skipped \1 arch=\2/p' | sort | uniq -c | tr '\n' ';' | tr -s ' ')"
    out+=$'\n'"M2 --lxc-debug: Syscalls, die auf i386 (arch 1073741827) uebersprungen werden (erwartet: nur socket): $(grep 'not supported on compat arch\[1073741827\]' <<<"$log" | sed -nE 's/.*syscall\[[0-9-]+:([a-z0-9_]+)\].*/\1/p' | sort -u | tr '\n' ' ')"
    out+=$'\n'"M2 --lxc-debug: Zahl 'Adding compat rule' gesamt: $(grep -c 'Adding compat rule' <<<"$log"); 'Adding native rule' gesamt: $(grep -c 'Adding native rule' <<<"$log"); 'not supported on compat arch' gesamt: $(grep -c 'not supported on compat arch' <<<"$log")"
  fi
  local conf prof
  conf="$(find /run/incus /var/log/incus /var/lib/incus/containers -maxdepth 3 -name lxc.conf -path "*$name*" 2>/dev/null | head -n1)"
  out+=$'\n'"M1 lxc.conf ($conf): $(grep -hE '^lxc\.(cap|seccomp|init|execute)' "$conf" 2>/dev/null | sort -u | tr '\n' ' ' | cut -c1-700)"
  prof="$(find /var/lib/incus/security/seccomp /run/incus -maxdepth 2 -name "*$name*" -type f 2>/dev/null | head -n1)"
  out+=$'\n'"Seccomp-Profil ($prof): $(wc -l <"$prof" 2>/dev/null) Zeilen; Abschnitte: $(grep -E '^\[' "$prof" 2>/dev/null | sort -u | tr '\n' ' '); Beispiele: $(grep -E '^(unshare|mount|io_uring_setup|clone|socket)' "$prof" 2>/dev/null | head -n 4 | tr '\n' ';')"
  if [ -n "$prof" ]; then
    out+=$'\n'"Seccomp-Profil gleich dem Wert von raw.seccomp (ohne Zeilenende-Unterschied): $( [ "$(cat "$prof" 2>/dev/null)" = "$(incus config get "$name" raw.seccomp 2>/dev/null)" ] && echo JA || echo NEIN)"
  fi
  if [ "$kind" = postgres ]; then
    # Bereitschaft: bis ~2 Minuten pg_isready (Exit 0 = nimmt Verbindungen an)
    local rc=1 pgout=""
    for _ in $(seq 1 24); do
      pgout="$(incus exec "$name" -- pg_isready -h 127.0.0.1 -p 5432 2>&1)"; rc=$?
      [ "$rc" = 0 ] && break; sleep 5
    done
    out+=$'\n'"postgres pg_isready 127.0.0.1:5432: Exit-Code $rc, Ausgabe: $(tr '\n' ' ' <<<"$pgout" | cut -c1-200)"
    # uid-Wechsel: nach gosu muessen alle postgres-Prozesse als uid 999 laufen (setuid/setgid unter der Reduktion)
    local pu
    pu="$(incus exec "$name" -- /bin/sh -c 'for p in /proc/[0-9]*; do c=$(cat $p/comm 2>/dev/null); case "$c" in postgres|postmaster) echo "$c $(sed -n "s/^Uid:[[:space:]]*\([0-9]*\).*/\1/p" $p/status)";; esac; done' 2>&1)"
    local n999 nall
    nall="$(grep -c . <<<"$pu")"; n999="$(grep -c ' 999$' <<<"$pu")"
    out+=$'\n'"postgres uid nach gosu: $n999 von $nall postgres-Prozessen laufen als uid 999 ($( [ "$nall" -gt 0 ] && [ "$n999" = "$nall" ] && echo 'OK: setuid/setgid ging' || echo 'ABWEICHUNG: setuid/setgid pruefen')); andere/Meldung: $(grep -v ' 999$' <<<"$pu" | sort | uniq -c | tr '\n' ';' | cut -c1-300)"
  elif [ "$kind" = redis ]; then
    local rc=1 rout=""
    for _ in $(seq 1 24); do
      rout="$(incus exec "$name" -- redis-cli ping 2>&1)"; rc=$?
      [ "$rc" = 0 ] && grep -q PONG <<<"$rout" && break; sleep 5
    done
    out+=$'\n'"redis redis-cli ping: Exit-Code $rc, Ausgabe: $(tr '\n' ' ' <<<"$rout" | cut -c1-120) ($(grep -q PONG <<<"$rout" && echo 'PONG erhalten' || echo 'KEIN PONG'))"
  fi
  [ "$(incus list "$name" -c s -f csv)" = RUNNING ] || out+=$'\n'"Log: $(incus info --show-log "$name" 2>&1 | tail -n 12 | tr '\n' ' ' | cut -c1-900)"
  out+=$'\n'"Zustand: $(incus list "$name" -c s -f csv) | Treffer 'error|denied|operation not permitted' im Log: $(grep -ciE 'error|denied|operation not permitted' <<<"$log")"
  out+=$'\n'"Treffer-Zeilen (damit erkennbar ist, ob harmlos): $(grep -iE 'error|denied|operation not permitted' <<<"$log" | cut -c1-240 | head -n 8 | tr '\n' '|')"
  # M5: Fingerabdruck und Eigenschaft id des Images, aus dem die Instanz entstand
  local FP idv
  FP="$(incus config get "$name" volatile.base_image 2>/dev/null)"
  if [ -n "$FP" ]; then
    idv="$(incus image show "$FP" 2>/dev/null | sed -n 's/^ *id: *//p' | head -n1)"
    out+=$'\n'"M5 Image: Fingerabdruck $FP | Eigenschaft id: ${idv:-?} | Fingerabdruck = Hex des Digests: $( [ "$FP" = "${ref##*@sha256:}" ] && echo JA || echo "NEIN (Digest ${ref##*@})")"
  fi
  if [ "$v" = V0 ]; then
    R[instkeys]="$(incus config show "$name" | grep -E '^\s*(image\.|volatile\.base_image)' | sed 's/^ *//' | tr '\n' ';' | cut -c1-600)"
    [ -z "$FP" ] || R[digestfield]="$(incus image show "$FP" 2>/dev/null | grep -iE 'digest|sha256|oci|properties|^ *id:|fingerprint' | sed 's/^ *//' | tr '\n' ';' | cut -c1-800)"
  fi
  R[$v]="$out"
  incus delete -f "$name" >/dev/null 2>&1
}

# M5 (b): Pull per TAG - steht der Tag in id (dann ist id das Echo der Anfrage, BC-32)? Vor den Digest-Laeufen, solange der Cache leer sein kann.
m5_tag() {
  local name="probe-$$-tag" FP idv
  step "M5: Pull per Tag ($PG_TAGREF)"
  if ! incus init "$PG_TAGREF" "$name" -s "$POOL" "${NETARGS[@]}" -c limits.memory=1GiB >"$WORK/tag.init" 2>&1; then
    R[m5tag]="init per Tag fehlgeschlagen: $(tr '\n' ' ' <"$WORK/tag.init" | cut -c1-300)"; return
  fi
  INSTANCES+=("$name")
  FP="$(incus config get "$name" volatile.base_image 2>/dev/null)"
  idv="$(incus image show "$FP" 2>/dev/null | sed -n 's/^ *id: *//p' | head -n1)"
  R[m5tag]="Referenz $PG_TAGREF -> Fingerabdruck $FP, id = '${idv:-?}' ($(grep -q '@sha256:' <<<"${idv:-}" && echo 'enthaelt einen Digest: id ist berechnet' || echo 'ohne Digest: id ist das Echo der Anfrage, BC-32 bestaetigt')). Eigenschaften: $(incus image show "$FP" 2>/dev/null | sed -n '/^properties:/,/^[a-z]/p' | grep -v '^[a-z_]*:$' | sed 's/^ *//' | tr '\n' ';' | cut -c1-500)"
  incus delete -f "$name" >/dev/null 2>&1
}
PG_TAGREF="${RMT[$REGISTRY_HOST]}:$REPO:$PG_TAG"
m5_tag

RAW_V7="$RAW_KEEP"
[ "$LXCDEBUG" = 1 ] && RAW_V7+=$'\n'"lxc.log.level = debug"
RAWARGS_V7=(-c raw.lxc="$RAW_V7" -c raw.seccomp="$RAW_SECCOMP_FULL" -c linux.sysctl.user.max_user_namespaces=$MAXUSERNS)
# V8 = V7 + lxc.no_new_privs = 1 (eine weitere Zeile in raw.lxc; nexusd setzt raw.lxc schon fuer cap.keep, ocicfg.go)
RAW_V8="$RAW_V7"$'\n'"lxc.no_new_privs = 1"
RAWARGS_V8=(-c raw.lxc="$RAW_V8" -c raw.seccomp="$RAW_SECCOMP_FULL" -c linux.sysctl.user.max_user_namespaces=$MAXUSERNS)

for v in $VARIANTS; do
  case "$v" in
    V0) run_variant V0 "$PG_REF" postgres ;;
    V1) run_variant V1 "$PG_REF" postgres -c raw.lxc="$RAW_DROP" ;;
    V2) run_variant V2 "$PG_REF" postgres -c raw.lxc="$RAW_KEEP" ;;
    V3) run_variant V3 "$PG_REF" postgres -c security.syscalls.deny_default=true -c security.syscalls.deny_compat=true -c security.syscalls.deny="$DENY_NAMES" ;;
    V4) run_variant V4 "$PG_REF" postgres -c linux.sysctl.user.max_user_namespaces=$MAXUSERNS ;;
    V5) run_variant V5 "$PG_REF" postgres -c raw.seccomp="$RAW_SECCOMP" ;;
    V6) run_variant V6 "$PG_REF" postgres -c raw.lxc="$RAW_KEEP" -c security.syscalls.deny_default=true -c security.syscalls.deny_compat=true -c security.syscalls.deny="$DENY_NAMES" -c linux.sysctl.user.max_user_namespaces=$MAXUSERNS ;;
    V7) run_variant V7 "$PG_REF" postgres "${RAWARGS_V7[@]}" ;;
    V8) run_variant V8 "$PG_REF" postgres "${RAWARGS_V8[@]}" ;;
    *) note "unbekannte Variante: $v" ;;
  esac
done

# Weitere Images (M1/BC-31), immer als V7: ein Image mit Einstieg /init (s6-overlay) und ein statischer Einstieg ohne execve
# extra_image <V7|V8> <name> <host/repo[:tag]> <postgres|redis|other> <init-Argumente...>   (Label = <V7|V8>-<name>)
extra_image() {
  local var="$1" label="$1-$2" ref="$3" kind="$4"; shift 4
  local rd rawargs=("${RAWARGS_V7[@]}")
  [ "$var" != V8 ] || rawargs=("${RAWARGS_V8[@]}")
  split_ref "$ref"
  case " docker.io ghcr.io registry.gitlab.com quay.io " in *" $RH "*) ;; *) note "$label: Registry $RH nicht erlaubt, uebersprungen"; R[$label]="Registry $RH nicht in der Allowlist"; LABELS+=("$label"); return ;; esac
  ensure_remote "$RH" || { R[$label]="Remote fuer $RH ging nicht"; LABELS+=("$label"); return; }
  rd="$(resolve_digest "$RH" "$RR" "$RT")"
  [[ "$rd" =~ ^sha256:[0-9a-f]{64}$ ]] || { R[$label]="Digest von $ref nicht aufloesbar ('$rd')"; LABELS+=("$label"); return; }
  note "$label: $RH/$RR@$rd"
  run_variant "$label" "${RMT[$RH]}:$RR@$rd" "$kind" "${rawargs[@]}" "$@"
  R[$label]="Image $RH/$RR@$rd"$'\n'"${R[$label]}"
}
XVARS="$EXTRAVAR"; [ "$EXTRAVAR" != both ] || XVARS="V7 V8"
for i in $IMAGES; do
 for xv in $XVARS; do
  case "$i" in
    s6) extra_image "$xv" s6 "$S6_IMAGE" other ;;
    static)
      # PID 1 ist busybox sleep selbst (kein Init von LXC dazwischen, nie ein execve danach). Incus 7.0.2 kennt oci.cmd nicht
      # ("Unknown configuration key"), daher nur der Einzelstring oci.entrypoint (Messung 2026-12-06).
      extra_image "$xv" static "$STATIC_IMAGE" other -c oci.entrypoint="/bin/sleep 3600" ;;
    redis) extra_image "$xv" redis "$REDIS_IMAGE" redis ;;
  esac
 done
done
