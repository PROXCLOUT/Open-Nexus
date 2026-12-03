#!/usr/bin/env bash
# Tests fuer scripts/build-update-feeds.mjs (signierte Feeds, Pruefung mit openssl wie die Control Plane) und scripts/release-init.sh
# (Idempotenz, vorhandene Schluessel bleiben). Schluessel nur wegwerf im Temp-Ordner; die echten Schluessel werden nie angefasst.
#   bash scripts/tests/update-feeds-test.sh
set -uo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT="$HERE/../.."
FX="$HERE/fixtures/feeds"
GEN="$ROOT/scripts/build-update-feeds.mjs"
FAIL=0; N=0
ok()   { N=$((N + 1)); printf '  ok   %s\n' "$1"; }
fail() { N=$((N + 1)); FAIL=$((FAIL + 1)); printf '  FAIL %s\n' "$1"; }
check() { local name="$1"; shift; if "$@" >/dev/null 2>&1; then ok "$name"; else fail "$name"; fi; }
check_not() { local name="$1"; shift; if "$@" >/dev/null 2>&1; then fail "$name (sollte scheitern)"; else ok "$name"; fi; }
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT
command -v node >/dev/null && command -v jq >/dev/null && command -v openssl >/dev/null || { echo "node, jq und openssl noetig"; exit 2; }

openssl genpkey -algorithm ed25519 -out "$T/feed.pem" 2>/dev/null
openssl pkey -in "$T/feed.pem" -pubout -out "$T/feed.pub"
openssl genpkey -algorithm ed25519 -out "$T/other.pem" 2>/dev/null
openssl pkey -in "$T/other.pem" -pubout -out "$T/other.pub"
verify() { base64 -d "$2.sig" >"$T/sig.bin" && openssl pkeyutl -verify -pubin -inkey "$1" -rawin -in "$2" -sigfile "$T/sig.bin"; }

echo "== stable.json"
check "stable erzeugt" node "$GEN" stable --releases "$FX/releases.json" --key "$T/feed.pem" --out "$T/out" --now 2026-12-03T10:00:00Z
S="$T/out/stable.json"
check "Signatur gueltig (openssl)"        verify "$T/feed.pub" "$S"
check_not "Signatur mit fremdem Schluessel ungueltig" verify "$T/other.pub" "$S"
[ "$(jq -r .channel "$S")" = stable ] && [ "$(jq -r .generatedAt "$S")" = 2026-12-03T10:00:00Z ] && ok "channel und generatedAt" || fail "channel und generatedAt"
[ "$(jq -r '[.releases[].version] | join(",")' "$S")" = "0.2.0,0.1.10,0.1.9" ] && ok "nur veroeffentlichte Semver-Releases, absteigend" || fail "Releases: $(jq -c '[.releases[].version]' "$S")"
[ "$(jq -r '.releases[0].security' "$S")" = true ] && [ "$(jq -r '.releases[1].security' "$S")" = false ] && ok "security-Marker" || fail "security-Marker"
[ "$(jq -r '.releases[0].notes.de' "$S")" = "Sicherheitsupdate fuer den Edge." ] && [ "$(jq -r '.releases[0].notes.en' "$S")" = "Security update for the edge." ] && ok "Notizen de/en ohne Marker" || fail "Notizen: $(jq -c '.releases[0].notes' "$S")"
[ "$(jq -r '.releases[1].notes.en' "$S")" = "Nur deutscher Text." ] && [ "$(jq -r '.releases[2].notes.de' "$S")" = "OpenNexus OS 0.1.9" ] && ok "Rueckfall en = de, leerer Text" || fail "Rueckfaelle"
printf '[]' >"$T/none.json"
check_not "ohne Release kein Feed" node "$GEN" stable --releases "$T/none.json" --key "$T/feed.pem" --out "$T/none"
cp "$S" "$T/tampered.json"; printf ' ' >>"$T/tampered.json"; cp "$S.sig" "$T/tampered.json.sig"
check_not "veraenderte Datei faellt durch" verify "$T/feed.pub" "$T/tampered.json"

