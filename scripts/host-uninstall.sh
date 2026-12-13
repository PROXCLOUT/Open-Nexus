#!/usr/bin/env bash
# OpenNexus OS - Entwicklungs-Host zurueckbauen (Gegenstueck zu host-setup.sh).
#
#   sudo bash scripts/host-uninstall.sh --dry-run
#   sudo bash scripts/host-uninstall.sh [--purge-data --yes] [--remove-packages]
#
# Standard: Dienste, Konfiguration, Firewall-Tabellen, sudoers-Eintrag, Hilfsprogramm und
# die Gruppe opennexus werden entfernt. Zellen, Speicherpool (samt Image-Volume), Bruecke und Pakete BLEIBEN,
# solange du es nicht ausdruecklich verlangst. Die Zellen werden aber GESTOPPT (und ihr
# Autostart abgeschaltet), bevor die Firewall faellt: keine Zelle laeuft ohne Regeln weiter.
#   --purge-data       loescht ALLE Zellen (inkl. p-*), die Bruecke, den Incus-Pool und
#                      /var/lib/opennexus (auch pool.img). Nicht rueckgaengig. Braucht --yes.
#   --remove-packages  entfernt incus, cloudflared und die Paketquellen (Zabbly, Cloudflare) samt Schluessel
#                      (nftables, btrfs-progs, curl, gnupg bleiben - sie sind allgemein nuetzlich).
set -euo pipefail

DRY_RUN=0
PURGE=0
YES=0
RMPKG=0
POOL_NAME="default"
BRIDGE="nexusbr0"

for a in "$@"; do
  case "$a" in
    --dry-run) DRY_RUN=1 ;;
    --purge-data) PURGE=1 ;;
    --yes) YES=1 ;;
    --remove-packages) RMPKG=1 ;;
    --pool-name=*) POOL_NAME="${a#*=}" ;;
    --bridge=*) BRIDGE="${a#*=}" ;;
    -h|--help) sed -n '2,14p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
    *) echo "Unbekannte Option: $a" >&2; exit 2 ;;
  esac
done

step() { printf '\n==> %s\n' "$*"; }
note() { printf '    %s\n' "$*"; }
die()  { printf 'FEHLER: %s\n' "$*" >&2; exit 1; }
run()  { printf '    + %s\n' "$*"; [ "$DRY_RUN" = 1 ] || "$@"; }
# try: wie run, aber ein Fehlschlag (z. B. "gibt es nicht mehr") bricht nicht ab
try()  { printf '    + %s\n' "$*"; [ "$DRY_RUN" = 1 ] || "$@" || note "(ignoriert: Rueckgabewert $?)"; }
have() { command -v "$1" >/dev/null 2>&1; }

[ "$(id -u)" = 0 ] || die "als root ausfuehren: sudo bash $0 ..."
[ "$PURGE" = 0 ] || [ "$YES" = 1 ] || [ "$DRY_RUN" = 1 ] || die "--purge-data loescht alle Zellen und Daten unwiderruflich: zusaetzlich --yes angeben"
[ "$DRY_RUN" = 1 ] && note "TROCKENLAUF: es wird nichts veraendert."

# B-01/T-01b: Die Zellen duerfen nie ohne Regeln weiterlaufen. Ohne --purge-data BLEIBEN sie, also werden sie
# VOR dem Entfernen der Firewall-Tabellen gestoppt und bekommen boot.autostart=false (kein Neustart-Wiederkehren).
step "Zellen stoppen, bevor die Firewall faellt (Zellen ohne Regeln laufen nie weiter)"
if have incus; then
  for n in $(incus list --format csv -c n 2>/dev/null | grep -E '^(c|p|b)-' || true); do
    try incus config set "$n" boot.autostart=false
    try incus stop --force "$n"
  done
else
  note "incus nicht installiert: keine Zellen"
fi

step "Dienste anhalten und entfernen"
for u in nexus-relay nexusd cloudflared opennexus-cell-firewall opennexus-host-firewall; do
  if systemctl list-unit-files "$u.service" 2>/dev/null | grep -q "$u.service"; then
    try systemctl disable --now "$u.service"
  fi
  run rm -f "/etc/systemd/system/$u.service"
done
run rm -f /etc/systemd/system/incus.service.d/10-opennexus-cell-firewall.conf /etc/systemd/system/incus-startup.service.d/10-opennexus-cell-firewall.conf
run rm -f /etc/systemd/system/incus.service.requires/opennexus-cell-firewall.service
run rm -f /etc/apt/preferences.d/cloudflare
run rm -f /etc/apt/preferences.d/zabbly-incus
run systemctl daemon-reload

step "Betriebsbefehl, Betriebs-Einstellungen und Altlasten (System-Terminal) entfernen"
try systemctl disable --now opennexus-hostshell.socket
run rm -f /etc/systemd/system/opennexus-hostshell.socket /etc/systemd/system/opennexus-hostshell@.service
run rm -rf /etc/systemd/system/nexusd.service.d
run rm -f /etc/systemd/system/incus.service.d/10-opennexus.conf
run rm -f /usr/local/sbin/opennexus /usr/local/sbin/opennexus-status /etc/bash_completion.d/opennexus
run rm -f /etc/sysctl.d/90-opennexus.conf /etc/systemd/journald.conf.d/10-opennexus.conf /etc/tmpfiles.d/opennexus.conf
note "Swapdatei /swapfile (falls von --swap-gb angelegt) bleibt: swapoff /swapfile; rm /swapfile; Zeile in /etc/fstab loeschen."
run systemctl daemon-reload

