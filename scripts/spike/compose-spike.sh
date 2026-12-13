#!/usr/bin/env bash
# OpenNexus OS - Spike: Phase 0 von ADR-0030 (eigene Compose-Stacks aus Git) in EINEM Lauf
#
# Misst auf dem Test-Host mit Incus 7.0.2 alle offenen Phase-0-Fragen und druckt am Ende EINEN Block
# "ZUSAMMENFASSUNG (bitte zurueckmelden)". Abschnitte:
#   N  Spike-Netz mit NAT (nur fuer den Lauf): kommen Wegwerf-Instanzen ins Internet (apt, Registries, github.com)?
#   A  Builder ohne Nesting in einem unprivilegierten System-Container (images:debian/13, isolierte Idmap), je zweimal:
#        R0 = Incus-Standard ohne Nesting, V7 = Reduktion wie ADR-0028 (lxc.cap.keep, raw.seccomp aus raw_seccomp.golden,
#        user.max_user_namespaces=0). Kandidaten: buildah --isolation chroot (Debian-Paket), BuildKit buildkitd
#        --oci-worker-no-process-sandbox (gepinntes Upstream-Release, SHA-256 geprueft) und der gepflegte Kaniko-Fork
#        (osscontainertools/kaniko, als OCI-Instanz). Kleines Dockerfile (FROM busybox, RUN, COPY); je Lauf Ergebnis,
#        Fehlerzeile und was im Container erlaubt war (unshare -m, mount tmpfs, CapEff).
#   B  Lokale Image-Ablage fuer Incus: (1) `incus image import` eines OCI-Archivs, (2) schreibgeschuetzte OCI-Registry nur auf
#        127.0.0.1 (oci_hostile.py serve) per http, sonst https selbstsigniert; `incus init` per Digest und Start
#   C  Netz je Stack: Bridge ohne NAT, kein IPv6, raw.dnsmasq mit host-record je Dienst und no-resolv; zwei OCI-Instanzen
#        (busybox) mit fester Adresse: loesen "db"/"redis" auf? fremder Name / example.com / <instanz>.incus? TCP zwischen
#        beiden (nc)? Rueckfall /etc/hosts per Datei-API: bleibt der Inhalt nach dem Start, ist es ein Symlink?
#   D  oci.entrypoint: wie zerlegt Incus den Wert (Leerzeichen, Anfuehrungszeichen, JSON-Liste)? gemessen mit printf [%s]
#   E  Ausgang github.com:22 aus der Build-Instanz mit GEPINNTEM Host-Key (known_hosts aus der veroeffentlichten Ed25519-Zeile,
#        kein ssh-keyscan, kein accept-new): Host-Key-Pruefung, angebotene/ausgehandelte Kex (sntrup761, mlkem768, curve25519),
#        falscher Pin -> "Host key verification failed", git ls-remote auf ein OEFFENTLICHES Repository ohne Zugangsdaten
#        (erwartet: "Permission denied (publickey)" = Host-Key ok, Schluessel fehlt), Adressen von github.com (parseAllow?)
#   F  restic-Pfad: Custom-Volume an einer OCI-Instanz, Datei schreiben, Volume-Snapshot, Pfad auf dem Host suchen (keine Sicherung)
#
# Lauf 3 (2026-12-13): Lauf 2 auf dem gehaerteten Host: B und C gingen (Loopback-Registry mit eigenem Zertifikat; db/redis per
# host-record, example.com REFUSED = gewollte Isolation), N/A/E blieben leer, D und F ohne Messwert. Korrekturen:
#   - N: nach dem Start wird bis zu 90 s auf eine IPv4-Adresse an eth0 und einen nameserver gewartet (vorher lief der Test vor dem
#     DHCP-Lease); bei Fehlschlag steht eine Diagnose in R[N] (Adresse, Route, resolv.conf, getent-Code, Ping/TCP, DNS-Frage an
#     das Gateway; Host: Netz-Konfiguration, Masquerade-Regel, ip_forward).
#   - D: Ursache der YAML-Ablehnung war NICHT der Wert: `incus init` liest YAML von stdin, wenn stdin keine Tastatur ist, und
#     hat das Here-Doc der Schleife als Instanz-Konfiguration gelesen. Jetzt </dev/null bei allen incus-Aufrufen der Schleife;
#     der Wert geht wie in nexusd gedacht als Einzelstring per -c oci.entrypoint=<Wert>. Die Zusammenfassung nennt die Methode.
#   - F: der btrfs-Pool liegt auf einer Loop-Datei an einem anderen Einhaengepunkt (host-setup.sh: source=$STATE_DIR/pool/incus);
#     gesucht wird unter config.source (incus storage show) und per findmnt, Muster <source>/custom/<projekt>_<volume>.
# Lauf 2 (2026-12-13): Lauf 1 auf dem gehaerteten Host mass fast nichts. Ursachen und Korrekturen:
#   - Host-Firewall (inet opennexus_host, input policy drop) liess nur die Zellenbruecke an DHCP/DNS des Hosts: die Spike-Bruecken
#     csn<pid>/csb<pid> bekommen jetzt je Bruecke temporaere input-Regeln (udp 53,67; tcp 53), deren nft-Handles gemerkt und beim
#     Aufraeumen (auch Ctrl-C/Fehler) einzeln geloescht werden; die Tabelle wird nie geleert oder ersetzt. Forward-Ketten mit
#     policy drop in fremden Tabellen (nicht inet incus) bekommen ebenso temporaer iifname/oifname-accept fuer die Spike-Bruecke.
#   - Selbstsignierte Loopback-Registry: Zertifikat nur unter /etc/containers/certs.d/127.0.0.1:<port>/ und /etc/docker/certs.d/...
#     (nur wenn das Verzeichnis fehlt; beim Aufraeumen entfernt; kein System-Truststore, kein Incus-Neustart), wie oci-hostile-images.sh.
#   - Remotes werden im Eltern-Shell angelegt (nicht in $(...)), Fehlertext von `incus remote add` wird berichtet; Reste cs-<zahl>-*
#     frueherer Laeufe werden gemeldet und entfernt. Pool-Treiber per Spalte D (d = Beschreibung). Fehlerzeilen nennen die erste Fehlermeldung.
#
# WEGWERF-VM oder Test-Host mit VM-Snapshot. Angelegt und am Ende (auch bei Fehlern, trap) geloescht werden nur cs-<pid>-*
# Instanzen, ein Custom-Volume, zwei Netze (csn<pid>, csb<pid>), Remotes cs-<pid>-*, importierte Images, /var/tmp/compose-spike.*,
# temporaere nft-Regeln (nur per Handle) und certs.d-Verzeichnisse der Test-Registry.
# Hosts mit Echtdaten-Marke werden immer verweigert. Es werden KEINE Zugangsdaten benutzt.
#
#   bash scripts/spike/compose-spike.sh --selftest                     # ohne root und ohne Incus
#   sudo bash scripts/spike/compose-spike.sh --throwaway-vm | --on-this-host-with-vm-snapshot
#        [--only "N A B C D E F"] [--base-image images:debian/13] [--public-repo octocat/Hello-World]
set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PY="$HERE/compose_spike.py"
REG_PY="$HERE/oci_hostile.py"
ELF_PY="$HERE/oci_elf.py"
GOLDEN="$HERE/../../components/nexusd/internal/backend/incus/testdata/raw_seccomp.golden"
CONFIRMED=0; ONHOST=0; SELFTEST=0; ONLY="N A B C D E F"; BASE_IMAGE="images:debian/13"; PUBLIC_REPO="octocat/Hello-World"
while [ $# -gt 0 ]; do
  case "$1" in
    --throwaway-vm) CONFIRMED=1 ;;
    --on-this-host-with-vm-snapshot) CONFIRMED=1; ONHOST=1 ;;
    --only) ONLY="${2:?--only braucht eine Liste}"; shift ;;
    --base-image) BASE_IMAGE="${2:?--base-image braucht einen Namen}"; shift ;;
    --public-repo) PUBLIC_REPO="${2:?--public-repo braucht owner/repo}"; shift ;;
    --selftest) SELFTEST=1 ;;
    -h|--help) sed -n '2,46p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
    *) echo "Unbekannte Option: $1" >&2; exit 2 ;;
  esac
  shift
