#!/usr/bin/env bash
# OpenNexus OS - Installer (ein Befehl). Debian 13, root. Idempotent: ein zweiter Lauf aktualisiert, was neuer ist.
# OpenNexus OS - one-command installer. Debian 13, root. Idempotent: a second run updates what is newer.
#
# Empfohlen / recommended (herunterladen, pruefen, ausfuehren / download, verify, run):
#   curl -fsSLO "$URL/install.sh" && curl -fsSLO "$URL/install.sh.sha256" && sha256sum -c install.sh.sha256 \
#     && sudo bash install.sh --domain example.com --email admin@example.com
# Kurzform (Komfort, nicht empfohlen fuer sensible Server / convenience only):
#   curl -fsSL "$URL/install.sh" | sudo bash -s -- --domain example.com --email admin@example.com
#
# Was es tut: prueft System (Debian 13, Architektur, RAM, Platte, Virtualisierung), installiert Abhaengigkeiten, laedt das
# signierte Release (nexusd, CLI, Panel), prueft SHA-256 UND die Signatur (ssh-keygen -Y verify, Schluessel unten
# eingebettet), richtet den Host ein (scripts/host-setup.sh: Incus, Firewall, nexusd, sshd-Haertung; cloudflared nur mit --ingress tunnel),
# legt den SIGNIERTEN Edge-Caddy ab (Pflicht: kein Rueckfall auf Debians Caddy), installiert das Panel in
# der Zelle p-panel (scripts/install-panel.sh, ADR-0022; NICHT der Dev-Stack) und wartet auf die Gesundheitspruefung.
# Alles startet nach einem Neustart von selbst (systemd-Dienste aktiviert, Zellen mit boot.autostart; `opennexus-status`).
#
# Optionen / options:
#   --domain <domain>         Basis-Domain, z. B. example.com (Panel: panel.<domain>)            [Pflicht / required]
#   --email <adresse>         erster Betreiber (Erstanmeldung)                                   [Pflicht bei Erstinstallation]
#   --ingress direct|tunnel   Zugang: direct (Standard): oeffentliche IP, voll automatisch, Let's Encrypt, TLS endet am eigenen Edge.
#                             tunnel: Cloudflare Tunnel (nur auf ausdruecklichen Wunsch; TLS endet bei Cloudflare, R-18). Bestehende
#                             Tunnel-Hosts muessen bei jedem Lauf --ingress tunnel angeben (docs/betrieb/installation.md, Umstieg).
#   --panel-port <port>       nur direct: Panel NUR auf https://panel.<domain>:<port> (Standard 4200; 80/443 gehoeren den Kundenseiten)
#   --acme-staging            nur direct: Let's-Encrypt-Staging-CA (Test; das Zertifikat ist nicht vertraut)
#   --tunnel-token-file <f>   Datei mit dem Cloudflare-Tunnel-Token (NIE als Argument; die Datei wird nicht veraendert)
#   --server-domain-token-file <f>  Datei mit einem Cloudflare-API-Token (Zone > DNS > Edit): legt die Standard-Server-Domain an (Platzhalter-
#                             Eintrag und -Zertifikat), damit Dienste automatisch unter <dienst>-<projekt>.apps.<domain> laufen. Die Datei muss
#                             root gehoeren und 0600 oder strenger sein; das Token geht nur ueber die Standardeingabe in die Panel-Zelle. Ohne
#                             die Option aendert sich nichts (auch bei Updates). Auch auf einem schon installierten Panel nachholbar.
#   --server-domain <host>    nur mit --server-domain-token-file: Name der Server-Domain (Standard: apps.<domain>; genau eine Ebene unter <domain>)
#   --approval-listen <h:p> --approval-origin <https-url>   Freigabeseite von nexusd (zweite Signatur, ADR-0017)
#   --join <datei>            EINZIGER Beitrittsweg (ADR-0029): diesen Server als Worker an eine bestehende Control Plane anschliessen. Die
#                             Beitrittsdatei (eine Zeile nxjoin1.…) erzeugt das Panel unter "Server verbinden"; Datei ablegen (chmod 600), dann
#                             sudo bash install.sh --join /root/opennexus-join. Kein Token auf der Befehlszeile. Ohne --domain/--email/--ingress.
#   --version <X.Y.Z>         bestimmte Version statt "latest"
#   --yes, -y                 keine Rueckfragen
#   --dry-run                 nur den Plan zeigen; aendert nichts, laedt nichts, braucht kein root
#   --download-only           laden + pruefen + entpacken, dann stop (Test)
#   --uninstall [--purge-data]  Rueckbau (scripts/host-uninstall.sh); --purge-data loescht ALLE Zellen und Daten
#   --lang de|en              Sprache (Standard: aus $LANG)
#   -h, --help
# Umgebung / environment: OPENNEXUS_RELEASE_URL  Basis-URL der Release-Dateien (Standard: GitHub Releases, siehe unten)
set -euo pipefail

# Alles steht in main(): bash liest das Skript bei "curl | bash" von stdin, und kein Kindprozess darf dort mitlesen.
main() {
exec 0</dev/null

# --------------------------------------------------------------------------
# Von den Betreibern des Projekts zu setzen (docs/betrieb/release-signieren.md)
# --------------------------------------------------------------------------
# GitHub-Organisation und Repository der Releases (gesetzt; nur ein Fork mit eigenen Releases aendert sie).
GH_ORG="PROXCLOUT"
GH_REPO="Open-Nexus"
DEFAULT_RELEASE_URL="https://github.com/${GH_ORG}/${GH_REPO}/releases/latest/download"
# Oeffentlicher OpenSSH-Ed25519-Schluessel der Release-Signatur (gesetzt; Inhalt der Datei *.pub, ohne Kommentar):
#   ssh-keygen -t ed25519 -N '' -C release@opennexus -f release-key   ->   cat release-key.pub
# Waere er leer, verweigerte dieser Installer jede echte Installation (nur --dry-run ginge).
RELEASE_PUBKEY="ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIIID2cdxo75u6HLLYKfZVbhWsAGe1tqH2nRhvYUr6F+N"
# HP-08: zweiter Release-Schluessel ML-DSA-65 (FIPS 204), eine Zeile Base64 des SPKI-DER (docs/betrieb/release-signieren.md):
#   openssl genpkey -provparam ml-dsa.output_formats=seed-only -algorithm ML-DSA-65 -out release-mldsa.pem
#   openssl pkey -in release-mldsa.pem -pubout | grep -v -- ----- | tr -d '\n'
# Ist er gesetzt, verlangt der Installer BEIDE Signaturen (SHA256SUMS.sig und SHA256SUMS.mldsa.sig), ohne Rueckfall, und legt ihn als
# /etc/opennexus/release-mldsa.pub ab (nexusd prueft damit Updates). Leer = nur Ed25519 (vor dem ersten oeffentlichen Release setzen, E-7).
RELEASE_PQ_PUBKEY=""
RELEASE_SIGNER="release@opennexus"
RELEASE_NAMESPACE="opennexus-release"

BASE_URL="${OPENNEXUS_RELEASE_URL:-$DEFAULT_RELEASE_URL}"
INSTALL_ROOT=/opt/opennexus-os
STATE_DIR=/var/lib/opennexus
CP_DIR=/etc/opennexus-cp
MIN_RAM_MB=3000        # 4-GB-Server melden etwa 3,8 GB; darunter wuerde p-panel (2 GB) mit nexusd und Incus kaum laufen
REC_RAM_MB=4096
MIN_DISK_GB=20

DOMAIN=""; EMAIL=""; INGRESS=direct; TOKEN_FILE=""; YES=0; DRY=0; UNINSTALL=0; PURGE=0; DOWNLOAD_ONLY=0
APPROVAL_LISTEN=""; APPROVAL_ORIGIN=""; VERSION=""; LANG_OPT=""; PANEL_PORT=""; ACME_STAGING=0
JOIN_FILE=""; JOIN=0; DOMAIN_GIVEN=0
SD_TOKEN_FILE=""; SD_HOST=""

# --------------------------------------------------------------------------
# Ausgabe (Deutsch, Englisch wenn LANG nicht de*)
# --------------------------------------------------------------------------
pick_lang() {
  case "${LANG_OPT:-${LC_ALL:-${LC_MESSAGES:-${LANG:-de}}}}" in de*|C|POSIX|"") L=de ;; *) L=en ;; esac
}
t() { if [ "$L" = de ]; then printf '%s' "$1"; else printf '%s' "$2"; fi; }
step() { printf '\n==> %s\n' "$(t "$1" "$2")"; }
note() { printf '    %s\n' "$(t "$1" "$2")"; }
warn() { printf '    ! %s\n' "$(t "$1" "$2")" >&2; }
die()  { printf '\nFEHLER/ERROR: %s\n' "$(t "$1" "$2")" >&2; exit 1; }
have() { command -v "$1" >/dev/null 2>&1; }
# run <befehl...>: zeigt den Befehl, fuehrt ihn aus (nie ueber eine Shell-Zeichenkette), im Trockenlauf nur Anzeige
run() { printf '    + %s\n' "$*"; [ "$DRY" = 1 ] || "$@"; }
plan() { printf '    + %s\n' "$*"; }

usage() { if [ -f "$0" ]; then sed -n "2,42p" "$0" | sed "s/^# \{0,1\}//"; else echo "OpenNexus installer: --domain <d> --email <e> [--ingress direct|tunnel] [--tunnel-token-file f] [--yes] [--dry-run] [--uninstall]"; fi; }

