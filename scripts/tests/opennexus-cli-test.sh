#!/usr/bin/env bash
# Tests fuer scripts/opennexus.sh und scripts/opennexus.bash-completion: ohne root, ohne systemd, ohne Incus (Trockenlauf + Funktionen).
#   bash scripts/tests/opennexus-cli-test.sh
set -uo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
CLI="$HERE/../opennexus.sh"
FAIL=0; N=0
ok()   { N=$((N + 1)); printf '  ok   %s\n' "$1"; }
fail() { N=$((N + 1)); FAIL=$((FAIL + 1)); printf '  FAIL %s\n' "$1"; }
expect_out() { # name, muster, befehl...
  local name="$1" pat="$2"; shift 2
  local out; out="$("$@" 2>&1)"
  if grep -Eq -- "$pat" <<<"$out"; then ok "$name"; else fail "$name (Ausgabe: ${out:0:300})"; fi
}
expect_fail() { # name, befehl...
  local name="$1"; shift
  if "$@" >/dev/null 2>&1; then fail "$name (sollte scheitern)"; else ok "$name"; fi
}

TMP="$(mktemp -d)"; trap 'rm -rf "$TMP"' EXIT
export OPENNEXUS_ENV="$TMP/none.env" OPENNEXUS_LIBEXEC="$TMP/libexec" OPENNEXUS_STATE_DIR=/var/lib/x OPENNEXUS_APPROVERS=/etc/x/approvers.json OPENNEXUS_LOGIN_ORIGIN=https://panel.example.com
mkdir -p "$TMP/libexec"

echo "== Aufrufe (Trockenlauf)"
expect_out "logs nexusd"        'journalctl -u nexusd -n 200'  bash "$CLI" --dry-run logs nexusd
expect_out "logs -f relay"      'journalctl -u nexus-relay .* -f' bash "$CLI" --dry-run logs relay -f
expect_out "logs cell"          'incus exec p-edge -- journalctl' bash "$CLI" --dry-run logs cell p-edge
expect_out "logs panel"         'incus exec p-panel -- journalctl -u opennexus-worker' bash "$CLI" --dry-run logs panel
expect_fail "logs cell mit Semikolon" bash "$CLI" --dry-run logs cell 'a;rm -rf /'
expect_fail "logs -n nicht numerisch"  bash "$CLI" --dry-run logs nexusd -n abc
expect_out "restart panel"      'systemctl restart php8.4-fpm opennexus-worker' bash "$CLI" --dry-run restart panel
expect_fail "restart unbekannt" bash "$CLI" --dry-run restart foo
expect_out "approver add Pfade" 'approver add --approvers /etc/x/approvers.json --state-dir /var/lib/x --login-origin https://panel.example.com --name N' bash "$CLI" --dry-run approver add --name N
expect_out "images approve Pfade" 'images approve --file /etc/opennexus/approved-images --state-dir /var/lib/x ghcr.io/a/b@sha256:abc' bash "$CLI" --dry-run images approve ghcr.io/a/b@sha256:abc
expect_out "stacks approve Pfade" 'stacks approve --file /etc/opennexus/approved-stacks --keys-dir /var/lib/x/stacks --state-dir /var/lib/x st-01 --repo git@github.com:a/b.git --ref refs/heads/main' bash "$CLI" --dry-run stacks approve st-01 --repo git@github.com:a/b.git --ref refs/heads/main
expect_fail "stacks unbekannt" bash "$CLI" --dry-run stacks frobnicate
expect_out "approver list ohne login-origin" 'approver list --approvers' bash "$CLI" --dry-run approver list
expect_out "node rekey Pfade" 'node rekey --state-dir /var/lib/x' bash "$CLI" --dry-run node rekey
expect_out "node rekey startet nexusd neu" 'systemctl restart nexusd.service' bash "$CLI" --dry-run node rekey
expect_out "node panel-address schreibt die Mengen" 'add element inet opennexus_host worker_panel6 \{ 2001:db8::9 \}' bash "$CLI" --dry-run node panel-address --set 198.51.100.9,2001:db8::9
expect_out "node panel-address laedt die Firewall" 'nft -f /etc/opennexus/worker-panel.nft' bash "$CLI" --dry-run node panel-address --set 198.51.100.9
expect_out "node ohne Unterbefehl" 'node: rekey' bash "$CLI" --dry-run node
expect_out "cell exec"          'incus exec p-edge -- bash -l' bash "$CLI" --dry-run cell exec p-edge
expect_out "cell exec Befehl"   'incus exec p-edge -- ls /' bash "$CLI" --dry-run cell exec p-edge -- ls /
expect_fail "cell exec ungueltig" bash "$CLI" --dry-run cell exec 'x y'
expect_out "backup now"         'systemctl start --wait opennexus-backup.service' bash "$CLI" --dry-run backup now
expect_out "diag Trockenlauf"   'opennexus-diag-.*\.tar\.gz' bash "$CLI" --dry-run diag
expect_out "version"            'opennexus' bash "$CLI" version
expect_fail "unbekannter Befehl" bash "$CLI" frobnicate
if [ "$(id -u)" != 0 ]; then expect_fail "ohne root (kein --dry-run)" bash "$CLI" restart nexusd; fi

