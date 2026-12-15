#!/usr/bin/env bash
# OpenNexus OS - Entwicklungs-Host einrichten (Debian 13).
#
#   sudo bash scripts/host-setup.sh --dry-run --trust-key <pfad>     # erst ansehen
#   sudo bash scripts/host-setup.sh --trust-key <pfad> [Optionen]    # dann ausfuehren
#
# Installiert NUR: incus (Standard: Debians Paket; auf Wunsch --incus-source zabbly, siehe unten), nftables (+ btrfs-progs fuer den Loop-Pool, ggf. ZFS),
# (nur mit --ingress tunnel: cloudflared aus Cloudflares apt-Repo, Drittquelle), den Dienst nexusd und den Stream-Relay
# nexus-relay (gehaerteter Dienst, eigener Benutzer, nur Loopback; --no-relay laesst ihn weg).
# Optional (--edge-caddy): den signierten Edge-Caddy fuer p-edge (nur Installation, gebaut wird er nicht).
# PHP, Node.js, Caddy, PowerDNS, Postfix kommen NICHT auf den Host: sie laufen
# in Zellen (nexusd installiert sie dort bei Bedarf). Die Control Plane selbst (PHP, PostgreSQL, Caddy) installiert
# danach scripts/install-panel.sh in der Plattformzelle p-panel (ADR-0022); davor: `install-panel.sh keygen`.
#
# Idempotent: jeder Schritt prueft den Ist-Zustand; ein zweiter Lauf aendert
# nichts, was schon stimmt. Rueckbau: scripts/host-uninstall.sh.
# Doku: docs/betrieb/entwicklungs-host.md

set -euo pipefail

# --------------------------------------------------------------------------
# Standardwerte (alle per Option aenderbar)
# --------------------------------------------------------------------------
DRY_RUN=0
CHECK_ONLY=0             # 1 (--check-only): nur Argumente und Voraussetzungen pruefen (Preflight von install.sh), nichts veraendern
ALLOW_VSOCK=0             # Betreiber-Ausnahme: vsock nicht sperren (BC-40)
FORCE_AF_ALG=0            # af_alg auch auf einem Host sperren, der es nutzt (BC-43)
TRUST_KEY=""              # Pflicht: oeffentlicher Schluessel der Control Plane (PEM, Ed25519)
POOL_SIZE_GB=auto         # Groesse des btrfs-Loop-Pools: auto = freier Platz minus POOL_RESERVE_GB (mind. 20)
POOL_RESERVE_GB=20        # auto: so viel bleibt auf der Platte frei (System, Logs, Releases)
POOL_NAME="default"       # Name des Incus-Speicherpools
POOL_DRIVER="auto"        # auto | zfs | btrfs
IMAGES_VOLUME_NAME="opennexus-images"  # Custom-Volume im Pool fuer OCI-Images (Incus storage.images_volume)
IMAGES_VOLUME_GB=auto     # auto = 15 % des Pools, mind. 10, hoechstens 100 GB (BC-06: das Quota begrenzt eine Dekompressionsbombe)
BRIDGE="nexusbr0"         # Bruecke der Zellen
BRIDGE_ADDR="10.77.0.1/24"  # Gateway der Bruecke; Zellen: .10 aufwaerts, Plattformzellen .2-.9
ALLOW_TCP=()              # zusaetzlich offene Eingangs-Ports (Standard: 22, damit du dich nicht aussperrst)
SSH_GATEWAY_PORT=2222     # vorbereiteter Port fuer das SSH-Gateway (0 = nicht oeffnen)
NEXUSD_PORT=7710          # TCP-Port (nur 127.0.0.1) des echten nexusd; 7701/7702 belegt der simulierte Dev-Stack
NEXUSD_TCP=0              # Standard 0 (HP-05): nur der Unix-Socket. 1 (--nexusd-tcp): zusaetzlich 127.0.0.1:NEXUSD_PORT, nur fuer den Dev-Stack
INGRESS=direct            # direct (Standard, HP-02): kein cloudflared. tunnel (--ingress tunnel): cloudflared, apt-Quelle, Benutzer, nft-Regeln
SSH_HARDEN=1              # 1: sshd-Drop-in mit PQ-Hybrid-Kex (HP-06); --no-ssh-hardening laesst sshd unberuehrt
SSH_KEEP_PASSWORD=0       # --ssh-keep-password: ohne Wirkung (Passwort-Anmeldung bleibt ohnehin Standard)
SSH_DISABLE_PASSWORD=0    # 1: Passwort-Anmeldung abschalten (--ssh-disable-password, nur mit gueltigem authorized_keys)
SSH_DROPIN=/etc/ssh/sshd_config.d/00-opennexus-hardening.conf
SSH_PW_DROPIN=/etc/ssh/sshd_config.d/01-opennexus-password.conf
SSH_CLASSIC_KEX=0         # 1: klassischen Kex (curve25519) zusaetzlich erlauben (--ssh-classic-kex, Opt-in; Drop-in 00-opennexus-classic-kex.conf)
SSH_KEX_DROPIN=/etc/ssh/sshd_config.d/00-opennexus-classic-kex.conf
DNS_PUBLIC=0              # 1: Port 53 (tcp/udp) von aussen oeffnen (Nameserver-Adresse, p-dns; docs/platform/dns.md)
WORKER=0                  # 1 (--worker, ADR-0029): Worker-Profil. Kein Relay, kein cloudflared, keine Control Plane; nexusd --mode worker startet erst nach `nexusd join`
WORKER_FROM=""            # Worker (ADR-0029): Adresse(n) des Hauptservers, die Port 7701 erreichen duerfen (leer: Port bleibt zu)
APPROVAL_LISTEN=""        # Freigabeseite von nexusd (eigene Herkunft, B-04), z. B. 0.0.0.0:7720
APPROVAL_ORIGIN=""        # https-Herkunft der Freigabeseite (eigener Hostname = eigene rpId), z. B. https://freigabe.example.com
APPROVAL_CERT=""          # TLS-Zertifikat/-Schluessel der Freigabeseite (PEM); ohne: nur hinter einem Terminator, den DU betreibst
APPROVAL_KEY=""
STACK_FETCH_IMAGE=""      # Plattform-Image der Fetch-Instanz fuer Compose-Stacks (registry/repo@sha256:..., ADR-0030 2.2)
STACK_BUILD_IMAGE=""      # Plattform-Image der Build-Instanz (kaniko), ADR-0030 4.2
# Standard-Plattform-Images fuer Compose-Stacks (nur mit OCI, also Incus aus Zabbly): fest per Digest, mit dem Release gepflegt.
# Ohne diese Standardwerte fielen die Optionen bei jedem Update per install.sh weg (der Installer kennt sie nicht).
# Fetch: alpine/git v2.49.1 (git, openssh-client, busybox sh/timeout/awk/du/wc/grep). Build: kaniko v1.29.3 (gemessen unter V7).
STACK_FETCH_IMAGE_DEFAULT="docker.io/alpine/git@sha256:c0280cf9572316299b08544065d3bf35db65043d5e3963982ec50647d2746e26"
STACK_BUILD_IMAGE_DEFAULT="ghcr.io/osscontainertools/kaniko@sha256:8270cd5da1d57d522285d3761bbd3d8dbfea6d9cbf90e8105cc2f5251015827e"
STACK_REGISTRY_PORT=5810  # Loopback-Port der Registry fuer gebaute Images (nexusd, 127.0.0.1)
PANEL_EGRESS=""           # weitere Ziele der Control-Plane-Zelle p-panel (host:port, z. B. der SMTP-Relay), ADR-0022
EXPECTED_PORTS=""         # weitere Ports, die auf einer Nicht-Loopback-Adresse lauschen duerfen (node.baseline ports.expected)
IMAGE_FINGERPRINT=""      # erwarteter Fingerabdruck von images:debian/13 (B-15); ohne: Pin beim ersten Abruf, Baseline meldet image.verified rot
DEV_REDEPLOY=0
SWAP_GB=0                 # >0: Swapdatei /swapfile in dieser Groesse anlegen (empfohlen bei <= 16 GB RAM ohne Swap); 0 = nur Hinweis
LOGIN_ORIGIN=""           # Pflicht: Herkunft der Control-Plane-Anmeldung (Genehmiger-Passkeys muessen eine ANDERE haben, ADR-0017)
REPLACE_TRUST_KEY=0       # vorhandene trusted-keys.pem ersetzen (sonst bleibt sie, B-21)
RELAY=1                   # nexus-relay (Terminal, Datei-Up-/Download) als Dienst einrichten, wenn das Binary gebaut ist
RELAY_PORT=7720           # Loopback-Port des Relays (7710 gehoert nexusd; Reverse-Proxy leitet /ws/* und /stream/* hierher)
EDGE_CADDY=""             # Pfad zum gebauten, SIGNIERTEN Edge-Caddy (components/edge-caddy: out/caddy); daneben caddy.entry.json(.sig)
EDGE_CADDY_PUBKEY=""      # oeffentlicher Store-Schluessel (PEM), mit dem der Eintrag signiert wurde (Pflicht zu --edge-caddy)
CLOUDFLARED_VERSION=""    # optional: cloudflared auf diese Version festhalten (B-13)
INCUS_SOURCE_GIVEN=0      # 1 = --incus-source ausdruecklich angegeben (sonst folgt ein Zabbly-Host seiner Quelle, z. B. bei install.sh-Updates)
INCUS_SOURCE=debian       # debian (Standard, Debians Incus 6.0.x) | zabbly (nur auf ausdruecklichen Wunsch, ADR-0028)
ALLOW_INCUS_UPGRADE=0     # Umstieg/Versionswechsel eines Incus MIT Instanzen erlauben (nie auf Produktions-/Echtdaten-Hosts)
REPO_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

# Cloudflares Paketschluessel. Fingerabdruck am 2026-11-23 aus
# https://pkg.cloudflare.com/cloudflare-main.gpg gelesen ("CloudFlare Software
# Packaging 2025"). Vor dem ersten Lauf bitte gegen die Cloudflare-Dokumentation
# (developers.cloudflare.com -> cloudflared -> Downloads -> Linux/apt) pruefen.
CLOUDFLARE_KEY_FPR="CC94B39C77AE7342A68B89628A682D308D4E5E73"

# Zabbly-Paketschluessel (Incus-Pakete). Fingerabdruck des Hauptschluessels laut README des Herstellers
# https://github.com/zabbly/incus ("Repository key": "4EFC 5906 96CB 15B8 7C73  A3AD 82CC 8797 C838 DCFD"),
# am 2026-12-04 mit https://pkgs.zabbly.com/key.asc (Zabbly Kernel Builds <info@zabbly.com>, rsa3072, gueltig bis 2030-08-17) verglichen.
ZABBLY_KEY_FPR="4EFC590696CB15B87C73A3AD82CC8797C838DCFD"
# Kanal: NUR ein LTS-Kanal (Suite = Debian-Codename). Der laufende Kanal "stable" ist nicht waehlbar (Pruefung in incus_source_guard).
ZABBLY_CHANNEL="lts-7.0"  # https://pkgs.zabbly.com/incus/<kanal>
# Genau diese Version wird installiert und per apt-Pin (1001) festgehalten; es gibt keine automatischen Incus-Aktualisierungen.
# Eine neue Version ist eine bewusste, vorher geprobte Aenderung dieser Konstante (scripts/spike/incus-migration-rehearsal.sh).
# STAND: aus dem Packages-Index https://pkgs.zabbly.com/incus/lts-7.0/dists/trixie/main/binary-amd64/Packages am 2026-12-04
# gelesen (neuester Eintrag). UNVERIFIZIERT: noch nicht in der Phase-0-Probe auf einer Wegwerf-VM durchgespielt.
ZABBLY_INCUS_VERSION="1:7.0.2-debian13-202611302340"
# Genau die Pakete, die incus aus Zabbly zieht (Depends im Packages-Index: incus -> incus-base -> incus-client; alles
# andere, z. B. libseccomp2, kommt aus Debian). NICHT installiert: incus-ui-canonical, incus-extra.
ZABBLY_PINNED_PKGS=(incus incus-base incus-client)
APT_PREFS=/etc/apt/preferences.d/zabbly-incus
INCUS_DATA_DIR=/var/lib/incus
INCUS_MIN_VERSION="6.17"  # nur Zweitpruefung; massgeblich sind die API-Erweiterungen (incus_oci_ok), ADR-0028

LIBEXEC_DIR=/usr/local/libexec/opennexus
STATE_DIR=/var/lib/opennexus
CONF_DIR=/etc/opennexus
CF_DIR=/etc/cloudflared

usage() {
  sed -n '2,15p' "$0" | sed 's/^# \{0,1\}//'
  cat <<'EOF'

Optionen:
  --dry-run               nur anzeigen, nichts veraendern
  --check-only            nur Optionen und Voraussetzungen pruefen (braucht root, veraendert nichts); Preflight von install.sh vor dem Umschalten
  --trust-key <pfad>      oeffentlicher Control-Plane-Schluessel (PEM). Pflicht.
  --pool-size <GB|auto>   Groesse des btrfs-Loop-Pools (Standard auto: freier Platz minus 20 GB; ein bestehender
                          auto-Pool waechst mit, er schrumpft nie)
  --images-volume-size <GB|auto>
                          Quota des Image-Volumes opennexus-images (OCI-Images; nexusd laedt ohne Quota nichts).
                          Standard auto: 15 % des Pools, mind. 10, hoechstens 100 GB. Ein bestehendes Volume waechst
                          nur, schrumpft nie.
  --pool-driver <d>       auto | zfs | btrfs (Standard auto: ZFS nur, wenn es sich laden laesst)
  --bridge-addr <cidr>    Adresse der Zellenbruecke (Standard 10.77.0.1/24, nur IPv4, /16-/28)
  --allow-tcp <port>      weiteren TCP-Port eingehend oeffnen (wiederholbar; 22 ist immer offen)
  --ssh-gateway-port <p>  Port des SSH-Gateways (Standard 2222; 0 = nicht oeffnen)
  --public-dns            Port 53 (tcp und udp) von aussen oeffnen, damit p-dns (PowerDNS) als Nameserver antwortet.
                          Nur auf einem Node, der die Nameserver-Adresse traegt (docs/platform/dns.md).
  --ingress <m>           direct (Standard) | tunnel. Nur mit "tunnel" werden cloudflared, die Cloudflare-apt-Quelle,
                          der Benutzer cloudflared und dessen nft-Regeln eingerichtet. Ein Host, auf dem cloudflared schon
                          laeuft, MUSS --ingress tunnel angeben (sonst bricht das Skript ab; nichts wird still entfernt).
  --nexusd-tcp            nexusd lauscht zusaetzlich auf 127.0.0.1:<nexusd-port> (Standard AUS, HP-05). Nur fuer den
                          Dev-Stack, dessen Control Plane per NEXUSD_URL=http://127.0.0.1:7710 spricht. Produktion: Unix-Socket.
  --nexusd-port <p>       lokaler TCP-Port fuer --nexusd-tcp (Standard 7710; nur 127.0.0.1)
  --no-nexusd-tcp         (Standard, bleibt als Alias) nur der Unix-Socket, kein TCP-Port (B-12).
  --no-ssh-hardening      den sshd des Hosts NICHT haerten (Standard: Drop-in /etc/ssh/sshd_config.d/00-opennexus-hardening.conf, HP-06: nur
                          PQ-Hybrid-Kex mlkem768x25519-sha256 / sntrup761x25519-sha512, AEAD-Chiffren, Etm-MACs;
                          Passwort-Anmeldung bleibt dabei unveraendert). Vorher pruefen: `ssh -Q kex` am CLIENT; Rueckweg: Konsole des Anbieters
  --ssh-disable-password  Passwort-Anmeldung per SSH abschalten (Opt-in; wie `opennexus ssh password off`: Drop-in
                          01-opennexus-password.conf, nur wenn fuer root oder den aufrufenden Benutzer ein Schluessel in
                          authorized_keys steht). Ohne dieses Flag bleibt die Anmeldung wie sie ist.
  --ssh-classic-kex       klassischen Kex (curve25519-sha256) zusaetzlich zu den PQ-Hybriden erlauben (Opt-in; wie `opennexus ssh kex classic-on`).
                          Noetig fuer Clients ohne PQ-Kex, z. B. Windows' eingebautes OpenSSH 9.5. Ein vorhandenes Drop-in bleibt immer erhalten.
  --ssh-keep-password     Alias ohne Wirkung (Passwort-Anmeldung behalten ist jetzt Standard)
  --approval-listen <h:p> Freigabeseite von nexusd (B-04): Adresse, z. B. 127.0.0.1:18730 (hinter Cloudflare-Tunnel: Loopback-Port 18000-18999). Mit --approval-origin.
  --approval-origin <url> https-Herkunft der Freigabeseite, EIGENER Hostname (nicht die Herkunft der Anmeldung)
  --approval-tls-cert <f> TLS-Zertifikat der Freigabeseite (PEM) und --approval-tls-key <f> (Schluessel)
  --stack-fetch-image <ref>  Plattform-Image der Fetch-Instanz fuer Compose-Stacks, registry/repo@sha256:<digest> (braucht sh, git,
                          openssh-client, timeout, awk, du, wc, grep). Muss zusaetzlich freigegeben sein: opennexus images approve <ref>.
                          Ohne die Option werden keine Stacks aus git geholt.
  --stack-build-image <ref>  Plattform-Image der Build-Instanz (kaniko), gleiches Format und gleiche Freigabe. Ohne: build: wird abgelehnt.
  --stack-registry-port <n>  Loopback-Port der nexusd-Registry fuer gebaute Images (Standard 5810); bestimmt den certs.d-Eintrag.
  --panel-egress <h:p,..> weitere Ziele der Zelle p-panel (Control Plane), z. B. smtp.example.com:587 fuer MAILER_DSN.
                          Web (80/443) und DNS sind immer erlaubt, Port 25 nie (ADR-0022, scripts/install-panel.sh)
  --expected-ports <p,..> weitere Ports, die nach aussen lauschen duerfen (node.baseline ports.expected)
  --image-fingerprint <h> erwarteter Fingerabdruck von images:debian/13 (B-15), bewusst ermittelt
  --login-origin <url>    Herkunft der Control-Plane-Anmeldung, z. B. https://panel.example.com. Pflicht:
                          nexusd lehnt Genehmiger-Passkeys mit gleicher Herkunft/rpId ab (ADR-0017).
  --replace-trust-key     eine vorhandene trusted-keys.pem durch --trust-key ersetzen (Standard: bleibt)
  --no-relay              nexus-relay nicht einrichten (Standard: einrichten, wenn components/nexusd/bin/nexus-relay gebaut ist)
  --relay-port <p>        Loopback-Port des Relays (Standard 7720)
  --edge-caddy <pfad>     gebauten, signierten Edge-Caddy installieren (Binary; daneben <pfad>.entry.json und .sig, wie
                          components/edge-caddy/build.sh sie ablegt) und nexusd damit starten (Coraza-WAF, DNS-01).
                          Gebaut wird hier NICHT (der Build braucht mehrere GB RAM). Mit --edge-caddy-pubkey.
  --edge-caddy-pubkey <f> oeffentlicher Store-Schluessel (PEM) zum Pruefen des Eintrags; nexusd bricht beim Start ab,
                          wenn Signatur oder Hash nicht stimmen
  --cloudflared-version <v>  cloudflared auf diese Version festhalten (apt-Pin 1001); sonst nur
                          "nur dieses Paket aus der Cloudflare-Quelle"
  --swap-gb <n>           legt /swapfile (n GB) an, trägt sie in /etc/fstab ein und aktiviert sie, wenn der Host noch keinen Swap hat
                          (empfohlen bei <= 16 GB RAM: ein OOM-Kill trifft sonst auch Incus-Zellen). Standard: nur ein Hinweis
  --incus-source <q>      debian (Standard: Incus 6.0.x aus Debian) | zabbly (OPT-IN, ADR-0028: Incus aus dem LTS-Kanal
                          pkgs.zabbly.com/incus/lts-7.0, genau die geprueft eingetragene Version, apt-Pin, Schluessel gepinnt).
                          Nie automatisch. Kein Rueckweg: ein Host mit Zabbly-Incus bleibt dabei (kein Downgrade)
  --allow-incus-upgrade   erlaubt den Umstieg/Versionswechsel eines vorhandenen Incus MIT Instanzen (nur mit --incus-source zabbly).
                          Vorher Sicherung von /var/lib/incus und `incus admin sql global .dump`; das Skript legt den SQL-Auszug an.
                          Auf Hosts mit Echtdaten-Marke (/var/lib/opennexus/real-data, /etc/opennexus/production) IMMER verweigert
  --worker                Worker-Profil (ADR-0029): alles ausser Relay, cloudflared und Control Plane (p-panel); nexusd laeuft mit --mode worker und
                          startet erst, wenn `nexusd join --file` die Beitrittsdatei angewendet hat (das tut scripts/install.sh --join). Verlangt
                          --worker-from; --trust-key und --login-origin entfallen (der Schluessel der Control Plane kommt aus der Beitrittsdatei).
                          Nur direct, kein --ingress tunnel
  --worker-from ADDR[,ADDR]  Worker (ADR-0029): nur diese Adressen (die des Hauptservers) erreichen Port 7701 (mTLS 1.3). Ohne die
                          Option bleibt 7701 zu. Es oeffnet nur die Firewall: nexusd lauscht erst nach `nexusd join --file`
  --allow-vsock           Betreiber-Ausnahme (BC-40): vsock NICHT sperren (nur fuer einen Host, der den Hypervisor-Kanal wirklich braucht;
                          vorher `ss --vsock -ln` und `systemctl list-sockets` ansehen). Eintrag in /etc/opennexus/kmod-exceptions, in der
                          Basispruefung (kernel.modules_blocked) sichtbar. Ohne die Option sperrt jeder Lauf vsock.
  --force-af-alg          af_alg/algif_* auch dann sperren, wenn der Host sie selbst nutzt (verschluesselte Platte, BC-43). Sonst werden
                          sie dann NICHT gesperrt (Warnung, Ausnahme eingetragen). Vorher Neustart planen (Konsole/Rettung bereit)
  --dev-redeploy          Dev-Komfort: Neuaufspielen von nexusd ohne Passwort (gibt dem aufrufenden
                          Benutzer faktisch root). NUR auf einem Wegwerf-Host: wird verweigert, wenn
                          /var/lib/opennexus/real-data oder /etc/opennexus/production existiert, und
                          verlangt die Eingabe eines Bestaetigungssatzes. NIE mit echten Daten.
  -h, --help
EOF
}