done
[[ "$PUBLIC_REPO" =~ ^[A-Za-z0-9-]+/[A-Za-z0-9._-]+$ ]] || { echo "--public-repo: owner/repo erwartet" >&2; exit 2; }

# ---- feste Werte (gepinnt) -------------------------------------------------------------------------------------------------
# GitHub, veroeffentlichte Ed25519-Zeile (docs.github.com "GitHub's SSH key fingerprints"); Fingerabdruck wird vor Gebrauch geprueft
GH_PIN='github.com ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl'
GH_FP='SHA256:+DiY3wvvV6TuJJhbpZisF/zLDA0zPMSvHdkr4UvCOqU'
KEX_LIST='sntrup761x25519-sha512@openssh.com mlkem768x25519-sha256 curve25519-sha256'
# BuildKit: Release und SHA-256 laut GitHub-Release-API (Feld digest des Assets), Stand 2026-12-09
BK_VERSION=v0.35.1
BK_URL="https://github.com/moby/buildkit/releases/download/$BK_VERSION/buildkit-$BK_VERSION.linux-amd64.tar.gz"
BK_SHA256=b248c2b91698aafef11818fe8b681dc5e341581f7d5676709ff45ca1f29b0408
# Kaniko-Fork (das Original ist archiviert); Digest wird zur Laufzeit aufgeloest und in der Zusammenfassung genannt
KANIKO_REF="ghcr.io/osscontainertools/kaniko:v1.29.3"
BUSYBOX_REF="docker.io/library/busybox:1.36"
# Reduktion V7 (wie oci-reduction-probe.sh / ocicfg.go); raw.seccomp kommt aus dem Golden-File von nexusd
RAW_KEEP='lxc.cap.keep = audit_write chown dac_override fowner fsetid kill net_bind_service setfcap setgid setpcap setuid sys_chroot'

die() { printf 'FEHLER: %s\n' "$*" >&2; exit 1; }
step() { printf '\n==> %s\n' "$*"; }
note() { printf '    %s\n' "$*"; }
want() { [[ " $ONLY " == *" $1 "* ]]; }
# last <datei>: letzte aussagekraeftige Zeile, gekuerzt (fuer die Zusammenfassung)
last() { grep -v '^\s*$' "$1" 2>/dev/null | tail -n 1 | tr -d '\r' | cut -c1-220; }
# ferr <datei>: erste aussagekraeftige Fehlerzeile (sonst erste nichtleere), gekuerzt
ferr() {
  local l; l="$(grep -v '^\s*$' "$1" 2>/dev/null | tr -d '\r' | grep -iE -m1 'error|fail|denied|refused|unreach|timed? ?out|cannot|can.t|invalid|no such')"
  [ -n "$l" ] || l="$(grep -v '^\s*$' "$1" 2>/dev/null | head -n1 | tr -d '\r')"
  printf '%s' "${l:-(keine Ausgabe)}" | cut -c1-260
}
# fw_parse_fwd: stdin = `nft list chains`; Ausgabe je Forward-Kette mit policy drop: "<family> <table> <chain>"
fw_parse_fwd() {
  awk '/^table /{fam=$2; tab=$3} /^[ \t]*chain /{ch=$2} /hook forward/ && /policy drop/{print fam, tab, ch}'
}
# nft_handle: stdin = Ausgabe von `nft --echo --handle ...`; Ausgabe: die Handle-Nummer
nft_handle() { grep -o '# handle [0-9]*' | tail -n1 | awk '{print $3}'; }
declare -A R

# Dockerfile und Kontext des Probe-Builds
write_context() {
  mkdir -p "$1"
  printf 'hallo aus dem kontext\n' >"$1/hello.txt"
  cat >"$1/Dockerfile" <<EOF
FROM $BUSYBOX_REF
RUN echo spike > /spike.txt && id > /id.txt
COPY hello.txt /hello.txt
CMD ["cat", "/spike.txt"]
EOF
}

# pin_ok <known_hosts-datei>: der gepinnte Schluessel hat den erwarteten Fingerabdruck
pin_ok() { [ "$(ssh-keygen -lf "$1" 2>/dev/null | awk '{print $2}')" = "$GH_FP" ]; }

# ssh_opts <pin> <kex>: fester Argumentvektor wie ADR-0030 2.2 (ohne Schluesselpfad)
ssh_opts() { printf '%s' "ssh -o BatchMode=yes -o IdentitiesOnly=yes -o StrictHostKeyChecking=yes -o UserKnownHostsFile=$1 -o GlobalKnownHostsFile=/dev/null -o KexAlgorithms=$2 -o ConnectTimeout=15"; }

# parse_ip4: stdin = `ip -4 -o addr show`; Ausgabe: erste IPv4 mit Praefix
parse_ip4() { awk '{for(i=1;i<=NF;i++) if($i=="inet"){print $(i+1); exit}}'; }
# parse_ns: stdin = resolv.conf; Ausgabe: erster nameserver
parse_ns() { awk '$1=="nameserver"{print $2; exit}'; }
# parse_gw: stdin = `ip -4 route show default`; Ausgabe: Gateway
parse_gw() { awk '{for(i=1;i<=NF;i++) if($i=="via"){print $(i+1); exit}}'; }
# vol_path_pattern <wurzel> <datei>: Pfad relativ zur Pool-Quelle, <projekt>_<volume> als Platzhalter
vol_path_pattern() { sed -E "s#^$1/##; s#^(custom|custom-snapshots)/([^_/]+)_[^/]+#\1/\2_<volume>#; s#^(custom-snapshots/[^/]+/)[^/]+#\1<snapshot>#" <<<"$2"; }
if [ "$SELFTEST" = 1 ]; then
  fails=0
  t() { if eval "$2" >/dev/null 2>&1; then printf '  ok   %s\n' "$1"; else printf '  FAIL %s\n' "$1"; fails=$((fails + 1)); fi; }
  T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT
  t "bash -n" "bash -n '$0'"
  t "compose_spike.py selftest" "python3 '$PY' selftest"
  t "oci_elf.py vorhanden (Rueckfall-Image)" "python3 '$ELF_PY' gen '$T/elf' && test -x '$T/elf/x64-pause'"
  t "Rueckfall-Image aus x64-pause" "python3 '$PY' mkimage '$T/elf/x64-pause' '$T/img' | grep -Eq '^sha256:[0-9a-f]{64}$'"
  t "Loopback-Registry nur auf 127.0.0.1" "grep -q '127.0.0.1' '$REG_PY' && ! grep -q '0\.0\.0\.0' '$REG_PY'"
  printf '%s\n' "$GH_PIN" >"$T/pin"
  if command -v ssh-keygen >/dev/null; then t "gepinnter GitHub-Schluessel hat $GH_FP" "pin_ok '$T/pin'"
  else printf '  ok   (ssh-keygen fehlt: Pin-Pruefung uebersprungen)\n'; fi
  t "Kex-Liste: hybrid zuerst" "[ '${KEX_LIST%% *}' = sntrup761x25519-sha512@openssh.com ]"
  t "ssh-Vektor: StrictHostKeyChecking=yes, kein accept-new" "ssh_opts /p k | grep -q 'StrictHostKeyChecking=yes' && ! ssh_opts /p k | grep -q 'accept-new'"
  t "kein ssh-keyscan im Ablauf" "! grep -v '^#' '$0' | grep -v 'kein ssh-keyscan' | grep -q 'ssh-keyscan '"
  t "BuildKit-Pruefsumme 64 Hex" "[[ '$BK_SHA256' =~ ^[0-9a-f]{64}$ ]]"
  t "Golden-Seccomp vorhanden" "test -s '$GOLDEN'"
  printf 'add rule inet x input iifname "b" udp dport { 53, 67 } accept # handle 42\n' >"$T/nfte"
  t "nft-Handle aus --echo --handle" "[ \"\$(nft_handle <'$T/nfte')\" = 42 ]"
  printf 'table inet incus {\n\tchain fwd.x {\n\t\ttype filter hook forward priority 0; policy accept;\n\t}\n}\ntable inet opennexus {\n\tchain forward {\n\t\ttype filter hook forward priority -5; policy drop;\n\t}\n}\n' >"$T/nftc"
  t "Forward-Ketten mit policy drop erkannt" "[ \"\$(fw_parse_fwd <'$T/nftc')\" = 'inet opennexus forward' ]"
  printf 'Info\nError: kaputt\n' >"$T/errf"
  t "ferr nimmt die Fehlerzeile" "[ \"\$(ferr '$T/errf')\" = 'Error: kaputt' ]"
  t "parse_ip4" "[ \"\$(printf '2: eth0    inet 10.1.2.3/24 brd 10.1.2.255 scope global eth0\\n' | parse_ip4)\" = 10.1.2.3/24 ]"
  t "parse_ip4 leer ohne Lease" "[ -z \"\$(printf '' | parse_ip4)\" ]"
  t "parse_ns" "[ \"\$(printf '# x\\nnameserver 10.1.2.1\\nnameserver 9.9.9.9\\n' | parse_ns)\" = 10.1.2.1 ]"
  t "parse_gw" "[ \"\$(printf 'default via 10.1.2.1 dev eth0 proto dhcp\\n' | parse_gw)\" = 10.1.2.1 ]"
  t "vol_path_pattern (Volume)" "[ \"\$(vol_path_pattern /m/pool/incus /m/pool/incus/custom/default_cs-1-vol/marke.txt)\" = 'custom/default_<volume>/marke.txt' ]"
  t "vol_path_pattern (Snapshot)" "[ \"\$(vol_path_pattern /m/pool/incus /m/pool/incus/custom-snapshots/default_cs-1-vol/snap0/marke.txt)\" = 'custom-snapshots/default_<volume>/<snapshot>/marke.txt' ]"
  t "incus-Aufrufe der Instanz-Anlage lesen nicht von stdin" "[ \"\$(grep -c '</dev/null >\"\$WORK/\$name.init\"' '$0')\" -ge 2 ]"
  t "D-Schleife liest ueber fd 3" "grep -q 'read -r -u 3 val' '$0' && grep -q 'done 3<<' '$0'"
  t "Pool-Treiber per Spalte D" "grep -q 'storage list -f csv -c nD' '$0'"
  t "ensure_remote nie in Befehlsersetzung" "! grep -E '[$][(]ensure_remote' '$0'"
  t "nft-Regeln nur per Handle entfernt (kein flush)" "grep -q 'nft delete rule' '$0' && ! grep -v '^ *#' '$0' | grep -q 'nft fl[u]sh\|nft delete tabl[e]'"
  write_context "$T/ctx"
  t "Dockerfile: FROM, RUN, COPY" "grep -q '^FROM ' '$T/ctx/Dockerfile' && grep -q '^RUN ' '$T/ctx/Dockerfile' && grep -q '^COPY ' '$T/ctx/Dockerfile'"
  t "Zusammenfassungsblock" "grep -q 'ZUSAMMENFASSUNG (bitte zurueckmelden)' '$0'"
  echo "Selbsttest compose-spike: $([ "$fails" = 0 ] && echo gruen || echo "FEHLER ($fails)")"
  exit "$fails"
