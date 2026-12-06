#!/usr/bin/env bash
# OpenNexus OS - Probe: greift die feste Reduktion von nexusd (ADR-0028 1.2) in einer Incus-OCI-Instanz?
#
# Anlass: Der OCI-Spike (2026-12-06, Incus 7.0.2 LTS) zeigte nach "raw.lxc = lxc.cap.drop ..." unveraendert alle
# Capabilities (CapEff 000001ffffffffff). Diese Probe startet Crafty nacheinander in drei Varianten und misst jeweils
# /proc/1/status, die erzeugte LXC-Konfiguration, Seccomp-Wirkung (unshare, mount), user.max_user_namespaces und Port 8443:
#   V0  ohne Reduktion (Vergleich)
#   V1  nur raw.lxc lxc.cap.drop (Sperrliste von nexusd)
#   V2  nur raw.lxc lxc.cap.keep (Allowlist ociKeptCaps)
#   V3  nur security.syscalls.deny (reine Syscall-Namen; Incus lehnt "[all]" und Argumentregeln ab) + deny_default + deny_compat
#   V4  nur linux.sysctl.user.max_user_namespaces=0
#   V5  nur raw.seccomp (vollstaendiges nexusd-Profil mit [all], clone-Flags und socket-Familien)
#   V6  Kombination cap.keep + V3 + V4 (laeuft Crafty damit?)
#   V7  Zielbild nexusd: cap.keep + raw.seccomp (Incus-Standardregeln + nexusd-Regeln, Aktion errno) + max_user_namespaces=0
# Dritter Lauf: V3/V6 stoppen (Incus' deny-Aktion beendet den Init beim Probieren), V5 laeuft. Standard jetzt: V0 und V7;
# andere Varianten mit --variants "V1 V3 ..." waehlen.
# Zweiter Lauf: der erste zeigte "Invalid syscall name [all]" fuer security.syscalls.deny.
# Vierter Lauf (BC-21): je Variante 32-Bit-Nachweis: statische ELF-Programme (scripts/spike/oci_elf.py, ohne Compiler) rufen per
# `int 0x80` (i386) bzw. `syscall` (x86_64, Kontrolle) unshare(CLONE_NEWUSER), mount, io_uring_setup und socket(AF_ALG) auf; Exit-Code
# 0 = Aufruf ging durch, N = errno N (1 EPERM = gesperrt, 14/2 = Kernel erreicht, 38 ENOSYS, 97 EAFNOSUPPORT; 126/127 = nicht startbar).
# Kontrollen: getpid (muss 0 sein), enosys (muss 38 sein). Ohne root/Incus pruefen: bash oci-reduction-probe.sh --selftest-elf
# Ausserdem: welches Feld des Incus-Images den OCI-Digest traegt (fuer die Digest-Nachpruefung in nexusd, BC-09).
#
# WEGWERF-VM oder Test-Host mit VM-Snapshot. Angelegt und geloescht werden nur probe-*-Instanzen und eine Remote; je Variante
# laeuft nur eine Instanz (1 GiB). Hosts mit Echtdaten-Marke werden immer verweigert.
#
#   sudo bash scripts/spike/oci-reduction-probe.sh --throwaway-vm | --on-this-host-with-vm-snapshot  [--digest sha256:...]
#
# Werte V1/V2 kopiert aus components/nexusd/internal/backend/incus/ocicfg.go (Stand dieses Commits); bei Aenderungen dort neu erzeugen.
set -uo pipefail

CONFIRMED=0; ONHOST=0; DIGEST=""; VARIANTS="V0 V7"
while [ $# -gt 0 ]; do
  case "$1" in
    --throwaway-vm) CONFIRMED=1 ;;
    --on-this-host-with-vm-snapshot) CONFIRMED=1; ONHOST=1 ;;
    --variants) VARIANTS="${2:?--variants braucht eine Liste}"; shift ;;
    --selftest-elf) exec python3 "$(dirname "${BASH_SOURCE[0]}")/oci_elf.py" selftest ;;
    --digest) DIGEST="${2:?--digest braucht einen Wert}"; shift ;;
    -h|--help) sed -n '2,24p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
    *) echo "Unbekannte Option: $1" >&2; exit 2 ;;
  esac
  shift