while [ $# -gt 0 ]; do
  case "$1" in
    --dry-run) DRY_RUN=1 ;;
    --check-only) CHECK_ONLY=1 ;;
    --trust-key) TRUST_KEY="${2:?--trust-key braucht einen Pfad}"; shift ;;
    --pool-size) POOL_SIZE_GB="${2:?}"; shift ;;
    --pool-driver) POOL_DRIVER="${2:?}"; shift ;;
    --images-volume-size) IMAGES_VOLUME_GB="${2:?}"; shift ;;
    --bridge-addr) BRIDGE_ADDR="${2:?}"; shift ;;
    --allow-tcp) ALLOW_TCP+=("${2:?}"); shift ;;
    --ssh-gateway-port) SSH_GATEWAY_PORT="${2:?}"; shift ;;
    --nexusd-port) NEXUSD_PORT="${2:?}"; shift ;;
    --no-nexusd-tcp) NEXUSD_TCP=0 ;;
    --nexusd-tcp) NEXUSD_TCP=1 ;;
    --ingress) INGRESS="${2:?--ingress braucht direct oder tunnel}"; shift ;;
    --no-ssh-hardening) SSH_HARDEN=0 ;;
    --ssh-keep-password) SSH_KEEP_PASSWORD=1 ;;
    --ssh-disable-password) SSH_DISABLE_PASSWORD=1 ;;
    --ssh-classic-kex) SSH_CLASSIC_KEX=1 ;;
    --public-dns) DNS_PUBLIC=1 ;;
    --allow-host-shell) note "--allow-host-shell wird ignoriert: das System-Terminal (Root-Shell auf dem Host, ADR-0027) wurde entfernt." ;;
    --approval-listen) APPROVAL_LISTEN="${2:?--approval-listen braucht host:port}"; shift ;;
    --approval-origin) APPROVAL_ORIGIN="${2:?--approval-origin braucht eine https-URL}"; shift ;;
    --approval-tls-cert) APPROVAL_CERT="${2:?}"; shift ;;
    --approval-tls-key) APPROVAL_KEY="${2:?}"; shift ;;
    --expected-ports) EXPECTED_PORTS="${2:?}"; shift ;;
    --stack-fetch-image) STACK_FETCH_IMAGE="${2:?--stack-fetch-image braucht registry/repo@sha256:<digest>}"; shift ;;
    --stack-build-image) STACK_BUILD_IMAGE="${2:?--stack-build-image braucht registry/repo@sha256:<digest>}"; shift ;;
    --stack-registry-port) STACK_REGISTRY_PORT="${2:?--stack-registry-port braucht eine Portnummer}"; shift ;;
    --panel-egress) PANEL_EGRESS="${2:?--panel-egress braucht host:port[,host:port]}"; shift ;;
    --image-fingerprint) IMAGE_FINGERPRINT="${2:?}"; shift ;;
    --login-origin) LOGIN_ORIGIN="${2:?--login-origin braucht eine URL}"; shift ;;
    --replace-trust-key) REPLACE_TRUST_KEY=1 ;;
    --no-relay) RELAY=0 ;;
    --relay-port) RELAY_PORT="${2:?--relay-port braucht eine Zahl}"; shift ;;
    --edge-caddy) EDGE_CADDY="${2:?--edge-caddy braucht den Pfad zum Binary}"; shift ;;
    --edge-caddy-pubkey) EDGE_CADDY_PUBKEY="${2:?--edge-caddy-pubkey braucht eine PEM-Datei}"; shift ;;
    --cloudflared-version) CLOUDFLARED_VERSION="${2:?--cloudflared-version braucht eine Version}"; shift ;;
    --swap-gb) SWAP_GB="${2:?--swap-gb braucht eine Zahl}"; shift ;;
    --incus-source) INCUS_SOURCE="${2:?--incus-source braucht debian oder zabbly}"; INCUS_SOURCE_GIVEN=1; shift ;;
    --allow-incus-upgrade) ALLOW_INCUS_UPGRADE=1 ;;
    --worker) WORKER=1 ;;
    --worker-from) WORKER_FROM="${2:?--worker-from braucht eine oder mehrere IP-Adressen}"; shift ;;
    --allow-vsock) ALLOW_VSOCK=1 ;;
    --force-af-alg) FORCE_AF_ALG=1 ;;
    --dev-redeploy) DEV_REDEPLOY=1 ;;
    -h|--help) usage; exit 0 ;;
    *) echo "Unbekannte Option: $1" >&2; usage >&2; exit 2 ;;
  esac
  shift
done

# --------------------------------------------------------------------------
# Hilfsfunktionen: jeder Schritt wird gezeigt; im Trockenlauf nicht ausgefuehrt
# --------------------------------------------------------------------------
step() { printf '\n==> %s\n' "$*"; }
note() { printf '    %s\n' "$*"; }
die()  { printf 'FEHLER: %s\n' "$*" >&2; exit 1; }

# run <befehl> [args...]: zeigt den Befehl und fuehrt ihn aus (nie ueber eine Shell-Zeichenkette).
run() {
  printf '    + %s\n' "$*"
  [ "$DRY_RUN" = 1 ] || "$@"
}

# write_file <pfad> <modus> <besitzer:gruppe>   (Inhalt auf stdin)
# Schreibt nur, wenn sich der Inhalt aendert.
write_file() {
  local path="$1" mode="$2" owner="$3" tmp
  tmp="$(mktemp)"
  cat >"$tmp"
  if [ -f "$path" ] && cmp -s "$tmp" "$path"; then
    note "unveraendert: $path"
    rm -f "$tmp"
    return 0
  fi
  if [ "$DRY_RUN" = 1 ]; then
    note "wuerde schreiben: $path ($mode $owner), $(wc -l <"$tmp") Zeilen"
    rm -f "$tmp"
    return 0
  fi
  install -D -m "$mode" -o "${owner%%:*}" -g "${owner##*:}" "$tmp" "$path"
  rm -f "$tmp"
  note "geschrieben: $path"
}

have() { command -v "$1" >/dev/null 2>&1; }

case "$INCUS_SOURCE" in debian|zabbly) ;; *) die "--incus-source: debian | zabbly erwartet (gefunden: $INCUS_SOURCE)" ;; esac

# --------------------------------------------------------------------------
# Incus-Quelle (ADR-0028): Funktionen ohne Seiteneffekte, damit scripts/tests/host-setup-dryrun-test.sh sie einzeln pruefen kann
# --------------------------------------------------------------------------
# prod_marker: gibt die Marke aus, die einen Host als Produktions-/Echtdaten-Host kennzeichnet (dieselbe Pruefung wie --dev-redeploy, B-25)
prod_marker() {
  local m
  for m in "$STATE_DIR/real-data" "$CONF_DIR/production"; do
    if [ -e "$m" ]; then printf '%s' "$m"; return 0; fi
  done
  return 1
}
# incus_pkg_version: Version des installierten Pakets incus (leer = nicht installiert)
incus_pkg_version() { dpkg-query -W -f='${db:Status-Abbrev} ${Version}\n' incus 2>/dev/null | awk '$1=="ii"{print $2}' || true; }
# Zabbly-Versionen enden auf -debianNN-JJJJMMTThhmm (z. B. 1:7.0.2-debian13-202611302340), Debians sehen aus wie 6.0.4-2+deb13u12
incus_is_zabbly_ver() { [[ "$1" =~ -debian[0-9]+-[0-9]{12}$ ]]; }
# incus_has_instances: gibt es Container/VMs (Datenverzeichnis oder laufender Daemon)?
incus_has_instances() {
  local d
  for d in containers virtual-machines; do
    [ -z "$(ls -A "$INCUS_DATA_DIR/$d" 2>/dev/null)" ] || return 0
  done
  if have incus && [ -n "$(incus list --format csv -c n 2>/dev/null)" ]; then return 0; fi
  return 1
}
# incus_source_guard: alle Verweigerungen VOR der ersten Aenderung (auch im Trockenlauf)
incus_source_guard() {
  local cur marker
  cur="$(incus_pkg_version)"
  if [ "$INCUS_SOURCE" = debian ]; then
    if { incus_is_zabbly_ver "$cur" || [ -e "$APT_PREFS" ]; } && [ "$INCUS_SOURCE_GIVEN" = 0 ]; then
      # Updates (install.sh, Panel) geben keine Quelle an: ein Zabbly-Host bleibt bei Zabbly, nie ein stiller Downgrade-Versuch
      note "Incus kommt auf diesem Host aus Zabbly (${cur:-Pin $APT_PREFS}): bleibt so (--incus-source zabbly angenommen)"
      INCUS_SOURCE=zabbly
    elif incus_is_zabbly_ver "$cur" || [ -e "$APT_PREFS" ]; then
      die "Dieser Host nutzt Incus aus Zabbly (${cur:-Pin $APT_PREFS}). Zurueck zu Debians Incus 6.0.x ist ein Downgrade der Datenbank und wird NICHT unterstuetzt. Mit --incus-source zabbly weitermachen."
    fi
    [ "$INCUS_SOURCE" = zabbly ] || return 0   # angenommenes Zabbly: dieselben Pruefungen wie bei ausdruecklicher Angabe
  fi
  [[ "$ZABBLY_CHANNEL" =~ ^lts-[0-9]+\.[0-9]+$ ]] || die "ZABBLY_CHANNEL='$ZABBLY_CHANNEL': nur ein LTS-Kanal (lts-X.Y) ist zulaessig, nicht der laufende Kanal 'stable'."
  [[ "$ZABBLY_INCUS_VERSION" =~ ^[0-9]+:[0-9]+\.[0-9]+(\.[0-9]+)?-debian[0-9]+-[0-9]{12}$ ]] || die "ZABBLY_INCUS_VERSION='$ZABBLY_INCUS_VERSION' ist keine exakte Zabbly-Paketversion (z. B. 1:7.0.2-debian13-202611302340)."
  [ "$cur" != "$ZABBLY_INCUS_VERSION" ] || return 0   # schon auf dem festgehaltenen Stand: nichts zu entscheiden
  if marker="$(prod_marker)"; then
    die "--incus-source zabbly abgelehnt: $marker existiert (Produktions-/Echtdaten-Host). Umstieg und Versionswechsel von Incus gibt es hier nie per Skript; erst auf einer Kopie proben (scripts/spike/incus-migration-rehearsal.sh)."
  fi
  [ -n "$cur" ] || return 0                           # Incus noch nicht installiert: frische Installation
  if incus_has_instances && [ "$ALLOW_INCUS_UPGRADE" != 1 ]; then
    die "Incus $cur ist installiert und hat Instanzen. Der Wechsel auf Zabbly $ZABBLY_INCUS_VERSION tauscht den Daemon aus und braucht --allow-incus-upgrade (vorher Sicherung von $INCUS_DATA_DIR und 'incus admin sql global .dump'; kein Downgrade moeglich). Nichts wurde veraendert."
  fi
}
# zabbly_apt_preferences: Inhalt von $APT_PREFS. apt nimmt je Version die ERSTE passende Regel, daher diese Reihenfolge:
# 1. nur die drei Pakete in genau der geprueften Version: 1001; 2. incus* aus Debian: -1; 3. alles andere aus Zabbly: -1.
zabbly_apt_preferences() {
  cat <<EOF
# Von scripts/host-setup.sh erzeugt (ADR-0028): aus Zabbly nur ${ZABBLY_PINNED_PKGS[*]} in genau einer Version, sonst nichts.
# Eine neue Version ist eine bewusste, vorher geprobte Aenderung (ZABBLY_INCUS_VERSION in host-setup.sh), kein apt upgrade.
Package: ${ZABBLY_PINNED_PKGS[*]}
Pin: version $ZABBLY_INCUS_VERSION
Pin-Priority: 1001

Package: incus*
Pin: release o=Debian
Pin-Priority: -1

Package: *
Pin: origin pkgs.zabbly.com
Pin-Priority: -1
EOF
}
zabbly_apt_source() {
  cat <<EOF
# Von scripts/host-setup.sh erzeugt - Drittquelle (Zabbly), nur die Pakete ${ZABBLY_PINNED_PKGS[*]} (siehe $APT_PREFS).
Enabled: yes
Types: deb
URIs: https://pkgs.zabbly.com/incus/$ZABBLY_CHANNEL
Suites: ${1:?Debian-Codename}
Components: main
Architectures: ${2:?Architektur}
Signed-By: /usr/share/keyrings/zabbly-incus.asc
EOF
}
# incus_oci_ok: OCI-Unterstuetzung an den API-Erweiterungen erkennen (nicht an der Versionsnummer)
incus_oci_ok() {
  local ext
  ext="$(incus query /1.0 2>/dev/null | grep -o '"[a-z0-9_]*"' | tr -d '"')"
  grep -qx 'instance_oci' <<<"$ext"  # Incus 7.0.2 hat keine Digest-Erweiterung, der Start per repo@sha256 geht trotzdem (gemessen)
}
# incus_dropin_check <streng>: die OpenNexus-Drop-ins gelten fuer incus.service/incus-startup.service (Firewall VOR Incus, OOM-Schutz)
incus_dropin_check() {
  local u ucat after
  for u in incus incus-startup; do
    ucat="$(systemctl cat "$u.service" 2>/dev/null)" || { echo "Einheit $u.service fehlt"; return 1; }
    after="$(systemctl show "$u.service" -p After --value 2>/dev/null)"
    if [ "${1:-0}" = 1 ] || [ -f "/etc/systemd/system/$u.service.d/10-opennexus-cell-firewall.conf" ]; then
      grep -q '10-opennexus-cell-firewall.conf' <<<"$ucat" || { echo "$u.service: Drop-in 10-opennexus-cell-firewall.conf wird nicht angewendet"; return 1; }
      grep -qw 'opennexus-cell-firewall.service' <<<"$after" || { echo "$u.service: Ordnung nach opennexus-cell-firewall.service fehlt (Firewall muss VOR Incus laden)"; return 1; }
    fi
  done
  if [ "${1:-0}" = 1 ] || [ -f /etc/systemd/system/incus.service.d/10-opennexus.conf ]; then
    systemctl cat incus.service 2>/dev/null | grep -q '10-opennexus.conf' || { echo "incus.service: Drop-in 10-opennexus.conf wird nicht angewendet"; return 1; }
  fi
  return 0
}