fi

INSTANCES=(); NETWORKS=(); VOLUMES=(); IMAGES=(); REMOTES=(); SERVER_PID=""
FW_RULES=(); FW_LOG=(); REG_CERT_DIRS=()   # FW_RULES: "<family> <table> <chain> <handle>"
WORK=""
cleanup() {
  local rc=$?
  trap - EXIT INT TERM
  step "Aufraeumen"
  for i in "${INSTANCES[@]}"; do incus delete -f "$i" >/dev/null 2>&1 && note "Instanz $i geloescht"; done
  for v in "${VOLUMES[@]}"; do incus storage volume delete "${POOL:-default}" "$v" >/dev/null 2>&1 && note "Volume $v geloescht"; done
  for n in "${NETWORKS[@]}"; do incus network delete "$n" >/dev/null 2>&1 && note "Netz $n geloescht"; done
  # importierte und waehrend des Laufs in den Cache gezogene Images (busybox, kaniko, debian, lokale Registry)
  if [ -n "${IMG_BEFORE+x}" ]; then
    for f in $(incus image list -f csv -c f 2>/dev/null); do grep -qx "$f" <<<"$IMG_BEFORE" || IMAGES+=("$f"); done
  fi
  for f in "${IMAGES[@]}"; do [ -n "$f" ] && incus image delete "$f" >/dev/null 2>&1 && note "Image ${f:0:12} geloescht"; done
  for r in "${REMOTES[@]}"; do incus remote remove "$r" >/dev/null 2>&1 && note "Remote $r entfernt"; done
  [ -z "$SERVER_PID" ] || kill "$SERVER_PID" 2>/dev/null
  for d in "${REG_CERT_DIRS[@]}"; do rm -rf "$d" && note "Registry-Zertifikat $d entfernt"; done
  # temporary nft rules: delete exactly the recorded handles, never flush/replace a table
  for r in "${FW_RULES[@]}"; do
    set -- $r
    nft delete rule "$1" "$2" "$3" handle "$4" >/dev/null 2>&1 && note "nft-Regel $1 $2 $3 handle $4 entfernt" || note "WARNUNG: nft-Regel $1 $2 $3 handle $4 NICHT entfernt (nft -a list table $1 $2 pruefen)"
  done
  [ -z "$WORK" ] || rm -rf "$WORK"
  printf '\n================ ZUSAMMENFASSUNG (bitte zurueckmelden) ================\n'
  printf 'Incus: %s | Pool: %s (%s) | Kernel: %s | Basis: %s\n' "${R[version]:-?}" "${POOL:-?}" "${R[driver]:-?}" "$(uname -r)" "$BASE_IMAGE"
  printf '\n[N] Spike-Netz mit NAT: %s\n' "${R[N]:-nicht gelaufen}"
  printf '    Temporaere nft-Regeln (nach dem Lauf entfernt): %s\n' "${FW_LOG[*]:-keine}"
  printf '    Forward-Ketten mit policy drop: %s | Reste frueherer Laeufe: %s\n' "${R[fwfwd]:-?}" "${R[left]:-keine}"
  printf '\n[A] Builder (R0 = Incus-Standard ohne Nesting, V7 = Reduktion ADR-0028):\n'
  for k in R0 V7; do
    printf '  %s Container: %s\n' "$k" "${R[A.$k.env]:-nicht gelaufen}"
    for b in buildah buildkit; do printf '  %s %-8s %s\n' "$k" "$b" "${R[A.$k.$b]:-nicht gelaufen}"; done
    printf '  %s %-8s %s\n' "$k" kaniko "${R[A.$k.kaniko]:-nicht gelaufen}"
  done
  printf '  BuildKit %s sha256 %s: %s | Kaniko %s\n' "$BK_VERSION" "${BK_SHA256:0:12}" "${R[A.bkdl]:-?}" "${R[A.kanikoref]:-?}"
  printf '\n[B] Lokale Image-Ablage:\n  incus image import (OCI-Archiv): %s\n  Loopback-Registry: %s\n  Quelle des Images: %s\n' \
    "${R[B.import]:-nicht gelaufen}" "${R[B.registry]:-nicht gelaufen}" "${R[B.src]:-?}"
  printf '\n[C] Stack-Netz und DNS:\n  Netz: %s\n  dnsmasq-Datei: %s\n  Aufloesung in app: %s\n  TCP app->db: %s\n  /etc/hosts-Rueckfall: %s\n' \
    "${R[C.net]:-nicht gelaufen}" "${R[C.raw]:-?}" "${R[C.dns]:-?}" "${R[C.tcp]:-?}" "${R[C.hosts]:-?}"
  printf '\n[D] oci.entrypoint (Wert -> Ausgabe von printf [%%s]):\n%s\n' "${R[D]:-  nicht gelaufen}"
  printf '\n[E] github.com:22 mit gepinntem Host-Key (%s):\n%s\n' "$GH_FP" "${R[E]:-  nicht gelaufen}"
  printf '\n[F] restic-Pfad eines Instanz-Volumes:\n%s\n' "${R[F]:-  nicht gelaufen}"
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
  printf '\n!!! Lauf auf DIESEM Host (%s). Nur mit Snapshot der ganzen VM. Angelegt/geloescht werden nur cs-%s-*, csn%s, csb%s.\n' "$H_NAME" "$$" "$$" "$$"
  [ -t 0 ] || die "--on-this-host-with-vm-snapshot braucht ein Terminal fuer die Bestaetigung."
  printf '    Zum Fortfahren den Hostnamen eingeben: '; read -r ANSWER
  [ "$ANSWER" = "$H_NAME" ] || die "Bestaetigung nicht erhalten, nichts veraendert."
else
  for p in /etc/opennexus /var/lib/opennexus; do [ ! -e "$p" ] || die "$p existiert: OpenNexus-Host (Ausnahme: --on-this-host-with-vm-snapshot)."; done
fi
for c in incus python3 curl sha256sum tar ssh-keygen; do command -v "$c" >/dev/null || die "$c fehlt"; done
incus admin waitready --timeout 60 || die "Incus-Daemon antwortet nicht"
WORK="$(mktemp -d /var/tmp/compose-spike.XXXXXX)"; chmod 0700 "$WORK"
IMG_BEFORE="$(incus image list -f csv -c f 2>/dev/null)"
R[version]="$(incus --version)"
POOL="$(incus storage list -f csv -c n | head -n1)"; [ -n "$POOL" ] || die "kein Speicherpool"
R[driver]="$(incus storage list -f csv -c nD 2>/dev/null | sed -n "s/^$POOL,//p" | head -n1)"
[ -n "${R[driver]}" ] || R[driver]="$(incus storage show "$POOL" 2>/dev/null | sed -n 's/^driver: //p' | head -n1)"
incus query /1.0 2>/dev/null | grep -q '"instance_oci"' || note "WARNUNG: API-Erweiterung instance_oci fehlt (OCI-Teile scheitern)"
P="cs-$$"
OCI_ID=( -c security.idmap.isolated=true -c security.nesting=false -c security.privileged=false )
V7_ARGS=( -c raw.lxc="$RAW_KEEP" -c raw.seccomp="$(cat "$GOLDEN")" -c linux.sysctl.user.max_user_namespaces=0 )

# Reste frueherer Laeufe: Remotes cs-<zahl>-* (nur dieses Namensmuster) melden und entfernen
LEFT=""
for r in $(incus remote list -f csv 2>/dev/null | cut -d, -f1 | sed 's/ (current)//' | grep -E '^cs-[0-9]+-'); do
  case "$r" in "$P"-*) continue ;; esac
  if incus remote remove "$r" >"$WORK/left.err" 2>&1; then LEFT+="$r (entfernt) "; else LEFT+="$r (NICHT entfernbar: $(ferr "$WORK/left.err")) "; fi
