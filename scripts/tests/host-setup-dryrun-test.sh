#!/usr/bin/env bash
# Statische Pruefungen von scripts/host-setup.sh (kein root, kein Debian noetig): die Einheiten, die es schreibt, und die
# Zusagen (nexusd bleibt gehaertet; das System-Terminal wurde 2026-12-06 entfernt, nur Altlasten werden weggeraeumt).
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
echo "== nexusd bleibt gehaertet, kein System-Terminal mehr"
hasnt "kein Abschalten der Haertung mehr"      'KEINE systemd-Haertung'
hasnt "kein ALLOW_HOST_SHELL mehr"                'ALLOW_HOST_SHELL='
hasnt "keine Einheit wird geschrieben"        '^ExecStart=.*hostshell-helper'
has   "ProtectSystem=strict immer"             '^ProtectSystem=strict'
has   "altes Drop-in wird entfernt"            'nexusd\.service\.d/host-shell\.conf'
has   "Altlast: Einheiten werden entfernt"     'disable --now opennexus-hostshell\.socket'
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

echo "== ADR-0028: Incus - Debian bleibt Standard, Zabbly nur per Opt-in (Review A)"
has   "Standardquelle debian"                   '^INCUS_SOURCE=debian '
has   "Option --incus-source"                   '--incus-source\) INCUS_SOURCE='
has   "Debians incus nur im Debian-Zweig"       'if \[ "\$INCUS_SOURCE" = debian \]; then BASE_PKGS=\(incus '
has   "Kanal lts-7.0 als Konstante"              '^ZABBLY_CHANNEL="lts-7\.0"'
has   "Kanal muss lts-X.Y sein (kein stable)"    "\\^lts-\\[0-9\\]\\+\\\\\\.\\[0-9\\]\\+\\$"
has   "Version als Konstante, exakt"             '^ZABBLY_INCUS_VERSION="1:7\.0\.2-debian13-[0-9]{12}"'
has   "Version als UNVERIFIZIERT markiert"       'UNVERIFIZIERT'
has   "gepinnte Pakete incus incus-base incus-client" '^ZABBLY_PINNED_PKGS=\(incus incus-base incus-client\)'
hasnt "incus-ui-canonical wird nicht installiert" 'apt-get install[^#]*incus-ui-canonical'
has   "Installation mit exakter Version"        'ZABBLY_PINNED_PKGS\[@\]/%/=\$ZABBLY_INCUS_VERSION'
has   "Zabbly-Fingerabdruck gepinnt (README github.com/zabbly/incus)" '^ZABBLY_KEY_FPR="4EFC590696CB15B87C73A3AD82CC8797C838DCFD"'
has   "Zweitpruefung Mindestversion 6.17"       '^INCUS_MIN_VERSION="6\.17"'
has   "Schluessel nur nach Fingerabdruck-Pruefung" 'zabbly_key_check "\$ZTMP"'
has   "vorhandener Schluessel wird erneut geprueft" 'zabbly_key_check "\$ZKEYRING"'
has   "genau ein Schluessel in der Datei"      '\$pubs" = 1'
has   "Download nur per https"                  "curl -fsSL --proto '=https' --tlsv1.3 .* https://pkgs\\.zabbly\\.com/key\\.asc"
has   "eigener Schluesselbund"                 '^ZKEYRING=/usr/share/keyrings/zabbly-incus\.asc'
has   "OCI-Erkennung ueber API-Erweiterungen"   "incus query /1\\.0"
has   "API-Erweiterung instance_oci"            "instance_oci"
hasnt "keine Digest-Erweiterung verlangt (Incus 7.0.2 hat keine)" "grep -q .digest. <<<"
has   "Umstieg braucht --allow-incus-upgrade"  'ALLOW_INCUS_UPGRADE" != 1'
has   "Umstieg: Daten bleiben, keine Neu-Init" 'NICHT neu initialisiert'
has   "Umstieg: SQL-Auszug"                     'incus admin sql global \.dump'
has   "Umstieg: kein Downgrade"                 'KEIN Downgrade'
has   "Einheiten/Drop-ins nach Installation geprueft" 'incus_dropin_check 0'
has   "Drop-ins am Ende streng geprueft"        'incus_dropin_check 1'
has   "Daemon-Bereitschaft nach Umstieg"       'incus admin waitready'
has   "idempotent: gepinnte Version da = nichts tun" 'nichts zu tun'
has   "Marker wie --dev-redeploy (prod_marker)" 'if _marker="\$\(prod_marker\)"; then die "--dev-redeploy abgelehnt'
hasnt "Umstieg: kein incus admin init" 'incus admin init'
# Stack-Netze (ADR-0030): der Host gibt den Bruecken "n-*" nur DHCP und DNS, alles andere faellt VOR den SSH-/Port-Regeln
has   "Stack-Bruecken n-*: nur DHCP und DNS (udp)" 'iifname "n-\*" udp dport \{ 53, 67 \} accept'
has   "Stack-Bruecken n-*: DNS ueber TCP"          'iifname "n-\*" tcp dport 53 accept'
has   "Stack-Bruecken n-*: sonst drop"             'iifname "n-\*" drop'
_drop_line="$(grep -n 'iifname "n-\*" drop' "$HS" | head -1 | cut -d: -f1)"
_ssh_line="$(grep -n 'iifname != "\$BRIDGE" tcp dport' "$HS" | head -1 | cut -d: -f1)"
if [ -n "$_drop_line" ] && [ -n "$_ssh_line" ] && [ "$_drop_line" -lt "$_ssh_line" ]; then ok "Stack-Bruecken: drop steht vor den SSH-/Port-Regeln"; else fail "Stack-Bruecken: drop nicht vor den SSH-/Port-Regeln ($_drop_line/$_ssh_line)"; fi

# --- Verhalten: die Funktionen aus host-setup.sh einzeln laden (Unterschale, Pfade auf Wegwerf-Verzeichnisse)
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT
fn() { awk -v n="$1" '$0 ~ "^"n"\\(\\)" {p=1; print; if ($0 !~ /\{$/) exit; next} p {print} p && /^}/ {exit}' "$HS"; }
load() {
  eval "$(sed -n -e '/^ZABBLY_CHANNEL=/p;/^ZABBLY_INCUS_VERSION=/p;/^ZABBLY_PINNED_PKGS=/p;/^INCUS_MIN_VERSION=/p' "$HS")"
  for f in prod_marker incus_is_zabbly_ver incus_has_instances incus_source_guard zabbly_apt_preferences zabbly_apt_source; do eval "$(fn "$f")"; done
  die() { printf 'FEHLER: %s\n' "$*" >&2; exit 1; }
  have() { return 1; }
  STATE_DIR="$T/state"; CONF_DIR="$T/conf"; INCUS_DATA_DIR="$T/incus"; APT_PREFS="$T/prefs"
  incus_pkg_version() { printf '%s' "${FAKE_VER:-}"; }
  ALLOW_INCUS_UPGRADE=0; INCUS_SOURCE=zabbly; INCUS_SOURCE_GIVEN=1; FAKE_VER=""
  note() { printf '    %s\n' "$*"; }
}
fresh() { rm -rf "$T/state" "$T/conf" "$T/incus" "$T/prefs"; mkdir -p "$T/state" "$T/conf" "$T/incus/containers" "$T/incus/virtual-machines"; }
# expect_guard <name> <rc 0|1> <meldungsmuster|-> ; setzt vorher in der Unterschale: Zustand
expect() { # expect <name> <erwartet 0|1> <muster> -- <befehle...>
  local name="$1" want="$2" pat="$3" out rc; shift 4
  out="$( ( load; fresh; eval "$*"; incus_source_guard ) 2>&1 )"; rc=$?
  if [ "$rc" = "$want" ] && { [ "$pat" = - ] || grep -q -- "$pat" <<<"$out"; }; then ok "$name"; else fail "$name (rc=$rc, erwartet $want; Ausgabe: $out)"; fi
}
expect "Standard debian, frischer Host: erlaubt"                  0 -        -- 'INCUS_SOURCE=debian'
expect "debian auf Zabbly-Host: verweigert (kein Downgrade)"       1 'Downgrade' -- 'INCUS_SOURCE=debian; FAKE_VER=1:7.0.2-debian13-202611302340'
expect "debian mit vorhandenem Zabbly-Pin: verweigert"            1 'Downgrade' -- 'INCUS_SOURCE=debian; : >"$APT_PREFS"'
expect "ohne --incus-source auf Zabbly-Host: bleibt Zabbly (Update)" 0 'bleibt so' -- 'INCUS_SOURCE=debian; INCUS_SOURCE_GIVEN=0; FAKE_VER=1:7.0.2-debian13-202611302340'
expect "ohne --incus-source, Zabbly-Pin, neue Version: Upgrade-Schranke" 1 'allow-incus-upgrade' -- 'INCUS_SOURCE=debian; INCUS_SOURCE_GIVEN=0; FAKE_VER=1:7.0.1-debian13-202610010000; : >"$APT_PREFS"; : >"$INCUS_DATA_DIR/containers/x"'
expect "zabbly, frischer Host ohne Incus: erlaubt"                0 -        -- ':'
expect "zabbly, Marke real-data: IMMER verweigert"                1 'real-data' -- 'touch "$STATE_DIR/real-data"'
expect "zabbly, Marke production: verweigert"                     1 'production' -- 'touch "$CONF_DIR/production"'
expect "zabbly, Marke + Umstiegsflag: trotzdem verweigert"        1 'Produktions' -- 'touch "$CONF_DIR/production"; ALLOW_INCUS_UPGRADE=1; FAKE_VER=6.0.4-2+deb13u12'
expect "zabbly, Marke, aber schon auf dem Pin: nichts zu tun"     0 -        -- 'touch "$CONF_DIR/production"; FAKE_VER=$ZABBLY_INCUS_VERSION'
expect "zabbly, Debian-Incus mit Instanzen, ohne Flag: verweigert" 1 'allow-incus-upgrade' -- 'FAKE_VER=6.0.4-2+deb13u12; mkdir "$INCUS_DATA_DIR/containers/c1"'
expect "zabbly, VM-Instanz ohne Flag: verweigert"                 1 'allow-incus-upgrade' -- 'FAKE_VER=6.0.4-2+deb13u12; mkdir "$INCUS_DATA_DIR/virtual-machines/v1"'
expect "zabbly, Instanzen mit Flag: erlaubt"                      0 -        -- 'FAKE_VER=6.0.4-2+deb13u12; mkdir "$INCUS_DATA_DIR/containers/c1"; ALLOW_INCUS_UPGRADE=1'
expect "zabbly, Debian-Incus ohne Instanzen: erlaubt"             0 -        -- 'FAKE_VER=6.0.4-2+deb13u12'
expect "zabbly, andere Zabbly-Version mit Instanzen: Flag noetig" 1 'allow-incus-upgrade' -- 'FAKE_VER=1:7.0.1-debian13-202610010000; mkdir "$INCUS_DATA_DIR/containers/c1"'
expect "Kanal stable ist nicht waehlbar"                          1 'LTS'    -- 'ZABBLY_CHANNEL=stable'
expect "Kanal latest ist nicht waehlbar"                          1 'LTS'    -- 'ZABBLY_CHANNEL=latest'
expect "Version ohne exakte Angabe wird abgelehnt"                1 'exakte' -- 'ZABBLY_INCUS_VERSION=latest'
out="$(bash "$HS" --incus-source stable 2>&1 || true)"
if grep -q 'debian | zabbly erwartet' <<<"$out"; then ok "--incus-source stable: Optionswert abgelehnt"; else fail "--incus-source stable: $out"; fi