echo "== ssh password (Trockenlauf, ohne root; getent per PATH-Attrappe)"
SSHD="$TMP/sshd.d"; mkdir -p "$SSHD" "$TMP/bin" "$TMP/pwhome/.ssh" "$TMP/nohome"
printf '#!/bin/sh\necho "$2:x:0:0::${FAKE_HOME:-/nonexistent}:/bin/sh"\n' >"$TMP/bin/getent"; chmod +x "$TMP/bin/getent"
sshcli() { OPENNEXUS_SSHD_DIR="$SSHD" PATH="$TMP/bin:$PATH" bash "$CLI" --dry-run ssh "$@"; }
expect_out "ssh password off ohne Schluessel: Abbruch + ssh-copy-id" 'ssh-copy-id' env FAKE_HOME="$TMP/nohome" OPENNEXUS_SSHD_DIR="$SSHD" PATH="$TMP/bin:$PATH" bash "$CLI" --dry-run ssh password off
expect_fail "ssh password off ohne Schluessel scheitert" env FAKE_HOME="$TMP/nohome" OPENNEXUS_SSHD_DIR="$SSHD" PATH="$TMP/bin:$PATH" bash "$CLI" --dry-run ssh password off
if command -v ssh-keygen >/dev/null 2>&1; then
  ssh-keygen -q -t ed25519 -N '' -f "$TMP/pwkey" && cp "$TMP/pwkey.pub" "$TMP/pwhome/.ssh/authorized_keys"
  expect_out "ssh password off mit Schluessel: Drop-in 01" '01-opennexus-password\.conf' env FAKE_HOME="$TMP/pwhome" OPENNEXUS_SSHD_DIR="$SSHD" PATH="$TMP/bin:$PATH" bash "$CLI" --dry-run ssh password off
  expect_out "ssh password off: PasswordAuthentication no" '^PasswordAuthentication no' env FAKE_HOME="$TMP/pwhome" OPENNEXUS_SSHD_DIR="$SSHD" PATH="$TMP/bin:$PATH" bash "$CLI" --dry-run ssh password off
  expect_out "ssh password off: sshd -t und Reload" 'sshd -t' env FAKE_HOME="$TMP/pwhome" OPENNEXUS_SSHD_DIR="$SSHD" PATH="$TMP/bin:$PATH" bash "$CLI" --dry-run ssh password off