done
[ -z "$LEFT" ] || { R[left]="$LEFT"; note "Reste frueherer Laeufe: $LEFT"; }

# Remotes je Registry (fuer busybox und kaniko). Immer im Eltern-Shell aufrufen, NIE in $(...): sonst gehen RMT/REMOTES verloren.
declare -A RMT RMT_ERR
ensure_remote() {
  local host="$1" n
  [ -z "${RMT[$host]:-}" ] || return 0
  [ -z "${RMT_ERR[$host]:-}" ] || return 1
  n="$P-${host%%.*}"
  if incus remote add "$n" "https://$host" --protocol=oci >"$WORK/remote-$host.err" 2>&1; then RMT[$host]="$n"; REMOTES+=("$n"); return 0; fi
  RMT_ERR[$host]="$(ferr "$WORK/remote-$host.err")"; return 1
}
# oci_ref <registry/repo:tag>: Incus-Referenz remote:repo:tag (Remote vorher per ensure_remote anlegen)
oci_ref() { local h="${1%%/*}"; [ -n "${RMT[$h]:-}" ] || return 1; printf '%s:%s' "${RMT[$h]}" "${1#*/}"; }

# Host-Firewall: Spike-Bruecken brauchen DHCP/DNS des Hosts (inet opennexus_host, input policy drop) und ggf. Forward.
# fw_add <family> <table> <chain> <regel...>: Regel am Kettenanfang einfuegen, Handle merken (Entfernung im cleanup)
fw_add() {
  local fam="$1" tab="$2" ch="$3"; shift 3
  local out h
  out="$(nft --echo --handle insert rule "$fam" "$tab" "$ch" "$@" 2>&1)" || { FW_LOG+=("FEHLER $fam/$tab/$ch: $(head -n1 <<<"$out" | cut -c1-120)"); return 1; }
  h="$(nft_handle <<<"$out")"
  [ -n "$h" ] || { FW_LOG+=("Handle unbekannt $fam/$tab/$ch (Regel evtl. uebrig: nft -a list chain $fam $tab $ch)"); return 1; }
  FW_RULES+=("$fam $tab $ch $h"); FW_LOG+=("$fam/$tab/$ch#$h[$*];")
}
# fw_open <bruecke>: DHCP/DNS-Zugriff auf den Host und, falls noetig, Forward fuer die Bruecke
fw_open() {
  local br="$1" fam tab ch chains
  command -v nft >/dev/null || { FW_LOG+=("nft fehlt: keine Regeln gesetzt;"); return 0; }
  if nft list table inet opennexus_host >/dev/null 2>&1; then
    fw_add inet opennexus_host input iifname "$br" udp dport '{ 53, 67 }' accept
    fw_add inet opennexus_host input iifname "$br" tcp dport 53 accept
  else FW_LOG+=("Tabelle inet opennexus_host nicht vorhanden: kein input-Eintrag noetig;"); fi
  chains="$(nft list chains 2>/dev/null | fw_parse_fwd)"
  R[fwfwd]="$(tr '\n' ';' <<<"$chains")"; [ -n "${R[fwfwd]}" ] || R[fwfwd]="keine"
  while read -r fam tab ch; do
    [ -n "$fam" ] || continue
    [ "$tab" = incus ] && continue    # Incus pflegt Regeln fuer seine Bruecken selbst
    fw_add "$fam" "$tab" "$ch" iifname "$br" accept
    fw_add "$fam" "$tab" "$ch" oifname "$br" accept
  done <<<"$chains"
}

# Profil-Ersatz: Wurzel-Disk und NIC je Instanz (das default-Profil eines OpenNexus-Hosts hat keine)
# launch_sys <name> <netz> <stufe R0|V7>
launch_sys() {
  local name="$1" net="$2" lvl="$3" extra=() na=()
  [ "$lvl" = V7 ] && extra=("${V7_ARGS[@]}")
  [ -n "$net" ] && na=(-n "$net")
  incus init "$BASE_IMAGE" "$name" -s "$POOL" "${na[@]}" "${OCI_ID[@]}" -c limits.memory=2GiB -c limits.cpu=2 "${extra[@]}" </dev/null >"$WORK/$name.init" 2>&1 || return 1
  INSTANCES+=("$name")
  incus start "$name" </dev/null >>"$WORK/$name.init" 2>&1 || return 1
  local i; for i in $(seq 1 30); do incus exec "$name" -- true >/dev/null 2>&1 && return 0; sleep 1; done
  return 1
}
# launch_oci <name> <ref> <netz> <stufe> [weitere incus-init-Argumente] (nicht gestartet)
launch_oci() {
  local name="$1" ref="$2" net="$3" lvl="$4"; shift 4
  local extra=() na=(); [ "$lvl" = V7 ] && extra=("${V7_ARGS[@]}")
  [ -n "$net" ] && na=(-n "$net")
  incus init "$ref" "$name" -s "$POOL" "${na[@]}" "${OCI_ID[@]}" -c limits.memory=1GiB "${extra[@]}" "$@" </dev/null >"$WORK/$name.init" 2>&1 || return 1
  INSTANCES+=("$name")
}
in_sys() { incus exec "$1" -- env DEBIAN_FRONTEND=noninteractive PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin "${@:2}"; }

