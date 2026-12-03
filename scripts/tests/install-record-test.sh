#!/usr/bin/env bash
# Pruefung des Installationsvermerks (scripts/lib/install-record.sh) und der Signaturpruefung, die nexusd im Installer-Modus
# macht (gleicher ssh-keygen-Aufruf wie scripts/install.sh). Kein root; Wegwerf-Schluessel in einem Temp-Verzeichnis.
#   bash scripts/tests/install-record-test.sh
set -uo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=../lib/install-record.sh
. "$HERE/../lib/install-record.sh"
FAIL=0; N=0
ok()   { N=$((N + 1)); printf '  ok   %s\n' "$1"; }
fail() { N=$((N + 1)); FAIL=$((FAIL + 1)); printf '  FAIL %s\n' "$1"; }
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT

PUB="ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIIID2cdxo75u6HLLYKfZVbhWsAGe1tqH2nRhvYUr6F+N"
mkrel() { # root version org -> release dir with a minimal scripts/install.sh
  local d="$1/releases/$2"; mkdir -p "$d/scripts"
  printf 'GH_ORG="%s"\nGH_REPO="Open-Nexus"\nRELEASE_PUBKEY="%s"\n' "$3" "${4-$PUB}" >"$d/scripts/install.sh"
  echo "$d"
}
ROOT="$T/opt"; REL="$(mkrel "$ROOT" 0.1.3 PROXCLOUT)"; ln -s "$REL" "$ROOT/current"

echo "== install_record_render"
out="$(install_record_render "$ROOT/current" https://panel.example.com:4200 "" "" 0 "$ROOT")" && ok "installer host (ueber den current-Link)" || fail "installer host"
for want in '^DOMAIN=example\.com$' '^INGRESS=direct$' '^PANEL_PORT=4200$' '^ALLOW_HOST_SHELL=0$' '^RELEASE_BASE=https://github\.com/PROXCLOUT/Open-Nexus/releases/download$'; do
  grep -qE "$want" <<<"$out" && ok "enthaelt $want" || fail "fehlt $want"
done
grep -v "^#" <<<"$out" | grep -qiE "token|email|secret|password" && fail "Geheimnis-Verdacht" || ok "keine Geheimnisse"
out="$(install_record_render "$REL" https://panel.example.com "127.0.0.1:18730" https://freigabe.example.com 1 "$ROOT")" && ok "tunnel + Freigabe" || fail "tunnel"
grep -q '^INGRESS=tunnel$' <<<"$out" && ! grep -q '^PANEL_PORT' <<<"$out" && grep -q '^APPROVAL_LISTEN=127.0.0.1:18730$' <<<"$out" && grep -q '^ALLOW_HOST_SHELL=1$' <<<"$out" && ok "tunnel ohne Port, mit Freigabe" || fail "tunnel-Inhalt"
bad() { if install_record_render "$@" >/dev/null 2>&1; then fail "muss abgelehnt werden: $*"; else ok "abgelehnt: ${1##*/} $2"; fi; }
bad "$T" https://panel.example.com 0 0 0 "$ROOT"                                    # kein Release unter ROOT/releases
bad "$REL" https://panel.example.com "" "" 0 "$T/other"                              # falsche Installationswurzel
bad "$REL" http://panel.example.com "" "" 0 "$ROOT"                                  # kein https
bad "$REL" https://example.com "" "" 0 "$ROOT"                                       # nicht panel.<domain>
bad "$REL" 'https://panel.example.com;id' "" "" 0 "$ROOT"
bad "$REL" https://panel.example.com "" "" 2 "$ROOT"
REL2="$(mkrel "$ROOT" 0.1.4 TODO-ORG)"; bad "$REL2" https://panel.example.com "" "" 0 "$ROOT"   # Platzhalter
REL3="$(mkrel "$ROOT" 0.1.5 '../evil')"; bad "$REL3" https://panel.example.com "" "" 0 "$ROOT"
echo "== install_record_pubkey"
[ "$(install_record_pubkey "$REL")" = "$PUB" ] && ok "Schluessel aus install.sh" || fail "Schluessel"
REL4="$(mkrel "$ROOT" 0.1.6 PROXCLOUT 'ssh-rsa AAAA')"; install_record_pubkey "$REL4" >/dev/null 2>&1 && fail "kein ed25519" || ok "nur ed25519"
REL5="$(mkrel "$ROOT" 0.1.7 PROXCLOUT '')"; install_record_pubkey "$REL5" >/dev/null 2>&1 && fail "leerer Schluessel" || ok "leerer Schluessel abgelehnt"

echo "== ssh-keygen -Y verify wie nexusd/install.sh (Wegwerf-Schluessel)"
if command -v ssh-keygen >/dev/null; then
  ssh-keygen -q -t ed25519 -N '' -C release@opennexus -f "$T/k" && ssh-keygen -q -t ed25519 -N '' -f "$T/other"
  printf 'abc  install.sh\n' >"$T/SHA256SUMS"
  ssh-keygen -Y sign -q -f "$T/k" -n opennexus-release "$T/SHA256SUMS"
  mk() { printf 'release@opennexus namespaces="opennexus-release" %s\n' "$(cut -d' ' -f1,2 "$1.pub")" >"$T/signers.$2"; }
  mk "$T/k" good; mk "$T/other" evil
  v() { ssh-keygen -Y verify -f "$T/signers.$1" -I release@opennexus -n opennexus-release -s "$T/SHA256SUMS.sig" <"$2" >/dev/null 2>&1; }
  v good "$T/SHA256SUMS" && ok "gueltige Signatur" || fail "gueltige Signatur"
  v evil "$T/SHA256SUMS" && fail "fremder Schluessel" || ok "fremder Schluessel abgelehnt"
  printf 'abd  install.sh\n' >"$T/changed"; v good "$T/changed" && fail "veraenderte Summen" || ok "veraenderte Summen abgelehnt"
else ok "(ssh-keygen fehlt: uebersprungen)"; fi

echo; echo "$N Pruefungen, $FAIL fehlgeschlagen"; [ "$FAIL" = 0 ]
