#!/usr/bin/env bash
# OpenNexus OS - Entwicklungs-Host einrichten (Debian 13).
#
#   sudo bash scripts/host-setup.sh --dry-run --trust-key <pfad>     # erst ansehen
#   sudo bash scripts/host-setup.sh --trust-key <pfad> [Optionen]    # dann ausfuehren
#
# Installiert NUR: incus, nftables (+ btrfs-progs fuer den Loop-Pool, ggf. ZFS),
# cloudflared (Cloudflares apt-Repo, Drittquelle), und den Dienst nexusd.
# PHP, Node.js, Caddy, PowerDNS, Postfix kommen NICHT auf den Host: sie laufen
# in Zellen (nexusd installiert sie dort bei Bedarf).
#
# Idempotent: jeder Schritt prueft den Ist-Zustand; ein zweiter Lauf aendert
# nichts, was schon stimmt. Rueckbau: scripts/host-uninstall.sh.
# Doku: docs/betrieb/entwicklungs-host.md

set -euo pipefail

# --------------------------------------------------------------------------
# Standardwerte (alle per Option aenderbar)
# --------------------------------------------------------------------------
DRY_RUN=0
TRUST_KEY=""              # Pflicht: oeffentlicher Schluessel der Control Plane (PEM, Ed25519)
POOL_SIZE_GB=20           # Groesse des btrfs-Loop-Pools
POOL_NAME="default"       # Name des Incus-Speicherpools
POOL_DRIVER="auto"        # auto | zfs | btrfs
BRIDGE="nexusbr0"         # Bruecke der Zellen
BRIDGE_ADDR="10.77.0.1/24"  # Gateway der Bruecke; Zellen: .10 aufwaerts, Plattformzellen .2-.9
ALLOW_TCP=()              # zusaetzlich offene Eingangs-Ports (Standard: 22, damit du dich nicht aussperrst)
SSH_GATEWAY_PORT=2222     # vorbereiteter Port fuer das SSH-Gateway (0 = nicht oeffnen)
NEXUSD_PORT=7710          # TCP-Port (nur 127.0.0.1) des echten nexusd; 7701/7702 belegt der simulierte Dev-Stack
DEV_REDEPLOY=0
REPO_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

# Cloudflares Paketschluessel. Fingerabdruck am 2026-11-23 aus
# https://pkg.cloudflare.com/cloudflare-main.gpg gelesen ("CloudFlare Software
# Packaging 2025"). Vor dem ersten Lauf bitte gegen die Cloudflare-Dokumentation
# (developers.cloudflare.com -> cloudflared -> Downloads -> Linux/apt) pruefen.
CLOUDFLARE_KEY_FPR="CC94B39C77AE7342A68B89628A682D308D4E5E73"

LIBEXEC_DIR=/usr/local/libexec/opennexus
STATE_DIR=/var/lib/opennexus
CONF_DIR=/etc/opennexus
CF_DIR=/etc/cloudflared

usage() {
  sed -n '2,15p' "$0" | sed 's/^# \{0,1\}//'
  cat <<'EOF'

Optionen:
  --dry-run               nur anzeigen, nichts veraendern
  --trust-key <pfad>      oeffentlicher Control-Plane-Schluessel (PEM). Pflicht.
  --pool-size <GB>        Groesse des btrfs-Loop-Pools (Standard 20)
  --pool-driver <d>       auto | zfs | btrfs (Standard auto: ZFS nur, wenn es sich laden laesst)
  --bridge-addr <cidr>    Adresse der Zellenbruecke (Standard 10.77.0.1/24, nur IPv4, /16-/28)
  --allow-tcp <port>      weiteren TCP-Port eingehend oeffnen (wiederholbar; 22 ist immer offen)
  --ssh-gateway-port <p>  Port des SSH-Gateways (Standard 2222; 0 = nicht oeffnen)
  --nexusd-port <p>       lokaler TCP-Port des echten nexusd (Standard 7710; nur 127.0.0.1)
  --dev-redeploy          Dev-Komfort: Neuaufspielen von nexusd ohne Passwort (siehe Doku: gibt
                          dem aufrufenden Benutzer faktisch root; NIE in Produktion)
  -h, --help
EOF
}