else ok "(ssh-keygen fehlt: ssh password off mit Schluessel uebersprungen)"; fi
expect_out "ssh password on: entfernt nur 01-" "rm -f $SSHD/01-opennexus-password\\.conf" sshcli password on
expect_out "ssh password status" 'Drop-in (vorhanden|fehlt).*01-opennexus-password' sshcli password status
expect_fail "ssh password unbekannt" sshcli password maybe
expect_fail "ssh ohne password" sshcli foo
echo "== ssh kex (Trockenlauf)"
expect_out "ssh kex classic-on: Drop-in 00-opennexus-classic-kex" '00-opennexus-classic-kex\.conf' sshcli kex classic-on
expect_out "ssh kex classic-on: PQ zuerst, curve25519 dahinter" '^KexAlgorithms .*curve25519-sha256,curve25519-sha256@libssh\.org$' sshcli kex classic-on
expect_out "ssh kex classic-on: sshd -t und Reload" 'sshd -t' sshcli kex classic-on
reject_out() { local name="$1" pat="$2"; shift 2; local out; out="$("$@" 2>&1)"; if grep -Eq -- "$pat" <<<"$out"; then fail "$name (Muster darf nicht vorkommen: $pat)"; else ok "$name"; fi; }
reject_out "ssh kex classic-on: kein '+' (sshd nimmt den ersten Treffer)" '^KexAlgorithms \+' sshcli kex classic-on
expect_out "ssh kex classic-off: entfernt nur das Kex-Drop-in" "rm -f $SSHD/00-opennexus-classic-kex\.conf" sshcli kex classic-off
expect_out "ssh kex status" 'Drop-in (vorhanden|fehlt).*classic-kex' sshcli kex status
expect_fail "ssh kex unbekannt" sshcli kex maybe
expect_fail "ssh kex ohne Argument" sshcli kex
if [ "$(id -u)" != 0 ]; then expect_fail "ssh kex classic-on ohne root (kein --dry-run)" env OPENNEXUS_SSHD_DIR="$SSHD" bash "$CLI" ssh kex classic-on; fi
# Wirkung mit echtem sshd: das Drop-in muss VOR dem Hardening-Drop-in greifen (erster Treffer gewinnt), PQ bleibt zuerst
if command -v ssh >/dev/null 2>&1 && [ -x /usr/sbin/sshd ] && command -v ssh-keygen >/dev/null 2>&1; then
  KD="$TMP/kexd"; mkdir -p "$KD/d"; ssh-keygen -q -t ed25519 -N '' -f "$KD/hk"
  printf 'KexAlgorithms mlkem768x25519-sha256,sntrup761x25519-sha512\n' >"$KD/d/00-opennexus-hardening.conf"
  printf 'Include %s/d/*.conf\nHostKey %s/hk\n' "$KD" "$KD" >"$KD/sshd_config"
  eff() { /usr/sbin/sshd -T -f "$KD/sshd_config" 2>/dev/null | sed -n 's/^kexalgorithms //p'; }
  if [ -n "$(eff)" ]; then
    case "$(eff)" in *curve25519*) fail "ohne Drop-in ist curve25519 erlaubt" ;; *) ok "sshd -T: Standard nur PQ" ;; esac
    ( . "$HERE/../lib/sshkex.sh"; sshkex_content ) >"$KD/d/00-opennexus-classic-kex.conf"
    e="$(eff)"
    case "$e" in mlkem*curve25519-sha256*) ok "sshd -T: mit Drop-in PQ zuerst + curve25519 ($e)" ;; *) fail "sshd -T mit Drop-in: $e" ;; esac
  else ok "(sshd -T ohne root nicht moeglich: Wirkungsprobe uebersprungen)"; fi
fi
if [ "$(id -u)" != 0 ]; then expect_fail "ssh password off ohne root (kein --dry-run)" env OPENNEXUS_SSHD_DIR="$SSHD" bash "$CLI" ssh password off; fi

echo "== update nexusd (Pruefsumme, ELF, Archiv)"
printf '\177ELF-fake-binary' >"$TMP/nexusd"
SHA="$(sha256sum "$TMP/nexusd" | awk '{print $1}')"
expect_out "sha ok -> install" "install -m 0755 -o root -g root $TMP/nexusd $TMP/libexec/.nexusd.new" bash "$CLI" --dry-run update nexusd --from "$TMP/nexusd" --sha256 "$SHA"
expect_out "sha ok -> neustart" 'systemctl restart nexusd.service' bash "$CLI" --dry-run update nexusd --from "$TMP/nexusd" --sha256 "$SHA"
expect_out "sha falsch bricht ab" 'SHA-256 stimmt nicht' bash "$CLI" --dry-run update nexusd --from "$TMP/nexusd" --sha256 "$(printf '0%.0s' {1..64})"
expect_fail "ohne Pruefsumme" bash "$CLI" --dry-run update nexusd --from "$TMP/nexusd"
echo "$SHA  nexusd" >"$TMP/SHA256SUMS"
expect_out "SHA256SUMS daneben" 'SHA-256 ok' bash "$CLI" --dry-run update nexusd --from "$TMP/nexusd"
echo "$SHA" >"$TMP/nexusd.sha256"
expect_out "Seitendatei .sha256" 'SHA-256 ok' bash "$CLI" --dry-run update nexusd --from "$TMP/nexusd"
echo "not an elf" >"$TMP/text"
expect_out "kein ELF" 'keine ausfuehrbare Linux-Datei' bash "$CLI" --dry-run update nexusd --from "$TMP/text" --sha256 "$(sha256sum "$TMP/text" | awk '{print $1}')"
expect_fail "sha256 kein Hex" bash "$CLI" --dry-run update nexusd --from "$TMP/nexusd" --sha256 zzz
mkdir -p "$TMP/rel/opennexus-host-1/components/nexusd/bin"
cp "$TMP/nexusd" "$TMP/rel/opennexus-host-1/components/nexusd/bin/nexusd"
tar -C "$TMP/rel" -czf "$TMP/host.tar.gz" opennexus-host-1
expect_out "tar.gz mit --sha256" 'install -m 0755 -o root -g root .*/components/nexusd/bin/nexusd' bash "$CLI" --dry-run update nexusd --from "$TMP/host.tar.gz" --sha256 "$(sha256sum "$TMP/host.tar.gz" | awk '{print $1}')"
cp "$TMP/nexusd" "$TMP/libexec/nexusd"
expect_out "schon aktuell" 'schon aktuell' bash "$CLI" --dry-run update nexusd --from "$TMP/nexusd" --sha256 "$SHA"

