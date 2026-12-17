#!/usr/bin/env bash
# OpenNexus OS - Control Plane in Produktion installieren (Debian 13, nach scripts/host-setup.sh).
#
#   sudo bash scripts/install-panel.sh keygen                      # 1. Schluessel der Control Plane erzeugen (vor host-setup)
#   sudo bash scripts/install-panel.sh --dry-run [Optionen]        # 3. ansehen
#   sudo bash scripts/install-panel.sh [Optionen]                  # 3. installieren
#
# Was es tut (ADR-0022): legt die Plattformzelle p-panel an (nexusd, Rolle panel), spielt das signierte Release
# (scripts/build-panel-release.sh) hinein, erzeugt APP_SECRET und die Datenbank (PostgreSQL in derselben Zelle, Unix-Socket,
# keine Passwoerter), schreibt /etc/opennexus-panel/panel.env, fuehrt Migrationen aus, startet PHP-FPM, Caddy, den
# Messenger-Worker und alle Timer, legt den ersten Betreiber an und routet panel.<domain> ueber die Edge.
# PHP laeuft nie als root und nie auf dem Host. Dieses Skript ist der einzige Teil, der als root in die Zelle greift
# (incus exec/file push, wie host-setup.sh bei der Einrichtung des Hosts); die Control Plane selbst bleibt unprivilegiert.
#
# Idempotent: jeder Schritt prueft den Ist-Zustand. Ein zweiter Lauf aendert nichts, was schon stimmt; ein vorhandenes
# panel.env (und damit APP_SECRET) wird NIE ueberschrieben. Updates: scripts/update-panel.sh.
# Doku: docs/handbuch/admin/installation-und-ersteinrichtung.md, docs/decisions/adr-0022-control-plane-production.md

set -euo pipefail

REPO_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
# shellcheck source=lib/nexusd-call.sh
. "$REPO_DIR/scripts/lib/nexusd-call.sh"

# --------------------------------------------------------------------------
# Standardwerte
# --------------------------------------------------------------------------
DRY_RUN=0
MODE=install
RELEASE=""                # signiertes Release (.tar.gz; daneben .entry.json und .entry.json.sig)
PUBKEY=""                 # oeffentlicher Store-Schluessel (PEM), mit dem der Eintrag signiert wurde
DOMAIN=""                 # Basis-Domain der Plattform (NEXUS_BASE_DOMAIN)
PANEL_HOST=""             # Standard: panel.<domain>
APPROVAL_ORIGIN=""        # Standard: aus nexusd.service gelesen (--approval-origin)
UPDATE_FEED=""            # https-URL des signierten Update-Feeds
UPDATE_PUBKEY=""          # oeffentlicher Schluessel des Feeds (PEM-Datei)
MAIL_DSN="null://null"
MAIL_FROM=""
PUBLIC_IPV4=""
PANEL_PORT=""             # nur direct: oeffentlicher Port des Panels (Standard 4200); das Panel ist NICHT auf 80/443 erreichbar
ACME_EMAIL=""             # nur direct: Konto fuer Let's Encrypt (edge.acme.set)
ACME_STAGING=0            # nur direct: Staging-CA (Test, Zertifikat nicht vertraut)
PUBLIC_IPV6=""
EDGE_HOSTNAME=""
OPERATOR_EMAIL=""
OPERATOR_NAME="Betreiber"
INGRESS="auto"            # auto | tunnel | direct | none
DB_NAME=nexus
CELL=p-panel
EDGE=p-edge
CP_DIR="${OPENNEXUS_CP_DIR:-/etc/opennexus-cp}"   # nur fuer Tests ueberschreibbar
PQ_KEY_NAME=nexusd-client-mldsa.key               # ML-DSA-65-Schluessel der Control Plane (HP-08), neben nexusd-client.key
KEYRING_NAME=keyring                              # HP-07: ein Schluessel je Zweck statt APP_SECRET (App\Security\Keys), $CP_DIR/keyring/<zweck>.keys
KEY_PURPOSES="secrets reauth signed-links sso csrf"
ROTATE_PURPOSE=""
CP_UID=2000               # Benutzer nexus-cp in der Zelle = Besitzer der Schluessel auf dem Host (nexusd, panel.go)
CONF_DIR=/etc/opennexus
APP_DIR=/opt/opennexus-panel
STATE_IN=/var/lib/opennexus-panel
ENV_IN=/etc/opennexus-panel

usage() {
  sed -n '2,19p' "$0" | sed 's/^# \{0,1\}//'
  cat <<'EOF'

Unterbefehle:
  keygen                  erzeugt /etc/opennexus-cp (nexusd-client.key/.pub, audit.key); danach host-setup.sh mit
                          --trust-key /etc/opennexus-cp/nexusd-client.pub. Ueberschreibt nie vorhandene Schluessel.
  install (Standard)      installiert die Control Plane in p-panel
  rotate-key <zweck>      HP-07: neuer aktiver Schluessel in $CP_DIR/keyring/<zweck>.keys (secrets reauth signed-links sso csrf);
                          aeltere bleiben lesbar. Danach Neustart php-fpm/Worker, bei secrets zusaetzlich nexus:secrets:rewrap
  ensure-env              ergaenzt in einer vorhandenen panel.env NUR fehlende Zeilen NEXUS_UPDATE_FEED/NEXUS_UPDATE_PUBKEY
                          (--update-feed und --update-pubkey Pflicht; sonst nichts angefasst, APP_SECRET nie), erneuert
                          $CP_DIR/update.pub aus dem Release (Schluesselrotation) und startet php-fpm und Worker neu,
                          wenn sich etwas geaendert hat

Optionen (install):
  --dry-run               nur anzeigen, nichts veraendern
  --release <datei>       signiertes Release (.tar.gz mit .entry.json und .entry.json.sig daneben). Pflicht.
  --pubkey <pem>          oeffentlicher Store-Schluessel, mit dem das Release signiert wurde. Pflicht.
  --domain <domain>       Basis-Domain (NEXUS_BASE_DOMAIN), z. B. example.com. Pflicht.
  --panel-host <host>     Hostname des Panels (Standard panel.<domain>); MUSS zu --login-origin von host-setup.sh passen
  --approval-origin <url> https-Herkunft der Freigabeseite (Standard: aus dem nexusd-Dienst)
  --update-feed <url>     https-URL des signierten Update-Feeds, --update-pubkey <pem> sein oeffentlicher Schluessel.
                          Ohne beides laeuft der Update-Check nicht (nur eine Meldung im Journal).
  --mail-dsn <dsn>        MAILER_DSN (Standard null://null: kein Versand), --mail-from <adresse>
                          (smtp-Ziele muessen bei host-setup.sh mit --panel-egress erlaubt sein)
  --public-ipv4 <ip> | --public-ipv6 <ip> | --edge-hostname <name>   Ziel fuer A-/AAAA-/CNAME-Eintraege eigener Domains
  --operator-email <e-mail> --operator-name <name>   erster Betreiber (Pflicht bei der ersten Installation)
  --panel-port <port>     nur direct: das Panel laeuft NUR auf https://<panel-host>:<port> (Standard 4200; 80/443 bleiben fuer
                          Kundenseiten). Leitet <port> an p-edge weiter und setzt die Herkunft auf https://<panel-host>:<port>.
  --acme-email <e-mail>   nur direct: ACME-Konto fuer Let's Encrypt (Standard: --operator-email); --acme-staging: Staging-CA
  --ingress <art>         auto (Standard) | tunnel | direct | none: wie panel.<domain> die Edge erreicht (nur Hinweise
                          am Ende; die Route in p-edge wird immer gesetzt, ausser bei none)
  -h, --help
EOF
}

