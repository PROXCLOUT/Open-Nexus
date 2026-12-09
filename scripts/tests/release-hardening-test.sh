#!/usr/bin/env bash
# Tests fuer die Haertung von Release und Feed (Review bcd70a5): install-panel.sh ensure-env (Schluesselrotation, Trap, export-Erkennung),
# build-release.sh --unsigned/--sign-only (Trennung der Schluessel), release-init.sh (Environments) und release-verify-dist.sh und die Workflows (Pinning, Berechtigungen).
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

# ---------------------------------------------------------------- build-release.sh: bauen ohne Schluessel, signieren ohne Vertrauen ins Artefakt (M3, R1, R2)
echo "== Edge-Caddy im Release (HP-01, statisch)"
BR="$ROOT/scripts/build-release.sh"
for pat in 'opennexus-edge-caddy-\$VERSION-linux-amd64' 'components/edge-caddy/build.sh' 'EDGE_SH" sign' 'EDGE_SH" verify' '--skip-edge' 'Eintrag neu erzeugen'; do
  grep -q -- "$pat" "$BR" && ok "build-release.sh: $pat" || fail "build-release.sh: Muster fehlt: $pat"
done
grep -q 'jq -er .toolchain.go components/edge-caddy/pins.json' "$ROOT/.github/workflows/release.yml" && ok "release.yml: Go-Version des Edge-Caddy aus pins.json" || fail "release.yml: Go-Version des Edge-Caddy"
echo "== build-release.sh --unsigned / --sign-only"
if command -v go >/dev/null && command -v ssh-keygen >/dev/null; then
  KEYS="$T/keys"; mkdir -p "$KEYS"
  ssh-keygen -q -t ed25519 -N '' -C t -f "$KEYS/release-key"
  PUBL="$(awk '{print $1" "$2}' "$KEYS/release-key.pub")"
  # Kopie des Repos-Skripts mit eigenem install.sh (der eingebettete Schluessel muss zum Testschluessel passen)
  R="$T/repo"; mkdir -p "$R/scripts" "$R/components/nexusd/cmd" "$R/components/cli" "$R/components/control-plane/deploy"
  cp "$ROOT/scripts/build-release.sh" "$ROOT/scripts/build-panel-release.sh" "$ROOT/scripts/release-verify-dist.sh" "$R/scripts/"
  mkdir -p "$R/scripts/lib"; cp "$ROOT/scripts/lib/pqsig.sh" "$R/scripts/lib/"
  cp "$ROOT/components/control-plane/deploy/pins.json" "$R/components/control-plane/deploy/"
  sed "s|^RELEASE_PUBKEY=\"[^\"]*\"|RELEASE_PUBKEY=\"$PUBL\"|" "$ROOT/scripts/install.sh" >"$R/scripts/install.sh"
  openssl genpkey -algorithm ed25519 -out "$KEYS/store.pem" 2>/dev/null
  openssl genpkey -algorithm ed25519 -out "$KEYS/feed.pem" 2>/dev/null; openssl pkey -in "$KEYS/feed.pem" -pubout -out "$KEYS/feed.pub"
  # Go-Bau ohne Go-Module: Stub-"go", das die Ausgabedatei schreibt (der Inhalt haengt vom Zielort ab: Bauen ist deterministisch)
  mkdir -p "$T/gostub"; printf '#!/bin/sh\n[ "$1 $2" = "env GOVERSION" ] && { echo go1.27.0; exit 0; }\nfor a; do case "$a" in -o) next=1; continue ;; esac; [ -n "$next" ] && { echo bin >"$a"; next=; }; done; exit 0\n' >"$T/gostub/go"; chmod +x "$T/gostub/go"
  mkdir -p "$R/components/nexusd/cmd/nexusd" "$R/components/cli/cmd/nexus"; : >"$R/LICENSE.md"; mkdir -p "$R/docs/betrieb"
  (cd "$R" && git init -q . && git add -A && git -c user.email=t@t -c user.name=t commit -qm t) >/dev/null 2>&1
  COMMIT="$(git -C "$R" rev-parse HEAD)"
  env -i PATH="$T/gostub:$PATH" HOME="$T" bash "$R/scripts/build-release.sh" --skip-edge --version 9.9.9 --skip-panel --arch amd64 --unsigned --out "$R/dist" >"$T/b.log" 2>&1 && ok "--unsigned ohne jeden Schluessel" || { fail "--unsigned ohne jeden Schluessel"; sed 's/^/      /' "$T/b.log" | tail -5; }
  [ ! -e "$R/dist/SHA256SUMS" ] && [ ! -e "$R/dist/SHA256SUMS.sig" ] && [ ! -e "$R/dist/update-feed-pubkey.pem" ] && ok "--unsigned: keine Signatur, kein Schluessel, keine Summen" || fail "--unsigned: Artefakte sauber"
  ls "$R/dist" | grep -q 'opennexus-host-9.9.9-linux-amd64.tar.gz' && ok "--unsigned: Host-Bundle da" || fail "--unsigned: Host-Bundle da"
  HOSTSUM="$(sha256sum "$R/dist/opennexus-host-9.9.9-linux-amd64.tar.gz" | cut -d' ' -f1)"
  env -i PATH="$T/gostub:$PATH" HOME="$T" bash "$R/scripts/build-release.sh" --skip-edge --version 9.9.9 --skip-panel --arch amd64 --unsigned --out "$T/dist2" >/dev/null 2>&1
  [ "$HOSTSUM" = "$(sha256sum "$T/dist2/opennexus-host-9.9.9-linux-amd64.tar.gz" | cut -d' ' -f1)" ] && ok "Host-Bundle: zweimal bauen = gleiche Bytes" || fail "Host-Bundle deterministisch"
  env -i PATH="$T/gostub:$PATH" HOME="$T" bash "$R/scripts/build-release.sh" --skip-edge --version 9.9.9 --skip-panel --unsigned --panel-only --out "$T/dist3" >/dev/null 2>&1
  ls "$T/dist3" | grep -q opennexus-host && fail "--panel-only: kein Host-Bundle" || ok "--panel-only: kein Host-Bundle"

  # Artefakt wie aus dem Build-Job: Panel-Tarball (Attrappe) + Eintrag; mkpanel <dir> <version> <commit>
  mkpanel() {
    local d="$1" v="$2" c="$3" s; s="$(mktemp -d)"
    mkdir -p "$s/opennexus-panel-9.9.9"; jq -n --arg v "$v" --arg c "$c" '{schema:1,name:"opennexus-panel",version:$v,commit:$c,php:"8.4",composerLockSha256:"a",uiLockSha256:"b"}' >"$s/opennexus-panel-9.9.9/RELEASE.json"
    tar -C "$s" --sort=name --mtime=@0 --owner=0 --group=0 --numeric-owner -cf - opennexus-panel-9.9.9 | gzip -n >"$d/opennexus-panel-9.9.9.tar.gz"; rm -rf "$s"
  }
  newart() { rm -rf "$T/art"; cp -a "$R/dist" "$T/art"; mkpanel "$T/art" "${1:-9.9.9}" "${2:-$COMMIT}"; }
  signit() { # <from> <out> [--version ...] ; Rest an build-release.sh
    local from="$1" out="$2"; shift 2
    env -i PATH="$T/gostub:$PATH" HOME="$T" OPENNEXUS_RELEASE_SIGNING_KEY="$KEYS/release-key" NEXUS_STORE_SIGNING_KEY="$KEYS/store.pem" \
      OPENNEXUS_UPDATE_FEED_PUBKEY_FILE="$KEYS/feed.pub" OPENNEXUS_EXPECT_COMMIT="${EXPECT:-$COMMIT}" \
      bash "$R/scripts/build-release.sh" --skip-edge --sign-only --arch amd64 --from "$from" --out "$out" "$@"
  }
  newart; echo "geschaedigt" >"$T/art/opennexus-host-9.9.9-linux-amd64.tar.gz"; echo "# manipuliert" >>"$T/art/install.sh"
  jq '.installPath="/etc/boese"' <<<'{"installPath":"x"}' >"$T/art/opennexus-panel-9.9.9.entry.json"
  signit "$T/art" "$T/signed" --version 9.9.9 >"$T/s.log" 2>&1 && ok "--sign-only (ohne privaten Feed-Schluessel, mit Go-Neubau)" || { fail "--sign-only"; sed 's/^/      /' "$T/s.log" | tail -8; }
  [ -s "$T/signed/SHA256SUMS.sig" ] && grep -q update-feed-pubkey.pem "$T/signed/SHA256SUMS" && ok "--sign-only: SHA256SUMS signiert, Feed-Pubkey enthalten" || fail "--sign-only: Ausgabe"
  cmp -s <(openssl pkey -pubin -in "$T/signed/update-feed-pubkey.pem" -pubout) "$KEYS/feed.pub" && ok "update-feed-pubkey.pem = oeffentlicher Teil" || fail "update-feed-pubkey.pem"
  [ "$HOSTSUM" = "$(sha256sum "$T/signed/opennexus-host-9.9.9-linux-amd64.tar.gz" | cut -d' ' -f1)" ] && ok "R1: Host-Bundle aus dem Checkout neu gebaut, das manipulierte des Artefakts verworfen" || fail "R1: Host-Bundle neu gebaut"
  cmp -s "$R/scripts/install.sh" "$T/signed/install.sh" && ok "install.sh stammt aus dem Checkout, nicht aus dem Artefakt" || fail "install.sh aus dem Checkout"
  [ "$(jq -r .installPath "$T/signed/opennexus-panel-9.9.9.entry.json")" = "$(jq -r .artifact.installPath "$R/components/control-plane/deploy/pins.json")" ] && ok "R2: entry.json neu erzeugt, installPath aus pins.json (Eintrag des Artefakts verworfen)" || fail "R2: entry.json neu"
  for f in kind name role installPath; do [ -n "$(jq -r ".$f // empty" "$T/signed/opennexus-panel-9.9.9.entry.json")" ] || fail "entry.$f fehlt"; done
  [ "$(jq -r .commit "$T/signed/opennexus-panel-9.9.9.entry.json")" = "$COMMIT" ] && ok "entry.commit = Commit des Laufs" || fail "entry.commit"
  ( cd "$T/signed" && sha256sum -c --quiet SHA256SUMS ) && ok "SHA256SUMS passt" || fail "SHA256SUMS passt"

  # R2: Erlaubnisliste, Version, Felder
  newart; echo x >"$T/art/evil.sh"
  signit "$T/art" "$T/o1" --version 9.9.9 >/dev/null 2>&1 && fail "R2: Zusatzdatei wird abgelehnt" || ok "R2: Zusatzdatei wird abgelehnt"
  newart; echo x >"$T/art/.hidden"
  signit "$T/art" "$T/o2" --version 9.9.9 >/dev/null 2>&1 && fail "R2: Punktdatei wird abgelehnt" || ok "R2: Punktdatei wird abgelehnt"
  newart; mkdir "$T/art/sub"; echo x >"$T/art/sub/f"
  signit "$T/art" "$T/o3" --version 9.9.9 >/dev/null 2>&1 && fail "R2: Unterverzeichnis wird abgelehnt" || ok "R2: Unterverzeichnis wird abgelehnt"
  newart; ln -s /etc/passwd "$T/art/opennexus-panel-9.9.9.entry.json"
  signit "$T/art" "$T/o3b" --version 9.9.9 >/dev/null 2>&1 && fail "R2: Symlink wird abgelehnt" || ok "R2: Symlink wird abgelehnt"
  newart; echo 9.9.8 >"$T/art/VERSION"
  signit "$T/art" "$T/o4" --version 9.9.9 >/dev/null 2>&1 && fail "R2: VERSION weicht vom Tag ab" || ok "R2: VERSION weicht vom Tag ab: abgelehnt"
  newart
  signit "$T/art" "$T/o5" >/dev/null 2>&1 && fail "R2: ohne --version (Tag) abgelehnt" || ok "R2: ohne --version abgelehnt (Version nie aus dem Artefakt)"
  signit "$T/art" "$T/o6" --version 9.9.9-rc1 >/dev/null 2>&1 && fail "R2: nur n.n.n" || ok "R2: nur Versionen n.n.n"
  newart 9.9.8
  signit "$T/art" "$T/o7" --version 9.9.9 >/dev/null 2>&1 && fail "R2: entry.version gepinnt" || ok "R2: Panel mit anderer Version (entry.version) abgelehnt"
  newart 9.9.9 deadbeef
  signit "$T/art" "$T/o8" --version 9.9.9 >/dev/null 2>&1 && fail "R2: entry.commit gepinnt" || ok "R2: Panel aus fremdem Commit abgelehnt"
  newart; rm "$T/art/opennexus-panel-9.9.9.tar.gz"
  signit "$T/art" "$T/o9" --version 9.9.9 >/dev/null 2>&1 && fail "Panel fehlt" || ok "fehlender Panel-Tarball abgelehnt"
  grep -q 'pinned installPath' "$ROOT/scripts/build-release.sh" && grep -q 'pinned name' "$ROOT/scripts/build-release.sh" && grep -q 'pinned role' "$ROOT/scripts/build-release.sh" && grep -q 'pinned kind' "$ROOT/scripts/build-release.sh" && ok "R2: kind, name, role, installPath, version gepinnt" || fail "R2: Felder gepinnt"

  # N5: publish prueft erneut (scripts/release-verify-dist.sh)
  V=(bash "$R/scripts/release-verify-dist.sh")
  "${V[@]}" "$T/signed" "$R/scripts/install.sh" >/dev/null 2>&1 && ok "N5: release-verify-dist akzeptiert das signierte dist" || fail "N5: release-verify-dist akzeptiert"
  cp -a "$T/signed" "$T/v1"; echo x >"$T/v1/extra.txt"
  "${V[@]}" "$T/v1" "$R/scripts/install.sh" >/dev/null 2>&1 && fail "N5: nicht gelistete Datei" || ok "N5: nicht in SHA256SUMS gelistete Datei abgelehnt"
  cp -a "$T/signed" "$T/v2"; echo x >>"$T/v2/VERSION"
  "${V[@]}" "$T/v2" "$R/scripts/install.sh" >/dev/null 2>&1 && fail "N5: Summe" || ok "N5: veraenderte Datei abgelehnt"
  cp -a "$T/signed" "$T/v3"; printf '%s\n' "$(cat "$T/v3/SHA256SUMS")" "$(echo x | sha256sum | cut -d' ' -f1)  evil" >"$T/v3/SHA256SUMS"
  "${V[@]}" "$T/v3" "$R/scripts/install.sh" >/dev/null 2>&1 && fail "N5: Summenliste veraendert" || ok "N5: veraenderte SHA256SUMS (Signatur) abgelehnt"
  ssh-keygen -q -t ed25519 -N '' -C t -f "$T/other"; sed "s|^RELEASE_PUBKEY=\"[^\"]*\"|RELEASE_PUBKEY=\"$(awk '{print $1" "$2}' "$T/other.pub")\"|" "$R/scripts/install.sh" >"$T/other-install.sh"
  "${V[@]}" "$T/signed" "$T/other-install.sh" >/dev/null 2>&1 && fail "N5: fremder Schluessel" || ok "N5: Signatur mit anderem Schluessel als RELEASE_PUBKEY abgelehnt"

  # kein privater Schluessel als Feed-Pubkey
  env -i PATH="$T/gostub:$PATH" HOME="$T" OPENNEXUS_RELEASE_SIGNING_KEY="$KEYS/release-key" OPENNEXUS_UPDATE_FEED_PUBKEY_FILE="$KEYS/store.pem" NEXUS_STORE_SIGNING_KEY="$KEYS/store.pem" \
    bash "$R/scripts/build-release.sh" --skip-edge --skip-panel --sign-only --arch amd64 --version 9.9.9 --from "$R/dist" --out "$T/o10" >/dev/null 2>&1 && fail "kein privater Schluessel als Feed-Pubkey" || ok "kein privater Schluessel als Feed-Pubkey"
else
  echo "  (go/ssh-keygen fehlen: uebersprungen)"
fi

# ---------------------------------------------------------------- release-init.sh (R3)
echo "== release-init.sh"
RI="$ROOT/scripts/release-init.sh"
bash -n "$RI" && ok "Syntax" || fail "Syntax"
check "Environment per gh api -X PUT angelegt" grep -q 'gh api -X PUT "repos/$REPO/environments/$env"' "$RI"
check "Tag-Regel v* fuer release" grep -q 'gh_env release "tag:v\*"' "$RI"
check "feeds: Standard-Branch und v*" grep -q 'gh_env feeds "branch:$DEFAULT_BRANCH" "tag:v\*"' "$RI"
check "Secrets nur mit --env" grep -q 'gh secret set OPENNEXUS_RELEASE_SIGNING_KEY --env release' "$RI"
grep -E 'gh secret set' "$RI" | grep -v -- '--env' >/dev/null && fail "gh secret set immer mit --env" || ok "gh secret set immer mit --env"
check "keine Variable mehr gesetzt" bash -c "! grep -q 'gh variable set' '$RI'"
check "schreibt release/update-feed-pubkey.pem" grep -q 'release/update-feed-pubkey.pem' "$RI"
# alte Repository-Secrets erst NACH den Environment-Secrets loeschen
set_line="$(grep -n 'gh secret set NEXUS_STORE_SIGNING_KEY --env' "$RI" | head -1 | cut -d: -f1)"; del_line="$(grep -n 'gh secret delete' "$RI" | head -1 | cut -d: -f1)"
[ -n "$set_line" ] && [ -n "$del_line" ] && [ "$del_line" -gt "$set_line" ] && ok "alte Repository-Secrets erst nach den Environment-Secrets geloescht" || fail "Reihenfolge loeschen/setzen"

# ---------------------------------------------------------------- Workflows
echo "== Workflows"
for f in "$ROOT"/.github/workflows/*.yml; do
  n="$(basename "$f")"
  if grep -E '^\s*-?\s*uses:\s*[^./ ]' "$f" | grep -vqE 'uses:\s*[^@ ]+@[0-9a-f]{40}\s+# v'; then fail "$n: Action nicht auf SHA gepinnt"; else ok "$n: alle Actions auf SHA gepinnt (# vX)"; fi
done
R="$ROOT/.github/workflows/release.yml"; F="$ROOT/.github/workflows/feeds.yml"
job() { awk -v j="$1" '$0 ~ "^  " j ":" {on=1; print; next} /^  [a-z]+:/ {on=0} on' "$R"; }
grep -q 'workflow_dispatch' "$R" && fail "release.yml ohne workflow_dispatch" || ok "release.yml ohne workflow_dispatch"
grep -q 'persist-credentials: false' "$R" && ok "persist-credentials: false" || fail "persist-credentials: false"
job sign | grep -q 'environment: release' && ok "Job sign: environment: release" || fail "Job sign: environment: release"
grep -q 'environment: feeds' "$F" && ok "feeds.yml: environment: feeds" || fail "feeds.yml: environment: feeds"
grep -v '^\s*#' "$R" | grep -q 'secrets.OPENNEXUS_UPDATE_FEED_SIGNING_KEY' && fail "release.yml reicht den Feed-Schluessel nicht durch" || ok "release.yml reicht den Feed-Schluessel nicht durch (liegt im Environment feeds)"
# kein Repository-Secret: jedes secrets.X in den Workflows steht in einem Job mit environment:
for w in "$R" "$F"; do
  awk -v n="$(basename "$w")" '
    /^  [a-z]+:/ { if (inj && sec && !env) { print n ": Job " job " nutzt secrets ohne environment"; bad=1 } job=$1; inj=1; sec=0; env=0 }
    /^    environment:/ { env=1 }
    /^[^#]*secrets\./ { sec=1 }
    END { if (inj && sec && !env) { print n ": Job " job " nutzt secrets ohne environment"; bad=1 } exit bad }' "$w" >&2 && ok "$(basename "$w"): jedes secrets.* nur in Jobs mit environment (keine Repository-Secrets)" || fail "$(basename "$w"): secrets ohne environment"
done
grep -rn 'vars\.' "$ROOT/.github/workflows" | grep -v '^\S*:\s*[0-9]*:\s*#' >/dev/null && fail "keine veraenderlichen Repository-Variablen" || ok "keine vars.* in den Workflows"
job sign | grep -q 'release/update-feed-pubkey.pem' && ok "sign nutzt die committete release/update-feed-pubkey.pem" || fail "sign nutzt release/update-feed-pubkey.pem"
[ -s "$ROOT/release/update-feed-pubkey.pem" ] || echo "  (hinweis: release/update-feed-pubkey.pem noch nicht committet: release-init.sh erzeugt sie)"
job build | grep -q 'secrets\.' && fail "Job build ohne Geheimnisse" || ok "Job build ohne Geheimnisse"
job build | grep -q 'cache: npm' && fail "build: kein npm-Cache" || ok "build: kein npm-Cache bei Release-Builds"
job build | grep -q -- '--panel-only' && ok "build baut nur das Panel (Host-Bundle baut sign)" || fail "build --panel-only"
job sign | grep -E 'npm |composer|make |setup-node|setup-php|cache: (npm|true)|go test' >/dev/null && fail "Job sign ohne Paketmanager/Build" || ok "Job sign ohne Paketmanager (npm, composer, make)"
job sign | grep -A3 'setup-go' | grep -q 'cache: false' && ok "sign: setup-go mit cache: false" || fail "sign: setup-go cache: false"
# Artefakt kommt VOR dem Checkout nach $RUNNER_TEMP
dl="$(job sign | grep -n 'download-artifact' | head -1 | cut -d: -f1)"; co="$(job sign | grep -n 'actions/checkout' | head -1 | cut -d: -f1)"
[ -n "$dl" ] && [ -n "$co" ] && [ "$dl" -lt "$co" ] && job sign | grep -A3 download-artifact | grep -q 'runner.temp' && ok "N5: Artefakt vor dem Checkout nach runner.temp" || fail "N5: Artefakt nach runner.temp, vor dem Checkout"
job sign | grep -q 'sign-only --version' && job sign | grep -q 'GITHUB_REF_NAME#v' && ok "R2: Version aus dem Tag" || fail "R2: Version aus dem Tag"
job publish | grep -q 'release-verify-dist.sh' && ok "N5: publish prueft Signatur und Summen erneut" || fail "N5: publish prueft erneut"
job publish | grep -q 'secrets\.' && fail "Job publish ohne Geheimnisse" || ok "Job publish ohne Geheimnisse"
grep -q 'OPENNEXUS_UPDATE_FEED_SIGNING_KEY_DATA' "$R" && fail "kein privater Feed-Schluessel im Release-Lauf" || ok "kein privater Feed-Schluessel im Release-Lauf"
if command -v actionlint >/dev/null; then check "actionlint" actionlint "$R" "$F"
elif command -v php >/dev/null && [ -f "$ROOT/components/control-plane/vendor/autoload.php" ]; then check "YAML parst (symfony/yaml)" php -r 'require $argv[1]; foreach (array_slice($argv, 2) as $f) Symfony\Component\Yaml\Yaml::parseFile($f);' "$ROOT/components/control-plane/vendor/autoload.php" "$R" "$F"
elif python3 -c 'import yaml' 2>/dev/null; then check "YAML parst" python3 -c 'import sys,yaml;[yaml.safe_load(open(f)) for f in sys.argv[1:]]' "$R" "$F"
elif command -v ruby >/dev/null; then check "YAML parst (ruby)" ruby -ryaml -e 'ARGV.each{|f| YAML.load_file(f)}' "$R" "$F"
else echo "  (weder actionlint noch PyYAML: YAML nicht geparst)"; fi

echo; echo "$((N - FAIL))/$N bestanden"; [ "$FAIL" = 0 ]