step "Firewall-Tabellen entfernen"
if have nft; then
  try nft delete table inet opennexus_ports
  try nft delete table inet opennexus_host
  try nft delete table inet opennexus
fi

# sshd-Drop-in (HP-06): entfernen = die alten Vorgaben gelten wieder (auch Passwort-Anmeldung, falls sie vorher an war)
SSH_DROPIN=/etc/ssh/sshd_config.d/00-opennexus-hardening.conf
SSH_PW_DROPIN=/etc/ssh/sshd_config.d/01-opennexus-password.conf
SSH_KEX_DROPIN=/etc/ssh/sshd_config.d/00-opennexus-classic-kex.conf   # Opt-in `opennexus ssh kex classic-on`
step "sshd-Drop-ins entfernen ($SSH_DROPIN, $SSH_PW_DROPIN, $SSH_KEX_DROPIN)"
if [ -e "$SSH_DROPIN" ] || [ -e "$SSH_PW_DROPIN" ] || [ -e "$SSH_KEX_DROPIN" ]; then
  run rm -f "$SSH_DROPIN" "$SSH_PW_DROPIN" "$SSH_KEX_DROPIN"
  if [ "$DRY_RUN" = 1 ]; then
    note "(Trockenlauf: wuerde danach 'sshd -t' pruefen und ssh neu laden)"
  elif /usr/sbin/sshd -t; then
    systemctl reload ssh.service 2>/dev/null || systemctl reload sshd.service 2>/dev/null || note "WARNUNG: sshd konnte nicht neu geladen werden: die alten Vorgaben gelten erst nach dem naechsten Laden."
  else
    note "WARNUNG: sshd -t meldet einen Fehler in der verbleibenden Konfiguration: ssh NICHT neu geladen, bitte /etc/ssh pruefen."
  fi
else
  note "kein Drop-in vorhanden"
fi

step "Dev-Komfort entfernen (falls installiert)"
run rm -f /etc/sudoers.d/opennexus-dev-redeploy /usr/local/sbin/opennexus-dev-redeploy

step "nexusd und Konfiguration entfernen"
run rm -rf /usr/local/libexec/opennexus /etc/opennexus /etc/nexus-relay /etc/nexusd
run rm -f /etc/modules-load.d/opennexus.conf
# Modulsperre (BC-30): update-initramfs hat modprobe.d in die Initramfs kopiert, also nach dem Entfernen neu bauen
if [ -e /etc/modprobe.d/opennexus-blocklist.conf ]; then
  run rm -f /etc/modprobe.d/opennexus-blocklist.conf
  if have update-initramfs; then run update-initramfs -u; fi
fi
note "Zustand von nexusd (Ereignisprotokoll, Image-Pin) liegt in /var/lib/opennexus/nexusd - bleibt ohne --purge-data."
run rm -f /etc/cloudflared/token

if [ "$PURGE" = 1 ]; then
  step "ALLE Zellen, Bruecke, Pool und Daten loeschen (--purge-data)"
  if have incus; then
    for n in $(incus list --format csv -c n 2>/dev/null | grep -E '^(c|p|b)-' || true); do
      try incus delete --force "$n"
    done
    # Image-Volume (host-setup.sh Schritt 3b): Schluessel zuruecknehmen, nur unseren Volume loeschen; er haengt am Pool
    # und muss vor dem Pool weg. Nur mit --purge-data --yes, wie Zellen und Pool.
    incus config show 2>/dev/null | tr -d "'\"" | grep -qE "^[[:space:]]*storage\.images_volume:[[:space:]]*$POOL_NAME/opennexus-images\$" && try incus config unset storage.images_volume
    try incus storage volume delete "$POOL_NAME" opennexus-images
    try incus network delete "$BRIDGE"
    try incus storage delete "$POOL_NAME"
  fi
  if grep -qs ' /var/lib/opennexus/pool ' /etc/fstab; then
    mountpoint -q /var/lib/opennexus/pool && try umount /var/lib/opennexus/pool
    if [ "$DRY_RUN" = 1 ]; then note "wuerde den fstab-Eintrag fuer /var/lib/opennexus/pool entfernen"; else sed -i '\# /var/lib/opennexus/pool #d' /etc/fstab; fi
    run systemctl daemon-reload
  fi
  run rm -rf /var/lib/opennexus
else
  note "Zellen, Pool, Bruecke und /var/lib/opennexus bleiben erhalten (--purge-data loescht sie)."
fi

step "Gruppe opennexus entfernen"
if getent passwd nexus-relay >/dev/null; then try userdel nexus-relay; fi
if getent group opennexus >/dev/null; then try groupdel opennexus; else note "Gruppe existiert nicht"; fi
if getent passwd cloudflared >/dev/null && [ "$RMPKG" = 1 ]; then try userdel cloudflared; fi

if [ "$RMPKG" = 1 ]; then
  step "Pakete und Paketquelle entfernen (--remove-packages)"
  export DEBIAN_FRONTEND=noninteractive
  try apt-get purge -y -q incus cloudflared
  run rm -f /etc/apt/sources.list.d/cloudflared.list /usr/share/keyrings/cloudflare-main.gpg
  run rm -f /etc/apt/sources.list.d/zabbly-incus.sources /usr/share/keyrings/zabbly-incus.asc
  try apt-get autoremove -y -q
  run rm -rf /etc/cloudflared
fi

step "Fertig"
[ "$DRY_RUN" = 1 ] && echo "    (Trockenlauf: nichts wurde veraendert.)"
exit 0