L=de
# --lang vorab auswerten, damit auch Optionsfehler in der gewaehlten Sprache erscheinen
for a in "$@"; do case "$a" in --lang=*) LANG_OPT="${a#--lang=}" ;; esac; done
pick_lang
while [ $# -gt 0 ]; do
  case "$1" in
    --domain) DOMAIN="${2:?--domain braucht eine Domain / needs a domain}"; DOMAIN_GIVEN=1; shift ;;
    --join) JOIN_FILE="${2:?--join braucht die Beitrittsdatei / needs the join file}"; JOIN=1; shift ;;
    --email) EMAIL="${2:?--email braucht eine Adresse / needs an address}"; shift ;;
    --ingress) INGRESS="${2:?--ingress tunnel|direct}"; shift ;;
    --panel-port) PANEL_PORT="${2:?--panel-port braucht eine Portnummer / needs a port number}"; shift ;;
    --acme-staging) ACME_STAGING=1 ;;
    --tunnel-token-file) TOKEN_FILE="${2:?--tunnel-token-file braucht eine Datei / needs a file}"; shift ;;
    --server-domain-token-file) SD_TOKEN_FILE="${2:?--server-domain-token-file braucht eine Datei / needs a file}"; shift ;;
    --server-domain) SD_HOST="${2:?--server-domain braucht einen Namen / needs a name}"; shift ;;
    --allow-host-shell) echo "Hinweis: --allow-host-shell wird ignoriert (System-Terminal entfernt)." >&2 ;;
    --approval-listen) APPROVAL_LISTEN="${2:?}"; shift ;;
    --approval-origin) APPROVAL_ORIGIN="${2:?}"; shift ;;
    --version) VERSION="${2:?--version braucht X.Y.Z}"; shift ;;
    --lang) LANG_OPT="${2:?--lang de|en}"; shift; pick_lang ;;
    --lang=*) ;;
    --yes|-y) YES=1 ;;
    --dry-run) DRY=1 ;;
    --download-only) DOWNLOAD_ONLY=1 ;;
    --uninstall) UNINSTALL=1 ;;
    --purge-data) PURGE=1 ;;
    --join-token|--join=*) die "Das Token steht in der Beitrittsdatei und gehoert nie auf die Befehlszeile: --join <datei>." "The token is in the join file and never belongs on the command line: --join <file>." ;;
    --server-domain-token|--cloudflare-token) die "Ein Token gehoert nie auf die Befehlszeile (Prozessliste, Shell-Verlauf): --server-domain-token-file <datei> verwenden." "A token never belongs on the command line (process list, shell history): use --server-domain-token-file <file>." ;;
    --tunnel-token|--token) die "Ein Token gehoert nie auf die Befehlszeile (Prozessliste, Shell-Verlauf): --tunnel-token-file <datei> verwenden." "A token never belongs on the command line (process list, shell history): use --tunnel-token-file <file>." ;;
    -h|--help) usage; exit 0 ;;
    *) usage >&2; die "Unbekannte Option: $1" "Unknown option: $1" ;;
  esac
  shift
done

