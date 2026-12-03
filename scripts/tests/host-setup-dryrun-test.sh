#!/usr/bin/env bash
# Statische Pruefungen von scripts/host-setup.sh (kein root, kein Debian noetig): die Einheiten, die es schreibt, und die
# Zusagen von ADR-0027 (nexusd bleibt gehaertet, die Host-Shell laeuft in einer eigenen Einheit).
#   bash scripts/tests/host-setup-dryrun-test.sh
set -uo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
HS="$HERE/../host-setup.sh"
FAIL=0; N=0
ok()   { N=$((N + 1)); printf '  ok   %s\n' "$1"; }
fail() { N=$((N + 1)); FAIL=$((FAIL + 1)); printf '  FAIL %s\n' "$1"; }
has()  { if grep -qE -- "$2" "$HS"; then ok "$1"; else fail "$1 (Muster fehlt: $2)"; fi; }
hasnt(){ if grep -qE -- "$2" "$HS"; then fail "$1 (Muster darf nicht vorkommen: $2)"; else ok "$1"; fi; }

bash -n "$HS" && ok "bash -n" || fail "bash -n"
echo "== ADR-0027: nexusd bleibt gehaertet"
hasnt "kein Abschalten der Haertung mehr"      'KEINE systemd-Haertung'
hasnt "keine Bedingung um die Haertung"        'if \[ "\$ALLOW_HOST_SHELL" = 1 \]; then\s*$.*NEXUSD_HARDENING'
has   "ProtectSystem=strict immer"             '^ProtectSystem=strict'
has   "Socket-Einheit"                         'opennexus-hostshell\.socket'
has   "Vorlagen-Einheit"                       'opennexus-hostshell@\.service'
has   "Socket nur fuer root (0600)"            '^SocketMode=0600'
has   "genau eine Sitzung"                     '^MaxConnections=1'
has   "Helfer-Aufruf"                          'nexusd hostshell-helper'
has   "Rueckfall RuntimeMaxSec"                '^RuntimeMaxSec='
has   "altes Drop-in wird entfernt"            'nexusd\.service\.d/host-shell\.conf'
has   "ausgeschaltet: Einheiten entfernen"     'disable --now opennexus-hostshell\.socket'
echo "== Betrieb"
has   "nexusd OOMScoreAdjust=-900"             '^OOMScoreAdjust=-900'
has   "nexusd StartLimitIntervalSec=0"         '^StartLimitIntervalSec=0'
has   "Incus OOM-Schutz"                       'incus\.service\.d/10-opennexus\.conf'
has   "sysctl inotify"                         'fs\.inotify\.max_user_watches'
has   "sysctl max_map_count"                   'vm\.max_map_count'
has   "swappiness"                             'vm\.swappiness'
has   "journald SystemMaxUse"                  '^SystemMaxUse='
has   "tmpfiles"                               '/etc/tmpfiles\.d/opennexus\.conf'
has   "--swap-gb"                              '--swap-gb'
has   "opennexus installiert"                  '/usr/local/sbin/opennexus'
has   "Vervollstaendigung installiert"         '/etc/bash_completion\.d/opennexus'
has   "Relay Speichergrenze"                   '^MemoryMax=512M'
echo "== Speicherpool (VPS 2026-12-03: fest 20 GB, kein Tarif passte)"
has   "Pool-Groesse auto ist Standard"         '^POOL_SIZE_GB=auto'
has   "auto: freier Platz minus Reserve"       'POOL_SIZE_GB=\$\(\( \$\{_avail:-0\} \+ \$\{_held:-0\} - POOL_RESERVE_GB \)\)'
has   "bestehender Pool waechst mit"           'btrfs filesystem resize max'
has   "Loop-Geraet uebernimmt die neue Groesse" 'losetup -c'
hasnt "keine feste 20-GB-Vorgabe mehr"         '^POOL_SIZE_GB=20 '

echo "== Rueckwaertsprobe: Trockenlauf bricht ohne root sauber ab"
out="$(bash "$HS" --dry-run 2>&1 || true)"
if [ "$(id -u)" = 0 ]; then ok "(als root: Trockenlauf-Probe uebersprungen)"; elif grep -q 'als root ausfuehren' <<<"$out"; then ok "ohne root: klare Meldung"; else fail "ohne root: $out"; fi

echo
if [ "$FAIL" = 0 ]; then echo "ALLE $N PRUEFUNGEN GRUEN"; else echo "$FAIL von $N FEHLGESCHLAGEN"; exit 1; fi