while [ $# -gt 0 ]; do
  case "$1" in
    keygen) MODE=keygen ;;
    install) MODE=install ;;
    ensure-env) MODE=ensure-env ;;
    rotate-key) MODE=rotate-key; ROTATE_PURPOSE="${2:?rotate-key braucht einen Zweck: $KEY_PURPOSES}"; shift ;;
    --dry-run) DRY_RUN=1 ;;
    --release) RELEASE="${2:?--release braucht eine Datei}"; shift ;;
    --pubkey) PUBKEY="${2:?--pubkey braucht eine PEM-Datei}"; shift ;;
    --domain) DOMAIN="${2:?--domain braucht eine Domain}"; shift ;;
    --panel-host) PANEL_HOST="${2:?}"; shift ;;
    --approval-origin) APPROVAL_ORIGIN="${2:?}"; shift ;;
    --update-feed) UPDATE_FEED="${2:?}"; shift ;;
    --update-pubkey) UPDATE_PUBKEY="${2:?}"; shift ;;
    --mail-dsn) MAIL_DSN="${2:?}"; shift ;;
    --mail-from) MAIL_FROM="${2:?}"; shift ;;
    --public-ipv4) PUBLIC_IPV4="${2:?}"; shift ;;
    --public-ipv6) PUBLIC_IPV6="${2:?}"; shift ;;
    --edge-hostname) EDGE_HOSTNAME="${2:?}"; shift ;;
    --operator-email) OPERATOR_EMAIL="${2:?}"; shift ;;
    --operator-name) OPERATOR_NAME="${2:?}"; shift ;;
    --ingress) INGRESS="${2:?}"; shift ;;
    --panel-port) PANEL_PORT="${2:?--panel-port braucht eine Portnummer}"; shift ;;
    --acme-email) ACME_EMAIL="${2:?}"; shift ;;
    --acme-staging) ACME_STAGING=1 ;;
    -h|--help) usage; exit 0 ;;
    *) echo "Unbekannte Option: $1" >&2; usage >&2; exit 2 ;;
  esac
  shift
done

step() { printf '\n==> %s\n' "$*"; }
note() { printf '    %s\n' "$*"; }
die()  { printf 'FEHLER: %s\n' "$*" >&2; exit 1; }
# run <befehl> [args...]: zeigt den Befehl und fuehrt ihn aus (nie ueber eine Shell-Zeichenkette)
run() {
  printf '    + %s\n' "$*"
  [ "$DRY_RUN" = 1 ] || "$@"
}
have() { command -v "$1" >/dev/null 2>&1; }
cexec() { incus exec "$CELL" -- "$@"; }
# crun: wie run, in der Zelle
crun() { printf '    + [%s] %s\n' "$CELL" "$*"; [ "$DRY_RUN" = 1 ] || cexec "$@"; }

envline() { # KEY VALUE: eine Zeile fuer panel.env; Werte duerfen von systemd und von der Shell gelesen werden
  case "$2" in *'"'*|*'$'*|*'`'*|*'\'*|*$'\n'*) die "Wert fuer $1 enthaelt ein Sonderzeichen (\" \$ \` \\), das in panel.env nicht erlaubt ist" ;; esac
  printf '%s="%s"\n' "$1" "$2"
}

# env_has NAME: panel.env (in $cur) definiert NAME schon - auch als "export NAME=" oder mit fuehrenden Leerzeichen (systemd und die Shell
# lesen beides); eine zweite, spaeter stehende Definition wuerde die vorhandene ueberschreiben. Auskommentierte Zeilen zaehlen nicht.
env_has() { grep -Eq "^[[:space:]]*(export[[:space:]]+)?$1=" <<<"$cur"; }
# env_value NAME: Wert der letzten Definition, ohne Anfuehrungszeichen
env_value() { grep -E "^[[:space:]]*(export[[:space:]]+)?$1=" <<<"$cur" | tail -n1 | sed -E "s/^[[:space:]]*(export[[:space:]]+)?$1=//; s/^[\"']//; s/[\"'][[:space:]]*\$//"; }