# --- apt-Praeferenzen: exakter Inhalt und Wirkung in beide Richtungen (T-13-Stil; apt-cache braucht root, daher statisch ausgewertet)
PREF_EXPECT='# Von scripts/host-setup.sh erzeugt (ADR-0028): aus Zabbly nur incus incus-base incus-client in genau einer Version, sonst nichts.
# Eine neue Version ist eine bewusste, vorher geprobte Aenderung (ZABBLY_INCUS_VERSION in host-setup.sh), kein apt upgrade.
Package: incus incus-base incus-client
Pin: version 1:7.0.2-debian13-202611302340
Pin-Priority: 1001

Package: incus*
Pin: release o=Debian
Pin-Priority: -1

Package: *
Pin: origin pkgs.zabbly.com
Pin-Priority: -1'
PREFS="$( (load; zabbly_apt_preferences) )"
if [ "$PREFS" = "$PREF_EXPECT" ]; then ok "apt-Praeferenzen: exakter Inhalt"; else fail "apt-Praeferenzen weichen ab:"; diff <(printf '%s\n' "$PREF_EXPECT") <(printf '%s\n' "$PREFS") | sed 's/^/        /'; fi
# prio <paket> <version> <herkunft>: erste passende Regel gewinnt (wie apt); keine Regel = 500
prio() {
  local pkg="$1" ver="$2" org="$3" globs="" pin="" pr="" line g hit
  set -f
  while IFS= read -r line; do
    case "$line" in
      "Package: "*) globs="${line#Package: }" ;;
      "Pin: "*) pin="${line#Pin: }" ;;
      "Pin-Priority: "*) pr="${line#Pin-Priority: }"
        hit=0; for g in $globs; do [[ "$pkg" == $g ]] && hit=1; done
        if [ "$hit" = 1 ]; then
          case "$pin" in
            "version "*) [ "$ver" = "${pin#version }" ] && { echo "$pr"; return; } ;;
            "origin "*)  [ "$org" = "${pin#origin }" ] && { echo "$pr"; return; } ;;
            "release o="*) [ "$org" = "${pin#release o=}" ] && { echo "$pr"; return; } ;;
          esac
        fi ;;
    esac
  done <<<"$PREFS"
  echo 500
}
V=1:7.0.2-debian13-202611302340
chk() { local got; got="$(prio "$2" "$3" "$4")"; if [ "$got" = "$5" ]; then ok "$1"; else fail "$1 (Prioritaet $got, erwartet $5)"; fi; }
for pkg in incus incus-base incus-client; do chk "erlaubt: Zabbly $pkg in der geprueften Version = 1001" "$pkg" "$V" pkgs.zabbly.com 1001; done
chk "gesperrt: Zabbly incus in anderer Version"            incus 1:7.0.3-debian13-202612010000 pkgs.zabbly.com -1
chk "gesperrt: Zabbly incus-ui-canonical (auch gepinnte Version)" incus-ui-canonical "$V" pkgs.zabbly.com -1
chk "gesperrt: Zabbly incus-extra"                         incus-extra "$V" pkgs.zabbly.com -1
chk "gesperrt: Zabbly libc6"                               libc6 2.41-1 pkgs.zabbly.com -1
chk "gesperrt: Zabbly libseccomp2"                         libseccomp2 2.5.5 pkgs.zabbly.com -1
chk "gesperrt: Debian incus 6.0.4"                         incus 6.0.4-2+deb13u12 Debian -1
chk "gesperrt: Debian incus-base"                          incus-base 6.0.4-2+deb13u12 Debian -1
chk "unberuehrt: Debian libc6 bleibt normal"               libc6 2.41-12 Debian 500
n1001="$(grep -c 'Pin-Priority: 1001' <<<"$PREFS")"; [ "$n1001" = 1 ] && ok "genau eine 1001-Regel" || fail "1001-Regeln: $n1001"
grep -q 'incus-ui-canonical' <<<"$PREFS" && fail "incus-ui-canonical steht in den Praeferenzen" || ok "incus-ui-canonical nicht freigegeben"
# Quelle: exakter Inhalt, Signed-By auf den eigenen Schluesselbund
SRC_EXPECT='# Von scripts/host-setup.sh erzeugt - Drittquelle (Zabbly), nur die Pakete incus incus-base incus-client (siehe /etc/apt/preferences.d/zabbly-incus).
Enabled: yes
Types: deb
URIs: https://pkgs.zabbly.com/incus/lts-7.0
Suites: trixie
Components: main
Architectures: amd64
Signed-By: /usr/share/keyrings/zabbly-incus.asc'
SRC="$( (load; APT_PREFS=/etc/apt/preferences.d/zabbly-incus; zabbly_apt_source trixie amd64) )"
if [ "$SRC" = "$SRC_EXPECT" ]; then ok "apt-Quelle: exakter Inhalt (https, lts-7.0, Signed-By)"; else fail "apt-Quelle weicht ab:"; diff <(printf '%s\n' "$SRC_EXPECT") <(printf '%s\n' "$SRC") | sed 's/^/        /'; fi
# Schluesselpruefung mit einem erzeugten Schluessel (falscher Fingerabdruck wird abgelehnt)
if command -v gpg >/dev/null 2>&1; then
  GH="$(mktemp -d)"; export GNUPGHOME="$GH"
  gpg --batch --quiet --passphrase '' --quick-generate-key "test <t@example.invalid>" rsa2048 sign 1d >/dev/null 2>&1
  gpg --batch --armor --export >"$GH/k.asc" 2>/dev/null
  eval "$(sed -n '/^zabbly_key_check()/,/^}/p' "$HS" | sed 's/^/ /;s/^ //')"
  REAL="$(gpg --show-keys --with-colons "$GH/k.asc" 2>/dev/null | awk -F: '$1=="fpr"{print $10; exit}')"
  ZABBLY_KEY_FPR="$REAL"; if zabbly_key_check "$GH/k.asc" 2>/dev/null; then ok "Schluesselpruefung: richtiger Fingerabdruck wird akzeptiert"; else fail "Schluesselpruefung akzeptiert den richtigen nicht"; fi
  ZABBLY_KEY_FPR="4EFC590696CB15B87C73A3AD82CC8797C838DCFD"; if zabbly_key_check "$GH/k.asc"; then fail "Schluesselpruefung lehnt falschen Fingerabdruck nicht ab"; else ok "Schluesselpruefung: falscher Fingerabdruck wird abgelehnt"; fi
  rm -rf "$GH"; unset GNUPGHOME
