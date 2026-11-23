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

start() { # name, command...
  local name=$1; shift
  "$@" >"$LOGS/$name.log" 2>&1 &
}

start nexusd make -C "$ROOT/components/nexusd" run-dev

cd "$CP"
if [ ! -f var/data.db ]; then
  php bin/console doctrine:migrations:migrate --no-interaction >"$LOGS/setup.log" 2>&1
  php bin/console nexus:dev:seed >>"$LOGS/setup.log" 2>&1
fi
# Fresh generatedAt + signature, so the dev update feed never goes stale
php bin/console nexus:dev:sign-feed >>"$LOGS/setup.log" 2>&1
start api php -S 127.0.0.1:8080 -t public
start worker php bin/console messenger:consume async delivery
start ui npm --prefix "$ROOT/components/ui" run dev

cat <<MSG
OpenNexus OS dev stack running (logs: $LOGS)
  UI            http://localhost:5173
  Control plane http://127.0.0.1:8080
  nexusd (fake) http://127.0.0.1:7701

Logins (email / password)
  admin@example.test   / admin    (operator)
  kunde@example.test   / kunde    (owner)
  agentur@example.test / agentur  (owner)
  dev@example.test     / dev      (developer)

CLI (optional)
  make -C components/cli build
  components/cli/bin/nexus login --server http://127.0.0.1:8080

Ctrl+C stops everything.
MSG
wait