# net_wait <instanz> <sekunden>: wartet auf IPv4 an eth0 und einen nameserver (DHCP-Lease); 0 = bereit
net_wait() {
  local n="$1" t="${2:-90}" i
  for i in $(seq 1 "$t"); do
    if [ -n "$(in_sys "$n" ip -4 -o addr show dev eth0 2>/dev/null | parse_ip4)" ] \
       && [ -n "$(in_sys "$n" cat /etc/resolv.conf 2>/dev/null | parse_ns)" ]; then return 0; fi
    sleep 1
  done
  return 1
}
# net_diag <instanz> <netz>: kurze Diagnose, warum es kein Internet gibt (eine Zeile je Befund)
net_diag() {
  local n="$1" net="$2" gw ns
  gw="$(in_sys "$n" ip -4 route show default 2>/dev/null | parse_gw)"
  ns="$(in_sys "$n" cat /etc/resolv.conf 2>/dev/null | parse_ns)"
  printf '    eth0: %s | Default-Route: %s | resolv.conf: %s\n' \
    "$(in_sys "$n" ip -4 -o addr show dev eth0 2>&1 | parse_ip4 | head -n1)" "$(in_sys "$n" ip -4 route show default 2>&1 | head -n1)" \
    "$(in_sys "$n" cat /etc/resolv.conf 2>&1 | grep -v '^#' | tr '\n' ' ' | cut -c1-100)"
  in_sys "$n" getent hosts deb.debian.org >/dev/null 2>&1; printf '    getent hosts deb.debian.org: Exit %s\n' "$?"
  if in_sys "$n" sh -c 'command -v ping' >/dev/null 2>&1; then
    printf '    ping Gateway %s: %s | ping 1.1.1.1: %s\n' "${gw:-?}" \
      "$(in_sys "$n" ping -c1 -W2 "${gw:-127.0.0.1}" 2>&1 | grep -E 'received|unreachable|bad address' | head -n1 | cut -c1-80)" \
      "$(in_sys "$n" ping -c1 -W2 1.1.1.1 2>&1 | grep -E 'received|unreachable|bad address' | head -n1 | cut -c1-80)"
  else
    in_sys "$n" bash -c 'timeout 5 bash -c "exec 3<>/dev/tcp/1.1.1.1/443"' >/dev/null 2>&1
    printf '    kein ping; TCP 1.1.1.1:443 per /dev/tcp: Exit %s (0 = erreichbar)\n' "$?"
  fi
  printf '    DNS-Frage an %s fuer deb.debian.org: %s\n' "${ns:-$gw}" \
    "$(in_sys "$n" sh -c "command -v nslookup >/dev/null && nslookup deb.debian.org ${ns:-$gw} 2>&1 | tail -n3 | tr '\n' ' ' || getent ahostsv4 deb.debian.org 2>&1 | head -n1" 2>&1 | cut -c1-120)"
  printf '    Host: Netz %s: %s | Masquerade-Regeln fuer %s: %s | ip_forward: %s\n' "$net" \
    "$(incus network show "$net" 2>/dev/null | grep -E 'ipv4\.(nat|address):' | tr -s ' ' | tr '\n' ' ')" "$net" \
    "$(nft list table inet incus 2>/dev/null | grep -c "$net")" "$(sysctl -n net.ipv4.ip_forward 2>&1)"
}

# ---- N: Spike-Netz mit NAT ---------------------------------------------------------------------------------------------------
NATNET=""; SNET=""; NATOK=0
pick_subnet() { # <drittes-oktett-start>: freies 10.<x>.<y>.0/24 aus 10.231-239
  local o
  for o in $(seq "$1" 239); do ip -4 addr show 2>/dev/null | grep -q " 10\.$o\." || { echo "$o"; return; }; done
}
if want N || want A || want E; then
  step "N: Spike-Netz mit NAT"
  O="$(pick_subnet 231)"
  if incus network create "csn$$" ipv4.address="10.$O.$(( $$ % 200 + 20 )).1/24" ipv4.nat=true ipv6.address=none >"$WORK/natnet" 2>&1; then
    NATNET="csn$$"; NETWORKS+=("$NATNET"); fw_open "$NATNET"
    if launch_sys "$P-n" "$NATNET" R0; then
      if net_wait "$P-n" 90; then NW="Lease nach Wartezeit da"; else NW="KEIN Lease/nameserver nach 90 s"; fi
      if in_sys "$P-n" sh -c 'getent hosts deb.debian.org >/dev/null && apt-get -qq update' >"$WORK/n.apt" 2>&1; then NATOK=1; R[N]="Internet aus Wegwerf-Instanz: JA (apt-get update ging; $NW)"
      else R[N]="Internet aus Wegwerf-Instanz: NEIN ($NW; apt: $(last "$WORK/n.apt"))"$'\n'"$(net_diag "$P-n" "$NATNET")"; fi
      incus delete -f "$P-n" >/dev/null 2>&1
    else R[N]="Instanz $BASE_IMAGE startet nicht: $(ferr "$WORK/$P-n.init")"; fi
  else R[N]="Netz nicht angelegt: $(last "$WORK/natnet")"; fi
  note "${R[N]}"
fi