else ok "(gpg fehlt: Funktionsprobe uebersprungen)"; fi
if dpkg --compare-versions 6.0.4 ge 6.17 || ! dpkg --compare-versions 7.0.2 ge 6.17; then fail "Versionsvergleich 6.17"; else ok "Versionsvergleich: 6.0.4 zu alt, 7.0.2 ausreichend"; fi

# --- Trockenlauf des ganzen Skripts in einer User-Namespace (id -u = 0, nichts wird veraendert), nur auf Debian 13
if unshare -Ur true 2>/dev/null && [ "$(. /etc/os-release; echo "${ID}${VERSION_ID}")" = debian13 ] && [ -d /run/systemd/system ]; then
  KEY="$T/k.pem"; printf -- '-----BEGIN PUBLIC KEY-----\nAAAA\n-----END PUBLIC KEY-----\n' >"$KEY"
  dry() { unshare -Ur bash "$HS" --dry-run --trust-key "$KEY" --login-origin https://panel.example.com "$@" 2>&1; }
  D="$(dry)"
  # Zabbly-Hosts verweigern den Debian-Pfad: dann mit --incus-source zabbly (der Image-Volume-Schritt ist derselbe)
  DV="$D"; grep -q 'Downgrade' <<<"$D" && DV="$(dry --incus-source zabbly)"
  grep -q 'incus storage volume create default opennexus-images size=' <<<"$DV" && grep -q 'incus config set storage.images_volume default/opennexus-images' <<<"$DV" && ok "Trockenlauf: Image-Volume anlegen und storage.images_volume setzen" || fail "Trockenlauf ohne Image-Volume-Schritte"
  grep -q 'Image-Volume: default/opennexus-images, Quota [0-9]* GiB' <<<"$DV" && ok "Trockenlauf: Zusammenfassung Image-Volume" || fail "Trockenlauf ohne Image-Volume-Zusammenfassung"
  grep -q 'size=33GiB' <<<"$(dry --incus-source zabbly --images-volume-size 33)" && ok "--images-volume-size 33 wird uebernommen" || fail "--images-volume-size 33"
  if ! grep -q 'Incus aus Debian' <<<"$D"; then ok "(Host nutzt schon Zabbly: Standardpfad-Probe uebersprungen)"
  else
    grep -q 'apt-get install .* incus dnsmasq-base' <<<"$D" && ok "Standardlauf: installiert Debians incus" || fail "Standardlauf installiert Debians incus nicht"
    grep -qE 'zabbly-incus|pkgs\.zabbly\.com|key\.asc' <<<"$D" && { fail "Standardlauf beruehrt Zabbly:"; grep -E 'zabbly-incus|pkgs\.zabbly' <<<"$D" | sed 's/^/        /'; } || ok "Standardlauf: keine Zabbly-Dateien, kein Zabbly-Schritt"
  fi
  if [ ! -e /var/lib/opennexus/real-data ] && [ ! -e /etc/opennexus/production ]; then
    Z="$(dry --incus-source zabbly)"
    if grep -q 'FEHLER' <<<"$Z"; then ok "Opt-in-Lauf: bricht auf diesem Host planmaessig ab ($(grep FEHLER <<<"$Z" | head -1 | cut -c1-80))"
    elif grep -q "Incus $V aus Zabbly ist schon installiert: nichts zu tun" <<<"$Z"; then
      # Host ist schon umgestellt: Quelle/Pin bleiben unveraendert, nichts wird neu installiert
      grep -q 'unveraendert: /etc/apt/preferences.d/zabbly-incus' <<<"$Z" && grep -q 'unveraendert: /etc/apt/sources.list.d/zabbly-incus.sources' <<<"$Z" && ok "Opt-in-Lauf (schon Zabbly): Quelle und Pin unveraendert" || fail "Opt-in-Lauf (schon Zabbly): Quelle/Pin"
      grep -q 'Fingerabdruck wird erneut geprueft' <<<"$Z" && ok "Opt-in-Lauf (schon Zabbly): Fingerabdruck erneut geprueft" || fail "Opt-in-Lauf (schon Zabbly): keine erneute Pruefung des Fingerabdrucks"
    else
      grep -q 'wuerde schreiben: /etc/apt/preferences.d/zabbly-incus' <<<"$Z" && grep -q 'wuerde schreiben: /etc/apt/sources.list.d/zabbly-incus.sources' <<<"$Z" && ok "Opt-in-Lauf: Quelle und Pin werden geschrieben" || fail "Opt-in-Lauf: Quelle/Pin fehlen"
      grep -q "apt-get install -y -q --no-install-recommends incus=$V incus-base=$V incus-client=$V" <<<"$Z" && ok "Opt-in-Lauf: exakte Versionen" || fail "Opt-in-Lauf: Installationszeile"
      grep -q 'incus-ui-canonical' <<<"$Z" && fail "Opt-in-Lauf nennt incus-ui-canonical" || ok "Opt-in-Lauf: ohne incus-ui-canonical"
    fi
  fi
else ok "(keine User-Namespace/kein Debian 13: Trockenlauf des ganzen Skripts uebersprungen)"; fi

echo "== HP-02/HP-05/HP-06: Standardwerte (Direktbetrieb, nur Socket, sshd-Drop-in)"
has   "NEXUSD_TCP Standard 0"                   '^NEXUSD_TCP=0 '
has   "--nexusd-tcp Schalter"                   '--nexusd-tcp\) NEXUSD_TCP=1'
has   "INGRESS Standard direct"                 '^INGRESS=direct '
has   "--ingress Schalter"                      '--ingress\) INGRESS='
has   "cloudflared-Abschnitt nur im Tunnel"     'if \[ "\$INGRESS" = direct \]; then'
has   "Benutzer cloudflared nur im Tunnel"      'if \[ "\$INGRESS" = tunnel \]; then$'
has   "nft-Regeln nur im Tunnel"                '\[ "\$INGRESS" = tunnel \] && \[ -n "\$CF_RESOLVERS" \]'
has   "Host mit Tunnel ohne --ingress tunnel: Abbruch" 'Mit --ingress tunnel erneut ausfuehren'
has   "sshd-Drop-in 00-opennexus-hardening.conf" 'sshd_config\.d/00-opennexus-hardening\.conf'
has   "Kex nur PQ-Hybride"                      'ssh_supported kex mlkem768x25519-sha256 sntrup761x25519-sha512 sntrup761x25519-sha512@openssh\.com'
hasnt "kein klassischer Kex in der Liste"       'ssh_supported kex [^)]*(curve25519-sha256|ecdh|diffie)'
has   "Chiffren AEAD"                           'ssh_supported cipher chacha20-poly1305@openssh\.com aes256-gcm@openssh\.com'
has   "MACs Etm"                                'ssh_supported mac hmac-sha2-512-etm@openssh\.com'
has   "sshd -t vor dem Neuladen"                '/usr/sbin/sshd -t'
has   "Drop-in wird bei sshd -t-Fehler entfernt" 'rm -f "\$SSH_DROPIN"'
has   "Passwort nur mit Schluessel abschalten"  'if SSH_KEY_USERS="\$\(sshpw_key_users'
has   "Option --ssh-disable-password"           '--ssh-disable-password\) SSH_DISABLE_PASSWORD=1'
has   "Passwort-Drop-in 01-opennexus-password.conf" 'sshd_config\.d/01-opennexus-password\.conf'
hasnt "00-Drop-in ohne Passwort-Schluesselwoerter" '^\$SSH_PW$'
has   "Option --ssh-classic-kex (Opt-in)"        '--ssh-classic-kex\) SSH_CLASSIC_KEX=1'
has   "Standard: klassischer Kex AUS"           '^SSH_CLASSIC_KEX=0'
has   "Kex-Drop-in 00-opennexus-classic-kex.conf" 'sshd_config\.d/00-opennexus-classic-kex\.conf'
has   "vorhandenes Kex-Drop-in bleibt"          'klassischer Kex ist erlaubt und bleibt es'
has   "Drop-in wird bei sshd -t-Fehler nur entfernt, wenn neu" '\[ "\$SSH_KEX_NEW" = 1 \] && rm -f "\$SSH_KEX_DROPIN"'
has   "WARNUNG vor der ersten PQ-Einschraenkung"  'WARNUNG: Clients ohne PQ-Kex verbinden sich danach NICHT mehr - z\. B\. Windows'
has   "Rueckweg classic-on in der Warnung"       'Rueckweg: sudo opennexus ssh kex classic-on'
has   "Zusammenfassung SSH nennt den Kex-Zustand" 'SSH_STATE="gehaertet: Kex \$SSH_KEX \[\$SSH_KEX_TXT\]'
has   "Option --check-only"                     '--check-only\) CHECK_ONLY=1'
has   "--check-only endet nach den Voraussetzungen" '^if \[ "\$CHECK_ONLY" = 1 \]; then'
has   "sshkex.sh wird installiert"              'lib/sshkex\.sh" /usr/local/lib/opennexus/sshkex\.sh'
has   "Option --no-ssh-hardening"               '--no-ssh-hardening\) SSH_HARDEN=0'
has   "Option --ssh-keep-password"              '--ssh-keep-password\) SSH_KEEP_PASSWORD=1'
hasnt "kein Debian-Caddy-Rueckfall im Hinweis"  'p-edge laeuft mit Debians Caddy'
# sshd-Abschnitt als Funktionsprobe: Drop-in-Inhalt mit/ohne authorized_keys (ssh -Q wird gegen den echten OpenSSH gelesen)
if command -v ssh >/dev/null 2>&1 && command -v ssh-keygen >/dev/null 2>&1; then
  SH="$T/ssh-home"; mkdir -p "$SH/.ssh"
  ssh-keygen -q -t ed25519 -N '' -f "$SH/id" && cp "$SH/id.pub" "$SH/.ssh/authorized_keys"
  # sshsec <HOME> [Vorbelegung...]: Ausgabe von write_file (Pfad + Inhalt) des sshd-Abschnitts; getent/Benutzer werden ersetzt
  sshsec() {
    local h="$1"; shift
    (
      DRY_RUN=1; SSH_HARDEN=1; SSH_KEEP_PASSWORD=0; SSH_DISABLE_PASSWORD=0; SSH_DROPIN="$T/dropin.conf"; SSH_PW_DROPIN="$T/pw.conf"; SSH_KEX_DROPIN="$T/kex.conf"; SSH_CLASSIC_KEX=0; SUDO_USER_NAME=""
      REPO_DIR="$HERE/../.."; FAKE_HOME="$h"
      for kv in "$@"; do eval "$kv"; done
      step() { :; }; note() { :; }; have() { command -v "$1" >/dev/null 2>&1; }
      getent() { echo "root:x:0:0::$FAKE_HOME:/bin/sh"; }
      write_file() { echo "### $1"; cat; }
      eval "$(sed -n '/^SSH_STATE="nicht angefasst/,/^fi$/p' "$HS")"
      echo "STATE: $SSH_STATE"
    )
  }
  rm -f "$T/dropin.conf" "$T/pw.conf"
  OUTD="$(sshsec "$SH" 2>&1)"
  if grep -q '^KexAlgorithms mlkem768x25519-sha256' <<<"$OUTD" && ! grep -qE 'KexAlgorithms.*curve25519|ecdh|diffie' <<<"$OUTD"; then ok "Drop-in: nur PQ-Hybrid-Kex"; else fail "Drop-in Kex: $OUTD"; fi
  grep -qE 'PasswordAuthentication|KbdInteractiveAuthentication|pw\.conf' <<<"$OUTD" && fail "Standard: nirgends PasswordAuthentication/01-Drop-in: $OUTD" || ok "Standard (auch mit authorized_keys): Passwort-Anmeldung unveraendert"
  grep -q 'Passwort-Anmeldung: AN' <<<"$OUTD" && ok "Zusammenfassung: Passwort-Anmeldung AN" || fail "Zusammenfassung ohne AN: $OUTD"
  OUTK="$(sshsec "$SH" SSH_DISABLE_PASSWORD=1 2>&1)"
  grep -q '^### '"$T"'/pw.conf' <<<"$OUTK" && grep -q '^PasswordAuthentication no' <<<"$OUTK" && ok "--ssh-disable-password mit authorized_keys: 01-Drop-in mit PasswordAuthentication no" || fail "disable mit Schluessel: $OUTK"
  grep -q '^KbdInteractiveAuthentication no' <<<"$OUTK" && grep -q 'Passwort-Anmeldung: AUS' <<<"$OUTK" && ok "Zusammenfassung: Passwort-Anmeldung AUS" || fail "Zusammenfassung ohne AUS: $OUTK"
  # PasswordAuthentication darf nur im 01-Block stehen, nie im 00-Block
  if awk '/^### .*dropin.conf/{f=1;next} /^### /{f=0} f&&/PasswordAuthentication/{bad=1} END{exit !bad}' <<<"$OUTK"; then fail "00-Drop-in enthaelt PasswordAuthentication"; else ok "00-Drop-in ohne PasswordAuthentication"; fi
  mkdir -p "$T/nohome"
  OUTN="$(sshsec "$T/nohome" SSH_DISABLE_PASSWORD=1 2>&1)"
  grep -q 'PasswordAuthentication' <<<"$OUTN" && fail "--ssh-disable-password ohne authorized_keys darf nichts schreiben: $OUTN" || ok "--ssh-disable-password ohne authorized_keys: nicht geschrieben (kein Aussperren)"
  grep -q 'Passwort-Anmeldung: AN' <<<"$OUTN" && ok "ohne Schluessel: Zusammenfassung AN" || fail "ohne Schluessel Zusammenfassung: $OUTN"
  # Migration: altes 00-Drop-in mit PasswordAuthentication no -> 01-Drop-in, auch ohne Flag und ohne Schluessel
  printf 'KexAlgorithms x\nPasswordAuthentication no\nKbdInteractiveAuthentication no\n' >"$T/dropin.conf"
  OUTM="$(sshsec "$T/nohome" 2>&1)"
  grep -q '^### '"$T"'/pw.conf' <<<"$OUTM" && grep -q '^PasswordAuthentication no' <<<"$OUTM" && grep -q 'Passwort-Anmeldung: AUS' <<<"$OUTM" && ok "Migration: altes PasswordAuthentication no bleibt (01-Drop-in geschrieben)" || fail "Migration: $OUTM"
  if awk '/^### .*dropin.conf/{f=1;next} /^### /{f=0} f&&/PasswordAuthentication/{bad=1} END{exit !bad}' <<<"$OUTM"; then fail "Migration: neues 00-Drop-in enthaelt noch PasswordAuthentication"; else ok "Migration: neues 00-Drop-in ohne PasswordAuthentication"; fi
  rm -f "$T/dropin.conf"
  # Kex-Opt-in: Standard schreibt KEIN Kex-Drop-in; --ssh-classic-kex schreibt es (PQ zuerst, curve25519 dahinter); ein vorhandenes bleibt
  rm -f "$T/kex.conf"
  OUTX="$(sshsec "$SH" 2>&1)"
  grep -q 'kex\.conf' <<<"$OUTX" && fail "Standard schreibt ein Kex-Drop-in: $OUTX" || ok "Standard: kein klassischer Kex (kein Kex-Drop-in)"
  grep -q 'nur PQ' <<<"$OUTX" && ok "Zusammenfassung: Kex nur PQ" || fail "Zusammenfassung Kex nur PQ: $OUTX"
  OUTC="$(sshsec "$SH" SSH_CLASSIC_KEX=1 2>&1)"
  grep -q '^### '"$T"'/kex.conf' <<<"$OUTC" && grep -qE '^KexAlgorithms mlkem768x25519-sha256,.*curve25519-sha256,curve25519-sha256@libssh.org$' <<<"$OUTC" && ok "--ssh-classic-kex: Drop-in mit PQ zuerst, dann curve25519" || fail "--ssh-classic-kex: $OUTC"
  grep -q 'klassisch erlaubt' <<<"$OUTC" && ok "Zusammenfassung: klassischer Kex erlaubt" || fail "Zusammenfassung klassisch: $OUTC"
  grep -q '^KexAlgorithms +' <<<"$OUTC" && fail "Kex-Drop-in darf kein '+' nutzen (sshd nimmt den ersten Treffer)" || ok "Kex-Drop-in ohne '+' (sshd: erster Treffer gewinnt)"
  printf 'KexAlgorithms handgepflegt\n' >"$T/kex.conf"
  OUTP="$(sshsec "$SH" 2>&1)"
  grep -q 'kex\.conf' <<<"$OUTP" && fail "vorhandenes Kex-Drop-in wird ueberschrieben/entfernt: $OUTP" || ok "vorhandenes Kex-Drop-in bleibt ohne Flag unberuehrt"
  grep -q 'klassisch erlaubt' <<<"$OUTP" && ok "vorhanden: Zusammenfassung klassisch erlaubt" || fail "vorhanden: $OUTP"
  [ "$(cat "$T/kex.conf")" = 'KexAlgorithms handgepflegt' ] && ok "vorhandenes Drop-in unveraendert (Datei)" || fail "Drop-in veraendert"
  rm -f "$T/kex.conf"
  # WARNUNG, wenn der Host heute klassischen Kex zulaesst und noch kein 00-Drop-in existiert
  printf '#!/bin/sh\necho "kexalgorithms curve25519-sha256,mlkem768x25519-sha256,diffie-hellman-group14-sha256"\n' >"$T/fake-sshd"; chmod +x "$T/fake-sshd"
  rm -f "$T/dropin.conf"
  OUTW="$(sshsec "$SH" SSHKEX_SSHD="$T/fake-sshd" 2>&1)"
  grep -q 'ACHTUNG: Clients ohne PQ-Kex' <<<"$OUTW" && ok "Zusammenfassung SSH: Hinweis auf ausgesperrte Clients" || fail "SSH-Zusammenfassung ohne Hinweis: $OUTW"
  OUTW2="$(cd "$T" && (
    DRY_RUN=1; SSH_HARDEN=1; SSH_KEEP_PASSWORD=0; SSH_DISABLE_PASSWORD=0; SSH_DROPIN="$T/dropin.conf"; SSH_PW_DROPIN="$T/pw.conf"; SSH_KEX_DROPIN="$T/kex.conf"; SSH_CLASSIC_KEX=0; SUDO_USER_NAME=""
    REPO_DIR="$HERE/../.."; FAKE_HOME="$SH"; SSHKEX_SSHD="$T/fake-sshd"; export SSHKEX_SSHD
    step() { :; }; note() { echo "NOTE: $*"; }; have() { command -v "$1" >/dev/null 2>&1; }
    getent() { echo "root:x:0:0::$FAKE_HOME:/bin/sh"; }; write_file() { echo "### $1"; cat >/dev/null; }
    eval "$(sed -n '/^SSH_STATE="nicht angefasst/,/^fi$/p' "$HS")"
  ) 2>&1)"
  grep -q 'WARNUNG: Clients ohne PQ-Kex verbinden sich danach NICHT mehr - z. B. Windows' <<<"$OUTW2" && grep -q 'opennexus ssh kex classic-on' <<<"$OUTW2" && ok "WARNUNG vor der ersten PQ-Einschraenkung (klassischer Kex aktiv)" || fail "WARNUNG fehlt: $OUTW2"
  : >"$T/dropin.conf"
  OUTW3="$(cd "$T" && (
    DRY_RUN=1; SSH_HARDEN=1; SSH_KEEP_PASSWORD=0; SSH_DISABLE_PASSWORD=0; SSH_DROPIN="$T/dropin.conf"; SSH_PW_DROPIN="$T/pw.conf"; SSH_KEX_DROPIN="$T/kex.conf"; SSH_CLASSIC_KEX=0; SUDO_USER_NAME=""
    REPO_DIR="$HERE/../.."; FAKE_HOME="$SH"; SSHKEX_SSHD="$T/fake-sshd"; export SSHKEX_SSHD
    step() { :; }; note() { echo "NOTE: $*"; }; have() { command -v "$1" >/dev/null 2>&1; }
    getent() { echo "root:x:0:0::$FAKE_HOME:/bin/sh"; }; write_file() { echo "### $1"; cat >/dev/null; }
    eval "$(sed -n '/^SSH_STATE="nicht angefasst/,/^fi$/p' "$HS")"
  ) 2>&1)"
  grep -q 'WARNUNG: Clients ohne PQ-Kex' <<<"$OUTW3" && fail "WARNUNG darf nur bei der ERSTEN Einschraenkung kommen" || ok "keine WARNUNG, wenn das 00-Drop-in schon existiert"
  rm -f "$T/dropin.conf" "$T/kex.conf"