# --------------------------------------------------------------------------
# 0. Voraussetzungen
# --------------------------------------------------------------------------
step "Voraussetzungen pruefen"
[ "$(id -u)" = 0 ] || die "als root ausfuehren: sudo bash $0 ..."
[ -r /etc/os-release ] || die "/etc/os-release fehlt"
# in a subshell: os-release sets VERSION and NAME, which must not replace variables of this script
# shellcheck disable=SC1091
[ "$(. /etc/os-release; printf '%s %s' "${ID:-}" "${VERSION_ID:-}")" = "debian 13" ] || die "nur Debian 13 wird unterstuetzt (gefunden: $(. /etc/os-release; printf %s "${PRETTY_NAME:-unbekannt}"))"
[ -d /run/systemd/system ] || die "systemd laeuft nicht"
# Fremde Drop-ins, die ExecStart oder die Haertung von nexusd/nexus-relay ersetzen, wuerden alles, was dieses Skript schreibt,
# stillschweigend ueberstimmen. Deshalb Abbruch, bevor etwas geaendert wird. Im Trockenlauf gibt es nur eine Warnung.
# host-shell.conf ist die bekannte Altlast (Abschnitt 7d). restart.conf (nur Restart=) ist harmlos und wird nicht beanstandet.
for _unit in nexusd nexus-relay; do
  for _d in /etc/systemd/system/"$_unit".service.d/*.conf; do
    [ -f "$_d" ] && [ "$(basename "$_d")" != host-shell.conf ] || continue
    if grep -qE '^[[:space:]]*(ExecStart|NoNewPrivileges|ProtectSystem|ProtectHome|ReadWritePaths|RestrictNamespaces|RestrictAddressFamilies|SystemCallArchitectures|CapabilityBoundingSet|User)=' "$_d"; then
      _msg="$_d ueberschreibt ExecStart oder die Haertung von $_unit.service: die Einstellungen dieses Skripts wuerden nicht wirken. Inhalt pruefen, dann entfernen (sudo mv $_d /root/) und erneut starten."
      if [ "$DRY_RUN" = 1 ]; then note "WARNUNG: $_msg"; else die "$_msg"; fi
    fi
  done
done
if [ "$WORKER" = 1 ]; then
  # Worker (ADR-0029): der Schluessel der Control Plane und der des Relays kommen aus der Beitrittsdatei (nexusd join --file), nicht von hier.
  [ -n "$WORKER_FROM" ] || die "--worker braucht --worker-from <Adresse des Hauptservers>: ohne sie bliebe Port 7701 zu und der Server unerreichbar"
  [ -z "$TRUST_KEY" ] || die "--trust-key gibt es mit --worker nicht: der Schluessel der Control Plane steht in der Beitrittsdatei"
  [ "$INGRESS" = direct ] || die "--worker kennt nur --ingress direct (ein Worker hat keinen cloudflared)"
  [ -z "$PANEL_EGRESS" ] || die "--panel-egress gehoert zur Control Plane und gibt es mit --worker nicht"
  RELAY=0
  [ -n "$LOGIN_ORIGIN" ] || [ -z "$APPROVAL_ORIGIN" ] || note "Worker ohne --login-origin: die Genehmiger dieses Servers prueft nexusd nur gegen die eigene Freigabeseite (ADR-0017, je Node)."
else
  [ -n "$TRUST_KEY" ] || die "--trust-key <pfad> fehlt (oeffentlicher Schluessel der Control Plane)"
  [ -r "$TRUST_KEY" ] || die "Schluesseldatei nicht lesbar: $TRUST_KEY"
  grep -q 'BEGIN PUBLIC KEY' "$TRUST_KEY" || die "$TRUST_KEY ist kein oeffentlicher PEM-Schluessel (BEGIN PUBLIC KEY)"
  grep -q 'PRIVATE KEY' "$TRUST_KEY" && die "$TRUST_KEY enthaelt einen PRIVATEN Schluessel - nur den oeffentlichen angeben"
  [ -n "$LOGIN_ORIGIN" ] || die "--login-origin <url> fehlt (Herkunft der Control-Plane-Anmeldung, z. B. https://panel.example.com)"
fi
[ -z "$LOGIN_ORIGIN" ] || [[ "$LOGIN_ORIGIN" =~ ^https?://[A-Za-z0-9.-]+(:[0-9]+)?$ ]] || die "--login-origin: Form http(s)://host[:port] ohne Pfad erwartet"
case "$INGRESS" in direct|tunnel) ;; *) die "--ingress: direct oder tunnel" ;; esac
[ "$INGRESS" = tunnel ] || [ -z "$CLOUDFLARED_VERSION" ] || die "--cloudflared-version gehoert zu --ingress tunnel"
# Ein Host mit laufendem Tunnel darf nicht still ohne cloudflared-Regeln weiterlaufen: Betreiber entscheidet bewusst.
if [ "$INGRESS" = direct ] && { [ -f "$CF_DIR/token" ] || systemctl is-enabled cloudflared.service >/dev/null 2>&1; }; then
  _m="auf diesem Host ist cloudflared eingerichtet (Tunnel). Mit --ingress tunnel erneut ausfuehren, damit der Tunnel unveraendert weiterlaeuft; fuer den Direktbetrieb den Tunnel zuerst bewusst abbauen (systemctl disable --now cloudflared; rm $CF_DIR/token) - HP-02, docs/betrieb/installation.md (Umstieg Tunnel -> direkt)"
  if [ "$DRY_RUN" = 1 ]; then note "WARNUNG (Trockenlauf): $_m"; else die "$_m"; fi
fi
[ -z "$CLOUDFLARED_VERSION" ] || [[ "$CLOUDFLARED_VERSION" =~ ^[0-9A-Za-z.+~:-]+$ ]] || die "--cloudflared-version: ungueltige Versionsangabe"
case "$SWAP_GB" in ''|*[!0-9]*) die "--swap-gb muss eine Zahl sein" ;; esac
POOL_AUTO=0
if [ "$POOL_SIZE_GB" = auto ]; then
  # freier Platz auf dem Dateisystem von STATE_DIR plus das, was eine vorhandene Pool-Datei schon belegt, minus Reserve.
  # Vorher fest 20 GB: auf einem VPS mit 200 GB passte kein Tarif (Kapazitaet "disk wuerde um 15 GB ueberschritten", 2026-12-03).
  POOL_AUTO=1
  _fs="$STATE_DIR"; while [ ! -d "$_fs" ]; do _fs="$(dirname "$_fs")"; done
  _avail="$(df --output=avail -BG "$_fs" | sed -n 2p | tr -dc 0-9)"
  _held=0; [ -f "$STATE_DIR/pool.img" ] && _held="$(du -BG "$STATE_DIR/pool.img" | cut -f1 | tr -dc 0-9)"
  POOL_SIZE_GB=$(( ${_avail:-0} + ${_held:-0} - POOL_RESERVE_GB ))
  [ "$POOL_SIZE_GB" -ge 20 ] || POOL_SIZE_GB=20
fi
case "$POOL_SIZE_GB" in ''|*[!0-9]*) die "--pool-size muss eine Zahl oder auto sein" ;; esac
[ "$POOL_SIZE_GB" -ge 5 ] || die "--pool-size: mindestens 5 GB"
case "$IMAGES_VOLUME_GB" in auto) ;; ''|*[!0-9]*) die "--images-volume-size muss eine Zahl oder auto sein" ;; *) [ "$IMAGES_VOLUME_GB" -ge 5 ] || die "--images-volume-size: mindestens 5 GB" ;; esac
case "$POOL_DRIVER" in auto|zfs|btrfs) ;; *) die "--pool-driver: auto | zfs | btrfs" ;; esac
case "$SSH_GATEWAY_PORT" in ''|*[!0-9]*) die "--ssh-gateway-port muss eine Zahl sein" ;; esac
case "$NEXUSD_PORT" in ''|*[!0-9]*) die "--nexusd-port muss eine Zahl sein" ;; esac
case "$RELAY_PORT" in ''|*[!0-9]*) die "--relay-port muss eine Zahl sein" ;; esac
[ "$RELAY_PORT" -ge 1024 ] && [ "$RELAY_PORT" -le 65535 ] || die "--relay-port: 1024-65535"
[ "$RELAY_PORT" != "$NEXUSD_PORT" ] || die "--relay-port darf nicht der Port von nexusd sein"
# Signierter Edge-Caddy: Binary, Eintrag, Signatur und Schluessel muessen da sein; der Schluessel ist ein oeffentlicher.
if [ -n "$EDGE_CADDY" ] || [ -n "$EDGE_CADDY_PUBKEY" ]; then
  [ -n "$EDGE_CADDY" ] && [ -n "$EDGE_CADDY_PUBKEY" ] || die "--edge-caddy und --edge-caddy-pubkey gehoeren zusammen"
  for f in "$EDGE_CADDY" "$EDGE_CADDY.entry.json" "$EDGE_CADDY.entry.json.sig" "$EDGE_CADDY_PUBKEY"; do
    [ -f "$f" ] && [ ! -L "$f" ] || die "Edge-Caddy: Datei fehlt oder ist ein Link: $f (erwartet: das Ergebnis von components/edge-caddy 'make build' und 'make sign')"
  done
  grep -q 'BEGIN PUBLIC KEY' "$EDGE_CADDY_PUBKEY" || die "$EDGE_CADDY_PUBKEY ist kein oeffentlicher PEM-Schluessel"
  grep -q 'PRIVATE KEY' "$EDGE_CADDY_PUBKEY" && die "$EDGE_CADDY_PUBKEY enthaelt einen PRIVATEN Schluessel - nur den oeffentlichen angeben"
fi
# Freigabeseite (B-04): Adresse und Herkunft gehoeren zusammen, die Herkunft ist https und NICHT die der Anmeldung
if [ -n "$APPROVAL_LISTEN" ] || [ -n "$APPROVAL_ORIGIN" ]; then
  [ -n "$APPROVAL_LISTEN" ] && [ -n "$APPROVAL_ORIGIN" ] || die "--approval-listen und --approval-origin gehoeren zusammen"
  [[ "$APPROVAL_LISTEN" =~ ^[][A-Za-z0-9.:-]+:[0-9]+$ ]] || die "--approval-listen: host:port erwartet"
  # Die Firewall (B-12) laesst cloudflared nur Loopback-Ports 18000-18999 erreichen: ein Tunnel zur Freigabeseite liefe sonst in einen Timeout.
  if [ "$INGRESS" = tunnel ] && { [[ "$APPROVAL_LISTEN" == 127.0.0.1:* ]] || [[ "$APPROVAL_LISTEN" == localhost:* ]]; }; then
    { [ "${APPROVAL_LISTEN##*:}" -ge 18000 ] && [ "${APPROVAL_LISTEN##*:}" -le 18999 ]; } || die "--approval-listen $APPROVAL_LISTEN: hinter dem Cloudflare-Tunnel muss der Port in 18000-18999 liegen (z. B. 127.0.0.1:18730); cloudflared erreicht sonst nichts (Firewall, B-12)"
  fi
  [[ "$APPROVAL_ORIGIN" =~ ^https://[a-z0-9.-]*[a-z][a-z0-9.-]*(:[0-9]+)?$ ]] || die "--approval-origin: https://hostname[:port] erwartet (ein Hostname, keine IP-Adresse, kein Pfad)"
  [ -z "$LOGIN_ORIGIN" ] || [ "${APPROVAL_ORIGIN%%:[0-9]*}" != "${LOGIN_ORIGIN%%:[0-9]*}" ] || die "--approval-origin darf nicht die Herkunft der Anmeldung sein (ADR-0017): eigener Hostname noetig"
  [ -z "$APPROVAL_CERT" ] || [ -r "$APPROVAL_CERT" ] || die "--approval-tls-cert nicht lesbar: $APPROVAL_CERT"
  [ -z "$APPROVAL_KEY" ] || [ -r "$APPROVAL_KEY" ] || die "--approval-tls-key nicht lesbar: $APPROVAL_KEY"
  { [ -n "$APPROVAL_CERT" ] && [ -n "$APPROVAL_KEY" ]; } || { [ -z "$APPROVAL_CERT" ] && [ -z "$APPROVAL_KEY" ]; } || die "--approval-tls-cert und --approval-tls-key gehoeren zusammen"
fi
_stack_img_re='^[a-z0-9][a-z0-9.-]*(:[0-9]+)?/[a-z0-9][a-z0-9._/-]*@sha256:[0-9a-f]{64}$'
[ -z "$STACK_FETCH_IMAGE" ] || [[ "$STACK_FETCH_IMAGE" =~ $_stack_img_re ]] || die "--stack-fetch-image: registry/repo@sha256:<64 hex> (mit Digest, kein Tag)"
[ -z "$STACK_BUILD_IMAGE" ] || [[ "$STACK_BUILD_IMAGE" =~ $_stack_img_re ]] || die "--stack-build-image: registry/repo@sha256:<64 hex> (mit Digest, kein Tag)"
[[ "$STACK_REGISTRY_PORT" =~ ^[0-9]+$ ]] && [ "$STACK_REGISTRY_PORT" -ge 1024 ] && [ "$STACK_REGISTRY_PORT" -le 65535 ] || die "--stack-registry-port: Port 1024-65535"
[ -z "$PANEL_EGRESS" ] || [[ "$PANEL_EGRESS" =~ ^[A-Za-z0-9.-]+:[0-9]+(,[A-Za-z0-9.-]+:[0-9]+)*$ ]] || die "--panel-egress: host:port, durch Komma getrennt"
[ -z "$EXPECTED_PORTS" ] || [[ "$EXPECTED_PORTS" =~ ^[0-9]+(,[0-9]+)*$ ]] || die "--expected-ports: Zahlen, durch Komma getrennt"
[ -z "$IMAGE_FINGERPRINT" ] || [[ "$IMAGE_FINGERPRINT" =~ ^[0-9a-f]{12,64}$ ]] || die "--image-fingerprint: hexadezimaler Fingerabdruck erwartet"
for p in "${ALLOW_TCP[@]:-}"; do
  [ -z "$p" ] || { case "$p" in *[!0-9]*) die "--allow-tcp: Zahl erwartet: $p" ;; esac; }
done
[[ "$BRIDGE_ADDR" =~ ^10\.[0-9]+\.[0-9]+\.1/(1[6-9]|2[0-8])$ ]] || die "--bridge-addr: 10.x.y.1/16..28 erwartet (Standard 10.77.0.1/24)"
BRIDGE_NET="${BRIDGE_ADDR%.1/*}.0/${BRIDGE_ADDR#*/}"
NEXUSD_BIN="$REPO_DIR/components/nexusd/bin/nexusd"
if [ "$DEV_REDEPLOY" = 1 ]; then # B-25: vor jeder Aenderung verweigern, nicht erst am Ende
  if _marker="$(prod_marker)"; then die "--dev-redeploy abgelehnt: $_marker existiert (Host mit echten Daten). Option weglassen."; fi
fi
incus_source_guard
SUDO_USER_NAME="${SUDO_USER:-}"
note "Debian 13, Repo $REPO_DIR, Bruecke $BRIDGE $BRIDGE_ADDR"
[ "$DRY_RUN" = 1 ] && note "TROCKENLAUF: es wird nichts veraendert."
[ -n "$SUDO_USER_NAME" ] && [ "$SUDO_USER_NAME" != root ] || note "Hinweis: SUDO_USER fehlt - kein Benutzer wird zur Gruppe opennexus hinzugefuegt."
if [ ! -x "$NEXUSD_BIN" ]; then
  note "Hinweis: $NEXUSD_BIN fehlt. Vorher bauen: (cd components/nexusd && make build)"
  [ "$DRY_RUN" = 1 ] || die "nexusd-Binary fehlt"
fi

if [ "$CHECK_ONLY" = 1 ]; then
  step "Voraussetzungen erfuellt (--check-only)"
  note "Nichts wurde veraendert."
  exit 0
fi

export DEBIAN_FRONTEND=noninteractive

# --------------------------------------------------------------------------
# 1. Basispakete aus Debian; danach Incus aus der Zabbly-Quelle (Drittquelle, Schluessel gepinnt)
# --------------------------------------------------------------------------
step "Debian-Pakete: nftables, conntrack, btrfs-progs, curl, gnupg, ca-certificates$([ "$INCUS_SOURCE" != debian ] || echo ', incus (Debian)')"
run apt-get update -q
# dnsmasq-base and apparmor are only Recommends of incus-base, but the cell bridge (DHCP/DNS) and the container profiles need them:
# a fresh Debian 13 VPS failed at `incus network create` (2026-12-03)
BASE_PKGS=(dnsmasq-base apparmor kmod nftables conntrack btrfs-progs curl gnupg ca-certificates restic openssh-client)
if [ "$INCUS_SOURCE" = debian ]; then BASE_PKGS=(incus "${BASE_PKGS[@]}"); fi
run apt-get install -y -q --no-install-recommends "${BASE_PKGS[@]}"

if [ "$INCUS_SOURCE" = debian ]; then
  step "Incus aus Debian (Standard; Zabbly nur mit --incus-source zabbly)"
  note "Incus $(incus --version 2>/dev/null | head -n1 || true) aus Debian; OCI-Container (ADR-0028) brauchen den Opt-in --incus-source zabbly"
else
step "Incus (OPT-IN: Drittquelle pkgs.zabbly.com/incus/$ZABBLY_CHANNEL, Version $ZABBLY_INCUS_VERSION, Schluessel gepinnt)"
# Debian 13 liefert Incus 6.0.4: zu alt fuer OCI-Images per Digest (ADR-0028). Die Quelle darf NUR die drei Incus-Pakete in genau
# einer Version liefern (wie B-13 bei cloudflared): sonst koennte der Schluesselinhaber bei jedem apt upgrade libc6 u. a. einschleusen = root.
ZKEYRING=/usr/share/keyrings/zabbly-incus.asc
# zabbly_key_check <datei>: genau EIN Schluessel, Fingerabdruck des Hauptschluessels == ZABBLY_KEY_FPR
zabbly_key_check() {
  local pubs fpr
  pubs="$(gpg --show-keys --with-colons "$1" | awk -F: '$1=="pub"{n++} END{print n+0}')"
  fpr="$(gpg --show-keys --with-colons "$1" | awk -F: '$1=="pub"{p=1;next} p&&$1=="fpr"{print $10; exit}')"
  [ "$pubs" = 1 ] && [ "$fpr" = "$ZABBLY_KEY_FPR" ]
}
if [ ! -f "$ZKEYRING" ]; then
  if [ "$DRY_RUN" = 1 ]; then
    note "wuerde https://pkgs.zabbly.com/key.asc laden, Fingerabdruck gegen $ZABBLY_KEY_FPR pruefen und nach $ZKEYRING legen"
  else
    ZTMP="$(mktemp)"
    curl -fsSL --proto '=https' --tlsv1.3 -o "$ZTMP" https://pkgs.zabbly.com/key.asc
    if ! zabbly_key_check "$ZTMP"; then
      rm -f "$ZTMP"
      die "Der Zabbly-Schluessel hat nicht den erwarteten Fingerabdruck $ZABBLY_KEY_FPR (oder enthaelt mehrere Schluessel). Nicht installiert. Pruefe https://github.com/zabbly/incus und passe ZABBLY_KEY_FPR bewusst an."
    fi
    install -m 0644 "$ZTMP" "$ZKEYRING"
    rm -f "$ZTMP"
    note "Zabbly-Schluessel installiert, Fingerabdruck stimmt"
  fi
else
  note "Schluessel vorhanden: $ZKEYRING - Fingerabdruck wird erneut geprueft"
  if [ "$DRY_RUN" = 1 ]; then
    note "(Trockenlauf: wuerde den Fingerabdruck von $ZKEYRING gegen $ZABBLY_KEY_FPR pruefen)"
  else
    zabbly_key_check "$ZKEYRING" || die "Der vorhandene Zabbly-Schluessel $ZKEYRING hat nicht den Fingerabdruck $ZABBLY_KEY_FPR. Nicht weitergemacht."
    note "Fingerabdruck stimmt"
  fi
fi
zabbly_apt_preferences | write_file "$APT_PREFS" 0644 root:root
zabbly_apt_source "$(. /etc/os-release && echo "${VERSION_CODENAME}")" "$(dpkg --print-architecture)" | write_file /etc/apt/sources.list.d/zabbly-incus.sources 0644 root:root

INCUS_PKG_VER="$(incus_pkg_version)"
if [ "$INCUS_PKG_VER" = "$ZABBLY_INCUS_VERSION" ]; then
  note "Incus $ZABBLY_INCUS_VERSION aus Zabbly ist schon installiert: nichts zu tun"