# ---- A: Builder ----------------------------------------------------------------------------------------------------------------
OCI_TAR=""   # erstes erfolgreich gebautes OCI-Archiv (fuer B)
if want A; then
  step "A: Builder ohne Nesting"
  write_context "$WORK/ctx"
  if curl -fsSL --max-time 300 -o "$WORK/buildkit.tgz" "$BK_URL" && [ "$(sha256sum "$WORK/buildkit.tgz" | awk '{print $1}')" = "$BK_SHA256" ]; then
    R[A.bkdl]="geladen, Pruefsumme stimmt"; mkdir -p "$WORK/bk" && tar -xzf "$WORK/buildkit.tgz" -C "$WORK/bk"
  else R[A.bkdl]="NICHT verwendbar (Download oder Pruefsumme falsch)"; rm -f "$WORK/buildkit.tgz"; fi
  if [ "$NATOK" != 1 ]; then
    R[A.R0.env]="uebersprungen: kein Internet aus Wegwerf-Instanzen (N)"; R[A.V7.env]="${R[A.R0.env]}"
  else
    for lvl in R0 V7; do
      b="$P-b${lvl,,}"
      if ! launch_sys "$b" "$NATNET" "$lvl"; then R[A.$lvl.env]="startet nicht: $(ferr "$WORK/$b.init")"; continue; fi
      env_line="$(incus exec "$b" -- sh -c 'printf "CapEff=%s " "$(grep CapEff /proc/1/status | cut -f2)"; printf "init=%s " "$(cat /proc/1/comm)"; unshare -m true 2>/dev/null && printf "unshare-m=ja " || printf "unshare-m=nein "; mkdir -p /tmp/m; mount -t tmpfs x /tmp/m 2>/dev/null && { printf "mount=ja "; umount /tmp/m; } || printf "mount=nein "; unshare -U true 2>/dev/null && printf "userns=ja" || printf "userns=nein"' 2>&1)"
      R[A.$lvl.env]="$env_line"
      incus file push -r "$WORK/ctx" "$b/root/" >/dev/null 2>&1
      # buildah (Debian-Paket), vfs, chroot-Isolation
      if in_sys "$b" apt-get -qq install -y buildah >"$WORK/$b.buildah.apt" 2>&1; then
        in_sys "$b" sh -c 'cd /root/ctx && buildah --storage-driver vfs bud --isolation chroot -t spike:buildah . && buildah --storage-driver vfs push spike:buildah oci-archive:/root/out-buildah.tar' >"$WORK/$b.buildah" 2>&1
        rc=$?
        R[A.$lvl.buildah]="$([ $rc = 0 ] && echo "GEHT ($(in_sys "$b" buildah --version 2>/dev/null | cut -c1-40))" || echo "scheitert: $(last "$WORK/$b.buildah")")"
        [ $rc = 0 ] && [ -z "$OCI_TAR" ] && incus file pull "$b/root/out-buildah.tar" "$WORK/out.tar" >/dev/null 2>&1 && OCI_TAR="$WORK/out.tar" && R[B.src]="buildah $lvl"
      else R[A.$lvl.buildah]="nicht installierbar: $(last "$WORK/$b.buildah.apt")"; fi
      # BuildKit: buildkitd ohne Prozess-Sandkasten, Snapshotter native (kein overlay-Mount noetig)
      if [ -d "$WORK/bk/bin" ]; then
        incus file push -p -r "$WORK/bk/bin" "$b/opt/buildkit/" >/dev/null 2>&1
        in_sys "$b" sh -c 'nohup /opt/buildkit/bin/buildkitd --oci-worker-no-process-sandbox --oci-worker-snapshotter native --containerd-worker=false --addr unix:///run/bk.sock --root /var/lib/buildkit >/root/bkd.log 2>&1 &
          for i in $(seq 1 30); do [ -S /run/bk.sock ] && break; sleep 1; done
          cd /root/ctx && /opt/buildkit/bin/buildctl --addr unix:///run/bk.sock build --frontend dockerfile.v0 --local context=. --local dockerfile=. --output type=oci,dest=/root/out-bk.tar' >"$WORK/$b.bk" 2>&1
        rc=$?
        incus exec "$b" -- cat /root/bkd.log >"$WORK/$b.bkd" 2>&1
        R[A.$lvl.buildkit]="$([ $rc = 0 ] && echo "GEHT (buildkitd als root des Containers, --oci-worker-no-process-sandbox, native)" || echo "scheitert: $(last "$WORK/$b.bk") | buildkitd: $(last "$WORK/$b.bkd")")"
        [ $rc = 0 ] && [ -z "$OCI_TAR" ] && incus file pull "$b/root/out-bk.tar" "$WORK/out.tar" >/dev/null 2>&1 && OCI_TAR="$WORK/out.tar" && R[B.src]="buildkit $lvl"
        in_sys "$b" sh -c 'pkill buildkitd' >/dev/null 2>&1
      else R[A.$lvl.buildkit]="uebersprungen (${R[A.bkdl]})"; fi
      [ "$lvl" = R0 ] && KEEP_FOR_E="$b"
      [ "$lvl" = V7 ] && { incus delete -f "$b" >/dev/null 2>&1; }
    done
    # Kaniko-Fork als OCI-Instanz: Kontext per Datei-API vor dem Start, Einstieg als Argumentliste
    ensure_remote "${KANIKO_REF%%/*}"
    if kref="$(oci_ref "$KANIKO_REF")"; then
      R[A.kanikoref]="$KANIKO_REF"
      for lvl in R0 V7; do
        k="$P-k${lvl,,}"
        if launch_oci "$k" "$kref" "$NATNET" "$lvl" -c oci.entrypoint="/kaniko/executor --context dir:///workspace --dockerfile /workspace/Dockerfile --no-push --tar-path /workspace/out.tar --destination spike/kaniko:1"; then
          incus file push -p "$WORK/ctx/Dockerfile" "$WORK/ctx/hello.txt" "$k/workspace/" >"$WORK/$k.push" 2>&1
          incus start "$k" >"$WORK/$k.start" 2>&1
          for _ in $(seq 1 240); do [ "$(incus list "$k" -c s -f csv)" = STOPPED ] && break; sleep 2; done
          incus console "$k" --show-log >"$WORK/$k.log" 2>&1
          if incus file pull "$k/workspace/out.tar" "$WORK/kaniko-$lvl.tar" >/dev/null 2>&1; then R[A.$lvl.kaniko]="GEHT (Archiv $(du -k "$WORK/kaniko-$lvl.tar" | cut -f1) KiB, docker-Format)"
          else R[A.$lvl.kaniko]="scheitert: $(last "$WORK/$k.log") $(last "$WORK/$k.start")"; fi
          incus delete -f "$k" >/dev/null 2>&1
        else R[A.$lvl.kaniko]="Image nicht ladbar: $(ferr "$WORK/$k.init")"; fi
      done
      R[A.kanikoref]+=" ($(incus image list -f csv -c fd 2>/dev/null | grep -i kaniko | head -n1 | cut -c1-24))"
    else R[A.kanikoref]="Remote ghcr.io nicht anlegbar: ${RMT_ERR[ghcr.io]:-?}"; fi
  fi
fi

# ---- B: lokale Image-Ablage --------------------------------------------------------------------------------------------------
LOCAL_REF=""
if want B; then
  step "B: lokale Image-Ablage fuer Incus"
  mkdir -p "$WORK/layout"
  if [ -n "$OCI_TAR" ] && tar -xf "$OCI_TAR" -C "$WORK/layout" 2>/dev/null && [ -f "$WORK/layout/index.json" ]; then :
  else
    python3 "$ELF_PY" gen "$WORK/elf" >/dev/null && python3 "$PY" mkimage "$WORK/elf/x64-pause" "$WORK/layout" >/dev/null || die "Rueckfall-Image nicht gebaut"
    R[B.src]="Rueckfall: OCI-Layout mit statischem /pause (kein Builder-Ergebnis)"
    (cd "$WORK/layout" && tar -cf "$WORK/out.tar" .); OCI_TAR="$WORK/out.tar"
  fi
  # (1) incus image import eines OCI-Archivs
  if incus image import "$OCI_TAR" --alias "$P-import" >"$WORK/import" 2>&1; then
    R[B.import]="GEHT: $(last "$WORK/import")"; IMAGES+=("$(incus image info "$P-import" 2>/dev/null | sed -n 's/^Fingerprint: //p')")
  else R[B.import]="geht nicht: $(last "$WORK/import")"; fi
  # (2) Loopback-Registry
  DIG="$(python3 "$PY" layout2tags "$WORK/layout" spike/app)"
  start_server() {
    rm -f "$WORK/port"
    python3 "$REG_PY" serve --root "$WORK/layout" --portfile "$WORK/port" --log "$WORK/registry.log" "$@" & SERVER_PID=$!
    for _ in $(seq 1 50); do [ -s "$WORK/port" ] && break; sleep 0.1; done
    PORT="$(cat "$WORK/port" 2>/dev/null)"; [ -n "$PORT" ]
  }
  # Lauf 2: skopeo des Daemons lehnte das selbstsignierte Zertifikat ab. Nur diese Registry vertrauen (certs.d), kein Neustart.
  trust_registry() {
    local base d
    for base in /etc/containers/certs.d /etc/docker/certs.d; do
      d="$base/127.0.0.1:$PORT"
      [ -e "$d" ] && continue
      mkdir -p "$d" && install -m 0644 "$WORK/cert.pem" "$d/ca.crt" && REG_CERT_DIRS+=("$d")
    done
    return 0
  }
  TRANSPORT=""
  if start_server && incus remote add "$P-local" "http://127.0.0.1:$PORT" --protocol=oci >"$WORK/remote" 2>&1; then TRANSPORT="http"
  else
    kill "$SERVER_PID" 2>/dev/null; wait "$SERVER_PID" 2>/dev/null; SERVER_PID=""
    if command -v openssl >/dev/null && openssl req -x509 -newkey rsa:2048 -nodes -keyout "$WORK/key.pem" -out "$WORK/cert.pem" -days 1 -subj /CN=127.0.0.1 -addext subjectAltName=IP:127.0.0.1 >/dev/null 2>&1 \
      && start_server --cert "$WORK/cert.pem" --key "$WORK/key.pem" && trust_registry && incus remote add "$P-local" "https://127.0.0.1:$PORT" --protocol=oci --accept-certificate >>"$WORK/remote" 2>&1; then TRANSPORT="https selbstsigniert, Zertifikat nur fuer diese Registry in certs.d"; fi
  fi
  if [ -n "$TRANSPORT" ]; then
    REMOTES+=("$P-local")
    if launch_oci "$P-loc" "$P-local:spike/app@$DIG" "" R0; then
      incus start "$P-loc" >"$WORK/loc.start" 2>&1; sleep 3
      R[B.registry]="GEHT ($TRANSPORT, Remote-Add ok, incus init per Digest ok, Zustand nach Start: $(incus list "$P-loc" -c s -f csv); Abrufe: $(grep -c 'GET /v2/' "$WORK/registry.log" 2>/dev/null))"
      LOCAL_REF="$P-local:spike/app@$DIG"
    else R[B.registry]="Remote ($TRANSPORT) angelegt, aber incus init scheitert: $(ferr "$WORK/$P-loc.init")"; fi
  else R[B.registry]="weder http noch https-Remote: $(tr '\n' ' ' <"$WORK/remote" | cut -c1-240)"; fi
  note "${R[B.import]}"; note "${R[B.registry]}"