# --------------------------------------------------------------------------
# Eingaben pruefen
# --------------------------------------------------------------------------
if [ "$JOIN" = 1 ]; then
  [ "$UNINSTALL" = 0 ] || die "--join und --uninstall schliessen sich aus." "--join and --uninstall exclude each other."
  { [ "$DOMAIN_GIVEN" = 0 ] && [ -z "$EMAIL" ] && [ -z "$TOKEN_FILE" ] && [ -z "$PANEL_PORT" ] && [ "$ACME_STAGING" = 0 ] && [ -z "$SD_TOKEN_FILE" ] && [ -z "$SD_HOST" ]; } \
    || die "--join (Worker) kennt weder --domain, --email, --ingress/--panel-port/--acme-staging noch --tunnel-token-file: das gehoert zum Hauptserver." "--join (worker) has no --domain, --email, --ingress/--panel-port/--acme-staging or --tunnel-token-file: those belong to the main server."
  [ "$INGRESS" = direct ] || die "--join kennt nur den Direktbetrieb (ein Worker hat keinen Tunnel)." "--join knows direct ingress only (a worker has no tunnel)."
  [ -n "$JOIN_FILE" ] || die "--join braucht die Beitrittsdatei." "--join needs the join file."
  [ -f "$JOIN_FILE" ] && [ ! -L "$JOIN_FILE" ] || die "Beitrittsdatei fehlt, ist kein regulaerer Datei oder ein Link: $JOIN_FILE" "Join file missing, not a regular file, or a link: $JOIN_FILE"
  [ "$(wc -c <"$JOIN_FILE")" -le 16384 ] || die "Beitrittsdatei zu gross (hoechstens 16 KiB): $JOIN_FILE" "Join file too large (16 KiB at most): $JOIN_FILE"
  [ -z "$(find "$JOIN_FILE" -perm /077 2>/dev/null)" ] || warn "Die Beitrittsdatei ist fuer andere lesbar: chmod 600 $JOIN_FILE" "The join file is readable by others: chmod 600 $JOIN_FILE"
  # Vor JEDER Aenderung abbrechen (auch vor apt): Format, Version, Ablauf. Die verbindliche Pruefung (Schluessel, Adressen) macht danach `nexusd join --file`.
  JOIN_RAW="$(tr -d ' \t\r\n' <"$JOIN_FILE")"
  case "$JOIN_RAW" in nxjoin1.*) ;; *) die "Das ist keine Beitrittsdatei (erwartet: eine Zeile nxjoin1.…): neue Datei im Panel erzeugen." "This is not a join file (expected one line nxjoin1.…): create a new file in the panel." ;; esac
  JOIN_JSON="$(printf '%s' "${JOIN_RAW#nxjoin1.}" | tr '_-' '/+' | { cat; printf '===='; } | base64 -d 2>/dev/null || true)"
  [ -n "$JOIN_JSON" ] || die "Die Beitrittsdatei ist beschaedigt (kein gueltiges base64url): neue Datei im Panel erzeugen." "The join file is damaged (not valid base64url): create a new file in the panel."
  case "$JOIN_JSON" in '{"v":1,'*|'{"v": 1,'*) ;; *) die "Falsche Version der Beitrittsdatei: dieses Release versteht nur v1." "Wrong join file version: this release understands v1 only." ;; esac
  JOIN_EXP="$(printf '%s' "$JOIN_JSON" | grep -o '"expiresAt" *: *"[^"]*"' | head -1 | sed 's/.*: *"\(.*\)"/\1/')"
  JOIN_EXP_T="$(date -d "$JOIN_EXP" +%s 2>/dev/null || true)"
  [ -n "$JOIN_EXP_T" ] || die "Die Beitrittsdatei enthaelt keinen gueltigen Ablauf: beschaedigt." "The join file has no valid expiry: damaged."
  [ "$JOIN_EXP_T" -gt "$(( $(date +%s) - 120 ))" ] || die "Die Beitrittsdatei ist abgelaufen ($JOIN_EXP). Es wurde nichts veraendert; neue Datei im Panel erzeugen." "The join file has expired ($JOIN_EXP). Nothing was changed; create a new file in the panel."
  JOIN_ADDR="$(printf '%s' "$JOIN_JSON" | grep -o '"address" *: *"[^"]*"' | head -1 | sed 's/.*: *"\(.*\)"/\1/')"
  JOIN_NAME="$(printf '%s' "$JOIN_JSON" | grep -o '"name" *: *"[^"]*"' | head -1 | sed 's/.*: *"\(.*\)"/\1/')"
  JOIN_PANELS="$(printf '%s' "$JOIN_JSON" | grep -o '"panelAddresses" *: *\[[^]]*\]' | head -1 | sed 's/.*\[\(.*\)\]/\1/' | tr -d '" ')"
  [[ "$JOIN_PANELS" =~ ^[0-9a-fA-F:.]+(,[0-9a-fA-F:.]+)*$ ]] || die "Die Beitrittsdatei nennt keine gueltige Adresse des Hauptservers: beschaedigt." "The join file names no valid address of the main server: damaged."
  [[ "$JOIN_ADDR" =~ ^[0-9a-fA-F:.]+:7701$ || "$JOIN_ADDR" =~ ^\[[0-9a-fA-F:]+\]:7701$ ]] || die "Die Adresse dieses Servers in der Beitrittsdatei ist keine IP-Adresse mit Port 7701." "The address of this server in the join file is not an IP address with port 7701."
fi
case "$INGRESS" in tunnel|direct) ;; *) die "--ingress: tunnel oder direct" "--ingress: tunnel or direct" ;; esac
if [ "$INGRESS" = direct ] && [ -z "$PANEL_PORT" ]; then PANEL_PORT=4200; fi
[ -z "$PANEL_PORT" ] || [ "$INGRESS" = direct ] || die "--panel-port gehoert zu --ingress direct" "--panel-port goes with --ingress direct"
{ [ -z "$PANEL_PORT" ] || { [[ "$PANEL_PORT" =~ ^[0-9]{4,5}$ ]] && [ "$PANEL_PORT" -ge 1024 ] && [ "$PANEL_PORT" -le 65535 ]; }; } || die "--panel-port: Zahl 1024-65535" "--panel-port: number 1024-65535"
[ "$ACME_STAGING" = 0 ] || [ "$INGRESS" = direct ] || die "--acme-staging gehoert zu --ingress direct" "--acme-staging goes with --ingress direct"
PANEL_ORIGIN="https://panel.$DOMAIN${PANEL_PORT:+:$PANEL_PORT}"
[ "$PURGE" = 0 ] || [ "$UNINSTALL" = 1 ] || die "--purge-data gehoert nur zu --uninstall" "--purge-data only goes with --uninstall"
if [ "$UNINSTALL" = 0 ] && [ "$JOIN" = 0 ]; then
  [ -n "$DOMAIN" ] || die "--domain <domain> fehlt (z. B. --domain example.com)" "--domain <domain> is missing (e.g. --domain example.com)"
  [[ "$DOMAIN" =~ ^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$ ]] || die "--domain: Kleinbuchstaben, Ziffern, Bindestriche, Punkte erwartet" "--domain: lowercase letters, digits, hyphens and dots expected"
  [ -z "$EMAIL" ] || [[ "$EMAIL" =~ ^[^@[:space:]\"]+@[^@[:space:]\"]+$ ]] || die "--email: ungueltige Adresse" "--email: invalid address"
  [ -z "$VERSION" ] || [[ "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]+)?$ ]] || die "--version: X.Y.Z erwartet" "--version: X.Y.Z expected"
  if [ -n "$TOKEN_FILE" ]; then
    [ "$INGRESS" = tunnel ] || die "--tunnel-token-file gehoert zu --ingress tunnel" "--tunnel-token-file goes with --ingress tunnel"
    if [ "$DRY" = 0 ] || [ -e "$TOKEN_FILE" ]; then
      [ -f "$TOKEN_FILE" ] && [ -s "$TOKEN_FILE" ] || die "Tunnel-Token-Datei fehlt oder ist leer: $TOKEN_FILE" "tunnel token file missing or empty: $TOKEN_FILE"
      [ -z "$(find "$TOKEN_FILE" -perm /077 2>/dev/null)" ] || warn "Die Token-Datei ist fuer andere lesbar: chmod 600 $TOKEN_FILE" "The token file is readable by others: chmod 600 $TOKEN_FILE"
    fi
  fi
  if [ -n "$SD_HOST" ] && [ -z "$SD_TOKEN_FILE" ]; then die "--server-domain braucht --server-domain-token-file." "--server-domain needs --server-domain-token-file."; fi
  if [ -n "$SD_TOKEN_FILE" ]; then
    [ -n "$SD_HOST" ] || SD_HOST="apps.$DOMAIN"
    [[ "$SD_HOST" =~ ^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$ ]] || die "--server-domain: Kleinbuchstaben, Ziffern, Bindestriche, Punkte erwartet" "--server-domain: lowercase letters, digits, hyphens and dots expected"
    if [ "$DRY" = 0 ] || [ -e "$SD_TOKEN_FILE" ]; then
      { [ -f "$SD_TOKEN_FILE" ] && [ ! -L "$SD_TOKEN_FILE" ] && [ -s "$SD_TOKEN_FILE" ]; } || die "Die Token-Datei fehlt, ist leer oder keine normale Datei (kein Link): $SD_TOKEN_FILE" "The token file is missing, empty or not a regular file (no link): $SD_TOKEN_FILE"
      sd_mode="$(stat -c %a "$SD_TOKEN_FILE")"; sd_owner="$(stat -c %u "$SD_TOKEN_FILE")"
      { [ $(( 8#$sd_mode & 8#177 )) -eq 0 ] && [ "$sd_mode" != 0 ]; } || die "Die Token-Datei muss Modus 0600 oder strenger haben (ist $sd_mode): chmod 600 $SD_TOKEN_FILE" "The token file must have mode 0600 or stricter (is $sd_mode): chmod 600 $SD_TOKEN_FILE"
      { [ "$sd_owner" = 0 ] || { [ "$DRY" = 1 ] && [ "$(id -u)" != 0 ]; }; } || die "Die Token-Datei muss root gehoeren: chown root:root $SD_TOKEN_FILE" "The token file must be owned by root: chown root:root $SD_TOKEN_FILE"
    fi
  fi
  { [ -z "$APPROVAL_LISTEN" ] && [ -z "$APPROVAL_ORIGIN" ]; } || { [ -n "$APPROVAL_LISTEN" ] && [ -n "$APPROVAL_ORIGIN" ]; } || die "--approval-listen und --approval-origin gehoeren zusammen" "--approval-listen and --approval-origin go together"
fi
case "$BASE_URL" in https://*|file://*) ;; *) die "OPENNEXUS_RELEASE_URL muss mit https:// beginnen" "OPENNEXUS_RELEASE_URL must start with https://" ;; esac
BASE_URL="${BASE_URL%/}"
if [ -n "$VERSION" ] && [ "$BASE_URL" = "$DEFAULT_RELEASE_URL" ]; then BASE_URL="https://github.com/${GH_ORG}/${GH_REPO}/releases/download/v${VERSION}"; fi
case "$BASE_URL" in *TODO-ORG*) [ "$DRY" = 1 ] || die "In scripts/install.sh sind GH_ORG/GH_REPO noch nicht gesetzt (oder OPENNEXUS_RELEASE_URL angeben)." "GH_ORG/GH_REPO are not set in scripts/install.sh yet (or set OPENNEXUS_RELEASE_URL)." ;; esac

if [ "$DRY" = 1 ]; then printf '%s\n' "$(t 'TROCKENLAUF: es wird nichts veraendert, nichts geladen.' 'DRY RUN: nothing is changed, nothing is downloaded.')"; fi

# --------------------------------------------------------------------------
# 1. System pruefen
# --------------------------------------------------------------------------
step "System pruefen" "Checking the system"
fatal_or_warn() { # de en
  if [ "$DRY" = 1 ]; then warn "$1" "$2"; else die "$1" "$2"; fi
}
if [ "$(id -u)" != 0 ]; then fatal_or_warn "Als root ausfuehren: sudo bash install.sh ..." "Run as root: sudo bash install.sh ..."; else note "root: ok" "root: ok"; fi
if [ -r /etc/os-release ]; then
  # in a subshell: os-release sets VERSION ("13 (trixie)"), which would replace --version (real VPS, v0.1.3)
  # shellcheck disable=SC1091
  OS_ID="$(. /etc/os-release; printf %s "${ID:-}")"; OS_VER="$(. /etc/os-release; printf %s "${VERSION_ID:-}")"; OS_NAME="$(. /etc/os-release; printf %s "${PRETTY_NAME:-}")"
  if [ "$OS_ID" = debian ] && [ "$OS_VER" = 13 ]; then note "Debian 13: ok" "Debian 13: ok"
  else fatal_or_warn "Nur Debian 13 wird unterstuetzt (gefunden: ${OS_NAME:-unbekannt})." "Only Debian 13 is supported (found: ${OS_NAME:-unknown})."; fi
else fatal_or_warn "/etc/os-release fehlt: kein Debian?" "/etc/os-release missing: not Debian?"; fi
case "$(uname -m)" in
  x86_64) ARCH=amd64 ;; aarch64) ARCH=arm64 ;;
  *) ARCH=amd64; fatal_or_warn "Architektur $(uname -m) wird nicht unterstuetzt (amd64, arm64)." "Architecture $(uname -m) is not supported (amd64, arm64)." ;;
esac
note "Architektur: $ARCH" "Architecture: $ARCH"
[ "$ARCH" = amd64 ] || [ "$UNINSTALL" = 1 ] || fatal_or_warn "Fuer $ARCH gibt es keinen signierten Edge-Caddy (nur linux/amd64, components/edge-caddy/pins.json). Der Edge-Caddy ist Pflicht (kein Rueckfall auf Debians Caddy, HP-01): Installation abgebrochen." "There is no signed edge Caddy for $ARCH (linux/amd64 only, components/edge-caddy/pins.json). The edge Caddy is mandatory (no fallback to Debian's Caddy, HP-01): installation aborted."
ram_mb="$(awk '/^MemTotal:/ {print int($2/1024)}' /proc/meminfo 2>/dev/null || echo 0)"
if [ "$ram_mb" -lt "$MIN_RAM_MB" ]; then fatal_or_warn "Arbeitsspeicher ${ram_mb} MB: mindestens ${MIN_RAM_MB} MB (empfohlen ${REC_RAM_MB} MB)." "Memory ${ram_mb} MB: need at least ${MIN_RAM_MB} MB (recommended ${REC_RAM_MB} MB)."
elif [ "$ram_mb" -lt "$REC_RAM_MB" ]; then warn "Arbeitsspeicher ${ram_mb} MB: unter der Empfehlung (${REC_RAM_MB} MB), kein Swap-Puffer fuer viele Zellen." "Memory ${ram_mb} MB: below the recommended ${REC_RAM_MB} MB; little headroom for many cells."
else note "Arbeitsspeicher: ${ram_mb} MB" "Memory: ${ram_mb} MB"; fi
mkdir -p "$STATE_DIR" 2>/dev/null || true
disk_dir="$STATE_DIR"; [ -d "$disk_dir" ] || disk_dir=/var
disk_gb="$(df -Pk "$disk_dir" 2>/dev/null | awk 'NR==2 {print int($4/1024/1024)}' || echo 0)"
if [ "${disk_gb:-0}" -lt "$MIN_DISK_GB" ]; then fatal_or_warn "Freier Platz unter $disk_dir: ${disk_gb:-0} GB, mindestens ${MIN_DISK_GB} GB (Zellen-Pool, Panel)." "Free space under $disk_dir: ${disk_gb:-0} GB, need at least ${MIN_DISK_GB} GB (cell pool, panel)."; else note "Platz unter $disk_dir: ${disk_gb} GB" "Space under $disk_dir: ${disk_gb} GB"; fi
virt="$(systemd-detect-virt 2>/dev/null || true)"
case "$virt" in
  lxc|lxc-libvirt|openvz|docker|podman|systemd-nspawn|wsl|proot) fatal_or_warn "Laeuft in einem Container ($virt): Incus braucht eine VM oder echte Hardware." "Running inside a container ($virt): Incus needs a VM or bare metal." ;;
  none) note "Virtualisierung: echte Hardware" "Virtualisation: bare metal" ;;
  "") note "Virtualisierung: unbekannt" "Virtualisation: unknown" ;;
  *) note "Virtualisierung: $virt (VM, ok)" "Virtualisation: $virt (VM, ok)" ;;
esac
[ -d /run/systemd/system ] || fatal_or_warn "systemd laeuft nicht (PID 1)." "systemd is not running (PID 1)."
if [ "$UNINSTALL" = 0 ] && [ "$DOMAIN" != "" ]; then
  if have getent && [ "$DRY" = 0 ]; then getent hosts "$DOMAIN" >/dev/null 2>&1 || warn "Die Domain $DOMAIN loest (noch) nicht auf: DNS spaeter setzen." "The domain $DOMAIN does not resolve (yet): set DNS later."; fi
fi

# --------------------------------------------------------------------------
# Rueckbau
# --------------------------------------------------------------------------
if [ "$UNINSTALL" = 1 ]; then
  step "Rueckbau (scripts/host-uninstall.sh)" "Uninstall (scripts/host-uninstall.sh)"
  UN="$INSTALL_ROOT/current/scripts/host-uninstall.sh"
  if [ "$DRY" = 1 ]; then plan "bash $UN$([ "$PURGE" = 1 ] && echo ' --purge-data --yes')"; note "Zellen und Daten bleiben, ausser mit --purge-data." "Cells and data stay unless --purge-data is given."; exit 0; fi
  [ -f "$UN" ] || die "$UN fehlt: kein OpenNexus-Release installiert." "$UN missing: no OpenNexus release installed."
  if [ "$PURGE" = 1 ] && [ "$YES" = 0 ]; then
    [ -r /dev/tty ] || die "--purge-data loescht ALLE Zellen und Daten: zusaetzlich --yes angeben." "--purge-data deletes ALL cells and data: add --yes."
    printf '%s ' "$(t 'ALLE Zellen und Daten unwiderruflich loeschen? Zum Bestaetigen "LOESCHEN" tippen:' 'Irrevocably delete ALL cells and data? Type "DELETE" to confirm:')" >/dev/tty
    read -r ans </dev/tty; [ "$ans" = LOESCHEN ] || [ "$ans" = DELETE ] || die "Abgebrochen." "Aborted."
  fi
  if [ "$PURGE" = 1 ]; then bash "$UN" --purge-data --yes; else bash "$UN"; fi
  note "Fertig. $INSTALL_ROOT bleibt liegen (rm -rf $INSTALL_ROOT zum Entfernen)." "Done. $INSTALL_ROOT stays (rm -rf $INSTALL_ROOT to remove it)."
  exit 0
fi

# --------------------------------------------------------------------------
# 1b. Tunnel-Altlast (read-only, auch im Trockenlauf): ein Host mit eingerichtetem cloudflared darf nicht mit --ingress direct aktualisiert werden.
# host-setup.sh bricht in diesem Zustand erst nach dem Umschalten von `current` ab; deshalb schon hier, bevor irgendetwas geladen wird.
# --------------------------------------------------------------------------
CF_DIR="${OPENNEXUS_CF_DIR:-/etc/cloudflared}"
tunnel_leftover_check() {
  [ "$JOIN" = 1 ] || [ "$INGRESS" = direct ] || return 0
  local found=""
  if [ -e "$CF_DIR/token" ]; then found="$CF_DIR/token"
  elif have systemctl && systemctl is-enabled cloudflared.service >/dev/null 2>&1; then found="cloudflared.service"; fi
  if [ -n "$found" ]; then
    die "Auf diesem Host ist cloudflared eingerichtet ($found), du verlangst aber --ingress direct. Es wurde nichts veraendert. Entweder mit --ingress tunnel erneut ausfuehren (Tunnel laeuft unveraendert weiter) oder den Tunnel zuerst bewusst abbauen (systemctl disable --now cloudflared; rm $CF_DIR/token), siehe docs/betrieb/installation.md (Umstieg Tunnel -> direkt)." \
        "cloudflared is set up on this host ($found), but you asked for --ingress direct. Nothing was changed. Either run again with --ingress tunnel (the tunnel keeps running unchanged) or take the tunnel down on purpose first (systemctl disable --now cloudflared; rm $CF_DIR/token), see docs/betrieb/installation.md (switching tunnel -> direct)."
  fi
  if [ -d "$CF_DIR" ] && [ ! -x "$CF_DIR" ]; then
    note "Tunnel-Altlast: $CF_DIR ist nicht lesbar (kein root): Token-Datei nicht geprueft, nur die systemd-Einheit." "Leftover tunnel: $CF_DIR is not readable (not root): token file not checked, only the systemd unit."
  elif ! have systemctl; then
    note "Tunnel-Altlast: systemctl fehlt, nur die Token-Datei geprueft." "Leftover tunnel: systemctl missing, only the token file was checked."
  else
    note "Tunnel-Altlast: keine (keine Token-Datei, Tunnel-Dienst nicht aktiviert)" "Leftover tunnel: none (no token file, tunnel service not enabled)"
  fi
}
step "Tunnel-Altlast pruefen" "Checking for a leftover tunnel"
tunnel_leftover_check

# Argumente fuer host-setup.sh (gemeinsam fuer den Preflight --check-only vor dem Umschalten und den echten Lauf)
build_hs_args() { # <edge-caddy> <edge-caddy-pubkey>
  if [ "$JOIN" = 1 ]; then
    # Worker (ADR-0029): kein Schluessel der Control Plane von hier (er steht in der Beitrittsdatei), kein Relay, kein p-panel, kein Tunnel
    HS_ARGS=(--worker --worker-from "$JOIN_PANELS" --ingress direct)
  else
    HS_ARGS=(--trust-key "$CP_DIR/nexusd-client.pub" --login-origin "$PANEL_ORIGIN" --ingress "$INGRESS")
  fi
  # Signierter Edge-Caddy (HP-01): Pflicht, nexusd prueft Signatur und Hash; ohne ihn gibt es kein p-edge (kein Rueckfall auf Debians Caddy)
  HS_ARGS+=(--edge-caddy "$1" --edge-caddy-pubkey "$2")
  [ -z "$APPROVAL_LISTEN" ] || HS_ARGS+=(--approval-listen "$APPROVAL_LISTEN" --approval-origin "$APPROVAL_ORIGIN")
}

# Umschalten von `current` rueckgaengig machen, wenn danach etwas scheitert (host-setup.sh, Panel-Schritt): sonst zeigt `current` auf ein
# Release, dessen Einrichtung nicht fertig wurde. Ein zweiter Lauf des Installers macht dort weiter (idempotent).
PREV_TARGET=""; SWITCHED=0; WORK=""
on_exit() {
  local rc=$?
  if [ "$rc" != 0 ] && [ "$SWITCHED" = 1 ]; then
    if [ -n "$PREV_TARGET" ] && { [ -e "$PREV_TARGET" ] || [ -e "$INSTALL_ROOT/$PREV_TARGET" ]; }; then
      ln -sfn "$PREV_TARGET" "$INSTALL_ROOT/current.new" && mv -T "$INSTALL_ROOT/current.new" "$INSTALL_ROOT/current" \
        && printf '\n%s\n' "$(t "WIEDERHERGESTELLT: $INSTALL_ROOT/current zeigt wieder auf das vorherige Release ($PREV_TARGET), weil ein Schritt nach dem Umschalten fehlgeschlagen ist. host-setup.sh kann teilweise gelaufen sein; nach Behebung der Ursache den Installer erneut ausfuehren (er macht weiter)." "RESTORED: $INSTALL_ROOT/current points to the previous release ($PREV_TARGET) again because a step after the switch failed. host-setup.sh may have run partially; fix the cause and run the installer again (it continues).")" >&2 \
        || printf '\n%s\n' "$(t "FEHLER: $INSTALL_ROOT/current konnte nicht auf $PREV_TARGET zurueckgesetzt werden: von Hand: ln -sfn $PREV_TARGET $INSTALL_ROOT/current" "ERROR: could not restore $INSTALL_ROOT/current to $PREV_TARGET: by hand: ln -sfn $PREV_TARGET $INSTALL_ROOT/current")" >&2
    else
      printf '\n%s\n' "$(t "HINWEIS: $INSTALL_ROOT/current zeigt auf das neue Release; es gab kein vorheriges (Erstinstallation), nichts zurueckzusetzen. Nach Behebung der Ursache den Installer erneut ausfuehren." "NOTE: $INSTALL_ROOT/current points to the new release; there was no previous one (first install), nothing to restore. Fix the cause and run the installer again.")" >&2
    fi
  fi
  [ -z "$WORK" ] || rm -rf "$WORK"
}

# --------------------------------------------------------------------------
# 2. Plan, Rueckfrage
# --------------------------------------------------------------------------
step "Plan" "Plan"
if [ "$JOIN" = 1 ]; then
cat <<EOF
    $(t 'Release-Quelle' 'Release source')   $BASE_URL
    $(t 'Modus' 'Mode')             $(t 'Worker: diesen Server an eine Control Plane anschliessen (ADR-0029)' 'worker: join this server to a control plane (ADR-0029)')
    $(t 'Server' 'Server')           ${JOIN_NAME:-?}  ($(t 'Adresse' 'address') $JOIN_ADDR)
    $(t 'Hauptserver' 'Main server')      $JOIN_PANELS  ($(t 'darf Port 7701 erreichen' 'may reach port 7701'))
    $(t 'Beitrittsdatei' 'Join file')    $JOIN_FILE  ($(t 'Ablauf' 'expires') $JOIN_EXP)
    $(t 'Zielordner' 'Target dir')      $INSTALL_ROOT/releases/<version>  ->  $INSTALL_ROOT/current
EOF
else
cat <<EOF
    $(t 'Release-Quelle' 'Release source')   $BASE_URL
    $(t 'Domain' 'Domain')           $DOMAIN  (Panel: $PANEL_ORIGIN)
    $(t 'Zugang' 'Ingress')          $INGRESS$([ -n "$TOKEN_FILE" ] && printf ' (%s)' "$(t 'Token aus Datei' 'token from file')")
    $(t 'Betreiber' 'Operator')        ${EMAIL:-$(t '(nicht angegeben; bei Erstinstallation Pflicht)' '(not given; required for a first install)')}
    $(t 'Zielordner' 'Target dir')      $INSTALL_ROOT/releases/<version>  ->  $INSTALL_ROOT/current
EOF
fi
if [ "$YES" = 0 ] && [ "$DRY" = 0 ]; then
  if [ -r /dev/tty ]; then
    printf '%s ' "$(t 'Fortfahren? [j/N]' 'Continue? [y/N]')" >/dev/tty
    read -r ans </dev/tty || ans=n
    case "$ans" in j|J|y|Y|ja|yes) ;; *) die "Abgebrochen." "Aborted." ;; esac
  else
    die "Keine Eingabe moeglich (kein Terminal): --yes angeben." "No terminal for a question: add --yes."
  fi
