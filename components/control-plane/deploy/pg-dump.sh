#!/usr/bin/env bash
# Daily logical dump of the panel database (opennexus-pgdump.timer, as the user nexus-cp over the unix socket, no password).
# A dump survives a damaged cluster, an unreadable disk image and a failed migration; the cell snapshot and the platform
# backup policy (docs/decisions/adr-0022-control-plane-production.md) carry the directory off the host.
# Keeps the 14 newest dumps. Also used by scripts/update-panel.sh before a migration (argument: the file to write).
set -euo pipefail

DIR=/var/lib/opennexus-panel/dumps
DB="${NEXUS_DB_NAME:-nexus}"
OUT="${1:-$DIR/$DB-$(date -u +%Y%m%dT%H%M%SZ).dump}"

umask 0077
install -d -m 0700 "$(dirname "$OUT")"
export PGHOST=/var/run/postgresql
tmp="$OUT.partial"
trap 'rm -f "$tmp"' EXIT
pg_dump --format=custom --no-owner --file="$tmp" "$DB"
# a dump that cannot be listed is worthless: check it before it replaces anything
pg_restore --list "$tmp" >/dev/null
mv "$tmp" "$OUT"
trap - EXIT
echo "pg-dump: $OUT ($(stat -c %s "$OUT") bytes)"

if [ "$(dirname "$OUT")" = "$DIR" ]; then
  # shellcheck disable=SC2012
  # `|| true`: no daily dump yet makes ls fail, and with pipefail the finished dump counted as failed (real VPS, 2026-12-03)
  { ls -1t "$DIR"/"$DB"-*.dump 2>/dev/null || true; } | tail -n +15 | while read -r old; do rm -f -- "$old"; done
fi
