#!/usr/bin/env bash
# Tests fuer die Haertung von Release und Feed (Review bcd70a5): install-panel.sh ensure-env (Schluesselrotation, Trap, export-Erkennung),
# build-release.sh --unsigned/--sign-only (Trennung der Schluessel), release-init.sh (Variable) und die Workflows (Pinning, Berechtigungen).
# Alles mit Wegwerf-Schluesseln im Temp-Ordner und Stubs fuer incus; die echten Schluessel werden nie angefasst.
#   bash scripts/tests/release-hardening-test.sh
set -uo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT="$HERE/../.."
FAIL=0; N=0
ok()   { N=$((N + 1)); printf '  ok   %s\n' "$1"; }
fail() { N=$((N + 1)); FAIL=$((FAIL + 1)); printf '  FAIL %s\n' "$1"; }
check() { local name="$1"; shift; if "$@" >/dev/null 2>&1; then ok "$name"; else fail "$name"; fi; }
check_not() { local name="$1"; shift; if "$@" >/dev/null 2>&1; then fail "$name (sollte scheitern)"; else ok "$name"; fi; }
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT
command -v openssl >/dev/null && command -v jq >/dev/null || { echo "openssl und jq noetig"; exit 2; }

# ---------------------------------------------------------------- ensure-env (L1, L6)
echo "== install-panel.sh ensure-env"
STUB="$T/stub"; CELLFS="$T/cell"; HOSTCP="$T/etc-cp"; mkdir -p "$STUB" "$CELLFS" "$HOSTCP"
LOG="$T/incus.log"
cat >"$STUB/id" <<'S'
#!/bin/sh
[ "$1" = "-u" ] && { echo 0; exit 0; }
exec /usr/bin/id "$@"
S
# install ohne Besitzerwechsel (kein root im Test)
cat >"$STUB/install" <<'S'
#!/bin/bash
args=(); while [ $# -gt 0 ]; do case "$1" in -o|-g) shift ;; *) args+=("$1") ;; esac; shift; done
exec /usr/bin/install "${args[@]}"
S
# incus: exec p-panel -- cat <datei> | systemctl ...; file push ... SRC p-panel/ziel; Merker, ob die Kopie existierte
cat >"$STUB/incus" <<'S'
#!/bin/bash
echo "incus $*" >>"$INCUS_LOG"
case "$1" in
  exec) shift 3; case "$1" in cat) cat "$CELLFS$2" ;; systemctl) echo "RESTART $*" >>"$INCUS_LOG" ;; esac ;;
  file) for a in "$@"; do last="$a"; done; src=""; for a in "$@"; do case "$a" in /*) [ -z "$src" ] && [ -f "$a" ] && src="$a" ;; esac; done
        cp "$src" "$CELLFS${last#p-panel}"; echo "PUSHSRC $src" >>"$INCUS_LOG" ;;
esac
S
chmod +x "$STUB"/*
mkdir -p "$CELLFS/etc/opennexus-panel"
openssl genpkey -algorithm ed25519 -out "$T/k1.pem" 2>/dev/null; openssl pkey -in "$T/k1.pem" -pubout -out "$T/pub1.pem"
openssl genpkey -algorithm ed25519 -out "$T/k2.pem" 2>/dev/null; openssl pkey -in "$T/k2.pem" -pubout -out "$T/pub2.pem"
ens() { # <pubkey> ; Umgebung fuer den Stub
  PATH="$STUB:$PATH" INCUS_LOG="$LOG" CELLFS="$CELLFS" OPENNEXUS_CP_DIR="$HOSTCP" \
    bash "$ROOT/scripts/install-panel.sh" ensure-env --update-feed https://example.test/latest/download --update-pubkey "$1"
}
panel="$CELLFS/etc/opennexus-panel/panel.env"
printf 'APP_SECRET=geheim123\nNEXUS_BASE_DOMAIN=example.test\n' >"$panel"
: >"$LOG"; check "erster Lauf (Zeilen fehlen)" ens "$T/pub1.pem"
grep -q '^NEXUS_UPDATE_FEED=' "$panel" && grep -q "^NEXUS_UPDATE_PUBKEY=\"$HOSTCP/update.pub\"" "$panel" && ok "Zeilen ergaenzt" || fail "Zeilen ergaenzt"
cmp -s "$T/pub1.pem" "$HOSTCP/update.pub" && ok "update.pub installiert" || fail "update.pub installiert"
grep -q RESTART "$LOG" && ok "Neustart nach Aenderung" || fail "Neustart nach Aenderung"
: >"$LOG"; check "zweiter Lauf (unveraendert)" ens "$T/pub1.pem"
grep -q RESTART "$LOG" && fail "kein Neustart ohne Aenderung" || ok "kein Neustart ohne Aenderung"
grep -q PUSHSRC "$LOG" && fail "panel.env nicht erneut geschrieben" || ok "panel.env nicht erneut geschrieben"
: >"$LOG"; check "Rotation (neuer Schluessel)" ens "$T/pub2.pem"
cmp -s "$T/pub2.pem" "$HOSTCP/update.pub" && ok "rotierter Schluessel erreicht den Host" || fail "rotierter Schluessel erreicht den Host"
grep -q RESTART "$LOG" && ok "Neustart nach Rotation" || fail "Neustart nach Rotation"
grep -q PUSHSRC "$LOG" && fail "panel.env bei Rotation unangetastet" || ok "panel.env bei Rotation unangetastet"
# Zeile zeigt woanders hin: Datei nicht anfassen
printf 'APP_SECRET=x\nNEXUS_UPDATE_FEED="https://a"\nNEXUS_UPDATE_PUBKEY="/eigener/pfad.pub"\n' >"$panel"; : >"$LOG"
echo old >"$HOSTCP/update.pub"; check "fremder Pfad" ens "$T/pub1.pem"
[ "$(cat "$HOSTCP/update.pub")" = old ] && ok "fremder Pfad: Datei bleibt" || fail "fremder Pfad: Datei bleibt"
# export- und Einrueckungs-Erkennung (kein doppelter Eintrag)
printf 'APP_SECRET=x\n  export NEXUS_UPDATE_FEED="https://a"\nexport NEXUS_UPDATE_PUBKEY=%s/update.pub\n' "$HOSTCP" >"$panel"; : >"$LOG"
check "export/Einrueckung" ens "$T/pub1.pem"
[ "$(grep -cE '^[[:space:]]*(export[[:space:]]+)?NEXUS_UPDATE_(FEED|PUBKEY)=' "$panel")" = 2 ] && ok "keine doppelte Definition" || fail "keine doppelte Definition: $(cat "$panel")"
printf 'APP_SECRET=x\n# NEXUS_UPDATE_FEED=alt\n' >"$panel"; : >"$LOG"; check "auskommentierte Zeile zaehlt nicht" ens "$T/pub1.pem"
grep -q '^NEXUS_UPDATE_FEED=' "$panel" && ok "auskommentiert: Zeile ergaenzt" || fail "auskommentiert: Zeile ergaenzt"
# Trap: die Kopie von panel.env (APP_SECRET) darf auf keinem Ausgang bleiben (auch wenn incus file push scheitert)
printf 'APP_SECRET=geheim456\n' >"$panel"
TMPD="$T/tmpd"; mkdir -p "$TMPD"; : >"$LOG"
sed -i 's|^  file) for|  file) [ -n "$FAIL_PUSH" ] \&\& exit 1; for|' "$STUB/incus"
TMPDIR="$TMPD" FAIL_PUSH=1 PATH="$STUB:$PATH" INCUS_LOG="$LOG" CELLFS="$CELLFS" OPENNEXUS_CP_DIR="$HOSTCP" \
  bash "$ROOT/scripts/install-panel.sh" ensure-env --update-feed https://example.test/x --update-pubkey "$T/pub1.pem" >/dev/null 2>&1 && fail "Fehlerpfad scheitert" || ok "Fehlerpfad scheitert"
[ -z "$(ls -A "$TMPD")" ] && ok "Trap: keine Kopie von panel.env uebrig (Fehlerpfad)" || fail "Trap: Kopie uebrig: $(ls "$TMPD")"
TMPDIR="$TMPD" PATH="$STUB:$PATH" INCUS_LOG="$LOG" CELLFS="$CELLFS" OPENNEXUS_CP_DIR="$HOSTCP" \
  bash "$ROOT/scripts/install-panel.sh" ensure-env --update-feed https://example.test/x --update-pubkey "$T/pub1.pem" >/dev/null 2>&1
[ -z "$(ls -A "$TMPD")" ] && ok "Trap: keine Kopie uebrig (Normalpfad)" || fail "Trap: Kopie uebrig (Normalpfad)"

# ---------------------------------------------------------------- build-release.sh: bauen ohne Schluessel, signieren ohne Bau (M3)
echo "== build-release.sh --unsigned / --sign-only"
if command -v go >/dev/null && command -v ssh-keygen >/dev/null; then
  KEYS="$T/keys"; mkdir -p "$KEYS"
  ssh-keygen -q -t ed25519 -N '' -C t -f "$KEYS/release-key"
  PUBL="$(awk '{print $1" "$2}' "$KEYS/release-key.pub")"
  # Kopie des Repos-Skripts mit eigenem install.sh (der eingebettete Schluessel muss zum Testschluessel passen)
  R="$T/repo"; mkdir -p "$R/scripts" "$R/components/nexusd/cmd" "$R/components/cli"
  cp "$ROOT/scripts/build-release.sh" "$R/scripts/"
  sed "s|^RELEASE_PUBKEY=\"[^\"]*\"|RELEASE_PUBKEY=\"$PUBL\"|" "$ROOT/scripts/install.sh" >"$R/scripts/install.sh"
  openssl genpkey -algorithm ed25519 -out "$KEYS/store.pem" 2>/dev/null
  openssl genpkey -algorithm ed25519 -out "$KEYS/feed.pem" 2>/dev/null; openssl pkey -in "$KEYS/feed.pem" -pubout -out "$KEYS/feed.pub"
  # --skip-panel + --arch ohne Go-Module geht nicht: Go-Bau ueberspringen wir mit einer Stub-"go"
  mkdir -p "$T/gostub"; printf '#!/bin/sh\nfor a; do case "$a" in -o) next=1; continue ;; esac; [ -n "$next" ] && { echo bin >"$a"; next=; }; done; exit 0\n' >"$T/gostub/go"; chmod +x "$T/gostub/go"
  mkdir -p "$R/components/nexusd/cmd/nexusd" "$R/components/cli/cmd/nexus"; : >"$R/LICENSE.md"; mkdir -p "$R/docs/betrieb"
  (cd "$R" && git init -q . && git add -A && git -c user.email=t@t -c user.name=t commit -qm t) >/dev/null 2>&1
  env -i PATH="$T/gostub:$PATH" HOME="$T" bash "$R/scripts/build-release.sh" --version 9.9.9 --skip-panel --arch amd64 --unsigned --out "$R/dist" >"$T/b.log" 2>&1 && ok "--unsigned ohne jeden Schluessel" || { fail "--unsigned ohne jeden Schluessel"; sed 's/^/      /' "$T/b.log" | tail -5; }
  [ ! -e "$R/dist/SHA256SUMS" ] && [ ! -e "$R/dist/SHA256SUMS.sig" ] && [ ! -e "$R/dist/update-feed-pubkey.pem" ] && ok "--unsigned: keine Signatur, kein Schluessel, keine Summen" || fail "--unsigned: Artefakte sauber"
  ls "$R/dist" | grep -q 'opennexus-host-9.9.9-linux-amd64.tar.gz' && ok "--unsigned: Host-Bundle da" || fail "--unsigned: Host-Bundle da"
  env -i PATH="$PATH" HOME="$T" OPENNEXUS_RELEASE_SIGNING_KEY="$KEYS/release-key" OPENNEXUS_UPDATE_FEED_PUBKEY_FILE="$KEYS/feed.pub" \
    bash "$R/scripts/build-release.sh" --skip-panel --sign-only --out "$R/dist" >"$T/s.log" 2>&1 && ok "--sign-only (ohne go, ohne privaten Feed-Schluessel)" || { fail "--sign-only"; sed 's/^/      /' "$T/s.log" | tail -5; }
  [ -s "$R/dist/SHA256SUMS.sig" ] && grep -q update-feed-pubkey.pem "$R/dist/SHA256SUMS" && ok "--sign-only: SHA256SUMS signiert, Feed-Pubkey enthalten" || fail "--sign-only: Ausgabe"
  cmp -s <(openssl pkey -pubin -in "$R/dist/update-feed-pubkey.pem" -pubout) "$KEYS/feed.pub" && ok "update-feed-pubkey.pem = oeffentlicher Teil" || fail "update-feed-pubkey.pem"
  # Manipulation zwischen Bau und Signatur: install.sh weicht ab
  echo '# manipuliert' >>"$R/dist/install.sh"
  env -i PATH="$PATH" HOME="$T" OPENNEXUS_RELEASE_SIGNING_KEY="$KEYS/release-key" OPENNEXUS_UPDATE_FEED_PUBKEY_FILE="$KEYS/feed.pub" \
    bash "$R/scripts/build-release.sh" --skip-panel --sign-only --out "$R/dist" >/dev/null 2>&1 && fail "--sign-only lehnt abweichenden install.sh ab" || ok "--sign-only lehnt abweichenden install.sh ab"
  env -i PATH="$PATH" HOME="$T" OPENNEXUS_RELEASE_SIGNING_KEY="$KEYS/release-key" OPENNEXUS_UPDATE_FEED_PUBKEY_FILE="$KEYS/store.pem" \
    bash "$R/scripts/build-release.sh" --skip-panel --sign-only --out "$R/dist" >/dev/null 2>&1 && fail "kein privater Schluessel als Feed-Pubkey" || ok "kein privater Schluessel als Feed-Pubkey"
else
  echo "  (go/ssh-keygen fehlen: uebersprungen)"
fi

# ---------------------------------------------------------------- release-init.sh
echo "== release-init.sh"
check "setzt die Variable OPENNEXUS_UPDATE_FEED_PUBKEY (gh variable set)" grep -q 'gh variable set OPENNEXUS_UPDATE_FEED_PUBKEY' "$ROOT/scripts/release-init.sh"
bash -n "$ROOT/scripts/release-init.sh" && ok "Syntax" || fail "Syntax"

# ---------------------------------------------------------------- Workflows
echo "== Workflows"
for f in "$ROOT"/.github/workflows/*.yml; do
  n="$(basename "$f")"
  if grep -E '^\s*-?\s*uses:\s*[^./ ]' "$f" | grep -vqE 'uses:\s*[^@ ]+@[0-9a-f]{40}\s+# v'; then fail "$n: Action nicht auf SHA gepinnt"; else ok "$n: alle Actions auf SHA gepinnt (# vX)"; fi
done
R="$ROOT/.github/workflows/release.yml"; F="$ROOT/.github/workflows/feeds.yml"
grep -q 'workflow_dispatch' "$R" && fail "release.yml ohne workflow_dispatch" || ok "release.yml ohne workflow_dispatch"
grep -q 'persist-credentials: false' "$R" && ok "persist-credentials: false" || fail "persist-credentials: false"
grep -q 'environment: release' "$R" && ok "environment: release" || fail "environment: release"
grep -q 'secrets.OPENNEXUS_UPDATE_FEED_SIGNING_KEY' "$R" && grep -c 'secrets\.' "$R" | grep -q . && ok "Feed-Secret nur an feeds.yml durchgereicht" || fail "Feed-Secret"
awk '/^  build:/,/^  sign:/' "$R" | grep -q 'secrets\.' && fail "Job build ohne Geheimnisse" || ok "Job build ohne Geheimnisse"
awk '/^  sign:/,/^  publish:/' "$R" | grep -E 'npm |composer|go build|make |setup-' >/dev/null && fail "Job sign ohne Paketmanager/Build" || ok "Job sign ohne Paketmanager/Build"
awk '/^  publish:/,/^  feeds:/' "$R" | grep -q 'secrets\.' && fail "Job publish ohne Geheimnisse" || ok "Job publish ohne Geheimnisse"
grep -q 'OPENNEXUS_UPDATE_FEED_SIGNING_KEY_DATA' "$R" && fail "kein privater Feed-Schluessel im Release-Lauf" || ok "kein privater Feed-Schluessel im Release-Lauf"
grep -q 'vars.OPENNEXUS_UPDATE_FEED_PUBKEY' "$R" && ok "oeffentlicher Feed-Schluessel aus vars" || fail "vars.OPENNEXUS_UPDATE_FEED_PUBKEY"
if command -v actionlint >/dev/null; then check "actionlint" actionlint "$R" "$F"
elif python3 -c 'import yaml' 2>/dev/null; then check "YAML parst" python3 -c 'import sys,yaml;[yaml.safe_load(open(f)) for f in sys.argv[1:]]' "$R" "$F"
elif command -v ruby >/dev/null; then check "YAML parst (ruby)" ruby -ryaml -e 'ARGV.each{|f| YAML.load_file(f)}' "$R" "$F"
else echo "  (weder actionlint noch PyYAML: YAML nicht geparst)"; fi

echo; echo "$((N - FAIL))/$N bestanden"; [ "$FAIL" = 0 ]