# ensure_feed_env: fehlende Update-Feed-Zeilen in einer vorhandenen panel.env ergaenzen (nie ein vorhandener Wert, nie APP_SECRET).
# Zeigt NEXUS_UPDATE_PUBKEY auf $CP_DIR/update.pub (oder fehlt die Zeile), wird die Datei IMMER aus dem verifizierten Release neu
# installiert (ein rotierter Feed-Schluessel erreicht so die Hosts); php-fpm/Worker starten nur bei einer Aenderung neu.
# Rueckgabe 0; setzt FEED_ENV_CHANGED=1, wenn sich etwas geaendert hat.
FEED_ENV_CHANGED=0
FEED_TMP=""
ensure_feed_env() {
  local add=() cur pubfile="$CP_DIR/update.pub" cur_pub feed=0 pq=0
  [ -n "$UPDATE_FEED" ] && [ -n "$UPDATE_PUBKEY" ] && feed=1
  # HP-08: gibt es den ML-DSA-65-Schluessel (keygen), signiert das Panel zusaetzlich damit (NEXUSD_PQ_KEY). Die Zeile kommt VOR dem
  # Eintrag des Schluessels in trusted-keys.pem: nexusd wertet die zweite Signatur erst aus, wenn es den Schluessel kennt.
  [ -f "$CP_DIR/$PQ_KEY_NAME" ] && pq=1
  # HP-07: gibt es den Schluesselbund (keygen), nutzt das Panel ihn (NEXUS_KEYRING_DIR); vorhandene Geheimnisse bleiben lesbar
  [ -f "$CP_DIR/$KEYRING_NAME/secrets.keys" ] && pq=1
  [ "$feed" = 1 ] || [ "$pq" = 1 ] || return 0
  if [ "$DRY_RUN" = 1 ]; then
    [ "$feed" = 0 ] || note "wuerde fehlende Zeilen NEXUS_UPDATE_FEED/NEXUS_UPDATE_PUBKEY in $ENV_IN/panel.env ergaenzen (sonst unveraendert), $pubfile aus dem Release erneuern (Schluesselrotation) und bei Aenderung php-fpm/Worker neu starten"
    [ "$pq" = 0 ] || note "wuerde NEXUSD_PQ_KEY=$CP_DIR/$PQ_KEY_NAME in $ENV_IN/panel.env ergaenzen, falls die Zeile fehlt (HP-08)"
    return 0
  fi
  cur="$(cexec cat "$ENV_IN/panel.env")" || die "$ENV_IN/panel.env nicht lesbar"
  [ ! -f "$CP_DIR/$PQ_KEY_NAME" ] || env_has NEXUSD_PQ_KEY || add+=("$(envline NEXUSD_PQ_KEY "$CP_DIR/$PQ_KEY_NAME")")
  [ ! -f "$CP_DIR/$KEYRING_NAME/secrets.keys" ] || env_has NEXUS_KEYRING_DIR || add+=("$(envline NEXUS_KEYRING_DIR "$CP_DIR/$KEYRING_NAME")")
  [ "$feed" = 0 ] || env_has NEXUS_UPDATE_FEED || add+=("$(envline NEXUS_UPDATE_FEED "$UPDATE_FEED")")
  if [ "$feed" = 0 ]; then cur_pub=""; elif env_has NEXUS_UPDATE_PUBKEY; then cur_pub="$(env_value NEXUS_UPDATE_PUBKEY)"; else cur_pub="$pubfile"; add+=("$(envline NEXUS_UPDATE_PUBKEY "$pubfile")"); fi
  if [ "$feed" = 1 ] && [ "$cur_pub" = "$pubfile" ] && ! cmp -s "$UPDATE_PUBKEY" "$pubfile" 2>/dev/null; then
    # der Schluesselordner ist in der Zelle nur lesbar: die Datei liegt auf dem Host
    run install -m 0644 -o "$CP_UID" -g "$CP_UID" "$UPDATE_PUBKEY" "$pubfile"
    note "$pubfile aus dem Release erneuert"
    FEED_ENV_CHANGED=1
  fi
  if [ ${#add[@]} -eq 0 ]; then note "panel.env enthaelt die Zeilen schon: unveraendert"; return 0; fi
  # die Kopie enthaelt APP_SECRET: auf jedem Ausgang (auch bei einem Fehler oder Signal) entfernen
  trap 'rm -f "$FEED_TMP"' EXIT
  trap 'exit 143' TERM; trap 'exit 130' INT
  FEED_TMP="$(umask 077; mktemp)"
  { printf '%s\n' "$cur"; printf '%s\n' "${add[@]}"; } >"$FEED_TMP"
  run incus file push --mode 0640 --uid 0 --gid "$CP_UID" "$FEED_TMP" "$CELL$ENV_IN/panel.env"
  rm -f "$FEED_TMP"; FEED_TMP=""
  note "ergaenzt in $ENV_IN/panel.env: $(printf '%s\n' "${add[@]}" | cut -d= -f1 | paste -sd' ' -)"
  FEED_ENV_CHANGED=1
}

# --------------------------------------------------------------------------
# ensure-env: nur die Update-Feed-Zeilen einer vorhandenen panel.env
# --------------------------------------------------------------------------
if [ "$MODE" = ensure-env ]; then
  step "Update-Feed und NEXUSD_PQ_KEY in $ENV_IN/panel.env ergaenzen (nur fehlende Zeilen)"
  if [ -z "$UPDATE_FEED" ] && [ -z "$UPDATE_PUBKEY" ] && { [ -f "$CP_DIR/$PQ_KEY_NAME" ] || [ -f "$CP_DIR/$KEYRING_NAME/secrets.keys" ]; }; then
    [ "$DRY_RUN" = 1 ] || [ "$(id -u)" = 0 ] || die "als root ausfuehren: sudo bash $0 ensure-env"
    ensure_feed_env
    if [ "$FEED_ENV_CHANGED" = 1 ]; then crun systemctl restart php8.4-fpm opennexus-worker.service; fi
    # HP-07: vorhandene Geheimnisse auf den Schluessel des Bundes umschluesseln (idempotent; Unlesbares bleibt unveraendert)
    [ ! -f "$CP_DIR/$KEYRING_NAME/secrets.keys" ] || crun nexus-console nexus:secrets:rewrap --no-interaction
    exit 0
  fi
  [ -n "$UPDATE_FEED" ] && [ -n "$UPDATE_PUBKEY" ] || die "--update-feed und --update-pubkey sind Pflicht (ohne sie nur, wenn $CP_DIR/$PQ_KEY_NAME existiert)"
  [[ "$UPDATE_FEED" =~ ^https://[A-Za-z0-9._~:/?#@!\&\'()*+,\;=%-]+$ ]] || die "--update-feed: https-URL erwartet"
  [ -f "$UPDATE_PUBKEY" ] && grep -q 'BEGIN PUBLIC KEY' "$UPDATE_PUBKEY" || die "--update-pubkey: oeffentliche PEM-Datei erwartet"
  grep -q 'PRIVATE KEY' "$UPDATE_PUBKEY" && die "$UPDATE_PUBKEY enthaelt einen PRIVATEN Schluessel"
  [ "$DRY_RUN" = 1 ] || [ "$(id -u)" = 0 ] || die "als root ausfuehren: sudo bash $0 ensure-env ..."
  [ "$DRY_RUN" = 1 ] || have incus || die "incus fehlt"
  ensure_feed_env
  if [ "$FEED_ENV_CHANGED" = 1 ]; then crun systemctl restart php8.4-fpm opennexus-worker.service; fi
  exit 0
fi

# --------------------------------------------------------------------------
# keygen
# --------------------------------------------------------------------------
if [ "$MODE" = rotate-key ]; then
  step "Neuer aktiver Schluessel fuer $ROTATE_PURPOSE (HP-07)"
  [ "$DRY_RUN" = 1 ] || [ "$(id -u)" = 0 ] || die "als root ausfuehren: sudo bash $0 rotate-key $ROTATE_PURPOSE"
  case " $KEY_PURPOSES " in *" $ROTATE_PURPOSE "*) ;; *) die "Zweck: $KEY_PURPOSES" ;; esac
  f="$CP_DIR/$KEYRING_NAME/$ROTATE_PURPOSE.keys"
  [ -f "$f" ] || die "$f fehlt (zuerst: sudo bash $0 keygen)"
  grep -Evq '^[a-z0-9]{1,16} [A-Za-z0-9+/]{43}=$' "$f" && die "$f ist beschaedigt: unveraendert"
  if [ "$DRY_RUN" = 1 ]; then note "wuerde eine neue erste Zeile in $f schreiben"; exit 0; fi
  t="$(umask 077; mktemp "$CP_DIR/$KEYRING_NAME/.rotate.XXXXXX")"
  { printf 'k%s %s\n' "$(date -u +%y%m%d%H%M%S)" "$(openssl rand -base64 32)"; cat "$f"; } >"$t"
  chmod 0400 "$t"; chown "$CP_UID:$CP_UID" "$t"; mv -f "$t" "$f"
  crun systemctl restart php8.4-fpm opennexus-worker.service
  [ "$ROTATE_PURPOSE" != secrets ] || crun nexus-console nexus:secrets:rewrap --no-interaction
  note "fertig: $f (aeltere Schluessel bleiben lesbar; entfernen erst nach nexus:secrets:rewrap)"
  exit 0
fi

if [ "$MODE" = keygen ]; then
  step "Schluessel der Control Plane in $CP_DIR"
  [ "$DRY_RUN" = 1 ] || [ "$(id -u)" = 0 ] || die "als root ausfuehren: sudo bash $0 keygen"
  have openssl || die "openssl fehlt"
  # Besitzer ist die uid des Benutzers nexus-cp IN der Zelle (idmapped Mount, nur lesend): auf dem Host gibt es diesen Benutzer nicht.
  run install -d -m 0700 -o "$CP_UID" -g "$CP_UID" "$CP_DIR"
  gen() { # name
    local f="$CP_DIR/$1"
    if [ -e "$f" ]; then note "vorhanden, bleibt: $f"; return 0; fi
    run openssl genpkey -algorithm ed25519 -out "$f"
    run chmod 0400 "$f"
    run chown "$CP_UID:$CP_UID" "$f"
  }
  gen nexusd-client.key
  gen audit.key
  # HP-08: zweiter Signierschluessel ML-DSA-65 (FIPS 204), Seed-Form (Go liest nur sie; PHP/OpenSSL lesen beide). OpenSSL >= 3.5 noetig.
  if [ -e "$CP_DIR/$PQ_KEY_NAME" ]; then note "vorhanden, bleibt: $CP_DIR/$PQ_KEY_NAME"
  else
    openssl list -signature-algorithms 2>/dev/null | grep -qi 'ML-DSA-65' || die "openssl $(openssl version 2>/dev/null | cut -d' ' -f2) kennt ML-DSA-65 nicht (OpenSSL >= 3.5 noetig, Debian 13)"
    run openssl genpkey -provparam ml-dsa.output_formats=seed-only -algorithm ML-DSA-65 -out "$CP_DIR/$PQ_KEY_NAME"
    run chmod 0400 "$CP_DIR/$PQ_KEY_NAME"
    run chown "$CP_UID:$CP_UID" "$CP_DIR/$PQ_KEY_NAME"
  fi
  # HP-07: ein Schluessel je Zweck (32 Zufallsbytes, Zeile "<kid> <base64>"); vorhandene Dateien bleiben
  run install -d -m 0700 -o "$CP_UID" -g "$CP_UID" "$CP_DIR/$KEYRING_NAME"
  for p in $KEY_PURPOSES; do
    f="$CP_DIR/$KEYRING_NAME/$p.keys"
    if [ -e "$f" ]; then note "vorhanden, bleibt: $f"; continue; fi
    if [ "$DRY_RUN" = 1 ]; then note "+ Schluessel $f (0400)"; continue; fi
    ( umask 077; printf 'k%s %s\n' "$(date -u +%y%m%d%H%M%S)" "$(openssl rand -base64 32)" >"$f" )
    chmod 0400 "$f"; chown "$CP_UID:$CP_UID" "$f"
  done
  # nexusd-client.pub = Schluesselsatz (Ed25519, dann ML-DSA-65): immer aus den privaten Schluesseln neu abgeleitet (deterministisch).
  # Mit dem ML-DSA-Block verlangt nexusd beide Signaturen; der Eintrag beim Host folgt mit host-setup.sh --trust-key ... [--replace-trust-key].
  if [ "$DRY_RUN" = 1 ]; then note "+ openssl pkey -pubout (Ed25519 + ML-DSA-65) > $CP_DIR/nexusd-client.pub"
  else
    pubtmp="$(mktemp)"
    openssl pkey -in "$CP_DIR/nexusd-client.key" -pubout >"$pubtmp" || die "nexusd-client.key unlesbar"
    openssl pkey -in "$CP_DIR/$PQ_KEY_NAME" -pubout >>"$pubtmp" || die "$PQ_KEY_NAME unlesbar"
    cmp -s "$pubtmp" "$CP_DIR/nexusd-client.pub" 2>/dev/null && note "unveraendert: $CP_DIR/nexusd-client.pub" || note "geschrieben: $CP_DIR/nexusd-client.pub (Ed25519 + ML-DSA-65)"
    install -m 0644 -o "$CP_UID" -g "$CP_UID" "$pubtmp" "$CP_DIR/nexusd-client.pub"; rm -f "$pubtmp"
  fi
  cat <<EOF

Weiter:
  sudo bash scripts/host-setup.sh --trust-key $CP_DIR/nexusd-client.pub --login-origin https://panel.<domain> \\
    --approval-listen 0.0.0.0:18730 --approval-origin https://freigabe.<domain> --edge-caddy <caddy> --edge-caddy-pubkey <store-pubkey.pem> [--ingress tunnel] [--panel-egress smtp.example.com:587] ...
  sudo bash scripts/install-panel.sh --release <release.tar.gz> --pubkey <store-pubkey.pem> --domain <domain> --operator-email <e-mail>

Bestehender Host (Umstieg auf die hybride Signatur, HP-08, und den Schluesselbund, HP-07), in DIESER Reihenfolge:
  1. sudo bash scripts/install-panel.sh ensure-env: traegt NEXUSD_PQ_KEY und NEXUS_KEYRING_DIR in panel.env ein, startet php-fpm/Worker neu
     (das Panel signiert doppelt) und schluesselt die gespeicherten Geheimnisse um (nexus:secrets:rewrap)
  2. sudo bash scripts/host-setup.sh --trust-key $CP_DIR/nexusd-client.pub --replace-trust-key ...  (nexusd und Relay verlangen ab dann beide)

Sichere $CP_DIR/audit.key, nexusd-client.key, $PQ_KEY_NAME und den Ordner $KEYRING_NAME ausserhalb dieses Servers (Passwortmanager): ohne sie ist die Kette der
Audit-Pruefpunkte nicht mehr beweisbar und der Host vertraut einer anderen Control Plane nicht.
EOF
  exit 0
fi

# --------------------------------------------------------------------------
# install: Voraussetzungen
# --------------------------------------------------------------------------
step "Voraussetzungen pruefen"
if [ "$DRY_RUN" = 1 ]; then
  note "TROCKENLAUF: es wird nichts veraendert; Zustand des Hosts (nexusd, Incus, Zelle) wird nicht gelesen."
else
  [ "$(id -u)" = 0 ] || die "als root ausfuehren: sudo bash $0 ..."
  # in a subshell: os-release sets VERSION and NAME, which must not replace variables of this script
  # shellcheck disable=SC1091
  [ "$( (. /etc/os-release; printf '%s %s' "${ID:-}" "${VERSION_ID:-}") 2>/dev/null)" = "debian 13" ] || die "nur Debian 13 wird unterstuetzt"
fi
for t in jq openssl curl sha256sum tar; do have "$t" || die "$t fehlt (apt-get install $t)"; done
[ "$DRY_RUN" = 1 ] || have incus || die "incus fehlt: zuerst scripts/host-setup.sh"
[ -n "$RELEASE" ] || die "--release <datei> fehlt (scripts/build-panel-release.sh build, dann sign)"
[ -n "$PUBKEY" ] || die "--pubkey <pem> fehlt (oeffentlicher Store-Schluessel)"
[ -n "$DOMAIN" ] || die "--domain <domain> fehlt"
[[ "$DOMAIN" =~ ^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$ ]] || die "--domain: Kleinbuchstaben, Ziffern, Bindestriche und Punkte erwartet"
[ -n "$PANEL_HOST" ] || PANEL_HOST="panel.$DOMAIN"
[[ "$PANEL_HOST" =~ ^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$ ]] || die "--panel-host: ungueltiger Hostname"
case "$INGRESS" in auto|tunnel|direct|none) ;; *) die "--ingress: auto | tunnel | direct | none" ;; esac
if [ "$INGRESS" = direct ] && [ -z "$PANEL_PORT" ]; then PANEL_PORT=4200; fi
[ -z "$PANEL_PORT" ] || { [ "$INGRESS" = direct ] && [[ "$PANEL_PORT" =~ ^[0-9]{4,5}$ ]] && [ "$PANEL_PORT" -ge 1024 ] && [ "$PANEL_PORT" -le 65535 ] && ! [[ "$PANEL_PORT" =~ ^(77[0-9][0-9]|18[0-9][0-9][0-9]|20241|5173)$ ]]; } || die "--panel-port: nur mit --ingress direct, 1024-65535 (ohne 7700-7799, 18000-18999, 20241, 5173)"
[ -z "$ACME_EMAIL" ] || [[ "$ACME_EMAIL" =~ ^[^@[:space:]\"]+@[^@[:space:]\"]+$ ]] || die "--acme-email: ungueltige Adresse"
PANEL_ORIGIN="https://$PANEL_HOST${PANEL_PORT:+:$PANEL_PORT}"
[ -f "$RELEASE" ] && [ -f "${RELEASE%.tar.gz}.entry.json" ] && [ -f "${RELEASE%.tar.gz}.entry.json.sig" ] || die "Release, .entry.json und .entry.json.sig muessen nebeneinander liegen: $RELEASE"
[ -f "$PUBKEY" ] || die "Schluesseldatei fehlt: $PUBKEY"
grep -q 'BEGIN PUBLIC KEY' "$PUBKEY" || die "$PUBKEY ist kein oeffentlicher PEM-Schluessel"
grep -q 'PRIVATE KEY' "$PUBKEY" && die "$PUBKEY enthaelt einen PRIVATEN Schluessel - nur den oeffentlichen angeben"
[ -z "$UPDATE_FEED" ] || [[ "$UPDATE_FEED" =~ ^https://[A-Za-z0-9._~:/?#@!\&\'()*+,\;=%-]+$ ]] || die "--update-feed: https-URL erwartet"
{ [ -n "$UPDATE_FEED" ] && [ -n "$UPDATE_PUBKEY" ]; } || { [ -z "$UPDATE_FEED" ] && [ -z "$UPDATE_PUBKEY" ]; } || die "--update-feed und --update-pubkey gehoeren zusammen"
[ -z "$UPDATE_PUBKEY" ] || { [ -f "$UPDATE_PUBKEY" ] && grep -q 'BEGIN PUBLIC KEY' "$UPDATE_PUBKEY"; } || die "--update-pubkey: oeffentliche PEM-Datei erwartet"
[ -n "$MAIL_FROM" ] || MAIL_FROM="panel@$DOMAIN"
[ -z "$OPERATOR_EMAIL" ] || [[ "$OPERATOR_EMAIL" =~ ^[^@[:space:]\"]+@[^@[:space:]\"]+$ ]] || die "--operator-email: ungueltige Adresse"
[ -z "$PUBLIC_IPV4" ] || [[ "$PUBLIC_IPV4" =~ ^[0-9.]+$ ]] || die "--public-ipv4: ungueltig"
[ -z "$PUBLIC_IPV6" ] || [[ "$PUBLIC_IPV6" =~ ^[0-9a-fA-F:]+$ ]] || die "--public-ipv6: ungueltig"
[ -z "$EDGE_HOSTNAME" ] || [[ "$EDGE_HOSTNAME" =~ ^[A-Za-z0-9.-]+$ ]] || die "--edge-hostname: ungueltig"

# Signatur und Hash des Release (build-panel-release.sh verify): VOR jeder Aenderung
step "Release pruefen (Signatur, Hash, Inhalt)"
NEXUS_STORE_PUBKEY="$PUBKEY" bash "$REPO_DIR/scripts/build-panel-release.sh" verify "$RELEASE" || die "Release ist nicht vertrauenswuerdig: nichts installiert"
ENTRY="${RELEASE%.tar.gz}.entry.json"
REL_DIR_NAME="$(jq -er .directory "$ENTRY")"
REL_VERSION="$(jq -er .version "$ENTRY")"
REL_IN="$APP_DIR/releases/$REL_DIR_NAME"
note "Release $REL_VERSION ($REL_DIR_NAME)"

if [ "$DRY_RUN" = 0 ]; then
  [ -f "$CP_DIR/nexusd-client.key" ] || die "$CP_DIR/nexusd-client.key fehlt: zuerst 'install-panel.sh keygen' und host-setup.sh --trust-key $CP_DIR/nexusd-client.pub"
  [ -f "$CP_DIR/audit.key" ] || die "$CP_DIR/audit.key fehlt: 'install-panel.sh keygen'"
  [ -S "$NEXUSD_SOCK" ] || die "nexusd-Socket fehlt ($NEXUSD_SOCK): laeuft nexusd mit --listen unix:...? (host-setup.sh)"
  UNIT=/etc/systemd/system/nexusd.service
  if [ -r "$UNIT" ]; then
    LOGIN_ORIGIN_UNIT="$(sed -n 's/.*--login-origin \([^ \\]*\).*/\1/p' "$UNIT" | head -1)"
    [ -z "$LOGIN_ORIGIN_UNIT" ] || [ "$LOGIN_ORIGIN_UNIT" = "$PANEL_ORIGIN" ] || die "nexusd wurde mit --login-origin $LOGIN_ORIGIN_UNIT eingerichtet, das Panel soll aber unter $PANEL_ORIGIN laufen. host-setup.sh mit --login-origin $PANEL_ORIGIN erneut ausfuehren (ADR-0017: Freigabe-Passkeys duerfen nicht dieselbe Herkunft haben)."
    [ -n "$APPROVAL_ORIGIN" ] || APPROVAL_ORIGIN="$(sed -n 's/.*--approval-origin \([^ \\]*\).*/\1/p' "$UNIT" | head -1)"
  fi
  # der oeffentliche Schluessel, dem nexusd vertraut, ist der dieser Control Plane
  want="$(openssl pkey -in "$CP_DIR/nexusd-client.key" -pubout 2>/dev/null | grep -v '^-' | tr -d '\n')"
  have_keys="$(grep -v '^-' /var/lib/opennexus/nexusd/trusted-keys.pem 2>/dev/null | tr -d '\n' || true)"
  case "$have_keys" in *"$want"*) ;; *) die "nexusd vertraut dem Schluessel $CP_DIR/nexusd-client.pub nicht (/var/lib/opennexus/nexusd/trusted-keys.pem): host-setup.sh --trust-key $CP_DIR/nexusd-client.pub [--replace-trust-key]" ;; esac
  # HP-08: nexusd verlangt die ML-DSA-65-Signatur erst, wenn trusted-keys.pem den Schluessel enthaelt (Schritt 2 des Umstiegs)
  if [ -f "$CP_DIR/$PQ_KEY_NAME" ]; then
    want_pq="$(openssl pkey -in "$CP_DIR/$PQ_KEY_NAME" -pubout 2>/dev/null | grep -v '^-' | tr -d '\n')"
    [ -n "$want_pq" ] || die "$CP_DIR/$PQ_KEY_NAME unlesbar (OpenSSL >= 3.5 noetig)"
    case "$have_keys" in *"$want_pq"*) note "nexusd verlangt beide Signaturen (Ed25519 + ML-DSA-65)" ;;
      *) note "HINWEIS: nexusd kennt den ML-DSA-65-Schluessel noch nicht (nur Ed25519 wird geprueft). Nach diesem Lauf: host-setup.sh --trust-key $CP_DIR/nexusd-client.pub --replace-trust-key" ;; esac
  fi
fi
[ -n "$APPROVAL_ORIGIN" ] || note "Hinweis: keine Freigabeseite bekannt (--approval-origin): Freigaben koennen dem Menschen nicht zeigen, was er signiert (B-04)."
[ -z "$APPROVAL_ORIGIN" ] || [ "${APPROVAL_ORIGIN#https://}" != "$PANEL_HOST" ] || die "die Freigabeseite braucht einen EIGENEN Hostnamen, nicht $PANEL_HOST (ADR-0017)"

# --------------------------------------------------------------------------
# 1. Plattformzellen: p-edge (nur wenn es fehlt) und p-panel
# --------------------------------------------------------------------------
platform_digest() { printf 'sha256:%s' "$(printf 'opennexus-platform-%s-1.0.0' "$1" | sha256sum | cut -d' ' -f1)"; }
ensure_role() { # role   (bis zu 6 Versuche: nexusd bricht einen Aufruf nach 140 s ab, die Paketinstallation darf laenger dauern)
  local role="$1" n=0 args
  args="$(jq -cn --arg r "$role" --arg d "$(platform_digest "$role")" '{role: $r, version: "1.0.0", image: {digest: $d}}')"
  printf '    + nexusd platform.cell.ensure %s\n' "$args"
  [ "$DRY_RUN" = 1 ] && return 0
  until nexusd_call platform.cell.ensure "$args" >/dev/null; do
    n=$((n + 1)); [ "$n" -lt 6 ] || die "platform.cell.ensure $role schlug fehl"
    note "Versuch $n/6 fehlgeschlagen, neuer Versuch in 15 s (die Installation in der Zelle laeuft weiter)"
    sleep 15
  done
}

step "Zelle $EDGE"
if [ "$INGRESS" = none ]; then
  note "--ingress none: p-edge wird nicht angefasst"
elif [ "$DRY_RUN" = 0 ] && incus info "$EDGE" >/dev/null 2>&1; then
  note "$EDGE existiert"
else
  ensure_role edge
fi

step "Zelle $CELL (nexusd platform.cell.ensure, Rolle panel)"
ensure_role panel
if [ "$DRY_RUN" = 0 ]; then
  [ "$(incus list "$CELL" -c s --format csv)" = RUNNING ] || die "$CELL laeuft nicht"
fi

# --------------------------------------------------------------------------
# 2. Release in die Zelle
# --------------------------------------------------------------------------
step "Release $REL_VERSION nach $REL_IN"
if [ "$DRY_RUN" = 0 ] && cexec test -f "$REL_IN/.complete"; then
  note "Release ist schon vorhanden"
else
  run incus file push --create-dirs --mode 0644 --uid 0 --gid 0 "$RELEASE" "$CELL$APP_DIR/releases/incoming/$(basename "$RELEASE")"
  crun tar -xzf "$APP_DIR/releases/incoming/$(basename "$RELEASE")" -C "$APP_DIR/releases" --no-same-owner
  crun rm -f "$APP_DIR/releases/incoming/$(basename "$RELEASE")"
  crun install -d -m 0750 -o nexus-cp -g nexus-cp "$REL_IN/components/control-plane/var"
  crun touch "$REL_IN/.complete"
fi

# --------------------------------------------------------------------------
# 3. Konfiguration: panel.env (nie ueberschreiben), caddy.env
# --------------------------------------------------------------------------
step "Konfiguration in der Zelle ($ENV_IN)"
edge_ip=""
if [ "$DRY_RUN" = 0 ] && [ "$INGRESS" != none ]; then
  edge_ip="$(incus list "$EDGE" -c 4 --format csv | sed -n 's/^\([0-9.]*\) (eth0).*/\1/p' | head -1)"
  [ -n "$edge_ip" ] || die "Adresse von $EDGE nicht ermittelt"
fi
[ -n "$edge_ip" ] || edge_ip="10.77.0.2"
note "Edge-Adresse $edge_ip (einzige erlaubte Gegenstelle des Panels)"

env_exists=0
if [ "$DRY_RUN" = 0 ] && cexec test -f "$ENV_IN/panel.env"; then env_exists=1; fi
if [ "$env_exists" = 1 ]; then
  note "$ENV_IN/panel.env existiert: bleibt unveraendert (APP_SECRET wird nie ersetzt; Aenderungen von Hand und danach update-panel.sh oder 'systemctl restart opennexus-worker php8.4-fpm'); nur fehlende Update-Feed-Zeilen werden ergaenzt"
  ensure_feed_env  # der Neustart folgt unten (Schritt "Release schalten und starten")
else
  TMP="$(umask 077; mktemp -d)"
  trap 'rm -rf "$TMP"' EXIT
  {
    envline APP_ENV prod
    envline APP_DEBUG 0
    if [ "$DRY_RUN" = 1 ]; then envline APP_SECRET "<wird erzeugt: openssl rand -base64 48>"; else envline APP_SECRET "$(openssl rand -base64 48)"; fi
    envline DATABASE_URL "postgresql://nexus-cp@localhost/$DB_NAME?host=/var/run/postgresql&serverVersion=17&charset=utf8"
    envline MESSENGER_TRANSPORT_DSN "doctrine://default?auto_setup=0"
    envline NEXUSD_URL "unix:///run/nexusd/nexusd.sock"
    envline NEXUSD_KEY "$CP_DIR/nexusd-client.key"
    if [ -f "$CP_DIR/$PQ_KEY_NAME" ] || [ "$DRY_RUN" = 1 ]; then envline NEXUSD_PQ_KEY "$CP_DIR/$PQ_KEY_NAME"; fi
    if [ -f "$CP_DIR/$KEYRING_NAME/secrets.keys" ] || [ "$DRY_RUN" = 1 ]; then envline NEXUS_KEYRING_DIR "$CP_DIR/$KEYRING_NAME"; fi
    envline NEXUS_AUDIT_KEY "$CP_DIR/audit.key"
    envline DEFAULT_URI "$PANEL_ORIGIN"
    envline NEXUS_ORIGIN "$PANEL_ORIGIN"
    envline NEXUS_RP_ID "$PANEL_HOST"
    envline NEXUS_BASE_DOMAIN "$DOMAIN"
    [ -z "$APPROVAL_ORIGIN" ] || envline NEXUSD_APPROVAL_URL "$APPROVAL_ORIGIN"
    envline RELAY_URL "http://127.0.0.1:7720"
    envline NEXUS_TRUSTED_PROXIES "127.0.0.1,$edge_ip"
    envline NEXUS_LIVE_MAX_SECONDS 300
    envline MAILER_DSN "$MAIL_DSN"
    envline MAILER_FROM "$MAIL_FROM"
    [ -z "$UPDATE_FEED" ] || envline NEXUS_UPDATE_FEED "$UPDATE_FEED"
    [ -z "$UPDATE_PUBKEY" ] || envline NEXUS_UPDATE_PUBKEY "$CP_DIR/update.pub"
    [ -z "$PUBLIC_IPV4" ] || envline NEXUS_PUBLIC_IPV4 "$PUBLIC_IPV4"
    [ -z "$PUBLIC_IPV6" ] || envline NEXUS_PUBLIC_IPV6 "$PUBLIC_IPV6"
    [ -z "$EDGE_HOSTNAME" ] || envline NEXUS_EDGE_HOSTNAME "$EDGE_HOSTNAME"
  } >"$TMP/panel.env"
  if [ "$DRY_RUN" = 1 ]; then
    note "wuerde $ENV_IN/panel.env schreiben (0640 root:nexus-cp), Schluessel: $(cut -d= -f1 "$TMP/panel.env" | paste -sd' ' -)"
  else
    run incus file push --create-dirs --mode 0640 --uid 0 --gid "$CP_UID" "$TMP/panel.env" "$CELL$ENV_IN/panel.env"
  fi
  if [ -n "$UPDATE_PUBKEY" ]; then
    # der Schluesselordner ist in der Zelle nur lesbar: die Datei liegt auf dem Host
    run install -m 0644 -o "$CP_UID" -g "$CP_UID" "$UPDATE_PUBKEY" "$CP_DIR/update.pub"
  fi
  rm -rf "$TMP"; trap - EXIT
fi
CADDY_ENV="$(mktemp)"
# CSP des Panels (ST-13, HP-04): Standard scharf; PANEL_CSP_HEADER=Content-Security-Policy-Report-Only nur zur Fehlersuche (docs/betrieb/csp-umschalten.md)
case "${PANEL_CSP_HEADER:-Content-Security-Policy}" in Content-Security-Policy | Content-Security-Policy-Report-Only) ;; *) die "PANEL_CSP_HEADER: Content-Security-Policy oder Content-Security-Policy-Report-Only" ;; esac
printf 'PANEL_EDGE_IP=%s\nPANEL_CSP_HEADER=%s\n' "$edge_ip" "${PANEL_CSP_HEADER:-Content-Security-Policy}" >"$CADDY_ENV"
if [ "$DRY_RUN" = 1 ]; then note "wuerde $ENV_IN/caddy.env schreiben: PANEL_EDGE_IP=$edge_ip"; else
  run incus file push --mode 0644 --uid 0 --gid 0 "$CADDY_ENV" "$CELL$ENV_IN/caddy.env"
fi
rm -f "$CADDY_ENV"

# --------------------------------------------------------------------------
# 4. Konfiguration des Release aktivieren (PHP-FPM, Caddy, PostgreSQL, Units)
# --------------------------------------------------------------------------
step "Release aktivieren (deploy/activate.sh in der Zelle)"
crun bash "$REL_IN/deploy/activate.sh" "$REL_IN"

# --------------------------------------------------------------------------
# 5. Datenbank: Rolle nexus-cp und Datenbank (Peer-Anmeldung ueber den Unix-Socket, kein Passwort)
# --------------------------------------------------------------------------
step "PostgreSQL: Rolle und Datenbank"
psql_in() { cexec runuser -u postgres -- psql -v ON_ERROR_STOP=1 -qtA "$@"; }
if [ "$DRY_RUN" = 1 ]; then
  note "wuerde Rolle \"nexus-cp\" (LOGIN) und Datenbank $DB_NAME (Besitzer nexus-cp, UTF8) anlegen, falls sie fehlen"
else
  cexec systemctl is-active --quiet postgresql || cexec systemctl restart postgresql
  n=0
  until psql_in -c 'SELECT 1' >/dev/null 2>&1; do
    n=$((n + 1)); [ "$n" -lt 60 ] || die "PostgreSQL in $CELL antwortet nicht (incus exec $CELL -- journalctl -u postgresql@17-main -n 50)"
    sleep 1
  done
  [ "$(psql_in -c "SELECT 1 FROM pg_roles WHERE rolname = 'nexus-cp'")" = 1 ] || psql_in -c 'CREATE ROLE "nexus-cp" LOGIN'
  [ "$(psql_in -c "SELECT 1 FROM pg_database WHERE datname = '$DB_NAME'")" = 1 ] || psql_in -c "CREATE DATABASE $DB_NAME OWNER \"nexus-cp\" ENCODING 'UTF8' TEMPLATE template0"
fi

# --------------------------------------------------------------------------
# 6. Aktuelles Release schalten, Cache waermen, migrieren, Dienste starten
# --------------------------------------------------------------------------
step "Release schalten und starten"
crun ln -sfn "$REL_IN" "$APP_DIR/current.new"
crun mv -T "$APP_DIR/current.new" "$APP_DIR/current"
crun nexus-console cache:warmup --no-interaction
crun nexus-console doctrine:migrations:migrate --no-interaction --allow-no-migration
# HP-07: Geheimnisse aus der Zeit vor dem Schluesselbund auf dessen aktiven Schluessel umschluesseln (idempotent)
if [ -f "$CP_DIR/$KEYRING_NAME/secrets.keys" ] || [ "$DRY_RUN" = 1 ]; then crun nexus-console nexus:secrets:rewrap --no-interaction; fi
crun systemctl enable --now postgresql php8.4-fpm caddy opennexus-worker.service \
  opennexus-tick-fast.timer opennexus-tick-slow.timer opennexus-backup.timer opennexus-digest.timer opennexus-pgdump.timer
crun systemctl restart php8.4-fpm opennexus-worker.service

# --------------------------------------------------------------------------
# 7. Erster Betreiber (Passwort wird einmal angezeigt, nie in einer Befehlszeile)
# --------------------------------------------------------------------------
step "Erster Betreiber"
OPERATOR_PASSWORD=""
if [ "$DRY_RUN" = 1 ]; then
  note "wuerde ${OPERATOR_EMAIL:-<--operator-email>} als Betreiber anlegen (Passwort zufaellig, einmal angezeigt), falls noch kein Benutzer existiert"
else
  users="$(cexec nexus-console dbal:run-sql --force-fetch "SELECT count(*) FROM users" 2>/dev/null | grep -Eo '[0-9]+' | tail -1 || echo "")"
  if [ "${users:-}" != "" ] && [ "$users" -gt 0 ] 2>/dev/null; then
    note "es gibt schon $users Benutzer: kein neuer Betreiber (Passwort verloren? sudo incus exec $CELL -- nexus-console nexus:user:reset-link <e-mail>)"
  else
    [ -n "$OPERATOR_EMAIL" ] || die "--operator-email fehlt (erster Betreiber)"
    OPERATOR_PASSWORD="$(openssl rand -base64 24 | tr -d '/+=' | cut -c1-24)"
    printf '%s\n' "$OPERATOR_PASSWORD" | cexec nexus-console nexus:user:create "$OPERATOR_EMAIL" "$OPERATOR_NAME" --operator --password-stdin >/dev/null
    note "Betreiber $OPERATOR_EMAIL angelegt"
    # sofort zeigen, nicht erst am Ende: bricht ein spaeterer Schritt ab, waere es sonst verloren (echter VPS, 2026-12-03)
    printf '\n    ** Einmalpasswort fuer %s: %s **\n    (jetzt notieren; es wird am Ende noch einmal gezeigt)\n\n' "$OPERATOR_EMAIL" "$OPERATOR_PASSWORD"
  fi
fi

# --------------------------------------------------------------------------
# 8. Route panel.<domain> in der Edge
# --------------------------------------------------------------------------
step "Route $PANEL_HOST -> $CELL (Edge)"
if [ "$INGRESS" = none ]; then
  note "--ingress none: keine Route"
else
  if [ "$INGRESS" = direct ]; then
    # Direkt (oeffentliche IP): erst das ACME-Konto, dann die Route: route.set bestellt bei vorhandenem Konto selbst das
    # Zertifikat (HTTP-01 auf Port 80; edgetls.go autoCert). Die Edge bedient panel.<domain> nur auf dem eigenen Port
    # (Server nexus-panel-tls) und weist es auf :443 und im Klartext auf :80 ab.
    # Ohne dns01: ein spaeter gesetzter DNS-01-Anbieter (edge.acme.dns01.set) bleibt bei jedem Lauf erhalten.
    [ -n "$ACME_EMAIL" ] || ACME_EMAIL="$OPERATOR_EMAIL"
    if [ -z "$ACME_EMAIL" ]; then
      note "WARNUNG: keine --acme-email/--operator-email: kein ACME-Konto, kein Zertifikat (spaeter edge.acme.set)"
    else
      acme_args="$(jq -cn --arg e "$ACME_EMAIL" --argjson s "$([ "$ACME_STAGING" = 1 ] && echo true || echo false)" '{email: $e, staging: $s, renewBeforeDays: 30}')"
      printf '    + nexusd edge.acme.set %s\n' "$acme_args"
      [ "$DRY_RUN" = 1 ] || nexusd_call edge.acme.set "$acme_args" >/dev/null || die "edge.acme.set fehlgeschlagen"
    fi
  fi
  route_args="$(jq -cn --arg h "$PANEL_HOST" '{host: $h, cell: "p-panel", service: "panel", port: 80}')"
  printf '    + nexusd route.set %s\n' "$route_args"
  [ "$DRY_RUN" = 1 ] || nexusd_call route.set "$route_args" >/dev/null || die "route.set fehlgeschlagen"
  if [ "$INGRESS" = direct ]; then
    # node.ports.set ersetzt die GANZE Liste: vorhandene Weiterleitungen (Mail, DNS, SSH, db) aus ports.json lesen und
    # nur die Edge-Eintraege ersetzen (idempotent). Die Control Plane baut dieselbe Liste aus ihrem Zustand (PortForwards).
    PORTS_JSON=/var/lib/opennexus/nexusd/ports.json
    cur='[]'; [ -r "$PORTS_JSON" ] && cur="$(jq -c '.forwards // []' "$PORTS_JSON")"
    ports_args="$(jq -cn --argjson cur "$cur" --argjson pp "$PANEL_PORT" '{forwards: ([$cur[] | select((.role == "edge") | not)] + [
        {role: "edge", proto: "tcp", hostPort: 80, cellPort: 80}, {role: "edge", proto: "tcp", hostPort: 443, cellPort: 443},
        {role: "edge", proto: "tcp", hostPort: $pp, cellPort: 4200}])}')"   # kein udp 443: HTTP/3 ist am Edge ab Werk aus (E-8)
    printf '    + nexusd node.ports.set %s   # bestehende Weiterleitungen bleiben (aus %s)\n' "$ports_args" "$PORTS_JSON"
    [ "$DRY_RUN" = 1 ] || nexusd_call node.ports.set "$ports_args" >/dev/null || die "node.ports.set fehlgeschlagen"
    # Zustand der Control Plane: sonst baut sie die Liste bei der naechsten Aenderung (Mail, DNS, SSH) ohne die Edge-Eintraege
    ing_json="$(jq -cn --argjson pp "$PANEL_PORT" --arg ip "$PUBLIC_IPV4" '{mode: "direct", configured: true, panelPort: $pp} + (if $ip == "" then {} else {publicIPv4: $ip} end)')"
    printf '    + [%s] system_settings hosting.ingress = %s (nur falls noch nicht gesetzt)\n' "$CELL" "$ing_json"
    [ "$DRY_RUN" = 1 ] || cexec nexus-console dbal:run-sql "INSERT INTO system_settings (name, value) VALUES ('hosting.ingress', '$ing_json') ON CONFLICT (name) DO NOTHING" >/dev/null || die "Ingress-Einstellung konnte nicht gespeichert werden"
  fi
