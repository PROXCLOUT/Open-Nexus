#!/usr/bin/env bash
# OpenNexus OS - Hetzner Cloud Firewall mit dem hcloud-CLI anlegen.
# Runbook: docs/betrieb/hetzner.md (Abschnitt Firewall)
#
# Beispiele:
#   ADMIN_IPS=203.0.113.7/32,2001:db8::/48 bash scripts/hetzner/hcloud-firewall.sh --mode tunnel --dry-run
#   ADMIN_IPS=203.0.113.7/32 bash scripts/hetzner/hcloud-firewall.sh --mode direct --mail --public-dns --ssh-gateway --server nexus-1
#
# Voraussetzung: hcloud-CLI mit aktivem Kontext (hcloud context create ...). Das Token gehoert dem CLI, nicht diesem Skript.
# Die Regeln gelten NUR eingehend. Ausgehend bleibt alles offen (Hetzner: ohne Ausgangsregel ist Ausgang frei).
# Die Host-Firewall (nftables, host-setup.sh) bleibt die zweite, unabhaengige Schicht.
# Flags/Syntax von hcloud vor dem ersten Lauf mit `hcloud firewall add-rule --help` abgleichen.
set -euo pipefail

MODE=""            # tunnel | direct
NAME="opennexus"
SERVER=""          # optional: Servername, an den die Firewall gehaengt wird
MAIL=0
PUBLIC_DNS=0
SSH_GATEWAY=0
GATEWAY_PORT=2222
APPROVAL_PORT=""
DRY_RUN=0
ADMIN_IPS="${ADMIN_IPS:-}"   # Pflicht: kommagetrennte CIDRs, die per SSH (22) dürfen

die() { echo "hcloud-firewall: $*" >&2; exit 1; }
usage() { sed -n '2,11p' "$0" | sed 's/^# \{0,1\}//'; cat <<'EOF'

Optionen:
  --mode tunnel|direct   tunnel: nur 22 von ADMIN_IPS (Web laeuft ueber den Cloudflare Tunnel, ausgehend)
                         direct: zusaetzlich 80/443 (tcp) und 443 (udp, HTTP/3) fuer alle
  --mail                 25, 465, 587, 993 (tcp) fuer alle (Mail-Zelle p-mail; auch im Tunnel-Betrieb noetig)
  --public-dns           53 (tcp und udp) fuer alle (p-dns als Nameserver; host-setup.sh --public-dns)
  --ssh-gateway          Port 2222 (tcp) fuer alle (SSH-Gateway p-ssh; --gateway-port aendert die Nummer)
  --approval-port <p>    Freigabeseite von nexusd (host-setup.sh --approval-listen ...:<p>): nur fuer ADMIN_IPS, nie fuer alle
  --gateway-port <p>     Standard 2222 (muss zu host-setup.sh --ssh-gateway-port passen)
  --name <n>             Name der Firewall (Standard opennexus)
  --server <name>        Firewall sofort an diesen Server haengen
  --dry-run              Befehle nur anzeigen
EOF
}

while [ $# -gt 0 ]; do
  case "$1" in
    --mode) MODE="${2:?--mode tunnel|direct}"; shift ;;
    --mail) MAIL=1 ;;
    --public-dns) PUBLIC_DNS=1 ;;
    --ssh-gateway) SSH_GATEWAY=1 ;;
    --approval-port) APPROVAL_PORT="${2:?}"; shift ;;
    --gateway-port) GATEWAY_PORT="${2:?}"; shift ;;
    --name) NAME="${2:?}"; shift ;;
    --server) SERVER="${2:?}"; shift ;;
    --dry-run) DRY_RUN=1 ;;
    -h|--help) usage; exit 0 ;;
    *) die "unbekannte Option $1" ;;
  esac
  shift
done

case "$MODE" in tunnel|direct) ;; *) die "--mode tunnel|direct ist Pflicht" ;; esac
[ -n "$ADMIN_IPS" ] || die "ADMIN_IPS fehlt (z. B. ADMIN_IPS=203.0.113.7/32). Ohne Admin-Adresse sperrst du dich aus."
[[ "$ADMIN_IPS" =~ ^[0-9A-Fa-f:./,]+$ ]] || die "ADMIN_IPS: nur CIDRs, durch Komma getrennt"
case "$ADMIN_IPS" in *0.0.0.0/0*|*::/0*) die "ADMIN_IPS darf nicht die ganze Welt sein" ;; esac
case "${APPROVAL_PORT:-0}" in *[!0-9]*) die "--approval-port muss eine Zahl sein" ;; esac
case "$GATEWAY_PORT" in ''|*[!0-9]*) die "--gateway-port muss eine Zahl sein" ;; esac

run() {
  if [ "$DRY_RUN" = 1 ]; then printf '+'; printf ' %q' "$@"; printf '\n'; else "$@"; fi
}
[ "$DRY_RUN" = 1 ] || command -v hcloud >/dev/null || die "hcloud-CLI nicht gefunden (siehe Runbook)"

ANY=(--source-ips 0.0.0.0/0 --source-ips ::/0)
IFS=',' read -r -a ADMIN <<<"$ADMIN_IPS"
ADMIN_ARGS=()
for ip in "${ADMIN[@]}"; do ADMIN_ARGS+=(--source-ips "$ip"); done

run hcloud firewall create --name "$NAME" --label project=opennexus

# SSH nur von den Admin-Adressen
run hcloud firewall add-rule "$NAME" --direction in --protocol tcp --port 22 "${ADMIN_ARGS[@]}" --description "ssh admin"
# Ping zur Diagnose (nur Admin)
run hcloud firewall add-rule "$NAME" --direction in --protocol icmp "${ADMIN_ARGS[@]}" --description "icmp admin"

if [ -n "$APPROVAL_PORT" ]; then
  run hcloud firewall add-rule "$NAME" --direction in --protocol tcp --port "$APPROVAL_PORT" "${ADMIN_ARGS[@]}" --description "freigabeseite (nur Admin)"
fi

if [ "$MODE" = direct ]; then
  run hcloud firewall add-rule "$NAME" --direction in --protocol tcp --port 80 "${ANY[@]}" --description "http (ACME HTTP-01, Weiterleitung auf https)"
  run hcloud firewall add-rule "$NAME" --direction in --protocol tcp --port 443 "${ANY[@]}" --description "https"
  run hcloud firewall add-rule "$NAME" --direction in --protocol udp --port 443 "${ANY[@]}" --description "http3"
fi
if [ "$MAIL" = 1 ]; then
  for p in 25 465 587 993; do
    run hcloud firewall add-rule "$NAME" --direction in --protocol tcp --port "$p" "${ANY[@]}" --description "mail $p"
  done
fi
if [ "$PUBLIC_DNS" = 1 ]; then
  run hcloud firewall add-rule "$NAME" --direction in --protocol tcp --port 53 "${ANY[@]}" --description "dns tcp"
  run hcloud firewall add-rule "$NAME" --direction in --protocol udp --port 53 "${ANY[@]}" --description "dns udp"
fi
if [ "$SSH_GATEWAY" = 1 ]; then
  run hcloud firewall add-rule "$NAME" --direction in --protocol tcp --port "$GATEWAY_PORT" "${ANY[@]}" --description "ssh gateway (p-ssh)"
fi

if [ -n "$SERVER" ]; then
  run hcloud firewall apply-to-resource "$NAME" --type server --server "$SERVER"
else
  echo "Hinweis: Firewall ist angelegt, aber an keinen Server gehaengt (--server <name> oder: hcloud firewall apply-to-resource $NAME --type server --server <name>)." >&2
fi