else ok "(ssh/ssh-keygen fehlt: Funktionsprobe des Drop-ins uebersprungen)"; fi
if [ -n "${D:-}" ] && grep -q 'Incus aus Debian' <<<"$D"; then
  grep -q 'cloudflared: entfaellt' <<<"$D" && ok "Standard-Trockenlauf: kein cloudflared" || fail "Standard-Trockenlauf: cloudflared nicht uebersprungen"
  grep -qE 'pkg\.cloudflare\.com|apt-get install .*cloudflared|useradd .*cloudflared' <<<"$D" && fail "Standard-Trockenlauf beruehrt cloudflared" || ok "Standard-Trockenlauf: keine Cloudflare-Quelle, kein Paket, kein Benutzer"
fi

echo "== BC-30: Kernelmodule sperren (modprobe.d, install <modul> /bin/false)"
has   "Datei /etc/modprobe.d/opennexus-blocklist.conf"  'write_file /etc/modprobe\.d/opennexus-blocklist\.conf 0644 root:root'
has   "install statt nur blacklist"                    "printf 'install %s /bin/false"
hasnt "kein blacklist-Eintrag (haelt nur Aliase auf)"  "printf '[^']*blacklist"
if grep -q 'modprobe.d/opennexus-blocklist.conf' "$HERE/../host-uninstall.sh"; then ok "host-uninstall.sh entfernt die Sperrdatei"; else fail "host-uninstall.sh entfernt die Sperrdatei nicht"; fi
if grep -qE '^  if have update-initramfs; then run update-initramfs -u; fi' "$HERE/../host-uninstall.sh"; then ok "host-uninstall.sh baut die Initramfs nach dem Entfernen neu"; else fail "host-uninstall.sh: kein update-initramfs nach dem Entfernen der Sperrdatei"; fi
if grep -q '^SSH_DROPIN=/etc/ssh/sshd_config.d/00-opennexus-hardening.conf' "$HERE/../host-uninstall.sh" && grep -q 'run rm -f "$SSH_DROPIN"' "$HERE/../host-uninstall.sh"; then ok "host-uninstall.sh entfernt das sshd-Drop-in (HP-06)"; else fail "host-uninstall.sh entfernt das sshd-Drop-in nicht"; fi
if grep -q '^SSH_KEX_DROPIN=/etc/ssh/sshd_config.d/00-opennexus-classic-kex.conf' "$HERE/../host-uninstall.sh" && grep -q 'run rm -f "$SSH_DROPIN" "$SSH_PW_DROPIN" "$SSH_KEX_DROPIN"' "$HERE/../host-uninstall.sh"; then ok "host-uninstall.sh entfernt das Kex-Drop-in"; else fail "host-uninstall.sh entfernt das Kex-Drop-in nicht"; fi
grep -q 'klassischer Kex ist erlaubt' "$HERE/../opennexus-status.sh" && ok "opennexus-status: zeigt erlaubten klassischen Kex (Warnung)" || fail "opennexus-status ohne Kex-Pruefung"
grep -q 'warn "$(tr_ .SSH: klassischer Kex' "$HERE/../opennexus-status.sh" && ok "opennexus-status: klassischer Kex ist WARN, nicht FAIL" || fail "opennexus-status: Kex-Pruefung nicht als warn"
kload() {
  eval "$(sed -n '/^KMOD_LIST=/p;/^KMOD_EXC_FILE=/p;/^CRYPTTAB=/p' "$HS" | sed 's#\$REPO_DIR#'"$REPO_DIR_T"'#')"
  have() { command -v "$1" >/dev/null 2>&1; }
  for f in kmod_group af_alg_in_use kmod_exceptions kmod_block_list kmod_block_conf kmod_exceptions_conf; do eval "$(fn "$f")"; done
  ALLOW_VSOCK=${ALLOW_VSOCK:-0}; FORCE_AF_ALG=${FORCE_AF_ALG:-0}
  CRYPTTAB="$T/crypttab-none"; LSBLK="$T/no-lsblk"; DMSETUP="$T/no-dmsetup"
}
REPO_DIR_T="$(cd "$HERE/../.." && pwd)"
LIST="$REPO_DIR_T/components/nexusd/internal/modblock/blocklist.txt"
[ -r "$LIST" ] && ok "Sperrliste: eine Datei (modblock/blocklist.txt)" || fail "Sperrliste fehlt: $LIST"
hasnt "host-setup.sh fuehrt keine eigene Modulliste mehr" '^KMOD_BLOCK[A-Z_]*=\('
has   "host-setup.sh liest die gemeinsame Liste"        'internal/modblock/blocklist\.txt'
KC="$( (kload; kmod_block_conf) )"
mods="$(sed -n 's/^install \([a-z0-9_]*\) \/bin\/false$/\1/p' <<<"$KC")"
bad="$(grep -vE '^(#.*|install [a-z0-9_]+ /bin/false)$' <<<"$KC" || true)"
[ -z "$bad" ] && ok "jede Zeile ist Kommentar oder 'install <modul> /bin/false'" || fail "unerwartete Zeilen: $bad"
[ -z "$(sort <<<"$mods" | uniq -d)" ] && ok "kein Modul doppelt" || fail "doppelt: $(sort <<<"$mods" | uniq -d)"
# die Datei und die Liste in der Sperrdatei stimmen ueberein (Standardlauf: ohne Ausnahme sind es ALLE Module der Liste)
listed="$(grep -vE '^\s*(#|$|\[)' "$LIST" | sort)"
[ "$listed" = "$(sort <<<"$mods")" ] && ok "Standardlauf: die Sperrdatei enthaelt genau alle Module der Liste ($(wc -l <<<"$listed"))" || fail "Sperrdatei weicht von blocklist.txt ab"
for m in af_alg algif_hash algif_skcipher algif_aead algif_rng vsock vsock_diag vsock_loopback hv_sock vhost_vsock vmw_vsock_virtio_transport vmw_vsock_vmci_transport vmw_vsock_virtio_transport_common rds rds_tcp tipc sctp dccp x25 appletalk ax25 netrom rose ipx llc2 can can_raw atm phonet ieee802154 caif nfc kcm smc rxrpc qrtr mctp pppoe l2tp_core bluetooth wireguard; do
  grep -qx "$m" <<<"$mods" && ok "gesperrt: $m" || fail "nicht gesperrt: $m"
