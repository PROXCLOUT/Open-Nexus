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

echo "== ADR-0028: Incus aus Zabbly (Quelle gepinnt, Umstieg explizit)"
has   "Zabbly-Fingerabdruck gepinnt (README github.com/zabbly/incus)" '^ZABBLY_KEY_FPR="4EFC590696CB15B87C73A3AD82CC8797C838DCFD"'
has   "Mindestversion 6.17"                     '^INCUS_MIN_VERSION="6\.17"'
has   "Schluessel nur nach Fingerabdruck-Pruefung" 'zabbly_key_check "\$ZTMP"'
has   "vorhandener Schluessel wird erneut geprueft" 'zabbly_key_check "\$ZKEYRING"'
has   "genau ein Schluessel in der Datei"      '\$pubs" = 1'
has   "eigener Schluesselbund"                 '^ZKEYRING=/usr/share/keyrings/zabbly-incus\.asc'
has   "Quelle mit Signed-By"                   '^Signed-By: \$ZKEYRING'
has   "Quelle pkgs.zabbly.com/incus"           'URIs: https://pkgs\.zabbly\.com/incus/'
has   "Suite = Debian-Codename"                'VERSION_CODENAME'
has   "apt-Pin: incus* aus Zabbly 1001"        'Package: incus\*'
has   "apt-Pin: Zabbly liefert sonst nichts"   '^Pin: origin pkgs\.zabbly\.com'
has   "apt-Pin: Debians incus gesperrt"        '^Pin: release o=Debian'
has   "Pin-Datei zabbly-incus"                 '/etc/apt/preferences\.d/zabbly-incus'
has   "Umstieg braucht --allow-incus-upgrade"  '--allow-incus-upgrade'
has   "Umstieg: Daten bleiben, keine Neu-Init" 'NICHT neu initialisiert'
has   "Version wird nach der Installation geprueft" 'incus --version ist kleiner als'
has   "Daemon-Bereitschaft nach Umstieg"       'incus admin waitready'
has   "idempotent: Zabbly schon da = nichts tun" 'nichts zu tun'
hasnt "Debians incus wird nicht mehr installiert" 'install -y -q --no-install-recommends [^\n]*\bincus\b[^-]'
hasnt "Umstieg: kein incus admin init" 'incus admin init'
# Verhalten der Funktion zabbly_key_check mit einem erzeugten Schluessel (falscher Fingerabdruck wird abgelehnt)
if command -v gpg >/dev/null 2>&1; then
  GH="$(mktemp -d)"; export GNUPGHOME="$GH"
  gpg --batch --quiet --passphrase '' --quick-generate-key "test <t@example.invalid>" rsa2048 sign 1d >/dev/null 2>&1
  gpg --batch --armor --export >"$GH/k.asc" 2>/dev/null
  eval "$(sed -n '/^zabbly_key_check()/,/^}/p' "$HS")"
  REAL="$(gpg --show-keys --with-colons "$GH/k.asc" 2>/dev/null | awk -F: '$1=="fpr"{print $10; exit}')"
  ZABBLY_KEY_FPR="$REAL"; if zabbly_key_check "$GH/k.asc" 2>/dev/null; then ok "Schluesselpruefung: richtiger Fingerabdruck wird akzeptiert"; else fail "Schluesselpruefung akzeptiert den richtigen nicht"; fi
  ZABBLY_KEY_FPR="4EFC590696CB15B87C73A3AD82CC8797C838DCFD"; if zabbly_key_check "$GH/k.asc"; then fail "Schluesselpruefung lehnt falschen Fingerabdruck nicht ab"; else ok "Schluesselpruefung: falscher Fingerabdruck wird abgelehnt"; fi
  rm -rf "$GH"; unset GNUPGHOME
else ok "(gpg fehlt: Funktionsprobe uebersprungen)"; fi
# Versionsvergleich wie im Skript
if dpkg --compare-versions 6.0.4 ge 6.17 || ! dpkg --compare-versions 7.7 ge 6.17; then fail "Versionsvergleich 6.17"; else ok "Versionsvergleich: 6.0.4 zu alt, 7.7 ausreichend"; fi

echo "== Rueckwaertsprobe: Trockenlauf bricht ohne root sauber ab"
out="$(bash "$HS" --dry-run 2>&1 || true)"
if [ "$(id -u)" = 0 ]; then ok "(als root: Trockenlauf-Probe uebersprungen)"; elif grep -q 'als root ausfuehren' <<<"$out"; then ok "ohne root: klare Meldung"; else fail "ohne root: $out"; fi

echo
if [ "$FAIL" = 0 ]; then echo "ALLE $N PRUEFUNGEN GRUEN"; else echo "$FAIL von $N FEHLGESCHLAGEN"; exit 1; fi
