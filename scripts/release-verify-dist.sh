#!/usr/bin/env bash
# Prueft ein signiertes dist/ wie der Installer (release.yml, Job publish): ssh-keygen -Y verify der SHA256SUMS mit dem im Repository
# eingebetteten RELEASE_PUBKEY (scripts/install.sh), sha256sum -c, und keine Datei, die nicht in SHA256SUMS steht.
#   bash scripts/release-verify-dist.sh <dist-verzeichnis> [<install.sh>]
set -euo pipefail
die() { echo "release-verify-dist: $*" >&2; exit 1; }
DIST="${1:?usage: release-verify-dist.sh <dist> [install.sh]}"
INSTALL="${2:-$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/install.sh}"
[ -d "$DIST" ] && [ -f "$INSTALL" ] || die "dist oder install.sh fehlt"
for f in SHA256SUMS SHA256SUMS.sig; do [ -f "$DIST/$f" ] || die "$f fehlt"; done
PUB="$(sed -n 's/^RELEASE_PUBKEY="\(ssh-ed25519 [^"]*\)".*/\1/p' "$INSTALL" | head -1)"
[ -n "$PUB" ] || die "kein RELEASE_PUBKEY in $INSTALL"
allowed="$(mktemp)"; trap 'rm -f "$allowed"' EXIT
printf 'release@opennexus namespaces="opennexus-release" %s\n' "$PUB" >"$allowed"
ssh-keygen -Y verify -f "$allowed" -I release@opennexus -n opennexus-release -s "$DIST/SHA256SUMS.sig" <"$DIST/SHA256SUMS" >/dev/null || die "Signatur von SHA256SUMS ungueltig"
( cd "$DIST" && sha256sum -c --quiet SHA256SUMS ) || die "Pruefsummen stimmen nicht"
# jede Datei im Verzeichnis (auch Punktdateien, Unterverzeichnisse) muss in SHA256SUMS stehen; Ausnahme: die Summen selbst
while IFS= read -r -d '' ent; do
  typ="${ent%% *}"; name="${ent#* }"
  case "$name" in SHA256SUMS|SHA256SUMS.sig) [ "$typ" = f ] || die "$name keine regulaere Datei"; continue ;; esac
  [ "$typ" = f ] || die "'$name' ist keine regulaere Datei (Typ $typ)"
  awk -v n="$name" '$2 == n || $2 == "*" n { f = 1 } END { exit !f }' "$DIST/SHA256SUMS" || die "'$name' steht nicht in SHA256SUMS: wird nicht veroeffentlicht"
done < <(find "$DIST" -mindepth 1 -printf '%y %P\0')
echo "release-verify-dist: Signatur und Summen ok, keine fremden Dateien"