fi

# --------------------------------------------------------------------------
# 3. Abhaengigkeiten
# --------------------------------------------------------------------------
step "Abhaengigkeiten (apt)" "Dependencies (apt)"
DEPS="curl ca-certificates openssh-client jq openssl tar gzip coreutils gnupg"
if [ "$DRY" = 1 ]; then plan "apt-get install -y -q --no-install-recommends $DEPS"
else
  missing=""; for p in curl ssh-keygen jq openssl tar gzip sha256sum gpg; do have "$p" || missing=1; done
  [ -d /etc/ssl/certs ] || missing=1
  if [ -n "$missing" ]; then
    export DEBIAN_FRONTEND=noninteractive
    run apt-get update -q
    # shellcheck disable=SC2086
    run apt-get install -y -q --no-install-recommends $DEPS
  else note "alles vorhanden" "all present"; fi
fi

# --------------------------------------------------------------------------
# 4. Herunterladen und pruefen (Signatur ZUERST, dann Hashes)
# --------------------------------------------------------------------------
step "Release herunterladen und pruefen" "Downloading and verifying the release"
if [ "$DRY" = 1 ]; then
  plan "curl $BASE_URL/SHA256SUMS  +  SHA256SUMS.sig$([ -z "$RELEASE_PQ_PUBKEY" ] || printf '  +  SHA256SUMS.mldsa.sig')"
  [ -z "$RELEASE_PQ_PUBKEY" ] || plan "openssl pkeyutl -verify -rawin (ML-DSA-65, $(t 'Schluessel in install.sh eingebettet; beide Signaturen Pflicht' 'key embedded in install.sh; both signatures mandatory'))"
  plan "ssh-keygen -Y verify -n $RELEASE_NAMESPACE (Schluessel in install.sh eingebettet / key embedded in install.sh)  $([ -z "$RELEASE_PUBKEY" ] && t '(ACHTUNG: RELEASE_PUBKEY ist noch leer: echte Installation wird abgelehnt)' '(NOTE: RELEASE_PUBKEY is still empty: a real install is refused)')"
  plan "curl opennexus-host-<version>-linux-$ARCH.tar.gz, opennexus-panel-<version>.tar.gz(+.entry.json, .entry.json.sig), store-pubkey.pem, update-feed-pubkey.pem"
  plan "$(t 'curl opennexus-edge-caddy-<version>-linux-amd64 (+.entry.json, .entry.json.sig): signierter Edge-Caddy, PFLICHT (fehlt er im Release, bricht die Installation ab)' 'curl opennexus-edge-caddy-<version>-linux-amd64 (+.entry.json, .entry.json.sig): signed edge Caddy, MANDATORY (installation aborts if the release lacks it)')"
  plan "sha256sum -c  (jede Datei gegen die signierte SHA256SUMS / every file against the signed SHA256SUMS)"