done
# was Incus, nftables, Bruecke, overlay, btrfs/zfs, veth, tun, Mail und DNS brauchen, darf NIE auf der Liste stehen
for m in llc stp bridge br_netfilter veth tun tap overlay btrfs zfs vxlan ip_tables ip6_tables nf_tables nf_conntrack nf_nat nfnetlink nft_ct nft_nat nft_masq nft_counter xt_conntrack xt_MASQUERADE xt_tcpudp xt_nat \
  macvlan ipvlan dummy bonding 8021q af_packet af_unix af_key xfrm_user fuse loop dm_mod ppp_generic ext4 xfs vfat nfs nfsd cifs 9p virtio_net vhost_net kvm udp_diag tcp_diag inet_diag unix_diag netlink_diag raw_diag packet_diag; do
  grep -qx "$m" <<<"$mods" && fail "darf nicht gesperrt sein: $m" || ok "bleibt erlaubt: $m"
done
# BC-40: vsock wird IMMER gesperrt, auch auf einem Host, der es nutzt (geladenes Modul, virtio-vsock-Geraet): keine Erkennung, keine Ausnahme ohne Flag
mkdir -p "$T/vs/virtio/devices/virtio0"; printf '0x0013\n' >"$T/vs/virtio/devices/virtio0/device"
printf 'vsock 69632 2 - Live 0x0\n' >"$T/procmods"
hasnt "keine Erkennung 'vsock wird genutzt' mehr (BC-40)" 'vsock_in_use'
[ "$( (kload; PROC_MODULES="$T/procmods" SYS_BUS="$T/vs"; kmod_block_conf) )" = "$KC" ] && ok "vsock-Host (Modul geladen, Geraet da): Sperrdatei unveraendert, vsock gesperrt" || fail "vsock-Host: Sperrdatei weicht ab"
grep -qx 'install vsock /bin/false' <<<"$KC" && ok "vsock gesperrt (Standard)" || fail "vsock nicht gesperrt"
# --allow-vsock: nur die vsock-Gruppe fehlt, alles andere bleibt; Ausnahme wird eingetragen
has   "Option --allow-vsock"                           '--allow-vsock\) ALLOW_VSOCK=1'
has   "Option --force-af-alg"                          '--force-af-alg\) FORCE_AF_ALG=1'
KA="$( (kload; ALLOW_VSOCK=1; kmod_block_conf) )"
grep -q 'vsock' <<<"$(grep '^install' <<<"$KA")" && fail "--allow-vsock: vsock-Modul trotzdem gesperrt" || ok "--allow-vsock: keine vsock-Module in der Sperrdatei"
grep -qx 'install af_alg /bin/false' <<<"$KA" && grep -qx 'install sctp /bin/false' <<<"$KA" && ok "--allow-vsock: der Rest bleibt gesperrt" || fail "--allow-vsock: der Rest fehlt"
EA="$( (kload; ALLOW_VSOCK=1; kmod_exceptions_conf) )"
[ "$(grep -vE '^\s*(#|$)' <<<"$EA")" = "vsock" ] && ok "--allow-vsock: Ausnahme 'vsock' steht in kmod-exceptions" || fail "--allow-vsock: Ausnahmedatei: $EA"
E0="$( (kload; kmod_exceptions_conf) )"
[ -z "$(grep -vE '^\s*(#|$)' <<<"$E0")" ] && ok "Standard: keine Ausnahme eingetragen" || fail "Standard: unerwartete Ausnahme: $E0"
has   "Ausnahmedatei wird geschrieben"                 'write_file "\$KMOD_EXC_FILE" 0644 root:root'
# BC-43: Host mit verschluesselter Platte (crypttab / lsblk crypt / dmsetup) -> af_alg wird NICHT gesperrt, ausser --force-af-alg
printf '# nichts\n' >"$T/ct-empty"; printf 'cryptroot UUID=abc none luks\n' >"$T/ct-luks"
printf '#!/bin/sh\necho disk\necho crypt\n' >"$T/lsblk-crypt"; printf '#!/bin/sh\necho disk\n' >"$T/lsblk-plain"
printf '#!/bin/sh\necho "cryptroot (254, 0)"\n' >"$T/dm-crypt"; printf '#!/bin/sh\necho "No devices found"\n' >"$T/dm-none"
chmod +x "$T"/lsblk-* "$T"/dm-*
used() { (kload; CRYPTTAB="$1"; LSBLK="$2"; DMSETUP="$3"; af_alg_in_use) && echo ja || echo nein; }
[ "$(used "$T/ct-luks" "$T/lsblk-plain" "$T/dm-none")" = ja ]  && ok "BC-43: crypttab-Eintrag wird erkannt"    || fail "BC-43: crypttab nicht erkannt"
[ "$(used "$T/ct-empty" "$T/lsblk-crypt" "$T/dm-none")" = ja ] && ok "BC-43: lsblk TYPE crypt wird erkannt"    || fail "BC-43: lsblk nicht erkannt"
[ "$(used "$T/ct-empty" "$T/lsblk-plain" "$T/dm-crypt")" = ja ] && ok "BC-43: dmsetup crypt wird erkannt"     || fail "BC-43: dmsetup nicht erkannt"
[ "$(used "$T/ct-empty" "$T/lsblk-plain" "$T/dm-none")" = nein ] && ok "BC-43: Host ohne Verschluesselung: nicht erkannt" || fail "BC-43: Fehlalarm"
KL="$( (kload; CRYPTTAB="$T/ct-luks"; kmod_block_conf) )"
grep -q 'af_alg\|algif_' <<<"$(grep '^install' <<<"$KL")" && fail "BC-43: LUKS-Host: af_alg trotzdem gesperrt" || ok "BC-43: LUKS-Host: af_alg/algif_* nicht gesperrt (Warnung statt Sperre)"
grep -qx 'install vsock /bin/false' <<<"$KL" && grep -qx 'install sctp /bin/false' <<<"$KL" && ok "BC-43: LUKS-Host: vsock und der Rest bleiben gesperrt" || fail "BC-43: LUKS-Host: vsock/Rest fehlt"
[ "$(grep -vE '^\s*(#|$)' <<<"$( (kload; CRYPTTAB="$T/ct-luks"; kmod_exceptions_conf) )")" = af_alg ] && ok "BC-43: LUKS-Host: Ausnahme 'af_alg' eingetragen" || fail "BC-43: Ausnahme fehlt"
KF="$( (kload; CRYPTTAB="$T/ct-luks"; FORCE_AF_ALG=1; kmod_block_conf) )"
[ "$KF" = "$KC" ] && ok "BC-43: --force-af-alg sperrt trotzdem (gleiche Datei wie Standard)" || fail "BC-43: --force-af-alg wirkt nicht"
grep -q 'update-initramfs' "$HS" && ok "update-initramfs wird nach einer Aenderung ausgefuehrt" || fail "update-initramfs fehlt"
hasnt "update-initramfs nicht im Trockenlauf ausgefuehrt (nur 'run' im echten Lauf)" '^\s*update-initramfs'
has   "Neustart als Pflichtschritt genannt"            'NEUSTART des Hosts \(Pflichtschritt\)'
# idempotent: zweimal erzeugt = gleicher Inhalt
[ "$KC" = "$( (kload; kmod_block_conf) )" ] && ok "Inhalt deterministisch (idempotent)" || fail "Inhalt nicht deterministisch"
if [ -n "${D:-}" ] && grep -q 'Incus aus Debian' <<<"$D"; then
  grep -q 'wuerde schreiben: /etc/modprobe.d/opennexus-blocklist.conf\|unveraendert: /etc/modprobe.d/opennexus-blocklist.conf' <<<"$D" && ok "Trockenlauf zeigt die Sperrdatei" || fail "Trockenlauf zeigt die Sperrdatei nicht"
