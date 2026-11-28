#!/usr/bin/env bash
# Gezielte, speicherschonende Tests fuer die Dateien, die sich seit main geaendert haben (make test-fast).
#
#   bash scripts/test-fast.sh [--base <ref>] [--dry-run]
#
# Geaendert = Unterschied zu `git merge-base HEAD <base>` (Standard main) plus nicht eingecheckte und neue Dateien. Je Bereich:
#   nexusd / cli   go vet + go test nur der Pakete mit geaenderten .go-Dateien (-p 2)
#   ui             vitest related (nur Tests, die die geaenderten Dateien importieren, 2 Worker)
#   control-plane  phpunit --filter <Testklassen>: geaenderte Tests + Tests, die den Klassennamen einer geaenderten Quelldatei nennen
#   scripts        bash -n und scripts/tests/*.sh
# Alles nacheinander, nie zwei schwere Prozesse zugleich. --dry-run zeigt nur die Befehle.
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT" || exit 1
BASE=main; DRY=0
while [ $# -gt 0 ]; do
  case "$1" in
    --base) BASE="${2:?--base braucht eine Referenz}"; shift ;;
    --dry-run) DRY=1 ;;
    -h|--help) sed -n '2,12p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
    *) echo "unbekannte Option: $1" >&2; exit 2 ;;
  esac
  shift
done

run() { printf '+ %s\n' "$*"; [ "$DRY" = 1 ] || "$@"; }
FAILED=0
step() { printf '\n== %s\n' "$*"; }
try() { if ! run "$@"; then FAILED=1; fi; }

MB="$(git merge-base HEAD "$BASE" 2>/dev/null || true)"
CHANGED="$( { [ -n "$MB" ] && git diff --name-only "$MB" -- . 2>/dev/null; git diff --name-only HEAD 2>/dev/null; git ls-files -o --exclude-standard 2>/dev/null; } | sort -u | while read -r f; do [ -e "$f" ] && echo "$f"; done )"
if [ -z "$CHANGED" ]; then echo "keine geaenderten Dateien gegen $BASE: nichts zu testen"; exit 0; fi
echo "geaenderte Dateien: $(wc -l <<<"$CHANGED")"

# ---- Go ---------------------------------------------------------------------------------------------------------------
go_pkgs() { # modulverzeichnis -> Pakete mit geaenderten .go-Dateien (./internal/x ...)
  local mod="$1"
  grep -E "^$mod/.*\.go$" <<<"$CHANGED" | sed -E "s#^$mod/##; s#/[^/]+\$##" | sort -u | sed 's#^#./#'
}
for mod in components/nexusd components/cli; do
  if grep -qE "^$mod/" <<<"$CHANGED"; then
    pkgs="$(go_pkgs "$mod")"
    if [ -n "$pkgs" ]; then
      step "Go: $mod ($(wc -w <<<"$pkgs") Pakete)"
      # shellcheck disable=SC2086
      (cd "$mod" && run env GOMAXPROCS=2 go vet $pkgs) || FAILED=1
      # shellcheck disable=SC2086
      (cd "$mod" && run env GOMAXPROCS=2 go test -p 2 $pkgs) || FAILED=1
    fi
  fi
done

# ---- UI ---------------------------------------------------------------------------------------------------------------
UI_FILES="$(grep -E '^components/ui/src/.*\.(ts|vue|json)$' <<<"$CHANGED" | sed 's#^components/ui/##' | tr '\n' ' ')"
if [ -n "${UI_FILES// /}" ]; then
  step "UI: vitest related"
  # shellcheck disable=SC2086
  (cd components/ui && run npx vitest related --run --maxWorkers=2 $UI_FILES) || FAILED=1
fi

# ---- PHP --------------------------------------------------------------------------------------------------------------
PHP_CHANGED="$(grep -E '^components/control-plane/(src|tests)/.*\.php$' <<<"$CHANGED" | sed 's#^components/control-plane/##')"
if [ -n "$PHP_CHANGED" ]; then
  step "PHP: PHPUnit (eine Instanz, Filter nach Testklassen)"
  classes=""
  while read -r f; do
    [ -n "$f" ] || continue
    base="$(basename "$f" .php)"
    case "$f" in
      tests/*Test.php) classes="$classes $base" ;;
      src/*)
        # Tests, die den Klassennamen der Quelldatei erwaehnen (hoechstens 12 Dateien je Quelle)
        while read -r t; do [ -n "$t" ] && classes="$classes $(basename "$t" .php)"; done < <(grep -rlw -- "$base" components/control-plane/tests 2>/dev/null | grep 'Test\.php$' | head -12) ;;
    esac
  done <<<"$PHP_CHANGED"
  classes="$(tr ' ' '\n' <<<"$classes" | sort -u | grep -v '^$' | paste -sd'|' || true)"
  if [ -n "$classes" ]; then
    (cd components/control-plane && run php -d memory_limit=512M vendor/bin/phpunit --no-coverage --filter "/($classes)/") || FAILED=1
  else
    echo "keine passenden Tests gefunden: php -l fuer die geaenderten Dateien"
    while read -r f; do [ -f "$f" ] && try php -l "$f" >/dev/null; done <<<"$(sed 's#^#components/control-plane/#' <<<"$PHP_CHANGED")"
  fi
fi
if grep -qE '^contracts/' <<<"$CHANGED"; then
  step "Vertrag geaendert: ContractTest"
  (cd components/control-plane && run php -d memory_limit=512M vendor/bin/phpunit --no-coverage --filter ContractTest) || FAILED=1
fi

# ---- Skripte ----------------------------------------------------------------------------------------------------------
if grep -qE '^scripts/' <<<"$CHANGED"; then
  step "Skripte: bash -n und scripts/tests"
  while read -r f; do case "$f" in scripts/*.sh|scripts/*/*.sh) try bash -n "$f" ;; esac; done <<<"$CHANGED"
  for t in scripts/tests/*.sh; do try bash "$t"; done
fi

echo
if [ "$FAILED" = 0 ]; then echo "test-fast: gruen"; else echo "test-fast: FEHLER"; exit 1; fi