else
  if [ -n "$INCUS_PKG_VER" ]; then
    # Vorhandenes Incus (Debian 6.0.x oder eine andere Zabbly-Version): Daten in /var/lib/incus bleiben, es wird nicht neu initialisiert.
    note "ACHTUNG: Incus $INCUS_PKG_VER wird durch $ZABBLY_INCUS_VERSION ersetzt (Aktualisierung in-place, KEIN Downgrade moeglich)."
    note "Daten in $INCUS_DATA_DIR bleiben erhalten; es wird NICHT neu initialisiert."
    note "Sicherung vorab: Snapshot/Kopie von $INCUS_DATA_DIR und 'incus admin sql global .dump > sicherung.sql'"
    if incus_has_instances; then
      if [ "$DRY_RUN" = 1 ]; then
        note "(Trockenlauf: wuerde den SQL-Auszug nach /root/incus-sql-vor-umstieg-<zeit>.sql schreiben)"
      else
        INCUS_DUMP="/root/incus-sql-vor-umstieg-$(date +%Y%m%d-%H%M%S).sql"
        (umask 077; incus admin sql global .dump >"$INCUS_DUMP") && [ -s "$INCUS_DUMP" ] || die "SQL-Auszug der Incus-Datenbank fehlgeschlagen (laeuft der Daemon?). Nichts wurde veraendert."
        note "SQL-Auszug gesichert: $INCUS_DUMP (Kopie ausserhalb des Hosts ablegen)"
      fi
    fi
  fi
  run apt-get update -q
  run apt-get install -y -q --no-install-recommends "${ZABBLY_PINNED_PKGS[@]/%/=$ZABBLY_INCUS_VERSION}"
  if [ "$DRY_RUN" = 1 ]; then
    note "(Trockenlauf: danach: Version == $ZABBLY_INCUS_VERSION, Einheiten incus.service/incus-startup.service und die OpenNexus-Drop-ins, API-Erweiterung instance_oci; sonst Abbruch)"
  else
    apt-cache policy incus 2>/dev/null | sed 's/^/    | /'
    NEWVER="$(incus_pkg_version)"
    [ "$NEWVER" = "$ZABBLY_INCUS_VERSION" ] || die "Installiert ist nicht $ZABBLY_INCUS_VERSION (Version '$NEWVER'). Pruefe $APT_PREFS und die Quelle. Abbruch."
    run systemctl daemon-reload
    _msg="$(incus_dropin_check 0)" || die "Nach der Incus-Installation: $_msg. Abbruch (Firewall-Reihenfolge/OOM-Schutz duerfen nicht verloren gehen)."
    # Der Daemon muss nach dem Austausch wieder mit den vorhandenen Daten antworten (kein Neuaufbau)
    incus admin waitready --timeout 120 || die "Der Incus-Daemon antwortet nach der Aktualisierung nicht (journalctl -u incus). Daten liegen unveraendert in $INCUS_DATA_DIR."
    incus_oci_ok || die "Incus meldet die API-Erweiterung instance_oci nicht: OCI-Container waeren nicht nutzbar. Abbruch (incus query /1.0)."
    dpkg --compare-versions "$(incus --version | head -n1 | awk '{print $1}')" ge "$INCUS_MIN_VERSION" || die "incus --version ist kleiner als $INCUS_MIN_VERSION (gefunden: $(incus --version 2>&1 | head -n1)). Abbruch."
    note "Incus $(incus --version | head -n1) aus Zabbly, Daemon bereit, OCI-Erweiterungen vorhanden"
  fi
fi
fi

# --------------------------------------------------------------------------
# 2. Gruppe opennexus (Zugriff auf den nexusd-Socket) - NICHT incus-admin
# --------------------------------------------------------------------------
step "Gruppe opennexus"
if getent group opennexus >/dev/null; then note "Gruppe opennexus existiert"; else run groupadd --system opennexus; fi
if [ -n "$SUDO_USER_NAME" ] && [ "$SUDO_USER_NAME" != root ]; then
  if id -nG "$SUDO_USER_NAME" 2>/dev/null | tr ' ' '\n' | grep -qx opennexus; then
    note "$SUDO_USER_NAME ist schon in opennexus"
  else
    run usermod -aG opennexus "$SUDO_USER_NAME"
    note "$SUDO_USER_NAME muss sich neu anmelden, damit die Gruppe gilt."
  fi
fi

# HP-14: incus-user.socket ist ein zweiter Zugang zu Incus neben nexusd (Mitglieder der Gruppe incus bekommen eigene Projekte).
# OpenNexus braucht ihn nicht: abschalten; Mitglieder der Gruppe nur melden (der Betreiber entscheidet, nichts wird entfernt).
step "Zweiten Incus-Zugang abschalten (incus-user.socket, HP-14)"
if systemctl list-unit-files incus-user.socket >/dev/null 2>&1 && systemctl list-unit-files incus-user.socket | grep -q incus-user.socket; then
  run systemctl disable --now incus-user.socket incus-user.service
  run systemctl mask incus-user.socket
else
  note "incus-user.socket gibt es nicht"
fi
incus_members="$(getent group incus 2>/dev/null | cut -d: -f4)"
[ -z "$incus_members" ] || note "WARNUNG: Gruppe incus hat Mitglieder ($incus_members): mit incus-user.socket aus ohne Wirkung; entfernen mit gpasswd -d <benutzer> incus"

# --------------------------------------------------------------------------
# 3. Speicherpool: ZFS, wenn es sich laden laesst, sonst btrfs-Loop-Datei
# --------------------------------------------------------------------------
step "Speicherpool '$POOL_NAME'"
run install -d -m 0755 "$STATE_DIR"
CHOSEN=""
zfs_usable() {
  # ZFS nur, wenn das Modul schon laedt (kein stilles Nachinstallieren von DKMS-Modulen)
  have zpool && modprobe zfs 2>/dev/null
}
if [ "$POOL_DRIVER" != btrfs ]; then
  if zfs_usable; then
    CHOSEN=zfs
  elif [ "$POOL_DRIVER" = zfs ]; then
    note "zfsutils-linux ist Teil von 'contrib'; ZFS-Modul fuer den laufenden Kernel wird per DKMS gebaut."
    note "Pruefe, ob es installierbar ist ..."
    if apt-cache policy zfsutils-linux 2>/dev/null | grep -q 'Candidate: [0-9]' && apt-cache policy "linux-headers-$(uname -r)" 2>/dev/null | grep -q 'Candidate: [0-9]'; then
      run apt-get install -y -q "linux-headers-$(uname -r)" zfs-dkms zfsutils-linux
      if [ "$DRY_RUN" = 1 ] || zfs_usable; then CHOSEN=zfs; fi
    fi
    [ -n "$CHOSEN" ] || die "--pool-driver zfs: ZFS ist nicht installier- oder ladbar (contrib aktiv? Kernel-Header vorhanden?)"
  else
    note "ZFS ist nicht geladen/installiert; auto -> btrfs (ZFS aktiv erzwingen: --pool-driver zfs)."
  fi
fi
[ -n "$CHOSEN" ] || CHOSEN=btrfs
note ">>> Gewaehlt: $CHOSEN"

pool_exists() { have incus && incus storage show "$POOL_NAME" >/dev/null 2>&1; }
if pool_exists; then
  note "Incus-Pool '$POOL_NAME' existiert schon"
  # btrfs-Loop-Pool mit auto-Groesse: waechst mit der Platte (nie kleiner; die Datei ist duenn, belegt wird nur, was Zellen schreiben)
  IMG="$STATE_DIR/pool.img"
  if [ "$POOL_AUTO" = 1 ] && [ -f "$IMG" ] && mountpoint -q "$STATE_DIR/pool"; then
    _cur="$(( $(stat -c %s "$IMG") / 1073741824 ))"
    if [ "$POOL_SIZE_GB" -gt $(( _cur + 1 )) ]; then
      note "Pool-Datei waechst: ${_cur} GB -> ${POOL_SIZE_GB} GB"
      run truncate -s "${POOL_SIZE_GB}G" "$IMG"
      _loop="$(losetup -j "$IMG" | cut -d: -f1 | sed -n 1p)"
      [ -z "$_loop" ] || run losetup -c "$_loop"
      run btrfs filesystem resize max "$STATE_DIR/pool"
    fi
  fi
elif [ "$CHOSEN" = zfs ]; then
  run incus storage create "$POOL_NAME" zfs size="${POOL_SIZE_GB}GiB"
else
  # btrfs-Loop-Datei: Datei -> mkfs -> Einhaengepunkt (fstab, nofail) -> Subvolume -> Incus-Pool darauf
  IMG="$STATE_DIR/pool.img"
  MNT="$STATE_DIR/pool"
  [ -f "$IMG" ] || run truncate -s "${POOL_SIZE_GB}G" "$IMG"
  run chmod 0600 "$IMG"
  if [ -f "$IMG" ] && ! blkid -p "$IMG" >/dev/null 2>&1; then run mkfs.btrfs -q -L opennexus-pool "$IMG"; fi
  [ "$DRY_RUN" = 1 ] && [ ! -f "$IMG" ] && note "(mkfs.btrfs liefe auf $IMG)"
  run install -d -m 0755 "$MNT"
  FSTAB_LINE="$IMG $MNT btrfs loop,noatime,compress=zstd,nofail 0 0"
  if grep -qsF "$IMG $MNT btrfs" /etc/fstab; then note "fstab-Eintrag vorhanden"; else
    if [ "$DRY_RUN" = 1 ]; then note "wuerde in /etc/fstab eintragen: $FSTAB_LINE"; else printf '%s\n' "$FSTAB_LINE" >>/etc/fstab; fi
  fi
  run systemctl daemon-reload
  mountpoint -q "$MNT" || run mount "$MNT"
  [ -d "$MNT/incus" ] || run btrfs subvolume create "$MNT/incus"
  run incus storage create "$POOL_NAME" btrfs source="$MNT/incus"
fi

# --------------------------------------------------------------------------
# 3b. Image-Volume: nexusd entpackt OCI-Images als root; ohne Custom-Volume MIT Groessenlimit (Quota) verweigert es jeden
# Pull (BC-06, ocipull.go imagesVolumeQuota). Ohne diesen Schritt kann kein Container-Dienst und kein Compose-Stack starten.
# Incus: storage.images_volume muss auf ein vorhandenes Volume "<pool>/<volume>" zeigen; ein spaeteres Aendern
# verschiebt bereits gecachte Images in das neue Volume (und scheitert, wenn es dort nicht passt). Darum wird es hier
# gesetzt, bevor Images existieren. Einen schon gesetzten Wert aendern wir nie, Images loeschen wir nie.
# --------------------------------------------------------------------------
step "Image-Volume '$POOL_NAME/$IMAGES_VOLUME_NAME'"
# size_gib <incus-groesse>: "15GiB" / "10GB" / "512MiB" / "1TiB" / Bytes -> ganze GiB (abgerundet; 0 = leer/unbekannt)
size_gib() {
  awk -v s="$1" 'BEGIN {
    if (!match(s, /^[0-9.]+/)) { print 0; exit }
    n = substr(s, 1, RLENGTH) + 0; u = substr(s, RLENGTH + 1)
    if (u ~ /^T/) n *= 1024; else if (u ~ /^M/) n /= 1024; else if (u ~ /^K/) n /= 1048576; else if (u !~ /^G/) n /= 1073741824
    printf "%d\n", n }'
}
IMG_VOL_INFO="?"
img_vol_prepare() {
  local total="$POOL_SIZE_GB" want cur setting cursize _t op ov osize
  # Pool-Groesse: neuer Pool = POOL_SIZE_GB; bestehender Pool = von Incus gemeldet
  if have incus && pool_exists; then
    _t="$(incus storage info "$POOL_NAME" 2>/dev/null | awk '/total space:/ {print $NF}' | sed -n 1p)"
    [ -z "$_t" ] || [ "$(size_gib "$_t")" -lt 1 ] || total="$(size_gib "$_t")"
  fi
  if [ "$IMAGES_VOLUME_GB" = auto ]; then
    want=$(( total * 15 / 100 )); [ "$want" -ge 10 ] || want=10; [ "$want" -le 100 ] || want=100
    note "Quota auto: 15 % von ${total} GB Pool, begrenzt auf 10..100 -> ${want} GiB"
  else want="$IMAGES_VOLUME_GB"; fi

  if have incus && incus storage volume show "$POOL_NAME" "$IMAGES_VOLUME_NAME" >/dev/null 2>&1; then
    cursize="$(incus storage volume get "$POOL_NAME" "$IMAGES_VOLUME_NAME" size 2>/dev/null || true)"
    cur="$(size_gib "$cursize")"
    if [ "$cur" -lt 1 ]; then
      note "Volume $IMAGES_VOLUME_NAME hat KEIN Quota: setze size=${want}GiB"
      run incus storage volume set "$POOL_NAME" "$IMAGES_VOLUME_NAME" size="${want}GiB"
      cur="$want"
    elif [ "$IMAGES_VOLUME_GB" != auto ] && [ "$want" -gt "$cur" ]; then
      note "Volume waechst: ${cur} GiB -> ${want} GiB (schrumpfen tun wir nie)"
      run incus storage volume set "$POOL_NAME" "$IMAGES_VOLUME_NAME" size="${want}GiB"
      cur="$want"
    else
      note "Volume $IMAGES_VOLUME_NAME existiert (Quota ${cur} GiB): unveraendert"
    fi
    IMG_VOL_INFO="$POOL_NAME/$IMAGES_VOLUME_NAME, Quota ${cur} GiB"
  else
    run incus storage volume create "$POOL_NAME" "$IMAGES_VOLUME_NAME" size="${want}GiB"
    IMG_VOL_INFO="$POOL_NAME/$IMAGES_VOLUME_NAME, Quota ${want} GiB"
  fi

  setting=""  # Serverschluessel ueber "config show" lesen (stabil; "config get" mit einem Argument ist je nach Version mehrdeutig)
  if have incus; then setting="$(incus config show 2>/dev/null | sed -n "s/^[[:space:]]*storage\.images_volume:[[:space:]]*//p" | tr -d "'\"" | sed -n 1p)" || true; fi
  case "$setting" in */*) ;; *) setting="" ;; esac
  if [ -z "$setting" ]; then
    run incus config set storage.images_volume "$POOL_NAME/$IMAGES_VOLUME_NAME"
  elif [ "$setting" = "$POOL_NAME/$IMAGES_VOLUME_NAME" ]; then
    note "storage.images_volume ist schon $setting"
  else
    note "WARNUNG: storage.images_volume zeigt auf '$setting', nicht auf $POOL_NAME/$IMAGES_VOLUME_NAME: bleibt unveraendert."
    op="${setting%%/*}"; ov="${setting#*/}"
    osize="$(incus storage volume get "$op" "$ov" size 2>/dev/null || true)"
    if [ "$(size_gib "$osize")" -lt 1 ]; then
      note "WARNUNG: dieses Volume hat KEIN Quota: nexusd laedt keine Images (Abhilfe: incus storage volume set $op $ov size=<n>GiB)"
      IMG_VOL_INFO="$setting (vorhanden, bleibt), OHNE Quota: nexusd kann keine Images laden"
    else
      note "dieses Volume hat Quota $osize: nexusd kann damit arbeiten"
      IMG_VOL_INFO="$setting (vorhanden, bleibt), Quota $(size_gib "$osize") GiB"
    fi
  fi
}
img_vol_prepare

# --------------------------------------------------------------------------
# 4. Netzwerk: eigene Bruecke fuer Zellen (nur IPv4, NAT, DHCP/DNS durch Incus)
# --------------------------------------------------------------------------
step "Zellenbruecke $BRIDGE ($BRIDGE_ADDR)"
if have incus && incus network show "$BRIDGE" >/dev/null 2>&1; then
  note "Bruecke existiert"
else
  run incus network create "$BRIDGE" ipv4.address="$BRIDGE_ADDR" ipv4.nat=true ipv4.dhcp=true ipv6.address=none
fi
# Adressfilter je Zelle (B-02: security.mac/ipv4/ipv6_filtering) braucht bridge netfilter; ohne das Modul
# startet keine Zelle ("security.ipv6_filtering requires bridge netfilter"). Dauerhaft und sofort laden.
write_file /etc/modules-load.d/opennexus.conf 0644 root:root <<'EOF'
br_netfilter
EOF
run modprobe br_netfilter
# Das Standardprofil bekommt KEIN Netz und KEINEN Datentraeger: nexusd gibt jeder Zelle
# ihre Geraete ausdruecklich mit (feste Adresse, Port-Isolation, Groessenlimit).

# --------------------------------------------------------------------------
# 4b. Kernelmodule sperren: seltene Protokolle (BC-30, Betreiberentscheidung 2026-12-06)
# --------------------------------------------------------------------------
# Der Kernel laedt das Modul einer Socket-Familie oder eines Protokolls beim ersten socket()-Aufruf selbst nach (Alias net-pf-N,
# net-pf-2-proto-M), ohne Capability. Die Seccomp-Sperre von nexusd gilt nicht fuer 32-Bit-Programme (liblxc legt die socket-Regeln
# auf i386 nicht an) und nicht fuer Protokolle INNERHALB von AF_INET/AF_INET6 (SCTP, DCCP, L2TP). Darum hier auf dem Host: ein
# Modul, das ein Hosting-Host nie braucht, laesst sich nicht mehr laden, fuer jede ABI und fuer jede Zelle.
# `install <modul> /bin/false` statt nur `blacklist`: blacklist haelt nur Alias-Ladevorgaenge auf, ein ausdrueckliches
# `modprobe <modul>` ginge durch; mit `install` scheitern beide (der Aufruf liefert dem Programm EAFNOSUPPORT/ENOPROTOOPT).
# Jedes Modul steht einzeln, auch Abhaengige (kmod wendet install nur auf den genannten Namen an).
# NICHT gesperrt, weil Incus/Netz/Mail/DNS sie brauchen: bridge, llc und stp (die Bruecke haengt an llc; gesperrt wird nur llc2 =
# AF_LLC), veth, tun, overlay, btrfs, zfs, nf_*/nft_*/xt_*, nfnetlink, br_netfilter, vxlan, ppp_generic, af_packet,
# af_unix, af_key/xfrm (IPsec-Gateways), fuse, loop. wireguard ist gesperrt (ADR-0029: kein WireGuard, Transport ist mTLS 1.3). Bluetooth, vsock-Transporte u. a. sind nur auf Hosts ohne diese Hardware/Nutzung
# gesperrt: OpenNexus-Zellen sind Container, Incus-VMs (vhost_vsock, Agent ueber vsock) werden nicht verwendet.
# Bereits geladene Module bleiben geladen (Neustart oder rmmod); nur das Nachladen ist gesperrt. 32-Bit-Programme bleiben erlaubt.
# DIE LISTE steht in EINER Datei (components/nexusd/internal/modblock/blocklist.txt, Gruppen core / af_alg / vsock): dieses Skript
# schreibt daraus die modprobe.d-Datei, nexusd prueft aus derselben (eingebetteten) Datei die Basispruefung kernel.modules_blocked.
# Ausnahmen (nur zwei Gruppen, jede sichtbar): /etc/opennexus/kmod-exceptions, gelesen von nexusd und in der Basispruefung gemeldet.
#   vsock   (BC-40): IMMER gesperrt, ausser mit --allow-vsock (Host, der vsock wirklich braucht: Hypervisor-Verwaltungskanal).
#   af_alg  (BC-43): nicht gesperrt, wenn der Host sie selbst nutzt (LUKS/dm-crypt: lsblk/dmsetup/crypttab), ausser mit --force-af-alg.
KMOD_LIST="$REPO_DIR/components/nexusd/internal/modblock/blocklist.txt"
KMOD_EXC_FILE=/etc/opennexus/kmod-exceptions
CRYPTTAB=/etc/crypttab; LSBLK=lsblk; DMSETUP=dmsetup
[ -r "$KMOD_LIST" ] || die "Sperrliste fehlt: $KMOD_LIST"
# kmod_group <gruppe>: die Module einer Gruppe der Liste
kmod_group() { awk -v g="$1" '/^[[:space:]]*#/ || /^[[:space:]]*$/ {next} /^\[/ {cur=substr($0,2,length($0)-2); next} cur==g {print $1}' "$KMOD_LIST"; }
# af_alg_in_use: nutzt der Host die Kernel-Krypto-API selbst (verschluesselte Platte)? Ja, wenn crypttab Eintraege hat oder ein crypt-Geraet laeuft.
af_alg_in_use() {
  grep -qvE '^[[:space:]]*(#|$)' "$CRYPTTAB" 2>/dev/null && return 0
  have "$LSBLK" && "$LSBLK" -rno TYPE 2>/dev/null | grep -qx crypt && return 0
  have "$DMSETUP" && "$DMSETUP" ls --target crypt 2>/dev/null | grep -qvE '^(No devices found)?$' && return 0
  return 1
}
# kmod_exceptions: die Gruppen, die dieser Lauf NICHT sperrt (eine je Zeile)
kmod_exceptions() {
  [ "$ALLOW_VSOCK" != 1 ] || echo vsock
  if [ "$FORCE_AF_ALG" != 1 ] && af_alg_in_use; then echo af_alg; fi
}
kmod_block_list() {
  local exc g; exc="$(kmod_exceptions)"
  kmod_group core
  for g in af_alg vsock; do grep -qx "$g" <<<"$exc" || kmod_group "$g"; done
}
kmod_block_conf() {
  printf '%s\n' '# Von scripts/host-setup.sh erzeugt (BC-30, ADR-0028) aus components/nexusd/internal/modblock/blocklist.txt: seltene Socket-Familien/Protokolle koennen nicht nachgeladen werden.' \
    '# `install ... /bin/false` gilt fuer Alias-Ladevorgaenge (socket()) UND fuer ausdrueckliches modprobe. Bereits geladene Module bleiben.' \
    '# Nicht von Hand kuerzen: nexusd prueft die ganze Liste (Basispruefung kernel.modules_blocked). Ausnahmen nur ueber host-setup.sh (--allow-vsock, --force-af-alg).' \
    '# update-initramfs uebernimmt modprobe.d: nach jeder Aenderung `update-initramfs -u` (host-setup.sh tut das, wenn vorhanden).'
  local m; for m in $(kmod_block_list); do printf 'install %s /bin/false\n' "$m"; done
}
kmod_exceptions_conf() {
  printf '%s\n' '# Von scripts/host-setup.sh erzeugt: Gruppen der Modulsperre, die dieser Betreiber BEWUSST nicht sperrt (BC-40, BC-43).' \
    '# nexusd liest diese Datei und meldet die Ausnahme sichtbar in node.baseline (kernel.modules_blocked). Keine Gruppe = nichts ausgenommen.'
  local g; for g in $(kmod_exceptions); do
    case "$g" in
      vsock) printf '%s\n' '# --allow-vsock: vsock (AF_VSOCK) bleibt fuer Container offen (Hypervisor-Kanal, an nftables vorbei)' ;;
      af_alg) printf '%s\n' '# Host nutzt AF_ALG (verschluesselte Platte, BC-43); mit --force-af-alg wird trotzdem gesperrt' ;;
    esac
    printf '%s\n' "$g"
  done
}
step "Kernelmodule: $(kmod_block_list | wc -l) seltene Protokollmodule gesperrt (/etc/modprobe.d/opennexus-blocklist.conf)"
if [ "$ALLOW_VSOCK" = 1 ]; then
  note "ACHTUNG --allow-vsock: vsock bleibt OFFEN (Betreiber-Ausnahme, BC-40), in $KMOD_EXC_FILE eingetragen und in der Basispruefung sichtbar"