else
  [ -n "$RELEASE_PUBKEY" ] || die "Dieser Installer hat keinen eingebetteten Release-Schluessel (RELEASE_PUBKEY leer): er kann nichts pruefen und installiert deshalb nichts. docs/betrieb/release-signieren.md" "This installer has no embedded release key (RELEASE_PUBKEY empty): it cannot verify anything and therefore installs nothing. docs/betrieb/release-signieren.md"
  WORK="$(mktemp -d /var/tmp/opennexus-install.XXXXXX)"; chmod 700 "$WORK"
  trap on_exit EXIT
  fetch() { # datei
    curl -fsSL --proto '=https,file' --tlsv1.3 --retry 3 --connect-timeout 20 --max-time 1800 -o "$WORK/$1" "$BASE_URL/$1" || die "Download fehlgeschlagen: $BASE_URL/$1" "Download failed: $BASE_URL/$1"
  }
  fetch SHA256SUMS; fetch SHA256SUMS.sig
  printf '%s namespaces="%s" %s\n' "$RELEASE_SIGNER" "$RELEASE_NAMESPACE" "$RELEASE_PUBKEY" >"$WORK/allowed_signers"
  ssh-keygen -Y verify -f "$WORK/allowed_signers" -I "$RELEASE_SIGNER" -n "$RELEASE_NAMESPACE" -s "$WORK/SHA256SUMS.sig" <"$WORK/SHA256SUMS" >/dev/null 2>&1 \
    || die "SIGNATUR UNGUELTIG: SHA256SUMS ist nicht mit dem Release-Schluessel signiert. Es wird nichts installiert." "INVALID SIGNATURE: SHA256SUMS is not signed with the release key. Nothing is installed."
  if [ -n "$RELEASE_PQ_PUBKEY" ]; then
    [[ "$RELEASE_PQ_PUBKEY" =~ ^MIIHsjALBglghkgBZQMEAxIDggehA[A-Za-z0-9+/]{2603}$ ]] || die "RELEASE_PQ_PUBKEY ist kein ML-DSA-65-Schluessel (SPKI, Base64, eine Zeile)." "RELEASE_PQ_PUBKEY is not an ML-DSA-65 key (SPKI, base64, one line)."
    openssl list -signature-algorithms 2>/dev/null | grep -qi 'ML-DSA-65' || die "openssl $(openssl version 2>/dev/null | cut -d' ' -f2) kann ML-DSA-65 nicht pruefen (OpenSSL >= 3.5 noetig, Debian 13). Es wird nichts installiert." "openssl $(openssl version 2>/dev/null | cut -d' ' -f2) cannot verify ML-DSA-65 (OpenSSL >= 3.5 required, Debian 13). Nothing is installed."
    { echo '-----BEGIN PUBLIC KEY-----'; fold -w 64 <<<"$RELEASE_PQ_PUBKEY"; echo '-----END PUBLIC KEY-----'; } >"$WORK/release-mldsa.pub"
    fetch SHA256SUMS.mldsa.sig
    openssl pkeyutl -verify -pubin -inkey "$WORK/release-mldsa.pub" -rawin -in "$WORK/SHA256SUMS" -sigfile "$WORK/SHA256SUMS.mldsa.sig" >/dev/null 2>&1 \
      || die "SIGNATUR UNGUELTIG: die ML-DSA-65-Signatur von SHA256SUMS fehlt oder passt nicht zum Release-Schluessel. Es wird nichts installiert." "INVALID SIGNATURE: the ML-DSA-65 signature of SHA256SUMS is missing or does not match the release key. Nothing is installed."
    note "Signaturen der Pruefsummen: Ed25519 und ML-DSA-65 gueltig" "Signatures of the checksums: Ed25519 and ML-DSA-65 valid"
  else
    note "Signatur der Pruefsummen: gueltig (nur Ed25519: dieser Installer hat noch keinen ML-DSA-65-Schluessel)" "Signature of the checksums: valid (Ed25519 only: this installer has no ML-DSA-65 key yet)"
  fi
  HOST_TGZ="$(awk '{print $2}' "$WORK/SHA256SUMS" | grep -E "^opennexus-host-[0-9][^/ ]*-linux-$ARCH\.tar\.gz$" | head -1 || true)"
  [ -n "$HOST_TGZ" ] || die "Kein Host-Bundle fuer $ARCH im Release." "No host bundle for $ARCH in the release."
  REL_VERSION="${HOST_TGZ#opennexus-host-}"; REL_VERSION="${REL_VERSION%-linux-$ARCH.tar.gz}"
  [ -z "$VERSION" ] || [ "$VERSION" = "$REL_VERSION" ] || die "Release hat die Version $REL_VERSION, verlangt war $VERSION." "Release is version $REL_VERSION, $VERSION was requested."
  files="$HOST_TGZ"
  PANEL_TGZ="opennexus-panel-$REL_VERSION.tar.gz"
  if [ "$JOIN" = 1 ]; then HAVE_PANEL=0   # ein Worker hat kein Panel (ADR-0029)
  elif awk '{print $2}' "$WORK/SHA256SUMS" | grep -qx "$PANEL_TGZ"; then files="$files $PANEL_TGZ ${PANEL_TGZ%.tar.gz}.entry.json ${PANEL_TGZ%.tar.gz}.entry.json.sig store-pubkey.pem"; HAVE_PANEL=1
    # HP-08: zweite Signatur des Eintrags (ML-DSA-65), falls das Release sie hat; Pflicht wird sie durch den Store-Schluesselsatz
    ! awk -v f="${PANEL_TGZ%.tar.gz}.entry.json.mldsa.sig" '$2 == f {found=1} END {exit !found}' "$WORK/SHA256SUMS" || files="$files ${PANEL_TGZ%.tar.gz}.entry.json.mldsa.sig"
  else HAVE_PANEL=0; warn "Release ohne Panel (nur Test)." "Release without panel (test only)."; fi
  # Signierter Edge-Caddy (HP-01): Pflicht. Binary, signierter Eintrag und der Store-Schluessel kommen ueber die signierte SHA256SUMS;
  # host-setup.sh prueft zusaetzlich die Ed25519-Signatur des Eintrags und den Hash des Binaries, nexusd bei jedem Start erneut.
  EDGE_BIN="opennexus-edge-caddy-$REL_VERSION-linux-amd64"
  awk -v f="$EDGE_BIN" '$2 == f {found=1} END {exit !found}' "$WORK/SHA256SUMS" \
    || die "Dieses Release enthaelt keinen signierten Edge-Caddy ($EDGE_BIN). Er ist Pflicht (kein Rueckfall auf Debians Caddy: ohne ihn gaebe es weder hybriden TLS-Schluesselaustausch noch WAF). Ein Release ab der Aufnahme des Edge-Caddys verwenden." "This release contains no signed edge Caddy ($EDGE_BIN). It is mandatory (no fallback to Debian's Caddy: without it there would be neither hybrid TLS key exchange nor a WAF). Use a release that ships the edge Caddy."
  files="$files $EDGE_BIN $EDGE_BIN.entry.json $EDGE_BIN.entry.json.sig"
  ! awk -v f="$EDGE_BIN.entry.json.mldsa.sig" '$2 == f {found=1} END {exit !found}' "$WORK/SHA256SUMS" || files="$files $EDGE_BIN.entry.json.mldsa.sig"
  case " $files " in *" store-pubkey.pem "*) ;; *) files="$files store-pubkey.pem" ;; esac
  # oeffentlicher Feed-Schluessel (Update-Feed, Schwachstellen-Feed): nur in Releases ab der Feed-Einfuehrung; dann ueber die Signatur geprueft
  HAVE_FEEDKEY=0
  if awk '$2 == "update-feed-pubkey.pem" {found=1} END {exit !found}' "$WORK/SHA256SUMS"; then files="$files update-feed-pubkey.pem"; HAVE_FEEDKEY=1
  else warn "Release ohne update-feed-pubkey.pem: kein Update-Feed fuer das Panel (mit einem neueren Release erneut ausfuehren)." "Release without update-feed-pubkey.pem: no update feed for the panel (run again with a newer release)."; fi
  for f in $files; do
    awk -v f="$f" '$2 == f {found=1} END {exit !found}' "$WORK/SHA256SUMS" || die "$f steht nicht in der signierten SHA256SUMS." "$f is not in the signed SHA256SUMS."
    fetch "$f"
  done
  ( cd "$WORK" && for f in $files; do grep -E "^[0-9a-f]{64}  \*?$f\$" SHA256SUMS; done | sha256sum -c --quiet - ) \
    || die "PRUEFSUMME STIMMT NICHT: eine Datei wurde veraendert oder beschaedigt. Es wird nichts installiert." "CHECKSUM MISMATCH: a file was changed or damaged. Nothing is installed."
  note "Release $REL_VERSION: SHA-256 und Signatur ok" "Release $REL_VERSION: SHA-256 and signature ok"
