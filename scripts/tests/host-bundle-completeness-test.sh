#!/usr/bin/env bash
# Host-Bundle-Vollstaendigkeit: jede Repo-Datei ausserhalb von scripts/, die ein Host-Skript zur Laufzeit liest, muss in scripts/build-release.sh
# gebuendelt werden (Vollstaendigkeitsliste, Kopierschritte oder erzeugte Datei). Hintergrund: v0.1.23 und v0.1.24 kamen ohne
# components/nexusd/internal/modblock/blocklist.txt bzw. scripts/lib/*.sh auf den Host; das Update brach nach dem Umschalten ab.
# Ein neuer Verweis ohne Bundle-Eintrag laesst diesen Test scheitern.
#   bash scripts/tests/host-bundle-completeness-test.sh
set -uo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
S="$HERE/.."
BR="$S/build-release.sh"
FAIL=0; N=0
ok()   { N=$((N + 1)); printf '  ok   %s\n' "$1"; }
fail() { N=$((N + 1)); FAIL=$((FAIL + 1)); printf '  FAIL %s\n' "$1"; }

# Host-Skripte: was auf dem Host aus dem entpackten Release laeuft
HOST_SCRIPTS=("$S/host-setup.sh" "$S/install-panel.sh" "$S/update-panel.sh" "$S/install.sh" "$S/host-uninstall.sh" "$S"/opennexus*.sh "$S"/lib/*.sh)

# refs <datei>: Repo-Pfade ausserhalb von scripts/, die in Nicht-Kommentarzeilen stehen. Erfasst
#   1. $REPO_DIR/<pfad> bzw. $repo/<pfad> (Laufzeitzugriff auf das Release)
#   2. blanke Pfade components/..., contracts/..., docs/... (am Wortanfang, nicht hinter einem '/' = nicht in einer Zelle/Variable)
# *.md-Pfade ohne $REPO_DIR sind Hinweistexte fuer den Betreiber und werden nicht verlangt.
refs() {
  local f="$1" body
  body="$(grep -vE '^[[:space:]]*#' "$f")"
  {
    grep -oE '\$\{?(REPO_DIR|repo)\}?/[A-Za-z0-9_./-]+' <<<"$body" | sed -E 's#^\$\{?(REPO_DIR|repo)\}?/##' | grep -vE '^scripts(/|$)'
    grep -oE '(^|[ "=(])(components|contracts|docs)/[A-Za-z0-9_.-]+(/[A-Za-z0-9_.-]+)*' <<<"$body" | sed -E 's#^[ "=(]##' | grep -vE '\.md$'
  } | sed -E 's#[./]+$##' | sort -u
}

# gebuendelt: Eintraege der Vollstaendigkeitsliste, Ziele der Kopierschritte ($stage/$top/...) und Quellen ($ROOT/...) im Host-Bundle-Block
BLOCK="$(sed -n '/^# 1\. Host-Bundle/,/^  tar -C "\$stage"/p' "$BR")"
[ -n "$BLOCK" ] || { echo "FEHLER: Host-Bundle-Block in build-release.sh nicht gefunden"; exit 2; }
LIST="$(sed -n '/^  for f in components/,/; do$/p' "$BR" | tr ' \\' '\n\n' | grep -E '^(components|scripts|docs|contracts)/' | sort -u)"
[ -n "$LIST" ] || { echo "FEHLER: Vollstaendigkeitsliste in build-release.sh nicht gefunden"; exit 2; }
COPIED="$({
  grep -oE '"\$stage/\$top/[A-Za-z0-9_./-]+' <<<"$BLOCK" | sed -E 's#^"\$stage/\$top/##'
  grep -oE '"\$ROOT/[A-Za-z0-9_./-]+' <<<"$BLOCK" | sed -E 's#^"\$ROOT/##'
  grep -oE '\$stage/\$top/[A-Za-z0-9_./-]+' <<<"$BLOCK" | sed -E 's#^\$stage/\$top/##'
} | sed -E 's#[./]+$##' | sort -u)"

is_bundled() { # <pfad>: in der Liste, oder Ziel/Quelle eines Kopierschritts (auch ein Elternverzeichnis davon)
  local p="$1" c
  grep -qxF "$p" <<<"$LIST" && return 0
  while IFS= read -r c; do
    [ -n "$c" ] || continue
    [ "$p" = "$c" ] && return 0
    case "$p" in "$c"/*) return 0 ;; esac
  done <<<"$COPIED"
  return 1
}

echo "== Host-Skripte: Verweise auf Repo-Dateien ausserhalb von scripts/"
total=0
for f in "${HOST_SCRIPTS[@]}"; do
  [ -f "$f" ] || continue
  while IFS= read -r p; do
    [ -n "$p" ] || continue
    total=$((total + 1))
    if is_bundled "$p"; then ok "$(basename "$f"): $p ist gebuendelt"; else fail "$(basename "$f"): $p wird gelesen, steht aber nicht in build-release.sh (Vollstaendigkeitsliste/Kopierschritt)"; fi
  done < <(refs "$f")
done
[ "$total" -gt 0 ] && ok "Verweise gefunden ($total): die Suche greift" || fail "keine Verweise gefunden: Suchmuster kaputt?"

echo "== Vollstaendigkeitsliste verlangt die Dateien wirklich (Spiegel)"
# die Dateien, die der Test findet und die kein Verzeichnis sind, muessen auch in der Liste stehen (die Liste bricht den Bau, wenn etwas fehlt)
for f in "${HOST_SCRIPTS[@]}"; do
  [ -f "$f" ] || continue
  while IFS= read -r p; do
    case "$p" in ''|docs/*) continue ;; esac
    [ -f "$S/../$p" ] || continue
    if grep -qxF "$p" <<<"$LIST"; then ok "Liste enthaelt $p"; else fail "$p ist gebuendelt, aber nicht in der Vollstaendigkeitsliste (der Bau prueft ihn nicht): $(basename "$f")"; fi
  done < <(refs "$f")
done
for p in scripts/lib/install-record.sh scripts/lib/nexusd-call.sh scripts/lib/sshpw.sh scripts/lib/sshkex.sh scripts/lib/pqsig.sh; do
  if grep -qxF "$p" <<<"$LIST"; then ok "Liste enthaelt $p"; else fail "Liste ohne $p (jede scripts/lib/*.sh, die ein Host-Skript einliest)"; fi
done
for f in "$S"/lib/*.sh; do
  b="scripts/lib/$(basename "$f")"
  if grep -qxF "$b" <<<"$LIST"; then ok "lib/$(basename "$f") steht in der Liste"; else fail "$b liegt im Repo, steht aber nicht in der Vollstaendigkeitsliste"; fi
done

echo "== Selbsttest: ein neuer Verweis ohne Bundle-Eintrag wird erkannt"
TMPF="$(mktemp)"; trap 'rm -f "$TMPF"' EXIT
printf '%s\n' '# comment components/ignored/in-comment.txt' 'cat "$REPO_DIR/components/neu/fehlt.txt"' 'x=components/neu2/auch-neu.json' 'echo "$NEW_IN/components/in-zelle/var"' >"$TMPF"
got="$(refs "$TMPF" | sort | tr '\n' ' ')"
[ "$got" = "$(printf '%s\n' components/neu/fehlt.txt components/neu2/auch-neu.json | sort | tr '\n' ' ')" ] && ok "refs: findet neue Verweise, ignoriert Kommentare und Zellenpfade" || fail "refs-Selbsttest: '$got'"
if is_bundled components/neu/fehlt.txt; then fail "is_bundled: ungebuendelte Datei gilt als gebuendelt"; else ok "is_bundled: ungebuendelte Datei wird abgelehnt"; fi
is_bundled components/nexusd/internal/modblock/blocklist.txt && ok "is_bundled: blocklist.txt gilt als gebuendelt" || fail "is_bundled: blocklist.txt"

echo
if [ "$FAIL" = 0 ]; then echo "ALLE $N PRUEFUNGEN GRUEN"; else echo "$FAIL von $N FEHLGESCHLAGEN"; exit 1; fi