done

REGISTRY_HOST=registry.gitlab.com
REPO=crafty-controller/crafty-4
REMOTE="probe-gl-$$"
ELF_PY="$(dirname "${BASH_SOURCE[0]}")/oci_elf.py"
WORK="$(mktemp -d /var/tmp/oci-probe.XXXXXX)"
INSTANCES=(); ADDED_REMOTE=0
die() { printf 'FEHLER: %s\n' "$*" >&2; exit 1; }
step() { printf '\n==> %s\n' "$*"; }
note() { printf '    %s\n' "$*"; }
declare -A R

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
setns errno 1
settimeofday errno 1
socket errno 97 [0,12,SCMP_CMP_EQ]
socket errno 97 [0,15,SCMP_CMP_EQ]
socket errno 97 [0,21,SCMP_CMP_EQ]
socket errno 97 [0,26,SCMP_CMP_EQ]
socket errno 97 [0,29,SCMP_CMP_EQ]
socket errno 97 [0,3,SCMP_CMP_EQ]
socket errno 97 [0,30,SCMP_CMP_EQ]
socket errno 97 [0,31,SCMP_CMP_EQ]
socket errno 97 [0,32,SCMP_CMP_EQ]
socket errno 97 [0,33,SCMP_CMP_EQ]
socket errno 97 [0,34,SCMP_CMP_EQ]
socket errno 97 [0,35,SCMP_CMP_EQ]
socket errno 97 [0,36,SCMP_CMP_EQ]
socket errno 97 [0,37,SCMP_CMP_EQ]
socket errno 97 [0,38,SCMP_CMP_EQ]
socket errno 97 [0,39,SCMP_CMP_EQ]
socket errno 97 [0,4,SCMP_CMP_EQ]
socket errno 97 [0,40,SCMP_CMP_EQ]
socket errno 97 [0,41,SCMP_CMP_EQ]
socket errno 97 [0,42,SCMP_CMP_EQ]
socket errno 97 [0,43,SCMP_CMP_EQ]
socket errno 97 [0,44,SCMP_CMP_EQ]
socket errno 97 [0,5,SCMP_CMP_EQ]
socket errno 97 [0,9,SCMP_CMP_EQ]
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
  [ "$ADDED_REMOTE" = 1 ] && incus remote remove "$REMOTE" >/dev/null 2>&1 && note "Remote $REMOTE entfernt"
  rm -rf "$WORK"
  printf '\n================ ZUSAMMENFASSUNG (bitte zurueckmelden) ================\n'
  printf 'Incus: %s | Image: %s\n' "${R[version]:-?}" "${R[image]:-?}"
  printf 'Digest-Feld des Images: %s\n' "${R[digestfield]:-?}"
  printf 'Instanz-Schluessel image.*/volatile.base_image: %s\n' "${R[instkeys]:-?}"
  for v in $VARIANTS; do printf '\n--- %s ---\n%s\n' "$v" "${R[$v]:-nicht gelaufen}"; done
  printf '======================================================================\n'
  exit "$rc"
}
trap cleanup EXIT INT TERM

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

step "Remote und Digest"
incus remote add "$REMOTE" "https://$REGISTRY_HOST" --protocol=oci >/dev/null && ADDED_REMOTE=1 || die "Remote fuer $REGISTRY_HOST ging nicht"
if [ -z "$DIGEST" ]; then
  TOKEN="$(curl -fsS --max-time 20 "https://gitlab.com/jwt/auth?service=container_registry&scope=repository:$REPO:pull" | sed -n 's/.*"token":"\([^"]*\)".*/\1/p')"
  DIGEST="$(curl -fsSI --max-time 20 -H "Authorization: Bearer $TOKEN" -H 'Accept: application/vnd.oci.image.index.v1+json, application/vnd.docker.distribution.manifest.list.v2+json, application/vnd.docker.distribution.manifest.v2+json' "https://$REGISTRY_HOST/v2/$REPO/manifests/latest" | tr -d '\r' | sed -n 's/^[Dd]ocker-[Cc]ontent-[Dd]igest: //p')"