fi

# ---- C: Stack-Netz, dnsmasq host-record, /etc/hosts ------------------------------------------------------------------------
if want C; then
  step "C: Netz je Stack und Namensaufloesung"
  O="$(pick_subnet 233)"; BASE="10.$O.$(( $$ % 200 + 20 ))"
  RAW="$(python3 "$PY" dnsmasq "db=$BASE.10" "redis=$BASE.11")"
  if incus network create "csb$$" ipv4.address="$BASE.1/27" ipv4.nat=false ipv6.address=none ipv4.dhcp=true raw.dnsmasq="$RAW" >"$WORK/snet" 2>&1; then
    SNET="csb$$"; NETWORKS+=("$SNET"); fw_open "$SNET"
    R[C.net]="angelegt ($BASE.1/27, ipv4.nat=false, ipv6 aus, raw.dnsmasq angenommen)"
    f="${INCUS_DIR:-/var/lib/incus}/networks/$SNET/dnsmasq.raw"
    R[C.raw]="$( [ -f "$f" ] && echo "$f: $(grep -c host-record "$f") host-record" || echo "nicht gefunden ($f); dnsmasq-Aufruf: $(pgrep -af "dnsmasq.*$SNET" | grep -o -- '--conf-file=[^ ]*' | head -n1)")"
    ensure_remote "${BUSYBOX_REF%%/*}"
    if bref="$(oci_ref "$BUSYBOX_REF")"; then
      ok=1
      for s in db app; do
        ip="$BASE.10"; [ "$s" = app ] && ip="$BASE.12"
        launch_oci "$P-$s" "$bref" "$SNET" V7 -c oci.entrypoint="/bin/sleep 3600" || { ok=0; R[C.dns]="busybox nicht anlegbar: $(ferr "$WORK/$P-$s.init")"; break; }
        incus config device override "$P-$s" eth0 ipv4.address="$ip" >/dev/null 2>&1 || incus config device set "$P-$s" eth0 ipv4.address="$ip" >/dev/null 2>&1
      done
      if [ "$ok" = 1 ]; then
        # Rueckfall: /etc/hosts per Datei-API vor dem Start (app); Symlink im Image?
        hl="$(incus file pull "$P-app/etc/hosts" - 2>/dev/null | head -c 200 | tr '\n' ' ')"
        printf '127.0.0.1 localhost\n%s.10 db-hosts\n' "$BASE" >"$WORK/hosts"
        incus file push "$WORK/hosts" "$P-app/etc/hosts" >"$WORK/hosts.push" 2>&1; hp=$?
        incus start "$P-db" "$P-app" >"$WORK/c.start" 2>&1; sleep 4
        q() { incus exec "$P-app" -- nslookup "$1" "$BASE.1" 2>&1 | grep -E 'Address|NXDOMAIN|can.t|REFUSED|timed out' | grep -v "$BASE.1:53" | head -n 2 | tr '\n' ' '; }
        R[C.dns]="db -> [$(q db)] redis -> [$(q redis)] example.com -> [$(q example.com)] $P-db.incus -> [$(q "$P-db.incus")] resolv.conf: $(incus exec "$P-app" -- cat /etc/resolv.conf 2>/dev/null | grep nameserver | tr '\n' ' ')"
        incus exec "$P-db" -- sh -c 'nohup nc -l -p 7000 -e echo pong >/dev/null 2>&1 &' >/dev/null 2>&1; sleep 1
        R[C.tcp]="$(incus exec "$P-app" -- sh -c 'echo ping | nc -w 3 db 7000' 2>&1 | head -c 80)"; [ -n "${R[C.tcp]}" ] || R[C.tcp]="keine Antwort"
        after="$(incus exec "$P-app" -- cat /etc/hosts 2>&1 | tr '\n' ' ' | cut -c1-160)"
        R[C.hosts]="vorher im Image: [$hl] push: $([ $hp = 0 ] && echo ok || echo "scheitert: $(last "$WORK/hosts.push")") | nach Start: [$after] | db-hosts loest auf: $(incus exec "$P-app" -- ping -c1 -W1 db-hosts 2>&1 | head -n1 | cut -c1-60) | Symlink: $(incus exec "$P-app" -- sh -c 'test -L /etc/hosts && echo ja || echo nein' 2>&1)"
      fi
    else R[C.dns]="Remote docker.io nicht anlegbar: ${RMT_ERR[docker.io]:-?}"; fi
  else R[C.net]="Netz nicht angelegt: $(last "$WORK/snet")"; fi
  note "${R[C.net]}"; note "${R[C.dns]:-}"
fi

# ---- D: oci.entrypoint-Semantik ------------------------------------------------------------------------------------------------
if want D; then
  step "D: oci.entrypoint"
  ensure_remote "${BUSYBOX_REF%%/*}"
  if bref="$(oci_ref "$BUSYBOX_REF")"; then
    D_LINES=""
    n=0
    while IFS= read -r -u 3 val; do
      n=$((n + 1)); e="$P-e$n"
      if launch_oci "$e" "$bref" "" R0 -c oci.entrypoint="$val"; then
        incus start "$e" </dev/null >"$WORK/$e.start" 2>&1; sleep 3
        got="$(incus console "$e" --show-log 2>/dev/null | tr -d '\r' | grep '\[' | tail -n1 | cut -c1-120)"
        [ -n "$got" ] || got="(keine Ausgabe; Start: $(last "$WORK/$e.start"))"
        lx="$(grep -hE '^lxc\.(execute|init)\.cmd' "/var/log/incus/$e/lxc.conf" 2>/dev/null | head -n1 | cut -c1-120)"
        D_LINES+="  $val  =>  $got${lx:+  | $lx}"$'\n'
        incus delete -f "$e" >/dev/null 2>&1
      else D_LINES+="  $val  =>  abgelehnt: $(ferr "$WORK/$e.init")"$'\n'; fi
    done 3<<'EOF'
/bin/printf [%s] a b
/bin/printf [%s] "a b" c
/bin/printf [%s] 'a b' c
/bin/printf [%s] a\ b c
["/bin/printf","[%s]","a b","c"]
/bin/printf [%s] $HOME ;x
EOF
    R[D]="  Methode: incus init ... -c oci.entrypoint=<Wert> (Einzelstring, stdin=/dev/null; Lauf 2 scheiterte an stdin=Here-Doc, nicht am Wert)"$'\n'"${D_LINES%$'\n'}"
  else R[D]="  Remote docker.io nicht anlegbar: ${RMT_ERR[docker.io]:-?}"; fi
fi