fi
if [ -n "${Z:-}" ] && ! grep -q FEHLER <<<"$Z"; then
  grep -q 'wuerde schreiben: /etc/modprobe.d/opennexus-blocklist.conf\|unveraendert: /etc/modprobe.d/opennexus-blocklist.conf' <<<"$Z" && ok "Opt-in-Trockenlauf zeigt die Sperrdatei" || fail "Opt-in-Trockenlauf zeigt die Sperrdatei nicht"
fi

echo "== Spike-Skripte (Wegwerf-VM): Schutz und Aufbau"
for f in oci-spike.sh incus-migration-rehearsal.sh oci-reduction-probe.sh oci-hostile-images.sh compose-spike.sh; do
  SP="$HERE/../spike/$f"
  bash -n "$SP" && ok "$f: bash -n" || fail "$f: bash -n"
  grep -q '^trap cleanup EXIT INT TERM' "$SP" && ok "$f: trap cleanup" || fail "$f: trap cleanup fehlt"
  grep -q '/etc/opennexus' "$SP" && ok "$f: verweigert bei /etc/opennexus" || fail "$f: Schutz /etc/opennexus fehlt"
  head -n 3 "$SP" | grep -q 'OpenNexus OS' && grep -q 'WEGWERF-VM' "$SP" && ok "$f: deutscher Kopf mit Wegwerf-VM-Hinweis" || fail "$f: Kopf"
  o="$(bash "$SP" 2>&1 || true)"; grep -q -- '--throwaway-vm' <<<"$o" && ok "$f: ohne --throwaway-vm Abbruch" || fail "$f: ohne --throwaway-vm: $o"
  # Ausnahme Test-Host mit VM-Snapshot: Echtdaten-Marke bleibt immer verweigert, Bestaetigung per Hostname im Terminal
  grep -q -- '--on-this-host-with-vm-snapshot) CONFIRMED=1; ONHOST=1' "$SP" && ok "$f: Schalter --on-this-host-with-vm-snapshot" || fail "$f: Schalter fehlt"
  grep -q 'for p in /var/lib/opennexus/real-data /etc/opennexus/production; do' "$SP" && ok "$f: Echtdaten-Marke immer verweigert" || fail "$f: Echtdaten-Schutz fehlt"
  grep -q '\[ -t 0 \] || die' "$SP" && grep -q 'hostname' "$SP" && ok "$f: Bestaetigung per Hostname im Terminal" || fail "$f: Hostname-Bestaetigung fehlt"