fi
if [ "$FORCE_AF_ALG" != 1 ] && af_alg_in_use; then
  note "WARNUNG: dieser Host nutzt die Kernel-Krypto-API (verschluesselte Platte: dm-crypt/LUKS/crypttab): af_alg/algif_* werden NICHT gesperrt (BC-43)."
  note "         Folge: fuer 32-Bit-Programme in Containern bleibt AF_ALG erreichbar. Trotzdem sperren: --force-af-alg (vorher Test-Neustart planen, siehe docs/betrieb/installation.md)."
fi
_old_conf="$(cksum /etc/modprobe.d/opennexus-blocklist.conf 2>/dev/null || true)"
kmod_block_conf | write_file /etc/modprobe.d/opennexus-blocklist.conf 0644 root:root
kmod_exceptions_conf | write_file "$KMOD_EXC_FILE" 0644 root:root
# update-initramfs kopiert modprobe.d in die Initramfs: nach einer Aenderung neu bauen (nur im echten Lauf, nur wenn vorhanden)
if [ "$DRY_RUN" = 1 ]; then
  if have update-initramfs; then note "wuerde nach einer Aenderung der Sperrdatei ausfuehren: update-initramfs -u"; fi
elif have update-initramfs && [ "$_old_conf" != "$(cksum /etc/modprobe.d/opennexus-blocklist.conf 2>/dev/null || true)" ]; then
  run update-initramfs -u
fi
_loaded=""
for _m in $(kmod_block_list); do grep -q "^${_m} " /proc/modules 2>/dev/null && _loaded="$_loaded $_m"; done
[ -z "$_loaded" ] || note "PFLICHT: gesperrte Module sind geladen ($_loaded ): die Sperre wirkt erst nach NEUSTART (oder rmmod). Bis dahin ist die Basispruefung kernel.modules_blocked rot und nexusd verweigert Image-Dienste."
# Probe with a blocked module that is NOT loaded: for a loaded one, modprobe -n prints nothing (false alarm otherwise)
_probe=""
for _m in $(kmod_block_list); do
  case " $_loaded " in *" $_m "*) continue ;; esac
  grep -qx "$_m" <<<"$(kmod_exceptions)" || { _probe="$_m"; break; }
done
if [ "$DRY_RUN" != 1 ] && [ -n "$_probe" ] && have modprobe && ! modprobe -n -v "$_probe" 2>&1 | grep -q '/bin/false'; then
  note "WARNUNG: modprobe -n -v $_probe zeigt die Sperre nicht: /etc/modprobe.d/opennexus-blocklist.conf wirkt nicht"
fi
note "Nach dem Lauf: NEUSTART des Hosts (Pflichtschritt), dann Pruefung: node.baseline (kernel.modules_blocked gruen), modprobe -n -v af_alg, grep -E 'vsock|af_alg' /proc/modules"

# --------------------------------------------------------------------------
# 5. Firewall des Hosts (nftables): eingehend alles zu ausser Erlaubtem
# --------------------------------------------------------------------------
step "Firewall: Tabelle inet opennexus_host (eingehend gesperrt, Ausgang des Tunnel-Benutzers begrenzt)"
# Der Benutzer cloudflared muss existieren, bevor eine Regel ihn nennt (nft loest den Namen beim Laden auf).
if [ "$INGRESS" = tunnel ]; then
  if getent passwd cloudflared >/dev/null; then note "Benutzer cloudflared existiert"; else run useradd --system --home-dir /nonexistent --shell /usr/sbin/nologin cloudflared; fi
else
  note "Direktbetrieb (HP-02): kein Benutzer cloudflared, keine Tunnel-Regeln."
fi
# SSH (22) bleibt offen, sonst sperrst du dich auf einer entfernten VM aus. Web (80/443) braucht
# NICHT eingehend offen zu sein: die Domains laufen ueber den ausgehenden Cloudflare Tunnel.
PORTS="22"
[ -z "$APPROVAL_LISTEN" ] || PORTS="$PORTS, ${APPROVAL_LISTEN##*:}" # die Freigabeseite von nexusd muss von aussen erreichbar sein
for p in "${ALLOW_TCP[@]:-}"; do [ -z "$p" ] || PORTS="$PORTS, $p"; done
# WICHTIG bei VirtualBox-NAT-Portweiterleitung (z. B. Windows -> VM:5173 fuer die Dev-UI): der weitergeleitete
# Port muss hier offen sein, sonst ist die UI vom Host aus nicht mehr erreichbar -> --allow-tcp 5173
case " $PORTS, " in *" 5173,"*) ;; *) note "Hinweis: Port 5173 (Dev-UI) ist NICHT offen. Fuer Zugriff vom Windows-Host: --allow-tcp 5173" ;; esac
[ "$SSH_GATEWAY_PORT" = 0 ] || PORTS="$PORTS, $SSH_GATEWAY_PORT"
# Port 53 nur auf ausdruecklichen Wunsch (--public-dns); die Weiterleitung in p-dns setzt node.ports.set, nicht dieses Skript.
DNS_RULES=""
[ "$DNS_PUBLIC" = 0 ] || DNS_RULES="iifname != \"$BRIDGE\" meta l4proto { tcp, udp } th dport 53 accept   # Nameserver (p-dns)"
# Worker (ADR-0029): Port 7701 nur fuer die Adressen des Hauptservers, nie aus der Zellenbruecke.
# Die Adressen stehen in Mengen, die /etc/opennexus/worker-panel.nft fuellt (MN-31): `opennexus node panel-address --set` aendert sie
# ohne host-setup. Nach dem Beitritt gilt node.json (panelAddresses aus der Beitrittsdatei bzw. dem letzten panel-address), sonst --worker-from.
WORKER_RULES=""
WORKER_SETS=""
if [ "$WORKER" = 1 ] || [ -n "$WORKER_FROM" ]; then
  PANEL_FROM="$WORKER_FROM"
  if [ -f "$STATE_DIR/nexusd/node.json" ] && [ -x "$NEXUSD_BIN" ]; then
    FROM_NODE="$("$NEXUSD_BIN" node panel-address --state-dir "$STATE_DIR/nexusd" 2>/dev/null | paste -sd, -)"
    [ -z "$FROM_NODE" ] || PANEL_FROM="$FROM_NODE"
  fi
  W4=""; W6=""
  IFS=, read -r -a WF <<<"$PANEL_FROM"
  for a in "${WF[@]}"; do
    case "$a" in
      *[!0-9a-fA-F:.]*|"") die "--worker-from: '$a' ist keine IP-Adresse" ;;
      *:*) W6="${W6:+$W6, }$a" ;;
      *.*) W4="${W4:+$W4, }$a" ;;
      *) die "--worker-from: '$a' ist keine IP-Adresse" ;;
    esac
  done
  WORKER_SETS="set worker_panel4 { type ipv4_addr; }   # Hauptserver (worker-panel.nft)
	set worker_panel6 { type ipv6_addr; }"
  WORKER_RULES="iifname != \"$BRIDGE\" ip saddr @worker_panel4 tcp dport 7701 accept   # Worker: mTLS 1.3 vom Hauptserver
		iifname != \"$BRIDGE\" ip6 saddr @worker_panel6 tcp dport 7701 accept"
  write_file "$CONF_DIR/worker-panel.nft" 0644 root:root <<EOF
# Von scripts/host-setup.sh bzw. \`opennexus node panel-address\` erzeugt: wer Port 7701 erreichen darf (ADR-0029).
flush set inet opennexus_host worker_panel4
flush set inet opennexus_host worker_panel6
$([ -z "$W4" ] || echo "add element inet opennexus_host worker_panel4 { $W4 }")
$([ -z "$W6" ] || echo "add element inet opennexus_host worker_panel6 { $W6 }")
EOF
fi
# Resolver des Hosts (aus /etc/resolv.conf): oft der Router im privaten Netz (192.168.x.1). cloudflared darf
# DNS genau an diese Adressen fragen, sonst findet er Cloudflare nicht; alles andere ins private Netz bleibt zu (B-12).
CF_RESOLVERS="$(awk '$1=="nameserver" && $2 ~ /^[0-9.]+$/ && $2 !~ /^127\./ {print $2}' /etc/resolv.conf 2>/dev/null | paste -sd, -)"
CF_DNS_RULE=""
CF_OUT_RULES=""
if [ "$INGRESS" = tunnel ]; then
  CF_OUT_RULES='# B-12: cloudflared ist ferngesteuert (Hostnamen und Ursprung stehen im Cloudflare-Konto). Wer das Konto
		# hat, darf trotzdem nur den vorgesehenen Ursprung auf Loopback (18000-18999, ingress.tunnel.set), seinen
		# eigenen Metrik-Port und den Resolver erreichen: weder nexusd noch die Control Plane noch Zellen,
		# private Netze oder den Metadatendienst.
		meta skuid "cloudflared" oifname "lo" tcp dport { 18000-18999, 20241 } accept
		meta skuid "cloudflared" oifname "lo" udp dport 53 accept
		meta skuid "cloudflared" oifname "lo" tcp dport 53 accept
		meta skuid "cloudflared" oifname "lo" drop'
fi
if [ "$INGRESS" = tunnel ] && [ -n "$CF_RESOLVERS" ]; then
  CF_DNS_RULE="meta skuid \"cloudflared\" ip daddr { $CF_RESOLVERS } meta l4proto { udp, tcp } th dport 53 accept"
fi
CF_PRIVATE_RULE=""
[ "$INGRESS" != tunnel ] || CF_PRIVATE_RULE='meta skuid "cloudflared" ip daddr { 10.0.0.0/8, 172.16.0.0/12, 192.168.0.0/16, 169.254.0.0/16, 100.64.0.0/10, 127.0.0.0/8 } drop'
write_file "$CONF_DIR/host.nft" 0644 root:root <<EOF
# Von scripts/host-setup.sh erzeugt. Nur die eigene Tabelle; Incus und nexusd haben eigene.
# Die Zellen-Regeln (Ausgang, Port 25, Isolation) pflegt nexusd in der Tabelle "opennexus".
add table inet opennexus_host
delete table inet opennexus_host
table inet opennexus_host {
	$WORKER_SETS
	chain input {
		type filter hook input priority -10; policy drop;
		ct state established,related accept
		ct state invalid drop
		iif "lo" accept
		meta l4proto { icmp, ipv6-icmp } accept
		# Stack-Netze (ADR-0030): nexusd legt je Stack eine Bruecke "n-<12 Zeichen>" an. Der Host gibt
		# ihr nur DHCP und DNS (dnsmasq der Bruecke); alles andere faellt hier, BEVOR die Regeln fuer
		# SSH und Ports greifen. Ein accept in der Tabelle von nexusd hebt ein drop hier NICHT auf.
		iifname "n-*" udp dport { 53, 67 } accept
		iifname "n-*" tcp dport 53 accept
		iifname "n-*" drop
		iifname != "$BRIDGE" udp sport 67 udp dport 68 accept   # DHCP-Client des Hosts
		# SSH und konfigurierte Ports: NIE aus der Zellenbruecke (B-10). Eine Zelle erreicht
		# den Host nur fuer DHCP und DNS, nicht sshd, nicht die Dev-Oberflaeche.
		iifname != "$BRIDGE" tcp dport { $PORTS } accept
		$DNS_RULES
		$WORKER_RULES
		# Die Zellen duerfen vom Host nur DHCP und DNS (Incus-dnsmasq auf der Bruecke):
		iifname "$BRIDGE" udp dport { 53, 67 } accept
		iifname "$BRIDGE" tcp dport 53 accept
	}
	chain output {
		type filter hook output priority -10; policy accept;
		$CF_OUT_RULES
		$CF_DNS_RULE
		$CF_PRIVATE_RULE
	}
}
EOF
write_file /etc/systemd/system/opennexus-host-firewall.service 0644 root:root <<'EOF'
[Unit]
Description=OpenNexus host firewall (nftables table inet opennexus_host)
DefaultDependencies=no
Before=network-pre.target
Wants=network-pre.target
After=local-fs.target

[Service]
Type=oneshot
RemainAfterExit=yes
ExecStart=/usr/sbin/nft -f /etc/opennexus/host.nft
# Worker: Adressen des Hauptservers (MN-31); fehlt die Datei, bleibt Port 7701 zu
ExecStartPost=-/usr/sbin/nft -f /etc/opennexus/worker-panel.nft
ExecStop=/usr/sbin/nft delete table inet opennexus_host

[Install]
WantedBy=sysinit.target
EOF
run systemctl daemon-reload
run systemctl enable opennexus-host-firewall.service
if [ "$DRY_RUN" = 1 ]; then
  note "(Wuerde die Firewall jetzt laden. SSH-Port 22 ist offen.)"
else
  /usr/sbin/nft -c -f "$CONF_DIR/host.nft" || die "nft-Pruefung der Regeln fehlgeschlagen"
  systemctl restart opennexus-host-firewall.service
fi

# --------------------------------------------------------------------------
# 5b. sshd des Hosts haerten (HP-06): Drop-in mit PQ-Hybrid-Kex, AEAD-Chiffren, Etm-MACs; Schluessel statt Passwort
# --------------------------------------------------------------------------
SSH_STATE="nicht angefasst (--no-ssh-hardening)"
if [ "$SSH_HARDEN" = 1 ]; then
  step "sshd haerten ($SSH_DROPIN)"
  # Nur, was der installierte OpenSSH wirklich kennt (ssh -Q kex): Debian 13 (OpenSSH 10.0) kennt mlkem768x25519-sha256 und beide
  # sntrup761x25519-sha512-Namen. Ohne ssh (Trockenlauf auf einem Fremdsystem) gilt die feste Liste.
  ssh_supported() { # <ssh -Q Art> <gewuenschte Namen...>: gewuenschte Reihenfolge, nur Unterstuetztes
    local kind="$1" have_list out="" n; shift
    if have ssh; then have_list="$(ssh -Q "$kind" 2>/dev/null || true)"; else have_list="$(printf '%s\n' "$@")"; fi
    for n in "$@"; do if grep -qxF "$n" <<<"$have_list"; then out="${out:+$out,}$n"; fi; done
    printf '%s' "$out"
  }
  SSH_KEX="$(ssh_supported kex mlkem768x25519-sha256 sntrup761x25519-sha512 sntrup761x25519-sha512@openssh.com)"
  SSH_CIPHERS="$(ssh_supported cipher chacha20-poly1305@openssh.com aes256-gcm@openssh.com)"
  SSH_MACS="$(ssh_supported mac hmac-sha2-512-etm@openssh.com hmac-sha2-256-etm@openssh.com)"
  # Passwort-Anmeldung (Standard: unveraendert). Eigenes Drop-in 01-; das 00- enthaelt keine Passwort-Schluesselwoerter (scripts/lib/sshpw.sh).
  # shellcheck source=lib/sshpw.sh
  . "$REPO_DIR/scripts/lib/sshpw.sh"
  SSH_PW_OFF=0; SSH_PW_NEW=0; SSH_KEX_WARNED=0
  [ "$SSH_KEEP_PASSWORD" != 1 ] || note "--ssh-keep-password: ohne Wirkung, Passwort-Anmeldung bleibt jetzt ohnehin Standard."
  if [ -f "$SSH_DROPIN" ] && grep -qiE '^[[:space:]]*PasswordAuthentication[[:space:]]+no' "$SSH_DROPIN"; then
    # Migration: Host, der mit dem alten Standard eingerichtet wurde - die damalige Entscheidung bleibt, nie still wieder einschalten
    note "Migration: das alte Drop-in schaltete die Passwort-Anmeldung ab; diese Wahl bleibt ($SSH_PW_DROPIN). Wieder einschalten: sudo opennexus ssh password on"
    sshpw_content | write_file "$SSH_PW_DROPIN" 0644 root:root
    SSH_PW_OFF=1
  elif [ "$SSH_DISABLE_PASSWORD" = 1 ]; then
    if SSH_KEY_USERS="$(sshpw_key_users "${SUDO_USER_NAME:-}")"; then
      note "authorized_keys vorhanden fuer: $SSH_KEY_USERS - Passwort-Anmeldung wird abgeschaltet ($SSH_PW_DROPIN). Wieder einschalten: sudo opennexus ssh password on"
      [ -f "$SSH_PW_DROPIN" ] || SSH_PW_NEW=1
      sshpw_content | write_file "$SSH_PW_DROPIN" 0644 root:root
      SSH_PW_OFF=1
    else
      note "WARNUNG: weder root noch ${SUDO_USER_NAME:-der aufrufende Benutzer} hat einen gueltigen Schluessel in ~/.ssh/authorized_keys: Passwort-Anmeldung wird NICHT abgeschaltet (kein Aussperren). Schluessel eintragen (ssh-copy-id) und erneut ausfuehren."
    fi
  elif [ -f "$SSH_PW_DROPIN" ]; then
    SSH_PW_OFF=1   # frueher bewusst abgeschaltet (opennexus ssh password off): bleibt
  fi
  SSH_PW_TXT="$([ "$SSH_PW_OFF" = 1 ] && echo AUS || echo AN)"
  # Klassischer Kex (Opt-in, eigenes Drop-in; scripts/lib/sshkex.sh). Ein vorhandenes Drop-in bleibt immer erhalten (nie still entfernt).
  # shellcheck source=lib/sshkex.sh
  . "$REPO_DIR/scripts/lib/sshkex.sh"
  SSHKEX_DROPIN="$SSH_KEX_DROPIN"
  SSH_KEX_NEW=0; SSH_CLASSIC_ON=0
  if [ -f "$SSH_KEX_DROPIN" ]; then
    SSH_CLASSIC_ON=1; note "klassischer Kex ist erlaubt und bleibt es ($SSH_KEX_DROPIN). Wieder nur PQ: sudo opennexus ssh kex classic-off"
  elif [ "$SSH_CLASSIC_KEX" = 1 ]; then
    SSH_CLASSIC_ON=1; SSH_KEX_NEW=1
  fi
  SSH_KEX_TXT="$([ "$SSH_CLASSIC_ON" = 1 ] && echo 'klassisch erlaubt (opennexus ssh kex classic-off)' || echo 'nur PQ')"
  # Erste Einschraenkung auf PQ-only auf einem Host, der klassischen Kex noch zulaesst: Clients ohne PQ-Kex (Windows' OpenSSH 9.5) sperren sich aus.
  if [ ! -f "$SSH_DROPIN" ] && [ "$SSH_CLASSIC_ON" = 0 ] && SSH_KEX_BEFORE="$(sshkex_effective)" && sshkex_has_classic "$SSH_KEX_BEFORE"; then
    note "WARNUNG: sshd erlaubt heute klassischen Kex ($SSH_KEX_BEFORE). Dieser Lauf beschraenkt ihn auf PQ-Hybride."
    note "WARNUNG: Clients ohne PQ-Kex verbinden sich danach NICHT mehr - z. B. Windows' eingebautes OpenSSH 9.5 (OpenSSH_for_Windows_9.5p2). Vorher am Client 'ssh -Q kex' pruefen."
    note "WARNUNG: Eine ZWEITE Anmeldung testen, bevor diese Sitzung geschlossen wird. Rueckweg: sudo opennexus ssh kex classic-on (oder Konsole des Anbieters)."
    SSH_KEX_WARNED=1
  fi
  if [ -z "$SSH_KEX" ]; then
    note "WARNUNG: der installierte OpenSSH kennt keinen PQ-Hybrid-Kex (ssh -Q kex): sshd bleibt unveraendert."
    SSH_STATE="NICHT gehaertet (OpenSSH ohne PQ-Kex)"
  else
    [ "$SSH_KEX_NEW" = 0 ] || sshkex_content | write_file "$SSH_KEX_DROPIN" 0644 root:root
    # Dateiname 00-: sshd nimmt je Schluesselwort den ERSTEN Treffer, also gewinnt dieses Drop-in vor 50-cloud-init.conf & Co.
    write_file "$SSH_DROPIN" 0644 root:root <<EOF