while [ $# -gt 0 ]; do
  case "$1" in
    --dry-run) DRY_RUN=1 ;;
    --trust-key) TRUST_KEY="${2:?--trust-key braucht einen Pfad}"; shift ;;
    --pool-size) POOL_SIZE_GB="${2:?}"; shift ;;
    --pool-driver) POOL_DRIVER="${2:?}"; shift ;;
    --bridge-addr) BRIDGE_ADDR="${2:?}"; shift ;;
    --allow-tcp) ALLOW_TCP+=("${2:?}"); shift ;;
    --ssh-gateway-port) SSH_GATEWAY_PORT="${2:?}"; shift ;;
    --nexusd-port) NEXUSD_PORT="${2:?}"; shift ;;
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

# --------------------------------------------------------------------------
# 0. Voraussetzungen
# --------------------------------------------------------------------------
step "Voraussetzungen pruefen"
[ "$(id -u)" = 0 ] || die "als root ausfuehren: sudo bash $0 ..."
[ -r /etc/os-release ] || die "/etc/os-release fehlt"
# shellcheck disable=SC1091
. /etc/os-release
[ "${ID:-}" = debian ] && [ "${VERSION_ID:-}" = 13 ] || die "nur Debian 13 wird unterstuetzt (gefunden: ${PRETTY_NAME:-unbekannt})"
[ -d /run/systemd/system ] || die "systemd laeuft nicht"
[ -n "$TRUST_KEY" ] || die "--trust-key <pfad> fehlt (oeffentlicher Schluessel der Control Plane)"
[ -r "$TRUST_KEY" ] || die "Schluesseldatei nicht lesbar: $TRUST_KEY"
grep -q 'BEGIN PUBLIC KEY' "$TRUST_KEY" || die "$TRUST_KEY ist kein oeffentlicher PEM-Schluessel (BEGIN PUBLIC KEY)"
grep -q 'PRIVATE KEY' "$TRUST_KEY" && die "$TRUST_KEY enthaelt einen PRIVATEN Schluessel - nur den oeffentlichen angeben"
case "$POOL_SIZE_GB" in ''|*[!0-9]*) die "--pool-size muss eine Zahl sein" ;; esac
[ "$POOL_SIZE_GB" -ge 5 ] || die "--pool-size: mindestens 5 GB"
case "$POOL_DRIVER" in auto|zfs|btrfs) ;; *) die "--pool-driver: auto | zfs | btrfs" ;; esac
case "$SSH_GATEWAY_PORT" in ''|*[!0-9]*) die "--ssh-gateway-port muss eine Zahl sein" ;; esac
case "$NEXUSD_PORT" in ''|*[!0-9]*) die "--nexusd-port muss eine Zahl sein" ;; esac
for p in "${ALLOW_TCP[@]:-}"; do
  [ -z "$p" ] || { case "$p" in *[!0-9]*) die "--allow-tcp: Zahl erwartet: $p" ;; esac; }
done
[[ "$BRIDGE_ADDR" =~ ^10\.[0-9]+\.[0-9]+\.1/(1[6-9]|2[0-8])$ ]] || die "--bridge-addr: 10.x.y.1/16..28 erwartet (Standard 10.77.0.1/24)"
BRIDGE_NET="${BRIDGE_ADDR%.1/*}.0/${BRIDGE_ADDR#*/}"
NEXUSD_BIN="$REPO_DIR/components/nexusd/bin/nexusd"
SUDO_USER_NAME="${SUDO_USER:-}"
note "Debian ${VERSION_ID}, Repo $REPO_DIR, Bruecke $BRIDGE $BRIDGE_ADDR"
[ "$DRY_RUN" = 1 ] && note "TROCKENLAUF: es wird nichts veraendert."
[ -n "$SUDO_USER_NAME" ] && [ "$SUDO_USER_NAME" != root ] || note "Hinweis: SUDO_USER fehlt - kein Benutzer wird zur Gruppe opennexus hinzugefuegt."
if [ ! -x "$NEXUSD_BIN" ]; then
  note "Hinweis: $NEXUSD_BIN fehlt. Vorher bauen: (cd components/nexusd && make build)"
  [ "$DRY_RUN" = 1 ] || die "nexusd-Binary fehlt"
fi

export DEBIAN_FRONTEND=noninteractive

# --------------------------------------------------------------------------
# 1. Pakete aus Debian: incus, nftables, btrfs-progs
# --------------------------------------------------------------------------
step "Debian-Pakete: incus, nftables, btrfs-progs, curl, gnupg, ca-certificates"
run apt-get update -q
run apt-get install -y -q --no-install-recommends incus nftables btrfs-progs curl gnupg ca-certificates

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
  note "Incus-Pool '$POOL_NAME' existiert schon - bleibt unveraendert"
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
# 4. Netzwerk: eigene Bruecke fuer Zellen (nur IPv4, NAT, DHCP/DNS durch Incus)
# --------------------------------------------------------------------------
step "Zellenbruecke $BRIDGE ($BRIDGE_ADDR)"
if have incus && incus network show "$BRIDGE" >/dev/null 2>&1; then
  note "Bruecke existiert"