fi
[[ "$DIGEST" =~ ^sha256:[0-9a-f]{64}$ ]] || die "Digest nicht aufloesbar ('$DIGEST'); mit --digest sha256:... angeben"
R[image]="$REGISTRY_HOST/$REPO@$DIGEST"; note "Digest: $DIGEST"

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

# elf_tests <instanz>: 32-/64-Bit-Syscall-Nachweis (BC-21); gibt "<arch>-<art>=<exit-code> ..." aus
elf_tests() {
  local name="$1" f b line=""
  for f in "$WORK"/elf/*; do
    b="${f##*/}"; [ "$b" = x64-pause ] && continue
    incus file push "$f" "$name/tmp/$b" --mode 0755 >/dev/null 2>&1 || { line+="$b=push-fehlt "; continue; }
    incus exec "$name" -- "/tmp/$b" >/dev/null 2>&1; line+="$b=$? "
  done
  echo "$line"
}

# run_variant <V> <incus-init -c Argumente...>
run_variant() {
  local v="$1"; shift
  local name="probe-$$-${v,,}" out ip pid code
  step "$v: Instanz $name"
  if ! incus init "$REMOTE:$REPO@$DIGEST" "$name" -s "$POOL" "${NETARGS[@]}" -c security.idmap.isolated=true -c limits.memory=1GiB -c limits.cpu=2 "$@" >"$WORK/$v.init" 2>&1; then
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
  out="$(incus exec "$name" -- /bin/sh -c 'grep -E "^(Uid|CapEff|CapBnd|CapPrm|NoNewPrivs|Seccomp):" /proc/1/status' 2>&1 | tr '\t' ' ')"
  out+=$'\n'"exec-Shell: $(incus exec "$name" -- /bin/sh -c 'grep -E "^(CapEff|CapBnd):" /proc/self/status' 2>&1 | tr '\t\n' '  ')"
  out+=$'\n'"Capabilities aller Prozesse (Anzahl CapEff Name): $(incus exec "$name" -- /bin/sh -c 'for d in /proc/[0-9]*; do [ "${d#/proc/}" = "$$" ] && continue; printf "%s %s\n" "$(sed -n "s/^CapEff:\t//p" $d/status 2>/dev/null)" "$(cat $d/comm 2>/dev/null)"; done | sort | uniq -c' 2>&1 | tr '\n' ';' | cut -c1-600)"
  out+=$'\n'"max_user_namespaces: $(incus exec "$name" -- cat /proc/sys/user/max_user_namespaces 2>&1)"
  out+=$'\n'"unshare -U true: $(incus exec "$name" -- /bin/sh -c 'unshare -U true 2>&1 && echo GEHT' 2>&1 | tail -n1)"
  out+=$'\n'"unshare -m true: $(incus exec "$name" -- /bin/sh -c 'unshare -m true 2>&1 && echo GEHT' 2>&1 | tail -n1)"
  out+=$'\n'"mount tmpfs: $(incus exec "$name" -- /bin/sh -c 'mkdir -p /tmp/m && mount -t tmpfs x /tmp/m 2>&1 && echo GEHT' 2>&1 | tail -n1)"
  out+=$'\n'"mknod: $(incus exec "$name" -- /bin/sh -c 'mknod /tmp/n c 1 3 2>&1 && echo GEHT' 2>&1 | tail -n1)"
  out+=$'\n'"chown (muss gehen): $(incus exec "$name" -- /bin/sh -c 'touch /tmp/c && chown 1:1 /tmp/c 2>&1 && echo GEHT' 2>&1 | tail -n1)"
  out+=$'\n'"Syscall-Nachweis (Exit-Code, siehe Kopf; x64 = Kontrolle): $(elf_tests "$name")"
  local conf prof
  conf="$(find /run/incus /var/log/incus /var/lib/incus/containers -maxdepth 3 -name lxc.conf -path "*$name*" 2>/dev/null | head -n1)"
  out+=$'\n'"lxc.conf ($conf): $(grep -hE '^lxc\.(cap|seccomp)' "$conf" 2>/dev/null | sort -u | tr '\n' ' ' | cut -c1-600)"
  prof="$(find /var/lib/incus/security/seccomp /run/incus -maxdepth 2 -name "*$name*" -type f 2>/dev/null | head -n1)"
  out+=$'\n'"Seccomp-Profil ($prof): $(wc -l <"$prof" 2>/dev/null) Zeilen; Abschnitte: $(grep -E '^\[' "$prof" 2>/dev/null | sort -u | tr '\n' ' '); Beispiele: $(grep -E '^(unshare|mount|io_uring_setup|clone|socket)' "$prof" 2>/dev/null | head -n 4 | tr '\n' ';')"
  [ -n "$ip" ] || ip="$(incus list "$name" -c 4 -f csv | sed -n 's/^\([0-9.]*\) .*/\1/p' | head -n1)"
  code=000
  for _ in $(seq 1 24); do
    code="$(curl -k -s -o /dev/null -w '%{http_code}' --max-time 5 "https://$ip:8443/" 2>/dev/null)"; [ -n "$code" ] || code=000
    [ "$code" != 000 ] && break; sleep 5
  done
  out+=$'\n'"Crafty Port 8443 ($ip): HTTP $code"
  [ "$(incus list "$name" -c s -f csv)" = RUNNING ] || out+=$'\n'"Log: $(incus info --show-log "$name" 2>&1 | tail -n 12 | tr '\n' ' ' | cut -c1-900)"
  out+=$'\n'"Zustand: $(incus list "$name" -c s -f csv) | Neustarts/Fehler im Log: $(incus info --show-log "$name" 2>&1 | grep -ciE 'error|denied|operation not permitted')"
  if [ "$v" = V0 ]; then
    R[instkeys]="$(incus config show "$name" | grep -E '^\s*(image\.|volatile\.base_image)' | sed 's/^ *//' | tr '\n' ';' | cut -c1-600)"
    FP="$(incus config get "$name" volatile.base_image 2>/dev/null)"
    [ -z "$FP" ] || R[digestfield]="$(incus image show "$FP" 2>/dev/null | grep -iE 'digest|sha256|oci|properties' | sed 's/^ *//' | tr '\n' ';' | cut -c1-800)"
  fi
  R[$v]="$out"
  incus delete -f "$name" >/dev/null 2>&1
}

for v in $VARIANTS; do
  case "$v" in
    V0) run_variant V0 ;;
    V1) run_variant V1 -c raw.lxc="$RAW_DROP" ;;
    V2) run_variant V2 -c raw.lxc="$RAW_KEEP" ;;
    V3) run_variant V3 -c security.syscalls.deny_default=true -c security.syscalls.deny_compat=true -c security.syscalls.deny="$DENY_NAMES" ;;
    V4) run_variant V4 -c linux.sysctl.user.max_user_namespaces=$MAXUSERNS ;;
    V5) run_variant V5 -c raw.seccomp="$RAW_SECCOMP" ;;
    V6) run_variant V6 -c raw.lxc="$RAW_KEEP" -c security.syscalls.deny_default=true -c security.syscalls.deny_compat=true -c security.syscalls.deny="$DENY_NAMES" -c linux.sysctl.user.max_user_namespaces=$MAXUSERNS ;;
    V7) run_variant V7 -c raw.lxc="$RAW_KEEP" -c raw.seccomp="$RAW_SECCOMP_FULL" -c linux.sysctl.user.max_user_namespaces=$MAXUSERNS ;;
    *) note "unbekannte Variante: $v" ;;
  esac
done
