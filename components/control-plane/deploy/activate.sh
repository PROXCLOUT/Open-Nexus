#!/usr/bin/env bash
# Runs INSIDE p-panel as root: puts the configuration of one release into place (ADR-0022).
#   activate.sh <release-dir>
# Idempotent. It installs files and reloads systemd; it does not switch the `current` link and does not start or stop the
# application (scripts/install-panel.sh and scripts/update-panel.sh do, in the right order). Everything that decides how the
# panel runs lives in the release (this directory), so an update brings the matching configuration with it.
set -euo pipefail

REL="${1:?usage: activate.sh <release-dir>}"
DEPLOY="$REL/deploy"
[ -d "$DEPLOY" ] || { echo "activate: $DEPLOY is missing" >&2; exit 1; }
[ "$(id -u)" = 0 ] || { echo "activate: run as root (inside p-panel)" >&2; exit 1; }

PHP=8.4
changed_pg=0
changed_fpm=0
changed_caddy=0
changed_journal=0

# put <source> <target> <mode> [flag-variable]: copies when different and sets the flag
put() {
  local src="$1" dst="$2" mode="$3" flag="${4:-}"
  if [ -f "$dst" ] && cmp -s "$src" "$dst"; then return 0; fi
  install -D -m "$mode" -o root -g root "$src" "$dst"
  [ -z "$flag" ] || printf -v "$flag" '%s' 1
}

# --- PHP ---------------------------------------------------------------------------------------------------------------
put "$DEPLOY/php-opennexus.ini" "/etc/php/$PHP/fpm/conf.d/90-opennexus.ini" 0644 changed_fpm
put "$DEPLOY/php-opennexus.ini" "/etc/php/$PHP/cli/conf.d/90-opennexus.ini" 0644
put "$DEPLOY/php-fpm-pool.conf" "/etc/php/$PHP/fpm/pool.d/opennexus.conf" 0644 changed_fpm
if [ -e "/etc/php/$PHP/fpm/pool.d/www.conf" ]; then rm -f "/etc/php/$PHP/fpm/pool.d/www.conf"; changed_fpm=1; fi
# PHP-FPM gets the environment of the panel (clear_env = no in the pool)
fpm_dropin="$(mktemp)"
printf '[Service]\nEnvironmentFile=/etc/opennexus-panel/panel.env\nRestart=on-failure\nRestartSec=3\n' >"$fpm_dropin"
put "$fpm_dropin" "/etc/systemd/system/php$PHP-fpm.service.d/10-opennexus.conf" 0644 changed_fpm
rm -f "$fpm_dropin"

# --- Caddy ---------------------------------------------------------------------------------------------------------------
put "$DEPLOY/Caddyfile" /etc/caddy/Caddyfile 0644 changed_caddy
caddy_dropin="$(mktemp)"
printf '[Service]\nEnvironmentFile=/etc/opennexus-panel/caddy.env\nRestart=on-failure\nRestartSec=3\n' >"$caddy_dropin"
put "$caddy_dropin" /etc/systemd/system/caddy.service.d/10-opennexus.conf 0644 changed_caddy
rm -f "$caddy_dropin"

# --- PostgreSQL: unix socket only, peer authentication, sized for a 2 GB cell -----------------------------------------------
pg_conf_dir=""
if command -v pg_lsclusters >/dev/null 2>&1; then
  ver="$(pg_lsclusters -h | awk 'NR==1 {print $1}')"
  [ -z "$ver" ] || pg_conf_dir="/etc/postgresql/$ver/main/conf.d"
fi
if [ -n "$pg_conf_dir" ]; then
  pg_tmp="$(mktemp)"
  cat >"$pg_tmp" <<'EOF'
# OpenNexus control plane (ADR-0022): no TCP listener, the panel connects over the unix socket as the OS user nexus-cp (peer).
listen_addresses = ''
max_connections = 60
shared_buffers = 256MB
effective_cache_size = 768MB
work_mem = 8MB
maintenance_work_mem = 64MB
log_min_duration_statement = 1000
log_line_prefix = '%m [%p] %q%u@%d '
password_encryption = scram-sha-256
EOF
  put "$pg_tmp" "$pg_conf_dir/10-opennexus.conf" 0644 changed_pg
  rm -f "$pg_tmp"
fi

# --- journald: logs of the panel go to the journal (monolog -> stderr); the cell's journal must not fill its disk ----------------
jd_tmp="$(mktemp)"
printf '[Journal]\nSystemMaxUse=200M\nSystemMaxFileSize=32M\nMaxRetentionSec=2week\n' >"$jd_tmp"
put "$jd_tmp" /etc/systemd/journald.conf.d/10-opennexus.conf 0644 changed_journal
rm -f "$jd_tmp"

# --- systemd units, wrapper ------------------------------------------------------------------------------------------------
for f in "$DEPLOY"/systemd/*.service "$DEPLOY"/systemd/*.timer; do
  put "$f" "/etc/systemd/system/$(basename "$f")" 0644
done
put "$DEPLOY/nexus-console" /usr/local/bin/nexus-console 0755
systemctl daemon-reload

# --- apply what changed ------------------------------------------------------------------------------------------------------
if [ "$changed_journal" = 1 ]; then systemctl restart systemd-journald; fi
if [ "$changed_pg" = 1 ]; then systemctl restart postgresql; fi
if [ "$changed_fpm" = 1 ] && systemctl is-active --quiet "php$PHP-fpm"; then systemctl restart "php$PHP-fpm"; fi
if [ "$changed_caddy" = 1 ] && systemctl is-active --quiet caddy; then systemctl restart caddy; fi
echo "activate: $REL (php-fpm:$changed_fpm caddy:$changed_caddy postgresql:$changed_pg)"