else
  run incus network create "$BRIDGE" ipv4.address="$BRIDGE_ADDR" ipv4.nat=true ipv4.dhcp=true ipv6.address=none
fi
# Das Standardprofil bekommt KEIN Netz und KEINEN Datentraeger: nexusd gibt jeder Zelle
# ihre Geraete ausdruecklich mit (feste Adresse, Port-Isolation, Groessenlimit).

# --------------------------------------------------------------------------
# 5. Firewall des Hosts (nftables): eingehend alles zu ausser Erlaubtem
# --------------------------------------------------------------------------
step "Firewall: Tabelle inet opennexus_host (eingehend gesperrt)"
# SSH (22) bleibt offen, sonst sperrst du dich auf einer entfernten VM aus. Web (80/443) braucht
# NICHT eingehend offen zu sein: die Domains laufen ueber den ausgehenden Cloudflare Tunnel.
PORTS="22"
for p in "${ALLOW_TCP[@]:-}"; do [ -z "$p" ] || PORTS="$PORTS, $p"; done
# WICHTIG bei VirtualBox-NAT-Portweiterleitung (z. B. Windows -> VM:5173 fuer die Dev-UI): der weitergeleitete
# Port muss hier offen sein, sonst ist die UI vom Host aus nicht mehr erreichbar -> --allow-tcp 5173
case " $PORTS, " in *" 5173,"*) ;; *) note "Hinweis: Port 5173 (Dev-UI) ist NICHT offen. Fuer Zugriff vom Windows-Host: --allow-tcp 5173" ;; esac
[ "$SSH_GATEWAY_PORT" = 0 ] || PORTS="$PORTS, $SSH_GATEWAY_PORT"
write_file "$CONF_DIR/host.nft" 0644 root:root <<EOF
# Von scripts/host-setup.sh erzeugt. Nur die eigene Tabelle; Incus und nexusd haben eigene.
# Die Zellen-Regeln (Ausgang, Port 25, Isolation) pflegt nexusd in der Tabelle "opennexus".
add table inet opennexus_host
delete table inet opennexus_host
table inet opennexus_host {
	chain input {
		type filter hook input priority -10; policy drop;
		ct state established,related accept
		ct state invalid drop
		iif "lo" accept
		meta l4proto { icmp, ipv6-icmp } accept
		udp sport 67 udp dport 68 accept              # DHCP-Client des Hosts
		tcp dport { $PORTS } accept                   # SSH und konfigurierte Ports
		# Die Zellen duerfen vom Host nur DHCP und DNS (Incus-dnsmasq auf der Bruecke):
		iifname "$BRIDGE" udp dport { 53, 67 } accept
		iifname "$BRIDGE" tcp dport 53 accept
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
# 6. cloudflared aus Cloudflares signiertem apt-Repository (DRITTQUELLE)
# --------------------------------------------------------------------------
step "cloudflared (Drittquelle pkg.cloudflare.com, Schluessel gepinnt)"
KEYRING=/usr/share/keyrings/cloudflare-main.gpg
if [ ! -f "$KEYRING" ]; then
  if [ "$DRY_RUN" = 1 ]; then
    note "wuerde https://pkg.cloudflare.com/cloudflare-main.gpg laden, Fingerabdruck gegen $CLOUDFLARE_KEY_FPR pruefen und nach $KEYRING legen"
  else
    TMPK="$(mktemp)"
    curl -fsSL --proto '=https' --tlsv1.2 -o "$TMPK" https://pkg.cloudflare.com/cloudflare-main.gpg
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
  note "Schluessel vorhanden: $KEYRING"
fi
write_file /etc/apt/sources.list.d/cloudflared.list 0644 root:root <<EOF
# Von scripts/host-setup.sh erzeugt - Drittquelle (Cloudflare), nur das Paket cloudflared.
deb [signed-by=$KEYRING] https://pkg.cloudflare.com/cloudflared any main
EOF
run apt-get update -q
run apt-get install -y -q cloudflared
if getent passwd cloudflared >/dev/null; then note "Benutzer cloudflared existiert"; else run useradd --system --home-dir /nonexistent --shell /usr/sbin/nologin cloudflared; fi
# /etc/cloudflared: Gruppe cloudflared. nexusd (root) legt dort die Datei token ab (0600, Besitzer cloudflared);
# das Token kommt aus der Control Plane, nie ueber Chat oder Kommandozeile.
run install -d -m 2750 -o root -g cloudflared "$CF_DIR"
write_file /etc/systemd/system/cloudflared.service 0644 root:root <<'EOF'
[Unit]
Description=Cloudflare Tunnel (Token schreibt nexusd: ingress.tunnel.set)
After=network-online.target
Wants=network-online.target
ConditionPathExists=/etc/cloudflared/token

[Service]
User=cloudflared
Group=cloudflared
# ferngesteuerter Tunnel: Hostnamen/Ursprung stehen im Cloudflare-Konto (Ursprung http://127.0.0.1:<port>)
ExecStart=/usr/bin/cloudflared --no-autoupdate --metrics 127.0.0.1:20241 tunnel run --token-file /etc/cloudflared/token
Restart=on-failure
RestartSec=5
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
if [ "$DRY_RUN" = 1 ]; then
  note "wuerde $TRUST_KEY nach $CONF_DIR/trusted-keys.pem kopieren (0644)"
else
  install -m 0644 -o root -g root "$TRUST_KEY" "$CONF_DIR/trusted-keys.pem"
fi
[ -f "$CONF_DIR/approvers.json" ] || { [ "$DRY_RUN" = 1 ] || { echo '[]' >"$CONF_DIR/approvers.json"; chmod 0644 "$CONF_DIR/approvers.json"; }; }
write_file /etc/systemd/system/nexusd.service 0644 root:root <<EOF
[Unit]
Description=OpenNexus nexusd (privilegierter Host-Agent)
Documentation=file://$REPO_DIR/docs/betrieb/entwicklungs-host.md
After=network.target incus.socket opennexus-host-firewall.service
Wants=incus.socket
# Vor Incus, damit die gespeicherten Zellen-Firewallregeln stehen, bevor Zellen autostarten:
Before=incus.service

[Service]
Type=simple
ExecStart=$LIBEXEC_DIR/nexusd --backend incus \\
  --listen unix:/run/nexusd/nexusd.sock,127.0.0.1:$NEXUSD_PORT --socket-group opennexus \\
  --state-dir $STATE_DIR/nexusd --trusted-keys $CONF_DIR/trusted-keys.pem --approvers $CONF_DIR/approvers.json \\
  --pool $POOL_NAME --network $BRIDGE --subnet $BRIDGE_NET --cloudflared-dir $CF_DIR
RuntimeDirectory=nexusd
RuntimeDirectoryMode=0755
Restart=on-failure
RestartSec=3
# Haertung (nexusd bleibt root: er spricht mit Incus, nft, systemctl):
NoNewPrivileges=true
ProtectHome=true
ProtectSystem=strict
ReadWritePaths=$STATE_DIR /run/nexusd $CF_DIR
PrivateTmp=true
ProtectKernelModules=true
ProtectControlGroups=true
RestrictAddressFamilies=AF_UNIX AF_INET AF_INET6 AF_NETLINK
LockPersonality=true

[Install]
WantedBy=multi-user.target
EOF
run systemctl daemon-reload
run systemctl enable nexusd.service
run systemctl restart nexusd.service

# --------------------------------------------------------------------------
# 8. (optional) Dev-Neuaufspielen ohne Passwort
# --------------------------------------------------------------------------
if [ "$DEV_REDEPLOY" = 1 ]; then
  step "Dev-Komfort: opennexus-dev-redeploy (--dev-redeploy)"
  note "ACHTUNG: wer diesen Befehl ohne Passwort ausfuehren darf, kann beliebigen Code als root"
  note "starten (er kopiert ein Binary aus dem Repo und startet es als root). Nur fuer diese Test-VM."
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
# Fertig
# --------------------------------------------------------------------------
step "Fertig"
cat <<EOF
    Pool:        $CHOSEN ($POOL_NAME)
    Bruecke:     $BRIDGE ($BRIDGE_ADDR)
    nexusd:      Unix-Socket /run/nexusd/nexusd.sock (Gruppe opennexus), TCP 127.0.0.1:$NEXUSD_PORT
    Pruefen:     curl -s http://127.0.0.1:$NEXUSD_PORT/v1/health
    Control Plane: NEXUSD_URL=http://127.0.0.1:$NEXUSD_PORT (der simulierte Dev-Stack bleibt auf 7701)
    Weiter:      docs/betrieb/entwicklungs-host.md (Control Plane verbinden, erste Website, Tunnel)
EOF
[ "$DRY_RUN" = 1 ] && echo "    (Trockenlauf: nichts wurde veraendert.)"
exit 0