fi

# --------------------------------------------------------------------------
# 9. Gesundheitspruefung
# --------------------------------------------------------------------------
step "Gesundheitspruefung"
if [ "$DRY_RUN" = 1 ]; then
  note "wuerde http://127.0.0.1:8081/api/v1/health in der Zelle und, ueber die Edge, Host: $PANEL_HOST pruefen"
else
  ok=0
  for _ in $(seq 1 30); do
    if [ "$(cexec curl -fsS --max-time 5 http://127.0.0.1:8081/api/v1/health 2>/dev/null || true)" = '{"ok":true}' ]; then ok=1; break; fi
    sleep 2
  done
  [ "$ok" = 1 ] || die "die Control Plane antwortet nicht (incus exec $CELL -- journalctl -u php8.4-fpm -u caddy -u opennexus-worker -n 50)"
  note "Control Plane antwortet in der Zelle"
  cexec nexus-console dbal:run-sql --force-fetch "SELECT 1" >/dev/null || die "die Datenbank antwortet nicht"
  note "Datenbank antwortet"
  if [ "$INGRESS" = direct ]; then
    note "Direktbetrieb: das Panel ist nur per HTTPS auf Port $PANEL_PORT erreichbar (die Edge weist es auf 80/443 ab): Pruefung von aussen nach dem DNS-Eintrag"
  elif [ "$INGRESS" != none ]; then
    if [ "$(curl -fsS --max-time 5 -H "Host: $PANEL_HOST" "http://$edge_ip/api/v1/health" 2>/dev/null || true)" = '{"ok":true}' ]; then
      note "ueber die Edge ($edge_ip) erreichbar"
    else
      note "WARNUNG: ueber die Edge nicht erreichbar (Route, Edge-Zelle und Firewall pruefen)"
    fi
  fi
  # erst jetzt gilt die Erstinstallation als fertig: install.sh macht danach nur noch Updates. Bricht ein Lauf vorher ab,
  # wiederholt der naechste die ganze Erstinstallation (Betreiber, ACME, Weiterleitungen sind dafuer idempotent).
  cexec touch "$STATE_IN/installed"
fi

# --------------------------------------------------------------------------
# 10. Wie es weitergeht
# --------------------------------------------------------------------------
case "$INGRESS" in
  auto) if [ -s /etc/cloudflared/token ]; then INGRESS=tunnel; else INGRESS=direct; fi ;;