# Von scripts/host-setup.sh erzeugt (HP-06). Entfernen = alte Vorgaben (Rueckweg: Konsole des Anbieters).
# Hybrid aus ML-KEM-768/Streamlined NTRU Prime + X25519: ein Mitschnitt von heute ist auch gegen spaetere Quantenrechner sicher.
# Clients vor OpenSSH 9.0 (alte PuTTY/Termius-Staende) verbinden sich damit NICHT mehr: vorher am Client "ssh -Q kex" pruefen.
KexAlgorithms $SSH_KEX
Ciphers ${SSH_CIPHERS:-chacha20-poly1305@openssh.com}
MACs ${SSH_MACS:-hmac-sha2-512-etm@openssh.com}
EOF
    if [ "$DRY_RUN" = 1 ]; then
      note "(Trockenlauf: wuerde danach 'sshd -t' pruefen und ssh neu laden; bei Fehler wird das Drop-in wieder entfernt.)"
      SSH_STATE="gehaertet (Trockenlauf): Kex $SSH_KEX [$SSH_KEX_TXT]; Passwort-Anmeldung: $SSH_PW_TXT"
      [ "$SSH_KEX_WARNED" != 1 ] || SSH_STATE="$SSH_STATE - ACHTUNG: Clients ohne PQ-Kex (Windows' OpenSSH 9.5) waeren ausgesperrt; Rueckweg: opennexus ssh kex classic-on"
    else
      SSHT_ERR="$(mktemp)"
      if /usr/sbin/sshd -t 2>"$SSHT_ERR"; then
        systemctl reload ssh.service 2>/dev/null || systemctl reload sshd.service 2>/dev/null || note "WARNUNG: sshd konnte nicht neu geladen werden (systemctl reload ssh): das Drop-in gilt erst nach dem naechsten Laden."
        SSH_STATE="gehaertet: Kex $SSH_KEX [$SSH_KEX_TXT]; Passwort-Anmeldung: $SSH_PW_TXT"
        [ "$SSH_KEX_WARNED" != 1 ] || SSH_STATE="$SSH_STATE - ACHTUNG: Clients ohne PQ-Kex (Windows' OpenSSH 9.5) sind ausgesperrt; Rueckweg: opennexus ssh kex classic-on"
        note "sshd -t ok, ssh neu geladen. Bestehende Sitzungen bleiben. NICHT abmelden, bevor eine ZWEITE Sitzung mit Schluessel funktioniert."
      else
        rm -f "$SSH_DROPIN"
        [ "$SSH_PW_NEW" = 1 ] && rm -f "$SSH_PW_DROPIN"
        [ "$SSH_KEX_NEW" = 1 ] && rm -f "$SSH_KEX_DROPIN"
        note "sshd -t meldet einen Fehler ($(tr '\n' ' ' <"$SSHT_ERR")): Drop-in wieder entfernt, sshd unveraendert."
        SSH_STATE="NICHT gehaertet (sshd -t schlug fehl)"
      fi
      rm -f "$SSHT_ERR"
    fi
  fi
fi

# --------------------------------------------------------------------------
# 6. cloudflared aus Cloudflares signiertem apt-Repository (DRITTQUELLE)
# --------------------------------------------------------------------------
if [ "$INGRESS" = direct ]; then
  step "cloudflared: entfaellt (--ingress direct, Standard; HP-02)"
  note "Keine Drittquelle pkg.cloudflare.com, kein Paket, kein Benutzer, kein Dienst. Tunnel nur mit --ingress tunnel."
else
step "cloudflared (Drittquelle pkg.cloudflare.com, Schluessel gepinnt; --ingress tunnel)"
KEYRING=/usr/share/keyrings/cloudflare-main.gpg
if [ ! -f "$KEYRING" ]; then
  if [ "$DRY_RUN" = 1 ]; then
    note "wuerde https://pkg.cloudflare.com/cloudflare-main.gpg laden, Fingerabdruck gegen $CLOUDFLARE_KEY_FPR pruefen und nach $KEYRING legen"
  else
    TMPK="$(mktemp)"
    curl -fsSL --proto '=https' --tlsv1.3 -o "$TMPK" https://pkg.cloudflare.com/cloudflare-main.gpg
    FPRS="$(gpg --show-keys --with-colons "$TMPK" | awk -F: '$1=="fpr"{print $10}')"
    if ! printf '%s\n' "$FPRS" | grep -qx "$CLOUDFLARE_KEY_FPR"; then
      rm -f "$TMPK"
      die "Fingerabdruck des Cloudflare-Schluessels weicht ab (erwartet $CLOUDFLARE_KEY_FPR, gefunden: $(echo $FPRS)). Nicht installiert. Pruefe die Cloudflare-Dokumentation und passe CLOUDFLARE_KEY_FPR bewusst an."
    fi
    install -m 0644 "$TMPK" "$KEYRING"
    rm -f "$TMPK"
    note "Schluessel installiert, Fingerabdruck stimmt"
  fi
else
  note "Schluessel vorhanden: $KEYRING - Fingerabdruck wird erneut geprueft"
  if [ "$DRY_RUN" = 1 ]; then
    note "(Trockenlauf: wuerde den Fingerabdruck von $KEYRING gegen $CLOUDFLARE_KEY_FPR pruefen)"
  else
    FPRS="$(gpg --show-keys --with-colons "$KEYRING" | awk -F: '$1=="fpr"{print $10}')"
    printf '%s\n' "$FPRS" | grep -qx "$CLOUDFLARE_KEY_FPR" || die "Der vorhandene Cloudflare-Schluessel $KEYRING hat einen anderen Fingerabdruck als $CLOUDFLARE_KEY_FPR (gefunden: $(echo $FPRS)). Nicht weitergemacht."
    note "Fingerabdruck stimmt"
  fi
fi
# Die Quelle darf NUR cloudflared liefern: ohne Pin koennte der Inhaber des Paketschluessels bei jedem
# apt upgrade hoehere Versionen von incus, libc6 u. a. einschleusen = root auf dem Host (B-13).
if [ -n "$CLOUDFLARED_VERSION" ]; then
  CF_PIN="Pin: version $CLOUDFLARED_VERSION
Pin-Priority: 1001"
else
  CF_PIN="Pin: origin pkg.cloudflare.com
Pin-Priority: 500"
fi
write_file /etc/apt/preferences.d/cloudflare 0644 root:root <<EOF
# Von scripts/host-setup.sh erzeugt (B-13): aus der Cloudflare-Quelle kommt nur das Paket cloudflared.
Package: *
Pin: origin pkg.cloudflare.com
Pin-Priority: -1

Package: cloudflared
$CF_PIN
EOF
write_file /etc/apt/sources.list.d/cloudflared.list 0644 root:root <<EOF
# Von scripts/host-setup.sh erzeugt - Drittquelle (Cloudflare), nur das Paket cloudflared.
deb [signed-by=$KEYRING] https://pkg.cloudflare.com/cloudflared any main
EOF
run apt-get update -q
run apt-get install -y -q cloudflared
if [ "$DRY_RUN" = 0 ] && have apt-cache; then
  # Gegenprobe (T-13): kein anderes Paket mit Herkunft pkg.cloudflare.com darf eine Prioritaet >= 0 haben
  apt-cache policy cloudflared 2>/dev/null | sed 's/^/    | /'
fi
# (Benutzer cloudflared: oben angelegt, die Firewall nennt ihn)
# /etc/cloudflared: Gruppe cloudflared. nexusd (root) legt dort die Datei token ab (0600, Besitzer cloudflared);
# das Token kommt aus der Control Plane, nie ueber Chat oder Kommandozeile.
run install -d -m 2750 -o root -g cloudflared "$CF_DIR"
write_file /etc/systemd/system/cloudflared.service 0644 root:root <<'EOF'
[Unit]
Description=Cloudflare Tunnel (Token schreibt nexusd: ingress.tunnel.set)
After=network-online.target
Wants=network-online.target
ConditionPathExists=/etc/cloudflared/token
StartLimitIntervalSec=0

[Service]
User=cloudflared
Group=cloudflared
# ferngesteuerter Tunnel: Hostnamen/Ursprung stehen im Cloudflare-Konto (Ursprung http://127.0.0.1:<port>)
ExecStart=/usr/bin/cloudflared --no-autoupdate --metrics 127.0.0.1:20241 tunnel run --token-file /etc/cloudflared/token
Restart=always
RestartSec=5
OOMScoreAdjust=-200
MemoryHigh=256M
MemoryMax=512M
TasksMax=512
NoNewPrivileges=true
ProtectSystem=strict
ProtectHome=true
PrivateTmp=true

[Install]
WantedBy=multi-user.target
EOF
run systemctl daemon-reload
run systemctl enable cloudflared.service
note "Der Tunnel-Dienst startet erst, wenn nexusd das Token geschrieben hat (ingress.tunnel.set)."
fi

# --------------------------------------------------------------------------
# 7. nexusd: Binary, Vertrauensschluessel, systemd-Dienst
# --------------------------------------------------------------------------
step "nexusd (laeuft als root - der einzige privilegierte Prozess)"
run install -d -m 0755 -o root -g root "$LIBEXEC_DIR"
run install -d -m 0755 -o root -g root "$CONF_DIR"
run install -d -m 0700 -o root -g root "$STATE_DIR/nexusd"
if [ -x "$NEXUSD_BIN" ]; then
  if cmp -s "$NEXUSD_BIN" "$LIBEXEC_DIR/nexusd" 2>/dev/null; then note "Binary unveraendert"; else
    run install -m 0755 -o root -g root "$NEXUSD_BIN" "$LIBEXEC_DIR/nexusd"
  fi
fi
# Schluesseldatei der Control Plane: im Zustandsverzeichnis von nexusd (schreibbar fuer host.keys.rotate und
# node.decommission, B-21). Die Genehmiger (approvers.json) bleiben in $CONF_DIR: dort ist nexusd nur Leser
# (ProtectSystem=strict) und kann seine eigenen Genehmiger nie schreiben. Eine vorhandene Schluesseldatei wird
# nicht stillschweigend ersetzt.
KEYS="$STATE_DIR/nexusd/trusted-keys.pem"
if [ "$WORKER" = 1 ]; then
  note "Worker: trusted-keys.pem schreibt \`nexusd join --file\` aus der Beitrittsdatei (nicht dieses Skript)"
elif [ -f "$CONF_DIR/trusted-keys.pem" ] && [ ! -f "$KEYS" ]; then
  note "Migration: alte Schluesseldatei $CONF_DIR/trusted-keys.pem -> $KEYS"
  run install -m 0644 -o root -g root "$CONF_DIR/trusted-keys.pem" "$KEYS"
  run rm -f "$CONF_DIR/trusted-keys.pem"
elif [ -f "$KEYS" ] && ! cmp -s "$TRUST_KEY" "$KEYS"; then
  if [ "$REPLACE_TRUST_KEY" = 1 ]; then
    note "ersetze $KEYS (--replace-trust-key)"
    run install -m 0644 -o root -g root "$TRUST_KEY" "$KEYS"
  else
    note "HINWEIS: $KEYS unterscheidet sich von --trust-key und bleibt unveraendert (Schluesseltausch: Operation host.keys.rotate oder --replace-trust-key)."
  fi
elif [ ! -f "$KEYS" ]; then
  run install -m 0644 -o root -g root "$TRUST_KEY" "$KEYS"
fi
# Freigabeliste fuer Container-Images (BC-04, ADR-0028): der eigene Vertrauensanker DIESES Nodes. root:root 0644 in $CONF_DIR, das nexusd
# nur lesen kann (ProtectSystem=strict); die Control Plane kann sie nicht aendern. Befuellt wird sie nur vom Betreiber auf dem Host:
# sudo opennexus images approve <registry/name@sha256:...>. Eine vorhandene Liste wird nie ueberschrieben; ohne Eintraege startet kein Image-Dienst.
if [ ! -e "$CONF_DIR/approved-images" ]; then
  write_file "$CONF_DIR/approved-images" 0644 root:root <<'EOF_IMAGES'
# OpenNexus: freigegebene Container-Images DIESES Servers (eine Zeile je Image: registry/name@sha256:<digest>).
# Nur root aendert diese Datei: sudo opennexus images approve|revoke|list. nexusd liest sie, ohne Eintrag startet kein Image-Dienst.
EOF_IMAGES
fi
# Freigabe eigener Compose-Stacks (ADR-0030 2.4): gleiche Klasse wie approved-images, root:root 0644, nur der Betreiber schreibt sie
# (sudo opennexus stacks approve <stackId> --repo ... --ref ...). Eine vorhandene Liste wird nie ueberschrieben; leer = kein Stack laeuft.
if [ ! -e "$CONF_DIR/approved-stacks" ]; then
  write_file "$CONF_DIR/approved-stacks" 0644 root:root <<'EOF_STACKS'
# OpenNexus: freigegebene Compose-Stacks DIESES Servers (eine Zeile je Stack: stack <id> repo <url> ref <regel> key <fingerabdruck>).
# Nur root aendert diese Datei: sudo opennexus stacks approve|revoke|list. nexusd liest sie, ohne Eintrag laeuft kein Stack.
EOF_STACKS
fi
# Registry fuer gebaute Images (ADR-0030 4.2): nexusd bedient 127.0.0.1:<Port> mit einem selbst erzeugten Zertifikat. Incus (Pull) und
# Docker-kompatible Clients vertrauen ihm nur ueber certs.d/<host:port>/ca.crt. nexusd darf ausserhalb seines Zustandsverzeichnisses
# nichts schreiben (ProtectSystem=strict); darum legt DIESES Skript den Eintrag an, als Symlink auf die Datei, die nexusd selbst
# erzeugt und erneuert ($STATE_DIR/nexusd/registry/tls/ca.crt). Der Symlink hat bis zum ersten Start von nexusd kein Ziel; ein Port
# darf nicht mit dem einer anderen Registry kollidieren (loopback, nur dieser Host).
REGISTRY_CA="$STATE_DIR/nexusd/registry/tls/ca.crt"
for _certs in /etc/containers/certs.d /etc/docker/certs.d; do
  run install -d -m 0755 -o root -g root "$_certs/127.0.0.1:$STACK_REGISTRY_PORT"
  run ln -sfn "$REGISTRY_CA" "$_certs/127.0.0.1:$STACK_REGISTRY_PORT/ca.crt"
done
[ -f "$CONF_DIR/approvers.json" ] || { [ "$DRY_RUN" = 1 ] || { echo '[]' >"$CONF_DIR/approvers.json"; chmod 0644 "$CONF_DIR/approvers.json"; }; }

# Installationsvermerk fuer system.update.apply im Installer-Modus (nexusd liest ihn; scripts/lib/install-record.sh): nur auf einem
# Host, den scripts/install.sh eingerichtet hat (Release unter /opt/opennexus-os/releases). Der Pruefschluessel kommt aus dem
# install.sh dieses (verifizierten) Releases, nie aus einem spaeteren Download. Keine Geheimnisse in den Dateien.
# shellcheck source=lib/install-record.sh
. "$REPO_DIR/scripts/lib/install-record.sh"
if _record="$(install_record_render "$REPO_DIR" "$LOGIN_ORIGIN" "$APPROVAL_LISTEN" "$APPROVAL_ORIGIN")" && _pub="$(install_record_pubkey "$REPO_DIR")"; then
  step "Installationsvermerk (system.update.apply im Installer-Modus)"
  write_file "$CONF_DIR/install.conf" 0644 root:root <<<"$_record"
  write_file "$CONF_DIR/release.pub" 0644 root:root <<<"$_pub"
  # HP-08: ML-DSA-65-Release-Schluessel aus demselben install.sh; mit ihm verlangt nexusd bei Updates beide Signaturen
  _pqrc=0; _pqpub="$(install_record_pqpubkey "$REPO_DIR")" || _pqrc=$?
  case "$_pqrc" in
    0) write_file "$CONF_DIR/release-mldsa.pub" 0644 root:root <<<"$_pqpub" ;;
    1) note "install.sh dieses Releases hat keinen ML-DSA-65-Schluessel: Updates nur mit Ed25519 geprueft" ;;
    *) die "RELEASE_PQ_PUBKEY in install.sh ist beschaedigt (kein ML-DSA-65-SPKI)" ;;
  esac