fi

# --------------------------------------------------------------------------
# 5. Entpacken (neben dem alten Release, dann umschalten)
# --------------------------------------------------------------------------
step "Release ablegen ($INSTALL_ROOT)" "Placing the release ($INSTALL_ROOT)"
if [ "$DRY" = 1 ]; then
  plan "tar -xzf opennexus-host-<version>-linux-$ARCH.tar.gz  ->  $INSTALL_ROOT/releases/<version>"
  plan "bash $INSTALL_ROOT/releases/<version>/scripts/host-setup.sh --check-only ...   # $(t 'Preflight: Voraussetzungen des NEUEN Releases pruefen, BEVOR current umgeschaltet wird' 'preflight: check the NEW release preconditions BEFORE current is switched')"
  plan "ln -sfn $INSTALL_ROOT/releases/<version> $INSTALL_ROOT/current   # $(t 'schlaegt danach host-setup.sh oder der Panel-Schritt fehl, wird current auf das vorherige Release zurueckgesetzt' 'if host-setup.sh or the panel step fails afterwards, current is restored to the previous release')"
  plan "install opennexus-edge-caddy-<version>-linux-amd64 (+Eintrag, Signatur, store-pubkey.pem) -> $INSTALL_ROOT/edge/"
  REL_VERSION="<version>"; HAVE_PANEL=1; HAVE_FEEDKEY=1
else
  REL_DIR="$INSTALL_ROOT/releases/$REL_VERSION"
  run install -d -m 0755 "$INSTALL_ROOT/releases"
  if [ -d "$REL_DIR" ]; then note "Version $REL_VERSION ist schon abgelegt" "Version $REL_VERSION is already in place"
  else
    run mkdir "$REL_DIR.new"
    run tar -xzf "$WORK/$HOST_TGZ" -C "$REL_DIR.new" --strip-components=1 --no-same-owner
    run mv -T "$REL_DIR.new" "$REL_DIR"
  fi
  # Preflight: die Voraussetzungen des NEUEN host-setup.sh pruefen, BEVOR `current` umgeschaltet wird (v0.1.22 -> v0.1.25: der Lauf brach nach dem
  # Umschalten ab und liess den Host auf einem halb eingerichteten Release zurueck). Aendert nichts.
  [ "$JOIN" = 1 ] || run bash "$REL_DIR/scripts/install-panel.sh" keygen   # Schluessel der Control Plane (ueberschreibt nie vorhandene): host-setup prueft --trust-key
  build_hs_args "$WORK/$EDGE_BIN" "$WORK/store-pubkey.pem"
  note "Preflight: host-setup.sh --check-only (current bleibt unveraendert)" "Preflight: host-setup.sh --check-only (current stays unchanged)"
  bash "$REL_DIR/scripts/host-setup.sh" --check-only "${HS_ARGS[@]}" \
    || die "Preflight fehlgeschlagen (siehe oben): $INSTALL_ROOT/current wurde NICHT umgeschaltet, der Host laeuft unveraendert weiter. Ursache beheben und erneut ausfuehren." "Preflight failed (see above): $INSTALL_ROOT/current was NOT switched, the host keeps running unchanged. Fix the cause and run again."
  PREV_TARGET="$(readlink "$INSTALL_ROOT/current" 2>/dev/null || true)"
  run ln -sfn "$REL_DIR" "$INSTALL_ROOT/current.new"
  run mv -T "$INSTALL_ROOT/current.new" "$INSTALL_ROOT/current"
  SWITCHED=1
  run install -d -m 0755 "$INSTALL_ROOT/edge"
  run install -m 0755 "$WORK/$EDGE_BIN" "$INSTALL_ROOT/edge/caddy"
  run install -m 0644 "$WORK/$EDGE_BIN.entry.json" "$INSTALL_ROOT/edge/caddy.entry.json"
  run install -m 0644 "$WORK/$EDGE_BIN.entry.json.sig" "$INSTALL_ROOT/edge/caddy.entry.json.sig"
  if [ -f "$WORK/$EDGE_BIN.entry.json.mldsa.sig" ]; then run install -m 0644 "$WORK/$EDGE_BIN.entry.json.mldsa.sig" "$INSTALL_ROOT/edge/caddy.entry.json.mldsa.sig"
  else run rm -f "$INSTALL_ROOT/edge/caddy.entry.json.mldsa.sig"; fi
  run install -m 0644 "$WORK/store-pubkey.pem" "$INSTALL_ROOT/edge/store-pubkey.pem"
  if [ "$HAVE_PANEL" = 1 ]; then
    run install -d -m 0755 "$INSTALL_ROOT/panel"
    for f in "$PANEL_TGZ" "${PANEL_TGZ%.tar.gz}.entry.json" "${PANEL_TGZ%.tar.gz}.entry.json.sig" store-pubkey.pem; do run install -m 0644 "$WORK/$f" "$INSTALL_ROOT/panel/$f"; done
    [ ! -f "$WORK/${PANEL_TGZ%.tar.gz}.entry.json.mldsa.sig" ] || run install -m 0644 "$WORK/${PANEL_TGZ%.tar.gz}.entry.json.mldsa.sig" "$INSTALL_ROOT/panel/${PANEL_TGZ%.tar.gz}.entry.json.mldsa.sig"
    [ "$HAVE_FEEDKEY" = 0 ] || run install -m 0644 "$WORK/update-feed-pubkey.pem" "$INSTALL_ROOT/panel/update-feed-pubkey.pem"
  fi
  # nur die letzten 3 Versionen behalten
  # shellcheck disable=SC2012
  { ls -1dt "$INSTALL_ROOT"/releases/*/ 2>/dev/null || true; } | tail -n +4 | while read -r old; do [ "$(readlink -f "$INSTALL_ROOT/current")" = "$(readlink -f "$old")" ] || rm -rf "$old"; done
  if [ "$DOWNLOAD_ONLY" = 1 ]; then note "--download-only: fertig, $REL_DIR" "--download-only: done, $REL_DIR"; exit 0; fi
fi
SC="$INSTALL_ROOT/current/scripts"
PANEL_DIR="$INSTALL_ROOT/panel"

# --------------------------------------------------------------------------
# 6. Host einrichten (Incus, Firewall, nexusd, cloudflared, Autostart)
# --------------------------------------------------------------------------
step "Host einrichten (scripts/host-setup.sh)" "Setting up the host (scripts/host-setup.sh)"
build_hs_args "$INSTALL_ROOT/edge/caddy" "$INSTALL_ROOT/edge/store-pubkey.pem"
HS=(bash "$SC/host-setup.sh" "${HS_ARGS[@]}")
# direct: 80/443/Panel-Port brauchen KEINE Regel im Host-Eingang: nexusd leitet sie per DNAT (prerouting, Tabelle inet opennexus_ports) an p-edge,
# die Pakete erreichen den Eingangshaken des Hosts nie (contracts/nexusd-ops.md, node.ports.set); auf dem Host lauscht dort nichts.
if [ "$JOIN" = 1 ]; then :
elif [ "$DRY" = 1 ]; then
  plan "bash $SC/install-panel.sh keygen   # $(t 'Schluessel der Control Plane (ueberschreibt nie vorhandene)' 'control plane keys (never overwrites existing ones)')"
else
  run bash "$SC/install-panel.sh" keygen
fi
run "${HS[@]}"
if [ "$DRY" = 0 ] && [ "$JOIN" = 0 ]; then
  units="nexusd.service incus.socket opennexus-cell-firewall.service opennexus-host-firewall.service"; [ "$INGRESS" != tunnel ] || units="$units cloudflared.service"
  for u in $units; do
    systemctl is-enabled "$u" >/dev/null 2>&1 || warn "$u ist nicht fuer den Start aktiviert" "$u is not enabled at boot"
  done
  sock_ok=0; for _ in $(seq 1 30); do [ -S /run/nexusd/nexusd.sock ] && { sock_ok=1; break; }; sleep 1; done
  [ "$sock_ok" = 1 ] || die "nexusd-Socket erscheint nicht (journalctl -u nexusd)." "nexusd socket does not appear (journalctl -u nexusd)."
fi

# --------------------------------------------------------------------------
# 6b. Worker: Beitrittsdatei anwenden (nexusd join --file), nexusd starten, Fingerabdruecke zeigen (ADR-0029)
# --------------------------------------------------------------------------
if [ "$JOIN" = 1 ]; then
  step "Beitrittsdatei anwenden (nexusd join --file)" "Applying the join file (nexusd join --file)"
  NXD="/usr/local/libexec/opennexus/nexusd"; NXD_STATE="$STATE_DIR/nexusd"
  JOIN_CMD=("$NXD" join --file "$JOIN_FILE" --state-dir "$NXD_STATE" --trusted-keys "$NXD_STATE/trusted-keys.pem" --peer-tls "$NXD_STATE/peer-tls.pem")
  if [ "$DRY" = 1 ]; then
    plan "${JOIN_CMD[*]}   # $(t 'prueft Datei, erzeugt die Identitaet, schreibt trusted-keys.pem und peer-tls.pem, loescht das Token aus der Datei; keine Netzverbindung' 'checks the file, creates the identity, writes trusted-keys.pem and peer-tls.pem, removes the token from the file; no network connection')"
    plan "systemctl restart nexusd.service   # nexusd --mode worker: mTLS 1.3, nur X25519MLKEM768, Port 7701 nur fuer $JOIN_PANELS"
    printf '\n%s\n' "$(t 'TROCKENLAUF beendet: nichts wurde veraendert. Zum Anschliessen denselben Befehl ohne --dry-run ausfuehren.' 'DRY RUN finished: nothing was changed. To join, run the same command without --dry-run.')"
    exit 0
  fi
  JOIN_OUT="$WORK/join.out"; : >"$JOIN_OUT"; chmod 600 "$JOIN_OUT"
  "${JOIN_CMD[@]}" 2>&1 | tee "$JOIN_OUT"
  [ "${PIPESTATUS[0]}" = 0 ] || die "nexusd join ist fehlgeschlagen (siehe oben). Es wurde nichts Unumkehrbares angeschlossen; neue Beitrittsdatei im Panel erzeugen." "nexusd join failed (see above). Nothing irreversible was joined; create a new join file in the panel."
  run systemctl restart nexusd.service
  lis=0; for _ in $(seq 1 30); do ss -H -ltn "sport = :7701" 2>/dev/null | grep -q . && { lis=1; break; }; sleep 1; done
  [ "$lis" = 1 ] || warn "nexusd lauscht noch nicht auf Port 7701 (journalctl -u nexusd)." "nexusd does not listen on port 7701 yet (journalctl -u nexusd)."
  FP_NODE="$(sed -n 's/^fingerprint of THIS server: *//p' "$JOIN_OUT" | head -1)"
  FP_PANEL="$(sed -n 's/^fingerprint of the panel: *//p' "$JOIN_OUT" | head -1)"
  cat <<EOF

==========================================================================
 OpenNexus OS ${REL_VERSION} - $(t 'Server beigetreten (noch NICHT aufgenommen)' 'server joined (NOT admitted yet)')
==========================================================================
 $(t 'Fingerabdruck DIESES Servers:' 'Fingerprint of THIS server:')

     ${FP_NODE:-?}

 $(t 'Fingerabdruck der Control Plane:' 'Fingerprint of the control plane:')  ${FP_PANEL:-?}

 $(t 'Naechster Schritt im Panel: der Assistent "Server verbinden" erreicht den Server und zeigt den Fingerabdruck.' 'Next step in the panel: the "Connect server" wizard reaches this server and shows the fingerprint.')
 $(t 'Vergleiche ihn mit der ersten Zeile oben, bevor du aufnimmst (Freigabe mit Passkey). Stimmt er nicht: NICHT aufnehmen, Server neu aufsetzen.' 'Compare it with the first line above before you admit (approval with a passkey). If it differs: do NOT admit, reinstall the server.')
 $(t 'Port 7701 muss vom Hauptserver' 'Port 7701 must be reachable from the main server') ($JOIN_PANELS) $(t 'erreichbar sein (auch in der Firewall deines Anbieters).' '(also in your provider firewall).')
 $(t 'Zerstoerende Aktionen auf diesem Server braucht einen Genehmiger HIER:' 'Destructive actions on this server need an approver HERE:')  nexusd approver add ...  ($(t 'docs/handbuch/admin/server-verbinden.md' 'docs/handbuch/admin/server-verbinden.md'))
EOF
  if grep -q 'TOKEN_REMOVED=false\|could not be removed' "$JOIN_OUT"; then warn "Das Token konnte nicht aus der Datei entfernt werden: Datei loeschen (shred -u $JOIN_FILE)." "The token could not be removed from the file: delete it (shred -u $JOIN_FILE)."; fi
  exit 0
fi

# --------------------------------------------------------------------------
# 7. Panel in p-panel (Produktion, ADR-0022): Erstinstallation oder Update
# --------------------------------------------------------------------------
step "Control Plane in p-panel (Produktion)" "Control plane in p-panel (production)"
PANEL_TGZ_PATH="$PANEL_DIR/opennexus-panel-$REL_VERSION.tar.gz"
PANEL_MODE=install
# Update-Feed fuer das Panel (panel.env: NEXUS_UPDATE_FEED, NEXUS_UPDATE_PUBKEY): Standard der Release-Feed auf GitHub (stable.json und
# vulnerabilities.json am latest-Release, .github/workflows/feeds.yml); eigene Quelle: OPENNEXUS_UPDATE_FEED=https://...
UPDATE_FEED_URL="${OPENNEXUS_UPDATE_FEED:-}"
case "$BASE_URL" in "https://github.com/${GH_ORG}/${GH_REPO}/releases/"*) [ -n "$UPDATE_FEED_URL" ] || UPDATE_FEED_URL="$DEFAULT_RELEASE_URL" ;; esac
FEED_ARGS=()
if [ -n "$UPDATE_FEED_URL" ] && [ "${HAVE_FEEDKEY:-0}" = 1 ]; then FEED_ARGS=(--update-feed "$UPDATE_FEED_URL" --update-pubkey "$PANEL_DIR/update-feed-pubkey.pem")
else warn "Kein Update-Feed fuer das Panel (OPENNEXUS_UPDATE_FEED oder update-feed-pubkey.pem fehlt): Updates und Schwachstellen-Abgleich bleiben ohne Quelle." "No update feed for the panel (OPENNEXUS_UPDATE_FEED or update-feed-pubkey.pem missing): updates and the vulnerability check stay without a source."; fi
if [ "$DRY" = 0 ] && have incus && incus info p-panel >/dev/null 2>&1 && incus exec p-panel -- test -L /opt/opennexus-panel/current 2>/dev/null \
  && incus exec p-panel -- test -f /var/lib/opennexus-panel/installed 2>/dev/null; then PANEL_MODE=update; fi   # Marke: Ende von install-panel.sh