done
grep -q 'EXPECTED_CHANNEL=lts-7\.0' "$HERE/../spike/oci-spike.sh" && ok "oci-spike: Kanal lts-7.0" || fail "oci-spike: Kanal"
grep -q "instance_oci" "$HERE/../spike/oci-spike.sh" && ok "oci-spike: OCI ueber API-Erweiterungen" || fail "oci-spike: API-Erweiterungen"
for sec in a b c d e f; do grep -q "section $sec " "$HERE/../spike/oci-spike.sh" && ok "oci-spike: Abschnitt ($sec) in der Zusammenfassung" || fail "oci-spike: Abschnitt ($sec) fehlt"; done
grep -q 'host-setup.sh' "$HERE/../spike/incus-migration-rehearsal.sh" && grep -q 'zabbly_apt_preferences' "$HERE/../spike/incus-migration-rehearsal.sh" && ok "Probe nutzt die Logik von host-setup.sh" || fail "Probe nutzt host-setup.sh nicht"

HI="$HERE/../spike/oci-hostile-images.sh"
for c in symlinks setuid devices hardlinks traversal whiteout bomb; do grep -q "^#   $c  " "$HI" && ok "oci-hostile: Fall $c dokumentiert" || fail "oci-hostile: Fall $c fehlt"; done
grep -q 'ZUSAMMENFASSUNG (bitte zurueckmelden)' "$HI" && ok "oci-hostile: Zusammenfassungsblock" || fail "oci-hostile: Zusammenfassung"
grep -q 'kill "\$SERVER_PID"' "$HI" && grep -q 'incus image delete' "$HI" && grep -q 'incus remote remove' "$HI" && ok "oci-hostile: Cleanup (Server, Images, Remote)" || fail "oci-hostile: Cleanup"
grep -q '127\.0\.0\.1' "$HERE/../spike/oci_hostile.py" && ! grep -q '0\.0\.0\.0' "$HERE/../spike/oci_hostile.py" && ok "oci_hostile.py: Registry nur auf 127.0.0.1" || fail "oci_hostile.py: Bindung"
bash "$HI" --selftest >/dev/null 2>&1 && ok "oci-hostile: --selftest (Images, Registry, TLS, ELF)" || fail "oci-hostile: --selftest"
bash "$HERE/../spike/oci-reduction-probe.sh" --selftest-elf >/dev/null 2>&1 && ok "oci-reduction-probe: --selftest-elf" || fail "oci-reduction-probe: --selftest-elf"
RP="$HERE/../spike/oci-reduction-probe.sh"
# Nachpruefung der Messungen: M6-Felder, M9, F2, --lxc-debug bleiben erhalten
for pat in '^m6\(\)' '^m9\(\)' '^f2\(\)' '--lxc-debug\) LXCDEBUG=1' 'proc/1/fd' 'map_files' 'F2 \(Freigabebedingung' 'NoNewPrivs=' 'Seccomp=' 'id=\['; do
  grep -qE -- "$pat" "$RP" && ok "oci-reduction-probe: $pat" || fail "oci-reduction-probe: Muster fehlt: $pat"
done
# das Seccomp-Profil der Probe ist eine Kopie des Golden-Files von nexusd (gleiche Regeln, ohne Kopf und Incus-Standardzeile)
GOLD="$HERE/../../components/nexusd/internal/backend/incus/testdata/raw_seccomp.golden"
if [ -f "$GOLD" ]; then
  if [ "$(sed -n "/^read -r -d '' SECCOMP <<'SECCOMP_END'/,/^SECCOMP_END/p" "$RP" | sed '1d;$d')" = "$(sed '1,2d;$d' "$GOLD")" ]; then ok "oci-reduction-probe: Seccomp-Profil = raw_seccomp.golden"; else fail "oci-reduction-probe: Seccomp-Profil weicht von raw_seccomp.golden ab"; fi
fi
for pat in 'CapInh\|CapPrm\|CapEff\|CapBnd\|CapAmb' 'm1_verdict' '--images' 'V7-s6' 'V7-static' 'oci.entrypoint' 'ghcr.io/linuxserver' 'docker.io/library/busybox' 'not supported on compat arch' 'max_user_namespaces 2>&1' 'M5: Pull per Tag' 'RTM_NEWLINK\|rta(18' 'seccomp|init|execute)'; do
  grep -q -- "$pat" "$RP" && ok "oci-reduction-probe: enthaelt $pat" || fail "oci-reduction-probe: $pat fehlt"
done
# M1-Urteil: Verhalten von m1_verdict mit erfundenen Prozesszeilen
eval "$(sed -n '/^KEEP_MASK=/p' "$RP")"; eval "$(awk '/^m1_verdict\(\)/{p=1} p{print} p&&/^}/{exit}' "$RP")"
GOODL='1 postgres /usr/bin/python3 CapInh:0000000000000000 CapPrm:00000000a00405fb CapEff:00000000a00405fb CapBnd:00000000a00405fb CapAmb:0000000000000000 '
BADL='7 s6-svscan /bin/s6-svscan CapInh:0000000000000000 CapPrm:000001ffffffffff CapEff:000001ffffffffff CapBnd:00000000a00405fb CapAmb:0000000000000000 '
INHL='9 x /bin/x CapInh:00000000a00405fb CapPrm:0000000000000000 CapEff:0000000000000000 CapBnd:00000000a00405fb CapAmb:0000000000000000 '
v="$(m1_verdict <<<"$GOODL")"; grep -q 'alle 1 Prozesse' <<<"$v" && ok "m1_verdict: Prozess innerhalb der Grenze" || fail "m1_verdict gut: $v"
v="$(m1_verdict <<<"$GOODL"$'\n'"$BADL")"; grep -q 'AUSSERHALB' <<<"$v" && grep -q '\[7 s6-svscan' <<<"$v" && ok "m1_verdict: Prozess mit voller Menge wird genannt" || fail "m1_verdict schlecht: $v"
v="$(m1_verdict <<<"$INHL")"; grep -q 'AUSSERHALB' <<<"$v" && ok "m1_verdict: gefuellte CapInh ist ein Verstoss" || fail "m1_verdict Inh: $v"
grep -q 'int 0x80' "$HERE/../spike/oci-reduction-probe.sh" && grep -q 'elf_tests "\$name"' "$HERE/../spike/oci-reduction-probe.sh" && ok "oci-reduction-probe: 32-Bit-Nachweis (BC-21) eingebunden" || fail "oci-reduction-probe: BC-21"