echo "== vulnerabilities.json"
check "vulnerabilities erzeugt" node "$GEN" vulnerabilities --key "$T/feed.pem" --out "$T/out" --now 2026-12-03T10:00:00Z --osv-dir "$FX/osv" --kev "$FX/kev.json" --epss "$FX/epss.csv"
V="$T/out/vulnerabilities.json"
check "Signatur gueltig (openssl)" verify "$T/feed.pub" "$V"
[ "$(jq -r .schema "$V")" = opennexus-vulnerability-feed/1 ] && [ "$(jq -r .generatedAt "$V")" = 2026-12-03T10:00:00Z ] && ok "schema und generatedAt" || fail "schema/generatedAt"
[ "$(jq -r '[.vulnerabilities[].id] | join(",")' "$V")" = "CVE-2025-0001,CVE-2025-0003,CVE-2025-0004" ] && ok "ein Eintrag je CVE (DEBIAN-CVE und DSA zusammengefuehrt), fremde Pakete weg" || fail "ids: $(jq -c '[.vulnerabilities[].id]' "$V")"
[ "$(jq -c '.vulnerabilities[0].affected | map(.ranges[0].events[1].fixed)' "$V")" = '["3.5.1-1","3.5.2-1"]' ] && ok "nur Debian:13 uebernommen, beide Bereiche erhalten" || fail "affected: $(jq -c '.vulnerabilities[0].affected' "$V")"
[ "$(jq -r '.vulnerabilities[0].database_specific.cvss_score' "$V")" = 8 ] && ok "Dringlichkeit high -> Wert 8.0" || fail "cvss_score"
[ "$(jq -c '[.vulnerabilities[] | select(.id=="CVE-2025-0003") | .affected[0].package.name, .affected[0].ranges[0].events]' "$V")" = '["php",[{"introduced":"8.4.0"},{"last_affected":"8.4.99999"}]]' ] && ok "php8.4 -> php, auf 8.4.x begrenzt" || fail "php: $(jq -c '.vulnerabilities[1].affected' "$V")"
[ "$(jq -c '.vulnerabilities[2].affected[0].ranges[0].events' "$V")" = '[{"introduced":"8.4.0"},{"fixed":"8.4.5-1"}]' ] && ok "php behoben: Bereich ab 8.4.0" || fail "php fixed"
[ "$(jq -c '.kev' "$V")" = '[{"cveId":"CVE-2025-0001","dueDate":"2025-03-01"}]' ] && ok "KEV nur fuer enthaltene CVEs" || fail "kev: $(jq -c .kev "$V")"
[ "$(jq -c '[.epss[].cveId]' "$V")" = '["CVE-2025-0001","CVE-2025-0003"]' ] && ok "EPSS nur fuer enthaltene CVEs" || fail "epss: $(jq -c .epss "$V")"
mkdir "$T/emptyosv"
check_not "ohne OSV-Daten kein Feed" node "$GEN" vulnerabilities --key "$T/feed.pem" --out "$T/empty" --osv-dir "$T/emptyosv" --kev "$FX/kev.json" --epss "$FX/epss.csv"

echo "== release-init: Idempotenz"
mkdir -p "$T/repo/scripts" "$T/repo/release" "$T/bin" "$T/home"
cp "$ROOT/scripts/release-init.sh" "$ROOT/scripts/install.sh" "$T/repo/scripts/"
printf '#!/usr/bin/env bash\n[ "$1" = auth ] && exit 1\necho "gh $*" >>"%s/gh.log"\n' "$T" >"$T/bin/gh"; chmod +x "$T/bin/gh"   # nicht angemeldet: nichts wird gesetzt
RI=(env PATH="$T/bin:$PATH" HOME="$T/home" bash "$T/repo/scripts/release-init.sh" example/repo --keys "$T/keys")
out1="$("${RI[@]}" 2>&1)"
for k in release-key release-key.pub store-key.pem update-feed-key.pem; do [ -s "$T/keys/$k" ] && ok "erzeugt: $k" || fail "fehlt: $k"; done
[ "$(stat -c %a "$T/keys/update-feed-key.pem")" = 600 ] && [ "$(stat -c %a "$T/keys")" = 700 ] && ok "Rechte 0600/0700" || fail "Rechte"
grep -q 'OPENNEXUS_UPDATE_FEED_SIGNING_KEY' <<<"$out1" && ok "nennt das neue Secret (gh nicht angemeldet)" || fail "Secret nicht genannt"
grep -q 'BEGIN' <<<"$out1" && fail "Ausgabe zeigt Schluesselinhalt" || ok "Ausgabe ohne Schluesselinhalt"
before="$(cd "$T/keys" && sha256sum release-key release-key.pub store-key.pem update-feed-key.pem)"
out2="$("${RI[@]}" 2>&1)"
[ "$before" = "$(cd "$T/keys" && sha256sum release-key release-key.pub store-key.pem update-feed-key.pem)" ] && ok "zweiter Lauf aendert keinen Schluessel" || fail "Schluessel veraendert"
grep -q 'Feed-Schluessel vorhanden' <<<"$out2" && ok "meldet vorhandenen Feed-Schluessel" || fail "keine Meldung"
# bestehende Installation ohne Feed-Schluessel: nur der fehlt, die anderen bleiben
rm "$T/keys/update-feed-key.pem"; before="$(cd "$T/keys" && sha256sum release-key release-key.pub store-key.pem)"
"${RI[@]}" >/dev/null 2>&1
[ "$before" = "$(cd "$T/keys" && sha256sum release-key release-key.pub store-key.pem)" ] && [ -s "$T/keys/update-feed-key.pem" ] && ok "fehlender Feed-Schluessel ergaenzt, Release-/Store-Schluessel unberuehrt" || fail "Nachruesten"
# angemeldetes gh: alle drei Secrets, Schluessel nur ueber stdin
printf '#!/usr/bin/env bash\n[ "$1" = auth ] && exit 0\necho "gh $*" >>"%s/gh.log"\ncat >/dev/null\n' "$T" >"$T/bin/gh"
"${RI[@]}" >/dev/null 2>&1
grep -q 'secret set OPENNEXUS_UPDATE_FEED_SIGNING_KEY --env feeds --repo example/repo' "$T/gh.log" && ok "gh secret set OPENNEXUS_UPDATE_FEED_SIGNING_KEY" || fail "gh secret fehlt"

echo
echo "$N Pruefungen, $FAIL fehlgeschlagen"
[ "$FAIL" = 0 ]