echo "== Redaktion der Diagnose"
# shellcheck disable=SC1090
OPENNEXUS_SOURCE_ONLY=1 . "$CLI"
SAMPLE='cloudflared --token eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.abcdefghijk
Authorization: Bearer abc123def456ghi789jkl012mno345
{"token":"s3cr3tvalue","user":"bob"} password=hunter2 APP_SECRET=0123456789abcdef0123456789abcdef0123456789
DATABASE_URL=postgresql://nexus:geheim@127.0.0.1/nexus GET /dbadmin/AbCdEfGhIjKlMnOpQrStUv/ HTTP/1.1
-----BEGIN PRIVATE KEY-----
MIIEvQIBADANBgkqhkiG9w0BAQEFAASC
-----END PRIVATE KEY-----
nexusd started node=n1 listen=127.0.0.1:7710'
OUT="$(redact <<<"$SAMPLE")"
for leak in eyJhbGci s3cr3tvalue hunter2 0123456789abcdef geheim AbCdEfGhIjKl abc123def456 MIIEvQ; do
  if grep -q "$leak" <<<"$OUT"; then fail "Geheimnis nicht entfernt: $leak"; else ok "entfernt: $leak"; fi
done
if grep -q 'nexusd started node=n1 listen=127.0.0.1:7710' <<<"$OUT"; then ok "normale Zeile bleibt"; else fail "normale Zeile veraendert: $OUT"; fi
if grep -q '"user":"bob"' <<<"$OUT"; then ok "harmloses JSON-Feld bleibt"; else fail "user-Feld veraendert"; fi

echo "== Bash-Vervollstaendigung"
# shellcheck disable=SC1090
. "$HERE/../opennexus.bash-completion"
comp() { COMP_WORDS=("$@"); COMP_CWORD=$((${#COMP_WORDS[@]} - 1)); COMPREPLY=(); _opennexus; echo "${COMPREPLY[*]}"; }
if [[ "$(comp opennexus "")" == *diag*approver* ]]; then ok "Unterbefehle"; else fail "Unterbefehle: $(comp opennexus "")"; fi
if [[ "$(comp opennexus logs "")" == *nexusd*cloudflared* ]]; then ok "logs-Ziele"; else fail "logs-Ziele"; fi
if [[ "$(comp opennexus update "")" == "nexusd panel" ]]; then ok "update-Ziele"; else fail "update-Ziele"; fi
if [[ "$(comp opennexus update nexusd --)" == *--sha256* ]]; then ok "update nexusd Optionen"; else fail "update nexusd Optionen"; fi
if [[ "$(comp opennexus restart p)" == "panel" ]]; then ok "restart p -> panel"; else fail "restart p: $(comp opennexus restart p)"; fi

if [[ "$(comp opennexus ssh "")" == "password kex" ]]; then ok "ssh -> password kex"; else fail "ssh-Vervollstaendigung: $(comp opennexus ssh "")"; fi
if [[ "$(comp opennexus ssh kex "")" == "status classic-on classic-off" ]]; then ok "ssh kex -> status classic-on classic-off"; else fail "ssh kex-Vervollstaendigung"; fi
if [[ "$(comp opennexus ssh password "")" == "status on off" ]]; then ok "ssh password -> status on off"; else fail "ssh password-Vervollstaendigung"; fi

echo
if [ "$FAIL" = 0 ]; then echo "ALLE $N PRUEFUNGEN GRUEN"; else echo "$FAIL von $N FEHLGESCHLAGEN"; exit 1; fi