CAPTURE=""
if [ "$PANEL_MODE" = update ]; then
  note "Das Panel ist schon installiert: Update statt Neuinstallation (scripts/update-panel.sh)." "The panel is already installed: update instead of a fresh install (scripts/update-panel.sh)."
  # fehlende Feed-Zeilen in panel.env ergaenzen (sonst unveraendert; startet php-fpm und Worker neu, wenn etwas fehlte)
  [ ${#FEED_ARGS[@]} -eq 0 ] || run bash "$SC/install-panel.sh" ensure-env "${FEED_ARGS[@]}"
  run bash "$SC/update-panel.sh" --release "$PANEL_TGZ_PATH" --pubkey "$PANEL_DIR/store-pubkey.pem"
else
  [ "$DRY" = 1 ] || [ -n "$EMAIL" ] || die "--email <adresse> fehlt (erster Betreiber)." "--email <address> is missing (first operator)."
  IP=(bash "$SC/install-panel.sh" --release "$PANEL_TGZ_PATH" --pubkey "$PANEL_DIR/store-pubkey.pem" --domain "$DOMAIN" --operator-email "${EMAIL:-admin@$DOMAIN}" --ingress "$INGRESS")
  [ -z "$APPROVAL_ORIGIN" ] || IP+=(--approval-origin "$APPROVAL_ORIGIN")
  IP+=("${FEED_ARGS[@]}")
if [ "$INGRESS" = direct ]; then
  IP+=(--panel-port "$PANEL_PORT" --acme-email "${EMAIL:-admin@$DOMAIN}")
  [ "$ACME_STAGING" = 0 ] || IP+=(--acme-staging)
  # oeffentliche IPv4 (Quelladresse der Standardroute): Ziel der A-Eintraege, die das Panel Kunden fuer ihre Domains nennt.
  # Eine private Adresse (NAT, z. B. VirtualBox) wird nicht uebernommen; dann im Panel unter Einstellungen > Ingress eintragen.
  pub4="$(ip -4 route get 1.1.1.1 2>/dev/null | sed -n 's/.* src \([0-9.]*\).*/\1/p' | head -1)"
  case "$pub4" in ''|10.*|192.168.*|172.1[6-9].*|172.2[0-9].*|172.3[01].*|100.6[4-9].*|100.[7-9][0-9].*|100.1[01][0-9].*|100.12[0-7].*) pub4="" ;; esac
  [ -z "$pub4" ] || IP+=(--public-ipv4 "$pub4")
fi
  if [ "$DRY" = 1 ]; then
    run "${IP[@]}"
    if [ "$INGRESS" = direct ]; then
      plan "$(t "direkt, in install-panel.sh: edge.acme.set {email:${EMAIL:-admin@$DOMAIN}, staging:$([ "$ACME_STAGING" = 1 ] && echo true || echo false)} -> route.set panel.$DOMAIN (Edge bestellt das Zertifikat selbst, HTTP-01)" "direct, in install-panel.sh: edge.acme.set {email:${EMAIL:-admin@$DOMAIN}, staging:$([ "$ACME_STAGING" = 1 ] && echo true || echo false)} -> route.set panel.$DOMAIN (the edge orders the certificate itself, HTTP-01)")"
      plan "$(t "direkt: node.ports.set tcp 80, tcp 443 -> p-edge und tcp $PANEL_PORT -> p-edge:4200 (HTTP/3 aus; bestehende Weiterleitungen bleiben)" "direct: node.ports.set tcp 80, tcp 443 -> p-edge and tcp $PANEL_PORT -> p-edge:4200 (existing forwards are kept)")"
      plan "$(t "direkt: Herkunft/WebAuthn des Panels $PANEL_ORIGIN (RP-ID panel.$DOMAIN); panel.$DOMAIN wird auf 443 und im Klartext auf 80 abgewiesen" "direct: panel origin/WebAuthn $PANEL_ORIGIN (RP ID panel.$DOMAIN); panel.$DOMAIN is refused on 443 and in clear text on 80")"
    fi
  else
    # die Ausgabe enthaelt das einmalige Passwort: nur in eine 0600-Datei im 0700-Arbeitsordner, am Ende wieder geloescht
    CAPTURE="$WORK/install-panel.out"; : >"$CAPTURE"; chmod 600 "$CAPTURE"
    printf '    + %s\n' "${IP[*]}"
    "${IP[@]}" 2>&1 | tee "$CAPTURE"
    [ "${PIPESTATUS[0]}" = 0 ] || die "install-panel.sh ist fehlgeschlagen (siehe oben)." "install-panel.sh failed (see above)."
  fi
fi

# --------------------------------------------------------------------------
# 8. Cloudflare Tunnel (Token aus Datei, nie aus der Befehlszeile)
# --------------------------------------------------------------------------
if [ "$INGRESS" = tunnel ]; then
  step "Cloudflare Tunnel" "Cloudflare tunnel"
  if [ -z "$TOKEN_FILE" ]; then
    note "Kein --tunnel-token-file: cloudflared bleibt ohne Token inaktiv. Token spaeter im Panel (Einstellungen > Ingress) eintragen oder den Installer mit --tunnel-token-file erneut starten." "No --tunnel-token-file: cloudflared stays inactive without a token. Enter the token in the panel later (Settings > Ingress) or run the installer again with --tunnel-token-file."
  elif [ "$DRY" = 1 ]; then
    plan "nexusd ingress.tunnel.set {enabled:true, originUrl:http://127.0.0.1:18080, tunnelToken:<aus $TOKEN_FILE>}"
  else
    # shellcheck source=lib/nexusd-call.sh
    . "$SC/lib/nexusd-call.sh"
    args="$(jq -cn --rawfile tok "$TOKEN_FILE" '{enabled: true, originUrl: "http://127.0.0.1:18080", tunnelToken: ($tok | rtrimstr("\n") | gsub("[ \t\r]"; ""))}')"
    if nexusd_call ingress.tunnel.set "$args" >/dev/null; then note "Tunnel-Token gesetzt, cloudflared gestartet (Dienst ist aktiviert)." "Tunnel token set, cloudflared started (the service is enabled)."
    else warn "ingress.tunnel.set ist fehlgeschlagen: Token im Panel eintragen." "ingress.tunnel.set failed: enter the token in the panel."; fi
    unset args
  fi
fi

# --------------------------------------------------------------------------
# 9. Gesundheit abwarten, Selbstpruefung
# --------------------------------------------------------------------------
step "Gesundheitspruefung" "Health check"
if [ "$DRY" = 1 ]; then
  plan "$(t 'warten bis http://127.0.0.1:8081/api/v1/health in p-panel {"ok":true} liefert (bis 3 Minuten)' 'wait until http://127.0.0.1:8081/api/v1/health in p-panel returns {"ok":true} (up to 3 minutes)')"
  plan "opennexus-status"
else
  ok=0
  for _ in $(seq 1 90); do
    [ "$(incus exec p-panel -- curl -fsS --max-time 5 http://127.0.0.1:8081/api/v1/health 2>/dev/null || true)" = '{"ok":true}' ] && { ok=1; break; }
    sleep 2
  done
  [ "$ok" = 1 ] || warn "Das Panel antwortet noch nicht: incus exec p-panel -- journalctl -u php8.4-fpm -u caddy -u opennexus-worker -n 50" "The panel does not answer yet: incus exec p-panel -- journalctl -u php8.4-fpm -u caddy -u opennexus-worker -n 50"
  have opennexus-status && { opennexus-status || true; }
fi

# --------------------------------------------------------------------------
# 9b. Standard-Server-Domain (nur mit --server-domain-token-file; Token ueber die Standardeingabe, nie Argument/Umgebung)
# --------------------------------------------------------------------------
if [ -n "$SD_TOKEN_FILE" ]; then
  step "Standard-Server-Domain $SD_HOST" "Default server domain $SD_HOST"
  if [ "$DRY" = 1 ]; then
    plan "incus exec p-panel -- nexus-console nexus:server-domain:bootstrap $SD_HOST --token-stdin   < $SD_TOKEN_FILE"
    plan "$(t "Cloudflare-Anbieter (Token verschluesselt), Server-Domain $SD_HOST als Standard, Job serverdomain.connect (Platzhalter *.$SD_HOST)" "Cloudflare provider (token encrypted), server domain $SD_HOST as default, job serverdomain.connect (wildcard *.$SD_HOST)")"
  else
    printf '    + incus exec p-panel -- nexus-console nexus:server-domain:bootstrap %s --token-stdin < <Token-Datei>\n' "$SD_HOST"
    if incus exec p-panel -- nexus-console nexus:server-domain:bootstrap "$SD_HOST" --token-stdin --no-interaction <"$SD_TOKEN_FILE"; then
      note "Server-Domain $SD_HOST wird verbunden; Dienste bekommen Adressen wie <dienst>-<projekt>.$SD_HOST. Stand im Panel: Einstellungen > Server > Domains." "Server domain $SD_HOST is being connected; services get addresses like <service>-<project>.$SD_HOST. Status in the panel: Settings > Servers > Domains."
    else
      warn "Die Server-Domain $SD_HOST konnte nicht angelegt werden (Meldung oben). Die Installation ist fertig; spaeter im Panel verbinden (Einstellungen > Server > Domains) oder den Installer mit --server-domain-token-file erneut ausfuehren." "The server domain $SD_HOST could not be created (message above). The installation is done; connect it later in the panel (Settings > Servers > Domains) or run the installer again with --server-domain-token-file."
    fi
  fi
fi

# --------------------------------------------------------------------------
# 10. Ergebnis
# --------------------------------------------------------------------------
if [ "$DRY" = 1 ]; then
  printf '\n%s\n' "$(t 'TROCKENLAUF beendet: nichts wurde veraendert. Zum Installieren denselben Befehl ohne --dry-run ausfuehren.' 'DRY RUN finished: nothing was changed. To install, run the same command without --dry-run.')"
  exit 0
fi
cat <<EOF

==========================================================================
 OpenNexus OS $REL_VERSION - $(t 'installiert' 'installed')
==========================================================================
 $(t 'Panel' 'Panel')              $PANEL_ORIGIN
EOF
if [ -n "$CAPTURE" ] && [ -f "$CAPTURE" ]; then
  creds="$(grep -E '^[[:space:]]+(E-Mail|Passwort)[[:space:]]' "$CAPTURE" | head -2 || true)"
  if [ -n "$creds" ]; then
    printf ' %s\n%s\n' "$(t 'Erstanmeldung (das Passwort wird NUR JETZT angezeigt; nach der Anmeldung aendern, Passkey registrieren):' 'First login (the password is shown ONLY NOW; change it after logging in, register a passkey):')" "$creds"
  fi
fi
cat <<EOF

 $(t 'Nach jedem Neustart startet alles von selbst. Pruefen:' 'Everything starts by itself after every reboot. Check:')   sudo opennexus-status
 $(t 'Updates:' 'Updates:')              $(t 'diesen Installer erneut ausfuehren (aktualisiert signiert und mit Rueckfall)' 'run this installer again (updates signed, with rollback)')
 $(t 'Rueckbau:' 'Uninstall:')            sudo bash install.sh --uninstall   [--purge-data]
EOF
case "$INGRESS" in
  tunnel) printf ' %s\n' "$(t "Cloudflare: im Tunnel (Public Hostnames) panel.$DOMAIN auf http://127.0.0.1:18080 legen." "Cloudflare: in the tunnel (Public Hostnames) point panel.$DOMAIN at http://127.0.0.1:18080.")" ;;
  direct)
    printf ' %s\n' "$(t "DNS: A-Eintrag panel.$DOMAIN -> oeffentliche IP dieses Servers; mehr ist nicht zu tun (Weiterleitung und Let's-Encrypt-Zertifikat sind eingerichtet, das Zertifikat kommt nach dem DNS-Eintrag automatisch)." "DNS: A record panel.$DOMAIN -> public IP of this server; nothing else to do (forwarding and the Let's Encrypt certificate are set up, the certificate arrives automatically once DNS resolves).")"
    printf ' %s\n' "$(t "Beim Anbieter (z. B. Hetzner-Firewall) TCP 80, 443 und $PANEL_PORT oeffnen. Das Panel laeuft NUR auf Port $PANEL_PORT, nicht auf 443; Kundenseiten auf 80/443." "At the provider (e.g. Hetzner firewall) open TCP 80, 443 and $PANEL_PORT. The panel runs ONLY on port $PANEL_PORT, not on 443; customer sites use 80/443.")"
    [ "$ACME_STAGING" = 0 ] || printf ' %s\n' "$(t 'ACHTUNG --acme-staging: das Zertifikat ist von der Staging-CA und wird vom Browser nicht vertraut.' 'NOTE --acme-staging: the certificate comes from the staging CA and browsers do not trust it.')" ;;
esac
[ -n "$APPROVAL_LISTEN" ] || printf ' %s\n' "$(t 'Hinweis: keine Freigabeseite (--approval-listen/--approval-origin): ohne sie gibt es keine zweite Signatur fuer heikle Aktionen (ADR-0017).' 'Note: no approval page (--approval-listen/--approval-origin): without it there is no second signature for sensitive actions (ADR-0017).')"
}
main "$@"