esac
cat <<EOF

==========================================================================
Control Plane $REL_VERSION laeuft in $CELL.   $PANEL_ORIGIN
==========================================================================
EOF
if [ -n "$OPERATOR_PASSWORD" ]; then
  cat <<EOF
Erster Betreiber (dieses Passwort wird NUR JETZT angezeigt, aendere es nach der Anmeldung):
  E-Mail    $OPERATOR_EMAIL
  Passwort  $OPERATOR_PASSWORD

EOF
fi
cat <<EOF
Naechste Schritte
  1. Erreichbarkeit von $PANEL_ORIGIN
EOF
case "$INGRESS" in
  tunnel) cat <<EOF
     Cloudflare Tunnel: im Cloudflare-Dashboard (Zero Trust > Tunnels > Public Hostnames) $PANEL_HOST auf den HTTP-Dienst
     http://localhost:<Port des Tunnels> legen (den Port hat ingress.tunnel.set am Host geoeffnet); die Zelle p-edge routet
     nach dem Host-Header. Ohne Tunnel-Token: Panel > Einstellungen > Ingress.
EOF
  ;;
  direct) cat <<EOF
     Direkt: nichts weiter zu tun, sobald der DNS-A-Eintrag $PANEL_HOST -> oeffentliche IP dieses Servers steht. Die Edge holt
     das Let's Encrypt-Zertifikat selbst (HTTP-01 auf Port 80, ACME-Konto: ${ACME_EMAIL:-keines}$([ "$ACME_STAGING" = 1 ] && echo ", STAGING-CA: Zertifikat nicht vertraut")).
     Zustand: nexusd-Op edge.cert.status {host:"$PANEL_HOST"}. Beim Anbieter (z. B. Hetzner-Firewall) muessen TCP 80, 443
     und $PANEL_PORT offen sein. Das Panel laeuft NUR auf $PANEL_ORIGIN (nicht auf 443).