else
  note "Kein Installationsvermerk: dies ist kein von scripts/install.sh eingerichteter Host (system.update.apply bleibt dort update.unsupported_host)."
fi

# --------------------------------------------------------------------------
# 7a. Firewall der Zellen UNABHAENGIG von nexusd (B-01, B-07, ADR-0017 Nr. 3)
# --------------------------------------------------------------------------
# nexusd schreibt die Zellenregeln atomar nach $STATE_DIR/nexusd/nft-opennexus.nft. Dieser Dienst laedt sie
# VOR incus.service; schlaegt das fehl (Datei fehlt/defekt), startet Incus nicht und damit keine Zelle: sicher
# geschlossen. Ein Ausfall von nexusd nimmt laufende Websites nicht vom Netz, aber keine Zelle laeuft je ohne Regeln.
step "Firewall der Zellen: opennexus-cell-firewall.service (vor incus.service)"
RULES="$STATE_DIR/nexusd/nft-opennexus.nft"
if [ -x "$LIBEXEC_DIR/nexusd" ]; then
  # legt NUR die geschlossene Grundsperre an, wenn noch keine Regeldatei existiert; ueberschreibt nie
  run "$LIBEXEC_DIR/nexusd" firewall init --state-dir "$STATE_DIR/nexusd" --network "$BRIDGE"
else
  note "(Trockenlauf: nexusd ist noch nicht installiert; sonst: nexusd firewall init --state-dir $STATE_DIR/nexusd --network $BRIDGE)"
fi
write_file /etc/systemd/system/opennexus-cell-firewall.service 0644 root:root <<EOF
[Unit]
Description=OpenNexus cell firewall (nftables table inet opennexus, written by nexusd)
Documentation=file://$REPO_DIR/docs/betrieb/entwicklungs-host.md
DefaultDependencies=no
After=local-fs.target
Before=incus.service incus-startup.service network-pre.target
Wants=network-pre.target
# Bewusst KEIN ConditionPathExists: fehlt die Regeldatei, soll der Dienst FEHLSCHLAGEN (und mit ihm Incus), nicht still uebersprungen werden.

[Service]
Type=oneshot
RemainAfterExit=yes
# Pruefen, dann laden (ein atomarer nft-Vorgang). Kein ExecStop: die Regeln bleiben auch stehen, wenn der Dienst endet.
ExecStartPre=/usr/sbin/nft -c -f $RULES
ExecStart=/usr/sbin/nft -f $RULES
# "systemctl reload" statt "restart": ein Restart wuerde ueber Requires= auch Incus (und damit alle Zellen) neu starten
ExecReload=/usr/sbin/nft -f $RULES

[Install]
WantedBy=sysinit.target
RequiredBy=incus.service
EOF
# Zusaetzlich zu Requires= prueft Incus selbst vor dem Start, dass die Tabelle wirklich geladen ist (Gegenprobe
# des tatsaechlichen Zustands, nicht nur des Unit-Zustands).
for u in incus incus-startup; do
  write_file "/etc/systemd/system/$u.service.d/10-opennexus-cell-firewall.conf" 0644 root:root <<EOF
# Von scripts/host-setup.sh erzeugt (B-01): ohne die Zellenregeln startet Incus nicht, also keine Zelle.
[Unit]
Requires=opennexus-cell-firewall.service
After=opennexus-cell-firewall.service

[Service]
ExecStartPre=/usr/sbin/nft list table inet opennexus
EOF
done
run systemctl daemon-reload
run systemctl enable opennexus-cell-firewall.service
if [ "$DRY_RUN" = 1 ]; then
  note "(Wuerde die Zellenregeln jetzt laden: start + reload; Incus wird dabei NICHT neu gestartet.)"
else
  [ -f "$RULES" ] || die "$RULES fehlt: nexusd firewall init ist fehlgeschlagen"
  /usr/sbin/nft -c -f "$RULES" || die "nft-Pruefung der Zellenregeln fehlgeschlagen ($RULES)"
  systemctl start opennexus-cell-firewall.service
  systemctl reload opennexus-cell-firewall.service
fi
# --------------------------------------------------------------------------
# 7b. (optional) Signierter Edge-Caddy fuer p-edge: nur ABLEGEN, nexusd prueft ihn beim Start
# --------------------------------------------------------------------------
EDGE_DIR="$STATE_DIR/edge-caddy"
STORE_PUBKEY=/etc/nexusd/store-pubkey.pem
if [ -n "$EDGE_CADDY" ]; then
  step "Edge-Caddy (signiert) nach $EDGE_DIR"
  # Vorabpruefung wie components/edge-caddy/build.sh verify (in einem Wegwerfverzeichnis, das Skript schreibt eine Hilfsdatei)
  if have openssl && have jq && have sha256sum; then
    CHK="$(mktemp -d)"
    install -m 0644 "$EDGE_CADDY" "$CHK/caddy"
    install -m 0644 "$EDGE_CADDY.entry.json" "$CHK/caddy.entry.json"
    install -m 0644 "$EDGE_CADDY.entry.json.sig" "$CHK/caddy.entry.json.sig"
    [ ! -f "$EDGE_CADDY.entry.json.mldsa.sig" ] || install -m 0644 "$EDGE_CADDY.entry.json.mldsa.sig" "$CHK/caddy.entry.json.mldsa.sig"
    if NEXUS_STORE_PUBKEY="$EDGE_CADDY_PUBKEY" bash "$REPO_DIR/components/edge-caddy/build.sh" verify "$CHK" >/dev/null 2>&1; then
      note "Signatur und Hash des Edge-Caddy stimmen"
    else
      rm -rf "$CHK"
      die "Edge-Caddy: Signatur oder Hash passen nicht zum Eintrag (build.sh verify). Nicht installiert."
    fi
    rm -rf "$CHK"
  else
    note "Hinweis: openssl, jq oder sha256sum fehlt - keine Vorabpruefung; nexusd prueft beim Start und bricht bei Abweichung ab."
  fi
  run install -d -m 0755 -o root -g root "$EDGE_DIR" /etc/nexusd
  run install -m 0755 -o root -g root "$EDGE_CADDY" "$EDGE_DIR/caddy"
  run install -m 0644 -o root -g root "$EDGE_CADDY.entry.json" "$EDGE_DIR/caddy.entry.json"
  run install -m 0644 -o root -g root "$EDGE_CADDY.entry.json.sig" "$EDGE_DIR/caddy.entry.json.sig"
  # HP-08: zweite Signatur (ML-DSA-65); verlangt nexusd, sobald store-pubkey.pem einen ML-DSA-65-Schluessel enthaelt
  if [ -f "$EDGE_CADDY.entry.json.mldsa.sig" ]; then run install -m 0644 -o root -g root "$EDGE_CADDY.entry.json.mldsa.sig" "$EDGE_DIR/caddy.entry.json.mldsa.sig"
  else run rm -f "$EDGE_DIR/caddy.entry.json.mldsa.sig"; fi
  run install -m 0644 -o root -g root "$EDGE_CADDY_PUBKEY" "$STORE_PUBKEY"
  note "p-edge nimmt den neuen Caddy erst bei der naechsten Bereitstellung (platform.cell.ensure {role: edge}); eine laufende Edge-Zelle wird hier nicht angefasst."
else
  note "Kein --edge-caddy: nexusd stellt p-edge NICHT bereit (kein Rueckfall auf Debians Caddy, HP-01). Die Installation (scripts/install.sh) uebergibt den signierten Edge-Caddy immer."
fi
# Hauptserver (ADR-0029): Verzeichnis der Listen aufgenommener Nodes; nexusd schreibt, der Relay liest (nichts darin ist geheim)
RELAY_DIR=/etc/opennexus/relay
[ "$WORKER" = 1 ] || run install -d -m 0755 -o root -g root "$RELAY_DIR"
NEXUSD_LISTEN="unix:/run/nexusd/nexusd.sock"
[ "$NEXUSD_TCP" = 0 ] || NEXUSD_LISTEN="$NEXUSD_LISTEN,127.0.0.1:$NEXUSD_PORT"
# Zusaetzliche Optionen (Freigabeseite, erwartete Ports, Image-Fingerabdruck): nur, was angegeben wurde
NEXUSD_EXTRA=""
NEXUSD_CF=""; [ "$INGRESS" != tunnel ] || NEXUSD_CF=" --cloudflared-dir $CF_DIR"
[ -z "$APPROVAL_LISTEN" ] || NEXUSD_EXTRA="$NEXUSD_EXTRA --approval-listen $APPROVAL_LISTEN --approval-origin $APPROVAL_ORIGIN"
[ -z "$APPROVAL_CERT" ] || NEXUSD_EXTRA="$NEXUSD_EXTRA --approval-tls-cert $APPROVAL_CERT --approval-tls-key $APPROVAL_KEY"
NEXUSD_LOGIN=""; [ -z "$LOGIN_ORIGIN" ] || NEXUSD_LOGIN="  --login-origin $LOGIN_ORIGIN \\
"
[ "$WORKER" = 0 ] || NEXUSD_EXTRA="$NEXUSD_EXTRA --mode worker"
[ -z "$EXPECTED_PORTS" ] || NEXUSD_EXTRA="$NEXUSD_EXTRA --expected-ports $EXPECTED_PORTS"
[ -z "$IMAGE_FINGERPRINT" ] || NEXUSD_EXTRA="$NEXUSD_EXTRA --image-fingerprint $IMAGE_FINGERPRINT"
[ -z "$PANEL_EGRESS" ] || NEXUSD_EXTRA="$NEXUSD_EXTRA --panel-egress $PANEL_EGRESS"
if [ "$INCUS_SOURCE" = zabbly ]; then   # OCI vorhanden: Stacks ohne weitere Angaben moeglich, auch nach Updates
  [ -n "$STACK_FETCH_IMAGE" ] || STACK_FETCH_IMAGE="$STACK_FETCH_IMAGE_DEFAULT"
  [ -n "$STACK_BUILD_IMAGE" ] || STACK_BUILD_IMAGE="$STACK_BUILD_IMAGE_DEFAULT"
fi
[ -z "$STACK_FETCH_IMAGE" ] || NEXUSD_EXTRA="$NEXUSD_EXTRA --stack-fetch-image $STACK_FETCH_IMAGE"
[ -z "$STACK_BUILD_IMAGE" ] || NEXUSD_EXTRA="$NEXUSD_EXTRA --stack-build-image $STACK_BUILD_IMAGE --stack-registry-listen 127.0.0.1:$STACK_REGISTRY_PORT"
[ -z "$STACK_FETCH_IMAGE$STACK_BUILD_IMAGE" ] || note "Stack-Plattform-Images muessen freigegeben sein: sudo opennexus images approve <Image@sha256:...> (Fetch: $STACK_FETCH_IMAGE, Build: $STACK_BUILD_IMAGE)"
[ -z "$EDGE_CADDY" ] || NEXUSD_EXTRA="$NEXUSD_EXTRA --edge-caddy-binary $EDGE_DIR/caddy --edge-caddy-pubkey $STORE_PUBKEY"
[ -n "$APPROVAL_LISTEN" ] || note "Keine Freigabeseite (--approval-listen/--approval-origin): Freigaben koennen dem Menschen nicht zeigen, was er signiert (B-04)."
[ -n "$IMAGE_FINGERPRINT" ] || note "Kein --image-fingerprint: das Basis-Image wird beim ersten Abruf gepinnt (node.baseline image.verified bleibt rot) (B-15)."
# systemd-Haertung von nexusd: IMMER an.
NEXUSD_HARDENING=$(cat <<'HARD'
# Haertung (nexusd bleibt root: er spricht mit Incus, nft, systemctl).
# CONF_DIR (approvers.json, host.nft) ist NICHT beschreibbar: nexusd kann seine Genehmiger nie selbst aendern.
NoNewPrivileges=true
ProtectHome=true
ProtectSystem=strict
ReadWritePaths=@STATE_DIR@ /run/nexusd@CF_RW@@RELAY_RW@
PrivateTmp=true
ProtectKernelModules=true
ProtectControlGroups=true
ProtectKernelTunables=true
RestrictNamespaces=true
RestrictRealtime=true
RestrictSUIDSGID=true
SystemCallArchitectures=native
RestrictAddressFamilies=AF_UNIX AF_INET AF_INET6 AF_NETLINK
LockPersonality=true
HARD
)
NEXUSD_HARDENING="${NEXUSD_HARDENING//@STATE_DIR@/$STATE_DIR}"
if [ "$INGRESS" = tunnel ]; then NEXUSD_HARDENING="${NEXUSD_HARDENING//@CF_RW@/ $CF_DIR}"; else NEXUSD_HARDENING="${NEXUSD_HARDENING//@CF_RW@/}"; fi
# Hauptserver: nexusd schreibt die Liste aufgenommener Nodes (node.admit/revoke) fuer den Relay; ein Worker hat sie nicht (ADR-0029)
if [ "$WORKER" = 1 ]; then NEXUSD_HARDENING="${NEXUSD_HARDENING//@RELAY_RW@/}"; else NEXUSD_HARDENING="${NEXUSD_HARDENING//@RELAY_RW@/ $RELAY_DIR}"; fi
write_file /etc/systemd/system/nexusd.service 0644 root:root <<EOF
[Unit]
Description=OpenNexus nexusd (privilegierter Host-Agent)
Documentation=file://$REPO_DIR/docs/betrieb/entwicklungs-host.md
After=network.target incus.socket incus.service opennexus-host-firewall.service opennexus-cell-firewall.service
Wants=incus.socket incus.service
# nie aufgeben: nach einem Absturz oder OOM kommt nexusd immer wieder (StartLimitIntervalSec=0)
StartLimitIntervalSec=0
# Die Zellenregeln lädt opennexus-cell-firewall.service vor Incus, unabhaengig von nexusd (B-01).

[Service]
Type=simple
ExecStart=$LIBEXEC_DIR/nexusd --backend incus \\
  --listen $NEXUSD_LISTEN --socket-group opennexus \\
  --state-dir $STATE_DIR/nexusd --trusted-keys $STATE_DIR/nexusd/trusted-keys.pem --approvers $CONF_DIR/approvers.json --approved-images $CONF_DIR/approved-images \\
${NEXUSD_LOGIN}  --pool $POOL_NAME --network $BRIDGE --subnet $BRIDGE_NET$NEXUSD_CF$NEXUSD_EXTRA
RuntimeDirectory=nexusd
RuntimeDirectoryMode=0755
RuntimeDirectoryPreserve=yes
Restart=always
RestartSec=3
# SIGTERM wartet bis zu 150 s auf laufende Operationen (shutdownGrace in cmd/nexusd)
TimeoutStopSec=180
# bei Speichermangel stirbt nie nexusd (und mit ihm die Verwaltung) vor dem Dev-Stack, Panel-Zelle oder Projekten
OOMScoreAdjust=-900
LimitNOFILE=1048576
$NEXUSD_HARDENING

[Install]
WantedBy=multi-user.target
EOF
run systemctl daemon-reload
run systemctl enable nexusd.service
if [ "$WORKER" = 1 ] && [ ! -f "$STATE_DIR/nexusd/node.json" ]; then
  note "Worker: nexusd wird hier NICHT gestartet - er startet erst nach \`nexusd join --file <Beitrittsdatei>\` (scripts/install.sh --join tut beides)."
else
  run systemctl restart nexusd.service
fi

# --------------------------------------------------------------------------
# 7d. Altlasten des entfernten System-Terminals (ADR-0027, entfernt 2026-12-06): Einheiten und Drop-in wegraeumen
# --------------------------------------------------------------------------
HS_SOCKET_UNIT=/etc/systemd/system/opennexus-hostshell.socket
HS_SERVICE_UNIT=/etc/systemd/system/opennexus-hostshell@.service
LEGACY_DROPIN=/etc/systemd/system/nexusd.service.d/host-shell.conf
if [ -e "$LEGACY_DROPIN" ]; then
  step "Altlast: $LEGACY_DROPIN (schaltete die Haertung von nexusd ab) entfernen"
  run rm -f "$LEGACY_DROPIN"
  run rmdir --ignore-fail-on-non-empty /etc/systemd/system/nexusd.service.d
  run systemctl daemon-reload
  run systemctl restart nexusd.service
fi
if [ -e "$HS_SOCKET_UNIT" ] || [ -e "$HS_SERVICE_UNIT" ]; then
  step "System-Terminal entfernt: opennexus-hostshell.* wegraeumen"
  run systemctl disable --now opennexus-hostshell.socket
  run rm -f "$HS_SOCKET_UNIT" "$HS_SERVICE_UNIT"
  run systemctl daemon-reload
fi

# --------------------------------------------------------------------------
# 7c. Stream-Relay nexus-relay (Terminal und Datei-Up-/Download): eigener Benutzer, nur Loopback
# --------------------------------------------------------------------------
RELAY_BIN="$REPO_DIR/components/nexusd/bin/nexus-relay"
RELAY_DONE="nein"
if [ "$RELAY" = 1 ] && [ -x "$RELAY_BIN" ]; then
  step "nexus-relay (Loopback 127.0.0.1:$RELAY_PORT, Benutzer nexus-relay)"
  if getent passwd nexus-relay >/dev/null; then note "Benutzer nexus-relay existiert"; else
    run useradd --system --home-dir /nonexistent --shell /usr/sbin/nologin --gid opennexus nexus-relay
  fi
  run install -d -m 0755 -o root -g root /etc/nexus-relay
  # derselbe oeffentliche Schluessel wie fuer nexusd: der Relay nimmt nur Tickets an, die die Control Plane signiert hat
  run install -m 0644 -o root -g root "$TRUST_KEY" /etc/nexus-relay/trusted-keys.pem
  # Aus-/Eingang des Relays (ADR-0029): Tabelle opennexus_relay beschraenkt den Ausgang des Benutzers nexus-relay auf die Adressen aus
  # admitted-nodes.json (Port 7701). nexusd pflegt sie bei node.admit/revoke; diese Einheit laedt den letzten Stand vor dem Relay (nach einem
  # Neustart), mit einer geschlossenen Anfangsfassung (keine Adresse), solange noch nie ein Node aufgenommen wurde.
  _rfw="$STATE_DIR/nexusd/nft-opennexus-relay.nft"
  _ruid="$(id -u nexus-relay 2>/dev/null || echo 0)"
  if [ ! -f "$_rfw" ]; then
    write_file "$_rfw" 0600 root:root <<EOF_RFW
table inet opennexus_relay
delete table inet opennexus_relay
table inet opennexus_relay {
	set workers4 {
		type ipv4_addr . inet_service
	}
	set workers6 {
		type ipv6_addr . inet_service
	}
	set joining4 {
		type ipv4_addr . inet_service
		flags timeout
	}
	set joining6 {
		type ipv6_addr . inet_service
		flags timeout
	}
	chain out {
		type filter hook output priority 0; policy accept;
		meta skuid != $_ruid return
		ct state established,related accept
		oifname "lo" accept
		ip daddr . tcp dport @workers4 accept
		ip6 daddr . tcp dport @workers6 accept
		ip daddr . tcp dport @joining4 accept
		ip6 daddr . tcp dport @joining6 accept
		drop
	}
}
EOF_RFW
  fi
  write_file /etc/systemd/system/opennexus-relay-firewall.service 0644 root:root <<EOF_RFS
[Unit]
Description=OpenNexus: Ausgang des Relays nur zu aufgenommenen Workern (nftables, ADR-0029)
DefaultDependencies=no
After=network-pre.target
Before=network.target nexus-relay.service
Wants=network-pre.target

