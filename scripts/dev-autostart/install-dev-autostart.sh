#!/usr/bin/env bash
# Installiert opennexus-dev.service (NUR Test-VM, siehe die Einheit selbst). Als root:
#   sudo bash scripts/dev-autostart/install-dev-autostart.sh <benutzer> [repo-pfad] [--now]
# Schreibt /etc/systemd/system/opennexus-dev.service mit eingesetztem Benutzer/Pfad und aktiviert sie (--now: startet sie auch;
# VORHER einen von Hand gestarteten Dev-Stack beenden, sonst belegen zwei Stacks dieselben Ports).
set -euo pipefail
[ "$(id -u)" = 0 ] || { echo "als root ausfuehren" >&2; exit 1; }
USER_NAME="${1:?Benutzer fehlt: install-dev-autostart.sh <benutzer> [repo-pfad] [--now]}"
REPO="${2:-}"; NOW=0
[ "$REPO" != --now ] || { REPO=""; NOW=1; }
[ "${3:-}" != --now ] || NOW=1
[ -n "$REPO" ] || REPO="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
id -u "$USER_NAME" >/dev/null 2>&1 || { echo "Benutzer $USER_NAME gibt es nicht" >&2; exit 1; }
[ "$USER_NAME" != root ] || { echo "der Dev-Stack laeuft nie als root" >&2; exit 1; }
[ -f "$REPO/scripts/dev.sh" ] || { echo "$REPO/scripts/dev.sh fehlt" >&2; exit 1; }
HOME_DIR="$(getent passwd "$USER_NAME" | cut -d: -f6)"
for v in "$USER_NAME" "$REPO" "$HOME_DIR"; do case "$v" in *[!A-Za-z0-9._/-]*) echo "unzulaessiges Zeichen in: $v" >&2; exit 1 ;; esac; done
sed -e "s|@USER@|$USER_NAME|g" -e "s|@REPO@|$REPO|g" -e "s|@HOME@|$HOME_DIR|g" "$(dirname "${BASH_SOURCE[0]}")/opennexus-dev.service" >/etc/systemd/system/opennexus-dev.service
chmod 0644 /etc/systemd/system/opennexus-dev.service
if [ ! -e "$HOME_DIR/.config/opennexus/dev.env" ]; then
  install -d -m 0700 -o "$USER_NAME" "$HOME_DIR/.config/opennexus"
  install -m 0600 -o "$USER_NAME" "$(dirname "${BASH_SOURCE[0]}")/dev.env.example" "$HOME_DIR/.config/opennexus/dev.env"
  echo "Beispiel nach $HOME_DIR/.config/opennexus/dev.env geschrieben: Hostnamen anpassen."
fi
systemctl daemon-reload
systemctl enable opennexus-dev.service
if [ "$NOW" = 1 ]; then systemctl restart opennexus-dev.service; fi
echo "opennexus-dev.service aktiviert (Benutzer $USER_NAME, $REPO). Start: sudo systemctl start opennexus-dev   Log: journalctl -u opennexus-dev"