# ---- E: github.com:22 mit gepinntem Host-Key ------------------------------------------------------------------------------------
if want E; then
  step "E: github.com:22, Host-Key-Pinning, Kex"
  printf '%s\n' "$GH_PIN" >"$WORK/pin"
  if ! pin_ok "$WORK/pin"; then R[E]="  ABBRUCH: der eingebaute Pin hat nicht den Fingerabdruck $GH_FP"
  elif [ "$NATOK" != 1 ]; then R[E]="  uebersprungen: kein Internet aus Wegwerf-Instanzen (N)"
  else
    g="${KEEP_FOR_E:-}"
    if [ -z "$g" ] || ! incus exec "$g" -- true >/dev/null 2>&1; then g="$P-g"; launch_sys "$g" "$NATNET" R0 || g=""; fi
    if [ -z "$g" ]; then R[E]="  Build-Instanz startet nicht"
    elif ! in_sys "$g" apt-get -qq install -y git openssh-client >"$WORK/e.apt" 2>&1; then R[E]="  git/ssh nicht installierbar: $(last "$WORK/e.apt")"
    else
      incus file push "$WORK/pin" "$g/root/pin" --mode 0444 >/dev/null
      ssh-keygen -q -t ed25519 -N '' -C wrong -f "$WORK/wrong" && awk '{print "github.com", $1, $2}' "$WORK/wrong.pub" >"$WORK/wrongpin"
      incus file push "$WORK/wrongpin" "$g/root/wrongpin" --mode 0444 >/dev/null
      in_sys "$g" ssh-keygen -q -t ed25519 -N '' -C spike -f /root/throwaway >/dev/null 2>&1
      E=""
      E+="  ssh -V: $(in_sys "$g" ssh -V 2>&1 | head -n1)"$'\n'
      KEX_CSV="$(tr ' ' ',' <<<"$KEX_LIST")"
      out="$(in_sys "$g" sh -c "$(ssh_opts /root/pin "$KEX_CSV") -i /root/throwaway -vv -T git@github.com" 2>&1)"
      E+="  Pin + Kex-Liste: $(grep -m1 -E 'Host key verification failed|Permission denied|successfully authenticated' <<<"$out" | cut -c1-100) | ausgehandelt: $(grep -m1 'kex: algorithm:' <<<"$out" | sed 's/.*kex: algorithm: //') | Host-Key: $(grep -m1 -E 'Server host key: ' <<<"$out" | sed 's/.*Server host key: //' | cut -c1-80)"$'\n'
      E+="  Kex-Angebot von github.com: $(grep -A1 -m1 'peer server KEXINIT proposal' <<<"$out" | grep -o 'KEX algorithms: .*' | cut -c1-300)"$'\n'
      for kx in $KEX_LIST; do
        o="$(in_sys "$g" sh -c "$(ssh_opts /root/pin "$kx") -i /root/throwaway -T git@github.com" 2>&1)"
        E+="  nur $kx: $(grep -m1 -E 'Permission denied|no matching key exchange|Host key verification failed|Connection|timed out' <<<"$o" | cut -c1-90)"$'\n'
      done
      o="$(in_sys "$g" sh -c "$(ssh_opts /root/wrongpin "$KEX_CSV") -i /root/throwaway -T git@github.com" 2>&1)"
      E+="  FALSCHER Pin (erwartet Host key verification failed): $(grep -m1 -E 'Host key verification failed|Permission denied|REMOTE HOST IDENTIFICATION' <<<"$o" | cut -c1-90)"$'\n'
      o="$(in_sys "$g" env GIT_SSH_COMMAND="$(ssh_opts /root/pin "$KEX_CSV") -i /root/throwaway" git -c protocol.allow=never -c protocol.ssh.allow=always -c core.hooksPath=/dev/null ls-remote "git@github.com:$PUBLIC_REPO.git" 2>&1)"
      E+="  git ls-remote git@github.com:$PUBLIC_REPO (ohne Zugangsdaten; erwartet Permission denied (publickey)): $(grep -m1 -E 'Permission denied|refs/heads|fatal' <<<"$o" | cut -c1-100)"$'\n'
      addrs=""; for _ in 1 2 3 4 5; do addrs+=" $(in_sys "$g" getent ahostsv4 github.com 2>/dev/null | awk '{print $1}' | sort -u | tr '\n' ' ')"; sleep 1; done
      E+="  Adressen von github.com (5 Abfragen): $(tr ' ' '\n' <<<"$addrs" | grep -v '^$' | sort | uniq -c | tr -s ' ' | tr '\n' ';')"$'\n'
      meta="$(curl -fsS --max-time 20 https://api.github.com/meta 2>/dev/null | python3 -c 'import json,sys; d=json.load(sys.stdin); print(len(d.get("git",[])), "Bereiche, IPv4:", ",".join(x for x in d.get("git",[]) if ":" not in x)[:200])' 2>/dev/null)"
      E+="  api.github.com/meta git: ${meta:-nicht abrufbar}"
      R[E]="$E"
    fi
  fi
fi

# ---- F: restic-Pfad eines Instanz-Volumes ------------------------------------------------------------------------------------
if want F; then
  step "F: Volume-Pfad fuer restic"
  VOL="$P-vol"
  if incus storage volume create "$POOL" "$VOL" size=64MiB >"$WORK/vol" 2>&1; then
    VOLUMES+=("$VOL")
    ensure_remote "${BUSYBOX_REF%%/*}"
    bref="$(oci_ref "$BUSYBOX_REF")"
    if [ -n "$bref" ] && launch_oci "$P-f" "$bref" "" R0 -c oci.entrypoint="/bin/sleep 3600"; then
      incus storage volume attach "$POOL" "$VOL" "$P-f" /data >/dev/null 2>&1
      incus start "$P-f" >/dev/null 2>&1; sleep 2
      MARK="compose-spike-$$"
      incus exec "$P-f" -- sh -c "echo $MARK > /data/marke.txt && sync" >/dev/null 2>&1
      incus storage volume snapshot create "$POOL" "$VOL" snap0 >"$WORK/snap" 2>&1 || incus storage volume snapshot "$POOL" "$VOL" snap0 >>"$WORK/snap" 2>&1
      SRC="$(incus storage get "$POOL" source </dev/null 2>/dev/null)"
      [ -n "$SRC" ] || SRC="$(incus storage show "$POOL" </dev/null 2>/dev/null | awk '$1=="source:"{print $2; exit}')"
      DEFPD="${INCUS_DIR:-/var/lib/incus}/storage-pools/$POOL"
      live=""; snap=""; ROOT=""
      for r in ${SRC:+"$SRC"} "$DEFPD"; do
        [ -d "$r" ] || continue
        [ -n "$live" ] || { live="$(grep -rls "$MARK" "$r/custom" 2>/dev/null | head -n1)"; [ -z "$live" ] || ROOT="$r"; }
        [ -n "$snap" ] || snap="$(grep -rls "$MARK" "$r/custom-snapshots" 2>/dev/null | head -n1)"
      done
      F="  Treiber: ${R[driver]} | Volume-Ansicht: $(incus storage volume show "$POOL" "$VOL" 2>/dev/null | grep -E '^(name|type|content_type|location):' | tr '\n' ' ')"$'\n'
      F+="  Pool-Quelle (config.source): ${SRC:-?} | Einhaengepunkt: $(findmnt -T "${SRC:-$DEFPD}" -n -o TARGET,FSTYPE,SOURCE 2>/dev/null | tr -s ' ' | head -n1) | Verzeichnisse im Pool: $(ls "${SRC:-$DEFPD}" 2>/dev/null | tr '\n' ' ' | cut -c1-80)"$'\n'
      F+="  Datei im laufenden Volume auf dem Host: ${live:-nicht gefunden unter ${SRC:+$SRC/custom und }$DEFPD/custom}${live:+ | Muster relativ zur Quelle: $(vol_path_pattern "$ROOT" "$live")}"$'\n'
      F+="  Datei im Snapshot auf dem Host: ${snap:-nicht gefunden unter ${SRC:+$SRC/custom-snapshots und }$DEFPD/custom-snapshots}${snap:+ | Muster: $(vol_path_pattern "${ROOT:-$SRC}" "$snap")} (Snapshot: $(last "$WORK/snap"))"$'\n'
      F+="  Eintraege im Pool mit dem Volume-Namen: $(find "${SRC:-$DEFPD}" -maxdepth 3 -name "*$VOL*" 2>/dev/null | head -n4 | tr '\n' ' ')"$'\n'
      F+="  Mounts mit dem Volume-Namen: $(grep -F "$VOL" /proc/self/mountinfo | awk '{print $5}' | tr '\n' ' ' | cut -c1-200)"
      R[F]="$F"
      incus storage volume snapshot delete "$POOL" "$VOL" snap0 >/dev/null 2>&1
      incus delete -f "$P-f" >/dev/null 2>&1
    else R[F]="  OCI-Instanz fuer das Volume nicht anlegbar: ${bref:+$(ferr "$WORK/$P-f.init" 2>/dev/null)}${bref:-Remote docker.io: ${RMT_ERR[docker.io]:-?}}"; fi
  else R[F]="  Volume nicht anlegbar: $(last "$WORK/vol")"; fi
fi

step "fertig"
exit 0
