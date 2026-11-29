#!/usr/bin/env bash
# Starts the whole dev stack: nexusd (fake), control plane (API + worker) and UI.
set -euo pipefail

export PATH="$HOME/.local/bin:$PATH"
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
CP="$ROOT/components/control-plane"
LOGS="$ROOT/.dev/logs"
mkdir -p "$LOGS"

# Stop the whole process group (incl. grandchildren such as nexusd under make) on exit.
trap 'trap - INT TERM EXIT; kill 0 2>/dev/null || true' INT TERM EXIT

# Log size cap (a dev.log once grew to millions of lines): every log of the stack stays below NEXUS_DEV_LOG_MAX_MB (default 20);
# when a file is bigger, only its newest 2 MB are kept. Files are opened in append mode (>>) so truncating in place is safe.
LOG_MAX_BYTES=$(( ${NEXUS_DEV_LOG_MAX_MB:-20} * 1024 * 1024 ))
cap_logs() {
  local f size
  for f in "$LOGS"/*.log "$CP"/var/log/*.log; do
    [ -f "$f" ] || continue
    size=$(stat -c %s "$f" 2>/dev/null || echo 0)
    if [ "$size" -gt "$LOG_MAX_BYTES" ]; then tail -c 2097152 "$f" >"$f.cap" && cat "$f.cap" >"$f" && rm -f "$f.cap"; fi
  done
}
cap_logs
( while sleep 300; do cap_logs; done ) &

start() { # name, command...
  local name=$1; shift
  "$@" >>"$LOGS/$name.log" 2>&1 &
}

# NEXUS_REAL_NEXUSD=1: use the host's real nexusd (scripts/host-setup.sh, NEXUSD_URL/NEXUSD_KEY from .env.local) instead of the fake,
# and do not create demo data (it would create real cells); create the first operator with nexus:user:create.
if [ "${NEXUS_REAL_NEXUSD:-0}" != 1 ]; then
  start nexusd make -C "$ROOT/components/nexusd" run-dev
fi

cd "$CP"
if [ ! -f var/data.db ]; then
  php bin/console doctrine:migrations:migrate --no-interaction >"$LOGS/setup.log" 2>&1
  [ "${NEXUS_REAL_NEXUSD:-0}" = 1 ] || php bin/console nexus:dev:seed >>"$LOGS/setup.log" 2>&1
fi
# Signed copy of the dev update feed with fresh generatedAt in var/update-feed (gitignored: tracked files stay untouched)
php bin/console nexus:dev:sign-feed >>"$LOGS/setup.log" 2>&1
# PHP_CLI_SERVER_WORKERS: GET /metrics/live holds a connection open (SSE); a single-process php -S would block every other request
start api env PHP_CLI_SERVER_WORKERS=8 php -S 127.0.0.1:8080 -t public
# The dev kernel (debug) collects Doctrine backtraces and exhausts 128 MB in a long-running worker (seen on the real host):
# more memory, recycle regularly and restart on crash, otherwise jobs stay "queued" forever.
start worker bash -c 'while true; do php -d memory_limit=512M bin/console messenger:consume async delivery --memory-limit=300M --time-limit=900 || true; sleep 1; done'
# Timers like the production systemd units: reconcile (node info, drift, health) and metric sampling every 30 s,
# update check and maintenance window every 5 min, backup policies every minute, notification digests every 15 min.
start timers bash -c 'n=0; while true; do php bin/console nexus:reconcile -q || true; php bin/console nexus:metrics:sample -q || true; php bin/console nexus:monitors:run -q || true; php bin/console nexus:alerts:evaluate -q || true; php bin/console nexus:cron:tick -q || true; php bin/console nexus:automations:tick -q || true; php bin/console nexus:integrations:tick -q || true; if [ $((n % 10)) -eq 0 ]; then php bin/console nexus:updates:check -q || true; php bin/console nexus:maintenance:run -q || true; php bin/console nexus:vulnerabilities:check -q || true; php bin/console nexus:geoip:update -q || true; php bin/console nexus:billing:run -q || true; fi; if [ $((n % 2)) -eq 0 ]; then php bin/console nexus:backup:run -q || true; fi; if [ $((n % 30)) -eq 0 ]; then php bin/console nexus:notifications:digest -q || true; fi; n=$((n + 1)); sleep 30; done'
# UI listens on 127.0.0.1 by default; NEXUS_UI_HOST=0.0.0.0 makes it reachable from other machines
# (e.g. the Windows host of a VM). The API stays on 127.0.0.1 and is reached through the UI's /api proxy.
# Demo data in the UI (world view toggle) only on the fake nexusd; against a real nexusd the panel never shows invented data
[ "${NEXUS_REAL_NEXUSD:-0}" = 1 ] || export VITE_NEXUS_DEMO=1
start ui npm --prefix "$ROOT/components/ui" run dev -- --host "${NEXUS_UI_HOST:-127.0.0.1}"

cat <<MSG
OpenNexus OS dev stack running (logs: $LOGS)
  UI            http://${NEXUS_UI_HOST:-localhost}:5173
  Control plane http://127.0.0.1:8080
  nexusd        $([ "${NEXUS_REAL_NEXUSD:-0}" = 1 ] && echo "real (host, NEXUSD_URL)" || echo "fake http://127.0.0.1:7701")

Logins (email / password)
  admin@example.test   / admin    (operator)
  kunde@example.test   / kunde    (owner of Bäckerei Müller, Starter)
  agentur@example.test / agentur  (owner of Agentur Nord, Developer)
  dev@example.test     / dev      (developer on Agentur Shop)

CLI (optional)
  make -C components/cli build
  components/cli/bin/nexus login --server http://127.0.0.1:8080

Ctrl+C stops everything.
MSG
wait