[Service]
Type=oneshot
RemainAfterExit=yes
ExecStart=/usr/sbin/nft -f $_rfw

[Install]
WantedBy=multi-user.target
EOF_RFS
  run systemctl daemon-reload
  run systemctl enable opennexus-relay-firewall.service
  run systemctl restart opennexus-relay-firewall.service
  if cmp -s "$RELAY_BIN" "$LIBEXEC_DIR/nexus-relay" 2>/dev/null; then note "Binary unveraendert"; else
    run install -m 0755 -o root -g root "$RELAY_BIN" "$LIBEXEC_DIR/nexus-relay"
  fi
  # Der Relay fuehrt nichts aus und beruehrt kein Dateisystem: er spricht nur mit nexusd (Unix-Socket, Gruppe
  # opennexus) bzw. privaten Adressen und nimmt Browser-Verbindungen vom Reverse-Proxy auf Loopback an.
  write_file /etc/systemd/system/nexus-relay.service 0644 root:root <<EOF
[Unit]
Description=OpenNexus stream relay (Terminal, Datei-Up-/Download; nur Loopback)
Documentation=file://$REPO_DIR/docs/betrieb/entwicklungs-host.md
After=network.target nexusd.service
StartLimitIntervalSec=0

[Service]
Type=simple
User=nexus-relay
Group=opennexus
ExecStart=$LIBEXEC_DIR/nexus-relay --listen 127.0.0.1:$RELAY_PORT --trusted-keys /etc/nexus-relay/trusted-keys.pem --allowed-origin $LOGIN_ORIGIN --admitted-dir $RELAY_DIR --tls-key /var/lib/nexus-relay/relay-tls.key
StateDirectory=nexus-relay
StateDirectoryMode=0700
Restart=always
RestartSec=3
OOMScoreAdjust=-100
MemoryHigh=384M
MemoryMax=512M
TasksMax=1024
NoNewPrivileges=true
CapabilityBoundingSet=
AmbientCapabilities=
ProtectSystem=strict
ProtectHome=true
PrivateTmp=true
PrivateDevices=true
ProtectKernelTunables=true
ProtectKernelModules=true
ProtectKernelLogs=true
ProtectControlGroups=true
ProtectClock=true
ProtectHostname=true
ProtectProc=invisible
ProcSubset=pid
RestrictNamespaces=true
RestrictRealtime=true
RestrictSUIDSGID=true
LockPersonality=true
MemoryDenyWriteExecute=true
SystemCallArchitectures=native
SystemCallFilter=@system-service
SystemCallFilter=~@privileged @resources
RestrictAddressFamilies=AF_UNIX AF_INET AF_INET6
UMask=0077
# Der Ausgang des Relays wird nicht hier, sondern von der nftables-Tabelle opennexus_relay beschraenkt (nur aufgenommene Worker, Port 7701;
# opennexus-relay-firewall.service, ADR-0029): Worker koennen oeffentliche Adressen haben, eine feste Adressliste gaebe es hier nicht.

[Install]
WantedBy=multi-user.target
EOF
  run systemctl daemon-reload
  run systemctl enable nexus-relay.service
  run systemctl restart nexus-relay.service
  RELAY_DONE="127.0.0.1:$RELAY_PORT (RELAY_URL=http://127.0.0.1:$RELAY_PORT in der Control Plane)"
elif [ "$RELAY" = 1 ]; then
  note "nexus-relay nicht eingerichtet: $RELAY_BIN fehlt (vorher: (cd components/nexusd && make build)). Terminal und binaerer Datei-Up-/Download bleiben aus."
fi

# --------------------------------------------------------------------------
# 8. (optional) Dev-Neuaufspielen ohne Passwort
# --------------------------------------------------------------------------
if [ "$DEV_REDEPLOY" = 0 ] && { [ -e /etc/sudoers.d/opennexus-dev-redeploy ] || [ -e /usr/local/sbin/opennexus-dev-redeploy ]; }; then
  step "Dev-Komfort entfernen (ohne --dev-redeploy bleibt er nicht stehen, B-25)"
  run rm -f /etc/sudoers.d/opennexus-dev-redeploy /usr/local/sbin/opennexus-dev-redeploy
fi
if [ "$DEV_REDEPLOY" = 1 ]; then
  step "Dev-Komfort: opennexus-dev-redeploy (--dev-redeploy)"
  RED=$'\033[1;31m'; NORM=$'\033[0m'
  printf '%s\n' "${RED}############################################################################${NORM}"
  printf '%s\n' "${RED}# ACHTUNG: --dev-redeploy macht den Benutzer ohne Passwort zu ROOT auf diesem Host.       #${NORM}"
  printf '%s\n' "${RED}# Wer die Control Plane uebernimmt, uebernimmt den Host: zweite Signatur,    #${NORM}"
  printf '%s\n' "${RED}# Ratenlimit, Soft-Delete und Protokoll sind dann wirkungslos (B-25).        #${NORM}"
  printf '%s\n' "${RED}# NUR auf einem Wegwerf-Host OHNE echte Daten.                               #${NORM}"
  printf '%s\n' "${RED}############################################################################${NORM}"
  # Marker fuer "hier liegen echte Daten": verweigert die Option, auch mit Bestaetigung
  if _marker="$(prod_marker)"; then
    die "--dev-redeploy abgelehnt: $_marker existiert (dieser Host ist als Produktions-/Echtdaten-Host markiert). Entferne die Option und, falls vorhanden, /etc/sudoers.d/opennexus-dev-redeploy."
  fi
  # ... und ohne bewusste Eingabe passiert nichts (keine Umgehung per Skript ohne Terminal)
  CONFIRM_PHRASE="DIES IST EIN WEGWERF-HOST"
  if [ "$DRY_RUN" = 1 ]; then
    note "(Trockenlauf: wuerde jetzt verlangen, dass '$CONFIRM_PHRASE' getippt wird)"
  else
    [ -r /dev/tty ] || die "--dev-redeploy braucht ein Terminal fuer die Bestaetigung"
    printf 'Zur Bestaetigung tippe genau: %s\n> ' "$CONFIRM_PHRASE" >/dev/tty
    IFS= read -r ANSWER </dev/tty || ANSWER=""
    [ "$ANSWER" = "$CONFIRM_PHRASE" ] || die "Bestaetigung falsch: --dev-redeploy wird nicht eingerichtet"
  fi
  note "Wer diesen Befehl ohne Passwort ausfuehren darf, kann beliebigen Code als root starten (er kopiert"
  note "ein Binary aus dem Repo und startet es als root). Nur fuer diese Test-VM."
  [ -n "$SUDO_USER_NAME" ] && [ "$SUDO_USER_NAME" != root ] || die "--dev-redeploy braucht einen Benutzer (SUDO_USER)"
  write_file /usr/local/sbin/opennexus-dev-redeploy 0755 root:root <<EOF
#!/usr/bin/env bash
# DEV-ONLY. Kopiert das frisch gebaute nexusd aus dem Repo und startet den Dienst neu.
# Keine Argumente. Auf keinem Produktionssystem installieren.
set -euo pipefail
SRC="$NEXUSD_BIN"
DST="$LIBEXEC_DIR/nexusd"
[ \$# -eq 0 ] || { echo "keine Argumente erlaubt" >&2; exit 2; }
[ -f "\$SRC" ] && [ ! -L "\$SRC" ] || { echo "Binary fehlt oder ist ein Link: \$SRC" >&2; exit 1; }
install -m 0755 -o root -g root "\$SRC" "\$DST.new"
mv -f "\$DST.new" "\$DST"
systemctl restart nexusd.service
systemctl --no-pager --lines=5 status nexusd.service || true
EOF
  SUDOERS=/etc/sudoers.d/opennexus-dev-redeploy
  SUDOERS_TMP="$(mktemp)"
  {
    echo "# DEV-ONLY (scripts/host-setup.sh --dev-redeploy). Gibt $SUDO_USER_NAME faktisch root. Nie in Produktion."
    echo "$SUDO_USER_NAME ALL=(root) NOPASSWD: /usr/local/sbin/opennexus-dev-redeploy \"\""
  } >"$SUDOERS_TMP"
  if [ "$DRY_RUN" = 1 ]; then
    note "wuerde $SUDOERS schreiben:"; sed 's/^/        /' "$SUDOERS_TMP"
  else
    visudo -cf "$SUDOERS_TMP" >/dev/null || die "sudoers-Datei ist ungueltig"
    install -m 0440 -o root -g root "$SUDOERS_TMP" "$SUDOERS"
    note "geschrieben: $SUDOERS"
  fi
  rm -f "$SUDOERS_TMP"
fi

# --------------------------------------------------------------------------
# Betrieb: Kernel-Parameter fuer Incus, journald-Grenze, Aufraeumen von /tmp, Swap, OOM-Schutz von Incus (idempotent)
# --------------------------------------------------------------------------
step "Betrieb: sysctl, journald, tmpfiles, Swap, OOM-Schutz"
# Incus ("production setup"): viele Zellen brauchen viele inotify-Instanzen/-Watches und Speicherabbildungen. Nur anheben, nie senken
# (die Datei setzt feste Werte; sysctl --system laedt sie, opennexus-status prueft sie).
write_file /etc/sysctl.d/90-opennexus.conf 0644 root:root <<'EOF'
# OpenNexus OS: Kernel-Parameter fuer Incus-Zellen (scripts/host-setup.sh; opennexus status prueft sie)
fs.inotify.max_queued_events = 1048576
fs.inotify.max_user_instances = 1048576
fs.inotify.max_user_watches = 1048576
vm.max_map_count = 262144
fs.aio-max-nr = 524288
kernel.keys.maxkeys = 2000
net.core.bpf_jit_limit = 1000000000
net.ipv4.ip_forward = 1
# Swap nur als Puffer, nicht als Arbeitsspeicher: der Kernel soll Seiten erst bei echter Knappheit auslagern
vm.swappiness = 10
vm.vfs_cache_pressure = 100
EOF
if [ "$DRY_RUN" = 1 ]; then note "(wuerde sysctl --system ausfuehren)"; else sysctl -q --load=/etc/sysctl.d/90-opennexus.conf || note "Hinweis: nicht alle sysctl-Werte liessen sich setzen (Container? Kernel?)"; fi
# journald: das Journal darf die Platte nicht fuellen (nexusd, Relay, Dev-Stack schreiben viel)
write_file /etc/systemd/journald.conf.d/10-opennexus.conf 0644 root:root <<'EOF'
[Journal]
SystemMaxUse=500M
SystemKeepFree=1G
SystemMaxFileSize=64M
MaxRetentionSec=1month
RateLimitIntervalSec=30s
RateLimitBurst=2000
EOF
run install -d -m 0755 /etc/tmpfiles.d
write_file /etc/tmpfiles.d/opennexus.conf 0644 root:root <<'EOF'
# OpenNexus OS: liegengebliebene Wegwerfdateien aufraeumen (Uploads, Builds, Diagnose-Buendel)
e /tmp/opennexus-* - - - 1d
e /var/tmp/opennexus-* - - - 7d
e /root/opennexus-diag-*.tar.gz - - - 30d
EOF
# Incus ist die zweite Lebensader: bei Speichermangel zuletzt sterben (nexusd: -900 in der eigenen Einheit). Die Zellen erben den Wert,
# bleiben aber vor dem Dev-Stack (+500) und allem anderen auf dem Host geschuetzt; je Zelle begrenzen die cgroup-Limits.
run install -d -m 0755 /etc/systemd/system/incus.service.d
write_file /etc/systemd/system/incus.service.d/10-opennexus.conf 0644 root:root <<'EOF'
[Service]
OOMScoreAdjust=-500
EOF
# Swap: ohne Swap toetet der OOM-Killer sofort (auf der Test-VM mit 8 GB schon vorgekommen). Empfehlung: 2-4 GB Swapdatei.
swap_total_kb="$(awk '/^SwapTotal:/ {print $2}' /proc/meminfo 2>/dev/null || echo 0)"
mem_total_kb="$(awk '/^MemTotal:/ {print $2}' /proc/meminfo 2>/dev/null || echo 0)"
if [ "${swap_total_kb:-0}" -gt 0 ]; then
  note "Swap vorhanden ($((swap_total_kb / 1024)) MB)"
elif [ "$SWAP_GB" -gt 0 ]; then
  if [ -e /swapfile ]; then note "/swapfile existiert schon: nicht angefasst"; else
    if [ "$(stat -f -c %T / 2>/dev/null)" = btrfs ]; then run btrfs filesystem mkswapfile --size "${SWAP_GB}G" /swapfile
    else run fallocate -l "${SWAP_GB}G" /swapfile; run chmod 0600 /swapfile; run mkswap /swapfile; fi
    grep -qs '^/swapfile ' /etc/fstab || { [ "$DRY_RUN" = 1 ] && note "wuerde in /etc/fstab eintragen: /swapfile none swap sw 0 0" || printf '%s\n' '/swapfile none swap sw 0 0' >>/etc/fstab; }
    run swapon /swapfile
  fi
elif [ "${mem_total_kb:-0}" -le 17000000 ]; then
  note "EMPFEHLUNG: kein Swap bei $((mem_total_kb / 1024)) MB RAM. Ein Speicherspitzen-OOM trifft sonst auch Zellen. Mit --swap-gb 4 erneut ausfuehren."
fi

# --------------------------------------------------------------------------
# Der Befehl `opennexus` (status, logs, restart, update, diag, approver, cell, backup, version) + Bash-Vervollstaendigung
# --------------------------------------------------------------------------
step "Befehl opennexus (/usr/local/sbin/opennexus)"
CLI_SRC="$REPO_DIR/scripts/opennexus.sh"
if [ -f "$CLI_SRC" ]; then
  run install -m 0755 -o root -g root "$CLI_SRC" /usr/local/sbin/opennexus
  run install -d -m 0755 /etc/bash_completion.d
  run install -m 0644 -o root -g root "$REPO_DIR/scripts/opennexus.bash-completion" /etc/bash_completion.d/opennexus
  # gemeinsame Hilfsfunktionen fuer `opennexus ssh password` (der Befehl laeuft ausserhalb des Repos)
  run install -d -m 0755 /usr/local/lib/opennexus
  run install -m 0644 -o root -g root "$REPO_DIR/scripts/lib/sshpw.sh" /usr/local/lib/opennexus/sshpw.sh
  run install -m 0644 -o root -g root "$REPO_DIR/scripts/lib/sshkex.sh" /usr/local/lib/opennexus/sshkex.sh
  # Pfade, die der Befehl braucht (er laeuft ausserhalb des Repos): Repo, Zustand, Freigabeseite, Anmelde-Herkunft
  write_file "$CONF_DIR/opennexus.env" 0644 root:root <<EOF
# von scripts/host-setup.sh geschrieben; gelesen von /usr/local/sbin/opennexus (keine Geheimnisse)
OPENNEXUS_REPO=$REPO_DIR
OPENNEXUS_STATE_DIR=$STATE_DIR/nexusd
OPENNEXUS_APPROVERS=$CONF_DIR/approvers.json
OPENNEXUS_LOGIN_ORIGIN=$LOGIN_ORIGIN
OPENNEXUS_LIBEXEC=$LIBEXEC_DIR
OPENNEXUS_NEXUSD_PORT=$([ "$NEXUSD_TCP" = 0 ] || printf %s "$NEXUSD_PORT")
OPENNEXUS_RELAY_PORT=$RELAY_PORT
EOF
  note "opennexus status | logs | restart | update | diag | approver add | cell exec | backup now | version   (opennexus help)"
fi

# --------------------------------------------------------------------------
# Autostart: alles kommt nach einem Neustart ohne Zutun wieder (Zellen: boot.autostart + Prioritaet, setzt nexusd)
# --------------------------------------------------------------------------
step "Autostart: Incus, Dienste und Selbstpruefung"
if [ "$INCUS_SOURCE" = zabbly ]; then
  if [ "$DRY_RUN" = 1 ]; then
    note "(Trockenlauf: wuerde pruefen, dass die OpenNexus-Drop-ins auf incus.service/incus-startup.service wirken)"
  else
    run systemctl daemon-reload
    _msg="$(incus_dropin_check 1)" || die "Incus aus Zabbly: $_msg. Abbruch (keine Zelle darf ohne vorgeschaltete Zellen-Firewall starten)."
    note "Incus-Einheiten und OpenNexus-Drop-ins (Firewall vor Incus, OOM-Schutz) wirken"
  fi
fi
for u in incus.socket incus.service incus-startup.service; do
  if [ "$DRY_RUN" = 1 ] || systemctl cat "$u" >/dev/null 2>&1; then run systemctl enable "$u"; else note "Einheit $u gibt es nicht: uebersprungen"; fi
done
STATUS_SRC="$REPO_DIR/scripts/opennexus-status.sh"
if [ -f "$STATUS_SRC" ]; then
  run install -m 0755 -o root -g root "$STATUS_SRC" /usr/local/sbin/opennexus-status
  note "Selbstpruefung: sudo opennexus-status (jede Komponente gruen/rot)"
fi

# --------------------------------------------------------------------------
# Fertig
# --------------------------------------------------------------------------
step "Fertig"
cat <<EOF
    Pool:        $CHOSEN ($POOL_NAME)
    Image-Volume: $IMG_VOL_INFO
    Bruecke:     $BRIDGE ($BRIDGE_ADDR)
    nexusd:      Unix-Socket /run/nexusd/nexusd.sock (Gruppe opennexus)$([ "$NEXUSD_TCP" = 0 ] || printf ', TCP 127.0.0.1:%s' "$NEXUSD_PORT")
    Freigabe:    $([ -n "$APPROVAL_LISTEN" ] && echo "$APPROVAL_ORIGIN (Seite auf $APPROVAL_LISTEN; Genehmiger-Passkey: im Panel als Administrator unter Sicherheit > Anmeldung > Freigabe-Passkey einrichten; die Seite funktioniert nur vom Panel aus)" || echo "KEINE Freigabeseite (--approval-listen/--approval-origin)")
    Relay:       $RELAY_DONE
    Edge-Caddy:  $([ -n "$EDGE_CADDY" ] && echo "signierter Build in $EDGE_DIR (nexusd prueft Signatur und Hash beim Start)" || echo "KEINER: p-edge wird nicht bereitgestellt (--edge-caddy, kein Rueckfall auf Debians Caddy; HP-01)")
    Firewall:    opennexus-cell-firewall.service laedt die Zellenregeln vor Incus (ohne sie startet keine Zelle)
    Anmeldung:   Genehmiger muessen eine andere Herkunft haben als $LOGIN_ORIGIN (nexusd approver add)
    Ingress:     $INGRESS$([ "$INGRESS" = tunnel ] || echo " (kein cloudflared)")
    SSH:         $SSH_STATE
    Pruefen:     $([ "$NEXUSD_TCP" = 0 ] && echo "curl -s --unix-socket /run/nexusd/nexusd.sock http://localhost/v1/health" || echo "curl -s http://127.0.0.1:$NEXUSD_PORT/v1/health")
    Control Plane: NEXUSD_URL=$([ "$NEXUSD_TCP" = 0 ] && echo "unix:///run/nexusd/nexusd.sock" || echo "http://127.0.0.1:$NEXUSD_PORT") (der simulierte Dev-Stack bleibt auf 7701)
    Weiter:      docs/betrieb/entwicklungs-host.md (Control Plane verbinden, erste Website, Tunnel)
EOF
[ "$DRY_RUN" = 1 ] && echo "    (Trockenlauf: nichts wurde veraendert.)"
exit 0