# ADR-0030 Phase 0: ein Lauf, alle Fragen, Aufraeumen auch bei Fehlern, keine Zugangsdaten, Pin statt ssh-keyscan
CS="$HERE/../spike/compose-spike.sh"
bash "$CS" --selftest >/dev/null 2>&1 && ok "compose-spike: --selftest" || fail "compose-spike: --selftest"
grep -q 'ZUSAMMENFASSUNG (bitte zurueckmelden)' "$CS" && ok "compose-spike: Zusammenfassungsblock" || fail "compose-spike: Zusammenfassung"
for sec in N A B C D E F; do grep -q "\[$sec\] " "$CS" && ok "compose-spike: Abschnitt [$sec] in der Zusammenfassung" || fail "compose-spike: Abschnitt [$sec] fehlt"; done
for pat in 'incus delete -f' 'incus network delete' 'incus storage volume delete' 'incus remote remove' 'incus image delete' 'kill "\$SERVER_PID"' 'rm -rf "\$WORK"'; do
  grep -q -- "$pat" "$CS" && ok "compose-spike: Cleanup $pat" || fail "compose-spike: Cleanup fehlt: $pat"
done
grep -q 'StrictHostKeyChecking=yes' "$CS" && ! grep -v '^ *#' "$CS" | grep -q 'StrictHostKeyChecking=accept-new\|StrictHostKeyChecking=no' && ok "compose-spike: Host-Key gepinnt (kein accept-new/no)" || fail "compose-spike: Host-Key-Pinning"
grep -q "GH_FP='SHA256:+DiY3wvvV6TuJJhbpZisF/zLDA0zPMSvHdkr4UvCOqU'" "$CS" && ok "compose-spike: Fingerabdruck github.com wie ADR-0030" || fail "compose-spike: Fingerabdruck github.com"
grep -q '^BK_SHA256=[0-9a-f]\{64\}$' "$CS" && ok "compose-spike: BuildKit mit fester Pruefsumme" || fail "compose-spike: BuildKit-Pruefsumme"
grep -q 'security.nesting=false' "$CS" && ! grep -q 'security.nesting=true\|security.privileged=true' "$CS" && ok "compose-spike: kein Nesting, nicht privilegiert" || fail "compose-spike: Nesting/privilegiert"
grep -q 'ipv4.nat=false' "$CS" && grep -q 'host-record' "$HERE/../spike/compose_spike.py" && ok "compose-spike: Stack-Netz ohne NAT mit host-record" || fail "compose-spike: Stack-Netz"
! grep -Eq 'GITHUB_TOKEN|ghp_|gh auth|x-access-token' "$CS" && ok "compose-spike: keine Zugangsdaten" || fail "compose-spike: Zugangsdaten im Skript"
# V7-Werte gleich wie in der Reduktionsprobe (cap.keep) und raw.seccomp aus dem Golden-File von nexusd
[ "$(sed -n "s/^RAW_KEEP='\(.*\)'$/\1/p" "$CS")" = "$(sed -n "s/^RAW_KEEP='\(.*\)'$/\1/p" "$RP")" ] && ok "compose-spike: lxc.cap.keep = Reduktionsprobe" || fail "compose-spike: lxc.cap.keep weicht ab"
grep -q 'raw_seccomp.golden' "$CS" && ok "compose-spike: raw.seccomp aus raw_seccomp.golden" || fail "compose-spike: raw.seccomp-Quelle"

echo "== Image-Volume (BC-06: ohne storage.images_volume mit Quota kann nexusd kein Image laden)"
has   "Option --images-volume-size"            '--images-volume-size\) IMAGES_VOLUME_GB='
has   "Volume wird angelegt (mit Quota)"       'incus storage volume create "\$POOL_NAME" "\$IMAGES_VOLUME_NAME" size='
has   "Schluessel wird gesetzt"                'incus config set storage\.images_volume "\$POOL_NAME/\$IMAGES_VOLUME_NAME"'
has   "Quota nachtraeglich setzen"             'incus storage volume set "\$POOL_NAME" "\$IMAGES_VOLUME_NAME" size='
hasnt "nie schrumpfen/loeschen im Setup"       'incus storage volume delete|incus image delete'
has   "Zusammenfassung Image-Volume"           'Image-Volume: \$IMG_VOL_INFO'
grep -q 'Container-Images koennen nicht geladen werden' "$HERE/../opennexus-status.sh" && grep -q 'storage\\.images_volume' "$HERE/../opennexus-status.sh" && ok "opennexus-status: prueft storage.images_volume (rot ohne Quota)" || fail "opennexus-status ohne Image-Volume-Pruefung"
grep -q 'storage volume delete "\$POOL_NAME" opennexus-images' "$HERE/../host-uninstall.sh" && grep -q 'config unset storage.images_volume' "$HERE/../host-uninstall.sh" && ok "host-uninstall: Volume und Schluessel nur im --purge-data-Zweig" || fail "host-uninstall ohne Image-Volume"
eval "$(sed -n '/^size_gib()/,/^}/p' "$HS")"
chk_sz() { local got; got="$(size_gib "$1")"; if [ "$got" = "$2" ]; then ok "size_gib $1 = $2"; else fail "size_gib $1 = $got (erwartet $2)"; fi; }
chk_sz 15GiB 15; chk_sz 10GB 10; chk_sz 2048MiB 2; chk_sz 1TiB 1024; chk_sz "" 0; chk_sz 0B 0; chk_sz 16106127360 15
if [ "$(id -u)" != 0 ] && [ -z "${HS_IMG_DRY:-}" ] && ! unshare -Ur true 2>/dev/null; then ok "(keine User-Namespace: Optionsproben uebersprungen)"; else
  IV="$(bash -c 'sed -n "/^IMAGES_VOLUME_GB=/p" "$1"' _ "$HS")"
  [ -n "$IV" ] && ok "Standard: auto" || fail "Standardwert fehlt"
  case "$(bash "$HS" --images-volume-size abc 2>&1)" in *"als root"*|*"muss eine Zahl"*) ok "--images-volume-size abc: abgelehnt" ;; *) fail "--images-volume-size abc" ;; esac
fi

echo "== ADR-0030 P1b: Registry fuer gebaute Images (certs.d, Plattform-Images)"
has   "Port Standard 5810"                      '^STACK_REGISTRY_PORT=5810'
has   "Option --stack-fetch-image"              '--stack-fetch-image\) STACK_FETCH_IMAGE='
has   "Option --stack-build-image"              '--stack-build-image\) STACK_BUILD_IMAGE='
has   "Option --stack-registry-port"            '--stack-registry-port\) STACK_REGISTRY_PORT='
has   "Images nur mit Digest"                   '_stack_img_re=.*@sha256:\[0-9a-f\]\{64\}'
has   "certs.d fuer Incus/containers"           '/etc/containers/certs\.d /etc/docker/certs\.d'
has   "ca.crt ist ein Symlink in den Zustand"   'ln -sfn "\$REGISTRY_CA" "\$_certs/127\.0\.0\.1:\$STACK_REGISTRY_PORT/ca\.crt"'
has   "Ziel liegt in nexusds Zustandsverzeichnis" '^REGISTRY_CA="\$STATE_DIR/nexusd/registry/tls/ca\.crt"'
has   "nexusd bekommt das Build-Image"          'NEXUSD_EXTRA --stack-fetch-image'
has   "Registry-Adresse nur Loopback"           '--stack-registry-listen 127\.0\.0\.1:\$STACK_REGISTRY_PORT'
echo "== Rueckwaertsprobe: Trockenlauf bricht ohne root sauber ab"
# Standard-Plattform-Images der Stacks: per Digest, passend zur eigenen Formatpruefung, nur bei Zabbly gesetzt
eval "$(grep -E '^(STACK_FETCH_IMAGE_DEFAULT|STACK_BUILD_IMAGE_DEFAULT)=' "$HS")"
eval "$(grep -E "^_stack_img_re=" "$HS")"
for v in "$STACK_FETCH_IMAGE_DEFAULT" "$STACK_BUILD_IMAGE_DEFAULT"; do
  if [[ "$v" =~ $_stack_img_re ]]; then ok "Stack-Standard-Image mit Digest: ${v%%@*}"; else fail "Stack-Standard-Image ohne gueltigen Digest: $v"; fi
done
if grep -q 'if \[ "\$INCUS_SOURCE" = zabbly \]; then   # OCI vorhanden' "$HS"; then ok "Stack-Standard-Images nur bei Zabbly"; else fail "Stack-Standard-Images: Zabbly-Bedingung fehlt"; fi
out="$(bash "$HS" --dry-run 2>&1 || true)"
if [ "$(id -u)" = 0 ]; then ok "(als root: Trockenlauf-Probe uebersprungen)"; elif grep -q 'als root ausfuehren' <<<"$out"; then ok "ohne root: klare Meldung"; else fail "ohne root: $out"; fi

echo
if [ "$FAIL" = 0 ]; then echo "ALLE $N PRUEFUNGEN GRUEN"; else echo "$FAIL von $N FEHLGESCHLAGEN"; exit 1; fi