EOF
  ;;
esac
cat <<EOF
  2. Melde dich an, aendere das Passwort und registriere einen Passkey (Konto > Sicherheit).
  3. Freigabeseite (zweite Signatur, ADR-0017): ${APPROVAL_ORIGIN:-<nicht eingerichtet: host-setup.sh --approval-listen/--approval-origin>}
     Dieser Hostname MUSS ein anderer sein als $PANEL_HOST. Den Genehmiger-Passkey im Panel als Administrator registrieren
     (Sicherheit > Anmeldung > "Freigabe-Passkey einrichten"; die Seite funktioniert nur vom Panel aus) und mit dem dort
     ausgegebenen Befehl eintragen (sudo nexusd approver add ...).
  4. Update-Feed: ${UPDATE_FEED:-nicht gesetzt (--update-feed und --update-pubkey bei einem erneuten Lauf angeben)}
  5. Sicherungen: Sicherungsziel und eine Richtlinie mit Umfang "System" anlegen: sie sichert die taeglichen Dumps der
     Panel-Datenbank ($STATE_IN/dumps in $CELL) mit. Erst ein bestandener Restore-Test zaehlt.
  6. Updates: bash scripts/update-panel.sh --release <neues release.tar.gz> --pubkey <store-pubkey.pem>
  7. Befehle in der Zelle:  incus exec $CELL -- nexus-console <befehl>      Logs:  incus exec $CELL -- journalctl -u opennexus-worker -f
EOF
