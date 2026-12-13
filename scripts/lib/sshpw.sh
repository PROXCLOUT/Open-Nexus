#!/usr/bin/env bash
# SSH password login switch, shared by scripts/host-setup.sh and scripts/opennexus.sh. Source it.
# Password login stays ON by default. Turning it off is an explicit opt-in (`opennexus ssh password off`, host-setup --ssh-disable-password)
# and lives in its own drop-in, so the hardening drop-in (00-) never carries password keywords. sshd takes the FIRST match per keyword:
# 01- wins over 50-cloud-init.conf & co. because the 00- file has no password keywords.
#
#   SSHPW_DROPIN                       path of the password drop-in (default /etc/ssh/sshd_config.d/01-opennexus-password.conf)
#   sshpw_key_users [extra-user...]    prints the users (root + extras) that have a valid authorized_keys line; returns 1 if none
#   sshpw_content                      prints the drop-in content for "off"

SSHPW_DROPIN="${SSHPW_DROPIN:-/etc/ssh/sshd_config.d/01-opennexus-password.conf}"

sshpw_key_users() {
  local u h ak out=""
  for u in root "$@"; do
    [ -n "$u" ] || continue
    h="$(getent passwd "$u" | cut -d: -f6 || true)"; [ -n "$h" ] || continue
    ak="$h/.ssh/authorized_keys"
    [ -s "$ak" ] || continue
    if command -v ssh-keygen >/dev/null 2>&1 && ssh-keygen -l -f "$ak" >/dev/null 2>&1; then out="${out:+$out }$u"; fi
  done
  [ -n "$out" ] || return 1
  printf '%s' "$out"
}

sshpw_content() {
  cat <<'EOT'
# Von opennexus (scripts/lib/sshpw.sh) erzeugt: Passwort-Anmeldung per SSH AUS. Wieder an: sudo opennexus ssh password on
PasswordAuthentication no
KbdInteractiveAuthentication no
EOT
}
